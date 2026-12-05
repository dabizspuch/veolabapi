<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Informes de Veolab Web: las operaciones que un usuario puede consultar,
 * sus resultados y el PDF de sus informes, con las mismas reglas que Veolab
 * 3 aplica en su ventana de Informes (Informes.frm, Sesiones.bas):
 *
 *  - Funcionalidad LAB_INF con acceso. Especiales: 6 = solo desde Enviada;
 *    7 = solo operaciones vinculadas al empleado del usuario (LABOYE);
 *    4 y 5 = solo las de los departamentos de sus cargos (LABOYD).
 *  - Usuario cliente (USUNTIP 1): solo las operaciones de su cliente y solo
 *    informes visibles (INFBVIS).
 *  - Usuario de una delegación: las de su delegación y las comunes ('').
 *  - Rango de estados del perfil (PERNESD/PERNESH), cada límite solo si es > 0.
 *  - Campos de operación (PERCCAO) y de resultados (PERCCAR) permitidos: un
 *    campo restringible solo sale si está en la lista del perfil. Tampoco se
 *    puede buscar ni filtrar por un campo que no se ve.
 *
 * Los resultados no exigen informe validado ni enviado: lo que ve el cliente
 * lo decide el laboratorio con el perfil (decisión de diseño, 5-12-2026).
 * No se muestran operaciones anuladas ni informes sustituidos.
 *
 * Requiere la conexión 'dynamic' apuntando a la BD del laboratorio.
 */
class VeolabWebInformes
{
    public const POR_PAGINA = 25;

    /** Estado «Enviada» (OPENEST): desde aquí ve el especial 6 de LAB_INF. */
    public const ENVIADA = 6;

    /** Campos de operación del listado: clave de la respuesta => campo de Veolab (PERCCAO). */
    public const CAMPOS_LISTA = [
        'referencia'      => 'LABOPE.OPECREF',
        'descripcion'     => 'LABOPE.OPECDES',
        'punto'           => 'LABPUM.PUMCDES',
        'fecha_recogida'  => 'LABOPE.OPETREC',
        'fecha_recepcion' => 'LABOPE.OPETREP',
        'fecha_envio'     => 'LABOPE.OPEDENV',
        'estado'          => 'LABOPE.OPENEST',
    ];

    /** Campos que se añaden en la ficha. */
    public const CAMPOS_FICHA = [
        'fecha_registro'   => 'LABOPE.OPEDREG',
        'fecha_fin'        => 'LABOPE.OPEDFIN',
        'fecha_validacion' => 'LABOPE.OPEDVAL',
        'fecha_informe'    => 'LABOPE.OPEDINF',
        'lugar'            => 'LABOPE.OPECLUR',
        'recolector'       => 'LABOPE.OPECREC',
        'temperatura'      => 'LABOPE.OPECTEM',
        'observaciones'    => 'LABOPE.OPECOBS',
        'matriz'           => 'LABMAT.MATCDES',
        'tipo_muestra'     => 'LABTIO.TIOCNOM',
    ];

    /** Campos de las técnicas (PERCCAR). El nombre sale siempre. */
    public const CAMPOS_RESULTADOS = [
        'parametro'     => 'RESCPAR',
        'cas'           => 'RESCCAS',
        'unidades'      => 'RESCUNI',
        'metodo'        => 'RESCMEA',
        'metodologia'   => 'RESCMET',
        'normativa'     => 'RESCNOR',
        'limite'        => 'RESCLIM',
        'incertidumbre' => 'RESCINC',
        'acreditada'    => 'RESDACR',
        'observaciones' => 'RESCOBS',
    ];

    /** Estilo de fuente de las marcas (LABMAR.MARCESF). */
    private const ESTILOS = ['G' => 'negrita', 'C' => 'cursiva', 'S' => 'subrayado', 'T' => 'tachado'];

