<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\ResultadoController;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Resultados de Veolab Web (/api/web/resultados): la hoja de trabajo del personal del
 * laboratorio para introducir resultados desde el móvil o la tableta.
 *
 * Una fila es una técnica de una operación (LABRES) con sus celdas (LABCOR). La hoja se elige
 * con filtros (por introducir, estados, parámetro, sección, operación, mías) y la web la agrupa por parámetro
 * o por muestra. El cálculo es siempre el de la API (ResultadoController::aplicar, el mismo que
 * graba FichaResultados): «calcular» aplica lo tecleado sin grabar y devuelve cómo quedarían las
 * filas (fórmulas, marcas, sustituciones, fechas); «guardar» lo graba.
 *
 * Permisos como Resultados de Veolab: funcionalidad LAB_RES (lectura o escritura) y sus
 * especiales: 1 y 3 todas las operaciones, 2 y 4 las técnicas del empleado del usuario
 * (vinculadas), 5 y 6 las de las secciones de sus departamentos. Nunca clientes. Delegación de la
 * operación la del usuario o la común, estados del perfil (PERNESD–PERNESH) y sin anuladas.
 */
class VeolabWebResultados
{
    /** Filas como mucho en una hoja (protección; la web pide afinar los filtros). */
    public const MAXIMO_FILAS = 300;

    /** Filas por tanda de la hoja: el resto, con «Cargar más» (desde) */
    public const POR_TANDA = 50;

    /** Muestras como mucho en un lote (las leídas o buscadas para trabajar juntas) */
    public const MAXIMO_LOTE = 50;

    /** Operaciones como mucho en un cálculo o un guardado. */
    public const MAXIMO_OPERACIONES = 50;

    /** Tipo de columna de Veolab (LABCOT.COTCTIP) => tipo de la web. */
    private const TIPOS = ['N' => 'numero', 'T' => 'texto', 'F' => 'fecha', 'H' => 'hora', 'C' => 'casilla'];

    /**
     * Estados de la operación que enseña Resultados de Veolab con el panel de búsqueda cerrado:
     * Preparada, Iniciada y Finalizada (Recepción lleva hasta Preparada; Informes, desde Finalizada).
     */
    public const ESTADOS_PREDETERMINADOS = [2, 3, 4];

    // --- Contexto -------------------------------------------------------------------------------

    /** Lo que puede hacer el usuario (fila de ACCUSU), o null si no tiene acceso a Resultados. */
    public static function contexto(object $usuario): ?array
    {
        if ((int) ($usuario->USUNTIP ?? 1) === 1) {
            return null;
        }
        $db = DB::connection('dynamic');
        $perfilDel = (string) ($usuario->PER2DEL ?? '');
        $perfilCod = (int) ($usuario->PER2COD ?? 0);
        $valor = (int) ($db->table('ACCPYF')->where('DEL3COD', $perfilDel)->where('PER3COD', $perfilCod)
            ->where('FUN3COD', 'LAB_RES')->value('PYFNACC') ?? 0);
        $acceso = VeolabPermissions::access($valor);
        if ($acceso === null) {
            return null;
        }

        // Resultados.frm / FichaResultados.EstadoControles (intAccesoOperaciones)
        $especial = fn (int $n) => ($valor & (VeolabPermissions::ESPECIAL1 << ($n - 1))) !== 0;
        $alcance = match (true) {
            $especial(1) || $especial(3) => 'todas',
            $especial(2) || $especial(4) => 'vinculadas',
            $especial(5) || $especial(6) => 'departamento',
            default => 'todas',
        };
        $empleado = (int) ($usuario->EMP2COD ?? 0) > 0 ? [(string) $usuario->EMP2DEL, (int) $usuario->EMP2COD] : null;
        $perfil = VeolabEsquema::tieneTabla('ACCPER')
            ? $db->table('ACCPER')->where('DEL3COD', $perfilDel)->where('PER1COD', $perfilCod)->first(['PERNESD', 'PERNESH'])
            : null;

        return [
            'escribe' => $acceso === 'E',
            'alcance' => $alcance,
            'empleado' => $empleado,
            'departamentos' => $alcance === 'departamento' ? self::departamentos($empleado) : [],
            'estado_desde' => (int) ($perfil->PERNESD ?? 0),
            'estado_hasta' => (int) ($perfil->PERNESH ?? 0),
            'estados' => self::estadosPermitidos((int) ($perfil->PERNESD ?? 0), (int) ($perfil->PERNESH ?? 0)),
            'delegacion' => (string) $usuario->DEL3COD,
            // Clientes asociados al empleado (GRHCLI) o null si no tiene: Resultados.frm solo lista las
            // operaciones que pasan SES_ClienteAsociado (las de esos clientes y las que no tienen cliente)
            'asociados' => VeolabWebInformes::asociados($usuario),
            'usuario' => [(string) $usuario->DEL3COD, (string) $usuario->USU1COD],
            'actor' => 'Veolab Web: '.(trim((string) ($usuario->USUCNOM ?? '')) ?: (string) $usuario->USU1COD),
            // «Ver modificaciones» de FichaResultados: con acceso a la auditoría (ACC_AUD)
            'auditoria' => VeolabPermissions::access((int) ($db->table('ACCPYF')->where('DEL3COD', $perfilDel)
                ->where('PER3COD', $perfilCod)->where('FUN3COD', 'ACC_AUD')->value('PYFNACC') ?? 0)) !== null,
        ];
    }

    /** Estados de operación (0 Registrada … 7 Archivada) dentro del intervalo del perfil (PERNESD–PERNESH). */
    private static function estadosPermitidos(int $desde, int $hasta): array
    {
        return range(max(0, $desde), $hasta > 0 ? min(7, $hasta) : 7);
    }

    /**
     * Los estados con los que se filtra, como las casillas de estado de Resultados de Veolab: los
     * elegidos («2,3,4») dentro de los del perfil; sin elegir o si ninguno es del perfil (la web
     * los recuerda en el dispositivo, que puede usar otra cuenta), los de Veolab (Preparada,
     * Iniciada y Finalizada) o, si el perfil no llega a ninguno de ellos, todos los del perfil.
     */
    public static function estadosElegidos(array $ctx, ?string $elegidos): array
    {
        $predeterminados = array_values(array_intersect(self::ESTADOS_PREDETERMINADOS, $ctx['estados'])) ?: $ctx['estados'];
        $validos = array_values(array_intersect($ctx['estados'], array_map('intval', array_filter(explode(',', (string) $elegidos), 'is_numeric'))));

        return $validos ?: $predeterminados;
    }

    /** Solo las operaciones en esos estados (ninguno: ninguna operación). */
    private static function enEstados(Builder $q, array $estados): Builder
    {
        return $estados === [] ? $q->whereRaw('1 = 0') : $q->whereIn('OPE.OPENEST', $estados);
    }

    /** Departamentos de los cargos del empleado (GRHEYC → GRHCAR), [[del, cod]...]. */
    private static function departamentos(?array $empleado): array
    {
        if ($empleado === null) {
            return [];
        }

        return DB::connection('dynamic')->table('GRHEYC as EYC')
            ->join('GRHCAR as CAR', fn ($j) => $j->on('CAR.DEL3COD', '=', 'EYC.CAR3DEL')->on('CAR.CAR1COD', '=', 'EYC.CAR3COD'))
            ->where('EYC.EMP3DEL', $empleado[0])->where('EYC.EMP3COD', $empleado[1])
            ->whereNotNull('CAR.DEP2COD')->where('CAR.DEP2COD', '<>', 0)
            ->distinct()->get(['CAR.DEP2DEL', 'CAR.DEP2COD'])
            ->map(fn ($d) => [(string) ($d->DEP2DEL ?? ''), (int) $d->DEP2COD])->all();
    }

    // --- Consultas ------------------------------------------------------------------------------

    /** Técnicas de operaciones que el usuario puede ver (LABRES as RES, LABOPE as OPE, LABSEC as SEC). */
    private static function visibles(array $ctx): Builder
    {
        $q = DB::connection('dynamic')->table('LABRES as RES')
            ->join('LABOPE as OPE', fn ($j) => $j->on('OPE.DEL3COD', '=', 'RES.OPE3DEL')
                ->on('OPE.OPE1SER', '=', 'RES.OPE3SER')->on('OPE.OPE1COD', '=', 'RES.OPE3COD'))
            ->leftJoin('LABSEC as SEC', fn ($j) => $j->on('SEC.DEL3COD', '=', 'RES.SEC2DEL')->on('SEC.SEC1COD', '=', 'RES.SEC2COD'))
            ->where(fn ($w) => $w->whereNull('OPE.OPEBANU')->orWhere('OPE.OPEBANU', '<>', 'T'));
        if ($ctx['delegacion'] !== '') {
            $q->whereIn('OPE.DEL3COD', [$ctx['delegacion'], '']);
        }
        if (($ctx['asociados'] ?? null) !== null) {
            // Como el escritorio (y Informes): las de sus clientes asociados y las que no tienen cliente
            $q->where(function ($w) use ($ctx) {
                $w->whereNull('OPE.CLI2COD')->orWhere('OPE.CLI2COD', '');
                foreach ($ctx['asociados'] as [$del, $cod]) {
                    $w->orWhere(fn ($o) => $o->where('OPE.CLI2DEL', $del)->where('OPE.CLI2COD', $cod));
                }
            });
        }
        if ($ctx['estado_desde'] > 0) {
            $q->where('OPE.OPENEST', '>=', $ctx['estado_desde']);
        }
        if ($ctx['estado_hasta'] > 0) {
            $q->where('OPE.OPENEST', '<=', $ctx['estado_hasta']);
        }
        if ($ctx['alcance'] === 'vinculadas') {
            if ($ctx['empleado'] === null) {
                $q->whereRaw('1 = 0');
            } else {
                $q->where('RES.EMP2DEL', $ctx['empleado'][0])->where('RES.EMP2COD', $ctx['empleado'][1]);
            }
        } elseif ($ctx['alcance'] === 'departamento') {
            // FichaResultados: las secciones de sus departamentos; sin ninguno (sin cargo o cargos sin
            // departamento), solo las secciones que no son de ningún departamento
            if ($ctx['departamentos'] === []) {
                $q->where(fn ($w) => $w->whereNull('SEC.DEP2COD')->orWhere('SEC.DEP2COD', 0));
            } else {
                $q->where(function ($w) use ($ctx) {
                    foreach ($ctx['departamentos'] as [$del, $cod]) {
                        $w->orWhere(fn ($o) => $o->where('SEC.DEP2DEL', $del)->where('SEC.DEP2COD', $cod));
                    }
                });
            }
        }

        return $q;
    }

