<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Solicitudes de clientes en Veolab Web (LABSOL, LABLSO, LABSOM, LABSMA), con
 * las reglas de Veolab 3 (FichaSolicitud.frm, Solicitudes.frm, Solicitud.bas):
 *
 *  - Funcionalidad LAB_SOL (lectura o escritura) y módulo SOL activo.
 *  - Usuario cliente (USUNTIP 1): las de su cliente y sus subclientes (como
 *    en Informes). Con escritura puede pedir, editar y cancelar mientras la
 *    solicitud está pendiente y no tiene operaciones. El laboratorio decide en
 *    Veolab escritorio; en la web su personal solo consulta.
 *  - Personal: las de su delegación y las comunes; con clientes asociados
 *    (GRHCLI), solo las de esos clientes.
 *  - Catálogo: servicios sin baja, de su delegación o comunes, visibles para
 *    clientes (SERBWEB) y no exclusivos de otro cliente
 *    (LAB_SQLFiltroClienteServicio).
 *  - Precios (FAC_ObtenerPrecioServicio, del cliente o de su tarifa): solo si
 *    el perfil no restringe precios (ACCPER.PERBPRE). Se guardan siempre en la
 *    línea, calculados aquí: nunca se acepta el precio del navegador.
 *  - Datos de las muestras (CargarCamposCliente): autodefinibles de operación
 *    con AUTBWEB (los vinculados a servicios en LABAYS, solo en sus muestras) y
 *    campos fijos de recolección marcados para el cliente. AUTBOBL: obligatorio.
 *  - Al crearla, notificación L al personal con escritura en LAB_SOL
 *    (COM_CrearNotificacionesSolicitud), si el laboratorio lo pide (CONBSOL).
 *
 * El estado que ve el cliente (fase) se calcula con el de sus operaciones.
 * Requiere la conexión 'dynamic' apuntando a la BD del laboratorio.
 */
class VeolabWebSolicitudes
{
    public const POR_PAGINA = 25;

    /** Servicios de cada solicitud en el listado (la web los muestra en una línea, cortada) */
    private const MAX_SERVICIOS = 12;

    /** Máximo de muestras por solicitud (la web pinta una fila por muestra). */
    public const MAXIMO_MUESTRAS = 300;

    /** Formas de llegar la muestra (SOLCTOM): la trae, la envía, recogida, la toma el laboratorio. */
    public const TOMAS = ['C', 'E', 'R', 'L'];

    /** Campos fijos que el cliente nunca rellena (SOL_CAMPOS_FIJOS_SIN_CLIENTE). */
    private const FIJOS_SIN_CLIENTE = ['EMPCNOM', 'OPECREC', 'OPECTIM', 'PUMCDES', 'OPECCFR', 'OPECPMU'];

    /** Sugerencias de algunos campos fijos: tabla y columna (SQL.bas). */
    private const SUGERENCIAS = ['OPECLUR' => ['LABLUG', 'LUGCVAL'], 'OPECENV' => ['LABENV', 'ENVCVAL'], 'OPECTEM' => ['LABTEM', 'TEMCVAL']];

    /** Estado de la operación desde el que cuenta como recibida y como terminada (OPENEST). */
    private const RECIBIDA = 1;
    private const TERMINADA = 4;

    /** Campos de la cabecera que se auditan al modificar: clave de la petición => columna. */
    private const CAMPOS_CABECERA = [
        'referencia' => 'SOLCREF', 'descripcion' => 'SOLCDES', 'observaciones' => 'SOLCOBS', 'toma' => 'SOLCTOM',
        'urgente' => 'SOLBURG', 'presupuesto' => 'SOLBPRE', 'fecha_deseada' => 'SOLDDES', 'franja' => 'SOLCHOR',
        'lugar' => 'SOLCLUR', 'direccion' => 'SOLCDIR', 'contacto' => 'SOLCCON', 'email' => 'SOLCEMA',
        'telefono' => 'SOLCTEL', 'punto' => 'PUM2COD',
    ];

    // ------------------------------------------------------------------
    // Contexto

    /** Lo que puede hacer el usuario de Veolab (fila de ACCUSU), o null sin acceso a Solicitudes. */
    public static function contexto(object $usuario): ?array
    {
        $db = DB::connection('dynamic');
        if (! VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'SOL')) {
            return null;
        }

        $perfilDel = (string) ($usuario->PER2DEL ?? '');
        $perfilCod = (int) ($usuario->PER2COD ?? 0);
        $valor = (int) ($db->table('ACCPYF')->where('DEL3COD', $perfilDel)->where('PER3COD', $perfilCod)
            ->where('FUN3COD', 'LAB_SOL')->value('PYFNACC') ?? 0);
        $acceso = VeolabPermissions::access($valor);
        if ($acceso === null) {
            return null;
        }

        $tipo = (int) $usuario->USUNTIP;
        $cliente = $tipo === 1 ? [(string) $usuario->CLI2DEL, (string) $usuario->CLI2COD] : null;
        // Un usuario cliente sin cliente no ve nada (como Documentos, Presupuestos y Facturas)
        if ($cliente !== null && $cliente[1] === '') {
            return null;
        }
        $perfil = $db->table('ACCPER')->where('DEL3COD', $perfilDel)->where('PER1COD', $perfilCod)->first(['PERBPRE']);

        // Personal con clientes asociados: solo los suyos y los de los ausentes a los que sustituye (SES_ClienteAsociado)
        $asociados = null;
        // Igual para los usuarios «otro» (externos que trabajan como personal)
        if ($tipo !== 1 && ($usuario->EMP2COD ?? null) !== null) {
            $asociados = VeolabWebInformes::asociadosDeEmpleado((string) $usuario->EMP2DEL, (int) $usuario->EMP2COD);
        }