    /**
     * Lo que puede ver el usuario de Veolab (fila de ACCUSU): null si su perfil
     * no tiene acceso a Informes (LAB_INF).
     */
    public static function contexto(object $usuario): ?array
    {
        $db = DB::connection('dynamic');
        $perfilDel = (string) ($usuario->PER2DEL ?? '');
        $perfilCod = (int) ($usuario->PER2COD ?? 0);

        $valor = (int) ($db->table('ACCPYF')->where('DEL3COD', $perfilDel)->where('PER3COD', $perfilCod)
            ->where('FUN3COD', 'LAB_INF')->value('PYFNACC') ?? 0);
        if (VeolabPermissions::access($valor) === null) {
            return null;
        }

        $perfil = $db->table('ACCPER')->where('DEL3COD', $perfilDel)->where('PER1COD', $perfilCod)
            ->first(['PERNESD', 'PERNESH', 'PERCCAO', 'PERCCAR']);

        return [
            'cliente'          => (int) $usuario->USUNTIP === 1
                ? [(string) $usuario->CLI2DEL, (string) $usuario->CLI2COD] : null,
            'delegacion'       => (string) $usuario->DEL3COD,
            'empleado'         => ($usuario->EMP2COD ?? null) !== null
                ? [(string) $usuario->EMP2DEL, (int) $usuario->EMP2COD] : null,
            'especiales'       => $valor,
            'estado_desde'     => (int) ($perfil->PERNESD ?? 0),
            'estado_hasta'     => (int) ($perfil->PERNESH ?? 0),
            'campos'           => self::lista((string) ($perfil->PERCCAO ?? '')),
            'campos_resultado' => self::lista((string) ($perfil->PERCCAR ?? '')),
        ];
    }

    /** ¿El perfil deja ver este campo de operación (LABOPE.OPECDES) o de resultados (RESCUNI)? */
    public static function permitido(array $ctx, string $campo): bool
    {
        return isset($ctx['campos'][$campo]) || isset($ctx['campos_resultado'][$campo]);
    }

    /** Campos que el usuario ve, por su clave en la respuesta: la web pinta solo esas columnas. */
    public static function camposVisibles(array $ctx): array
    {
        $visibles = fn (array $campos) => array_keys(array_filter($campos, fn ($campo) => self::permitido($ctx, $campo)));
        $operacion = $visibles(self::CAMPOS_LISTA + self::CAMPOS_FICHA);
        if (self::verServicios($ctx)) {
            $operacion[] = 'servicios';
        }

        return ['operacion' => $operacion, 'resultado' => $visibles(self::CAMPOS_RESULTADOS)];
    }

    /** Página del listado de operaciones con sus filtros. */
    public static function listado(array $ctx, array $filtros, int $pagina): array
    {
        $q = self::operaciones($ctx);
        self::filtrar($q, $ctx, $filtros);

        $columnas = self::columnas($ctx, self::CAMPOS_LISTA, $q);
        $filas = $q->orderByDesc('OPE.DEL3COD')->orderByDesc('OPE.OPE1SER')->orderByDesc('OPE.OPE1COD')
            ->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA + 1)
            ->get($columnas);

        $hayMas = $filas->count() > self::POR_PAGINA;
        $filas = $filas->take(self::POR_PAGINA)->values();

        $claves = $filas->map(fn ($f) => [(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD])->all();
        $servicios = self::verServicios($ctx) ? self::servicios($claves) : [];
        $informes = self::informes($ctx, $claves);

        $datos = $filas->map(fn ($f) => self::operacion($ctx, $f, self::CAMPOS_LISTA, $servicios, $informes))->all();

        return ['data' => $datos, 'meta' => ['pagina' => $pagina, 'hay_mas' => $hayMas]];
    }

    /** Ficha de una operación (null si no existe o el usuario no puede verla). */
    public static function ficha(array $ctx, string $id): ?array
    {
        $clave = self::claveDeId($id);
        if ($clave === null) {
            return null;
        }
        [$del, $ser, $cod] = $clave;

        $q = self::operaciones($ctx)->where('OPE.DEL3COD', $del)->where('OPE.OPE1SER', $ser)->where('OPE.OPE1COD', $cod);
        $campos = self::CAMPOS_LISTA + self::CAMPOS_FICHA;
        $fila = $q->first(self::columnas($ctx, $campos, $q));
        if (! $fila) {
            return null;
        }

        $servicios = self::verServicios($ctx) ? self::servicios([$clave]) : [];
        $informes = self::informes($ctx, [$clave]);
        $datos = self::operacion($ctx, $fila, $campos, $servicios, $informes);
        $datos['resultados'] = self::resultados($ctx, $del, $ser, $cod);

        if ($ctx['cliente'] !== null) {
            self::marcarVistos(array_map(fn ($i) => self::claveDeId($i['id']), $datos['informes']));
        }

        return $datos;
    }