    /**
     * Solo técnicas por introducir: con alguna celda editable vacía (las casillas siempre tienen
     * valor), lo que falta para que Veolab dé la técnica por finalizada (MarcarFechas). El estado
     * de la operación es otro filtro (enEstados).
     */
    private static function pendientes(Builder $q): Builder
    {
        return $q->whereExists(function ($e) {
            $e->select(DB::raw(1))->from('LABCOR as PCO')
                ->leftJoin('LABCOT as PCT', fn ($j) => $j->on('PCT.TEC3DEL', '=', 'PCO.TEC3DEL')
                    ->on('PCT.TEC3COD', '=', 'PCO.TEC3COD')->on('PCT.COT1COD', '=', 'PCO.COR1COD'))
                ->whereColumn('PCO.OPE3DEL', 'RES.OPE3DEL')->whereColumn('PCO.OPE3SER', 'RES.OPE3SER')
                ->whereColumn('PCO.OPE3COD', 'RES.OPE3COD')->whereColumn('PCO.TEC3DEL', 'RES.TEC3DEL')
                ->whereColumn('PCO.TEC3COD', 'RES.TEC3COD')
                ->where('PCO.CORBACT', 'T')->where('PCO.CORBEDI', 'T')
                ->where(fn ($w) => $w->whereNull('PCT.COTCTIP')->orWhere('PCT.COTCTIP', '<>', 'C'))
                ->where(fn ($w) => $w->whereNull('PCO.CORCVAL')->orWhere('PCO.CORCVAL', ''));
        });
    }

    /**
     * GET /api/web/resultados/filtros: la lista de trabajo. Lo que puede hacer, los parámetros de
     * todo lo que ve (con sus pendientes) según la sección y la recepción elegidas, las secciones
     * y el intervalo de estados de su perfil, que en Veolab también limita la lista de Resultados.
     * Null si la sección no es válida.
     */
    public static function filtros(array $ctx, array $f = []): ?array
    {
        $seccion = null;
        if (($f['seccion'] ?? null) !== null) {
            $seccion = self::decodificar($f['seccion']);
            if (! is_array($seccion) || count($seccion) !== 2) {
                return null;
            }
        }
        $estados = self::estadosElegidos($ctx, $f['estados'] ?? null);
        $base = function () use ($ctx, $f, $seccion, $estados) {
            $q = self::enEstados(self::recepcion(self::visibles($ctx), $f['recepcion'] ?? null), $estados);
            if ($seccion !== null) {
                $q->where('RES.SEC2DEL', (string) $seccion[0])->where('RES.SEC2COD', (int) $seccion[1]);
            }

            return $q;
        };

        // Con el icono de su sección (SECNICO: el color de la bola de Veolab), si está acreditado
        // (RESDACR), su unidad, su sección (para agruparlos) y la recepción más antigua (OPETREP)
        $porParametro = fn (Builder $q) => $q->groupBy('RES.TEC3DEL', 'RES.TEC3COD')->limit(1000)
            ->get(['RES.TEC3DEL', 'RES.TEC3COD', DB::raw('MAX(RES.RESCNOM) as nombre'), DB::raw('COUNT(*) as n'),
                DB::raw('MAX(SEC.SECNICO) as icono'), DB::raw('MAX(RES.RESDACR) as acreditado'), DB::raw('MAX(RES.RESCUNI) as unidad'),
                DB::raw('MAX(SEC.SECCDES) as seccion'), DB::raw('MIN(OPE.OPETREP) as antigua')]);
        $pendientes = $porParametro(self::pendientes($base()))
            ->mapWithKeys(fn ($p) => [self::id([(string) $p->TEC3DEL, (string) $p->TEC3COD]) => ['n' => (int) $p->n, 'antigua' => self::fecha($p->antigua)]]);
        // De lo pendiente, cuánto es de muestras urgentes (OPEBURG)
        $urgentes = self::pendientes($base())->where('OPE.OPEBURG', 'T')->groupBy('RES.TEC3DEL', 'RES.TEC3COD')->limit(1000)
            ->get(['RES.TEC3DEL', 'RES.TEC3COD', DB::raw('COUNT(*) as n')])
            ->mapWithKeys(fn ($p) => [self::id([(string) $p->TEC3DEL, (string) $p->TEC3COD]) => (int) $p->n]);
        $parametros = $porParametro($base())
            ->map(fn ($p) => ['id' => $id = self::id([(string) $p->TEC3DEL, (string) $p->TEC3COD]),
                'nombre' => trim((string) $p->nombre) ?: (string) $p->TEC3COD, 'pendientes' => $pendientes[$id]['n'] ?? 0,
                // Recepción de la muestra pendiente que más lleva esperando (null sin pendientes)
                'antigua' => $pendientes[$id]['antigua'] ?? null,
                'urgentes' => $urgentes[$id] ?? 0,
                'unidad' => trim((string) $p->unidad) ?: null, 'seccion' => trim((string) $p->seccion) ?: null,
                'icono' => $p->icono === null ? null : (int) $p->icono, 'acreditado' => $p->acreditado !== null && $p->acreditado !== ''])
            ->sortBy(fn ($p) => mb_strtolower($p['nombre']))->values()->all();

        $porSeccion = fn (Builder $q) => $q->whereNotNull('RES.SEC2COD')->where('RES.SEC2COD', '<>', 0)
            ->groupBy('RES.SEC2DEL', 'RES.SEC2COD')->limit(300)
            ->get(['RES.SEC2DEL', 'RES.SEC2COD', DB::raw('MAX(SEC.SECCDES) as nombre'), DB::raw('COUNT(*) as n'), DB::raw('MAX(SEC.SECNICO) as icono')]);
        $idSeccion = fn ($x) => self::id([(string) ($x->SEC2DEL ?? ''), (int) $x->SEC2COD]);
        $conRecepcion = fn () => self::enEstados(self::recepcion(self::visibles($ctx), $f['recepcion'] ?? null), $estados);
        $pendientesSeccion = $porSeccion(self::pendientes($conRecepcion()))->mapWithKeys(fn ($x) => [$idSeccion($x) => (int) $x->n]);
        $secciones = $porSeccion($conRecepcion())
            ->map(fn ($x) => ['id' => $id = $idSeccion($x),
                'nombre' => trim((string) $x->nombre) ?: (string) $x->SEC2COD, 'pendientes' => $pendientesSeccion[$id] ?? 0,
                'icono' => $x->icono === null ? null : (int) $x->icono])
            ->sortBy(fn ($x) => mb_strtolower($x['nombre']))->values()->all();

        $limitados = $ctx['estado_desde'] > 0 || $ctx['estado_hasta'] > 0;

        return [
            'escribe' => $ctx['escribe'],
            'alcance' => $ctx['alcance'],
            'pendientes' => self::pendientes($base())->count(),
            // De ellos, los de muestras urgentes
            'urgentes' => self::pendientes($base())->where('OPE.OPEBURG', 'T')->count(),
            // Intervalo de estados de operación del perfil (ACCPER.PERNESD/PERNESH); null sin límite
            'estados' => $limitados ? ['desde' => max(0, $ctx['estado_desde']),
                'hasta' => $ctx['estado_hasta'] > 0 ? $ctx['estado_hasta'] : 7] : null,
            // Los estados que puede elegir (los del perfil), los que se eligen sin decir nada y los aplicados
            'estados_permitidos' => $ctx['estados'],
            'estados_predeterminados' => self::estadosElegidos($ctx, null),
            'estados_elegidos' => $estados,
            'parametros' => $parametros,
            'secciones' => $secciones,
        ];
    }

    /** Solo las operaciones recibidas hoy o en los últimos 7 días (OPETREP); sin elegir, todas. */
    private static function recepcion(Builder $q, ?string $recepcion): Builder
    {
        $desde = match ($recepcion) {
            'hoy' => now()->startOfDay(),
            'semana' => now()->startOfDay()->subDays(6),
            default => null,
        };
        if ($desde !== null) {
            $q->where('OPE.OPETREP', '>=', $desde->format('Y-m-d H:i:s'));
        }

        return $q;
    }