        return [
            'tipo'       => $tipo,
            'cliente'    => $cliente,
            'clientes'   => $cliente === null ? null : VeolabWebInformes::conSubclientes($cliente),
            'asociados'  => $asociados,
            'delegacion' => (string) $usuario->DEL3COD,
            'usuario'    => [(string) $usuario->DEL3COD, (string) $usuario->USU1COD],
            // Pedir, editar y cancelar: solo clientes con escritura (el laboratorio decide en el escritorio)
            'escritura'  => $tipo === 1 && $acceso === 'E' && $cliente[1] !== '',
            'precios'    => ($perfil->PERBPRE ?? '') !== 'T',
        ];
    }

    /** ¿Ve solicitudes de varios clientes? Entonces necesita saber de cuál es cada una. */
    public static function verCliente(array $ctx): bool
    {
        return $ctx['clientes'] === null || count($ctx['clientes']) > 1;
    }

    // ------------------------------------------------------------------
    // Consulta

    /** Solicitudes que puede ver el usuario (alias SOL). */
    private static function solicitudes(array $ctx): Builder
    {
        $q = DB::connection('dynamic')->table('LABSOL as SOL');

        if ($ctx['clientes'] !== null) {
            self::deClientes($q, $ctx['clientes']);
        } else {
            if ($ctx['delegacion'] !== '') {
                $q->whereIn('SOL.DEL3COD', ['', $ctx['delegacion']]);
            }
            if ($ctx['asociados'] !== null) {
                self::deClientes($q, $ctx['asociados']);
            }
        }

        return $q;
    }

    private static function deClientes(Builder $q, array $clientes): void
    {
        $q->where(function ($w) use ($clientes) {
            foreach ($clientes as [$del, $cod]) {
                $w->orWhere(fn ($o) => $o->where('SOL.CLI2DEL', $del)->where('SOL.CLI2COD', $cod));
            }
        });
    }

    /** Recuento de muestras (no descartadas) de la solicitud SOL, con una condición sobre su operación. */
    private static function cuentaMuestras(string $condicionOperacion = ''): string
    {
        $base = 'SELECT COUNT(*) FROM LABSOM M';
        if ($condicionOperacion !== '') {
            $base .= ' JOIN LABOPE O ON (O.DEL3COD = M.OPE2DEL AND O.OPE1SER = M.OPE2SER AND O.OPE1COD = M.OPE2COD)';
        }
        $base .= " WHERE M.SOL3DEL = SOL.DEL3COD AND M.SOL3SER = SOL.SOL1SER AND M.SOL3COD = SOL.SOL1COD AND (M.SOMBDES IS NULL OR M.SOMBDES <> 'T')";

        return '('.$base.($condicionOperacion !== '' ? ' AND ('.$condicionOperacion.')' : '').')';
    }

    private static function recibidas(): string
    {
        return self::cuentaMuestras("O.OPENEST >= ".self::RECIBIDA." OR O.OPEBANU = 'T'");
    }

    private static function terminadas(): string
    {
        return self::cuentaMuestras("O.OPENEST >= ".self::TERMINADA." OR O.OPEBANU = 'T'");
    }

    /** Aceptada con todas sus muestras terminadas (las anuladas cuentan como terminadas). */
    private static function condicionTerminada(): string
    {
        return "(SOL.SOLCEST = 'A' AND ".self::cuentaMuestras().' > 0 AND '.self::terminadas().' >= '.self::cuentaMuestras().')';
    }

    /** Estado del presupuesto al que se destinó la solicitud (FACPRE.PRECEST), como SOL_EstadoDestino. */
    private static function estadoPresupuesto(): string
    {
        return '(SELECT PRE.PRECEST FROM FACPRE PRE WHERE PRE.DEL3COD = SOL.PRE2DEL AND PRE.PRE1SER = SOL.PRE2SER'
            .' AND PRE.PRE1COD = SOL.PRE2COD)';
    }

    /** Aceptada como presupuesto, sin operaciones aún, y el presupuesto rechazado o cancelado: ya no sigue. */
    private static function condicionPresupuestoCerrado(): string
    {
        return "(SOL.SOLCEST = 'A' AND SOL.SOLCDST = 'P' AND ".self::cuentaMuestras('1 = 1').' = 0 AND '
            .self::estadoPresupuesto()." IN ('R', 'C'))";
    }

    /** Página del listado. Filtros: grupo (todas, en_curso, terminadas, cerradas), q, cliente, desde, hasta. */
    public static function listado(array $ctx, array $filtros, int $pagina): array
    {
        $q = self::solicitudes($ctx);

        $terminada = self::condicionTerminada();
        $presupuestoCerrado = self::condicionPresupuestoCerrado();
        match ($filtros['grupo'] ?? '') {
            'en_curso'   => $q->whereRaw("(SOL.SOLCEST = 'P' OR (SOL.SOLCEST = 'A' AND NOT {$terminada} AND NOT {$presupuestoCerrado}))"),
            'terminadas' => $q->whereRaw($terminada),
            'cerradas'   => $q->whereRaw("(SOL.SOLCEST IN ('R', 'C') OR {$presupuestoCerrado})"),
            default      => null,
        };

        $texto = trim((string) ($filtros['q'] ?? ''));
        if ($texto !== '') {
            $like = '%'.addcslashes($texto, '%_\\').'%';
            $q->where(function ($w) use ($like, $texto) {
                $w->where('SOL.SOLCREF', 'like', $like)->orWhere('SOL.SOLCDES', 'like', $like)
                    // También por los servicios que pide
                    ->orWhereExists(fn ($e) => $e->from('LABLSO')->whereColumn('LABLSO.SOL3DEL', 'SOL.DEL3COD')
                        ->whereColumn('LABLSO.SOL3SER', 'SOL.SOL1SER')->whereColumn('LABLSO.SOL3COD', 'SOL.SOL1COD')
                        ->where('LABLSO.LSOCDES', 'like', $like));
                if (ctype_digit($texto)) {
                    $w->orWhere('SOL.SOL1COD', (int) $texto);
                }
            });
        }
        if (($filtros['cliente'] ?? '') !== '' && self::verCliente($ctx)) {
            $clave = VeolabWebInformes::claveDe((string) $filtros['cliente'], 2);
            if ($clave === null) {
                $q->whereRaw('1 = 0');
            } else {
                $q->where('SOL.CLI2DEL', (string) $clave[0])->where('SOL.CLI2COD', (string) $clave[1]);
            }
        }
        foreach (['desde' => '>=', 'hasta' => '<'] as $filtro => $operador) {
            $dia = (string) ($filtros[$filtro] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia)) {
                $q->where('SOL.SOLTFEC', $operador, $filtro === 'hasta' ? date('Y-m-d', strtotime($dia.' +1 day')) : $dia);
            }
        }

        $orden = ['codigo' => 'SOL.SOL1COD', 'fecha' => 'SOL.SOLTFEC', 'referencia' => 'SOL.SOLCREF'];
        $sentido = ($filtros['sentido'] ?? '') === 'asc' ? 'asc' : 'desc';
        $campo = $orden[$filtros['orden'] ?? ''] ?? 'SOL.SOLTFEC';
        $q->orderBy($campo, $sentido)->orderBy('SOL.SOL1COD', $sentido);

        $filas = self::seleccionar($q)->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA + 1)->get();
        $hayMas = $filas->count() > self::POR_PAGINA;
        $filas = $filas->take(self::POR_PAGINA);

        $importes = $ctx['precios'] ? self::importes($filas->all()) : [];
        $pedidos = self::serviciosPedidos($filas->all());

        return [
            'data' => $filas->map(fn ($s) => self::resumenFila($ctx, $s, $importes)
                + ['servicios' => $pedidos[implode("", [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD])] ?? []])
                ->values()->all(),
            'meta' => ['pagina' => $pagina, 'hay_mas' => $hayMas],
        ];
    }

    private static function seleccionar(Builder $q): Builder
    {
        return $q->leftJoin('SINCLI as CLI', function ($j) {
            $j->on('CLI.DEL3COD', '=', 'SOL.CLI2DEL')->on('CLI.CLI1COD', '=', 'SOL.CLI2COD');
        })->select([
            'SOL.*', 'CLI.CLICNOM',
            DB::raw(self::cuentaMuestras().' as MUESTRAS'),
            DB::raw(self::cuentaMuestras('1 = 1').' as CON_OPERACION'),
            DB::raw(self::recibidas().' as RECIBIDAS'),
            DB::raw(self::terminadas().' as TERMINADAS'),
            DB::raw(self::estadoPresupuesto().' as PRESUPUESTO_ESTADO'),
        ]);
    }

    private static function resumenFila(array $ctx, object $s, array $importes): array
    {
        $clave = [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD];
        $fila = [
            'id'          => VeolabWebInformes::id($clave),
            'codigo'      => VeolabCodes::format('LABSOL', (string) $s->SOL1COD, (string) $s->DEL3COD, (string) $s->SOL1SER),
            'fecha'       => self::fechaHora($s->SOLTFEC),
            'referencia'  => (string) ($s->SOLCREF ?? ''),
            'descripcion' => (string) ($s->SOLCDES ?? ''),
            'estado'      => (string) ($s->SOLCEST ?? 'P'),
            'fase'        => self::fase($s),
            'urgente'     => ($s->SOLBURG ?? '') === 'T',
            'muestras'    => [
                'total'      => (int) $s->MUESTRAS,
                'recibidas'  => (int) $s->RECIBIDAS,
                'terminadas' => (int) $s->TERMINADAS,
            ],
        ];
        if (self::verCliente($ctx)) {
            $fila['cliente'] = trim((string) ($s->CLICNOM ?? '')) ?: (string) $s->CLI2COD;
        }
        if ($ctx['precios']) {
            $fila['importe'] = $importes[implode("\x1B", $clave)] ?? 0.0;
        }

        return $fila;
    }

    /**
     * Estado que ve el cliente: pendiente, rechazada, cancelada, presupuesto (aceptada como
     * presupuesto, que espera respuesta), presupuesto_aceptado, presupuesto_rechazado,
     * presupuesto_cancelado, toma_prevista, aceptada (sin muestras recibidas), en_analisis o terminada.
     */
    private static function fase(object $s): string
    {
        return match ((string) ($s->SOLCEST ?? 'P')) {
            'R'     => 'rechazada',
            'C'     => 'cancelada',
            'A'     => match (true) {
                // Las operaciones que salen del presupuesto o de la planificación se enlazan sin cambiar
                // el destino (SOL_EnlazarOperacionOrigen): desde la primera, sigue el camino normal
                // Con el estado del presupuesto, como Veolab 3 junto al destino (SOL_EstadoDestino). Sin
                // presupuesto (borrado: SOL_LiberarDestino), queda aceptada
                ($s->SOLCDST ?? '') === 'P' && (int) $s->CON_OPERACION === 0
                    && ($s->PRESUPUESTO_ESTADO ?? null) !== null                  => match ((string) $s->PRESUPUESTO_ESTADO) {
                        'A', 'V' => 'presupuesto_aceptado',
                        'R'      => 'presupuesto_rechazado',
                        'C'      => 'presupuesto_cancelado',
                        default  => 'presupuesto',
                    },
                ($s->SOLCDST ?? '') === 'T' && (int) $s->CON_OPERACION === 0      => 'toma_prevista',
                (int) $s->MUESTRAS > 0 && (int) $s->TERMINADAS >= (int) $s->MUESTRAS => 'terminada',
                (int) $s->RECIBIDAS > 0                                           => 'en_analisis',
                default                                                           => 'aceptada',
            },
            default => 'pendiente',
        };
    }

    /** Importe estimado de cada solicitud (FAC_CalcularTotalLinea de sus líneas), por clave. */
    private static function importes(array $filas): array
    {
        if ($filas === []) {
            return [];
        }
        $lineas = DB::connection('dynamic')->table('LABLSO')->where(function ($w) use ($filas) {
            foreach ($filas as $s) {
                $w->orWhere(fn ($o) => $o->where('SOL3DEL', $s->DEL3COD)->where('SOL3SER', $s->SOL1SER)->where('SOL3COD', $s->SOL1COD));
            }
        })->get(['SOL3DEL', 'SOL3SER', 'SOL3COD', 'LSONPRE', 'LSOCDTO', 'LSONCAN']);

        $total = [];
        foreach ($lineas as $l) {
            $clave = implode("\x1B", [(string) $l->SOL3DEL, (string) $l->SOL3SER, (int) $l->SOL3COD]);
            $total[$clave] = round(($total[$clave] ?? 0) + self::totalLinea((float) $l->LSONPRE, (string) $l->LSOCDTO, (float) $l->LSONCAN), 2);
        }

        return $total;
    }

    /**
     * Lo que pide cada solicitud, para el listado: el nombre de sus líneas (LSOCDES, el que ve el
     * cliente), en orden, sin repetir y como mucho MAX_SERVICIOS.
     *
     * @return array<string, list<string>>  por «delegación ESC serie ESC número»
     */
    private static function serviciosPedidos(array $filas): array
    {
        if ($filas === []) {
            return [];
        }
        $lineas = DB::connection('dynamic')->table('LABLSO')->where(function ($w) use ($filas) {
            foreach ($filas as $s) {
                $w->orWhere(fn ($o) => $o->where('SOL3DEL', $s->DEL3COD)->where('SOL3SER', $s->SOL1SER)->where('SOL3COD', $s->SOL1COD));
            }
        })->orderBy('SOL3DEL')->orderBy('SOL3SER')->orderBy('SOL3COD')->orderBy('LSO1COD')
            ->get(['SOL3DEL', 'SOL3SER', 'SOL3COD', 'LSOCDES']);

        $servicios = [];
        foreach ($lineas as $l) {
            $clave = implode("", [(string) $l->SOL3DEL, (string) $l->SOL3SER, (int) $l->SOL3COD]);
            $nombre = trim((string) ($l->LSOCDES ?? ''));
            if ($nombre !== '' && count($servicios[$clave] ?? []) < self::MAX_SERVICIOS && ! in_array($nombre, $servicios[$clave] ?? [], true)) {
                $servicios[$clave][] = $nombre;
            }
        }

        return $servicios;
    }

    /** FAC_CalcularTotalLinea: precio × cantidad menos el descuento («10%» o importe), a dos decimales. */
    public static function totalLinea(float $precio, string $descuento, float $cantidad): float
    {
        $importe = $precio * $cantidad;
        $descuento = trim($descuento);
        if ($descuento !== '') {
            $porcentaje = str_contains($descuento, '%');
            $valor = VeolabFormat::toDouble(trim(str_replace('%', '', $descuento))) ?? 0.0;
            $importe -= $porcentaje ? $importe * $valor / 100 : $valor;
        }

        return round($importe, 2);
    }

    /** ¿Ve el usuario la solicitud con ese id? (para ligarle un mensaje, VeolabWebMensajes) */
    public static function visible(array $ctx, string $id): bool
    {
        return self::buscar($ctx, $id) !== null;
    }

    /** La solicitud con ese id si el usuario la ve, o null. */
    private static function buscar(array $ctx, string $id): ?object
    {
        $clave = VeolabWebInformes::claveDeId($id);
        if ($clave === null || count($clave) !== 3 || ! is_int($clave[2])) {
            return null;
        }

        return self::seleccionar(self::solicitudes($ctx))
            ->where('SOL.DEL3COD', (string) $clave[0])->where('SOL.SOL1SER', (string) $clave[1])->where('SOL.SOL1COD', $clave[2])
            ->first();
    }

    /**
     * Ficha de la solicitud, o null si no existe o no la ve. $presupuestos: contexto de Presupuestos
     * (VEN_PRE) o null; con él, el presupuesto vinculado va con su id para enlazarlo, si lo ve.
     */
    public static function ficha(array $ctx, string $id, int $idioma, ?array $presupuestos = null): ?array
    {
        $s = self::buscar($ctx, $id);
        if (! $s) {
            return null;
        }
        $db = DB::connection('dynamic');
        $clave = [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD];
        $donde = fn (Builder $q) => $q->where('SOL3DEL', $clave[0])->where('SOL3SER', $clave[1])->where('SOL3COD', $clave[2]);

        $lineas = $donde($db->table('LABLSO'))->orderBy('LSO1COD')->get();
        $muestras = $donde($db->table('LABSOM as M'))
            ->leftJoin('LABOPE as O', function ($j) {
                $j->on('O.DEL3COD', '=', 'M.OPE2DEL')->on('O.OPE1SER', '=', 'M.OPE2SER')->on('O.OPE1COD', '=', 'M.OPE2COD');
            })
            ->orderBy('M.SOM1COD')
            ->get(['M.*', 'O.OPENEST', 'O.OPEBANU']);
        $valores = [];
        foreach ($donde($db->table('LABSMA'))->get() as $v) {
            $valores[(int) $v->SOM3COD][VeolabWebInformes::id([(string) $v->AUT3DEL, (int) $v->AUT3COD])] = (string) $v->SMACVAL;
        }
        $puntos = self::nombresPuntos((string) $s->CLI2DEL, (string) $s->CLI2COD);
        $campos = self::campos((string) $s->DEL3COD, $idioma);

        $resumen = self::resumenFila($ctx, $s, $ctx['precios'] ? self::importes([$s]) : []);
        $lineaPorNumero = [];
        $listaLineas = [];
        foreach ($lineas as $l) {
            $linea = [
                'numero'   => (int) $l->LSO1COD,
                'servicio' => ($l->LSOCTIP ?? 'S') === 'S' && $l->SER2COD !== null
                    ? VeolabWebInformes::id([(string) $l->SER2DEL, (string) $l->SER2COD]) : null,
                'nombre'   => (string) ($l->LSOCDES ?? ''),
                'cantidad' => (float) $l->LSONCAN,
            ];
            if ($ctx['precios']) {
                $linea['precio'] = (float) $l->LSONPRE;
                $linea['descuento'] = (string) ($l->LSOCDTO ?? '');
                $linea['importe'] = self::totalLinea((float) $l->LSONPRE, (string) $l->LSOCDTO, (float) $l->LSONCAN);
            }
            $lineaPorNumero[(int) $l->LSO1COD] = $linea;
            $listaLineas[] = $linea;
        }

        $listaMuestras = [];
        foreach ($muestras as $m) {
            $operacion = $m->OPE2COD !== null ? [
                'id'     => VeolabWebInformes::id([(string) $m->OPE2DEL, (string) $m->OPE2SER, (int) $m->OPE2COD]),
                'codigo' => VeolabCodes::format('LABOPE', (string) $m->OPE2COD, (string) $m->OPE2DEL, (string) $m->OPE2SER),
                'estado' => $m->OPENEST !== null ? (int) $m->OPENEST : null,
                'anulada' => ($m->OPEBANU ?? '') === 'T',
            ] : null;
            $listaMuestras[] = [
                'numero'         => (int) $m->SOM1COD,
                'linea'          => $m->LSO2COD !== null ? (int) $m->LSO2COD : null,
                'servicio'       => $lineaPorNumero[(int) $m->LSO2COD]['servicio'] ?? null,
                'identificacion' => (string) ($m->SOMCIDE ?? ''),
                'descripcion'    => (string) ($m->SOMCDES ?? ''),
                'tipo'           => (string) ($m->SOMCTIM ?? ''),
                'punto'          => $m->PUM2COD !== null ? self::idPunto((string) $s->CLI2DEL, (string) $s->CLI2COD, (int) $m->PUM2COD) : null,
                'punto_nombre'   => $m->PUM2COD !== null ? ($puntos[(int) $m->PUM2COD] ?? '') : '',
                'fecha_toma'     => self::fechaHora($m->SOMTTOM),
                'campos'         => self::valoresParaWeb($valores[(int) $m->SOM1COD] ?? [], $campos),
                'descartada'     => ($m->SOMBDES ?? '') === 'T',
                'operacion'      => $operacion,
            ];
        }

        $editable = self::editable($ctx, $s);
        $presupuesto = (int) ($s->PRE2COD ?? 0) > 0
            ? VeolabCodes::format('FACPRE', (string) $s->PRE2COD, (string) ($s->PRE2DEL ?? ''), (string) ($s->PRE2SER ?? '')) : null;

        return $resumen + [
            'cliente_id'    => VeolabWebInformes::id([(string) $s->CLI2DEL, (string) $s->CLI2COD]),
            'observaciones' => (string) ($s->SOLCOBS ?? ''),
            'presupuesto'   => ($s->SOLBPRE ?? '') === 'T',
            'motivo'        => (string) ($s->SOLCMOT ?? ''),
            'destino'       => ($s->SOLCEST ?? '') === 'A' ? ((string) ($s->SOLCDST ?? '') ?: 'O') : null,
            'decision'      => self::fechaHora($s->SOLTDEC),
            'presupuesto_codigo' => $presupuesto,
            // {id, codigo} para abrir el presupuesto en Presupuestos, si tiene acceso y lo ve
            'presupuesto_enlace' => $presupuesto !== null && $presupuestos !== null
                ? VeolabWebPresupuestos::enlace($presupuestos, [(string) ($s->PRE2DEL ?? ''), (string) ($s->PRE2SER ?? ''), (int) $s->PRE2COD])
                : null,
            'toma_prevista' => self::tomaPrevista($s),
            // A dónde llevar o enviar las muestras: la delegación de la solicitud (ACCDEL)
            'laboratorio'   => self::datosLaboratorio((string) $s->DEL3COD),
            // Quién la canceló: el propio cliente (alguno de sus usuarios web) o el laboratorio
            'cancelada_por' => ($s->SOLCEST ?? '') === 'C' ? (self::esDelCliente($s) ? 'cliente' : 'laboratorio') : null,
            'punto'         => $s->PUM2COD !== null ? self::idPunto((string) $s->CLI2DEL, (string) $s->CLI2COD, (int) $s->PUM2COD) : null,
            'punto_nombre'  => $s->PUM2COD !== null ? ($puntos[(int) $s->PUM2COD] ?? '') : '',
            'entrega'       => [
                'toma'          => (string) ($s->SOLCTOM ?? ''),
                'fecha_deseada' => $s->SOLDDES !== null ? substr((string) $s->SOLDDES, 0, 10) : null,
                'franja'        => (string) ($s->SOLCHOR ?? ''),
                'lugar'         => (string) ($s->SOLCLUR ?? ''),
                'direccion'     => (string) ($s->SOLCDIR ?? ''),
                'contacto'      => (string) ($s->SOLCCON ?? ''),
                'email'         => (string) ($s->SOLCEMA ?? ''),
                'telefono'      => (string) ($s->SOLCTEL ?? ''),
            ],
            // Con cargo a qué bono va ({codigo, muestras, quedan}), o null
            'bono'          => self::bonoDe($s),
            'lineas'        => $listaLineas,
            'muestras_detalle' => $listaMuestras,
            'campos'        => array_values(array_map(fn ($c) => self::campoParaWeb($c), $campos)),
            'puede'         => [
                'editar'   => $editable && self::sinAjustes($ctx, $s),
                'cancelar' => $editable && ! self::cobrado($s),
                'repetir'  => (bool) $ctx['escritura'],
                // Pedido de la tienda: sus análisis no cambian; solo se dan los datos de sus muestras
                'muestras' => ($s->SOLCORI ?? '') === 'T' && self::motivoSinMuestras($s, $ctx) === '' && self::lineasPedido($clave) !== [],
                // Y, cuando los tenga dados, imprimir las hojas para enviarlas
                'hojas'    => ($s->SOLCORI ?? '') === 'T' && $listaMuestras !== [] && VeolabPlantillasMuestras::conHojas($s),
            ],
        ];
    }

    /** Nombre, dirección y teléfono de la delegación de la solicitud, para llevarle o enviarle las muestras. */
    private static function datosLaboratorio(string $delegacion): array
    {
        $fila = VeolabWebUser::filaDelegacion($delegacion);

        return [
            'nombre'    => VeolabWebUser::nombreLaboratorio($fila),
            'direccion' => VeolabWebUser::direccionDelegacion($fila),
            'telefono'  => trim((string) ($fila['DELCTEL'] ?? '')),
        ];
    }

    /** ¿Es un pedido de la tienda ya pagado? No lo cancela el cliente: hay dinero que devolver. Los envíos con bono no llevan importe. */
    private static function cobrado(object $s): bool
    {
        return ($s->SOLCORI ?? '') === 'T' && ($s->SOLBPAG ?? '') === 'T' && (float) ($s->SOLNIMP ?? 0) > 0;
    }

    /** ¿Puede el usuario editar o cancelar la solicitud? Pendiente, sin operaciones ni factura (tienda) y cliente suyo. */
    private static function editable(array $ctx, object $s): bool
    {
        return $ctx['escritura'] && ($s->SOLCEST ?? 'P') === 'P' && (int) $s->CON_OPERACION === 0
            && (int) ($s->FAC2COD ?? 0) === 0 && in_array([(string) $s->CLI2DEL, (string) $s->CLI2COD], $ctx['clientes'] ?? [], true);
    }

    /**
     * ¿La puede modificar el cliente sin perder nada? Hecha desde la web y sin cambios del laboratorio
     * que la web no sabe conservar: líneas que no son servicios (técnicas, conceptos), servicios que
     * no están en el catálogo web ni muestras descartadas. Los precios de lo ya pedido se conservan.
     */
    private static function sinAjustes(array $ctx, object $s): bool
    {
        // Con cargo a un bono no se cambian los análisis: están comprados
        if (($s->SOLCORI ?? '') !== 'W' || (int) ($s->BON2COD ?? 0) > 0) {
            return false;
        }
        $db = DB::connection('dynamic');
        $donde = fn (Builder $q) => $q->where('SOL3DEL', (string) $s->DEL3COD)->where('SOL3SER', (string) $s->SOL1SER)
            ->where('SOL3COD', (int) $s->SOL1COD);
        if ($donde($db->table('LABSOM'))->where('SOMBDES', 'T')->exists()) {
            return false;
        }
        $lineas = $donde($db->table('LABLSO'))->get(['LSOCTIP', 'SER2DEL', 'SER2COD']);
        $claves = [];
        foreach ($lineas as $l) {
            if (($l->LSOCTIP ?? 'S') !== 'S' || $l->SER2COD === null) {
                return false;
            }
            $claves[] = [(string) $l->SER2DEL, (string) $l->SER2COD];
        }

        return $claves === []
            || count(self::servicios($ctx['delegacion'], [(string) $s->CLI2DEL, (string) $s->CLI2COD], $claves)) === count($claves);
    }

    /** ¿La registró un usuario de su cliente? (las web del cliente; si no, el laboratorio). */
    private static function esDelCliente(object $s): bool
    {
        $autor = [(string) ($s->USR2DEL ?? ''), (string) ($s->USR2COD ?? '')];
        if ($autor[1] === '') {
            return false;
        }

        return DB::connection('dynamic')->table('ACCUSU')->where('DEL3COD', $autor[0])->where('USU1COD', $autor[1])
            ->where('USUNTIP', 1)->exists();
    }

    // ------------------------------------------------------------------
    // Catálogo, campos y puntos

    /** Servicios por página en el catálogo de la web. */
    public const SERVICIOS_POR_PAGINA = 24;

    /** Servicios habituales que se proponen al cliente. */
    private const HABITUALES = 8;

    /**
     * Lo necesario para pedir, salvo la lista de servicios (que va por páginas en serviciosPagina,
     * para que valga igual con diez servicios que con miles): cuántos hay, sus categorías (matrices)
     * con cuántos tiene cada una, los habituales del cliente, los campos de las muestras, los puntos
     * de muestreo y el contacto propuesto. $clienteId: uno de sus clientes (por defecto, el suyo).
     */
    public static function catalogo(array $ctx, ?string $clienteId, int $idioma): ?array
    {
        $cliente = self::clienteElegido($ctx, $clienteId);
        if ($cliente === null) {
            return null;
        }
        $delegacion = $ctx['delegacion'];
        $campos = self::campos($delegacion, $idioma);
        $precios = $ctx['precios'] ? self::contextoPrecios($cliente) : null;

        // Categorías: las matrices de los servicios, con cuántos hay en cada una (sin matriz, al final)
        $porMatriz = self::consultaServicios($delegacion, $cliente, self::conVariantes($ctx))
            ->selectRaw('MAT2DEL, MAT2COD, COUNT(*) AS TOTAL')->groupBy('MAT2DEL', 'MAT2COD')->get();
        $nombres = DB::connection('dynamic')->table('LABMAT')->where(function ($w) use ($porMatriz) {
            foreach ($porMatriz as $m) {
                if ((string) ($m->MAT2COD ?? '') !== '') {
                    $w->orWhere(fn ($o) => $o->where('DEL3COD', (string) $m->MAT2DEL)->where('MAT1COD', $m->MAT2COD));
                }
            }
        })->get(['DEL3COD', 'MAT1COD', 'MATCDES'])->keyBy(fn ($m) => $m->DEL3COD."\x1B".$m->MAT1COD);
        $matrices = [];
        $sinMatriz = 0;
        foreach ($porMatriz as $m) {
            $nombre = trim((string) ($nombres[(string) $m->MAT2DEL."\x1B".$m->MAT2COD]->MATCDES ?? ''));
            if ((string) ($m->MAT2COD ?? '') === '' || $nombre === '') {
                $sinMatriz += (int) $m->TOTAL;
                continue;
            }
            $matrices[] = [
                'id'     => VeolabWebInformes::id([(string) $m->MAT2DEL, (string) $m->MAT2COD]),
                'nombre' => self::nombreCategoria($nombre),
                'total'  => (int) $m->TOTAL,
            ];
        }
        usort($matrices, fn ($a, $b) => strcoll($a['nombre'], $b['nombre']));
        if ($sinMatriz > 0) {
            $matrices[] = ['id' => self::SIN_MATRIZ, 'nombre' => '', 'total' => $sinMatriz];
        }

        $clientes = null;
        if (count($ctx['clientes'] ?? []) > 1) {
            $nombresClientes = DB::connection('dynamic')->table('SINCLI')->where(function ($w) use ($ctx) {
                foreach ($ctx['clientes'] as [$del, $cod]) {
                    $w->orWhere(fn ($o) => $o->where('DEL3COD', $del)->where('CLI1COD', $cod));
                }
            })->get(['DEL3COD', 'CLI1COD', 'CLICNOM'])->keyBy(fn ($c) => $c->DEL3COD."\x1B".$c->CLI1COD);
            $clientes = array_map(fn ($c) => [
                'id'     => VeolabWebInformes::id($c),
                'nombre' => trim((string) ($nombresClientes[$c[0]."\x1B".$c[1]]->CLICNOM ?? '')) ?: $c[1],
            ], $ctx['clientes']);
        }

        return [
            'cliente'    => VeolabWebInformes::id($cliente),
            'clientes'   => $clientes,
            'total'      => array_sum(array_column($matrices, 'total')),
            'matrices'   => $matrices,
            'habituales' => array_map(fn ($s) => self::servicioParaWeb($s, $campos, $precios),
                self::habituales($delegacion, $cliente)),
            'campos'     => array_values(array_map(fn ($c) => self::campoParaWeb($c), $campos)),
            'puntos'     => collect(self::nombresPuntos($cliente[0], $cliente[1]))
                ->map(fn ($nombre, $cod) => ['id' => self::idPunto($cliente[0], $cliente[1], (int) $cod), 'nombre' => $nombre])
                ->values()->all(),
            'contacto'   => self::contactoCliente($cliente),
            'precios'    => $ctx['precios'],
        ];
    }

    /** Identificador de la categoría de los servicios sin matriz. */
    public const SIN_MATRIZ = 'sin';

    /**
     * Servicios del catálogo por páginas: con texto `q` (nombre para el cliente, nombre, código o
     * descripción web), de una `matriz` (id de catalogo().matrices) o, con `ids`, esos en concreto
     * (los ya elegidos de una solicitud que se modifica o repite). Null si el cliente no es de los suyos.
     */
    public static function serviciosPagina(array $ctx, ?string $clienteId, array $filtros, int $pagina, int $idioma): ?array
    {
        $cliente = self::clienteElegido($ctx, $clienteId);
        if ($cliente === null) {
            return null;
        }
        $delegacion = $ctx['delegacion'];
        // Tienda: los análisis de un mismo grupo salen en una sola ficha, con sus opciones. Por ids
        // (las líneas del carrito) va cada uno por separado
        $tienda = (bool) ($ctx['tienda'] ?? false);
        $agrupar = self::conVariantes($ctx) && ! isset($filtros['ids']);
        $q = self::consultaServicios($delegacion, $cliente, $agrupar);

        if (isset($filtros['ids'])) {
            $claves = array_values(array_filter(array_map(
                fn ($id) => VeolabWebInformes::claveDe((string) $id, 2), $filtros['ids'])));
            if ($claves === []) {
                return ['data' => [], 'meta' => ['pagina' => 1, 'hay_mas' => false, 'total' => 0]];
            }
            $q->where(function ($w) use ($claves) {
                foreach ($claves as [$del, $cod]) {
                    $w->orWhere(fn ($o) => $o->where('DEL3COD', (string) $del)->where('SER1COD', (string) $cod));
                }
            });
        }
        $texto = trim((string) ($filtros['q'] ?? ''));
        if ($texto !== '') {
            $like = '%'.addcslashes($texto, '%_\\').'%';
            // Por el nombre que ve el cliente: el interno solo cuenta si no tiene otro (si no, la
            // búsqueda delataría los nombres internos)
            $q->where(fn ($w) => $w->where('SERCNOI', 'like', $like)
                ->orWhere(fn ($o) => $o->where(fn ($v) => $v->whereNull('SERCNOI')->orWhere('SERCNOI', ''))->where('SERCNOM', 'like', $like))
                ->orWhere('SER1COD', 'like', $like)->orWhere('SERCDEW', 'like', $like));
        }
        $matriz = (string) ($filtros['matriz'] ?? '');
        if ($matriz === self::SIN_MATRIZ) {
            // Sin matriz o con una que ya no existe o no tiene nombre (como en catalogo())
            $q->where(fn ($w) => $w->whereNull('MAT2COD')->orWhere('MAT2COD', '')
                ->orWhereNotExists(fn ($e) => $e->selectRaw('1')->from('LABMAT')
                    ->whereColumn('LABMAT.DEL3COD', 'LABSER.MAT2DEL')->whereColumn('LABMAT.MAT1COD', 'LABSER.MAT2COD')
                    ->where('LABMAT.MATCDES', '<>', '')));
        } elseif ($matriz !== '') {
            $clave = VeolabWebInformes::claveDe($matriz, 2);
            if ($clave === null) {
                return ['data' => [], 'meta' => ['pagina' => 1, 'hay_mas' => false, 'total' => 0]];
            }
            $q->where('MAT2DEL', (string) $clave[0])->where('MAT2COD', (string) $clave[1]);
        }

        $total = (clone $q)->count();
        $q->orderByRaw("COALESCE(NULLIF(SERCNOI, ''), SERCNOM)")->orderBy('SER1COD');
        // Por ids (los de una solicitud que se modifica o repite) van todos de una vez
        if (! isset($filtros['ids'])) {
            $q->offset(($pagina - 1) * self::SERVICIOS_POR_PAGINA)->limit(self::SERVICIOS_POR_PAGINA);
        }
        $filas = $q->get(self::columnasServicio())->all();
        $campos = self::campos($delegacion, $idioma);
        $precios = $ctx['precios'] ? self::contextoPrecios($cliente) : null;
        $data = array_map(fn ($s) => self::servicioParaWeb($s, $campos, $precios), $filas);
        if ($tienda && $precios) {
            $data = self::conOpcionesYBonos($data, $filas, $delegacion, $cliente, $campos, $precios, $agrupar);
        }

        return [
            'data' => $data,
            'meta' => ['pagina' => $pagina, 'hay_mas' => $pagina * self::SERVICIOS_POR_PAGINA < $total, 'total' => $total],
        ];
    }

    /**
     * Los que más pide el cliente (en sus operaciones y solicitudes) y, para completar, los que
     * tiene con precio propio (LABSYC): casi siempre lo que tiene contratado. Solo del catálogo web.
     */
    private static function habituales(string $delegacion, array $cliente): array
    {
        $db = DB::connection('dynamic');
        $cuenta = [];
        $sumar = function ($filas) use (&$cuenta) {
            foreach ($filas as $f) {
                $clave = $f->DEL."\x1B".$f->COD;
                $cuenta[$clave] = ($cuenta[$clave] ?? 0) + (int) $f->N;
            }
        };
        $sumar($db->table('LABOYS as Y')
            ->join('LABOPE as O', fn ($j) => $j->on('O.DEL3COD', '=', 'Y.OPE3DEL')->on('O.OPE1SER', '=', 'Y.OPE3SER')
                ->on('O.OPE1COD', '=', 'Y.OPE3COD'))
            ->where('O.CLI2DEL', $cliente[0])->where('O.CLI2COD', $cliente[1])
            ->groupBy('Y.SER3DEL', 'Y.SER3COD')->orderByRaw('COUNT(*) DESC')->limit(50)
            ->selectRaw('Y.SER3DEL AS DEL, Y.SER3COD AS COD, COUNT(*) AS N')->get());
        $sumar($db->table('LABLSO as L')
            ->join('LABSOL as S', fn ($j) => $j->on('S.DEL3COD', '=', 'L.SOL3DEL')->on('S.SOL1SER', '=', 'L.SOL3SER')
                ->on('S.SOL1COD', '=', 'L.SOL3COD'))
            ->where('S.CLI2DEL', $cliente[0])->where('S.CLI2COD', $cliente[1])->whereNotNull('L.SER2COD')
            ->groupBy('L.SER2DEL', 'L.SER2COD')->orderByRaw('COUNT(*) DESC')->limit(50)
            ->selectRaw('L.SER2DEL AS DEL, L.SER2COD AS COD, COUNT(*) AS N')->get());
        arsort($cuenta);
        $orden = array_keys($cuenta);
        foreach ($db->table('LABSYC')->where('CLI3DEL', $cliente[0])->where('CLI3COD', $cliente[1])->limit(50)
            ->get(['SER3DEL', 'SER3COD']) as $f) {
            $clave = $f->SER3DEL."\x1B".$f->SER3COD;
            if (! in_array($clave, $orden, true)) {
                $orden[] = $clave;
            }
        }
        if ($orden === []) {
            return [];
        }

        $claves = array_map(fn ($c) => explode("\x1B", $c, 2), $orden);
        $visibles = self::consultaServicios($delegacion, $cliente)->where(function ($w) use ($claves) {
            foreach ($claves as [$del, $cod]) {
                $w->orWhere(fn ($o) => $o->where('DEL3COD', $del)->where('SER1COD', $cod));
            }
        })->get(self::columnasServicio())->keyBy(fn ($s) => $s->DEL3COD."\x1B".$s->SER1COD);

        $resultado = [];
        foreach ($orden as $clave) {
            if (isset($visibles[$clave])) {
                $resultado[] = $visibles[$clave];
                if (count($resultado) === self::HABITUALES) {
                    break;
                }
            }
        }

        return $resultado;
    }

    /** Un servicio del catálogo como lo usa la web. */
    private static function servicioParaWeb(object $s, array $campos, ?object $precios): array
    {
        $servicio = [
            'id'               => VeolabWebInformes::id([(string) $s->DEL3COD, (string) $s->SER1COD]),
            'codigo'           => (string) $s->SER1COD,
            'nombre'           => self::nombreServicio($s),
            'texto'            => (string) ($s->SERCDEW ?? ''),
            // Su categoría (id de catalogo().matrices), para el icono de la tarjeta
            'matriz'           => (string) ($s->MAT2COD ?? '') === '' ? self::SIN_MATRIZ
                : VeolabWebInformes::id([(string) $s->MAT2DEL, (string) $s->MAT2COD]),
            'toma_laboratorio' => ($s->SERBTOM ?? '') === 'F',
            'campos'           => array_keys(array_filter($campos, fn ($c) => self::campoAplicable($c, (string) $s->DEL3COD, (string) $s->SER1COD))),
        ];
        if ($precios) {
            [$precio, $descuento] = VeolabOperationServices::servicePrice((string) $s->DEL3COD, (string) $s->SER1COD, $precios);
            $servicio['precio'] = (float) $precio;
            $servicio['descuento'] = (string) $descuento;
        }

        return $servicio;
    }

    /** «AGUAS DE PISCINA» → «Aguas de piscina»: las matrices suelen estar en mayúsculas. */
    private static function nombreCategoria(string $nombre): string
    {
        if (mb_strtoupper($nombre) !== $nombre) {
            return $nombre;
        }

        return mb_strtoupper(mb_substr($nombre, 0, 1)).mb_strtolower(mb_substr($nombre, 1));
    }

    /** El cliente elegido entre los suyos (por defecto, el suyo), o null si no es de los suyos. */
    private static function clienteElegido(array $ctx, ?string $clienteId): ?array
    {
        if ($ctx['clientes'] === null) {
            return null;
        }
        if ($clienteId === null || $clienteId === '') {
            return $ctx['clientes'][0];
        }
        $clave = VeolabWebInformes::claveDe($clienteId, 2);
        if ($clave === null) {
            return null;
        }
        $clave = [(string) $clave[0], (string) $clave[1]];

        return in_array($clave, $ctx['clientes'], true) ? $clave : null;
    }

    private const COLUMNAS_SERVICIO = ['DEL3COD', 'SER1COD', 'SERCNOM', 'SERCNOI', 'SERCDEW', 'SERBTOM', 'MAT2DEL', 'MAT2COD'];

    /** Columnas del servicio, con la opción (SERCOPT) si la base la tiene. */
    private static function columnasServicio(): array
    {
        return VeolabEsquema::tieneColumna('LABSER', 'SERCOPT') ? [...self::COLUMNAS_SERVICIO, 'SERCOPT'] : self::COLUMNAS_SERVICIO;
    }

    /** ¿Agrupa el catálogo las variantes? Solo la tienda, y si la base tiene la opción (SERCOPT). */
    private static function conVariantes(array $ctx): bool
    {
        return ($ctx['tienda'] ?? false) && VeolabEsquema::tieneColumna('LABSER', 'SERCOPT');
    }

    /**
     * Grupo de variantes de un servicio: su nombre para el cliente (SERCNOI), si además tiene
     * opción (SERCOPT). Los que comparten ese nombre son la misma ficha con distintas opciones.
     */
    private static function grupoVariantes(object $s): string
    {
        return trim((string) ($s->SERCOPT ?? '')) === '' ? '' : trim((string) ($s->SERCNOI ?? ''));
    }

    /**
     * Servicios del catálogo para el cliente (ServiciosSel con booSoloVisiblesCliente). Con
     * $agrupar, de cada grupo de variantes (grupoVariantes) solo el primero por código: su ficha.
     */
    private static function consultaServicios(string $delegacion, array $cliente, bool $agrupar = false): Builder
    {
        $q = DB::connection('dynamic')->table('LABSER');
        self::filtroCatalogo($q, $delegacion, $cliente, 'LABSER');
        if ($agrupar) {
            $q->where(fn ($w) => $w->whereNull('LABSER.SERCOPT')->orWhere('LABSER.SERCOPT', '')
                ->orWhereNull('LABSER.SERCNOI')->orWhere('LABSER.SERCNOI', '')
                ->orWhereNotExists(function ($e) use ($delegacion, $cliente) {
                    $e->selectRaw('1')->from('LABSER as G')
                        ->whereColumn('G.DEL3COD', 'LABSER.DEL3COD')->whereColumn('G.SERCNOI', 'LABSER.SERCNOI')
                        ->where('G.SERCOPT', '<>', '')->whereColumn('G.SER1COD', '<', 'LABSER.SER1COD');
                    self::filtroCatalogo($e, $delegacion, $cliente, 'G');
                }));
        }

        return $q;
    }

    /** Condiciones para que un servicio esté en el catálogo del cliente; $t: tabla o alias. */
    private static function filtroCatalogo(Builder $q, string $delegacion, array $cliente, string $t): void
    {
        $q->where(fn ($w) => $w->whereNull("{$t}.SERBBAJ")->orWhere("{$t}.SERBBAJ", '<>', 'T'))
            ->where("{$t}.SERBWEB", 'T')
            ->where(fn ($w) => $w->whereNull("{$t}.CLI2COD")->orWhere("{$t}.CLI2COD", '')
                ->orWhere(fn ($o) => $o->where("{$t}.CLI2DEL", $cliente[0])->where("{$t}.CLI2COD", $cliente[1])));
        if ($delegacion !== '') {
            $q->whereIn("{$t}.DEL3COD", ['', $delegacion]);
        }
    }

    /**
     * Tienda: añade a cada análisis sus bonos y, a la ficha de un grupo, sus opciones (los análisis
     * del grupo, del más barato al más caro) con su nombre común. Cada opción es un análisis
     * entero: se pide por su id.
     */
    private static function conOpcionesYBonos(array $data, array $filas, string $delegacion, array $cliente, array $campos,
        object $precios, bool $agrupar): array
    {
        $grupo = fn (object $s) => self::grupoVariantes($s);
        $miembros = [];
        $grupos = array_values(array_unique(array_filter(array_map($grupo, $filas))));
        if ($agrupar && $grupos !== []) {
            foreach (self::consultaServicios($delegacion, $cliente)->whereIn('SERCNOI', $grupos)->where('SERCOPT', '<>', '')
                ->get(self::columnasServicio()) as $s) {
                $miembros[$s->DEL3COD."\x1B".$grupo($s)][] = $s;
            }
        }
        $todos = $filas;
        foreach ($miembros as $lista) {
            array_push($todos, ...$lista);
        }
        $bonos = self::formatosBono(array_map(fn ($s) => [(string) $s->DEL3COD, (string) $s->SER1COD], $todos));
        $conBonos = function (array $servicio, object $s) use ($bonos): array {
            $servicio['opcion'] = trim((string) ($s->SERCOPT ?? ''));
            $servicio['bonos'] = array_map(fn ($b) => $b + ['importe' => self::importeBono($servicio['precio'], $servicio['descuento'], $b)],
                $bonos[$s->DEL3COD."\x1B".$s->SER1COD] ?? []);

            return $servicio;
        };

        foreach ($data as $i => $servicio) {
            $s = $filas[$i];
            $servicio = $conBonos($servicio, $s);
            $lista = $miembros[$s->DEL3COD."\x1B".$grupo($s)] ?? [];
            if (count($lista) > 1) {
                $opciones = array_map(fn ($m) => $conBonos(self::servicioParaWeb($m, $campos, $precios), $m), $lista);
                usort($opciones, fn ($a, $b) => [self::totalLinea($a['precio'], $a['descuento'], 1), $a['codigo']]
                    <=> [self::totalLinea($b['precio'], $b['descuento'], 1), $b['codigo']]);
                // La ficha es la de su primera opción, con el título del grupo
                $servicio = ['grupo' => $grupo($s), 'opciones' => $opciones] + $opciones[0];
            }
            $data[$i] = $servicio;
        }

        return $data;
    }

    /**
     * Formatos de bono de los servicios (LABSYB): cuántas muestras y con qué descuento, de menor a
     * mayor. Vacío si la base no tiene bonos. @return array<string, list<array{cantidad: int, descuento: string}>>
     */
    private static function formatosBono(array $claves): array
    {
        if ($claves === [] || ! VeolabEsquema::tieneTabla('LABSYB') || ! VeolabEsquema::tieneTabla('LABBON')) {
            return [];
        }
        $formatos = [];
        $filas = DB::connection('dynamic')->table('LABSYB')->where(function ($w) use ($claves) {
            foreach ($claves as [$del, $cod]) {
                $w->orWhere(fn ($o) => $o->where('SER3DEL', $del)->where('SER3COD', $cod));
            }
        })->where('SYB1CAN', '>', 1)->orderBy('SYB1CAN')->get(['SER3DEL', 'SER3COD', 'SYB1CAN', 'SYBCDTO']);
        foreach ($filas as $f) {
            $formatos[$f->SER3DEL."\x1B".$f->SER3COD][] = ['cantidad' => (int) $f->SYB1CAN, 'descuento' => trim((string) ($f->SYBCDTO ?? ''))];
        }

        return $formatos;
    }

    /** Lo que cuesta un bono: sus muestras al precio del análisis (con su descuento) menos el descuento del bono. */
    public static function importeBono(float $precio, string $descuento, array $bono): float
    {
        return max(0.0, self::totalLinea(self::totalLinea($precio, $descuento, $bono['cantidad']), $bono['descuento'], 1));
    }

    /** Meses que dura un bono desde que se compra (LABTIE.TIENCAD o, antes de la 3.2, LABCON.CONNBCA); 0: no caduca. */
    public static function mesesBono(): int
    {
        if (VeolabEsquema::tieneTabla('LABTIE')) {
            return max(0, (int) DB::connection('dynamic')->table('LABTIE')->where('TIE1COD', 1)->value('TIENCAD'));
        }
        if (! VeolabEsquema::tieneColumna('LABCON', 'CONNBCA')) {
            return 0;
        }

        return max(0, (int) DB::connection('dynamic')->table('LABCON')->where('CON1COD', 1)->value('CONNBCA'));
    }

    /** Los servicios $solo del catálogo del cliente (los que no estén en él, fuera). */
    private static function servicios(string $delegacion, array $cliente, array $solo): array
    {
        if ($solo === []) {
            return [];
        }

        return self::consultaServicios($delegacion, $cliente)->where(function ($w) use ($solo) {
            foreach ($solo as [$del, $cod]) {
                $w->orWhere(fn ($o) => $o->where('DEL3COD', $del)->where('SER1COD', $cod));
            }
        })->get(self::columnasServicio())->all();
    }

    /**
     * Nombre para el cliente (SERCNOI) o, si no lo tiene, el interno. Una variante lleva además su
     * opción («Sexado de aves – Exprés»): si no, las de un mismo nombre no se distinguirían.
     */
    private static function nombreServicio(object $s): string
    {
        $nombre = trim((string) ($s->SERCNOI ?? '')) ?: (string) $s->SERCNOM;
        $opcion = trim((string) ($s->SERCOPT ?? ''));

        return $opcion === '' ? $nombre : $nombre.' – '.$opcion;
    }

    /** Contexto de precios del cliente (VeolabOperationServices::servicePrice). */
    private static function contextoPrecios(array $cliente): object
    {
        $db = DB::connection('dynamic');
        $config = $db->table('LABCON')->where('CON1COD', 1)->first(['CONBTAR']);
        $cli = $db->table('SINCLI')->where('DEL3COD', $cliente[0])->where('CLI1COD', $cliente[1])->first(['TAR2DEL', 'TAR2COD']);

        return (object) [
            'perTariff'   => $config && $config->CONBTAR === 'T',
            'clientDel'   => $cliente[0],
            'clientCode'  => $cliente[1],
            'tariffDel'   => (string) ($cli->TAR2DEL ?? ''),
            'tariffCode'  => (int) ($cli->TAR2COD ?? 0) > 0 ? (string) $cli->TAR2COD : '',
            'budget'      => null,
        ];
    }

    /**
     * Campos que se piden al cliente en cada muestra (CargarCamposCliente), por id:
     * ['def' => fila de LABAUT, 'fijo' => código del campo fijo o null, 'nombre', 'tipo',
     *  'opciones', 'obligatorio', 'servicios' => [[del, cod]] de LABAYS (vacío = todos)].
     */
    private static function campos(string $delegacion, int $idioma): array
    {
        $db = DB::connection('dynamic');
        $delegaciones = array_unique(['', $delegacion]);
        $filas = $db->table('LABAUT')
            ->where('AUTCTIP', 'O')
            ->whereIn('DEL3COD', $delegaciones)
            ->where(fn ($w) => $w->whereNull('AUTBBAJ')->orWhere('AUTBBAJ', '<>', 'T'))
            ->where(fn ($w) => $w->whereNull('AUTBCAT')->orWhere('AUTBCAT', '<>', 'T'))
            ->where(fn ($w) => $w->where('AUTBWEB', 'T')->orWhere('AUTCTDD', 'X'))
            ->orderBy('AUTNORD')->orderBy('AUT1COD')
            ->get(['DEL3COD', 'AUT1COD', 'AUTCNOM', 'AUTCTDD', 'AUTCFOR', 'AUTBWEB', 'AUTBOBL', 'AUTCPRE', 'AUTNORD']);

        // Campos fijos: la fila de la delegación manda sobre la común
        $fijos = [];
        foreach ($filas as $f) {
            if ($f->AUTCTDD !== 'X') {
                continue;
            }
            $codigo = strtoupper(trim((string) $f->AUTCFOR));
            if (! isset($fijos[$codigo]) || $f->DEL3COD !== '') {
                $fijos[$codigo] = $f;
            }
        }
        $nombresFijos = $fijos === [] ? [] : VeolabLanguage::texts(array_map(fn ($c) => 'CAM_LABOPE'.$c, array_keys($fijos)), $idioma);

        $servicios = [];
        foreach ($db->table('LABAYS')->whereIn('AUT3DEL', $delegaciones)->get() as $r) {
            $servicios[$r->AUT3DEL."\x1B".(int) $r->AUT3COD][] = [(string) $r->SER3DEL, (string) $r->SER3COD];
        }

        $campos = [];
        foreach ($filas as $f) {
            $esFijo = $f->AUTCTDD === 'X';
            $codigo = strtoupper(trim((string) $f->AUTCFOR));
            if ($esFijo) {
                if (($fijos[$codigo] ?? null) !== $f || $f->AUTBWEB !== 'T' || in_array($codigo, self::FIJOS_SIN_CLIENTE, true)) {
                    continue;
                }
            } elseif ($f->AUTCTDD === 'F') {
                continue; // Ficheros: no se piden al cliente
            }

            $id = VeolabWebInformes::id([(string) $f->DEL3COD, (int) $f->AUT1COD]);
            $campos[$id] = [
                'id'          => $id,
                'def'         => $f,
                'fijo'        => $esFijo ? $codigo : null,
                'nombre'      => $esFijo ? ($nombresFijos['CAM_LABOPE'.$codigo] ?? $codigo) : (string) $f->AUTCNOM,
                'tipo'        => $esFijo ? self::tipoFijo($codigo) : self::tipoAutodefinible((string) $f->AUTCTDD),
                'opciones'    => $esFijo ? self::sugerencias($codigo) : self::opciones($f),
                'obligatorio' => $f->AUTBOBL === 'T',
                'predeterminado' => self::predeterminado($f),
                'servicios'   => $esFijo ? [] : ($servicios[$f->DEL3COD."\x1B".(int) $f->AUT1COD] ?? []),
            ];
        }

        return $campos;
    }

    /** Fechas: cuarta letra D; números: N; el resto, texto. */
    private static function tipoFijo(string $codigo): string
    {
        return match (substr($codigo, 3, 1)) {
            'D'     => 'fecha',
            'N'     => 'numero',
            default => 'texto',
        };
    }

    private static function tipoAutodefinible(string $tipo): string
    {
        return match ($tipo) {
            'N'      => 'numero',
            'D', 'V' => 'fecha',
            'S'      => 'lista',
            'E'      => 'extenso',
            default  => 'texto',
        };
    }

    /** Valores de un seleccionable (AUTCFOR separado por ; o, si no hay, por comas). */
    private static function opciones(object $f): array
    {
        if ($f->AUTCTDD !== 'S') {
            return [];
        }
        $lista = (string) $f->AUTCFOR;
        $partes = explode(str_contains($lista, ';') ? ';' : ',', $lista);

        return array_values(array_filter(array_map('trim', $partes), fn ($v) => $v !== ''));
    }

    /** Sugerencias de lugar, envase y temperatura (texto libre permitido). */
    private static function sugerencias(string $codigo): array
    {
        if (! isset(self::SUGERENCIAS[$codigo])) {
            return [];
        }
        [$tabla, $columna] = self::SUGERENCIAS[$codigo];

        return DB::connection('dynamic')->table($tabla)->whereNotNull($columna)->where($columna, '<>', '')
            ->orderBy($columna)->distinct()->limit(200)->pluck($columna)->map(fn ($v) => (string) $v)->all();
    }

    /** Valor predeterminado (AUTCPRE), salvo las fórmulas (empiezan por =), que se dejan a la operación. */
    private static function predeterminado(object $f): string
    {
        $valor = trim((string) ($f->AUTCPRE ?? ''));

        return str_starts_with($valor, '=') ? '' : $valor;
    }

    /** CampoAplicable: sin servicios vinculados vale para todas las muestras; si no, solo para las de esos servicios. */
    private static function campoAplicable(array $campo, string $serDel, string $serCod): bool
    {
        return $campo['servicios'] === [] || in_array([$serDel, $serCod], $campo['servicios'], true);
    }

    private static function campoParaWeb(array $c): array
    {
        return [
            'id'             => $c['id'],
            'nombre'         => $c['nombre'],
            'tipo'           => $c['tipo'],
            'opciones'       => $c['opciones'],
            'libre'          => $c['fijo'] !== null || $c['tipo'] !== 'lista', // el seleccionable de Veolab admite texto libre
            'obligatorio'    => $c['obligatorio'],
            'predeterminado' => $c['predeterminado'],
        ];
    }

    /** Valores guardados (texto de Veolab) para la web; las fechas, en AAAA-MM-DD si se reconocen. */
    private static function valoresParaWeb(array $valores, array $campos): array
    {
        $salida = [];
        foreach ($valores as $id => $texto) {
            if (($campos[$id]['tipo'] ?? '') === 'fecha') {
                $texto = VeolabCustomFields::isoDate($texto) ?? $texto;
            }
            $salida[$id] = $texto;
        }

        return $salida;
    }

    /** Puntos de muestreo en vigor del cliente: PUM1COD => nombre. */
    private static function nombresPuntos(string $del, string $cod): array
    {
        return DB::connection('dynamic')->table('LABPUM')->where('DEL3COD', $del)->where('CLI3COD', $cod)
            ->where(fn ($w) => $w->whereNull('PUMBBAJ')->orWhere('PUMBBAJ', '<>', 'T'))
            ->orderBy('PUMCDES')->get(['PUM1COD', 'PUMCDES'])
            ->mapWithKeys(fn ($p) => [(int) $p->PUM1COD => trim((string) $p->PUMCDES) ?: (string) $p->PUM1COD])->all();
    }

    private static function idPunto(string $del, string $cli, int $punto): string
    {
        return VeolabWebInformes::id([$del, $cli, $punto]);
    }

    /** Contacto, email, teléfono y dirección propuestos (ClienteCambiado, DireccionCliente). */
    private static function contactoCliente(array $cliente): array
    {
        $c = DB::connection('dynamic')->table('SINCLI')->where('DEL3COD', $cliente[0])->where('CLI1COD', $cliente[1])->first();
        if (! $c) {
            return ['contacto' => '', 'email' => '', 'telefono' => '', 'direccion' => ''];
        }
        $primera = '';
        $direccion = '';
        for ($i = 1; $i <= 3; $i++) {
            $dir = trim((string) ($c->{'CLICDI'.$i} ?? ''));
            if ($dir === '') {
                continue;
            }
            $poblacion = trim(trim((string) ($c->{'CLICCO'.$i} ?? '')).' '.trim((string) ($c->{'CLICPO'.$i} ?? '')));
            if ($poblacion !== '') {
                $dir .= ', '.$poblacion;
            }
            $provincia = trim((string) ($c->{'CLICPR'.$i} ?? ''));
            if ($provincia !== '' && $provincia !== trim((string) ($c->{'CLICPO'.$i} ?? ''))) {
                $dir .= ' ('.$provincia.')';
            }
            if (($c->{'CLIBDF'.$i} ?? '') !== 'T') {
                $direccion = $dir;
                break;
            }
            $primera = $primera ?: $dir;
        }

        return [
            'contacto'  => mb_substr(trim((string) ($c->CLICPEC ?? '')), 0, 100),
            // El primero de la lista (Veolab los separa con «;», pero también se ven con «,» o espacios)
            'email'     => mb_substr(trim(preg_split('/[;,\s]+/', trim((string) ($c->CLICEMA ?? '')))[0]), 0, 255),
            'telefono'  => mb_substr(trim((string) ($c->CLICTEL ?? '')), 0, 40),
            'direccion' => mb_substr($direccion ?: $primera, 0, 200),
        ];
    }

    // ------------------------------------------------------------------
    // Pedir, editar y cancelar

    /** Crea la solicitud (origen W, pendiente) y devuelve su id. $datos ya validados por el controlador. */
    public static function crear(Request $request, array $ctx, array $datos, int $idioma): string
    {
        if (! $ctx['escritura']) {
            throw new BusinessRuleException('No puedes pedir análisis', 'sinPermiso');
        }
        $cliente = self::clienteElegido($ctx, $datos['cliente'] ?? null)
            ?? throw new BusinessRuleException('El cliente no es válido', 'clienteNoValido');
        $delegacion = $ctx['delegacion'];
        $preparado = self::preparar($ctx, $cliente, $delegacion, $datos, $idioma);

        $db = DB::connection('dynamic');

        return $db->transaction(function () use ($request, $ctx, $cliente, $delegacion, $datos, $preparado, $db) {
            $serie = self::serie($delegacion);
            do {
                $codigo = VeolabCodes::next('LABSOL', $serie, $delegacion);
            } while ($db->table('LABSOL')->where('DEL3COD', $delegacion)->where('SOL1SER', $serie)->where('SOL1COD', $codigo)->exists());

            $tarifa = $db->table('SINCLI')->where('DEL3COD', $cliente[0])->where('CLI1COD', $cliente[1])->first(['TAR2DEL', 'TAR2COD']);
            $db->table('LABSOL')->insert(self::columnasCabecera($datos, $preparado) + [
                'DEL3COD' => $delegacion,
                'SOL1SER' => $serie,
                'SOL1COD' => $codigo,
                'SOLTFEC' => now()->format('Y-m-d H:i:s'),
                'SOLCORI' => 'W',
                'SOLCEST' => 'P',
                'CLI2DEL' => $cliente[0],
                'CLI2COD' => $cliente[1],
                'TAR2DEL' => (int) ($tarifa->TAR2COD ?? 0) > 0 ? (string) $tarifa->TAR2DEL : null,
                'TAR2COD' => (int) ($tarifa->TAR2COD ?? 0) > 0 ? (int) $tarifa->TAR2COD : null,
                'USU2DEL' => $ctx['usuario'][0],
                'USU2COD' => $ctx['usuario'][1],
            ]);
            $clave = [$delegacion, $serie, $codigo];
            self::guardarDetalle($clave, $preparado);

            $fila = VeolabCodes::format('LABSOL', (string) $codigo, $delegacion, $serie);
            VeolabWebRegistro::suceso($request, VeolabAudit::INSERCION, 'LABSOL', $fila);
            self::notificarNueva($clave, $cliente, (string) ($datos['descripcion'] ?? ''), $ctx['usuario']);

            return VeolabWebInformes::id($clave);
        });
    }

    /**
     * Pedido de la tienda online (VeolabTienda): solicitud de origen T, pendiente y sin pagar, con
     * los análisis y cantidades del carrito y sin muestras (las anuncia el comprador después). El
     * catálogo y los precios son los de la tienda ($ctx, su cliente genérico); la solicitud va al
     * cliente del comprador ($cliente), encontrado o creado por VeolabTienda. $comprador: los datos
     * tal como los dio, que se guardan también en SOLCJSO. $nota: para el laboratorio (SOLCNOI).
     *
     * @return array{id: string, pedido: string, importe: float, lineas: array}
     */
    public static function crearPedidoTienda(array $ctx, array $cliente, array $datos, array $comprador, string $nota, int $idioma,
        array $cobro = []): array
    {
        $delegacion = $ctx['delegacion'];
        $preparado = self::preparar($ctx, $ctx['clientes'][0], $delegacion, $datos, $idioma, true);
        $db = DB::connection('dynamic');

        return $db->transaction(function () use ($ctx, $cliente, $delegacion, $datos, $comprador, $nota, $preparado, $db, $cobro) {
            $serie = self::serie($delegacion);
            do {
                $codigo = VeolabCodes::next('LABSOL', $serie, $delegacion);
            } while ($db->table('LABSOL')->where('DEL3COD', $delegacion)->where('SOL1SER', $serie)->where('SOL1COD', $codigo)->exists());

            $pedido = VeolabCodes::format('LABSOL', (string) $codigo, $delegacion, $serie);
            $tarifa = $db->table('SINCLI')->where('DEL3COD', $cliente[0])->where('CLI1COD', $cliente[1])->first(['TAR2DEL', 'TAR2COD']);
            $lineas = array_map(fn ($l) => [
                'servicio' => VeolabWebInformes::id([(string) $l['servicio']->DEL3COD, (string) $l['servicio']->SER1COD]),
                'nombre'   => self::nombreServicio($l['servicio']),
                'cantidad' => $l['cantidad'],
                'precio'   => $l['precio'],
                'importe'  => self::totalLinea($l['precio'], $l['descuento'], $l['cantidad']),
            ], $preparado['lineas']);
            foreach ($preparado['bonos'] as $b) {
                $nombre = self::nombreServicio($b['servicio']);
                $lineas[] = [
                    'servicio' => VeolabWebInformes::id([(string) $b['servicio']->DEL3COD, (string) $b['servicio']->SER1COD]),
                    'nombre'   => $nombre,
                    'cantidad' => $b['cantidad'],
                    'precio'   => $b['importe'],
                    'importe'  => round($b['importe'] * $b['cantidad'], 2),
                    'bono'     => $b['muestras'],
                ];
                // El escritorio aún no enseña los bonos de la solicitud: que el laboratorio los vea en la nota
                $nota = trim($nota.' Incluye '.$b['cantidad'].' bono'.($b['cantidad'] > 1 ? 's' : '').' de '.$b['muestras']
                    .' muestras de «'.$nombre.'» ('.number_format($b['importe'], 2, ',', '.').' cada uno).');
            }

            // Con los impuestos configurados (3.2): el total que paga el comprador y cómo lo paga
            $impuestos = $cobro['impuestos'] ?? null;
            $revisar = $impuestos !== null && $impuestos['tratamiento'] === VeolabTiendaImpuestos::REVISAR;
            $total = $impuestos === null || $revisar ? null : VeolabTiendaImpuestos::total($preparado['importe'], $impuestos['porcentaje']);
            if ($total !== null) {
                $nota = trim($nota.' Total: '.number_format($total, 2, ',', '.').' €'.($impuestos['porcentaje'] > 0
                    ? ' con '.$impuestos['nombre'].' '.rtrim(rtrim(number_format($impuestos['porcentaje'], 2, ',', ''), '0'), ',').'%' : ' sin impuestos')
                    .', '.(($cobro['forma'] ?? '') === 'T' ? 'con tarjeta' : 'por transferencia').'.');
            }
            // La tarifa puede haber cambiado con el carrito abierto: que no se le cobre otra cosa sin saberlo
            $visto = $cobro['total_visto'] ?? null;
            if ($visto !== null && ($impuestos === null || $impuestos['tratamiento'] === VeolabTiendaImpuestos::NORMAL)
                && abs((float) $visto - ($total ?? $preparado['importe'])) >= 0.005) {
                throw new BusinessRuleException('Los precios han cambiado', 'precioCambiado', ['total' => $total ?? $preparado['importe']]);
            }
            $cobrado = VeolabEsquema::tieneColumna('LABSOL', 'SOLNTOT') ? [
                'SOLCFPA' => ($cobro['forma'] ?? '') ?: null,
                'SOLNTOT' => $total,
                'SOLCVIE' => ($impuestos['vies'] ?? '') ?: null,
            ] : [];
            $db->table('LABSOL')->insert(self::columnasCabecera($datos, $preparado) + $cobrado + [
                'DEL3COD' => $delegacion,
                'SOL1SER' => $serie,
                'SOL1COD' => $codigo,
                'SOLTFEC' => now()->format('Y-m-d H:i:s'),
                'SOLCORI' => 'T',
                'SOLCEST' => 'P',
                'SOLCPED' => mb_substr($pedido, 0, 50),
                'SOLBPAG' => 'F',
                'SOLCNOI' => $nota === '' ? null : $nota,
                'SOLCJSO' => json_encode(['comprador' => $comprador, 'lineas' => $lineas,
                    // Para no hacerlo dos veces (pedidoConHuella) y para el correo al comprador (VeolabTiendaCorreo)
                    'huella' => $cobro['huella'] ?? '', 'forma' => $cobro['forma'] ?? '',
                    'idioma' => $cobro['idioma'] ?? '', 'impuestos' => $impuestos === null ? null
                        : ['nombre' => $impuestos['nombre'] ?? '', 'tratamiento' => $impuestos['tratamiento'], 'porcentaje' => $impuestos['porcentaje']],
                ], JSON_UNESCAPED_UNICODE),
                'CLI2DEL' => $cliente[0],
                'CLI2COD' => $cliente[1],
                'TAR2DEL' => (int) ($tarifa->TAR2COD ?? 0) > 0 ? (string) $tarifa->TAR2DEL : null,
                'TAR2COD' => (int) ($tarifa->TAR2COD ?? 0) > 0 ? (int) $tarifa->TAR2COD : null,
            ]);
            $clave = [$delegacion, $serie, $codigo];
            self::guardarDetalle($clave, $preparado);
            self::guardarBonos($delegacion, $pedido, $cliente, $tarifa, $preparado['bonos']);
            self::notificarNueva($clave, $cliente, (string) ($datos['descripcion'] ?? ''), ['', '']);

            return ['id' => VeolabWebInformes::id($clave), 'pedido' => $pedido, 'importe' => $preparado['importe'], 'lineas' => $lineas,
                'uuid' => $cobro['huella'] ?? '']
                + ($impuestos === null ? [] : ['total' => $total, 'tratamiento' => $impuestos['tratamiento'], 'porcentaje' => $impuestos['porcentaje']]);
        });
    }

    // ------------------------------------------------------------------
    // Muestras de un pedido de la tienda

    /** Validación de las muestras de un pedido de la tienda (la tienda y la aplicación). */
    public static function reglasMuestras(): array
    {
        return [
            'muestras'                  => 'required|array|min:1|max:'.self::MAXIMO_MUESTRAS,
            'muestras.*.linea'          => 'required|integer|min:1',
            'muestras.*.identificacion' => 'nullable|string|max:100',
            'muestras.*.descripcion'    => 'nullable|string|max:255',
            'muestras.*.tipo'           => 'nullable|string|max:100',
            'muestras.*.fecha_toma'     => 'nullable|date',
            'muestras.*.campos'         => 'nullable|array',
            'muestras.*.campos.*'       => 'nullable|max:2000',
        ];
    }

    /**
     * Solicitud de la tienda (origen T) con esa clave. Con $ctx (un usuario de la aplicación), solo
     * si la ve; sin él, la del enlace del pedido (VeolabTiendaPedido), que ya dice cuál es.
     */
    private static function pedidoTienda(array $clave, ?array $ctx): ?object
    {
        $q = $ctx !== null ? self::solicitudes($ctx) : DB::connection('dynamic')->table('LABSOL as SOL');

        return $q->where('SOL.DEL3COD', (string) $clave[0])->where('SOL.SOL1SER', (string) $clave[1])->where('SOL.SOL1COD', (int) $clave[2])
            ->where('SOL.SOLCORI', 'T')->first(['SOL.*']);
    }

    /** Líneas de análisis del pedido, con el servicio como lo esperan prepararMuestras y campoAplicable. */
    private static function lineasPedido(array $clave): array
    {
        $lineas = [];
        foreach (DB::connection('dynamic')->table('LABLSO')->where('SOL3DEL', $clave[0])->where('SOL3SER', $clave[1])->where('SOL3COD', $clave[2])
            ->where('LSOCTIP', 'S')->whereNotNull('SER2COD')->orderBy('LSO1COD')->get() as $l) {
            $lineas[] = [
                'numero'   => (int) $l->LSO1COD,
                'servicio' => (object) ['DEL3COD' => (string) $l->SER2DEL, 'SER1COD' => (string) $l->SER2COD, 'SERCNOM' => (string) ($l->LSOCDES ?? '')],
                'cantidad' => (int) round((float) $l->LSONCAN),
            ];
        }

        return $lineas;
    }

    /**
     * Por qué no se pueden dar (o cambiar) las muestras del pedido, o '' si se puede: sinPagar,
     * tramitada (el laboratorio ya la aceptó, la canceló, creó operaciones o descartó muestras) o
     * sinPermiso (un usuario de la aplicación que no puede pedir o no es de ese cliente).
     */
    private static function motivoSinMuestras(object $s, ?array $ctx): string
    {
        if ($ctx !== null && (! $ctx['escritura'] || ! in_array([(string) $s->CLI2DEL, (string) $s->CLI2COD], $ctx['clientes'] ?? [], true))) {
            return 'sinPermiso';
        }
        if (($s->SOLCEST ?? 'P') !== 'P') {
            return 'tramitada';
        }
        $muestras = DB::connection('dynamic')->table('LABSOM')->where('SOL3DEL', (string) $s->DEL3COD)->where('SOL3SER', (string) $s->SOL1SER)
            ->where('SOL3COD', (int) $s->SOL1COD);
        if ((clone $muestras)->where(fn ($w) => $w->whereNotNull('OPE2COD')->orWhere('SOMBDES', 'T'))->exists()) {
            return 'tramitada';
        }

        return ($s->SOLBPAG ?? '') !== 'T' && (float) ($s->SOLNIMP ?? 0) > 0 ? 'sinPagar' : '';
    }

    /** Regla incumplida si las muestras del pedido no se pueden dar o cambiar ($motivo de motivoSinMuestras). */
    private static function exigirMuestrasPedido(string $motivo): void
    {
        if ($motivo !== '') {
            throw match ($motivo) {
                'sinPagar'   => new BusinessRuleException('El pedido aún no está pagado', 'pedidoSinPagar'),
                'sinPermiso' => new BusinessRuleException('No puedes cambiar las muestras de este pedido', 'sinPermiso'),
                default      => new BusinessRuleException('Las muestras ya no se pueden cambiar: el laboratorio ha empezado a tramitar el pedido', 'yaNoModificable'),
            };
        }
    }

    /**
     * Lo necesario para dar los datos de las muestras de un pedido de la tienda: sus análisis con
     * cuántas muestras lleva cada uno y qué campos se piden (los mismos de Solicitudes), las
     * muestras ya dadas y si se pueden cambiar. También los bonos comprados en él, con lo que les queda.
     * Null si no existe (o, con $ctx, no la ve). $acceso: ver bonosParaWeb.
     */
    public static function muestrasPedido(array $clave, int $idioma, ?array $ctx = null, ?callable $acceso = null): ?array
    {
        $s = self::pedidoTienda($clave, $ctx);
        if (! $s) {
            return null;
        }
        $db = DB::connection('dynamic');
        $clave = [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD];
        $donde = fn (Builder $q) => $q->where('SOL3DEL', $clave[0])->where('SOL3SER', $clave[1])->where('SOL3COD', $clave[2]);
        $campos = self::campos($clave[0], $idioma);
        $lineas = self::lineasPedido($clave);

        $valores = [];
        foreach ($donde($db->table('LABSMA'))->get() as $v) {
            $valores[(int) $v->SOM3COD][VeolabWebInformes::id([(string) $v->AUT3DEL, (int) $v->AUT3COD])] = (string) $v->SMACVAL;
        }
        $muestras = [];
        foreach ($donde($db->table('LABSOM'))->where(fn ($w) => $w->whereNull('SOMBDES')->orWhere('SOMBDES', '<>', 'T'))->orderBy('SOM1COD')->get() as $m) {
            $muestras[] = [
                'linea'          => (int) $m->LSO2COD,
                'identificacion' => (string) ($m->SOMCIDE ?? ''),
                'descripcion'    => (string) ($m->SOMCDES ?? ''),
                'tipo'           => (string) ($m->SOMCTIM ?? ''),
                'fecha_toma'     => self::fechaHora($m->SOMTTOM),
                'campos'         => (object) self::valoresParaWeb($valores[(int) $m->SOM1COD] ?? [], $campos),
            ];
        }
        $motivo = self::motivoSinMuestras($s, $ctx);
        $pedido = trim((string) ($s->SOLCPED ?? ''));

        return [
            'pedido'      => $pedido ?: VeolabCodes::format('LABSOL', (string) $clave[2], $clave[0], $clave[1]),
            'pagado'      => ($s->SOLBPAG ?? '') === 'T' || (float) ($s->SOLNIMP ?? 0) <= 0,
            'editable'    => $motivo === '' && $lineas !== [],
            'motivo'      => $motivo,
            'lineas'      => array_map(fn ($l) => [
                'numero'   => $l['numero'],
                'servicio' => VeolabWebInformes::id([$l['servicio']->DEL3COD, $l['servicio']->SER1COD]),
                'nombre'   => $l['servicio']->SERCNOM,
                'cantidad' => $l['cantidad'],
                'campos'   => array_keys(array_filter($campos, fn ($c) => self::campoAplicable($c, $l['servicio']->DEL3COD, $l['servicio']->SER1COD))),
            ], $lineas),
            'muestras'    => $muestras,
            'campos'      => array_values(array_map(fn ($c) => self::campoParaWeb($c), $campos)),
            // A dónde llevar o enviar las muestras
            'laboratorio' => self::datosLaboratorio($clave[0]),
            // Bonos comprados en este pedido y, si es un envío con cargo a uno, cuál y cuánto le queda
            'bonos'       => self::bonosParaWeb(VeolabBonos::delPedido($clave[0], $pedido), $campos, $acceso),
            'bono'        => self::bonoDe($s),
            // Hojas o etiquetas para enviar las muestras (null: no hay nada que enviar)
            'hojas'       => VeolabPlantillasMuestras::hojas($s, $lineas, $campos),
        ];
    }

    /** PDF de una plantilla de las hojas del pedido, o null si no existe, no la usa o (con $ctx) no lo ve. */
    public static function plantillaPedido(array $clave, int $plantilla, ?array $ctx = null): ?StreamedResponse
    {
        $s = self::pedidoTienda($clave, $ctx);

        return $s && VeolabPlantillasMuestras::conHojas($s)
            ? VeolabPlantillasMuestras::descargar(self::lineasPedido([(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD]), $plantilla) : null;
    }

    // ------------------------------------------------------------------
    // Bonos de muestras (VeolabBonos)

    /** Bono al que va cargada la solicitud ({codigo, muestras, quedan}), o null. */
    private static function bonoDe(object $s): ?array
    {
        $bono = (int) ($s->BON2COD ?? 0) > 0 ? VeolabBonos::leer((string) $s->BON2DEL, (int) $s->BON2COD) : null;

        return $bono === null ? null
            : ['codigo' => (int) $bono->BON1COD, 'muestras' => (int) round((float) $bono->BONNCAN), 'quedan' => VeolabBonos::quedan($bono)];
    }

    /** Servicio del bono aunque ya no esté a la venta: está comprado. */
    private static function servicioBono(object $bono): ?object
    {
        return DB::connection('dynamic')->table('LABSER')->where('DEL3COD', (string) $bono->SER2DEL)->where('SER1COD', (string) $bono->SER2COD)
            ->first(self::columnasServicio());
    }

    /**
     * Bonos con lo que les queda, su estado y sus envíos. Con $acceso (la tienda, que no conoce los ids
     * de las solicitudes), cada envío lleva el enlace que devuelve $acceso(número, clave); sin él, su id.
     */
    private static function bonosParaWeb(array $bonos, array $campos, ?callable $acceso): array
    {
        $envios = VeolabBonos::envios($bonos);
        $servicios = [];

        return array_map(function ($b) use ($envios, $campos, $acceso, &$servicios) {
            $servicio = $servicios[$b->SER2DEL."\x1B".$b->SER2COD] ??= self::servicioBono($b);

            return [
                'id'               => VeolabWebInformes::id([(string) $b->DEL3COD, (int) $b->BON1COD]),
                'codigo'           => (int) $b->BON1COD,
                'pedido'           => (string) ($b->BONCPED ?? ''),
                'nombre'           => $servicio ? self::nombreServicio($servicio) : (string) $b->SER2COD,
                'muestras'         => (int) round((float) $b->BONNCAN),
                'usadas'           => (int) round((float) $b->BONNCON),
                'quedan'           => VeolabBonos::quedan($b),
                'caduca'           => $b->BONDCAD === null ? null : substr((string) $b->BONDCAD, 0, 10),
                'estado'           => VeolabBonos::estado($b),
                'toma_laboratorio' => ($servicio->SERBTOM ?? '') === 'F',
                'campos'           => array_keys(array_filter($campos, fn ($c) => self::campoAplicable($c, (string) $b->SER2DEL, (string) $b->SER2COD))),
                'envios'           => array_map(function ($s) use ($acceso) {
                    $clave = [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD];
                    $codigo = VeolabCodes::format('LABSOL', (string) $clave[2], $clave[0], $clave[1]);

                    return [
                        'pedido'   => $codigo,
                        'fecha'    => self::fechaHora($s->SOLTFEC),
                        'estado'   => (string) ($s->SOLCEST ?? 'P'),
                        'muestras' => (int) $s->MUESTRAS,
                    ] + ($acceso === null ? ['id' => VeolabWebInformes::id($clave)]
                        // Las que apunta el laboratorio a mano no son de la tienda: sin enlace
                        : ['acceso' => ($s->SOLCORI ?? '') === 'T' ? $acceso($codigo, $clave) : null]);
                }, $envios[$b->DEL3COD."\x1B".(int) $b->BON1COD] ?? []),
            ];
        }, $bonos);
    }

    /** Bonos del cliente de la cuenta y sus subclientes, con los campos que se piden en sus muestras. Vacío para el personal. */
    public static function bonos(array $ctx, int $idioma): array
    {
        $bonos = VeolabBonos::deClientes($ctx['clientes'] ?? []);
        $campos = $bonos === [] ? [] : self::campos($ctx['delegacion'], $idioma);

        return [
            'data'        => self::bonosParaWeb($bonos, $campos, null),
            'campos'      => array_values(array_map(fn ($c) => self::campoParaWeb($c), $campos)),
            'laboratorio' => $bonos === [] ? null : self::datosLaboratorio($ctx['delegacion']),
            'puede'       => ['pedir' => (bool) $ctx['escritura']],
        ];
    }

    /** El bono de ese id si es del cliente de la cuenta (o de sus subclientes); si no, null. */
    public static function bonoDeCuenta(array $ctx, string $id): ?object
    {
        $bono = VeolabBonos::activos() ? self::bonoDeId($id) : null;

        return $bono !== null && in_array([(string) $bono->CLI2DEL, (string) $bono->CLI2COD], $ctx['clientes'] ?? [], true) ? $bono : null;
    }

    /** El bono de ese id si se compró en ese pedido de la tienda; si no, null. */
    public static function bonoDePedido(array $clave, string $id): ?object
    {
        $s = self::pedidoTienda($clave, null);
        $bono = $s ? self::bonoDeId($id) : null;
        $pedido = trim((string) ($s->SOLCPED ?? ''));

        return $bono !== null && $pedido !== '' && ($bono->BONCORI ?? '') === 'T' && (string) $bono->BONCPED === $pedido
            && (string) $bono->DEL3COD === (string) $s->DEL3COD ? $bono : null;
    }

    private static function bonoDeId(string $id): ?object
    {
        $clave = VeolabWebInformes::claveDe($id, 2);

        return $clave !== null && is_int($clave[1]) ? VeolabBonos::leer((string) $clave[0], $clave[1]) : null;
    }

    /** Validación de un envío de muestras con cargo a un bono (la tienda y la aplicación). */
    public static function reglasEnvioBono(): array
    {
        return array_diff_key(self::reglasMuestras(), ['muestras.*.linea' => true]) + [
            'uuid'           => 'required|uuid',
            // Un bono es de un solo análisis: el número de línea no hace falta
            'muestras.*.linea' => 'nullable|integer',
            'envio'          => 'required|in:E,R,L',
            'fecha_recogida' => 'nullable|required_if:envio,R,L|date_format:Y-m-d|after_or_equal:today',
            'franja'         => 'nullable|string|max:255',
            'direccion'      => 'nullable|required_if:envio,R,L|string|max:200',
            'observaciones'  => 'nullable|string|max:2000',
        ];
    }

    /**
     * Envío de muestras con cargo a un bono: solicitud pendiente, pagada y a precio 0, del cliente y
     * el análisis del bono, con sus muestras. Con el bono bloqueado: dos envíos a la vez no gastan
     * más de lo que queda. $ctx y $request: el usuario de la aplicación; sin ellos, el enlace del pedido.
     *
     * @return array{pedido: string, clave: array}
     */
    public static function enviarConBono(object $bono, array $datos, int $idioma, ?array $ctx = null, ?Request $request = null): array
    {
        if ($ctx !== null && ! $ctx['escritura']) {
            throw new BusinessRuleException('No puedes pedir análisis', 'sinPermiso');
        }
        $delegacion = (string) $bono->DEL3COD;
        $numero = (int) $bono->BON1COD;
        $cantidad = count($datos['muestras']);
        // El mismo envío otra vez (se perdió la respuesta): no se descuenta dos veces
        $hecho = self::conHuella((string) ($datos['uuid'] ?? ''));
        if ($hecho && (string) $hecho->BON2DEL === $delegacion && (int) $hecho->BON2COD === $numero) {
            return ['pedido' => (string) $hecho->SOLCPED, 'clave' => [(string) $hecho->DEL3COD, (string) $hecho->SOL1SER, (int) $hecho->SOL1COD]];
        }
        self::exigirBono($bono, $cantidad);
        $servicio = self::servicioBono($bono) ?? throw new BusinessRuleException('El análisis del bono ya no existe', 'bonoNoDisponible');
        $toma = (string) $datos['envio'];
        if (($servicio->SERBTOM ?? '') === 'F' && $toma === 'E') {
            throw new BusinessRuleException('Alguno de los análisis exige que la muestra la tome el laboratorio', 'tomaLaboratorio');
        }
        $lineas = [['servicio' => $servicio, 'cantidad' => $cantidad, 'precio' => 0.0, 'descuento' => '']];
        $preparado = [
            'lineas'   => $lineas,
            'muestras' => self::prepararMuestras($lineas, [array_values($datos['muestras'])], self::campos($delegacion, $idioma), fn () => null),
            'punto'    => null,
            'importe'  => 0.0,
        ];

        $db = DB::connection('dynamic');
        $cliente = [(string) $bono->CLI2DEL, (string) $bono->CLI2COD];
        $pedidoBono = trim((string) ($bono->BONCPED ?? ''));
        $compra = $pedidoBono === '' ? null : $db->table('LABSOL')->where('DEL3COD', $delegacion)->where('SOLCPED', $pedidoBono)
            ->where('SOLCORI', 'T')->whereNull('BON2COD')->first(['SOLCCON', 'SOLCEMA', 'SOLCTEL', 'SOLCDIR']);
        $contacto = $compra ? ['contacto' => $compra->SOLCCON, 'email' => $compra->SOLCEMA, 'telefono' => $compra->SOLCTEL, 'direccion' => $compra->SOLCDIR]
            : self::contactoCliente($cliente);
        $conVisita = $toma !== 'E';
        $cabecera = self::columnasCabecera([
            'descripcion'   => 'Muestras con cargo a un bono',
            'observaciones' => $datos['observaciones'] ?? null,
            'toma'          => $toma,
            'fecha_deseada' => $conVisita ? $datos['fecha_recogida'] : null,
            'franja'        => $conVisita ? ($datos['franja'] ?? null) : null,
            'direccion'     => $conVisita ? $datos['direccion'] : $contacto['direccion'],
        ] + $contacto, $preparado);

        return $db->transaction(function () use ($db, $delegacion, $numero, $cantidad, $cabecera, $cliente, $preparado, $pedidoBono, $ctx, $request, $datos) {
            $bono = VeolabBonos::leer($delegacion, $numero, true)
                ?? throw new BusinessRuleException('El bono ya no existe', 'bonoNoDisponible');
            self::exigirBono($bono, $cantidad);
            $serie = self::serie($delegacion);
            do {
                $codigo = VeolabCodes::next('LABSOL', $serie, $delegacion);
            } while ($db->table('LABSOL')->where('DEL3COD', $delegacion)->where('SOL1SER', $serie)->where('SOL1COD', $codigo)->exists());
            $clave = [$delegacion, $serie, $codigo];
            $pedido = VeolabCodes::format('LABSOL', (string) $codigo, $delegacion, $serie);
            $db->table('LABSOL')->insert($cabecera + [
                'DEL3COD' => $delegacion,
                'SOL1SER' => $serie,
                'SOL1COD' => $codigo,
                'SOLTFEC' => now()->format('Y-m-d H:i:s'),
                'SOLCORI' => 'T',
                'SOLCEST' => 'P',
                'SOLCPED' => mb_substr($pedido, 0, 50),
                'SOLBPAG' => 'T',
                'SOLCJSO' => json_encode(['huella' => (string) ($datos['uuid'] ?? '')]),
                'SOLCNOI' => 'Con cargo al bono '.$numero.($pedidoBono === '' ? '' : ' del pedido '.$pedidoBono).'.',
                'BON2DEL' => $delegacion,
                'BON2COD' => $numero,
                'CLI2DEL' => $cliente[0],
                'CLI2COD' => $cliente[1],
                'TAR2DEL' => (int) ($bono->TAR2COD ?? 0) > 0 ? (string) $bono->TAR2DEL : null,
                'TAR2COD' => (int) ($bono->TAR2COD ?? 0) > 0 ? (int) $bono->TAR2COD : null,
                'USU2DEL' => $ctx['usuario'][0] ?? null,
                'USU2COD' => $ctx['usuario'][1] ?? null,
            ]);
            self::guardarDetalle($clave, $preparado);
            VeolabBonos::recalcular($delegacion, $numero);
            if ($request !== null) {
                VeolabWebRegistro::suceso($request, VeolabAudit::INSERCION, 'LABSOL', $pedido);
            }
            self::notificarNueva($clave, $cliente, (string) $cabecera['SOLCDES'], $ctx['usuario'] ?? ['', '']);

            return ['pedido' => $pedido, 'clave' => $clave];
        });
    }

    /** Regla incumplida si del bono no se pueden gastar esas muestras. */
    private static function exigirBono(object $bono, int $muestras): void
    {
        $estado = VeolabBonos::estado($bono);
        if ($estado !== 'activo') {
            throw match ($estado) {
                'sinPagar' => new BusinessRuleException('El bono aún no está pagado', 'bonoSinPagar'),
                'agotado'  => new BusinessRuleException('Al bono no le quedan muestras', 'bonoAgotado'),
                'caducado' => new BusinessRuleException('El bono ha caducado', 'bonoCaducado'),
                default    => new BusinessRuleException('El bono está anulado', 'bonoNoDisponible'),
            };
        }
        $quedan = VeolabBonos::quedan($bono);
        if ($muestras > $quedan) {
            throw new BusinessRuleException('Al bono solo le quedan '.$quedan.' muestras', 'bonoSinSaldo', ['quedan' => $quedan]);
        }
    }

    /**
     * Guarda los datos de las muestras de un pedido de la tienda: todas las de sus análisis, con
     * las reglas de Solicitudes (prepararMuestras). Se pueden volver a guardar mientras el
     * laboratorio no la tramite. $recibidas: [{linea (su número), identificacion, descripcion,
     * tipo, fecha_toma, campos}]. False si no existe (o, con $ctx, no la ve).
     */
    public static function guardarMuestrasPedido(array $clave, array $recibidas, int $idioma, ?array $ctx = null, ?Request $request = null): bool
    {
        $s = self::pedidoTienda($clave, $ctx);
        if (! $s) {
            return false;
        }
        // Antes que nada, si se puede: no tiene sentido pedir que corrija datos de un pedido cerrado
        self::exigirMuestrasPedido(self::motivoSinMuestras($s, $ctx));
        $clave = [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD];
        $lineas = self::lineasPedido($clave);
        $indice = array_flip(array_column($lineas, 'numero'));
        $porLinea = [];
        foreach ($recibidas as $m) {
            if (! isset($indice[(int) $m['linea']])) {
                throw new BusinessRuleException('Hay muestras de un análisis que no es de este pedido', 'muestrasNoCoinciden', ['servicio' => '']);
            }
            $porLinea[$indice[(int) $m['linea']]][] = $m;
        }
        $muestras = self::prepararMuestras($lineas, $porLinea, self::campos($clave[0], $idioma), fn () => null);
        if ($muestras === []) {
            throw new BusinessRuleException('Este pedido no tiene análisis con muestras', 'sinMuestras');
        }
        // prepararMuestras numera las líneas por su orden: aquí cada una tiene su número
        foreach ($muestras as &$m) {
            $m['linea'] = $lineas[$m['linea'] - 1]['numero'];
        }
        unset($m);

        DB::connection('dynamic')->transaction(function () use ($clave, $ctx, $request, $muestras) {
            $db = DB::connection('dynamic');
            $donde = fn () => $db->table('LABSOL')->where('DEL3COD', $clave[0])->where('SOL1SER', $clave[1])->where('SOL1COD', $clave[2]);
            $actual = $donde()->lockForUpdate()->first();
            self::exigirMuestrasPedido($actual ? self::motivoSinMuestras($actual, $ctx) : 'tramitada');
            $antes = $db->table('LABSOM')->where('SOL3DEL', $clave[0])->where('SOL3SER', $clave[1])->where('SOL3COD', $clave[2])->count();
            foreach (['LABSMA', 'LABSOM'] as $tabla) {
                $db->table($tabla)->where('SOL3DEL', $clave[0])->where('SOL3SER', $clave[1])->where('SOL3COD', $clave[2])->delete();
            }
            self::guardarDetalle($clave, ['lineas' => [], 'muestras' => $muestras, 'punto' => null]);
            // Que el laboratorio la vea otra vez como novedad: ya tiene las muestras
            if (self::sinVer() !== []) {
                $donde()->update(self::sinVer());
            }
            if ($request !== null) {
                VeolabWebRegistro::suceso($request, VeolabAudit::MODIFICACION, 'LABSOL',
                    VeolabCodes::format('LABSOL', (string) $clave[2], $clave[0], $clave[1]), 'LABSOM', count($muestras).' muestras', $antes.' muestras');
            }
        });

        return true;
    }

    /**
     * Un pedido de la tienda se ha cobrado (VeolabTiendaPago): la solicitud queda pagada, con la nota para el
     * laboratorio, y sus bonos, pagados y con la caducidad contando desde ahora. Si no se puede dar por bueno,
     * solo queda la nota y devuelve por qué (VeolabTiendaPago::DUPLICADO, CERRADO o NO_EXISTE). Repetirlo con la
     * misma operación no hace nada.
     */
    public static function cobrarPedido(array $clave, string $pedido, string $huella, string $operacion, string $nota): string
    {
        $db = DB::connection('dynamic');

        return $db->transaction(function () use ($db, $clave, $pedido, $huella, $operacion, $nota) {
            $s = self::filaPedido($clave, $huella, true);
            if (! $s) {
                return VeolabTiendaPago::NO_EXISTE;
            }
            $notas = trim((string) ($s->SOLCNOI ?? ''));
            $resultado = match (true) {
                ! in_array($s->SOLCEST ?? 'P', ['P', 'A', ''], true) => VeolabTiendaPago::CERRADO,
                ($s->SOLBPAG ?? '') === 'T'                          => VeolabTiendaPago::DUPLICADO,
                default                                              => '',
            };
            // Ya se aplicó y se cortó antes de anotarlo en la base central
            if (str_contains($notas, $operacion)) {
                return str_contains($notas, 'DEVOLVER: ') ? $resultado : '';
            }
            $nota = match ($resultado) {
                VeolabTiendaPago::CERRADO   => 'DEVOLVER: cobrado con el pedido ya cancelado o rechazado. '.$nota,
                VeolabTiendaPago::DUPLICADO => 'DEVOLVER: cobrado otra vez, el pedido ya estaba pagado. '.$nota,
                default                     => $nota,
            };
            self::donde($clave)->update(['SOLCNOI' => trim($notas.' '.$nota)] + self::sinVer() + ($resultado !== '' ? []
                : ['SOLBPAG' => 'T'] + (VeolabEsquema::tieneColumna('LABSOL', 'SOLTPAG') ? ['SOLTPAG' => now()->format('Y-m-d H:i:s')] : [])));
            if ($resultado === '') {
                VeolabFacturaPedido::auditarPago('LABSOL', $clave, 'LABSOLSOLBPAG', true);
                VeolabFacturaPedido::pago($clave, true);
            }
            if ($resultado === '' && VeolabEsquema::tieneTabla('LABBON')) {
                $meses = self::mesesBono();
                $db->table('LABBON')->where('DEL3COD', $clave[0])->where('BONCORI', 'T')->where('BONCPED', mb_substr($pedido, 0, 50))->update([
                    'BONBPAG' => 'T',
                    'BONDCAD' => $meses > 0 ? now()->addMonthsNoOverflow($meses)->format('Y-m-d') : null,
                ]);
            }

            return $resultado;
        });
    }

    /** Lo «pagado» en el entorno de pruebas de Redsys vuelve a quedar sin pagar, con sus bonos (VeolabTiendaPago::anularPruebas). */
    public static function anularCobroPruebas(array $clave, string $pedido, string $huella, string $operacion): void
    {
        $db = DB::connection('dynamic');
        $db->transaction(function () use ($db, $clave, $pedido, $huella, $operacion) {
            $s = self::filaPedido($clave, $huella, true);
            if (! $s || ! str_contains((string) ($s->SOLCNOI ?? ''), $operacion)) {
                return;
            }
            self::donde($clave)->update(['SOLBPAG' => 'F', 'SOLCNOI' => trim($s->SOLCNOI.' El pago de pruebas se ha anulado al pasar al entorno real: sin pagar.')]
                + (VeolabEsquema::tieneColumna('LABSOL', 'SOLTPAG') ? ['SOLTPAG' => null] : []));
            if (($s->SOLBPAG ?? '') === 'T') {
                VeolabFacturaPedido::auditarPago('LABSOL', $clave, 'LABSOLSOLBPAG', false);
            }
            VeolabFacturaPedido::pago($clave, false);
            if (VeolabEsquema::tieneTabla('LABBON')) {
                $db->table('LABBON')->where('DEL3COD', $clave[0])->where('BONCORI', 'T')->where('BONCPED', mb_substr($pedido, 0, 50))->update(['BONBPAG' => 'F']);
            }
        });
    }

    /** ¿Se puede pagar todavía ese pedido con tarjeta? Sin pagar, sin cancelar ni rechazar y por el mismo importe. */
    public static function pedidoPagable(array $clave, string $huella, float $importe): bool
    {
        $s = self::filaPedido($clave, $huella);

        return $s !== null && in_array($s->SOLCEST ?? 'P', ['P', 'A', ''], true) && ($s->SOLBPAG ?? '') !== 'T'
            && abs((float) ($s->SOLNTOT ?? $s->SOLNIMP ?? 0) - $importe) < 0.005;
    }

    private static function donde(array $clave): Builder
    {
        return DB::connection('dynamic')->table('LABSOL')->where('DEL3COD', $clave[0])->where('SOL1SER', $clave[1])->where('SOL1COD', $clave[2]);
    }

    /**
     * El pedido de la tienda con esa clave. Con $huella (su uuid), solo si es ese: el número puede ser de otro
     * si se restauró una copia de la base.
     */
    private static function filaPedido(array $clave, string $huella, bool $bloquear = false): ?object
    {
        $s = self::donde($clave)->where('SOLCORI', 'T')->when($bloquear, fn ($q) => $q->lockForUpdate())->first();
        $suya = $s ? (string) (json_decode((string) ($s->SOLCJSO ?? ''), true)['huella'] ?? '') : '';

        return $huella !== '' && $suya !== '' && $huella !== $suya ? null : $s;
    }

    /** Solicitud de la tienda (de los últimos días) hecha con ese uuid, o null. */
    private static function conHuella(string $huella): ?object
    {
        return $huella === '' ? null : DB::connection('dynamic')->table('LABSOL')->where('SOLCORI', 'T')
            ->where('SOLTFEC', '>=', now()->subDays(2)->format('Y-m-d H:i:s'))
            ->where('SOLCJSO', 'like', '%"huella":"'.addcslashes($huella, '%_\\').'"%')->first();
    }

    /**
     * El pedido ya hecho con ese uuid, como lo devuelve crearPedidoTienda, o null. Si lo que se pide ahora es otra
     * cosa, regla incumplida: que el comprador sepa que el primero llegó.
     */
    public static function pedidoConHuella(string $huella, array $pedidas): ?array
    {
        $s = self::conHuella($huella);
        if (! $s) {
            return null;
        }
        $json = json_decode((string) $s->SOLCJSO, true);
        $resumen = function (array $lineas): array {
            $claves = array_map(fn ($l) => $l['servicio'].'|'.(int) ($l['bono'] ?? 0).'|'.(int) $l['cantidad'], $lineas);
            sort($claves);

            return $claves;
        };
        if ($resumen($json['lineas']) !== $resumen($pedidas)) {
            throw new BusinessRuleException('El pedido '.$s->SOLCPED.' ya se había recibido con otro contenido', 'pedidoYaHecho', ['pedido' => (string) $s->SOLCPED]);
        }
        $impuestos = $json['impuestos'] ?? null;

        return ['id' => VeolabWebInformes::id([(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD]), 'pedido' => (string) $s->SOLCPED,
            'importe' => (float) $s->SOLNIMP, 'lineas' => $json['lineas'], 'email' => (string) ($json['comprador']['email'] ?? ''),
            'forma' => (string) ($json['forma'] ?? ''), 'uuid' => $huella]
            + ($impuestos === null ? [] : ['total' => isset($s->SOLNTOT) ? (float) $s->SOLNTOT : null, 'tratamiento' => $impuestos['tratamiento'],
                'porcentaje' => $impuestos['porcentaje']]);
    }

    /**
     * Bonos comprados en un pedido de la tienda (LABBON): uno por unidad, del cliente y de su
     * análisis, sin pagar ni consumir, con la caducidad del laboratorio (mesesBono).
     */
    private static function guardarBonos(string $delegacion, string $pedido, array $cliente, ?object $tarifa, array $bonos): void
    {
        if ($bonos === []) {
            return;
        }
        $db = DB::connection('dynamic');
        $meses = self::mesesBono();
        $codigo = (int) $db->table('LABBON')->where('DEL3COD', $delegacion)->lockForUpdate()->max('BON1COD');
        foreach ($bonos as $b) {
            for ($n = 0; $n < $b['cantidad']; $n++) {
                $db->table('LABBON')->insert([
                    'DEL3COD' => $delegacion,
                    'BON1COD' => ++$codigo,
                    'BONTFEC' => now()->format('Y-m-d H:i:s'),
                    'BONCORI' => 'T',
                    'BONCPED' => mb_substr($pedido, 0, 50),
                    'BONNCAN' => $b['muestras'],
                    'BONNCON' => 0,
                    'BONNIMP' => $b['importe'],
                    'BONBPAG' => 'F',
                    'BONDCAD' => $meses > 0 ? now()->addMonthsNoOverflow($meses)->format('Y-m-d') : null,
                    'BONCEST' => 'A',
                    'CLI2DEL' => $cliente[0],
                    'CLI2COD' => $cliente[1],
                    'SER2DEL' => (string) $b['servicio']->DEL3COD,
                    'SER2COD' => (string) $b['servicio']->SER1COD,
                    'TAR2DEL' => (int) ($tarifa->TAR2COD ?? 0) > 0 ? (string) $tarifa->TAR2DEL : null,
                    'TAR2COD' => (int) ($tarifa->TAR2COD ?? 0) > 0 ? (int) $tarifa->TAR2COD : null,
                ]);
            }
        }
    }

    /**
     * El cliente la ha cambiado: Veolab vuelve a señalarla en su listado como sin ver (círculo azul)
     * hasta que alguien del laboratorio la abra. LABSOL.SOLBVIS existe desde la 3.2; antes, nada.
     */
    private static function sinVer(): array
    {
        return VeolabEsquema::tieneColumna('LABSOL', 'SOLBVIS') ? ['SOLBVIS' => null] : [];
    }

    /** Sustituye los datos de una solicitud pendiente y sin operaciones. */
    public static function editar(Request $request, array $ctx, string $id, array $datos, int $idioma): bool
    {
        $s = self::buscar($ctx, $id);
        if (! $s) {
            return false;
        }
        if (! self::editable($ctx, $s)) {
            throw new BusinessRuleException('La solicitud ya no se puede modificar: el laboratorio la ha empezado a tramitar', 'yaNoModificable');
        }
        if (! self::sinAjustes($ctx, $s)) {
            throw new BusinessRuleException('El laboratorio ha ajustado esta solicitud y ya no se puede modificar desde la web. Si necesitas cambiarla, ponte en contacto con él', 'ajustada');
        }
        $cliente = [(string) $s->CLI2DEL, (string) $s->CLI2COD];
        $preparado = self::preparar($ctx, $cliente, $ctx['delegacion'], $datos, $idioma);
        $clave = [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD];

        DB::connection('dynamic')->transaction(function () use ($request, $ctx, $s, $clave, $datos, $preparado) {
            $db = DB::connection('dynamic');
            $actual = $db->table('LABSOL')->where('DEL3COD', $clave[0])->where('SOL1SER', $clave[1])->where('SOL1COD', $clave[2])
                ->lockForUpdate()->first();
            $conOperacion = $db->table('LABSOM')->where('SOL3DEL', $clave[0])->where('SOL3SER', $clave[1])->where('SOL3COD', $clave[2])
                ->whereNotNull('OPE2COD')->exists();
            if (! $actual || ($actual->SOLCEST ?? 'P') !== 'P' || $conOperacion) {
                throw new BusinessRuleException('La solicitud ya no se puede modificar: el laboratorio la ha empezado a tramitar', 'yaNoModificable');
            }

            // Lo ya pedido conserva su precio (el laboratorio pudo ajustarlo) y el nombre que vio el cliente
            // (Veolab 3 no lo reescribe: GrabarServiciosMuestras); solo lo nuevo toma los del catálogo
            $antes = [];
            foreach ($db->table('LABLSO')->where('SOL3DEL', $clave[0])->where('SOL3SER', $clave[1])->where('SOL3COD', $clave[2])
                ->where('LSOCTIP', 'S')->get(['SER2DEL', 'SER2COD', 'LSONPRE', 'LSOCDTO', 'LSOCDES']) as $l) {
                $antes[$l->SER2DEL."\x1B".$l->SER2COD] = [(float) $l->LSONPRE, (string) ($l->LSOCDTO ?? ''), (string) ($l->LSOCDES ?? '')];
            }
            $total = 0.0;
            foreach ($preparado['lineas'] as &$linea) {
                $previa = $antes[$linea['servicio']->DEL3COD."\x1B".$linea['servicio']->SER1COD] ?? null;
                if ($previa !== null) {
                    [$linea['precio'], $linea['descuento']] = [$previa[0], $previa[1]];
                    if (trim($previa[2]) !== '') {
                        $linea['nombre'] = $previa[2];
                    }
                }
                $total += self::totalLinea($linea['precio'], $linea['descuento'], $linea['cantidad']);
            }
            unset($linea);
            $preparado['importe'] = round($total, 2);

            $nuevas = self::columnasCabecera($datos, $preparado);
            $db->table('LABSOL')->where('DEL3COD', $clave[0])->where('SOL1SER', $clave[1])->where('SOL1COD', $clave[2])->update($nuevas + self::sinVer());
            foreach (['LABSMA', 'LABSOM', 'LABLSO'] as $tabla) {
                $db->table($tabla)->where('SOL3DEL', $clave[0])->where('SOL3SER', $clave[1])->where('SOL3COD', $clave[2])->delete();
            }
            self::guardarDetalle($clave, $preparado);

            $fila = VeolabCodes::format('LABSOL', (string) $clave[2], $clave[0], $clave[1]);
            VeolabWebRegistro::suceso($request, VeolabAudit::MODIFICACION_FILA, 'LABSOL', $fila);
            foreach ($nuevas as $columna => $valor) {
                $antes = VeolabAudit::value($actual->{$columna} ?? '');
                $despues = VeolabAudit::value($valor ?? '');
                if ($antes !== $despues && in_array($columna, self::CAMPOS_CABECERA, true)) {
                    VeolabWebRegistro::suceso($request, VeolabAudit::MODIFICACION_CAMPO, 'LABSOL', $fila, 'LABSOL'.$columna, $despues, $antes);
                }
            }
            VeolabWebRegistro::suceso($request, VeolabAudit::MODIFICACION_CAMPO, 'LABSOL', $fila, 'LABSOM',
                count($preparado['muestras']).' muestras', $s->MUESTRAS.' muestras');
        });

        return true;
    }

    /** Cancela una solicitud pendiente y sin operaciones (estado C), con su motivo si lo da. */
    public static function cancelar(Request $request, array $ctx, string $id, string $motivo): bool
    {
        $s = self::buscar($ctx, $id);
        if (! $s) {
            return false;
        }
        if (self::cobrado($s)) {
            throw new BusinessRuleException('El pedido ya está pagado: para cancelarlo, ponte en contacto con el laboratorio', 'pedidoPagado');
        }
        if (! self::editable($ctx, $s)) {
            throw new BusinessRuleException('La solicitud ya no se puede cancelar: el laboratorio la ha empezado a tramitar', 'yaNoCancelable');
        }
        $clave = [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD];

        DB::connection('dynamic')->transaction(function () use ($request, $ctx, $clave, $motivo) {
            $db = DB::connection('dynamic');
            $actual = $db->table('LABSOL')->where('DEL3COD', $clave[0])->where('SOL1SER', $clave[1])->where('SOL1COD', $clave[2])
                ->lockForUpdate()->first();
            $conOperacion = $db->table('LABSOM')->where('SOL3DEL', $clave[0])->where('SOL3SER', $clave[1])->where('SOL3COD', $clave[2])
                ->whereNotNull('OPE2COD')->exists();
            if (! $actual || ($actual->SOLCEST ?? 'P') !== 'P' || $conOperacion || (int) ($actual->FAC2COD ?? 0) > 0) {
                throw new BusinessRuleException('La solicitud ya no se puede cancelar: el laboratorio la ha empezado a tramitar', 'yaNoCancelable');
            }
            if (self::cobrado($actual)) {
                throw new BusinessRuleException('El pedido ya está pagado: para cancelarlo, ponte en contacto con el laboratorio', 'pedidoPagado');
            }
            // Un pedido de la tienda con bonos: sin gastar, se anulan con él; si ya se han usado, no se cancela
            $pedido = ($actual->SOLCORI ?? '') === 'T' ? trim((string) ($actual->SOLCPED ?? '')) : '';
            if (VeolabBonos::pedidoGastado($clave[0], $pedido)) {
                throw new BusinessRuleException('No se puede cancelar: ya se han enviado muestras con los bonos de este pedido', 'bonosUsados');
            }
            $motivo = mb_substr(trim($motivo), 0, 255);
            $db->table('LABSOL')->where('DEL3COD', $clave[0])->where('SOL1SER', $clave[1])->where('SOL1COD', $clave[2])->update([
                'SOLCEST' => 'C',
                'SOLCMOT' => $motivo === '' ? null : $motivo,
                'SOLTDEC' => now()->format('Y-m-d H:i:s'),
                'USR2DEL' => $ctx['usuario'][0],
                'USR2COD' => $ctx['usuario'][1],
            ]);
            VeolabBonos::anularPedido($clave[0], $pedido);
            if ((int) ($actual->BON2COD ?? 0) > 0) {
                VeolabBonos::recalcular((string) $actual->BON2DEL, (int) $actual->BON2COD);    // Sus muestras vuelven al bono
            }

            $fila = VeolabCodes::format('LABSOL', (string) $clave[2], $clave[0], $clave[1]);
            VeolabWebRegistro::suceso($request, VeolabAudit::MODIFICACION_FILA, 'LABSOL', $fila);
            VeolabWebRegistro::suceso($request, VeolabAudit::MODIFICACION_CAMPO, 'LABSOL', $fila, 'LABSOLSOLCEST',
                $motivo === '' ? 'C' : 'C: '.$motivo, 'P');
            self::notificarDecision($clave, $actual, $motivo, $ctx['usuario']);
        });

        return true;
    }

    /**
     * Comprueba lo recibido y lo deja listo para guardar: servicios del catálogo, precios del
     * cliente, muestras con sus campos normalizados y obligatorios cubiertos.
     */
    private static function preparar(array $ctx, array $cliente, string $delegacion, array $datos, int $idioma,
        bool $muestrasDespues = false): array
    {
        $lineasPedidas = $datos['lineas'] ?? [];
        $claves = [];
        foreach ($lineasPedidas as $i => $linea) {
            $clave = VeolabWebInformes::claveDe((string) $linea['servicio'], 2);
            if ($clave === null) {
                throw new BusinessRuleException('El análisis de la línea '.($i + 1).' no es válido', 'servicioNoValido', ['linea' => $i + 1]);
            }
            $claves[$i] = [(string) $clave[0], (string) $clave[1]];
        }
        // Tienda: el mismo análisis puede ir suelto y en bonos de distinto tamaño
        $bonoDe = fn (int $i) => $muestrasDespues ? (int) ($lineasPedidas[$i]['bono'] ?? 0) : 0;
        if (count(array_unique(array_map(fn ($c, $i) => implode("\x1B", [...$c, $bonoDe($i)]), $claves, array_keys($claves)))) !== count($claves)) {
            throw new BusinessRuleException('Hay análisis repetidos', 'serviciosRepetidos');
        }

        $catalogo = [];
        foreach (self::servicios($delegacion, $cliente, $claves) as $s) {
            $catalogo[$s->DEL3COD."\x1B".$s->SER1COD] = $s;
        }
        $precios = self::contextoPrecios($cliente);
        $campos = self::campos($delegacion, $idioma);
        $puntos = self::nombresPuntos($cliente[0], $cliente[1]);
        $punto = fn ($id, ?int $muestra) => self::punto($id, $cliente, $puntos, $muestra);

        $lineas = [];
        $bonos = [];
        $formatos = array_filter(array_map($bonoDe, array_keys($claves))) === [] ? [] : self::formatosBono($claves);
        $tomaLaboratorio = false;
        $total = 0.0;
        foreach ($lineasPedidas as $i => $linea) {
            $s = $catalogo[implode("\x1B", $claves[$i])] ?? throw new BusinessRuleException('El análisis de la línea '.($i + 1).' no está disponible', 'servicioNoDisponible', ['linea' => $i + 1]);
            [$precio, $descuento] = VeolabOperationServices::servicePrice((string) $s->DEL3COD, (string) $s->SER1COD, $precios);
            $cantidad = (int) $linea['cantidad'];
            if ($bonoDe($i) > 0) {
                // Un bono no trae muestras ahora: se compra y se gasta después
                $formato = collect($formatos[implode("\x1B", $claves[$i])] ?? [])->firstWhere('cantidad', $bonoDe($i))
                    ?? throw new BusinessRuleException('El bono de la línea '.($i + 1).' no está disponible', 'servicioNoDisponible', ['linea' => $i + 1]);
                if ($cantidad > VeolabTienda::MAXIMO_BONOS) {
                    throw new BusinessRuleException('Como mucho '.VeolabTienda::MAXIMO_BONOS.' bonos iguales por pedido', 'maximoBonos',
                        ['linea' => $i + 1, 'maximo' => VeolabTienda::MAXIMO_BONOS]);
                }
                $importe = self::importeBono((float) $precio, (string) $descuento, $formato);
                $bonos[] = ['servicio' => $s, 'muestras' => $formato['cantidad'], 'cantidad' => $cantidad, 'importe' => $importe];
                $total += $importe * $cantidad;

                continue;
            }
            $lineas[] = ['servicio' => $s, 'cantidad' => $cantidad, 'precio' => (float) $precio, 'descuento' => (string) $descuento];
            $total += self::totalLinea((float) $precio, (string) $descuento, $cantidad);
            $tomaLaboratorio = $tomaLaboratorio || ($s->SERBTOM ?? '') === 'F';
        }

        // Las muestras de un pedido se dan después, todas juntas: no se venden más de las que se pueden dar
        if ($muestrasDespues && array_sum(array_column($lineas, 'cantidad')) > self::MAXIMO_MUESTRAS) {
            throw new BusinessRuleException('Como mucho '.self::MAXIMO_MUESTRAS.' muestras por pedido', 'maximoMuestras', ['maximo' => self::MAXIMO_MUESTRAS]);
        }

        $toma = (string) ($datos['toma'] ?? '');
        if ($tomaLaboratorio && in_array($toma, ['C', 'E'], true)) {
            throw new BusinessRuleException('Alguno de los análisis exige que la muestra la tome el laboratorio', 'tomaLaboratorio');
        }

        // Muestras: tantas como la cantidad de cada línea, en su orden
        $recibidas = $datos['muestras'] ?? [];
        $porLinea = [];
        foreach ($recibidas as $m) {
            $porLinea[(int) $m['linea']][] = $m;
        }
        // Pedido de la tienda: las muestras las anuncia después (guardarMuestrasPedido)
        $muestras = $muestrasDespues ? [] : self::prepararMuestras($lineas, $porLinea, $campos, $punto);
        if (count($muestras) > self::MAXIMO_MUESTRAS) {
            throw new BusinessRuleException('Como mucho '.self::MAXIMO_MUESTRAS.' muestras por solicitud', 'maximoMuestras',
                ['maximo' => self::MAXIMO_MUESTRAS]);
        }

        return [
            'lineas'   => $lineas,
            'bonos'    => $bonos,
            'muestras' => $muestras,
            'punto'    => $punto($datos['punto'] ?? null, null),
            'importe'  => round($total, 2),
        ];
    }

    /**
     * Muestras listas para guardar: tantas como la cantidad de cada línea, en su orden, con sus
     * campos normalizados y los obligatorios cubiertos. $porLinea: las recibidas, por índice de línea.
     */
    private static function prepararMuestras(array $lineas, array $porLinea, array $campos, callable $punto): array
    {
        $muestras = [];
        foreach ($lineas as $i => $linea) {
            $deLinea = $porLinea[$i] ?? [];
            if (count($deLinea) !== $linea['cantidad']) {
                $nombre = self::nombreServicio($linea['servicio']);
                throw new BusinessRuleException('El número de muestras de «'.$nombre.'» no coincide con la cantidad pedida', 'muestrasNoCoinciden',
                    ['servicio' => $nombre]);
            }
            foreach ($deLinea as $m) {
                $valores = [];
                foreach ($campos as $idCampo => $campo) {
                    if (! self::campoAplicable($campo, (string) $linea['servicio']->DEL3COD, (string) $linea['servicio']->SER1COD)) {
                        continue;
                    }
                    $valor = $m['campos'][$idCampo] ?? null;
                    $texto = self::valorCampo($campo, $valor);
                    if ($texto === '' && $campo['obligatorio']) {
                        throw new BusinessRuleException('Falta «'.$campo['nombre'].'» en la muestra '.(count($muestras) + 1), 'faltaCampo',
                            ['campo' => $campo['nombre'], 'muestra' => count($muestras) + 1]);
                    }
                    if ($texto !== '') {
                        $valores[] = ['del' => (string) $campo['def']->DEL3COD, 'cod' => (int) $campo['def']->AUT1COD, 'valor' => $texto];
                    }
                }
                $muestras[] = [
                    'linea'          => $i + 1,
                    'identificacion' => mb_substr(trim((string) ($m['identificacion'] ?? '')), 0, 100),
                    'descripcion'    => mb_substr(trim((string) ($m['descripcion'] ?? '')), 0, 255),
                    'tipo'           => mb_substr(trim((string) ($m['tipo'] ?? '')), 0, 100),
                    'punto'          => $punto($m['punto'] ?? null, count($muestras) + 1),
                    'fecha_toma'     => self::fechaEntrada($m['fecha_toma'] ?? null),
                    'valores'        => $valores,
                ];
            }
        }

        return $muestras;
    }

    /** Punto de muestreo del cliente a partir de su id (o null si no se indica); $muestra: su número, o null para la solicitud. */
    private static function punto($id, array $cliente, array $puntos, ?int $muestra): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        $clave = VeolabWebInformes::claveDeId((string) $id);
        if ($clave === null || count($clave) !== 3 || [(string) $clave[0], (string) $clave[1]] !== $cliente || ! isset($puntos[(int) $clave[2]])) {
            throw $muestra === null
                ? new BusinessRuleException('El punto de muestreo de la solicitud no es válido', 'puntoNoValido')
                : new BusinessRuleException('El punto de muestreo de la muestra '.$muestra.' no es válido', 'puntoMuestraNoValido', ['muestra' => $muestra]);
        }

        return (int) $clave[2];
    }

    /** Valor de un campo como lo guarda Veolab (NormalizarValorCampo); '' si viene vacío. */
    private static function valorCampo(array $campo, $valor): string
    {
        if ($valor === null || (is_string($valor) && trim($valor) === '')) {
            return '';
        }
        if (! is_scalar($valor)) {
            throw new BusinessRuleException('El valor de «'.$campo['nombre'].'» no es válido', 'valorNoValido', ['campo' => $campo['nombre']]);
        }
        $valor = trim((string) $valor);

        if ($campo['fijo'] === null) {
            return VeolabCustomFields::textValue($campo['def'], $valor, $campo['nombre']);
        }

        return match ($campo['tipo']) {
            'fecha'  => self::fechaFija($valor, $campo['nombre']),
            'numero' => VeolabFormat::isNumeric(str_replace('.', ',', $valor))
                ? str_replace('.', ',', $valor)
                : throw new BusinessRuleException('«'.$campo['nombre'].'» debe ser un número', 'debeSerNumero', ['campo' => $campo['nombre']]),
            default  => mb_substr($valor, 0, 255),
        };
    }

    /** Fecha de un campo fijo: dd/mm/aaaa, como la escribe Veolab. */
    private static function fechaFija(string $valor, string $nombre): string
    {
        $iso = VeolabCustomFields::isoDate($valor) ?? throw new BusinessRuleException('«'.$nombre.'» debe ser una fecha', 'debeSerFecha', ['campo' => $nombre]);

        return substr($iso, 8, 2).'/'.substr($iso, 5, 2).'/'.substr($iso, 0, 4);
    }

    /** Fecha (y hora) recibida en ISO, para guardar; null si viene vacía. */
    private static function fechaEntrada($valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $marca = strtotime((string) $valor);
        if ($marca === false) {
            throw new BusinessRuleException('La fecha «'.$valor.'» no es válida', 'fechaNoValida', ['fecha' => (string) $valor]);
        }

        return date('Y-m-d H:i:s', $marca);
    }

    /** Columnas de la cabecera a partir de la petición. */
    private static function columnasCabecera(array $datos, array $preparado): array
    {
        $texto = fn (string $clave, int $largo) => ($v = mb_substr(trim((string) ($datos[$clave] ?? '')), 0, $largo)) === '' ? null : $v;
        $toma = (string) ($datos['toma'] ?? '');
        $deseada = self::fechaEntrada($datos['fecha_deseada'] ?? null);

        return [
            'SOLCREF' => $texto('referencia', 100),
            'SOLCDES' => $texto('descripcion', 255),
            'SOLCOBS' => $texto('observaciones', 65000),
            'SOLCTOM' => in_array($toma, self::TOMAS, true) ? $toma : null,
            'SOLBURG' => ! empty($datos['urgente']) ? 'T' : 'F',
            'SOLBPRE' => ! empty($datos['presupuesto']) ? 'T' : 'F',
            'SOLDDES' => $deseada === null ? null : substr($deseada, 0, 10).' 00:00:00',
            'SOLCHOR' => $texto('franja', 255),
            'SOLCLUR' => $texto('lugar', 100),
            'SOLCDIR' => $texto('direccion', 200),
            'SOLCCON' => $texto('contacto', 100),
            'SOLCEMA' => $texto('email', 255),
            'SOLCTEL' => $texto('telefono', 40),
            'PUM2COD' => $preparado['punto'],
            'SOLNIMP' => $preparado['importe'],
        ];
    }

    /** Líneas, muestras y valores de los campos (GrabarServiciosMuestras, GrabarCamposCliente). */
    private static function guardarDetalle(array $clave, array $preparado): void
    {
        $db = DB::connection('dynamic');
        $base = ['SOL3DEL' => $clave[0], 'SOL3SER' => $clave[1], 'SOL3COD' => $clave[2]];

        foreach ($preparado['lineas'] as $i => $l) {
            $db->table('LABLSO')->insert($base + [
                'LSO1COD' => $i + 1,
                'LSOCTIP' => 'S',
                'SER2DEL' => (string) $l['servicio']->DEL3COD,
                'SER2COD' => (string) $l['servicio']->SER1COD,
                'LSOCDES' => mb_substr($l['nombre'] ?? self::nombreServicio($l['servicio']), 0, 255),
                'LSONCAN' => $l['cantidad'],
                'LSONPRE' => $l['precio'],
                'LSOCDTO' => mb_substr($l['descuento'], 0, 15) ?: null,
            ]);
        }
        foreach ($preparado['muestras'] as $i => $m) {
            $db->table('LABSOM')->insert($base + [
                'SOM1COD' => $i + 1,
                'LSO2COD' => $m['linea'],
                'SOMCIDE' => $m['identificacion'] === '' ? null : $m['identificacion'],
                'SOMCDES' => $m['descripcion'] === '' ? null : $m['descripcion'],
                'SOMCTIM' => $m['tipo'] === '' ? null : $m['tipo'],
                'PUM2COD' => $m['punto'] ?? $preparado['punto'],
                'SOMTTOM' => $m['fecha_toma'],
                'SOMBDES' => 'F',
            ]);
            foreach ($m['valores'] as $v) {
                $db->table('LABSMA')->insert($base + ['SOM3COD' => $i + 1, 'AUT3DEL' => $v['del'], 'AUT3COD' => $v['cod'], 'SMACVAL' => $v['valor']]);
            }
        }
    }

    /** Serie de las solicitudes de la web: CONCSOW; si no, la predeterminada de LABSOL; si no, ninguna. */
    private static function serie(string $delegacion): string
    {
        $db = DB::connection('dynamic');
        $web = trim((string) ($db->table('LABCON')->where('CON1COD', 1)->value('CONCSOW') ?? ''));
        if ($web !== '') {
            return $web;
        }

        return (string) ($db->table('ACCCLT')->where('DEL3COD', $delegacion)->where('CLTCTAB', 'LABSOL')
            ->where('CLTBPRE', 'T')->value('CLTCSER') ?? '');
    }

    // ------------------------------------------------------------------
    // Notificaciones (COM_CrearNotificacionesSolicitud)

    private static function notificacionesActivas(): bool
    {
        $db = DB::connection('dynamic');
        $bd = $db->getDatabaseName();

        return VeolabLicense::moduleActive('dynamic', $bd, 'COM')
            && $db->table('LABCON')->where('CON1COD', 1)->value('CONBSOL') === 'T';
    }

    /** Solicitud nueva (tipo L): al personal con escritura en LAB_SOL, salvo quien la crea. */
    private static function notificarNueva(array $clave, array $cliente, string $descripcion, array $autor): void
    {
        if (! self::notificacionesActivas()) {
            return;
        }
        $db = DB::connection('dynamic');
        $nombre = trim((string) $db->table('SINCLI')->where('DEL3COD', $cliente[0])->where('CLI1COD', $cliente[1])->value('CLICNOM')) ?: $cliente[1];
        $texto = mb_substr($nombre.($descripcion !== '' ? ': '.$descripcion : ''), 0, 255);

        $destinatarios = $db->table('ACCUSU as U')
            ->join('ACCPYF as P', function ($j) {
                $j->on('P.DEL3COD', '=', 'U.PER2DEL')->on('P.PER3COD', '=', 'U.PER2COD');
            })
            ->where('P.FUN3COD', 'LAB_SOL')
            ->whereRaw('(P.PYFNACC % 4) = 3')
            // Personal y usuarios «otro»; nunca un cliente
            ->where(fn ($w) => $w->whereNull('U.USUNTIP')->orWhere('U.USUNTIP', '<>', 1))
            ->where(fn ($w) => $w->whereNull('U.USUBBAJ')->orWhere('U.USUBBAJ', '<>', 'T'))
            ->get(['U.DEL3COD', 'U.USU1COD']);
        foreach ($destinatarios as $u) {
            if ([(string) $u->DEL3COD, (string) $u->USU1COD] === $autor) {
                continue;
            }
            self::notificar('L', $clave, (string) $u->DEL3COD, (string) $u->USU1COD, $texto);
        }
    }

    /**
     * Solicitud decidida (COM_CrearNotificacionesSolicitud con booNueva = False): los recordatorios de
     * pendiente (T) sobran para todos y quien la registró recibe la decisión (D), salvo si es quien la toma.
     * Texto como Veolab: «Cancelada: motivo» (o la descripción si no hay motivo).
     */
    private static function notificarDecision(array $clave, object $solicitud, string $motivo, array $autor): void
    {
        if (! self::notificacionesActivas()) {
            return;
        }
        $db = DB::connection('dynamic');
        $recordatorios = $db->table('ACCNOT')->where('NOTCTIP', 'T')->where('SOL2DEL', $clave[0])->where('SOL2SER', $clave[1])
            ->where('SOL2COD', $clave[2])->get(['DEL3COD', 'NOT1COD']);
        foreach ($recordatorios as $n) {
            $db->table('ACCAVI')->where('AVICTIP', 'N')->where('NOT2DEL', $n->DEL3COD)->where('NOT2COD', $n->NOT1COD)->delete();
            $db->table('ACCNOT')->where('DEL3COD', $n->DEL3COD)->where('NOT1COD', $n->NOT1COD)->delete();
        }

        $registro = [(string) ($solicitud->USU2DEL ?? ''), (string) ($solicitud->USU2COD ?? '')];
        if ($registro[1] === '' || $registro === $autor) {
            return;
        }
        $texto = 'Cancelada: '.($motivo !== '' ? $motivo : (string) ($solicitud->SOLCDES ?? ''));
        self::notificar('D', $clave, $registro[0], $registro[1], mb_substr($texto, 0, 255));
    }

    /**
     * Decisiones sobre sus solicitudes (ACCNOT tipo D) para la campana del usuario: las crea Veolab al
     * aceptar, rechazar o cancelar. Solo las de solicitudes que ve, las más recientes primero.
     */
    public static function decisiones(array $ctx, string $usuDel, string $usuCod, int $dias, int $maximo = 100): array
    {
        if (! self::notificacionesActivas()) {
            return [];
        }
        $filas = DB::connection('dynamic')->table('ACCNOT')
            ->where('USU2DEL', $usuDel)->where('USU2COD', $usuCod)->where('NOTCTIP', 'D')
            ->where('NOTTFEC', '>=', now('Europe/Madrid')->subDays($dias)->format('Y-m-d'))
            ->whereNotNull('SOL2COD')->where('SOL2COD', '>', 0)
            ->orderByDesc('NOTTFEC')->limit($maximo)
            ->get(['NOTTFEC', 'SOL2DEL', 'SOL2SER', 'SOL2COD']);
        $out = [];
        foreach ($filas as $f) {
            $clave = [(string) $f->SOL2DEL, (string) $f->SOL2SER, (int) $f->SOL2COD];
            $s = self::seleccionar(self::solicitudes($ctx))
                ->where('SOL.DEL3COD', $clave[0])->where('SOL.SOL1SER', $clave[1])->where('SOL.SOL1COD', $clave[2])->first();
            if (! $s) {
                continue;
            }
            $out[] = [
                'tipo'        => 'solicitud',
                'solicitud'   => VeolabWebInformes::id($clave),
                'codigo'      => VeolabCodes::format('LABSOL', (string) $clave[2], $clave[0], $clave[1]),
                'estado'      => (string) ($s->SOLCEST ?? 'P'),
                'fase'        => self::fase($s),
                'descripcion' => trim((string) ($s->SOLCDES ?? '')) ?: null,
                'fecha'       => (string) $f->NOTTFEC,
            ];
        }

        return $out;
    }

    /** Notificación con su aviso; antes borra la anterior del mismo tipo para ese usuario. */
    private static function notificar(string $tipo, array $clave, string $usuDel, string $usuCod, string $texto): void
    {
        $db = DB::connection('dynamic');
        $anteriores = $db->table('ACCNOT')->where('NOTCTIP', $tipo)->where('SOL2DEL', $clave[0])->where('SOL2SER', $clave[1])
            ->where('SOL2COD', $clave[2])->where('USU2DEL', $usuDel)->where('USU2COD', $usuCod)->get(['DEL3COD', 'NOT1COD']);
        foreach ($anteriores as $n) {
            $db->table('ACCAVI')->where('NOT2DEL', $n->DEL3COD)->where('NOT2COD', $n->NOT1COD)->delete();
            $db->table('ACCNOT')->where('DEL3COD', $n->DEL3COD)->where('NOT1COD', $n->NOT1COD)->delete();
        }

        $ahora = now()->format('Y-m-d H:i:s');
        $notificacion = VeolabCodes::next('ACCNOT', '', $usuDel);
        $db->table('ACCNOT')->insert([
            'DEL3COD' => $usuDel, 'NOT1COD' => $notificacion, 'NOTTFEC' => $ahora, 'NOTCTIP' => $tipo, 'NOTCAVI' => $texto,
            'USU2DEL' => $usuDel, 'USU2COD' => $usuCod, 'SOL2DEL' => $clave[0], 'SOL2SER' => $clave[1], 'SOL2COD' => $clave[2],
        ]);
        $db->table('ACCAVI')->insert([
            'DEL3COD' => $usuDel, 'AVI1COD' => VeolabCodes::next('ACCAVI', '', $usuDel), 'AVITFEC' => $ahora,
            'AVICTIP' => 'N', 'USU2DEL' => $usuDel, 'USU2COD' => $usuCod, 'NOT2DEL' => $usuDel, 'NOT2COD' => $notificacion,
        ]);
    }

    // ------------------------------------------------------------------

    /** Fecha y hora de la BD en ISO (AAAA-MM-DDTHH:MM:SS), o null. */
    /**
     * Próxima fecha de la toma que el laboratorio planificó al aceptar la solicitud
     * (LABFEP de su planificación): la primera aún sin generar y sin anular.
     */
    private static function tomaPrevista(object $s): ?string
    {
        if ((int) ($s->PLO2COD ?? 0) <= 0) {
            return null;
        }
        $q = DB::connection('dynamic')->table('LABFEP')
            ->where('PLO3DEL', (string) ($s->PLO2DEL ?? ''))->where('PLO3COD', (int) $s->PLO2COD)
            ->whereNotNull('FEPTINI')
            ->where(fn ($w) => $w->whereNull('FEPBCOM')->orWhere('FEPBCOM', '<>', 'T'));
        if (VeolabVersion::isV3()) {
            $q->where(fn ($w) => $w->whereNull('FEPCEST')->orWhere('FEPCEST', '<>', 'N'));
        }

        return self::fechaHora($q->min('FEPTINI'));
    }

    private static function fechaHora($valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return str_replace(' ', 'T', substr((string) $valor, 0, 19));
    }
}
