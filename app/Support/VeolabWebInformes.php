<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Informes de Veolab Web: las operaciones que un usuario puede consultar,
 * sus resultados y el PDF de sus informes, con las mismas reglas que Veolab
 * 3 aplica en su ventana de Informes (Informes.frm, Sesiones.bas):
 *
 *  - Funcionalidad LAB_INF con acceso. Especiales: 6 = solo desde Enviada;
 *    7 = solo operaciones vinculadas al empleado del usuario (LABOYE);
 *    4 y 5 = solo las de los departamentos de sus cargos (LABOYD).
 *  - Usuario cliente (USUNTIP 1): solo las operaciones de su cliente y de sus
 *    subclientes (SINCLI.CLI2COD: un nivel, como en Veolab), y solo informes
 *    visibles (INFBVIS).
 *  - Quien ve varios clientes (personal del laboratorio, o un cliente con
 *    subclientes) tiene además la columna, el orden y el filtro «Cliente»; el
 *    nombre del cliente no es un campo restringible en Veolab.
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

    /** Estado «Archivada». */
    public const ARCHIVADA = 7;

    /**
     * Días en que un informe sin abrir cuenta como nuevo. Sin límite, al empezar con la web
     * todo el histórico (años de informes que nadie abrió por aquí) saldría como nuevo.
     */
    public const DIAS_NUEVO = 60;

    /** Nombre del cliente: no está en la lista del perfil; lo ve quien ve varios clientes (verCliente). */
    public const CAMPO_CLIENTE = 'SINCLI.CLICNOM';

    /** Campos de operación del listado: clave de la respuesta => campo de Veolab (PERCCAO). */
    public const CAMPOS_LISTA = [
        'cliente'         => self::CAMPO_CLIENTE,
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

    /**
     * Campos de los parámetros (PERCCAR). El nombre sale siempre: el del informe (RESCNOI,
     * «Parámetros (informe)» en Veolab) o, si no tiene, RESCNOM. RESCPAR («Técnicas») está en desuso.
     */
    public const CAMPOS_RESULTADOS = [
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

    /** Fechas por las que se puede filtrar (?recepcion_desde=…&recepcion_hasta=…). */
    public const FECHAS_FILTRO = [
        'recogida'   => 'LABOPE.OPETREC',
        'recepcion'  => 'LABOPE.OPETREP',
        'validacion' => 'LABOPE.OPEDVAL',
        'envio'      => 'LABOPE.OPEDENV',
    ];

    /** Filtros del listado y el campo que hay que poder ver para usarlos (null: siempre). */
    public const FILTROS = [
        'cliente'    => self::CAMPO_CLIENTE,
        'estado'     => 'LABOPE.OPENEST',
        'informe'    => null,
        'referencia' => 'LABOPE.OPECREF',
        'servicio'   => 'LABSER',
        'parametro'  => null,
        'matriz'     => 'LABMAT.MATCDES',
        'punto'      => 'LABPUM.PUMCDES',
        'lugar'      => 'LABOPE.OPECLUR',
        'recogida'   => 'LABOPE.OPETREC',
        'recepcion'  => 'LABOPE.OPETREP',
        'validacion' => 'LABOPE.OPEDVAL',
        'envio'      => 'LABOPE.OPEDENV',
        'acreditados' => null,
        'nuevos'     => null,
        'con_pdf'    => null,
        // Resultados con alguna marca de Veolab ('cualquiera') o con una concreta (su id)
        'marca'      => null,
    ];

    /** Columnas por las que se puede ordenar: clave de la respuesta => columna de la consulta. */
    private const ORDEN = [
        'cliente'          => 'CLI.CLICNOM',
        'referencia'       => 'OPE.OPECREF',
        'descripcion'      => 'OPE.OPECDES',
        'punto'            => 'PUM.PUMCDES',
        'estado'           => 'OPE.OPENEST',
        'fecha_recogida'   => 'OPE.OPETREC',
        'fecha_recepcion'  => 'OPE.OPETREP',
        'fecha_registro'   => 'OPE.OPEDREG',
        'fecha_fin'        => 'OPE.OPEDFIN',
        'fecha_validacion' => 'OPE.OPEDVAL',
        'fecha_informe'    => 'OPE.OPEDINF',
        'fecha_envio'      => 'OPE.OPEDENV',
        'matriz'           => 'MAT.MATCDES',
        'tipo_muestra'     => 'TIO.TIOCNOM',
        'lugar'            => 'OPE.OPECLUR',
        'recolector'       => 'OPE.OPECREC',
        'temperatura'      => 'OPE.OPECTEM',
    ];

    /** Estilo de fuente de las marcas (LABMAR.MARCESF). */
    private const ESTILOS = ['G' => 'negrita', 'C' => 'cursiva', 'S' => 'subrayado', 'T' => 'tachado', 'R' => 'negrita_cursiva'];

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

        $cliente = (int) $usuario->USUNTIP === 1 ? [(string) $usuario->CLI2DEL, (string) $usuario->CLI2COD] : null;
        // Un usuario cliente sin cliente no ve nada (como Documentos, Presupuestos y Facturas)
        if ($cliente !== null && $cliente[1] === '') {
            return null;
        }

        return [
            'cliente'          => $cliente,
            // Los clientes cuyas operaciones ve: el suyo y sus subclientes (null: personal del laboratorio)
            'clientes'         => $cliente === null ? null : self::conSubclientes($cliente),
            // Personal con clientes asociados: solo ellos y lo que no es de ningún cliente (SES_ClienteAsociado)
            'asociados'        => (int) $usuario->USUNTIP !== 1 ? self::asociados($usuario) : null,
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

    /** Clientes asociados al empleado del usuario (GRHCLI), o null si no tiene (ve todos). */
    public static function asociados(object $usuario): ?array
    {
        if ((int) ($usuario->EMP2COD ?? 0) <= 0) {
            return null;
        }

        return self::asociadosDeEmpleado((string) $usuario->EMP2DEL, (int) $usuario->EMP2COD);
    }

    /**
     * Clientes asociados a un empleado (GRHCLI), como SES_colClientesAsociados de Sesiones.bas: los
     * suyos y, si tiene alguno, también los de los empleados ausentes hoy a los que sustituye
     * (GRHAUS.EMP2*, SES_AnadirClientesDeAusentes). Null si no tiene ninguno: ve todos.
     */
    public static function asociadosDeEmpleado(string $delegacion, int $codigo): ?array
    {
        $db = DB::connection('dynamic');
        $lista = $db->table('GRHCLI')->where('EMP3DEL', $delegacion)->where('EMP3COD', $codigo)
            ->get(['CLI3DEL', 'CLI3COD'])->map(fn ($c) => [(string) $c->CLI3DEL, (string) $c->CLI3COD])->all();
        if ($lista === []) {
            return null;
        }

        try {
            // Ausencias vigentes hoy: empezadas (o sin inicio) y sin terminar (o sin fin)
            $hoy = now()->toDateString();
            $deAusentes = $db->table('GRHAUS')
                ->join('GRHCLI', fn ($j) => $j->on('GRHCLI.EMP3DEL', '=', 'GRHAUS.EMP3DEL')->on('GRHCLI.EMP3COD', '=', 'GRHAUS.EMP3COD'))
                ->where('GRHAUS.EMP2DEL', $delegacion)->where('GRHAUS.EMP2COD', $codigo)
                ->where(fn ($q) => $q->whereNull('GRHAUS.AUSDINI')->orWhereDate('GRHAUS.AUSDINI', '<=', $hoy))
                ->where(fn ($q) => $q->whereNull('GRHAUS.AUSDFIN')->orWhereDate('GRHAUS.AUSDFIN', '>=', $hoy))
                ->get(['GRHCLI.CLI3DEL', 'GRHCLI.CLI3COD']);
        } catch (QueryException) {
            // Base anterior a la 3.1, sin el sustituto en las ausencias: solo sus propios clientes
            return $lista;
        }
        foreach ($deAusentes as $c) {
            $cliente = [(string) $c->CLI3DEL, (string) $c->CLI3COD];
            if (! in_array($cliente, $lista, true)) {
                $lista[] = $cliente;
            }
        }

        return $lista;
    }

    /** El cliente y sus subclientes (los que lo tienen como cliente principal), el suyo primero. */
    public static function conSubclientes(array $cliente): array
    {
        if ($cliente[1] === '') {
            return [$cliente];
        }
        $subclientes = DB::connection('dynamic')->table('SINCLI')
            ->where('CLI2DEL', $cliente[0])->where('CLI2COD', $cliente[1])
            ->orderBy('DEL3COD')->orderBy('CLI1COD')->get(['DEL3COD', 'CLI1COD'])
            ->map(fn ($c) => [(string) $c->DEL3COD, (string) $c->CLI1COD])
            ->reject(fn ($c) => $c === $cliente)->values()->all();

        return [$cliente, ...$subclientes];
    }

    /** ¿El perfil deja ver este campo de operación (LABOPE.OPECDES) o de resultados (RESCUNI)? */
    public static function permitido(array $ctx, string $campo): bool
    {
        if ($campo === self::CAMPO_CLIENTE) {
            return self::verCliente($ctx);
        }

        return isset($ctx['campos'][$campo]) || isset($ctx['campos_resultado'][$campo]);
    }

    /** ¿Ve operaciones de varios clientes? Entonces necesita saber de cuál es cada una. */
    public static function verCliente(array $ctx): bool
    {
        return $ctx['clientes'] === null || count($ctx['clientes']) > 1;
    }

    /** Campos que el usuario ve, por su clave en la respuesta: la web pinta solo esas columnas. */
    public static function camposVisibles(array $ctx): array
    {
        $visibles = fn (array $campos) => array_keys(array_filter($campos, fn ($campo) => self::permitido($ctx, $campo)));
        $operacion = $visibles(self::CAMPOS_LISTA + self::CAMPOS_FICHA);
        if (self::verServicios($ctx)) {
            $operacion[] = 'servicios';
        }
        // Las marcas de sus resultados (sin los nombres de los parámetros no hay resultados)
        if (self::verParametros($ctx)) {
            $operacion[] = 'marcas';
        }

        return ['operacion' => $operacion, 'resultado' => $visibles(self::CAMPOS_RESULTADOS)];
    }

    /** Página del listado de operaciones con sus filtros. */
    public static function listado(array $ctx, array $filtros, int $pagina): array
    {
        $q = self::operaciones($ctx);
        self::filtrar($q, $ctx, $filtros);
        $campos = self::CAMPOS_LISTA + self::CAMPOS_FICHA;

        // Paso 1: solo las claves de la página. Ordenar filas con todas las columnas obliga a
        // MySQL a mover cientos de miles de filas anchas (lento, y puede quedarse sin memoria).
        $orden = (string) ($filtros['orden'] ?? '');
        if (isset($campos[$orden]) && in_array($orden, self::ordenesPermitidos($ctx), true)) {
            self::columnas($ctx, [$campos[$orden]], $q);   // el join que pida la columna del orden
        }
        self::ordenar($q, $ctx, $orden, (string) ($filtros['sentido'] ?? ''));
        $claves = $q->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA + 1)
            ->get(['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD'])
            ->map(fn ($f) => [(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD])->all();
        $hayMas = count($claves) > self::POR_PAGINA;
        $claves = array_slice($claves, 0, self::POR_PAGINA);

        // Paso 2: todos los campos permitidos de esas filas (cada usuario elige qué columnas ve)
        $filas = collect();
        if ($claves !== []) {
            $q = DB::connection('dynamic')->table('LABOPE as OPE')
                ->where(fn ($w) => self::whereClaves($w, $claves, 'OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD'));
            $columnas = self::columnas($ctx, $campos, $q);
            $porClave = $q->get($columnas)->keyBy(fn ($f) => self::clave([(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD]));
            $filas = collect($claves)->map(fn ($c) => $porClave[self::clave($c)] ?? null)->filter()->values();
        }

        $servicios = self::verServicios($ctx) ? self::servicios($ctx, $claves) : [];
        $informes = self::informes($ctx, $claves);
        $marcas = self::verParametros($ctx) ? self::marcasDe($claves) : null;

        $datos = $filas->map(function ($f) use ($ctx, $campos, $servicios, $informes, $marcas) {
            $operacion = self::operacion($ctx, $f, $campos, $servicios, $informes);
            if ($marcas !== null) {
                $operacion['marcas'] = $marcas[self::clave([(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD])] ?? [];
            }

            return $operacion;
        })->all();

        return ['data' => $datos, 'meta' => ['pagina' => $pagina, 'hay_mas' => $hayMas]];
    }

    /** Máximo de operaciones que se exportan de una vez. */
    public const MAXIMO_EXPORTAR = 1000;

    /**
     * Las operaciones del listado con estos filtros y orden (todas, hasta MAXIMO_EXPORTAR), con sus
     * resultados como en la ficha, para exportarlas. La web arma el CSV o el Excel. Solo campos
     * que el perfil deja ver; nunca marca informes como vistos.
     */
    public static function exportacion(array $ctx, array $filtros): array
    {
        [$claves, $truncado] = self::clavesDelListado($ctx, $filtros, self::MAXIMO_EXPORTAR);
        $campos = self::CAMPOS_LISTA + self::CAMPOS_FICHA;

        $datos = [];
        // Por lotes: cada consulta lleva las claves en un OR
        foreach (array_chunk($claves, 200) as $lote) {
            $q = DB::connection('dynamic')->table('LABOPE as OPE')
                ->where(fn ($w) => self::whereClaves($w, $lote, 'OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD'));
            $porClave = $q->get(self::columnas($ctx, $campos, $q))
                ->keyBy(fn ($f) => self::clave([(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD]));
            $resultados = self::resultadosDe($ctx, $lote);
            foreach ($lote as $clave) {
                $fila = $porClave[self::clave($clave)] ?? null;
                if ($fila === null) {
                    continue;
                }
                $operacion = self::operacion($ctx, $fila, $campos, [], []);
                unset($operacion['informes'], $operacion['nuevo'], $operacion['servicios']);
                $operacion['resultados'] = array_map(function ($r) {
                    unset($r['tecnica']);

                    return $r;
                }, $resultados[self::clave($clave)] ?? []);
                $datos[] = $operacion;
            }
        }

        return ['data' => $datos, 'meta' => ['truncado' => $truncado, 'maximo' => self::MAXIMO_EXPORTAR]];
    }

    /** Claves de las operaciones del listado con estos filtros y orden (hasta $maximo) y si había más. */
    private static function clavesDelListado(array $ctx, array $filtros, int $maximo): array
    {
        $q = self::operaciones($ctx);
        self::filtrar($q, $ctx, $filtros);
        $campos = self::CAMPOS_LISTA + self::CAMPOS_FICHA;
        $orden = (string) ($filtros['orden'] ?? '');
        if (isset($campos[$orden]) && in_array($orden, self::ordenesPermitidos($ctx), true)) {
            self::columnas($ctx, [$campos[$orden]], $q);
        }
        self::ordenar($q, $ctx, $orden, (string) ($filtros['sentido'] ?? ''));
        $claves = $q->limit($maximo + 1)
            ->get(['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD'])
            ->map(fn ($f) => [(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD])->all();

        return [array_slice($claves, 0, $maximo), count($claves) > $maximo];
    }

    /** Máximo de PDF de informes que se descargan de una vez en un ZIP. */
    public const MAXIMO_PDFS = 100;

    /**
     * Los PDF de los informes vigentes de las operaciones del listado con estos filtros y orden
     * (hasta MAXIMO_PDFS, sin repetir el informe de varias operaciones), para descargarlos juntos.
     * Cada uno: ['id', 'codigo', 'documento' (fila de DOCFAT)]. No marca nada como visto.
     */
    public static function pdfsDelListado(array $ctx, array $filtros): array
    {
        [$claves, $truncado] = self::clavesDelListado($ctx, $filtros, self::MAXIMO_EXPORTAR);

        $out = [];
        foreach (array_chunk($claves, 200) as $lote) {
            $q = DB::connection('dynamic')->table('LABIYO as IYO')
                ->join('LABINF as INF', function ($j) {
                    $j->on('INF.DEL3COD', '=', 'IYO.INF3DEL')->on('INF.INF1SER', '=', 'IYO.INF3SER')->on('INF.INF1COD', '=', 'IYO.INF3COD');
                })
                ->where(fn ($w) => self::whereClaves($w, $lote, 'IYO.OPE3DEL', 'IYO.OPE3SER', 'IYO.OPE3COD'));
            self::informeVigente($q, $ctx);
            $porOperacion = $q->orderByDesc('INF.INF1COD')
                ->get(['IYO.OPE3DEL', 'IYO.OPE3SER', 'IYO.OPE3COD', 'INF.DEL3COD', 'INF.INF1SER', 'INF.INF1COD'])
                ->groupBy(fn ($i) => self::clave([(string) $i->OPE3DEL, (string) $i->OPE3SER, (int) $i->OPE3COD]));
            $informes = $porOperacion->flatten(1)
                ->map(fn ($i) => [(string) $i->DEL3COD, (string) $i->INF1SER, (int) $i->INF1COD])->unique()->values()->all();
            $pdfs = self::pdfs($informes);

            // En el orden del listado
            foreach ($lote as $operacion) {
                foreach ($porOperacion[self::clave($operacion)] ?? [] as $i) {
                    $informe = [(string) $i->DEL3COD, (string) $i->INF1SER, (int) $i->INF1COD];
                    $clave = self::clave($informe);
                    if (isset($out[$clave]) || ! isset($pdfs[$clave])) {
                        continue;
                    }
                    if (count($out) === self::MAXIMO_PDFS) {
                        return ['data' => array_values($out), 'truncado' => true];
                    }
                    $out[$clave] = [
                        'id'        => self::id($informe),
                        'codigo'    => VeolabCodes::format('LABINF', (string) $informe[2], $informe[0], $informe[1]),
                        'documento' => $pdfs[$clave],
                    ];
                }
            }
        }

        return ['data' => array_values($out), 'truncado' => $truncado];
    }

    /** Un cliente ha descargado estos informes: quedan como vistos (como al abrir su PDF). */
    public static function informesDescargados(array $ctx, array $ids): void
    {
        if ($ctx['cliente'] !== null) {
            self::marcarVistos($ctx, array_map(fn ($id) => self::claveDeId($id), $ids));
        }
    }

    /** Máximo de resultados en la evolución de un parámetro (los más recientes). */
    public const MAXIMO_EVOLUCION = 300;

    /**
     * Evolución de un parámetro (técnica) en el punto de muestreo de una operación: los
     * resultados de ese parámetro en las operaciones del mismo cliente y punto que el usuario
     * puede ver, por fecha de recogida (o de recepción, si no la tiene o el perfil no la deja
     * ver), del más antiguo al más reciente. null si no puede verla.
     */
    public static function evolucion(array $ctx, string $id, string $tecnicaId): ?array
    {
        $clave = self::claveDeId($id);
        $tecnica = self::tecnicaDeId($tecnicaId);
        $fecha = self::fechaEvolucion($ctx);
        if ($clave === null || $tecnica === null || $fecha === null || ! self::verEvolucion($ctx)) {
            return null;
        }
        [$del, $ser, $cod] = $clave;
        $origen = self::operaciones($ctx)->where('OPE.DEL3COD', $del)->where('OPE.OPE1SER', $ser)->where('OPE.OPE1COD', $cod)
            ->first(['OPE.CLI2DEL', 'OPE.CLI2COD', 'OPE.PUM2COD']);
        if (! $origen || trim((string) ($origen->PUM2COD ?? '')) === '') {
            return null;
        }

        $filas = self::operaciones($ctx)
            ->where('OPE.CLI2DEL', $origen->CLI2DEL)->where('OPE.CLI2COD', $origen->CLI2COD)->where('OPE.PUM2COD', $origen->PUM2COD)
            ->whereExists(fn ($w) => $w->from('LABRES')->whereColumn('LABRES.OPE3DEL', 'OPE.DEL3COD')
                ->whereColumn('LABRES.OPE3SER', 'OPE.OPE1SER')->whereColumn('LABRES.OPE3COD', 'OPE.OPE1COD')
                ->where('LABRES.TEC3DEL', $tecnica[0])->where('LABRES.TEC3COD', $tecnica[1]))
            ->whereRaw("$fecha IS NOT NULL")
            ->orderByRaw("$fecha DESC")->orderByDesc('OPE.OPE1COD')
            ->limit(self::MAXIMO_EVOLUCION + 1)
            ->get(['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD', 'OPE.OPECINF', DB::raw("$fecha as FECHA_EVOLUCION")]);
        $truncado = $filas->count() > self::MAXIMO_EVOLUCION;
        $filas = $filas->take(self::MAXIMO_EVOLUCION)->reverse()->values();

        $claves = $filas->map(fn ($f) => [(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD])->all();
        $resultados = self::resultadosDe($ctx, $claves, $tecnica);
        // Los límites con el mismo permiso que el valor de referencia (RESCNOR), que es su expresión
        $limites = self::permitido($ctx, 'RESCNOR') ? self::limitesNormativa($claves, $tecnica) : [];
        $parametro = null;
        $puntos = [];
        foreach ($filas as $i => $f) {
            $r = $resultados[self::clave($claves[$i])][0] ?? null;
            if ($r === null) {
                continue;
            }
            $parametro ??= $r['nombre'];
            // La primera columna del informe («Resultado»), como el valor del parámetro. Sin
            // valor todavía (análisis en curso), no cuenta.
            $valor = $r['valores'][0] ?? null;
            if ($valor === null || trim($valor['valor']) === '') {
                continue;
            }
            $puntos[] = [
                'id'       => self::id($claves[$i]),
                'codigo'   => VeolabCodes::format('LABOPE', (string) $f->OPE1COD, $claves[$i][0], $claves[$i][1], (string) ($f->OPECINF ?? '')),
                'fecha'    => self::fecha((string) $f->FECHA_EVOLUCION),
                'valor'    => $valor['valor'] ?? null,
                'marca'    => $valor['marca'] ?? null,
                'unidades' => $r['unidades'] ?? null,
                // El valor de referencia como lo lee el cliente (RESCNOR; RESCLIM es el límite de
                // cuantificación) y sus límites, del intervalo de la normativa
                'referencia' => $r['normativa'] ?? null,
                'limites'    => $limites[self::clave($claves[$i])] ?? null,
            ];
        }

        $punto = DB::connection('dynamic')->table('LABPUM')->where('DEL3COD', $origen->CLI2DEL)->where('CLI3COD', $origen->CLI2COD)
            ->where('PUM1COD', $origen->PUM2COD)->value('PUMCDES');

        return [
            'data' => ['parametro' => $parametro, 'punto' => $punto === null ? null : (string) $punto, 'resultados' => $puntos],
            'meta' => ['truncado' => $truncado, 'maximo' => self::MAXIMO_EVOLUCION],
        ];
    }

    /**
     * Límites de la normativa de cada operación para la técnica, como LAB_LimitesNormativa de
     * Veolab 3: los del intervalo de la técnica en la normativa (LABTYN.TYNCRAN) del resultado
     * (LABRES.NOR2*) o, si no tiene, de su servicio (LABSER.NOR2*). Por clave de operación.
     */
    private static function limitesNormativa(array $claves, array $tecnica): array
    {
        if ($claves === [] || ! VeolabEsquema::tieneTabla('LABTYN') || ! VeolabEsquema::tieneColumna('LABRES', 'SER2COD')
            || ! VeolabEsquema::tieneColumna('LABSER', 'NOR2COD')) {
            return [];
        }
        $propia = VeolabEsquema::tieneColumna('LABRES', 'NOR2COD');
        $delServicio = fn ($w) => $w->whereColumn('LABSER.NOR2DEL', 'LABTYN.NOR3DEL')->whereColumn('LABSER.NOR2COD', 'LABTYN.NOR3COD');

        $filas = DB::connection('dynamic')->table('LABRES')
            ->leftJoin('LABSER', function ($j) {
                $j->on('LABSER.DEL3COD', '=', 'LABRES.SER2DEL')->on('LABSER.SER1COD', '=', 'LABRES.SER2COD');
            })
            ->join('LABTYN', function ($j) use ($propia, $delServicio) {
                $j->on('LABTYN.TEC3DEL', '=', 'LABRES.TEC3DEL')->on('LABTYN.TEC3COD', '=', 'LABRES.TEC3COD');
                if (! $propia) {
                    $j->where($delServicio);

                    return;
                }
                $j->where(fn ($w) => $w
                    ->where(fn ($a) => $a->where('LABRES.NOR2COD', '<>', '')
                        ->whereColumn('LABRES.NOR2DEL', 'LABTYN.NOR3DEL')->whereColumn('LABRES.NOR2COD', 'LABTYN.NOR3COD'))
                    ->orWhere(fn ($a) => $a->where(fn ($b) => $b->whereNull('LABRES.NOR2COD')->orWhere('LABRES.NOR2COD', ''))
                        ->where($delServicio)));
            })
            ->where('LABRES.TEC3DEL', $tecnica[0])->where('LABRES.TEC3COD', $tecnica[1])
            ->where(fn ($w) => self::whereClaves($w, $claves, 'LABRES.OPE3DEL', 'LABRES.OPE3SER', 'LABRES.OPE3COD'))
            ->get(['LABRES.OPE3DEL', 'LABRES.OPE3SER', 'LABRES.OPE3COD', 'LABTYN.TYNCRAN']);

        $out = [];
        foreach ($filas as $f) {
            $limites = self::limitesDeIntervalo((string) ($f->TYNCRAN ?? ''));
            if ($limites !== null) {
                $out[self::clave([(string) $f->OPE3DEL, (string) $f->OPE3SER, (int) $f->OPE3COD])] ??= $limites;
            }
        }

        return $out;
    }

    /**
     * Límites de un intervalo de Veolab («[6,5;9,5]», «(&;250]», «(0,1;&)»), como LAB_PartesRango y
     * LAB_LimitesNormativa: los extremos del primer intervalo que son números; vacío o «&» es
     * infinito (null), y un extremo con cálculos («LS*1,1») tampoco se sabe aquí. null si está mal
     * escrito o no tiene ningún extremo numérico.
     *
     * @return array{minimo: ?float, maximo: ?float}|null
     */
    public static function limitesDeIntervalo(string $intervalo): ?array
    {
        $texto = str_replace('*', '', $intervalo);   // LAB_SIMBOLO_RANGONORMATIVA
        $separador = str_contains($texto, ';') ? ';' : ',';
        $partes = [];
        $estado = 0;   // 0 fuera de un intervalo, 1 extremo inferior, 2 extremo superior
        $nivel = 0;
        $comillas = false;
        $ini = $fin = '';
        foreach (mb_str_split($texto) as $car) {
            if ($estado === 0) {
                if ($car === '[' || $car === '(') {
                    [$estado, $nivel, $comillas, $ini, $fin] = [1, 0, false, '', ''];
                } elseif ($car === ']' || $car === ')') {
                    return null;
                }

                continue;
            }
            $anadir = true;
            if ($car === '"') {
                $comillas = ! $comillas;
            } elseif ($comillas) {
                // texto de una función: tal cual
            } elseif ($car === '(') {
                $nivel++;
            } elseif ($car === ')' && $nivel > 0) {
                $nivel--;
            } elseif (($car === ')' || $car === ']') && $nivel === 0) {
                if ($estado !== 2) {
                    return null;   // falta el separador entre los extremos
                }
                $partes[] = [trim($ini), trim($fin)];
                $estado = 0;
                $anadir = false;
            } elseif ($car === $separador && $nivel === 0 && $estado === 1) {
                $estado = 2;
                $anadir = false;
            }
            if ($anadir) {
                $estado === 1 ? $ini .= $car : $fin .= $car;
            }
        }
        if ($estado !== 0 || $partes === []) {
            return null;
        }
        [$minimo, $maximo] = array_map(fn ($e) => self::numeroDeExtremo($e), $partes[0]);

        return $minimo === null && $maximo === null ? null : ['minimo' => $minimo, 'maximo' => $maximo];
    }

    /** Un extremo numérico de un intervalo (coma decimal; «1.000» son mil), o null. */
    private static function numeroDeExtremo(string $extremo): ?float
    {
        $v = str_replace(' ', '', $extremo);
        if (preg_match('/^[-+]?[1-9]\d{0,2}(\.\d{3})+(,\d+)?$/', $v)) {
            return (float) str_replace(['.', ','], ['', '.'], $v);
        }
        if (preg_match('/^[-+]?\d+([.,]\d+)?$/', $v)) {
            return (float) str_replace(',', '.', $v);
        }

        return null;
    }

    /** ¿Puede ver la evolución? Hace falta ver el punto, el nombre de los parámetros y una fecha. */
    private static function verEvolucion(array $ctx): bool
    {
        return self::permitido($ctx, 'LABPUM.PUMCDES') && self::verParametros($ctx) && self::fechaEvolucion($ctx) !== null;
    }

    /** Fecha de cada resultado en la evolución: la de recogida o, si no la tiene, la de recepción. */
    private static function fechaEvolucion(array $ctx): ?string
    {
        $recogida = self::permitido($ctx, 'LABOPE.OPETREC');
        $recepcion = self::permitido($ctx, 'LABOPE.OPETREP');

        return match (true) {
            $recogida && $recepcion => 'COALESCE(OPE.OPETREC, OPE.OPETREP)',
            $recogida               => 'OPE.OPETREC',
            $recepcion              => 'OPE.OPETREP',
            default                 => null,
        };
    }

    /** Identificador opaco de una técnica (delegación, código). */
    private static function idTecnica(string $del, string $cod): string
    {
        return rtrim(strtr(base64_encode(json_encode([$del, $cod])), '+/', '-_'), '=');
    }

    /** Clave [delegación, código] de una técnica, o null si el identificador no es válido. */
    private static function tecnicaDeId(string $id): ?array
    {
        $json = base64_decode(strtr($id, '-_', '+/'), true);
        $clave = $json === false ? null : json_decode($json, true);

        return is_array($clave) && count($clave) === 2 && is_string($clave[0]) && is_string($clave[1]) ? $clave : null;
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
        $fila = $q->first([...self::columnas($ctx, $campos, $q), 'OPE.PUM2COD']);
        if (! $fila) {
            return null;
        }

        $servicios = self::verServicios($ctx) ? self::servicios($ctx, [$clave]) : [];
        $informes = self::informes($ctx, [$clave]);
        $datos = self::operacion($ctx, $fila, $campos, $servicios, $informes);
        $datos['resultados'] = self::resultados($ctx, $del, $ser, $cod);
        // ¿Se puede ver la evolución de sus parámetros en su punto de muestreo?
        $datos['evolucion'] = trim((string) ($fila->PUM2COD ?? '')) !== '' && self::verEvolucion($ctx);

        if ($ctx['cliente'] !== null) {
            self::marcarVistos($ctx, array_map(fn ($i) => self::claveDeId($i['id']), $datos['informes']));
        }

        return $datos;
    }

    /** Minutos que se guardan las cifras del inicio (las cuentas sobre todas las operaciones) y las opciones de los filtros. */
    public const MINUTOS_RESUMEN = 10;

    /** Último estado «en curso» (sin validar): de Registrada a Finalizada. */
    public const EN_CURSO_HASTA = 4;

    /**
     * Resumen para el inicio, solo con lo que el usuario puede ver: cada cifra es null si su
     * perfil no ve el campo en el que se basa. Se guarda unos minutos, porque en un laboratorio
     * grande las cuentas tardan; cuando el cliente abre un informe se borra, para que los nuevos
     * no sigan contando el que acaba de ver.
     */
    public static function resumen(array $ctx): array
    {
        return Cache::remember(self::claveResumen($ctx), now()->addMinutes(self::MINUTOS_RESUMEN), function () use ($ctx) {
            $nuevos = null;
            if ($ctx['cliente'] !== null && self::filtroPermitido($ctx, 'nuevos')) {
                $q = self::operaciones($ctx);
                self::filtrar($q, $ctx, ['nuevos' => 1]);
                $nuevos = $q->count();
            }

            return ['nuevos' => $nuevos] + self::cifras($ctx)
                + ['ultimos' => array_slice(self::listado($ctx, ['con_pdf' => 1], 1)['data'], 0, 5)];
        });
    }

    /**
     * Clave del resumen del usuario. Lleva la generación de la base de datos: al abrir un informe
     * cambian los nuevos de todos los usuarios del cliente, no solo los del que lo abre.
     */
    private static function claveResumen(array $ctx): string
    {
        return self::claveCache('inicio', $ctx);
    }

    /** Clave de caché de lo que ve el usuario ($datos: su contexto y lo que pide), con la generación de la base. */
    private static function claveCache(string $que, mixed $datos): string
    {
        $bd = DB::connection('dynamic')->getDatabaseName();

        return "veolab.web.{$que}.{$bd}.".Cache::get(self::claveGeneracion($bd), 0).'.'.md5(serialize($datos));
    }

    private static function claveGeneracion(string $bd): string
    {
        return "veolab.web.inicio.generacion.{$bd}";
    }

    /**
     * Cuentas del resumen: cuántas operaciones hay en cada estado (con el índice del estado,
     * rápido) y, en una sola pasada por las del último año, cuántas se recibieron cada mes y
     * cuántas se enviaron este. Sin índices por fecha en LABOPE, esa pasada es la que tarda.
     */
    private static function cifras(array $ctx): array
    {
        $ahora = now('Europe/Madrid');
        $meses = [];
        for ($m = $ahora->copy()->startOfMonth()->subMonths(11), $i = 0; $i < 12; $i++, $m->addMonth()) {
            $meses[] = $m->copy();
        }
        $fecha = fn ($m) => $m->format('Y-m-d H:i:s');
        $recepcion = self::permitido($ctx, 'LABOPE.OPETREP');
        $envio = self::permitido($ctx, 'LABOPE.OPEDENV');

        $porEstado = null;
        $terminadas = null;
        if (self::permitido($ctx, 'LABOPE.OPENEST')) {
            [$desde, $hasta] = self::rangoEstados($ctx);
            $cuentas = self::operaciones($ctx)->groupBy('OPE.OPENEST')->select('OPE.OPENEST')->selectRaw('COUNT(*) as total')
                ->get()->mapWithKeys(fn ($f) => [(int) $f->OPENEST => (int) $f->total]);
            // La gráfica es del trabajo que aún no ha salido; enviadas y archivadas son el histórico
            // (cientos de miles en un laboratorio grande) y van aparte, solo con su total
            $estados = fn (int $de, int $a) => $de > $a ? []
                : array_map(fn ($e) => ['estado' => $e, 'total' => $cuentas[$e] ?? 0], range($de, $a));
            $porEstado = $estados($desde, min($hasta, self::ENVIADA - 1));
            $terminadas = $estados(max($desde, self::ENVIADA), $hasta);
        }

        $fila = null;
        if ($recepcion || $envio) {
            $q = self::operaciones($ctx)->selectRaw('COUNT(*) as total');
            if ($recepcion) {
                foreach ($meses as $i => $m) {
                    $q->selectRaw("SUM(CASE WHEN OPE.OPETREP >= ? AND OPE.OPETREP < ? THEN 1 ELSE 0 END) as m$i",
                        [$fecha($m), $fecha($m->copy()->addMonth())]);
                }
            }
            if ($envio) {
                $q->selectRaw('SUM(CASE WHEN OPE.OPEDENV >= ? THEN 1 ELSE 0 END) as enviados', [$fecha($meses[11])]);
            }
            $q->where(function ($w) use ($recepcion, $envio, $meses, $fecha) {
                if ($recepcion) {
                    $w->orWhere('OPE.OPETREP', '>=', $fecha($meses[0]));
                }
                if ($envio) {
                    $w->orWhere('OPE.OPEDENV', '>=', $fecha($meses[11]));
                }
            });
            $fila = $q->first();
        }
        $porMes = $recepcion ? array_map(fn ($i) => ['mes' => $meses[$i]->format('Y-m'), 'total' => (int) ($fila->{"m$i"} ?? 0)],
            array_keys($meses)) : null;

        return [
            'en_curso'      => $porEstado === null ? null
                : array_sum(array_column(array_filter($porEstado, fn ($e) => $e['estado'] <= self::EN_CURSO_HASTA), 'total')),
            'recibidos_mes' => $porMes === null ? null : $porMes[11]['total'],
            'enviados_mes'  => $envio ? (int) ($fila->enviados ?? 0) : null,
            'por_mes'       => $porMes,
            'por_estado'    => $porEstado,
            'terminadas'    => $terminadas,
            'calculado'     => $ahora->format('Y-m-d\TH:i:s'),
        ];
    }

    /**
     * Informes nuevos de un cliente, para los avisos: los mismos que marca «nuevo» la web
     * (visibles, sin abrir y de los últimos 60 días), los más recientes primero. Cada uno con la
     * operación y su descripción si el perfil la ve. Vacío para usuarios internos.
     */
    public static function avisables(array $ctx, int $maximo = 500): array
    {
        if ($ctx['cliente'] === null || ! self::filtroPermitido($ctx, 'nuevos')) {
            return [];
        }
        $q = self::operaciones($ctx);
        self::filtrar($q, $ctx, ['nuevos' => 1]);
        $filas = $q->orderByDesc('OPE.OPE1COD')->limit($maximo)->get(self::columnas($ctx, ['LABOPE.OPECDES'], $q));
        $claves = $filas->map(fn ($f) => [(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD])->all();
        $informes = self::informes($ctx, $claves);

        $out = [];
        foreach ($filas as $f) {
            $clave = [(string) $f->DEL3COD, (string) $f->OPE1SER, (int) $f->OPE1COD];
            foreach ($informes[self::clave($clave)] ?? [] as $informe) {
                if (! $informe['nuevo']) {
                    continue;
                }
                $out[] = [
                    'informe'     => $informe['id'],
                    'codigo'      => $informe['codigo'],
                    'operacion'   => self::id($clave),
                    'analisis'    => VeolabCodes::format('LABOPE', (string) $clave[2], $clave[0], $clave[1], (string) ($f->OPECINF ?? '')),
                    'descripcion' => self::permitido($ctx, 'LABOPE.OPECDES') && trim((string) ($f->OPECDES ?? '')) !== ''
                        ? trim((string) $f->OPECDES) : null,
                    'fecha'       => $informe['fecha_envio'] ?? $informe['fecha'],
                    'pdf'         => $informe['pdf'],
                ];
            }
        }

        return $out;
    }

    /** Tipos de notificación a clientes de Veolab (ACCNOT.NOTCTIP) que se muestran en la web. */
    public const NOTIFICACIONES_CLIENTE = ['B' => 'recibida', 'M' => 'marcas'];

    /**
     * Notificaciones a clientes que ha creado Veolab para este usuario (ACCNOT): muestra recibida y
     * valores marcados, de operaciones que el usuario ve. Veolab solo las crea con el módulo de
     * comunicaciones y el modo de notificación a clientes «Usuario» o «Ambos»; la de informe nuevo
     * no se usa porque la web ya avisa de los informes por su cuenta. Las más recientes primero.
     */
    public static function notificacionesCliente(array $ctx, string $usuDel, string $usuCod, int $dias, int $maximo = 200): array
    {
        if ($ctx['cliente'] === null || ! self::conNotificaciones()) {
            return [];
        }
        $db = DB::connection('dynamic');
        $filas = $db->table('ACCNOT')
            ->where('USU2DEL', $usuDel)->where('USU2COD', $usuCod)
            ->whereIn('NOTCTIP', array_keys(self::NOTIFICACIONES_CLIENTE))
            ->where('NOTTFEC', '>=', now('Europe/Madrid')->subDays($dias)->format('Y-m-d'))
            ->whereNotNull('OPE2COD')->where('OPE2COD', '>', 0)
            ->orderByDesc('NOTTFEC')->limit($maximo)
            ->get(['NOTCTIP', 'NOTTFEC', 'NOTCAVI', 'OPE2DEL', 'OPE2SER', 'OPE2COD']);
        if ($filas->isEmpty()) {
            return [];
        }

        // Solo las de operaciones que el usuario ve (en una segunda consulta, por la clave primaria)
        $claves = $filas->map(fn ($f) => [(string) $f->OPE2DEL, (string) $f->OPE2SER, (int) $f->OPE2COD])
            ->unique(fn ($c) => self::clave($c))->values()->all();
        $q = self::operaciones($ctx)->where(fn ($w) => self::whereClaves($w, $claves, 'OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD'));
        $operaciones = $q->get(self::columnas($ctx, ['LABOPE.OPECDES'], $q))
            ->keyBy(fn ($o) => self::clave([(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD]));

        $out = [];
        foreach ($filas as $f) {
            $clave = [(string) $f->OPE2DEL, (string) $f->OPE2SER, (int) $f->OPE2COD];
            $op = $operaciones[self::clave($clave)] ?? null;
            if ($op === null) {
                continue;
            }
            $out[] = [
                'tipo'        => self::NOTIFICACIONES_CLIENTE[(string) $f->NOTCTIP],
                'operacion'   => self::id($clave),
                'analisis'    => VeolabCodes::format('LABOPE', (string) $clave[2], $clave[0], $clave[1], (string) ($op->OPECINF ?? '')),
                'descripcion' => self::permitido($ctx, 'LABOPE.OPECDES') && trim((string) ($op->OPECDES ?? '')) !== ''
                    ? trim((string) $op->OPECDES) : null,
                // Texto de los avisos de las marcas aplicadas (LABMAR.MARCAVI), tal como lo guarda Veolab
                'aviso'       => trim((string) ($f->NOTCAVI ?? '')) !== '' ? trim((string) $f->NOTCAVI) : null,
                'fecha'       => (string) $f->NOTTFEC,
            ];
        }

        return $out;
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
            self::marcarVistos($ctx, [[$del, $ser, $cod]]);
        }

        return $documento;
    }

    /** ¿Puede el usuario usar este filtro? Solo los de campos que ve. */
    public static function filtroPermitido(array $ctx, string $filtro): bool
    {
        return match ($filtro) {
            'servicio'  => self::verServicios($ctx),
            'parametro' => self::verParametros($ctx),
            'marca'     => self::verParametros($ctx),
            'cliente'  => self::verCliente($ctx),
            // Solo se marcan como vistos los que abre un cliente: al personal no se le dice «Nuevo»
            'nuevos'   => $ctx['cliente'] !== null && self::conVisto(),
            default    => array_key_exists($filtro, self::FILTROS)
                && (self::FILTROS[$filtro] === null || self::permitido($ctx, self::FILTROS[$filtro])),
        };
    }

    /** Columnas por las que el usuario puede ordenar el listado ('codigo' siempre). */
    public static function ordenesPermitidos(array $ctx): array
    {
        $campos = self::CAMPOS_LISTA + self::CAMPOS_FICHA;

        return array_merge(['codigo'], array_values(array_filter(array_keys(self::ORDEN),
            fn ($clave) => self::permitido($ctx, $campos[$clave]))));
    }

    /**
     * Opciones de los filtros: servicios, puntos de muestreo, matrices y estados
     * que el usuario puede usar, la lista de filtros disponibles y las columnas
     * por las que puede ordenar. Se guardan unos minutos por usuario (contexto) y cliente elegido,
     * como el resumen del inicio y con su misma generación: buscar las matrices, servicios y
     * parámetros de las operaciones de un cliente grande tarda.
     */
    public static function filtros(array $ctx, ?string $cliente = null): array
    {
        return Cache::remember(self::claveCache('filtros', [$ctx, $cliente]), now()->addMinutes(self::MINUTOS_RESUMEN),
            fn () => self::leerFiltros($ctx, $cliente));
    }

    private static function leerFiltros(array $ctx, ?string $cliente): array
    {
        $db = DB::connection('dynamic');
        $out = ['clientes' => [], 'servicios' => [], 'puntos' => [], 'matrices' => [], 'estados' => [], 'marcas' => []];

        if (self::verCliente($ctx)) {
            // Un cliente, el suyo y sus subclientes; el personal, todos los de su delegación
            $q = $db->table('SINCLI');
            if ($ctx['clientes'] !== null) {
                $q->where(function ($w) use ($ctx) {
                    foreach ($ctx['clientes'] as [$del, $cod]) {
                        $w->orWhere(fn ($o) => $o->where('DEL3COD', $del)->where('CLI1COD', $cod));
                    }
                });
            } else {
                self::deSuDelegacion($q, $ctx, 'DEL3COD');
                if (($ctx['asociados'] ?? null) !== null) {
                    $q->where(function ($w) use ($ctx) {
                        foreach ($ctx['asociados'] as [$del, $cod]) {
                            $w->orWhere(fn ($o) => $o->where('DEL3COD', $del)->where('CLI1COD', $cod));
                        }
                    });
                }
            }
            $out['clientes'] = $q->get(['DEL3COD', 'CLI1COD', 'CLICNOM'])
                ->map(fn ($c) => ['id' => self::id([(string) $c->DEL3COD, (string) $c->CLI1COD]), 'nombre' => trim((string) $c->CLICNOM) ?: (string) $c->CLI1COD])
                ->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        }

        if (self::permitido($ctx, 'LABMAT.MATCDES')) {
            // Un cliente ve las de sus operaciones (con su índice, rápido); el personal del
            // laboratorio, el catálogo: buscarlas en todas las operaciones tarda segundos
            $usadas = $ctx['cliente'] === null ? null : self::operaciones($ctx)->whereNotNull('OPE.MAT2COD')->distinct()
                ->get(['OPE.MAT2DEL', 'OPE.MAT2COD'])->groupBy('MAT2DEL');
            $out['matrices'] = $usadas?->isEmpty() ? collect() : $db->table('LABMAT as MAT')
                ->when($usadas === null, fn ($q) => self::deSuDelegacion($q, $ctx, 'MAT.DEL3COD'))
                ->when($usadas !== null, fn ($q) => $q->where(function ($w) use ($usadas) {
                    foreach ($usadas as $del => $filas) {
                        $w->orWhere(fn ($o) => $o->where('MAT.DEL3COD', (string) $del)
                            ->whereIn('MAT.MAT1COD', $filas->pluck('MAT2COD')->map(fn ($c) => (string) $c)->all()));
                    }
                }))
                ->get(['MAT.DEL3COD', 'MAT.MAT1COD', 'MAT.MATCDES'])
                ->map(fn ($m) => [
                    'id'     => self::id([(string) $m->DEL3COD, (string) $m->MAT1COD]),
                    'nombre' => (string) ($m->MATCDES ?: $m->MAT1COD),
                ])
                ->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        }

        if (self::verServicios($ctx)) {
            // Como las matrices: a un cliente, los de sus operaciones; al laboratorio, el catálogo
            // (con los dados de baja, que siguen en operaciones antiguas)
            $usados = $ctx['cliente'] === null ? null : self::operaciones($ctx)
                ->join('LABOYS as OYS', function ($j) {
                    $j->on('OYS.OPE3DEL', '=', 'OPE.DEL3COD')->on('OYS.OPE3SER', '=', 'OPE.OPE1SER')->on('OYS.OPE3COD', '=', 'OPE.OPE1COD');
                })
                ->distinct()->get(['OYS.SER3DEL', 'OYS.SER3COD'])->groupBy('SER3DEL');
            $out['servicios'] = $usados?->isEmpty() ? collect() : $db->table('LABSER as SER')
                ->when($usados === null, fn ($q) => self::deSuDelegacion($q, $ctx, 'SER.DEL3COD'))
                ->when($usados !== null, fn ($q) => $q->where(function ($w) use ($usados) {
                    foreach ($usados as $del => $filas) {
                        $w->orWhere(fn ($o) => $o->where('SER.DEL3COD', (string) $del)
                            ->whereIn('SER.SER1COD', $filas->pluck('SER3COD')->map(fn ($c) => (string) $c)->all()));
                    }
                }))
                ->get(['SER.DEL3COD', 'SER.SER1COD', 'SER.SERCNOM', 'SER.SERCNOI'])
                ->map(fn ($s) => [
                    'id'     => self::id([(string) $s->DEL3COD, (string) $s->SER1COD]),
                    'nombre' => self::nombreSegunPerfil($ctx, 'LABSER.SERCNOI', $s->SERCNOI, 'LABSER.SERCNOM', $s->SERCNOM) ?? (string) $s->SER1COD,
                ])
                ->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        }

        if (self::permitido($ctx, 'LABPUM.PUMCDES')) {
            // Los puntos son de cada cliente: los de sus clientes o, para el personal, los del cliente
            // elegido en el filtro (todos los del laboratorio serían demasiados)
            $elegido = $cliente === null ? null : self::claveDe($cliente, 2);
            $clientes = $ctx['clientes'] ?? ($elegido === null ? [] : [[(string) $elegido[0], (string) $elegido[1]]]);
            if ($ctx['clientes'] !== null && $elegido !== null) {
                $clientes = array_values(array_filter($clientes, fn ($c) => $c === [(string) $elegido[0], (string) $elegido[1]]));
            } elseif (($ctx['asociados'] ?? null) !== null && $elegido !== null
                && ! in_array([(string) $elegido[0], (string) $elegido[1]], $ctx['asociados'], true)) {
                $clientes = [];
            } elseif ($ctx['clientes'] === null && $elegido !== null && $ctx['delegacion'] !== ''
                && ! in_array((string) $elegido[0], [$ctx['delegacion'], ''], true)) {
                // El personal solo ve los puntos de los clientes de su delegación (o comunes)
                $clientes = [];
            }
            $varios = count($clientes) > 1;
            $out['puntos'] = $clientes === [] ? [] : $db->table('LABPUM as PUM')
                ->leftJoin('SINCLI as CLI', function ($j) {
                    $j->on('CLI.DEL3COD', '=', 'PUM.DEL3COD')->on('CLI.CLI1COD', '=', 'PUM.CLI3COD');
                })
                ->where(function ($w) use ($clientes) {
                    foreach ($clientes as [$del, $cod]) {
                        $w->orWhere(fn ($o) => $o->where('PUM.DEL3COD', $del)->where('PUM.CLI3COD', $cod));
                    }
                })
                ->get(['PUM.DEL3COD', 'PUM.CLI3COD', 'PUM.PUM1COD', 'PUM.PUMCDES', 'CLI.CLICNOM'])
                ->map(fn ($p) => [
                    'id'     => self::id([(string) $p->DEL3COD, (string) $p->CLI3COD, (string) $p->PUM1COD]),
                    // Con varios clientes, de cuál es cada punto
                    'nombre' => (string) ($p->PUMCDES ?: $p->PUM1COD).($varios ? ' · '.(trim((string) $p->CLICNOM) ?: $p->CLI3COD) : ''),
                ])
                ->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        }

        if (self::verParametros($ctx)) {
            // A un cliente, las que tienen sus resultados (también las dadas de baja); al
            // laboratorio, las vigentes
            $usadas = $ctx['cliente'] === null ? null : self::marcadas(self::operaciones($ctx)
                ->join('LABCOR as COR', function ($j) {
                    $j->on('COR.OPE3DEL', '=', 'OPE.DEL3COD')->on('COR.OPE3SER', '=', 'OPE.OPE1SER')->on('COR.OPE3COD', '=', 'OPE.OPE1COD');
                }))
                ->distinct()->get(['COR.MAR2DEL', 'COR.MAR2COD']);
            $out['marcas'] = $usadas?->isEmpty() ? [] : $db->table('LABMAR')
                ->when($usadas === null, fn ($q) => $q->where(fn ($w) => $w->whereNull('MARBBAJ')->orWhere('MARBBAJ', '<>', 'T')))
                ->when($usadas !== null, fn ($q) => $q->where(function ($w) use ($usadas) {
                    foreach ($usadas->groupBy('MAR2DEL') as $del => $filas) {
                        $w->orWhere(fn ($o) => $o->where('DEL3COD', (string) $del)->whereIn('MAR1COD', $filas->pluck('MAR2COD')->all()));
                    }
                }))
                ->orderBy('MARCDES')->get(['DEL3COD', 'MAR1COD', 'MARCDES', 'MARNCOF', 'MARNCOB', 'MARCESF'])
                ->map(fn ($m) => ['id' => self::id([(string) $m->DEL3COD, (string) $m->MAR1COD])] + self::marca($m))->values()->all();
        }

        if (self::permitido($ctx, 'LABOPE.OPENEST')) {
            [$desde, $hasta] = self::rangoEstados($ctx);
            $out['estados'] = $desde <= $hasta ? range($desde, $hasta) : [];
        }

        $out['disponibles'] = array_values(array_filter(array_keys(self::FILTROS), fn ($f) => self::filtroPermitido($ctx, $f)));
        $out['ordenes'] = self::ordenesPermitidos($ctx);

        return $out;
    }

    /** Identificador opaco de una clave compuesta (delegación, serie, código). */
    public static function id(array $clave): string
    {
        return rtrim(strtr(base64_encode(json_encode(array_values($clave))), '+/', '-_'), '=');
    }

    /** Código formateado del informe con ese id (como en Veolab), o '' si el id no es válido. */
    public static function codigoInforme(string $id): string
    {
        $clave = self::claveDeId($id);

        return $clave === null ? '' : VeolabCodes::format('LABINF', (string) $clave[2], $clave[0], $clave[1]);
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

    /** ¿Ve el usuario la operación con ese id? (para ligarle un mensaje, VeolabWebMensajes) */
    public static function operacionVisible(array $ctx, string $id): bool
    {
        $clave = self::claveDeId($id);

        return $clave !== null && self::operaciones($ctx)->where('OPE.DEL3COD', $clave[0])->where('OPE.OPE1SER', $clave[1])
            ->where('OPE.OPE1COD', $clave[2])->exists();
    }

    /** Operaciones que el usuario puede ver (alias OPE). */
    private static function operaciones(array $ctx): Builder
    {
        $q = DB::connection('dynamic')->table('LABOPE as OPE')
            ->where('OPE.OPE1COD', '>', 0)
            ->where(fn ($w) => $w->whereNull('OPE.OPEBANU')->orWhere('OPE.OPEBANU', '<>', 'T'));

        if ($ctx['delegacion'] !== '') {
            $q->whereIn('OPE.DEL3COD', [$ctx['delegacion'], '']);
        }
        if ($ctx['clientes'] !== null) {
            self::deClientes($q, $ctx['clientes']);
            // Con el orden por código y LIMIT, MySQL prefiere recorrer toda la tabla por la clave
            // primaria hacia atrás; con filtros que casan poco eso lee cientos de miles de filas.
            // El índice del cliente ya lleva la clave primaria: lee solo las suyas y en orden.
            if (self::hayIndiceCliente()) {
                $q->forceIndex('CLI2COD');
            }
        } elseif (($ctx['asociados'] ?? null) !== null) {
            // Como el escritorio: las de sus clientes asociados y las que no tienen cliente
            $q->where(function ($w) use ($ctx) {
                $w->whereNull('OPE.CLI2COD')->orWhere('OPE.CLI2COD', '');
                foreach ($ctx['asociados'] as [$del, $cod]) {
                    $w->orWhere(fn ($o) => $o->where('OPE.CLI2DEL', $del)->where('OPE.CLI2COD', $cod));
                }
            });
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

    /** Operaciones de estos clientes [[delegación, código], …]. */
    private static function deClientes(Builder $q, array $clientes): void
    {
        if (count($clientes) === 1) {
            $q->where('OPE.CLI2DEL', $clientes[0][0])->where('OPE.CLI2COD', $clientes[0][1]);

            return;
        }
        $q->where(function ($w) use ($clientes) {
            foreach ($clientes as [$del, $cod]) {
                $w->orWhere(fn ($o) => $o->where('OPE.CLI2DEL', $del)->where('OPE.CLI2COD', $cod));
            }
        });
    }

    /** Solo lo de la delegación del usuario y lo común (delegación ''), como sus operaciones. */
    private static function deSuDelegacion(Builder $q, array $ctx, string $columna): Builder
    {
        return $ctx['delegacion'] === '' ? $q : $q->whereIn($columna, [$ctx['delegacion'], '']);
    }

    /** ¿Tiene LABOPE el índice CLI2COD (CLI2DEL, CLI2COD)? Solo en MySQL, donde se fuerza. */
    private static function hayIndiceCliente(): bool
    {
        if (DB::connection('dynamic')->getDriverName() !== 'mysql') {
            return false;
        }

        return VeolabEsquema::tieneIndice('LABOPE', 'CLI2COD');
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

    /** Filtros del usuario, solo sobre campos que puede ver: un filtro que no puede usar no se aplica. */
    private static function filtrar(Builder $q, array $ctx, array $f): void
    {
        $puede = fn (string $filtro) => self::filtroPermitido($ctx, $filtro);
        $texto = trim((string) ($f['q'] ?? ''));
        if ($texto !== '') {
            $columnas = array_filter(['LABOPE.OPECREF' => 'OPE.OPECREF', 'LABOPE.OPECDES' => 'OPE.OPECDES'],
                fn ($campo) => self::permitido($ctx, $campo), ARRAY_FILTER_USE_KEY);
            // El código tal como se muestra («2024-000123»), además del número a secas
            $codigos = ctype_digit($texto) ? [] : self::porCodigoMostrado('LABOPE', 'OPE', $texto);
            if (! ctype_digit($texto) && $columnas === [] && $codigos === []) {
                $q->whereRaw('1 = 0');   // nada en lo que buscar: sin resultados, nunca todas
            } else {
                $q->where(function ($w) use ($texto, $columnas, $codigos) {
                    if (ctype_digit($texto)) {
                        $w->orWhere('OPE.OPE1COD', (int) $texto);
                    }
                    if ($codigos !== []) {
                        $w->orWhere(fn ($o) => self::whereClaves($o, $codigos, 'OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD'));
                    }
                    foreach ($columnas as $columna) {
                        $w->orWhere($columna, 'like', self::like($texto));
                    }
                });
            }
        }

        // Fechas: ?recepcion_desde=…; desde/hasta a secas son las de recepción
        $f['recepcion_desde'] ??= $f['desde'] ?? null;
        $f['recepcion_hasta'] ??= $f['hasta'] ?? null;
        foreach (self::FECHAS_FILTRO as $filtro => $campo) {
            if (! $puede($filtro)) {
                continue;
            }
            $columna = 'OPE.'.explode('.', $campo)[1];
            if (! empty($f["{$filtro}_desde"])) {
                $q->where($columna, '>=', $f["{$filtro}_desde"].' 00:00:00');
            }
            if (! empty($f["{$filtro}_hasta"])) {
                $q->where($columna, '<=', $f["{$filtro}_hasta"].' 23:59:59');
            }
        }

        $estados = self::listaEstados($f['estado'] ?? null);
        if ($estados !== [] && $puede('estado')) {
            $q->whereIn('OPE.OPENEST', $estados);
        }
        if (trim((string) ($f['referencia'] ?? '')) !== '' && $puede('referencia')) {
            $q->where('OPE.OPECREF', 'like', self::like(trim((string) $f['referencia'])));
        }
        if (trim((string) ($f['lugar'] ?? '')) !== '' && $puede('lugar')) {
            $q->where('OPE.OPECLUR', 'like', self::like(trim((string) $f['lugar'])));
        }
        if (! empty($f['servicio']) && $puede('servicio')) {
            $servicio = self::claveDe((string) $f['servicio'], 2);
            if ($servicio !== null) {
                $q->whereExists(function ($w) use ($servicio) {
                    $w->from('LABOYS')->whereColumn('LABOYS.OPE3DEL', 'OPE.DEL3COD')->whereColumn('LABOYS.OPE3SER', 'OPE.OPE1SER')
                        ->whereColumn('LABOYS.OPE3COD', 'OPE.OPE1COD')
                        ->where('LABOYS.SER3DEL', (string) $servicio[0])->where('LABOYS.SER3COD', (string) $servicio[1]);
                });
            }
        }
        if (! empty($f['matriz']) && $puede('matriz')) {
            $matriz = self::claveDe((string) $f['matriz'], 2);
            if ($matriz !== null) {
                $q->where('OPE.MAT2DEL', (string) $matriz[0])->where('OPE.MAT2COD', (string) $matriz[1]);
            }
        }
        if (! empty($f['cliente']) && $puede('cliente')) {
            $cliente = self::claveDe((string) $f['cliente'], 2);
            if ($cliente === null) {
                $q->whereRaw('1 = 0');
            } else {
                $q->where('OPE.CLI2DEL', (string) $cliente[0])->where('OPE.CLI2COD', (string) $cliente[1]);
            }
        }
        if (! empty($f['punto']) && $puede('punto')) {
            // El punto es de un cliente: [delegación del cliente, cliente, punto]
            $punto = self::claveDe((string) $f['punto'], 3);
            if ($punto !== null) {
                $q->where('OPE.CLI2DEL', (string) $punto[0])->where('OPE.CLI2COD', (string) $punto[1])
                    ->where('OPE.PUM2COD', (string) $punto[2]);
            } elseif ($ctx['clientes'] !== null && count($ctx['clientes']) === 1) {
                // Direcciones guardadas de antes, con solo el código del punto de su cliente
                $q->where('OPE.PUM2COD', (string) $f['punto']);
            } else {
                $q->whereRaw('1 = 0');
            }
        }
        if (trim((string) ($f['parametro'] ?? '')) !== '' && $puede('parametro')) {
            // Solo por los nombres que ve: el del informe (o el interno si no tiene, como en el PDF) o el interno
            $like = self::like(trim((string) $f['parametro']));
            $informe = self::permitido($ctx, 'RESCNOI');
            $interno = self::permitido($ctx, 'RESCNOM');
            $q->whereExists(function ($w) use ($like, $informe, $interno) {
                $w->from('LABRES')->whereColumn('LABRES.OPE3DEL', 'OPE.DEL3COD')->whereColumn('LABRES.OPE3SER', 'OPE.OPE1SER')
                    ->whereColumn('LABRES.OPE3COD', 'OPE.OPE1COD')
                    ->where(function ($o) use ($like, $informe, $interno) {
                        // Se busca sin las etiquetas de cursiva parcial: «Legionella spp» encuentra «<i>Legionella</i> spp.»
                        $sinCursiva = fn (string $col) => "REPLACE(REPLACE($col, '<i>', ''), '</i>', '') like ?";
                        if ($interno) {
                            $o->orWhereRaw($sinCursiva('LABRES.RESCNOM'), [$like]);
                        }
                        if ($informe) {
                            $o->orWhereRaw($sinCursiva('LABRES.RESCNOI'), [$like])->orWhere(fn ($v) => $v
                                ->where(fn ($n) => $n->whereNull('LABRES.RESCNOI')->orWhere('LABRES.RESCNOI', ''))
                                ->whereRaw($sinCursiva('LABRES.RESCNOM'), [$like]));
                        }
                    });
            });
        }
        if (! empty($f['marca']) && $puede('marca')) {
            $marca = $f['marca'] === 'cualquiera' ? null : self::claveDe((string) $f['marca'], 2);
            if ($f['marca'] !== 'cualquiera' && $marca === null) {
                $q->whereRaw('1 = 0');
            } else {
                $q->whereExists(fn ($w) => self::marcadas($w->from('LABCOR as COR')
                    ->whereColumn('COR.OPE3DEL', 'OPE.DEL3COD')->whereColumn('COR.OPE3SER', 'OPE.OPE1SER')
                    ->whereColumn('COR.OPE3COD', 'OPE.OPE1COD'))
                    ->when($marca !== null, fn ($c) => $c->where('COR.MAR2DEL', (string) $marca[0])->where('COR.MAR2COD', (string) $marca[1])));
            }
        }
        if (! empty($f['acreditados']) && $puede('acreditados')) {
            // Como el filtro de Veolab 3 (Informes.frm): informes marcados como acreditados
            self::conInforme($q, $ctx, fn ($w) => $w->where('INF.INFBACR', 'T'));
        }

        // Filtros sobre los informes de la operación (solo los vigentes que el usuario ve)
        $informe = trim((string) ($f['informe'] ?? ''));
        if ($informe !== '') {
            // Primero las operaciones de los informes con ese número (pocas: uno por serie y
            // delegación); comprobarlo operación a operación obligaría a recorrer todas las del cliente
            $informes = ctype_digit($informe) ? self::informesDeNumero((int) $informe) : self::porCodigoMostrado('LABINF', 'INF', $informe);
            $ops = $informes === [] ? [] : self::operacionesDeInforme($ctx, $informes);
            if ($ops === []) {
                $q->whereRaw('1 = 0');
            } else {
                $q->where(fn ($w) => self::whereClaves($w, $ops, 'OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD'));
            }
        }
        if (! empty($f['nuevos']) && $puede('nuevos')) {
            $limite = self::limiteNuevo();
            self::conInforme($q, $ctx, fn ($w) => $w->where(fn ($o) => $o->whereNull('INF.INFBVIC')->orWhere('INF.INFBVIC', '<>', 'T'))
                ->where(fn ($o) => $o->where('INF.INFDENV', '>=', $limite)
                    ->orWhere(fn ($c) => $c->whereNull('INF.INFDENV')->where('INF.INFDCRE', '>=', $limite))));
        }
        if (! empty($f['con_pdf'])) {
            self::conInforme($q, $ctx, fn ($w) => $w->whereExists(function ($d) {
                $d->from('DOCFAT')->where('DOCFAT.DIR2DEL', '')->where('DOCFAT.DIR2COD', 10)
                    ->whereColumn('DOCFAT.DEL3COD', 'INF.DEL3COD')->whereColumn('DOCFAT.INF2SER', 'INF.INF1SER')
                    ->whereColumn('DOCFAT.INF2COD', 'INF.INF1COD');
            }));
        }
    }

    /** Claves de las operaciones de los informes vigentes con ese número, de cualquier serie. */
    private static function operacionesDeInforme(array $ctx, array $informes): array
    {
        $q = DB::connection('dynamic')->table('LABINF as INF')
            ->join('LABIYO as IYO', function ($j) {
                $j->on('IYO.INF3DEL', '=', 'INF.DEL3COD')->on('IYO.INF3SER', '=', 'INF.INF1SER')->on('IYO.INF3COD', '=', 'INF.INF1COD');
            })
            ->where(fn ($w) => self::whereClaves($w, $informes, 'INF.DEL3COD', 'INF.INF1SER', 'INF.INF1COD'));
        self::informeVigente($q, $ctx);

        return $q->distinct()->limit(500)->get(['IYO.OPE3DEL', 'IYO.OPE3SER', 'IYO.OPE3COD'])
            ->map(fn ($o) => [(string) $o->OPE3DEL, (string) $o->OPE3SER, (int) $o->OPE3COD])->all();
    }

    /**
     * Claves de los informes con ese número (pocos: uno por serie y delegación). En dos pasos con
     * operacionesDeInforme: solo las claves, que MySQL saca de la clave primaria sin leer la tabla
     * (skip scan por serie); con más columnas, o en una sola consulta, la recorre entera.
     */
    private static function informesDeNumero(int $codigo): array
    {
        return DB::connection('dynamic')->table('LABINF')->where('INF1COD', $codigo)->limit(100)
            ->get(['DEL3COD', 'INF1SER', 'INF1COD'])
            ->map(fn ($i) => [(string) $i->DEL3COD, (string) $i->INF1SER, (int) $i->INF1COD])->all();
    }

    /**
     * Claves de las filas de $tabla (LABOPE, LABINF) cuyo código, tal como se muestra con
     * VeolabCodes::format (delegación, serie y ceros: «2024-000123»), es $texto. En la base de
     * datos se buscan los números que trae el texto (por la clave primaria, como informesDeNumero)
     * y el código entero se compara aquí. [] si el texto no es un código.
     */
    private static function porCodigoMostrado(string $tabla, string $prefijo, string $texto): array
    {
        preg_match_all('/\d+/', $texto, $m);
        $numeros = array_values(array_unique(array_map('intval', array_filter($m[0],
            fn ($n) => strlen(ltrim($n, '0')) <= 9))));
        if ($numeros === [] || count($numeros) > 4) {
            return [];
        }

        $buscado = mb_strtolower(trim($texto));
        $claves = [];
        $filas = DB::connection('dynamic')->table($tabla)->whereIn("{$prefijo}1COD", $numeros)->limit(2000)
            ->get(['DEL3COD', "{$prefijo}1SER", "{$prefijo}1COD"]);
        foreach ($filas as $f) {
            [$del, $ser, $cod] = [(string) $f->DEL3COD, (string) $f->{"{$prefijo}1SER"}, (string) $f->{"{$prefijo}1COD"}];
            // Con el formato de la tabla o sin él (las operaciones marcadas «:SINFORMATO» en OPECINF)
            foreach (['', ':SINFORMATO'] as $info) {
                if (mb_strtolower(VeolabCodes::format($tabla, $cod, $del, $ser, $info)) === $buscado) {
                    $claves[] = [$del, $ser, (int) $cod];
                    break;
                }
            }
        }

        return $claves;
    }

    /** La operación tiene algún informe vigente (y visible, para clientes) que cumple la condición. */
    private static function conInforme(Builder $q, array $ctx, \Closure $condicion): void
    {
        $q->whereExists(function ($w) use ($ctx, $condicion) {
            $w->from('LABIYO as IYO')
                ->join('LABINF as INF', function ($j) {
                    $j->on('INF.DEL3COD', '=', 'IYO.INF3DEL')->on('INF.INF1SER', '=', 'IYO.INF3SER')->on('INF.INF1COD', '=', 'IYO.INF3COD');
                })
                ->whereColumn('IYO.OPE3DEL', 'OPE.DEL3COD')->whereColumn('IYO.OPE3SER', 'OPE.OPE1SER')->whereColumn('IYO.OPE3COD', 'OPE.OPE1COD');
            self::informeVigente($w, $ctx);
            $condicion($w);
        });
    }

    /** Orden del listado: por una columna que el usuario ve y, a igualdad, por código; por defecto, los más recientes. */
    private static function ordenar(Builder $q, array $ctx, string $orden, string $sentido): void
    {
        $sentido = $sentido === 'asc' ? 'asc' : 'desc';
        if ($orden !== 'codigo') {
            if (in_array($orden, self::ordenesPermitidos($ctx), true)) {
                // La descripción es TEXT: ordenarla entera agota la memoria de ordenación de MySQL
                $orden === 'descripcion'
                    ? $q->orderByRaw('SUBSTR(OPE.OPECDES, 1, 100) '.$sentido)
                    : $q->orderBy(self::ORDEN[$orden], $sentido);
            }
            $sentido = 'desc';   // a igualdad, o con una columna que no puede usar, los más recientes
        }
        $q->orderBy('OPE.DEL3COD', $sentido)->orderBy('OPE.OPE1SER', $sentido)->orderBy('OPE.OPE1COD', $sentido);
    }

    /** Estados pedidos («4,6» o [4, 6]), de 0 a 7. */
    private static function listaEstados($valor): array
    {
        $lista = is_array($valor) ? $valor : explode(',', (string) $valor);

        return array_values(array_unique(array_map('intval', array_filter($lista,
            fn ($e) => is_numeric($e) && (int) $e >= 0 && (int) $e <= 7))));
    }

    /** Clave de un identificador opaco con el número de partes esperado, o null. */
    /** Clave de $partes partes de un id de la web (cliente, servicio, campo…), o null si no lo es. */
    public static function claveDe(string $id, int $partes): ?array
    {
        $json = base64_decode(strtr($id, '-_', '+/'), true);
        $clave = $json === false ? null : json_decode($json, true);

        if (! is_array($clave) || count($clave) !== $partes) {
            return null;
        }
        foreach ($clave as $parte) {
            if (! is_string($parte) && ! is_int($parte)) {
                return null;
            }
        }

        return array_values($clave);
    }

    private static function like(string $texto): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $texto).'%';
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
                case 'SINCLI':
                    $q->leftJoin('SINCLI as CLI', function ($j) {
                        $j->on('CLI.DEL3COD', '=', 'OPE.CLI2DEL')->on('CLI.CLI1COD', '=', 'OPE.CLI2COD');
                    });
                    $columnas[] = 'CLI.CLICNOM';
                    break;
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

    /** ¿Ve el nombre de los parámetros? («Parámetros (informe)» RESCNOI o «Parámetros» RESCNOM) */
    private static function verParametros(array $ctx): bool
    {
        return self::permitido($ctx, 'RESCNOI') || self::permitido($ctx, 'RESCNOM');
    }

    /**
     * Nombre de un servicio o parámetro según el perfil: el del informe si lo deja ver (o, si está
     * vacío, el interno, como sale en el PDF); si no, el interno. null si no ve ninguno o están vacíos.
     * Sin las etiquetas <i> de cursiva parcial (<i>Legionella</i> spp.), que solo valen en el informe:
     * como EXP_QuitarCursiva de Veolab en las rejillas y en Excel.
     */
    private static function nombreSegunPerfil(array $ctx, string $campoInforme, $informe, string $campoInterno, $interno): ?string
    {
        $informe = trim(self::sinCursiva((string) $informe));
        $interno = trim(self::sinCursiva((string) $interno));
        $nombre = match (true) {
            self::permitido($ctx, $campoInforme) => $informe !== '' ? $informe : $interno,
            self::permitido($ctx, $campoInterno) => $interno,
            default                              => '',
        };

        return $nombre === '' ? null : $nombre;
    }

    /** EXP_QuitarCursiva: el nombre sin las etiquetas de cursiva parcial. */
    public static function sinCursiva(string $texto): string
    {
        return str_ireplace(['<i>', '</i>'], '', $texto);
    }

    /** Nombres de los servicios de cada operación. */
    private static function servicios(array $ctx, array $claves): array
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
            $nombre = self::nombreSegunPerfil($ctx, 'LABSER.SERCNOI', $s->SERCNOI, 'LABSER.SERCNOM', $s->SERCNOM) ?? (string) $s->SER3COD;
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
        $conVisto = $ctx['cliente'] !== null && self::conVisto();
        $limite = self::limiteNuevo();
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
                ...(self::permitido($ctx, 'LABINF.INFCVAL') ? ['validado' => $i->INFCVAL === 'V'] : []),
                'nuevo'       => $conVisto && ($i->INFBVIC ?? null) !== 'T'
                    && (string) ($i->INFDENV ?? $i->INFDCRE ?? '') >= $limite,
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

    /**
     * PDF de cada informe: el documento PDF más reciente de la carpeta de informes (10) enlazado a él.
     * Solo PDF, como en Presupuestos y Facturas: otro tipo (html, svg) abierto en línea en el origen de
     * la web podría ejecutar código con la sesión del cliente.
     */
    private static function pdfs(array $informes): array
    {
        if ($informes === []) {
            return [];
        }
        $filas = DB::connection('dynamic')->table('DOCFAT')
            ->where('DIR2DEL', '')->where('DIR2COD', 10)
            ->whereRaw('LOWER(FATCTIP) = ?', ['pdf'])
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
        return self::resultadosDe($ctx, [[$del, $ser, $cod]])[self::clave([$del, $ser, $cod])] ?? [];
    }

    /**
     * Resultados de varias operaciones a la vez (como resultados()), por clave de operación; con
     * $tecnica [delegación, código], solo los de esa técnica.
     */
    private static function resultadosDe(array $ctx, array $claves, ?array $tecnica = null): array
    {
        // Sin ninguno de los dos nombres del parámetro en el perfil, los resultados no se pueden leer
        if ($claves === [] || ! self::verParametros($ctx)) {
            return [];
        }
        $db = DB::connection('dynamic');
        $tecnicas = $db->table('LABRES')
            ->where(fn ($w) => self::whereClaves($w, $claves, 'LABRES.OPE3DEL', 'LABRES.OPE3SER', 'LABRES.OPE3COD'))
            ->when($tecnica !== null, fn ($w) => $w->where('LABRES.TEC3DEL', $tecnica[0])->where('LABRES.TEC3COD', $tecnica[1]))
            // Como la ficha del informe de Veolab 3: con «agrupar por sección», primero por el orden de la sección
            ->when(self::agruparPorSeccion(), fn ($w) => $w->leftJoin('LABSEC as SEC', function ($j) {
                $j->on('SEC.DEL3COD', '=', 'LABRES.SEC2DEL')->on('SEC.SEC1COD', '=', 'LABRES.SEC2COD');
            })->orderBy('SEC.SECNORD'))
            ->orderBy('LABRES.RESNORD')->get(['LABRES.*'])
            ->groupBy(fn ($t) => self::clave([(string) $t->OPE3DEL, (string) $t->OPE3SER, (int) $t->OPE3COD]));

        $columnas = $db->table('LABCOR as COR')
            ->leftJoin('LABMAR as MAR', function ($j) {
                $j->on('MAR.DEL3COD', '=', 'COR.MAR2DEL')->on('MAR.MAR1COD', '=', 'COR.MAR2COD');
            })
            ->where(fn ($w) => self::whereClaves($w, $claves, 'COR.OPE3DEL', 'COR.OPE3SER', 'COR.OPE3COD'))
            ->when($tecnica !== null, fn ($w) => $w->where('COR.TEC3DEL', $tecnica[0])->where('COR.TEC3COD', $tecnica[1]))
            // Las que salen en el informe, como el PDF de Veolab 3: también las inactivas (CORBACT),
            // que solo no se pueden editar en la ficha de resultados
            ->where('COR.CORBINF', 'T')
            ->orderBy('COR.COR1COD')
            ->get(['COR.OPE3DEL', 'COR.OPE3SER', 'COR.OPE3COD', 'COR.TEC3DEL', 'COR.TEC3COD', 'COR.COR1COD', 'COR.CORCVAL',
                'COR.CORCTIT', 'COR.CORCTI2', 'COR.CORCTI3',
                'MAR.MARCDES', 'MAR.MARCSUS', 'MAR.MARNTAF', 'MAR.MARNCOF', 'MAR.MARNCOB', 'MAR.MARCESF'])
            ->groupBy(fn ($c) => self::clave([(string) $c->OPE3DEL, (string) $c->OPE3SER, (int) $c->OPE3COD])."\x1B".$c->TEC3DEL."\x1B".$c->TEC3COD);

        $porOperacion = [];
        foreach ($tecnicas as $claveOperacion => $deOperacion) {
            $porOperacion[$claveOperacion] = self::tecnicas($ctx, $deOperacion, $columnas, (string) $claveOperacion);
        }

        return $porOperacion;
    }

    /** Técnicas de una operación con sus columnas (filas de LABRES y LABCOR ya leídas). */
    private static function tecnicas(array $ctx, Collection $tecnicas, Collection $columnas, string $claveOperacion): array
    {
        $out = [];
        foreach ($tecnicas as $t) {
            $tecnica = [
                'nombre'  => self::nombreSegunPerfil($ctx, 'RESCNOI', $t->RESCNOI, 'RESCNOM', $t->RESCNOM) ?? (string) $t->TEC3COD,
                // Para pedir su evolución
                'tecnica' => self::idTecnica((string) $t->TEC3DEL, (string) $t->TEC3COD),
            ];
            foreach (self::CAMPOS_RESULTADOS as $nombre => $campo) {
                if (! self::permitido($ctx, $campo)) {
                    continue;
                }
                $valor = $t->{$campo} ?? null;
                $tecnica[$nombre] = $campo === 'RESDACR' ? $valor !== null : ($valor === null || $valor === '' ? null : (string) $valor);
            }
            $tecnica['valores'] = ($columnas[$claveOperacion."\x1B".$t->TEC3DEL."\x1B".$t->TEC3COD] ?? collect())->map(function ($c) {
                $marca = $c->MARCDES === null ? null : self::marca($c) + [
                    // Tamaño de letra en puntos; 0 o vacío, el normal
                    'tamano' => (int) ($c->MARNTAF ?? 0) > 0 ? (int) $c->MARNTAF : null,
                ];
                $valor = trim((string) ($c->MARCSUS ?? '')) !== '' ? (string) $c->MARCSUS : (string) ($c->CORCVAL ?? '');

                // Cada valor va en la columna de su número (COR1COD), como en Veolab 3; el título, con
                // sus tres filas (CORCTIT, CORCTI2 y CORCTI3) en una
                $titulo = implode(' ', array_filter(array_map(fn ($t) => trim((string) $t), [$c->CORCTIT, $c->CORCTI2, $c->CORCTI3]),
                    fn ($t) => $t !== ''));

                return ['columna' => (int) $c->COR1COD, 'titulo' => $titulo, 'valor' => $valor, 'marca' => $marca];
            })->values()->all();
            $out[] = $tecnica;
        }

        return $out;
    }

    /** Nombre y aspecto de una marca (fila de LABMAR) para la web. */
    public static function marca(object $m): array
    {
        return [
            'nombre' => (string) $m->MARCDES,
            'color'  => self::color($m->MARNCOF),
            'fondo'  => self::color($m->MARNCOB),
            'estilo' => self::ESTILOS[(string) $m->MARCESF] ?? null,
        ];
    }

    /**
     * Solo las celdas de resultados (LABCOR as COR) con marca que se ven en la ficha: las que
     * salen en el informe (también las inactivas, como el PDF) y con la marca en LABMAR (alias MAR).
     */
    private static function marcadas(Builder $q): Builder
    {
        return $q->join('LABMAR as MAR', function ($j) {
            $j->on('MAR.DEL3COD', '=', 'COR.MAR2DEL')->on('MAR.MAR1COD', '=', 'COR.MAR2COD');
        })
            ->where('COR.CORBINF', 'T');
    }

    /** Marcas distintas de los resultados de cada operación, por clave de operación. */
    private static function marcasDe(array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $filas = self::marcadas(DB::connection('dynamic')->table('LABCOR as COR')
            ->where(fn ($w) => self::whereClaves($w, $claves, 'COR.OPE3DEL', 'COR.OPE3SER', 'COR.OPE3COD')))
            ->distinct()->orderBy('MAR.MARCDES')
            ->get(['COR.OPE3DEL', 'COR.OPE3SER', 'COR.OPE3COD', 'MAR.MARCDES', 'MAR.MARNCOF', 'MAR.MARNCOB', 'MAR.MARCESF']);

        $out = [];
        foreach ($filas as $f) {
            $out[self::clave([(string) $f->OPE3DEL, (string) $f->OPE3SER, (int) $f->OPE3COD])][] = self::marca($f);
        }

        return $out;
    }

    private static function marcarVistos(array $ctx, array $informes): void
    {
        $informes = array_values(array_filter($informes));
        // Una página de otro sitio puede cargar el PDF con la cookie del cliente (un <img> o un
        // enlace): eso no es que el cliente lo haya visto
        if ($informes === [] || ! self::conVisto() || request()->headers->get('Sec-Fetch-Site') === 'cross-site') {
            return;
        }
        $vistos = DB::connection('dynamic')->table('LABINF')
            ->where(fn ($w) => self::whereClaves($w, $informes, 'DEL3COD', 'INF1SER', 'INF1COD'))
            ->where(fn ($w) => $w->whereNull('INFBVIC')->orWhere('INFBVIC', '<>', 'T'))
            ->update(['INFBVIC' => 'T']);
        if ($vistos > 0) {
            // Los nuevos del inicio han cambiado para todos los que ven esos informes
            $clave = self::claveGeneracion(DB::connection('dynamic')->getDatabaseName());
            Cache::forever($clave, (int) Cache::get($clave, 0) + 1);
        }
    }

    /** Desde cuándo un informe sin abrir es nuevo (fecha de envío o, si no se envió, de creación) */
    private static function limiteNuevo(): string
    {
        return now('Europe/Madrid')->subDays(self::DIAS_NUEVO)->startOfDay()->format('Y-m-d H:i:s');
    }

    /** ¿Existe LABINF.INFBVIC? (bases anteriores a 2.4 no la tienen) */
    /** ¿Ordena Veolab los resultados por sección (LABCON.CONBDSE, «Agrupar técnicas por sección»)? */
    private static function agruparPorSeccion(): bool
    {
        return VeolabEsquema::tieneColumna('LABCON', 'CONBDSE')
            && DB::connection('dynamic')->table('LABCON')->where('CON1COD', 1)->value('CONBDSE') === 'T';
    }

    private static function conVisto(): bool
    {
        return VeolabEsquema::tieneColumna('LABINF', 'INFBVIC');
    }

    /** ¿La BD tiene las notificaciones con el texto del aviso (ACCNOT.NOTCAVI)? Las antiguas, no. */
    private static function conNotificaciones(): bool
    {
        return VeolabEsquema::tieneColumna('ACCNOT', 'NOTCAVI');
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