    /**
     * Documento PDF de un informe que el usuario puede ver (fila de DOCFAT),
     * o null. Si es cliente, el informe queda como visto.
     */
    public static function documento(array $ctx, string $id): ?object
    {
        $clave = self::claveDeId($id);
        if ($clave === null) {
            return null;
        }
        [$del, $ser, $cod] = $clave;

        // El informe tiene que ser de alguna operación que el usuario ve
        $visible = self::operaciones($ctx)
            ->join('LABIYO as IYO', function ($j) {
                $j->on('IYO.OPE3DEL', '=', 'OPE.DEL3COD')->on('IYO.OPE3SER', '=', 'OPE.OPE1SER')->on('IYO.OPE3COD', '=', 'OPE.OPE1COD');
            })
            ->join('LABINF as INF', function ($j) {
                $j->on('INF.DEL3COD', '=', 'IYO.INF3DEL')->on('INF.INF1SER', '=', 'IYO.INF3SER')->on('INF.INF1COD', '=', 'IYO.INF3COD');
            })
            ->where('IYO.INF3DEL', $del)->where('IYO.INF3SER', $ser)->where('IYO.INF3COD', $cod);
        self::informeVigente($visible, $ctx);
        if (! $visible->exists()) {
            return null;
        }

        $documento = self::pdfs([[$del, $ser, $cod]])[self::clave([$del, $ser, $cod])] ?? null;
        if ($documento && $ctx['cliente'] !== null) {
            self::marcarVistos([[$del, $ser, $cod]]);
        }

        return $documento;
    }

    /** Opciones de los filtros: servicios, puntos de muestreo y estados que el usuario puede usar. */
    public static function filtros(array $ctx): array
    {
        $db = DB::connection('dynamic');
        $out = ['servicios' => [], 'puntos' => [], 'estados' => []];

        if (self::verServicios($ctx)) {
            $nombre = self::permitido($ctx, 'LABSER.SERCNOI') ? 'SERCNOI' : 'SERCNOM';
            $ops = self::operaciones($ctx)->select('OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD');
            $out['servicios'] = $db->table('LABOYS as OYS')
                ->join('LABSER as SER', function ($j) {
                    $j->on('SER.DEL3COD', '=', 'OYS.SER3DEL')->on('SER.SER1COD', '=', 'OYS.SER3COD');
                })
                ->whereExists(function ($w) use ($ops) {
                    $w->fromSub($ops, 'V')->whereColumn('V.DEL3COD', 'OYS.OPE3DEL')
                        ->whereColumn('V.OPE1SER', 'OYS.OPE3SER')->whereColumn('V.OPE1COD', 'OYS.OPE3COD');
                })
                ->distinct()->get(['SER.DEL3COD', 'SER.SER1COD', 'SER.SERCNOM', 'SER.SERCNOI'])
                ->map(fn ($s) => [
                    'id'     => self::id([(string) $s->DEL3COD, (string) $s->SER1COD]),
                    'nombre' => (string) (($nombre === 'SERCNOI' ? $s->SERCNOI : null) ?: $s->SERCNOM ?: $s->SER1COD),
                ])
                ->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        }

        if (self::permitido($ctx, 'LABPUM.PUMCDES') && $ctx['cliente'] !== null) {
            [$cliDel, $cliCod] = $ctx['cliente'];
            $out['puntos'] = $db->table('LABPUM')->where('DEL3COD', $cliDel)->where('CLI3COD', $cliCod)
                ->orderBy('PUMCDES')->get(['PUM1COD', 'PUMCDES'])
                ->map(fn ($p) => ['id' => (string) $p->PUM1COD, 'nombre' => (string) ($p->PUMCDES ?: $p->PUM1COD)])->all();
        }

        if (self::permitido($ctx, 'LABOPE.OPENEST')) {
            [$desde, $hasta] = self::rangoEstados($ctx);
            $out['estados'] = $desde <= $hasta ? range($desde, $hasta) : [];
        }

        return $out;
    }