    /**
     * GET /api/web/resultados/hoja: las filas de un parámetro o de un lote de muestras (ids), con
     * los filtros de sección, recepción y estados (estos dos, sin lote: las muestras elegidas salen
     * en cualquier estado); solo las técnicas por introducir salvo «todas» (también las completas).
     * Por tandas de POR_TANDA, de la recepción más antigua a la más reciente (las urgentes
     * primero) o, con lote, en el orden en que se eligieron: «desde» es la posición de la siguiente. Del lote se devuelve también cada muestra, aunque no tenga filas.
     * Null si algún id no es válido.
     */
    public static function hoja(array $ctx, array $filtros): ?array
    {
        $q = self::visibles($ctx);
        $lote = [];
        foreach (array_slice($filtros['operaciones'] ?? [], 0, self::MAXIMO_LOTE) as $id) {
            $op = self::claveOperacion((string) $id);
            if ($op === null) {
                return null;
            }
            $lote[self::clave($op)] = $op;
        }
        $lote = array_values($lote);
        if ($lote !== []) {
            $q->where(fn ($w) => self::whereOperaciones($w, $lote, 'RES'));
        }
        if (! ($filtros['todas'] ?? false)) {
            self::pendientes($q);
        }
        if (($filtros['parametro'] ?? null) !== null) {
            $tec = self::decodificar($filtros['parametro']);
            if (! is_array($tec) || count($tec) !== 2) {
                return null;
            }
            $q->where('RES.TEC3DEL', (string) $tec[0])->where('RES.TEC3COD', (string) $tec[1]);
        }
        if (($filtros['seccion'] ?? null) !== null) {
            $sec = self::decodificar($filtros['seccion']);
            if (! is_array($sec) || count($sec) !== 2) {
                return null;
            }
            $q->where('RES.SEC2DEL', (string) $sec[0])->where('RES.SEC2COD', (int) $sec[1]);
        }
        if ($lote === []) {
            self::recepcion($q, $filtros['recepcion'] ?? null);
            self::enEstados($q, self::estadosElegidos($ctx, $filtros['estados'] ?? null));
        }
        if ($filtros['mias'] ?? false) {
            if ($ctx['empleado'] === null) {
                $q->whereRaw('1 = 0');
            } else {
                $q->where('RES.EMP2DEL', $ctx['empleado'][0])->where('RES.EMP2COD', $ctx['empleado'][1]);
            }
        }

        $desde = max(0, (int) ($filtros['desde'] ?? 0));
        if ($lote !== []) {
            // El lote, en el orden en que se eligieron sus muestras (la gradilla que se va leyendo)
            $casos = [];
            $valores = [];
            foreach ($lote as $n => $op) {
                $casos[] = "WHEN RES.OPE3DEL = ? AND RES.OPE3SER = ? AND RES.OPE3COD = ? THEN {$n}";
                array_push($valores, $op[0], $op[1], $op[2]);
            }
            $q->orderByRaw('CASE '.implode(' ', $casos).' ELSE '.count($lote).' END', $valores);
        } else {
            // Sin lote, las urgentes primero (el filtro «Urgentes» de Resultados de Veolab)
            $q->orderByRaw("CASE WHEN OPE.OPEBURG = 'T' THEN 0 ELSE 1 END");
        }
        $tecnicas = $q->orderBy('OPE.OPETREP')->orderBy('OPE.DEL3COD')->orderBy('OPE.OPE1SER')->orderBy('OPE.OPE1COD')
            ->orderBy('RES.RESNORD')
            ->offset($desde)->limit(self::POR_TANDA + 1)
            ->get(self::CAMPOS);
        $hayMas = $tecnicas->count() > self::POR_TANDA;

        return [
            'filas' => self::filas($ctx, $tecnicas->take(self::POR_TANDA)->all()),
            'hay_mas' => $hayMas,
            'siguiente' => $hayMas ? $desde + self::POR_TANDA : null,
            'lote' => self::muestras($ctx, $lote),
        ];
    }