    /** Identificador opaco de una clave compuesta (delegación, serie, código). */
    public static function id(array $clave): string
    {
        return rtrim(strtr(base64_encode(json_encode(array_values($clave))), '+/', '-_'), '=');
    }

    /** Clave [delegación, serie, código] de un identificador, o null si no es válido. */
    public static function claveDeId(string $id): ?array
    {
        $json = base64_decode(strtr($id, '-_', '+/'), true);
        $clave = $json === false ? null : json_decode($json, true);
        if (! is_array($clave) || count($clave) !== 3 || ! is_string($clave[0]) || ! is_string($clave[1]) || ! is_int($clave[2])) {
            return null;
        }

        return $clave;
    }

    // --- Consultas ------------------------------------------------------------------------------

    /** Operaciones que el usuario puede ver (alias OPE). */
    private static function operaciones(array $ctx): Builder
    {
        $q = DB::connection('dynamic')->table('LABOPE as OPE')
            ->where('OPE.OPE1COD', '>', 0)
            ->where(fn ($w) => $w->whereNull('OPE.OPEBANU')->orWhere('OPE.OPEBANU', '<>', 'T'));

        if ($ctx['delegacion'] !== '') {
            $q->whereIn('OPE.DEL3COD', [$ctx['delegacion'], '']);
        }
        if ($ctx['cliente'] !== null) {
            $q->where('OPE.CLI2DEL', $ctx['cliente'][0])->where('OPE.CLI2COD', $ctx['cliente'][1]);
        }

        [$desde, $hasta] = self::rangoEstados($ctx);
        if ($desde > 0) {
            $q->where('OPE.OPENEST', '>=', $desde);
        }
        if ($hasta < 7) {
            $q->where('OPE.OPENEST', '<=', $hasta);
        }

        $especiales = $ctx['especiales'];
        if ($especiales & (VeolabPermissions::ESPECIAL1 << 6)) {
            // Especial 7: operaciones vinculadas al empleado del usuario
            [$empDel, $empCod] = $ctx['empleado'] ?? ['', 0];
            $q->whereExists(function ($w) use ($empDel, $empCod) {
                $w->from('LABOYE')->whereColumn('LABOYE.OPE3DEL', 'OPE.DEL3COD')->whereColumn('LABOYE.OPE3SER', 'OPE.OPE1SER')
                    ->whereColumn('LABOYE.OPE3COD', 'OPE.OPE1COD')->where('LABOYE.EMP3DEL', $empDel)->where('LABOYE.EMP3COD', $empCod);
            });
        }
        if ($especiales & ((VeolabPermissions::ESPECIAL1 << 3) | (VeolabPermissions::ESPECIAL1 << 4))) {
            // Especiales 4 y 5: operaciones de los departamentos de los cargos del empleado
            $departamentos = self::departamentos($ctx['empleado']);
            $q->whereExists(function ($w) use ($departamentos) {
                $w->from('LABOYD')->whereColumn('LABOYD.OPE3DEL', 'OPE.DEL3COD')->whereColumn('LABOYD.OPE3SER', 'OPE.OPE1SER')
                    ->whereColumn('LABOYD.OPE3COD', 'OPE.OPE1COD')
                    ->where(function ($o) use ($departamentos) {
                        foreach ($departamentos ?: [['', 0]] as [$depDel, $depCod]) {
                            $o->orWhere(fn ($d) => $d->where('LABOYD.DEP3DEL', $depDel)->where('LABOYD.DEP3COD', $depCod));
                        }
                    });
            });
        }

        return $q;
    }

    /** Estados que el usuario puede ver [desde, hasta], de 0 a 7. */
    private static function rangoEstados(array $ctx): array
    {
        $desde = $ctx['estado_desde'] > 0 ? $ctx['estado_desde'] : 0;
        $hasta = $ctx['estado_hasta'] > 0 ? min($ctx['estado_hasta'], 7) : 7;
        if ($ctx['especiales'] & (VeolabPermissions::ESPECIAL1 << 5)) {
            $desde = max($desde, self::ENVIADA);
        }

        return [$desde, $hasta];
    }