    /**
     * GET /api/web/resultados/buscar?texto=: muestras que puede ver por su número (26-67 o 67),
     * su etiqueta, su referencia, su descripción o el cliente; las 20 más recientes.
     */
    public static function buscar(array $ctx, string $texto): array
    {
        $texto = trim($texto);
        if ($texto === '' || (mb_strlen($texto) < 2 && ! ctype_digit($texto))) {
            return ['muestras' => []];
        }
        // Sin comodines de LIKE (en SQL Server, también los corchetes)
        $limpio = trim(str_replace(['%', '_', '[', ']', '\\'], ' ', $texto));
        $q = self::visibles($ctx)
            ->leftJoin('SINCLI as CLI', fn ($j) => $j->on('CLI.DEL3COD', '=', 'OPE.CLI2DEL')->on('CLI.CLI1COD', '=', 'OPE.CLI2COD'))
            ->where(function ($w) use ($texto, $limpio) {
                if (mb_strlen($limpio) >= 2) {
                    $like = '%'.$limpio.'%';
                    $w->orWhere('OPE.OPECREF', 'like', $like)->orWhere('OPE.OPECDES', 'like', $like)->orWhere('CLI.CLICNOM', 'like', $like);
                }
                if (preg_match('/^([A-Za-z0-9]*)\s*[-\/]\s*(\d{1,9})$/', $texto, $m)) {
                    $w->orWhere(fn ($o) => $o->where('OPE.OPE1SER', $m[1])->where('OPE.OPE1COD', (int) $m[2]));
                } elseif (ctype_digit($texto) && strlen($texto) <= 9) {
                    $w->orWhere('OPE.OPE1COD', (int) $texto);
                }
                $leida = VeolabLabels::operationFromReading($texto);
                if ($leida !== null) {
                    $w->orWhere(fn ($o) => $o->where('OPE.DEL3COD', $leida['delegacion'])->where('OPE.OPE1SER', $leida['serie'])
                        ->where('OPE.OPE1COD', $leida['codigo']));
                }
            });
        $ops = $q->distinct()->orderByDesc('OPE.OPETREP')->limit(20)
            ->get(['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD', 'OPE.OPETREP'])
            ->map(fn ($o) => [(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD])->all();

        return ['muestras' => self::muestras($ctx, $ops)];
    }

    /**
     * GET /api/web/resultados/muestras: las muestras con algo por introducir (con la sección, la
     * recepción y los estados elegidos), con cuántos parámetros les faltan, para elegirlas de una
     * lista. Por tandas, de la recepción más antigua a la más reciente. Con «todas», también las
     * completas y de la más reciente a la más antigua, como el listado de Resultados de Veolab. Null si la
     * sección no es válida.
     */
    public static function muestrasPendientes(array $ctx, array $f): ?array
    {
        $todas = (bool) ($f['todas'] ?? false);
        $filtrar = function (Builder $q) use ($f): ?Builder {
            if (($f['seccion'] ?? null) !== null) {
                $sec = self::decodificar($f['seccion']);
                if (! is_array($sec) || count($sec) !== 2) {
                    return null;
                }
                $q->where('RES.SEC2DEL', (string) $sec[0])->where('RES.SEC2COD', (int) $sec[1]);
            }

            return $q;
        };
        $estados = self::estadosElegidos($ctx, $f['estados'] ?? null);
        $base = fn () => self::enEstados(self::recepcion(self::visibles($ctx), $f['recepcion'] ?? null), $estados);
        $q = $filtrar($todas ? $base() : self::pendientes($base()));
        if ($q === null) {
            return null;
        }
        $desde = max(0, (int) ($f['desde'] ?? 0));
        $q->groupBy('OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD');
        if (! $todas) {
            // Las urgentes primero, como en la hoja
            $q->orderByRaw("MAX(CASE WHEN OPE.OPEBURG = 'T' THEN 1 ELSE 0 END) DESC");
        }
        $grupos = $q->orderBy(DB::raw('MIN(OPE.OPETREP)'), $todas ? 'desc' : 'asc')
            ->orderBy('OPE.DEL3COD')->orderBy('OPE.OPE1SER')->orderBy('OPE.OPE1COD', $todas ? 'desc' : 'asc')
            ->offset($desde)->limit(self::POR_TANDA + 1)
            ->get(['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD', DB::raw('COUNT(*) as n')]);
        $hayMas = $grupos->count() > self::POR_TANDA;
        $grupos = $grupos->take(self::POR_TANDA);
        $ops = $grupos->map(fn ($o) => [(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD])->all();
        $cuenta = $todas && $ops !== []
            // Con todas, lo que les falta se cuenta aparte (solo las de esta tanda)
            ? $filtrar(self::pendientes($base()))->where(fn ($w) => self::whereOperaciones($w, $ops, 'RES'))
                ->groupBy('OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD')
                ->get(['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD', DB::raw('COUNT(*) as n')])
            : $grupos;
        $pendientes = $cuenta->mapWithKeys(fn ($o) => [self::id([(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD]) => (int) $o->n]);

        return [
            'muestras' => array_map(fn ($m) => $m + ['pendientes' => $pendientes[$m['id']] ?? 0], self::muestras($ctx, $ops)),
            'siguiente' => $hayMas ? $desde + self::POR_TANDA : null,
        ];
    }

    /** Código, cliente, descripción, referencia, fechas y estado de unas operaciones (las que ve), en su orden. */
    private static function muestras(array $ctx, array $ops): array
    {
        if ($ops === []) {
            return [];
        }
        $filas = self::visibles($ctx)->where(fn ($w) => self::whereOperaciones($w, $ops, 'RES'))->distinct()
            ->get(['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD', 'OPE.OPECREF', 'OPE.OPECDES', 'OPE.CLI2DEL', 'OPE.CLI2COD', 'OPE.OPETREP',
                'OPE.OPEDINI', 'OPE.OPEDFIN', 'OPE.OPENEST', 'OPE.OPEBURG'])
            ->keyBy(fn ($o) => self::clave([(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD]));
        $clientes = self::nombres('SINCLI', 'CLI1COD', 'CLICNOM', $filas->map(fn ($o) => [(string) $o->CLI2DEL, (string) $o->CLI2COD])->values()->all());
        $out = [];
        foreach ($ops as $op) {
            $o = $filas[self::clave($op)] ?? null;
            if ($o === null) {
                continue;
            }
            $out[] = [
                'id' => self::id($op),
                'codigo' => VeolabCodes::format('LABOPE', (string) $op[2], $op[0], $op[1]),
                'cliente' => $clientes[self::clave([(string) $o->CLI2DEL, (string) $o->CLI2COD])] ?? null,
                'descripcion' => self::texto($o->OPECDES),
                'referencia' => self::texto($o->OPECREF),
                'recepcion' => self::fecha($o->OPETREP),
                'inicio' => self::fecha($o->OPEDINI),
                'fin' => self::fecha($o->OPEDFIN),
                'estado' => (int) $o->OPENEST,
                'urgente' => (string) ($o->OPEBURG ?? '') === 'T',
            ];
        }

        return $out;
    }

    /**
     * GET /api/web/resultados/lectura?codigo=: la operación de una etiqueta o código de barras
     * leído (de la operación o una etiqueta genérica ligada) o tecleado (su número).
     */
    /**
     * GET /api/web/resultados/opciones: lo que ofrece el detalle de una fila, como FichaResultados.
     * Las marcas para marcar a mano (LABMAR sin dar de baja, comunes o de la delegación del usuario)
     * y los analistas (GRHEMP analistas y en activo, igual), y si se puede ver el historial.
     */
    public static function opciones(array $ctx): array
    {
        $db = DB::connection('dynamic');
        $deDelegacion = fn ($q) => $ctx['delegacion'] === ''
            ? $q : $q->where(fn ($w) => $w->where('DEL3COD', '')->orWhere('DEL3COD', $ctx['delegacion']));
        $marcas = $deDelegacion($db->table('LABMAR'))
            ->where(fn ($w) => $w->whereNull('MARBBAJ')->orWhere('MARBBAJ', '<>', 'T'))
            ->orderBy('MARCDES')->get(['DEL3COD', 'MAR1COD', 'MARCDES', 'MARCSUS', 'MARNCOF', 'MARNCOB', 'MARCESF']);
        $analistas = $deDelegacion($db->table('GRHEMP'))
            ->where('EMPBANA', 'T')
            ->where(fn ($w) => $w->whereNull('EMPBBAJ')->orWhere('EMPBBAJ', '<>', 'T'))
            ->orderBy('EMPCNOM')->get(['DEL3COD', 'EMP1COD', 'EMPCNOM']);
        // Los dictámenes de la muestra (ConstruirListaDictamenes): de su delegación o comunes y sin los de baja
        $dictamenes = VeolabEsquema::tieneTabla('LABDIC') ? $deDelegacion($db->table('LABDIC'))
            ->where(fn ($w) => $w->whereNull('DICBBAJ')->orWhere('DICBBAJ', '<>', 'T'))
            ->orderBy('DICCDES')->get(['DEL3COD', 'DIC1COD', 'DICCDES']) : collect();

        return [
            'marcas' => $marcas->map(fn ($m) => [
                'id' => self::id([(string) $m->DEL3COD, (int) $m->MAR1COD]),
                // Con valor de sustitución, marcar cambia también el valor (no en las casillas)
                'sustituye' => self::texto($m->MARCSUS),
            ] + VeolabWebInformes::marca($m))->values()->all(),
            'analistas' => $analistas->map(fn ($e) => [
                'id' => self::id([(string) $e->DEL3COD, (int) $e->EMP1COD]),
                'nombre' => trim((string) $e->EMPCNOM) ?: (string) $e->EMP1COD,
            ])->values()->all(),
            'dictamenes' => $dictamenes->map(fn ($d) => [
                'id' => self::id([(string) $d->DEL3COD, (int) $d->DIC1COD]),
                'nombre' => trim((string) $d->DICCDES) ?: (string) $d->DIC1COD,
            ])->values()->all(),
            'historial' => $ctx['auditoria'],
        ];
    }

    /**
     * GET /api/web/resultados/historial?fila=: las modificaciones de una fila (ACCAUD de LABRES con
     * «operación técnica» o «operación técnica columna», como «Ver modificaciones»), la más reciente
     * primero. null si no se ve la fila; exige ACC_AUD. Solo hay lo que Veolab audita (nivel 3).
     */
    public static function historial(array $ctx, string $fila): ?array
    {
        $clave = self::decodificar($fila);
        if (! $ctx['auditoria'] || ! is_array($clave) || count($clave) !== 5) {
            return null;
        }
        [$del, $ser, $cod, $tecDel, $tecCod] = [(string) $clave[0], (string) $clave[1], (int) $clave[2], (string) $clave[3], (string) $clave[4]];
        $tecnica = self::visibles($ctx)
            ->where('RES.OPE3DEL', $del)->where('RES.OPE3SER', $ser)->where('RES.OPE3COD', $cod)
            ->where('RES.TEC3DEL', $tecDel)->where('RES.TEC3COD', $tecCod)->first(['RES.TEC3COD']);
        if ($tecnica === null) {
            return null;
        }
        $db = DB::connection('dynamic');
        $prefijo = VeolabCodes::format('LABOPE', (string) $cod, $del, $ser).' '.VeolabCodes::format('LABTEC', $tecCod, $tecDel);
        $filas = $db->table('ACCAUD')
            ->where('AUDCTAB', 'LABRES')
            ->where(fn ($w) => $w->where('AUDCFIL', $prefijo)->orWhere('AUDCFIL', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefijo).' %'))
            ->orderByDesc('AUD1COD')->limit(200)
            ->get(['AUD1COD', 'AUDTFEC', 'AUDCFIL', 'AUDCCAM', 'AUDCVAM', 'AUDCVAA', 'SES2COD', 'DEL2COD']);

        // Quién: el usuario de la sesión (escritorio) o lo anotado por la API («Veolab Web: …»)
        $sesiones = $filas->isEmpty() ? collect() : $db->table('ACCSES as SES')
            ->leftJoin('ACCUSU as USU', fn ($j) => $j->on('USU.DEL3COD', '=', 'SES.DEL3COD')->on('USU.USU1COD', '=', 'SES.USU2COD'))
            ->whereIn('SES.SES1COD', $filas->pluck('SES2COD')->filter()->unique()->values())
            ->get(['SES.DEL3COD', 'SES.SES1COD', 'SES.SESCOBS', 'SES.USU2COD', 'USU.USUCNOM'])
            ->keyBy(fn ($s) => self::clave([(string) $s->DEL3COD, (int) $s->SES1COD]));
        $empleados = [];
        $columnas = ['LABRESRESTINI' => 'inicio', 'LABRESRESTFIN' => 'fin', 'LABRESEMP2COD' => 'analista', 'LABRESRESCOBS' => 'observaciones'];

        return ['cambios' => $filas->map(function ($a) use ($prefijo, $sesiones, $columnas, &$empleados, $db) {
            $resto = trim(substr((string) $a->AUDCFIL, strlen($prefijo)));
            $campo = $resto !== '' ? 'resultado' : ($columnas[(string) $a->AUDCCAM] ?? 'otro');
            $valor = self::texto($a->AUDCVAM);
            $anterior = self::texto($a->AUDCVAA);
            if ($campo === 'analista') {
                // «delegación código» del empleado
                $nombre = function (?string $v) use (&$empleados, $db) {
                    if ($v === null || ! preg_match('/^(.*?)\s*(\d+)$/', $v, $m) || (int) $m[2] === 0) {
                        return null;
                    }
                    $k = trim($m[1]).'|'.$m[2];

                    return $empleados[$k] ??= (trim((string) $db->table('GRHEMP')->where('DEL3COD', trim($m[1]))
                        ->where('EMP1COD', (int) $m[2])->value('EMPCNOM')) ?: $v);
                };
                [$valor, $anterior] = [$nombre($valor), $nombre($anterior)];
            }
            $sesion = $sesiones[self::clave([(string) ($a->DEL2COD ?? ''), (int) $a->SES2COD])] ?? null;
            $web = $sesion !== null && preg_match('/Veolab Web: (.+)$/u', (string) $sesion->SESCOBS, $m) ? trim($m[1]) : null;

            return [
                'fecha' => self::fecha($a->AUDTFEC),
                'quien' => $web ?? (trim((string) ($sesion->USUCNOM ?? '')) ?: self::texto($sesion->USU2COD ?? null)),
                'campo' => $campo,
                'letra' => $resto !== '' && ctype_digit($resto) ? VeolabResults::letter((int) $resto) : null,
                'titulo' => $campo === 'resultado' && (string) $a->AUDCCAM !== 'LABCORCORCVAL' ? self::texto($a->AUDCCAM) : null,
                'valor' => $valor,
                'anterior' => $anterior,
            ];
        })->values()->all()];
    }

    public static function lectura(array $ctx, string $codigo): ?array
    {
        $codigo = trim($codigo);
        $q = self::visibles($ctx);
        $leida = VeolabLabels::operationFromReading($codigo);
        if ($leida !== null) {
            $q->where('OPE.DEL3COD', $leida['delegacion'])->where('OPE.OPE1SER', $leida['serie'])->where('OPE.OPE1COD', $leida['codigo']);
        } elseif (ctype_digit($codigo) && strlen($codigo) <= 9) {
            $q->where('OPE.OPE1COD', (int) $codigo);
        } else {
            return null;
        }
        $ops = $q->distinct()->limit(2)->get(['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD']);
        // Tecleado, el número puede repetirse en varias series: entonces no se sabe cuál
        if ($ops->count() !== 1) {
            return null;
        }
        $op = $ops->first();
        $clave = [(string) $op->DEL3COD, (string) $op->OPE1SER, (int) $op->OPE1COD];

        return ['operacion' => self::id($clave)] + self::inicioAlLeer($ctx, $clave);
    }

    /**
     * Con «Fecha de inicio al leer el código de barras» (LABCON.CONBFIB), leer la etiqueta pone la
     * fecha y hora del servidor como inicio de los parámetros sin ella (FichaResultados.
     * ModificarFechasInicioBarras): como en Veolab, no se graba hasta «Guardar». Devuelve
     * `inicio` (aaaa-mm-ddThh:mm) y las `filas` [{id, operacion, tecnica}] editables sin inicio.
     */
    private static function inicioAlLeer(array $ctx, array $op): array
    {
        $db = DB::connection('dynamic');
        if (! $ctx['escribe'] || ! VeolabEsquema::tieneColumna('LABCON', 'CONBFIB')
            || (string) $db->table('LABCON')->where('CON1COD', 1)->value('CONBFIB') !== 'T') {
            return [];
        }
        $tecnicas = self::visibles($ctx)
            ->where('RES.OPE3DEL', $op[0])->where('RES.OPE3SER', $op[1])->where('RES.OPE3COD', $op[2])
            ->whereNull('RES.RESTINI')
            ->orderBy('RES.RESNORD')->get(self::CAMPOS)->all();
        $filas = array_values(array_filter(self::filas($ctx, $tecnicas), fn ($f) => $f['editable']));
        if ($filas === []) {
            return [];
        }

        return [
            'inicio' => now()->format('Y-m-d\TH:i'),
            'filas' => array_map(fn ($f) => ['id' => $f['id'], 'operacion' => $f['operacion']['id'], 'tecnica' => $f['parametro']['id']], $filas),
        ];
    }

    // --- Calcular y guardar ---------------------------------------------------------------------

    /**
     * POST /api/web/resultados/calcular: aplica lo tecleado (sin grabar) y devuelve cómo
     * quedarían las filas de cada operación, con los avisos o el error que daría al guardar.
     */
    public static function calcular(array $ctx, array $operaciones): array
    {
        $out = [];
        foreach ($operaciones as $entrada) {
            $out[] = self::procesar($ctx, $entrada, false);
        }

        return ['operaciones' => $out];
    }

    /**
     * POST /api/web/resultados/guardar: graba cada operación por separado (una que falla no
     * impide las demás). Si otro ha cambiado una celda que aquí también se cambia desde que se
     * leyó («originales»), esa operación no se graba y se devuelven los conflictos.
     */
    public static function guardar(array $ctx, array $operaciones): array
    {
        if (! $ctx['escribe']) {
            throw new BusinessRuleException('Tu usuario solo puede consultar los resultados');
        }
        $out = [];
        foreach ($operaciones as $entrada) {
            $out[] = self::procesar($ctx, $entrada, true);
        }

        return ['operaciones' => $out];
    }

    /** Calcula o graba una operación: {id, tecnicas: [{tecnica, valores, originales?, recalcular?}]}. */
    private static function procesar(array $ctx, array $entrada, bool $grabar): array
    {
        $id = (string) ($entrada['id'] ?? '');
        $op = self::claveOperacion($id);
        $resultado = ['id' => $id, 'guardada' => false, 'error' => null, 'conflictos' => [], 'avisos' => [], 'filas' => [], 'muestra' => null];
        if ($op === null) {
            return ['error' => 'Muestra no encontrada'] + $resultado;
        }

        // Solo técnicas que el usuario ve
        $visibles = self::visibles($ctx)
            ->where('RES.OPE3DEL', $op[0])->where('RES.OPE3SER', $op[1])->where('RES.OPE3COD', $op[2])
            ->get(['RES.TEC3DEL', 'RES.TEC3COD'])
            ->mapWithKeys(fn ($t) => [VeolabResults::key((string) $t->TEC3DEL, (string) $t->TEC3COD) => true])->all();
        if ($visibles === []) {
            return ['error' => 'Muestra no encontrada'] + $resultado;
        }

        $lineas = [];
        $originales = [];
        foreach ($entrada['tecnicas'] ?? [] as $t) {
            $tec = self::decodificar((string) ($t['tecnica'] ?? ''));
            if (! is_array($tec) || count($tec) !== 2 || ! isset($visibles[VeolabResults::key((string) $tec[0], (string) $tec[1])])) {
                return ['error' => 'Hay un parámetro que no está en la muestra o que no puedes ver'] + $resultado;
            }
            $linea = ['tecnica_delegacion' => (string) $tec[0], 'tecnica_codigo' => (string) $tec[1],
                'valores' => array_map(fn ($v) => $v === null ? '' : (string) $v, (array) ($t['valores'] ?? []))];
            if ($t['recalcular'] ?? false) {
                $linea['recalcular'] = 'T';
            }
            $detalle = self::detalle($t);
            if (is_string($detalle)) {
                return ['error' => $detalle] + $resultado;
            }
            $lineas[] = $linea + $detalle;
            $originales[VeolabResults::key((string) $tec[0], (string) $tec[1])] = (array) ($t['originales'] ?? []);
        }

        $muestra = self::muestra((array) ($entrada['muestra'] ?? []));
        if (is_string($muestra)) {
            return ['error' => $muestra] + $resultado;
        }
        if ($lineas === [] && $muestra === []) {
            return ['error' => 'No hay nada que cambiar'] + $resultado;
        }

        $motor = app(ResultadoController::class);
        $cuerpo = ['tecnicas' => $lineas, 'usuario_delegacion' => $ctx['usuario'][0], 'usuario_codigo' => $ctx['usuario'][1]] + $muestra;
        try {
            if ($grabar) {
                $bloqueo = self::ajena($ctx, $op) ? 'delegacion' : (self::bloqueos($ctx, [$op])[self::clave($op)] ?? null);
                if ($bloqueo !== null) {
                    throw new BusinessRuleException(self::textoBloqueo($bloqueo));
                }
                $conflictos = self::conflictos($op, $lineas, $originales);
                if ($conflictos !== []) {
                    return ['conflictos' => $conflictos, 'filas' => self::filasDe($ctx, $op, $visibles, null)] + $resultado;
                }
            }
            VeolabAudit::actingAs($ctx['actor']);
            try {
                $datos = $motor->aplicar($op, $cuerpo, $grabar, self::departamentosFirma($ctx));
            } finally {
                VeolabAudit::actingAs(null);
            }
        } catch (BusinessRuleException $e) {
            return ['error' => $e->getMessage(), 'filas' => self::filasDe($ctx, $op, $visibles, null)] + $resultado;
        } catch (ValidationException $e) {
            return ['error' => implode(' ', array_merge(...array_values($e->errors())))] + $resultado;
        }
        if ($datos === null) {
            return ['error' => 'Muestra no encontrada'] + $resultado;
        }

        return [
            'guardada' => $grabar,
            // Las fechas y el dictamen de la muestra como quedan (el cálculo también los cambia: MarcarFechas)
            'muestra' => [
                'inicio' => self::fecha($datos['fecha_inicio'] ?? null),
                'fin' => self::fecha($datos['fecha_fin'] ?? null),
                'dictamen' => self::dictamen((string) ($datos['dictamen_delegacion'] ?? ''), (int) ($datos['dictamen_codigo'] ?? 0)),
            ],
            'avisos' => self::avisos($op, $datos['avisos'] ?? []),
            // Guardado, lo grabado (otro pudo cambiar otras celdas); calculado, lo que quedaría
            'filas' => self::filasDe($ctx, $op, $visibles, $grabar ? null : ($datos['rejilla'] ?? null)),
        ] + $resultado;
    }

    /**
     * Lo cambiado en las fechas y el dictamen de la muestra, como lo espera el motor (lo que no
     * viene no se toca): fecha_inicio y fecha_fin (null para vaciarlas) y el dictamen (id de LABDIC
     * o null para quitarlo). Como en la ficha de Veolab, el motor ajusta el estado: con fin o
     * dictamen, finalizada; sin inicio, se quitan también el fin y el dictamen.
     */
    private static function muestra(array $m): array|string
    {
        $out = [];
        foreach (['inicio' => 'fecha_inicio', 'fin' => 'fecha_fin'] as $campo => $motor) {
            if (! array_key_exists($campo, $m)) {
                continue;
            }
            if ($m[$campo] === null || $m[$campo] === '') {
                $out[$motor] = null;

                continue;
            }
            $momento = strtotime((string) $m[$campo]);
            if ($momento === false) {
                return 'La fecha no es válida';
            }
            $out[$motor] = date('Y-m-d H:i:s', $momento);
        }
        if (isset($out['fecha_inicio'], $out['fecha_fin']) && $out['fecha_fin'] < $out['fecha_inicio']) {
            return 'La fecha de fin no puede ser anterior a la de inicio';
        }
        if (array_key_exists('dictamen', $m)) {
            $dic = $m['dictamen'] === null || $m['dictamen'] === '' ? ['', 0] : self::decodificar((string) $m['dictamen']);
            if (! is_array($dic) || count($dic) !== 2) {
                return 'El dictamen no existe';
            }
            $out['dictamen_delegacion'] = (string) $dic[0];
            $out['dictamen_codigo'] = (int) $dic[1];
        }

        return $out;
    }

    /**
     * Lo cambiado en el detalle de la fila, como lo espera el motor: marcas a mano por letra (id
     * de LABMAR o null para quitarla), fechas de inicio y fin (ISO, o null para vaciarlas),
     * analista (id de GRHEMP o null) y observaciones. Lo que no viene no se toca. Devuelve el
     * texto del error si algo no es válido.
     */
    private static function detalle(array $t): array|string
    {
        $out = [];
        foreach ((array) ($t['marcas'] ?? []) as $letra => $marca) {
            if ($marca === null) {
                $out['marcas'][(string) $letra] = null;

                continue;
            }
            $clave = self::decodificar((string) $marca);
            if (! is_array($clave) || count($clave) !== 2) {
                return 'La marca no existe';
            }
            $out['marcas'][(string) $letra] = ['delegacion' => (string) $clave[0], 'codigo' => (int) $clave[1]];
        }
        foreach (['inicio' => 'fecha_inicio', 'fin' => 'fecha_fin'] as $campo => $motor) {
            if (! array_key_exists($campo, $t)) {
                continue;
            }
            if ($t[$campo] === null || $t[$campo] === '') {
                $out[$motor] = null;

                continue;
            }
            $momento = strtotime((string) $t[$campo]);
            if ($momento === false) {
                return 'La fecha no es válida';
            }
            $out[$motor] = date('Y-m-d H:i:s', $momento);
        }
        if (isset($out['fecha_inicio'], $out['fecha_fin']) && $out['fecha_fin'] < $out['fecha_inicio']) {
            return 'La fecha de fin no puede ser anterior a la de inicio';
        }
        if (array_key_exists('analista', $t)) {
            $emp = $t['analista'] === null ? ['', 0] : self::decodificar((string) $t['analista']);
            if (! is_array($emp) || count($emp) !== 2) {
                return 'El analista no existe';
            }
            $out['analista_delegacion'] = (string) $emp[0];
            $out['analista_codigo'] = (int) $emp[1];
        }
        if (array_key_exists('observaciones', $t)) {
            $out['observaciones'] = trim((string) ($t['observaciones'] ?? ''));
        }

        return $out;
    }

    /**
     * Celdas que se van a cambiar y que otro ha cambiado desde que la web las leyó: el valor
     * grabado ya no es el original y tampoco es el que se quiere poner.
     */
    private static function conflictos(array $op, array $lineas, array $originales): array
    {
        $actuales = DB::connection('dynamic')->table('LABCOR')
            ->where('OPE3DEL', $op[0])->where('OPE3SER', $op[1])->where('OPE3COD', $op[2])
            ->get(['TEC3DEL', 'TEC3COD', 'COR1COD', 'CORCVAL'])
            ->mapWithKeys(fn ($c) => [VeolabResults::key((string) $c->TEC3DEL, (string) $c->TEC3COD)."\x1B".VeolabResults::letter((int) $c->COR1COD)
                => (string) ($c->CORCVAL ?? '')])->all();
        $out = [];
        foreach ($lineas as $linea) {
            $tec = VeolabResults::key($linea['tecnica_delegacion'], $linea['tecnica_codigo']);
            foreach ($linea['valores'] as $letra => $nuevo) {
                if (! array_key_exists($letra, $originales[$tec] ?? [])) {
                    continue;
                }
                $actual = $actuales[$tec."\x1B".$letra] ?? '';
                $original = (string) ($originales[$tec][$letra] ?? '');
                if ($actual !== $original && $actual !== $nuevo) {
                    $out[] = ['fila' => self::id([$op[0], $op[1], $op[2], $linea['tecnica_delegacion'], $linea['tecnica_codigo']]),
                        'letra' => (string) $letra, 'valor' => $actual];
                }
            }
        }

        return $out;
    }

    /** Avisos del motor con la fila y la letra a la que se refieren. */
    private static function avisos(array $op, array $avisos): array
    {
        return array_map(fn ($a) => [
            'fila' => self::id([$op[0], $op[1], $op[2], (string) ($a['tecnica_delegacion'] ?? ''), (string) ($a['tecnica_codigo'] ?? '')]),
            'letra' => $a['columna'] ?? null,
            'texto' => (string) ($a['aviso'] ?? ''),
        ], $avisos);
    }

    // --- Filas ----------------------------------------------------------------------------------

    private const CAMPOS = ['RES.OPE3DEL', 'RES.OPE3SER', 'RES.OPE3COD', 'RES.TEC3DEL', 'RES.TEC3COD', 'RES.RESCNOM', 'RES.RESCUNI',
        'RES.RESTINI', 'RES.RESTFIN', 'RES.RESCOBS', 'RES.EMP2DEL', 'RES.EMP2COD', 'RES.SEC2DEL', 'RES.SEC2COD', 'SEC.SECCDES', 'SEC.SECNICO', 'RES.RESDACR',
        'RES.RESCNOR', 'RES.RESNORD', 'RES.RESNTIE', 'SEC.SECNORD',
        'OPE.OPECREF', 'OPE.OPECDES', 'OPE.CLI2DEL', 'OPE.CLI2COD', 'OPE.OPENEST', 'OPE.OPETREC', 'OPE.OPETREP', 'OPE.OPEDINI', 'OPE.OPEDFIN', 'OPE.DIC2DEL', 'OPE.DIC2COD',
        'OPE.OPEBURG'];

    /** Filas (visibles) de una operación; con la rejilla del motor, como quedarían. */
    private static function filasDe(array $ctx, array $op, array $visibles, ?array $rejilla): array
    {
        $tecnicas = self::visibles($ctx)
            ->where('RES.OPE3DEL', $op[0])->where('RES.OPE3SER', $op[1])->where('RES.OPE3COD', $op[2])
            ->orderBy('RES.RESNORD')->get(self::CAMPOS)
            ->filter(fn ($t) => isset($visibles[VeolabResults::key((string) $t->TEC3DEL, (string) $t->TEC3COD)]))
            ->all();

        return self::filas($ctx, $tecnicas, $rejilla);
    }

    /**
     * Filas de la hoja a partir de técnicas de LABRES ya leídas (con los CAMPOS): sus celdas
     * visibles en resultados (CORBRES, como la rejilla de FichaResultados), con la marca y su
     * aspecto, y el bloqueo de la operación. La rejilla del motor (calcular) sustituye valores,
     * marcas, fechas y analista por los que quedarían.
     */
    private static function filas(array $ctx, array $tecnicas, ?array $rejilla = null): array
    {
        if ($tecnicas === []) {
            return [];
        }
        $db = DB::connection('dynamic');
        $ops = [];
        foreach ($tecnicas as $t) {
            $ops[self::clave([(string) $t->OPE3DEL, (string) $t->OPE3SER, (int) $t->OPE3COD])] =
                [(string) $t->OPE3DEL, (string) $t->OPE3SER, (int) $t->OPE3COD];
        }
        $ops = array_values($ops);

        $celdas = $db->table('LABCOR as COR')
            ->leftJoin('LABCOT as COT', fn ($j) => $j->on('COT.TEC3DEL', '=', 'COR.TEC3DEL')
                ->on('COT.TEC3COD', '=', 'COR.TEC3COD')->on('COT.COT1COD', '=', 'COR.COR1COD'))
            ->where(fn ($w) => self::whereOperaciones($w, $ops, 'COR'))
            ->where('COR.CORBRES', 'T')
            ->orderBy('COR.COR1COD')
            ->get(['COR.OPE3DEL', 'COR.OPE3SER', 'COR.OPE3COD', 'COR.TEC3DEL', 'COR.TEC3COD', 'COR.COR1COD', 'COR.CORCVAL',
                'COR.CORCTIT', 'COR.CORCTI2', 'COR.CORCTI3', 'COR.CORBACT', 'COR.CORBEDI', 'COR.MAR2DEL', 'COR.MAR2COD',
                'COT.COTCTIP', 'COT.COTCSEL', 'COT.COTCPRE', 'COT.COTCFOM'])
            ->groupBy(fn ($c) => self::clave([(string) $c->OPE3DEL, (string) $c->OPE3SER, (int) $c->OPE3COD, (string) $c->TEC3DEL, (string) $c->TEC3COD]));

        $marcas = $db->table('LABMAR')->get(['DEL3COD', 'MAR1COD', 'MARCDES', 'MARNCOF', 'MARNCOB', 'MARCESF'])
            ->mapWithKeys(fn ($m) => [VeolabResults::key((string) $m->DEL3COD, (int) $m->MAR1COD) => $m])->all();
        $clientes = self::nombres('SINCLI', 'CLI1COD', 'CLICNOM', array_map(fn ($t) => [(string) $t->CLI2DEL, (string) $t->CLI2COD], $tecnicas));
        $empleados = self::nombres('GRHEMP', 'EMP1COD', 'EMPCNOM', array_merge(
            array_map(fn ($t) => [(string) $t->EMP2DEL, (int) $t->EMP2COD], $tecnicas),
            array_map(fn ($c) => [(string) ($c['EMP2DEL'] ?? ''), (int) ($c['EMP2COD'] ?? 0)], array_values($rejilla['cambios'] ?? []))));
        $dictamenes = self::nombres('LABDIC', 'DIC1COD', 'DICCDES', array_map(fn ($t) => [(string) $t->DIC2DEL, (int) $t->DIC2COD],
            array_filter($tecnicas, fn ($t) => (int) $t->DIC2COD > 0)));
        $bloqueos = self::bloqueos($ctx, $ops);
        $bloqueosParametro = self::bloqueosParametro($ctx, $tecnicas);
        $equipos = self::equipos($ops);
        $festivos = null;

        $out = [];
        foreach ($tecnicas as $t) {
            $op = [(string) $t->OPE3DEL, (string) $t->OPE3SER, (int) $t->OPE3COD];
            $tec = VeolabResults::key((string) $t->TEC3DEL, (string) $t->TEC3COD);
            $cambios = $rejilla['cambios'][$tec] ?? [];
            $calculadas = $rejilla['celdas'][$tec] ?? null;
            $campo = fn (string $c) => array_key_exists($c, $cambios) ? $cambios[$c] : $t->{$c};
            $analista = [(string) ($campo('EMP2DEL') ?? ''), (int) ($campo('EMP2COD') ?? 0)];
            $bloqueo = self::ajena($ctx, $op) ? 'delegacion' : ($bloqueos[self::clave($op)] ?? null);
            $bloqueoParametro = $bloqueosParametro[self::clave([$op[0], $op[1], $op[2], (string) $t->TEC3DEL, (string) $t->TEC3COD])] ?? null;
            $inicio = self::fecha($campo('RESTINI'));
            if ($inicio !== null) {
                $festivos ??= self::festivos($ctx);
            }

            $out[] = [
                'id' => self::id([$op[0], $op[1], $op[2], (string) $t->TEC3DEL, (string) $t->TEC3COD]),
                'operacion' => [
                    'id' => self::id($op),
                    'codigo' => VeolabCodes::format('LABOPE', (string) $op[2], $op[0], $op[1]),
                    'referencia' => self::texto($t->OPECREF),
                    'descripcion' => self::texto($t->OPECDES),
                    'cliente' => $clientes[self::clave([(string) $t->CLI2DEL, (string) $t->CLI2COD])] ?? null,
                    'estado' => (int) $t->OPENEST,
                    'recepcion' => self::fecha($t->OPETREP),
                    // Fechas y dictamen de la muestra (los de arriba de la ficha de Veolab)
                    'inicio' => self::fecha($t->OPEDINI),
                    'fin' => self::fecha($t->OPEDFIN),
                    'dictamen' => self::dictamen((string) $t->DIC2DEL, (int) $t->DIC2COD, $dictamenes),
                    // Urgente (OPEBURG): el filtro «Urgentes» de Resultados de Veolab
                    'urgente' => (string) ($t->OPEBURG ?? '') === 'T',
                ],
                'parametro' => [
                    'id' => self::id([(string) $t->TEC3DEL, (string) $t->TEC3COD]),
                    'nombre' => trim((string) $t->RESCNOM) ?: (string) $t->TEC3COD,
                    'unidad' => self::texto($t->RESCUNI),
                ],
                'seccion' => self::texto($t->SECCDES),
                // Posición de la sección (SECNORD) y del parámetro en la muestra (RESNORD): el orden de Veolab
                'seccion_orden' => $t->SECNORD === null ? null : (int) $t->SECNORD,
                'orden' => (int) ($t->RESNORD ?? 0),
                // La normativa del parámetro (RESCNOR, la columna «Normativa» de FichaResultados): el texto
                // para personas; los límites que marcan salen del intervalo, no de aquí
                'normativa' => self::texto($t->RESCNOR),
                // Días laborables de retraso sobre el tiempo de la técnica (columna «Desvío»)
                'desvio' => self::desvio($inicio, self::fecha($campo('RESTFIN')), (int) ($t->RESNTIE ?? 0), $festivos ?? []),
                // Equipos registrados como usos en el parámetro (columna «Equipos»; solo se ven)
                'equipos' => $equipos[self::clave([$op[0], $op[1], $op[2], (string) $t->TEC3DEL, (string) $t->TEC3COD])] ?? [],
                // La bola de la sección en Veolab (SECNICO) y la medalla si el resultado está acreditado
                'seccion_icono' => $t->SECNICO === null ? null : (int) $t->SECNICO,
                'acreditado' => $t->RESDACR !== null && $t->RESDACR !== '',
                'inicio' => $inicio,
                'fin' => self::fecha($campo('RESTFIN')),
                'analista' => $analista[1] > 0 ? ($empleados[self::clave($analista)] ?? null) : null,
                'analista_id' => $analista[1] > 0 ? self::id($analista) : null,
                'observaciones' => self::texto($campo('RESCOBS')),
                'editable' => $ctx['escribe'] && $bloqueo === null && $bloqueoParametro === null,
                'bloqueo' => $bloqueo === null ? null : self::textoBloqueo($bloqueo),
                // Lo que bloquea solo este parámetro, como la fila en rojo de FichaResultados
                'bloqueo_parametro' => $bloqueoParametro,
                'celdas' => array_values(array_map(function ($c) use ($calculadas, $marcas) {
                    $calculada = $calculadas[(int) $c->COR1COD] ?? null;
                    $valor = $calculada !== null ? $calculada['value'] : (string) ($c->CORCVAL ?? '');
                    $marca = $calculada !== null ? $calculada['mark'] : [(string) ($c->MAR2DEL ?? ''), (int) $c->MAR2COD];
                    $definicion = $marca[1] === 0 ? null : ($marcas[VeolabResults::key($marca[0], $marca[1])] ?? null);
                    $opciones = trim((string) ($c->COTCSEL ?? ''));
                    $tipo = self::TIPOS[(string) ($c->COTCTIP ?? '')] ?? 'texto';

                    return [
                        'letra' => VeolabResults::letter((int) $c->COR1COD),
                        'titulo' => implode(' ', array_filter(array_map(fn ($x) => trim((string) $x), [$c->CORCTIT, $c->CORCTI2, $c->CORCTI3]),
                            fn ($x) => $x !== '')),
                        'tipo' => $tipo,
                        'valor' => $valor,
                        // Las casillas se graban con el «Sí» o «No» del idioma de Veolab
                        'marcada' => $tipo === 'casilla' ? $valor === VeolabResults::yesNo()[0] : null,
                        'editable' => $c->CORBACT === 'T' && $c->CORBEDI === 'T',
                        'formula' => trim((string) ($c->COTCFOM ?? '')) !== '',
                        'opciones' => $opciones === '' ? [] : array_values(array_filter(array_map('trim',
                            explode(str_contains($opciones, ';') ? ';' : ',', $opciones)), fn ($o) => $o !== '')),
                        // En las casillas, «T» si se marcan por defecto (el «Sí» del idioma de Veolab)
                        'predeterminado' => $tipo === 'casilla'
                            ? (trim((string) ($c->COTCPRE ?? '')) === VeolabResults::yesNo()[0] ? 'T' : null)
                            : self::texto($c->COTCPRE),
                        'marca' => $definicion === null ? null : VeolabWebInformes::marca($definicion),
                        'marca_id' => $definicion === null ? null : self::id([$marca[0], $marca[1]]),
                        // La web la guarda para avisar si otro cambia la celda mientras se teclea
                        'grabado' => (string) ($c->CORCVAL ?? ''),
                    ];
                }, ($celdas[self::clave([$op[0], $op[1], $op[2], (string) $t->TEC3DEL, (string) $t->TEC3COD])] ?? collect())->all())),
            ];
        }

        return $out;
    }

    /**
     * Operaciones cuyos resultados no se pueden cambiar (InformesSinValidar): en un informe (no
     * histórico ni sustituido) validado, o pendiente con alguna firma aplicada: cualquiera, o con
     * acceso por departamento, la de uno de sus departamentos o la total. clave => 'validado'|'firmado'.
     */
    private static function bloqueos(array $ctx, array $ops): array
    {
        $db = DB::connection('dynamic');
        if ($ops === [] || ! VeolabEsquema::tieneTabla('LABIYO')) {
            return [];
        }
        $informes = $db->table('LABIYO as IYO')
            ->join('LABINF as INF', fn ($j) => $j->on('INF.DEL3COD', '=', 'IYO.INF3DEL')
                ->on('INF.INF1SER', '=', 'IYO.INF3SER')->on('INF.INF1COD', '=', 'IYO.INF3COD'))
            ->where(fn ($w) => self::whereOperaciones($w, $ops, 'IYO'))
            ->where(fn ($q) => $q->whereNull('IYO.IYOBHIS')->orWhere('IYO.IYOBHIS', '<>', 'T'))
            ->when(VeolabVersion::isV3(), fn ($q) => $q->where(fn ($w) => $w->whereNull('INF.INFBSUS')->orWhere('INF.INFBSUS', '<>', 'T')))
            ->distinct()
            ->get(['IYO.OPE3DEL', 'IYO.OPE3SER', 'IYO.OPE3COD', 'INF.DEL3COD', 'INF.INF1SER', 'INF.INF1COD', 'INF.INFCVAL']);

        $out = [];
        foreach ($informes as $i) {
            $clave = self::clave([(string) $i->OPE3DEL, (string) $i->OPE3SER, (int) $i->OPE3COD]);
            if ($i->INFCVAL === 'V') {
                $out[$clave] = 'validado';
            } elseif ($i->INFCVAL !== 'R' && ! isset($out[$clave]) && VeolabEsquema::tieneTabla('LABFIR')
                && VeolabFirmas::bloquean($i->DEL3COD, (string) $i->INF1SER, (int) $i->INF1COD, self::departamentosFirma($ctx))) {
                $out[$clave] = 'firmado';
            }
        }

        return $out;
    }

    /**
     * Parámetros que FichaResultados deja en rojo y sin admitir resultados al abrirla (el motor
     * tampoco los graba): con el módulo CDC, gráfico de control en error (RevisarBloqueosCartas);
     * con el módulo ALM y «Bloquear», equipos vencidos o fuera de uso en la fecha del análisis
     * (RevisarEquiposVencidos); con «Bloquear», analista de una técnica acreditada con su
     * autorización registrada y no vigente (RevisarAutorizaciones). La fecha, la de inicio de la
     * operación o hoy; en lo que se mide en campo, la de la toma. clave de operación y técnica => texto.
     */
    private static function bloqueosParametro(array $ctx, array $tecnicas): array
    {
        $db = DB::connection('dynamic');
        $cartas = VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'CDC');
        $equipos = VeolabStock::expiredEquipmentMode() === VeolabStock::VENCIDOS_BLOQUEAR;
        $autorizaciones = VeolabAuthorizations::available()
            && (string) $db->table('LABCON')->where('CON1COD', 1)->value('CONCAUT') === VeolabAuthorizations::BLOQUEAR;
        if (! $cartas && ! $equipos && ! $autorizaciones) {
            return [];
        }

        $inSitu = [];
        if (VeolabEsquema::tieneColumna('LABTEC', 'TECBCAM')) {
            foreach ($db->table('LABTEC')->where('TECBCAM', 'T')->get(['DEL3COD', 'TEC1COD']) as $c) {
                $inSitu[VeolabResults::key((string) $c->DEL3COD, (string) $c->TEC1COD)] = true;
            }
        }
        $vencidos = [];
        $acreditadas = [];
        $out = [];
        foreach ($tecnicas as $t) {
            $op = [(string) $t->OPE3DEL, (string) $t->OPE3SER, (int) $t->OPE3COD];
            [$tecDel, $tecCod] = [(string) $t->TEC3DEL, (string) $t->TEC3COD];
            $tec = VeolabResults::key($tecDel, $tecCod);
            $fecha = $t->OPEDINI ? substr((string) $t->OPEDINI, 0, 10) : date('Y-m-d');
            $toma = empty($t->OPETREC) ? null : substr((string) $t->OPETREC, 0, 10);
            $texto = null;
            if ($cartas && VeolabControlCharts::blocked($tecDel, $tecCod, $op, $ctx['usuario'][0])) {
                $texto = 'El gráfico de control del parámetro está en error: hay que corregirlo antes de grabar sus resultados';
            }
            if ($texto === null && $equipos) {
                $vencidos[self::clave($op)] ??= VeolabStock::expiredEquipment($op[0], $op[1], $op[2], $fecha, $toma, $inSitu);
                if (isset($vencidos[self::clave($op)][$tec])) {
                    $texto = 'Usa equipos vencidos o fuera de uso en la fecha del análisis: '.implode('; ', $vencidos[self::clave($op)][$tec]);
                }
            }
            if ($texto === null && $autorizaciones && (int) $t->EMP2COD > 0) {
                $acreditadas[$tec] ??= $db->table('LABTEC')->where('DEL3COD', $tecDel)->where('TEC1COD', $tecCod)
                    ->whereNotNull('TECDACR')->exists();
                if ($acreditadas[$tec] && VeolabAuthorizations::notAuthorized((string) $t->EMP2DEL, (int) $t->EMP2COD, $tecDel, $tecCod,
                    $toma !== null && isset($inSitu[$tec]) ? $toma : $fecha)) {
                    $texto = 'El analista no tiene autorización vigente para este parámetro en la fecha del análisis';
                }
            }
            if ($texto !== null) {
                $out[self::clave([$op[0], $op[1], $op[2], $tecDel, $tecCod])] = $texto;
            }
        }

        return $out;
    }

    /**
     * Equipos usados en cada técnica de unas operaciones (LeerEquiposResultados de FichaResultados):
     * usos de inventario (ALMMOV tipo U) de productos que son equipos (PRDBEQU), por descripción y
     * serie, con su texto (ALM_TextoEquipo: sin la serie oculta). clave operación y técnica => textos.
     */
    private static function equipos(array $ops): array
    {
        if ($ops === [] || ! VeolabEsquema::tieneTabla('ALMMOV') || ! VeolabEsquema::tieneTabla('ALMPRD')) {
            return [];
        }
        $out = [];
        DB::connection('dynamic')->table('ALMMOV')
            ->join('ALMPRD', fn ($j) => $j->on('ALMPRD.DEL3COD', '=', 'ALMMOV.PRD2DEL')->on('ALMPRD.PRD1COD', '=', 'ALMMOV.PRD2COD'))
            ->where('ALMMOV.MOVCTIP', VeolabStock::MOV_USO)->where('ALMPRD.PRDBEQU', 'T')
            ->where(function ($w) use ($ops) {
                foreach ($ops as [$del, $ser, $cod]) {
                    $w->orWhere(fn ($o) => $o->where('ALMMOV.OPE2DEL', $del)->where('ALMMOV.OPE2SER', $ser)->where('ALMMOV.OPE2COD', $cod));
                }
            })
            ->orderBy('ALMMOV.TEC2DEL')->orderBy('ALMMOV.TEC2COD')->orderBy('ALMPRD.PRDCDES')->orderBy('ALMMOV.SEL2COD')
            ->get(['ALMMOV.OPE2DEL', 'ALMMOV.OPE2SER', 'ALMMOV.OPE2COD', 'ALMMOV.TEC2DEL', 'ALMMOV.TEC2COD', 'ALMMOV.SEL2COD', 'ALMPRD.PRDCDES'])
            ->each(function ($u) use (&$out) {
                $serie = (string) $u->SEL2COD;
                $texto = trim((string) $u->PRDCDES).($serie !== '' && $serie !== VeolabStock::SERIE_UNICA ? " ({$serie})" : '');
                $clave = self::clave([(string) $u->OPE2DEL, (string) $u->OPE2SER, (int) $u->OPE2COD, (string) $u->TEC2DEL, (string) $u->TEC2COD]);
                if (! in_array($texto, $out[$clave] ?? [], true)) {
                    $out[$clave][] = $texto;
                }
            });

        return $out;
    }

    /**
     * Festivos de la delegación del usuario (AGEFES), como AGE_ConstruirListaFestivos: solo con el
     * módulo de agenda. Fechas aaaa-mm-dd => true.
     */
    private static function festivos(array $ctx): array
    {
        $db = DB::connection('dynamic');
        if (! VeolabEsquema::tieneTabla('AGEFES') || ! VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'AGE')) {
            return [];
        }

        return $db->table('AGEFES')->where('DEL3COD', $ctx['delegacion'])->pluck('FESTFEC')
            ->mapWithKeys(fn ($f) => [substr((string) $f, 0, 10) => true])->all();
    }

    /**
     * Desvío del parámetro (LAB_CalcularDesvio): días laborables (sin sábados, domingos ni
     * festivos) del inicio al fin, o a hoy sin fin, menos el tiempo de la técnica (RESNTIE). Solo
     * si es positivo; null sin inicio o sin retraso.
     */
    public static function desvio(?string $inicio, ?string $fin, int $tiempo, array $festivos): ?int
    {
        if ($inicio === null) {
            return null;
        }
        $dia = new \DateTimeImmutable(substr($inicio, 0, 10));
        $hasta = new \DateTimeImmutable($fin !== null ? substr($fin, 0, 10) : date('Y-m-d'));
        $laborables = 0;
        // Como AGE_DiferenciaDiasLaborables: de un día al otro, sin contar el último
        for ($n = 0; $dia < $hasta && $n < 3660; $n++, $dia = $dia->modify('+1 day')) {
            if ((int) $dia->format('N') < 6 && ! isset($festivos[$dia->format('Y-m-d')])) {
                $laborables++;
            }
        }
        $desvio = $laborables - $tiempo;

        return $desvio > 0 ? $desvio : null;
    }

    /** El dictamen de una operación {id, nombre}, o null sin él. */
    private static function dictamen(string $del, int $cod, ?array $nombres = null): ?array
    {
        if ($cod === 0) {
            return null;
        }
        $nombres ??= self::nombres('LABDIC', 'DIC1COD', 'DICCDES', [[$del, $cod]]);

        return ['id' => self::id([$del, $cod]), 'nombre' => $nombres[self::clave([$del, $cod])] ?? (string) $cod];
    }

    /** Departamentos cuyas firmas bloquean (además de la total) o null si bloquea cualquiera. */
    private static function departamentosFirma(array $ctx): ?array
    {
        return $ctx['alcance'] === 'departamento' ? $ctx['departamentos'] : null;
    }

    private static function textoBloqueo(string $bloqueo): string
    {
        return match ($bloqueo) {
            'validado' => 'La muestra está en un informe validado y sus resultados no pueden modificarse',
            'delegacion' => 'La muestra no es de tu delegación: sus resultados solo se pueden consultar',
            default => 'La muestra está en un informe firmado y sus resultados no pueden modificarse',
        };
    }

    /**
     * Operación que el usuario ve pero no puede cambiar por su delegación: con delegación, solo
     * escribe en las de su delegación, no en las comunes (FichaResultados.EstadoControles).
     */
    private static function ajena(array $ctx, array $op): bool
    {
        return $ctx['delegacion'] !== '' && $op[0] !== $ctx['delegacion'];
    }

    // --- Utilidades -----------------------------------------------------------------------------

    /** Nombres de una tabla de Veolab por clave [delegación, código]: clave => nombre. */
    private static function nombres(string $tabla, string $columna, string $nombre, array $claves): array
    {
        $claves = array_filter($claves, fn ($c) => $c[1] !== '' && $c[1] !== 0);
        $unicas = [];
        foreach ($claves as $c) {
            $unicas[self::clave($c)] = $c;
        }
        if ($unicas === []) {
            return [];
        }

        return DB::connection('dynamic')->table($tabla)
            ->where(function ($w) use ($unicas, $columna) {
                foreach ($unicas as [$del, $cod]) {
                    $w->orWhere(fn ($o) => $o->where('DEL3COD', $del)->where($columna, $cod));
                }
            })
            ->get(['DEL3COD', $columna, $nombre])
            ->mapWithKeys(fn ($r) => [self::clave([(string) $r->DEL3COD, is_int(reset($unicas)[1]) ? (int) $r->{$columna} : (string) $r->{$columna}])
                => trim((string) $r->{$nombre}) ?: (string) $r->{$columna}])
            ->all();
    }

    private static function whereOperaciones($w, array $ops, string $alias): void
    {
        foreach ($ops as [$del, $ser, $cod]) {
            $w->orWhere(fn ($o) => $o->where("{$alias}.OPE3DEL", $del)->where("{$alias}.OPE3SER", $ser)->where("{$alias}.OPE3COD", $cod));
        }
    }

    /** [delegación, serie, código] de un id de operación, o null. */
    private static function claveOperacion(string $id): ?array
    {
        $c = self::decodificar($id);
        if (! is_array($c) || count($c) !== 3 || ! is_string($c[0]) || ! is_string($c[1]) || ! is_int($c[2])) {
            return null;
        }

        return $c;
    }

    private static function id(array $clave): string
    {
        return VeolabWebInformes::id($clave);
    }

    private static function decodificar(string $id)
    {
        $json = base64_decode(strtr($id, '-_', '+/'), true);

        return $json === false ? null : json_decode($json, true);
    }

    private static function clave(array $clave): string
    {
        return implode("\x1B", $clave);
    }

    private static function texto($valor): ?string
    {
        $valor = trim((string) ($valor ?? ''));

        return $valor === '' ? null : $valor;
    }

    /** Fecha de la BD en ISO 8601 sin zona (como la guarda Veolab). */
    private static function fecha($valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $t = strtotime((string) $valor);

        return $t === false ? null : date('Y-m-d\TH:i:s', $t);
    }
}