    private static function departamentos(?array $empleado): array
    {
        if ($empleado === null) {
            return [];
        }

        return DB::connection('dynamic')->table('GRHEYC')
            ->join('GRHCAR', function ($j) {
                $j->on('GRHCAR.DEL3COD', '=', 'GRHEYC.CAR3DEL')->on('GRHCAR.CAR1COD', '=', 'GRHEYC.CAR3COD');
            })
            ->where('GRHEYC.EMP3DEL', $empleado[0])->where('GRHEYC.EMP3COD', $empleado[1])
            ->distinct()->get(['GRHCAR.DEP2DEL', 'GRHCAR.DEP2COD'])
            ->map(fn ($d) => [(string) $d->DEP2DEL, (int) $d->DEP2COD])->all();
    }

    /** Filtros del usuario, solo sobre campos que puede ver. */
    private static function filtrar(Builder $q, array $ctx, array $f): void
    {
        $texto = trim((string) ($f['q'] ?? ''));
        if ($texto !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $texto).'%';
            $columnas = array_filter(['LABOPE.OPECREF' => 'OPE.OPECREF', 'LABOPE.OPECDES' => 'OPE.OPECDES'],
                fn ($campo) => self::permitido($ctx, $campo), ARRAY_FILTER_USE_KEY);
            if (! ctype_digit($texto) && $columnas === []) {
                $q->whereRaw('1 = 0');   // nada en lo que buscar: sin resultados, nunca todas
            } else {
                $q->where(function ($w) use ($texto, $like, $columnas) {
                    if (ctype_digit($texto)) {
                        $w->orWhere('OPE.OPE1COD', (int) $texto);
                    }
                    foreach ($columnas as $columna) {
                        $w->orWhere($columna, 'like', $like);
                    }
                });
            }
        }

        // Fechas: las de recepción si se ven; si no, las de registro no sirven al cliente y no se filtra
        if (self::permitido($ctx, 'LABOPE.OPETREP')) {
            if (! empty($f['desde'])) {
                $q->where('OPE.OPETREP', '>=', $f['desde'].' 00:00:00');
            }
            if (! empty($f['hasta'])) {
                $q->where('OPE.OPETREP', '<=', $f['hasta'].' 23:59:59');
            }
        }
        if (isset($f['estado']) && $f['estado'] !== '' && self::permitido($ctx, 'LABOPE.OPENEST')) {
            $q->where('OPE.OPENEST', (int) $f['estado']);
        }
        if (! empty($f['servicio']) && self::verServicios($ctx)) {
            $json = base64_decode(strtr((string) $f['servicio'], '-_', '+/'), true);
            $servicio = $json === false ? null : json_decode($json, true);
            if (is_array($servicio) && count($servicio) === 2) {
                $q->whereExists(function ($w) use ($servicio) {
                    $w->from('LABOYS')->whereColumn('LABOYS.OPE3DEL', 'OPE.DEL3COD')->whereColumn('LABOYS.OPE3SER', 'OPE.OPE1SER')
                        ->whereColumn('LABOYS.OPE3COD', 'OPE.OPE1COD')
                        ->where('LABOYS.SER3DEL', (string) $servicio[0])->where('LABOYS.SER3COD', (string) $servicio[1]);
                });
            }
        }
        if (! empty($f['punto']) && $ctx['cliente'] !== null && self::permitido($ctx, 'LABPUM.PUMCDES')) {
            $q->where('OPE.PUM2COD', (string) $f['punto']);
        }
    }

    /** Columnas (y joins) de los campos permitidos. */
    private static function columnas(array $ctx, array $campos, Builder $q): array
    {
        $columnas = ['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD', 'OPE.OPECINF'];
        foreach ($campos as $campo) {
            if (! self::permitido($ctx, $campo)) {
                continue;
            }
            [$tabla, $columna] = explode('.', $campo);
            switch ($tabla) {
                case 'LABOPE':
                    $columnas[] = 'OPE.'.$columna;
                    break;
                case 'LABPUM':
                    $q->leftJoin('LABPUM as PUM', function ($j) {
                        $j->on('PUM.DEL3COD', '=', 'OPE.CLI2DEL')->on('PUM.CLI3COD', '=', 'OPE.CLI2COD')->on('PUM.PUM1COD', '=', 'OPE.PUM2COD');
                    });
                    $columnas[] = 'PUM.PUMCDES';
                    break;
                case 'LABMAT':
                    $q->leftJoin('LABMAT as MAT', function ($j) {
                        $j->on('MAT.DEL3COD', '=', 'OPE.MAT2DEL')->on('MAT.MAT1COD', '=', 'OPE.MAT2COD');
                    });
                    $columnas[] = 'MAT.MATCDES';
                    break;
                case 'LABTIO':
                    $q->leftJoin('LABTIO as TIO', function ($j) {
                        $j->on('TIO.DEL3COD', '=', 'OPE.TIO2DEL')->on('TIO.TIO1COD', '=', 'OPE.TIO2COD');
                    });
                    $columnas[] = 'TIO.TIOCNOM';
                    break;
            }
        }

        return $columnas;
    }

    /** Datos de una operación para la respuesta. */
    private static function operacion(array $ctx, object $f, array $campos, array $servicios, array $informes): array
    {
        $clave = [(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD];
        $datos = [
            'id'     => self::id($clave),
            'codigo' => VeolabCodes::format('LABOPE', (string) $f->OPE1COD, $clave[0], $clave[1], (string) ($f->OPECINF ?? '')),
        ];
        foreach ($campos as $nombre => $campo) {
            if (! self::permitido($ctx, $campo)) {
                continue;
            }
            $columna = explode('.', $campo)[1];
            $valor = $f->{$columna} ?? null;
            $datos[$nombre] = match (true) {
                $columna === 'OPENEST'                                 => $valor === null ? null : (int) $valor,
                in_array($columna[3], ['D', 'T'], true) && $valor !== null => self::fecha((string) $valor),
                default                                                => $valor === null || $valor === '' ? null : (string) $valor,
            };
        }
        if (self::verServicios($ctx)) {
            $datos['servicios'] = $servicios[self::clave($clave)] ?? [];
        }
        $datos['informes'] = $informes[self::clave($clave)] ?? [];
        $datos['nuevo'] = collect($datos['informes'])->contains('nuevo', true);

        return $datos;
    }

    private static function verServicios(array $ctx): bool
    {
        return self::permitido($ctx, 'LABSER.SERCNOI') || self::permitido($ctx, 'LABSER.SERCNOM');
    }

    /** Nombres de los servicios de cada operación. */
    private static function servicios(array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $filas = DB::connection('dynamic')->table('LABOYS as OYS')
            ->leftJoin('LABSER as SER', function ($j) {
                $j->on('SER.DEL3COD', '=', 'OYS.SER3DEL')->on('SER.SER1COD', '=', 'OYS.SER3COD');
            })
            ->where(fn ($w) => self::whereClaves($w, $claves, 'OYS.OPE3DEL', 'OYS.OPE3SER', 'OYS.OPE3COD'))
            ->get(['OYS.OPE3DEL', 'OYS.OPE3SER', 'OYS.OPE3COD', 'OYS.SER3COD', 'SER.SERCNOM', 'SER.SERCNOI']);

        $out = [];
        foreach ($filas as $s) {
            $nombre = (string) ($s->SERCNOI ?: $s->SERCNOM ?: $s->SER3COD);
            $k = self::clave([(string) $s->OPE3DEL, (string) $s->OPE3SER, (int) $s->OPE3COD]);
            if (! in_array($nombre, $out[$k] ?? [], true)) {
                $out[$k][] = $nombre;
            }
        }

        return $out;
    }

    /** Informes vigentes de cada operación, con su PDF si lo hay. */
    private static function informes(array $ctx, array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $conVisto = self::conVisto();
        $q = DB::connection('dynamic')->table('LABIYO as IYO')
            ->join('LABINF as INF', function ($j) {
                $j->on('INF.DEL3COD', '=', 'IYO.INF3DEL')->on('INF.INF1SER', '=', 'IYO.INF3SER')->on('INF.INF1COD', '=', 'IYO.INF3COD');
            })
            ->where(fn ($w) => self::whereClaves($w, $claves, 'IYO.OPE3DEL', 'IYO.OPE3SER', 'IYO.OPE3COD'));
        self::informeVigente($q, $ctx);
        $filas = $q->orderByDesc('INF.INF1COD')
            ->get(array_merge(['IYO.OPE3DEL', 'IYO.OPE3SER', 'IYO.OPE3COD', 'INF.DEL3COD', 'INF.INF1SER', 'INF.INF1COD',
                'INF.INFDCRE', 'INF.INFDENV', 'INF.INFCVAL'], $conVisto ? ['INF.INFBVIC'] : []));

        $pdfs = self::pdfs($filas->map(fn ($i) => [(string) $i->DEL3COD, (string) $i->INF1SER, (int) $i->INF1COD])->unique()->all());

        $out = [];
        foreach ($filas as $i) {
            $informe = [(string) $i->DEL3COD, (string) $i->INF1SER, (int) $i->INF1COD];
            $out[self::clave([(string) $i->OPE3DEL, (string) $i->OPE3SER, (int) $i->OPE3COD])][] = [
                'id'          => self::id($informe),
                'codigo'      => VeolabCodes::format('LABINF', (string) $i->INF1COD, $informe[0], $informe[1]),
                'fecha'       => $i->INFDCRE === null ? null : self::fecha((string) $i->INFDCRE),
                'fecha_envio' => $i->INFDENV === null ? null : self::fecha((string) $i->INFDENV),
                'validado'    => $i->INFCVAL === 'V',
                'nuevo'       => $conVisto && ($i->INFBVIC ?? null) !== 'T',
                'pdf'         => isset($pdfs[self::clave($informe)]),
            ];
        }

        return $out;
    }

    /** Solo informes vigentes: no históricos ni sustituidos y, para clientes, visibles. */
    private static function informeVigente(Builder $q, array $ctx): void
    {
        $q->where(fn ($w) => $w->whereNull('IYO.IYOBHIS')->orWhere('IYO.IYOBHIS', '<>', 'T'))
            ->where(fn ($w) => $w->whereNull('INF.INFBSUS')->orWhere('INF.INFBSUS', '<>', 'T'));
        if ($ctx['cliente'] !== null) {
            $q->where('INF.INFBVIS', 'T');
        }
    }

    /** PDF de cada informe: el documento más reciente de la carpeta de informes (10) enlazado a él. */
    private static function pdfs(array $informes): array
    {
        if ($informes === []) {
            return [];
        }
        $filas = DB::connection('dynamic')->table('DOCFAT')
            ->where('DIR2DEL', '')->where('DIR2COD', 10)
            ->where(fn ($w) => self::whereClaves($w, $informes, 'DEL3COD', 'INF2SER', 'INF2COD'))
            ->orderByDesc('FAT1COD')
            ->get(['DEL3COD', 'FAT1COD', 'FATCNOM', 'FATCNOC', 'FATCTIP', 'FATBZIP', 'VER2COD', 'INF2SER', 'INF2COD']);

        $out = [];
        foreach ($filas as $d) {
            $out[self::clave([(string) $d->DEL3COD, (string) $d->INF2SER, (int) $d->INF2COD])] ??= $d;
        }

        return $out;
    }

    /** Técnicas de la operación con los campos permitidos y las columnas que salen en el informe. */
    private static function resultados(array $ctx, string $del, string $ser, int $cod): array
    {
        $db = DB::connection('dynamic');
        $tecnicas = $db->table('LABRES')
            ->where('OPE3DEL', $del)->where('OPE3SER', $ser)->where('OPE3COD', $cod)
            ->orderBy('RESNORD')->get();

        $columnas = $db->table('LABCOR as COR')
            ->leftJoin('LABMAR as MAR', function ($j) {
                $j->on('MAR.DEL3COD', '=', 'COR.MAR2DEL')->on('MAR.MAR1COD', '=', 'COR.MAR2COD');
            })
            ->where('COR.OPE3DEL', $del)->where('COR.OPE3SER', $ser)->where('COR.OPE3COD', $cod)
            ->where('COR.CORBINF', 'T')->where('COR.CORBACT', 'T')
            ->orderBy('COR.COR1COD')
            ->get(['COR.TEC3DEL', 'COR.TEC3COD', 'COR.CORCVAL', 'COR.CORCTIT', 'MAR.MARCDES', 'MAR.MARCSUS',
                'MAR.MARNCOF', 'MAR.MARNCOB', 'MAR.MARCESF'])
            ->groupBy(fn ($c) => $c->TEC3DEL."\x1B".$c->TEC3COD);

        $out = [];
        foreach ($tecnicas as $t) {
            $tecnica = ['nombre' => (string) ($t->RESCNOI ?: $t->RESCNOM ?: $t->TEC3COD)];
            foreach (self::CAMPOS_RESULTADOS as $nombre => $campo) {
                if (! self::permitido($ctx, $campo)) {
                    continue;
                }
                $valor = $t->{$campo} ?? null;
                $tecnica[$nombre] = $campo === 'RESDACR' ? $valor !== null : ($valor === null || $valor === '' ? null : (string) $valor);
            }
            $tecnica['valores'] = ($columnas[$t->TEC3DEL."\x1B".$t->TEC3COD] ?? collect())->map(function ($c) {
                $marca = $c->MARCDES === null ? null : [
                    'nombre' => (string) $c->MARCDES,
                    'color'  => self::color($c->MARNCOF),
                    'fondo'  => self::color($c->MARNCOB),
                    'estilo' => self::ESTILOS[(string) $c->MARCESF] ?? null,
                ];
                $valor = trim((string) ($c->MARCSUS ?? '')) !== '' ? (string) $c->MARCSUS : (string) ($c->CORCVAL ?? '');

                return ['titulo' => (string) ($c->CORCTIT ?? ''), 'valor' => $valor, 'marca' => $marca];
            })->values()->all();
            $out[] = $tecnica;
        }

        return $out;
    }

    private static function marcarVistos(array $informes): void
    {
        $informes = array_values(array_filter($informes));
        if ($informes === [] || ! self::conVisto()) {
            return;
        }
        DB::connection('dynamic')->table('LABINF')
            ->where(fn ($w) => self::whereClaves($w, $informes, 'DEL3COD', 'INF1SER', 'INF1COD'))
            ->where(fn ($w) => $w->whereNull('INFBVIC')->orWhere('INFBVIC', '<>', 'T'))
            ->update(['INFBVIC' => 'T']);
    }

    /** ¿Existe LABINF.INFBVIC? (bases anteriores a 2.4 no la tienen) */
    private static function conVisto(): bool
    {
        static $cache = [];
        $bd = (string) DB::connection('dynamic')->getDatabaseName();

        return $cache[$bd] ??= Schema::connection('dynamic')->hasColumn('LABINF', 'INFBVIC');
    }

    // --- Utilidades -----------------------------------------------------------------------------

    private static function whereClaves($w, array $claves, string $cDel, string $cSer, string $cCod): void
    {
        foreach ($claves as [$del, $ser, $cod]) {
            $w->orWhere(fn ($o) => $o->where($cDel, $del)->where($cSer, $ser)->where($cCod, $cod));
        }
    }

    private static function clave(array $clave): string
    {
        return implode("\x1B", $clave);
    }

    /** Lista de campos de un perfil («A;B;C;») como conjunto, sin las longitudes («#ancho»). */
    private static function lista(string $lista): array
    {
        $out = [];
        foreach (explode(';', $lista) as $campo) {
            $campo = trim(explode('#', $campo)[0]);
            if ($campo !== '') {
                $out[$campo] = true;
            }
        }

        return $out;
    }

    /** Fecha de la BD en ISO 8601 sin zona (como la guarda Veolab). */
    private static function fecha(string $valor): ?string
    {
        $t = strtotime($valor);

        return $t === false ? null : date('Y-m-d\TH:i:s', $t);
    }

    /** Color de Visual Basic (BGR, -1 = automático) a #rrggbb. */
    private static function color($valor): ?string
    {
        if ($valor === null || (int) $valor < 0) {
            return null;
        }
        $c = (int) $valor;

        return sprintf('#%02x%02x%02x', $c & 0xFF, ($c >> 8) & 0xFF, ($c >> 16) & 0xFF);
    }
}
