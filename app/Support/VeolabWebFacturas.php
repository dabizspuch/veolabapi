<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Facturas de Veolab Web (FACFAC con sus líneas FACLIF), de solo consulta, con las reglas de
 * Veolab 3 (Facturas.frm, FichaFactura.frm):
 *
 *  - Módulo FAC activo y funcionalidad FAC_FAC del perfil (lectura basta).
 *  - Cliente: las facturadas a su cliente y a sus subclientes (CLI2*, el cliente de facturación:
 *    la de un subcliente que factura a su principal la ve el principal). Personal: las de su
 *    delegación y las comunes; con clientes asociados (GRHCLI), solo las de esos clientes.
 *  - Todas las emitidas, enviadas o no (FACBENV), porque con Veri*factu ya están registradas. Nunca
 *    los borradores (FACBBOR).
 *  - Con importes siempre: quien tiene acceso a Facturas las ve enteras, aunque su perfil oculte los
 *    precios en el resto (ACCPER.PERBPRE).
 *  - Situación: pagada (FACBCOB), vencida (sin cobrar y con FACDPRV hoy o antes: el mismo día ya está
 *    vencida, como FAC_FacturaVencida), rectificada (sin cobrar y sus rectificativas la dejan a cero), pendiente o
 *    rectificativa (FACBREC). Lo que queda por pagar (FACNPEN) solo si se ha pagado una parte.
 *  - Factura rectificada sin cobrar: al emitir la rectificativa, Veolab 3 le pone FACNPEN a 0 sin
 *    marcarla cobrada (FAC_DesvincularOperaciones), y toda rectificativa es por diferencias. Lo que
 *    se debe es su total más el de sus rectificativas emitidas: por debajo de una unidad de moneda
 *    (restos de redondeo al rectificar), «rectificada»; si no, ese resto, como pendiente o vencida.
 *  - Líneas como la plantilla de exportación (VeolabWebLineas), cada una con su análisis (OPE2*).
 *  - PDF: el más reciente de la factura en su carpeta especial de la gestión documental (DOCFAT,
 *    carpeta 16 «Facturas»), si la plantilla lo guardó en la base de datos.
 *  - Las notas (FACCNOT) y la categoría (FACCCAT) no salen: son del laboratorio.
 *
 * Requiere la conexión 'dynamic' apuntando a la BD del laboratorio.
 */
class VeolabWebFacturas
{
    public const POR_PAGINA = 25;

    /** Servicios de cada factura en el listado (la web los muestra en una línea, cortada) */
    private const MAX_SERVICIOS = 12;

    /** Carpeta especial de facturas en la gestión documental (predef.sql). */
    private const CARPETA = 16;

    // ------------------------------------------------------------------
    // Contexto

    /** Lo que puede hacer el usuario de Veolab (fila de ACCUSU), o null sin acceso a Facturas. */
    public static function contexto(object $usuario): ?array
    {
        $db = DB::connection('dynamic');
        if (! VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'FAC')) {
            return null;
        }

        $valor = (int) ($db->table('ACCPYF')->where('DEL3COD', (string) ($usuario->PER2DEL ?? ''))
            ->where('PER3COD', (int) ($usuario->PER2COD ?? 0))->where('FUN3COD', 'FAC_FAC')->value('PYFNACC') ?? 0);
        if (VeolabPermissions::access($valor) === null) {
            return null;
        }

        $tipo = (int) $usuario->USUNTIP;
        $cliente = $tipo === 1 ? [(string) $usuario->CLI2DEL, (string) $usuario->CLI2COD] : null;
        // Un usuario cliente sin cliente no ve nada
        if ($cliente !== null && $cliente[1] === '') {
            return null;
        }

        // Personal con clientes asociados: solo los suyos y los de los ausentes a los que sustituye (SES_ClienteAsociado)
        $asociados = null;
        // Igual para los usuarios «otro» (externos que trabajan como personal)
        if ($tipo !== 1 && ($usuario->EMP2COD ?? null) !== null) {
            $asociados = VeolabWebInformes::asociadosDeEmpleado((string) $usuario->EMP2DEL, (int) $usuario->EMP2COD);
        }

        return [
            'tipo'       => $tipo,
            'clientes'   => $cliente === null ? null : VeolabWebInformes::conSubclientes($cliente),
            'asociados'  => $asociados,
            'delegacion' => (string) $usuario->DEL3COD,
        ];
    }

    /** ¿Ve facturas de varios clientes? Entonces necesita saber de cuál es cada una. */
    public static function verCliente(array $ctx): bool
    {
        return $ctx['clientes'] === null || count($ctx['clientes']) > 1;
    }

    // ------------------------------------------------------------------
    // Consulta

    /** Facturas que puede ver el usuario (alias FAC): emitidas, sin borradores. */
    private static function facturas(array $ctx): Builder
    {
        $q = DB::connection('dynamic')->table('FACFAC as FAC')
            ->where(fn ($w) => $w->whereNull('FAC.FACBBOR')->orWhere('FAC.FACBBOR', '<>', 'T'));

        $clientes = $ctx['clientes'] ?? $ctx['asociados'];
        if ($ctx['clientes'] === null && $ctx['delegacion'] !== '') {
            $q->whereIn('FAC.DEL3COD', ['', $ctx['delegacion']]);
        }
        if ($clientes !== null) {
            $q->where(function ($w) use ($clientes) {
                foreach ($clientes as [$del, $cod]) {
                    $w->orWhere(fn ($o) => $o->where('FAC.CLI2DEL', $del)->where('FAC.CLI2COD', $cod));
                }
            });
        }

        return $q;
    }

    /**
     * Facturas emitidas en los últimos días, para los avisos (VeolabWebAvisos): las más recientes
     * primero, con su fecha de factura (sin hora).
     */
    public static function paraAvisar(array $ctx, int $dias): array
    {
        $desde = now('Europe/Madrid')->subDays($dias)->format('Y-m-d').' 00:00:00';

        return self::facturas($ctx)->where('FAC.FACDFAC', '>=', $desde)
            ->orderByDesc('FAC.FACDFAC')->orderByDesc('FAC.FAC1COD')->limit(50)
            ->get(['FAC.DEL3COD', 'FAC.FAC1SER', 'FAC.FAC1COD', 'FAC.FACCCON', 'FAC.FACDFAC'])
            ->map(fn ($f) => [
                'factura'     => VeolabWebInformes::id(self::clave($f)),
                'codigo'      => self::codigo(self::clave($f)),
                'descripcion' => trim((string) ($f->FACCCON ?? '')) ?: null,
                'fecha'       => substr((string) $f->FACDFAC, 0, 19),
            ])->all();
    }

    /** Hoy en España, a las 00:00 (FACDPRV se guarda sin hora). */
    private static function hoy(): string
    {
        return now('Europe/Madrid')->format('Y-m-d').' 00:00:00';
    }

    private static function noCobrada(Builder $q): void
    {
        $q->where(fn ($w) => $w->whereNull('FAC.FACBCOB')->orWhere('FAC.FACBCOB', '<>', 'T'));
    }

    private static function noRectificativa(Builder $q): void
    {
        $q->where(fn ($w) => $w->whereNull('FAC.FACBREC')->orWhere('FAC.FACBREC', '<>', 'T'));
    }

    /** Suma de las rectificativas emitidas de la factura FAC (negativa si la rebajan), o NULL si no tiene. */
    private static function rectificado(): string
    {
        return "(SELECT SUM(R.FACNTOT) FROM FACFAC R WHERE R.FACBREC = 'T' AND (R.FACBBOR IS NULL OR R.FACBBOR <> 'T')"
            .' AND R.FAC2DEL = FAC.DEL3COD AND R.FAC2SER = FAC.FAC1SER AND R.FAC2COD = FAC.FAC1COD)';
    }

    /** Con rectificativas, lo que queda por debajo de esto se da por saldado (restos de redondeo). */
    private const SALDADA = 1;

    /** Lo que se debe de una factura con rectificativas: su total más el de ellas. */
    private static function neto(object $f): float
    {
        return round((float) $f->FACNTOT + (float) $f->RECTIFICADO, 2);
    }

    /** Página del listado. Filtros: grupo (pendientes, pagadas), anio y q. */
    public static function listado(array $ctx, array $filtros, int $pagina): array
    {
        $q = self::facturas($ctx);
        // Los años con alguna factura, para el filtro (no todos los del intervalo)
        $anios = (clone $q)->whereNotNull('FAC.FACDFAC')->selectRaw('DISTINCT SUBSTR(FAC.FACDFAC, 1, 4) as anio')
            ->pluck('anio')->map(fn ($a) => (int) $a)->filter()->sortDesc()->values()->all();

        match ($filtros['grupo'] ?? '') {
            'pendientes' => (function () use ($q) {
                self::noCobrada($q);
                self::noRectificativa($q);
                // Ni las que sus rectificativas dejan a cero
                $q->whereRaw('('.self::rectificado().' IS NULL OR FAC.FACNTOT + '.self::rectificado().' >= '.self::SALDADA.')');
            })(),
            // Una rectificativa no es una factura pagada: tiene su propia situación
            'pagadas'    => (function () use ($q) {
                $q->where('FAC.FACBCOB', 'T');
                self::noRectificativa($q);
            })(),
            default      => null,
        };

        if (! empty($filtros['anio'])) {
            $anio = (int) $filtros['anio'];
            $q->where('FAC.FACDFAC', '>=', "{$anio}-01-01 00:00:00")->where('FAC.FACDFAC', '<', ($anio + 1).'-01-01 00:00:00');
        }

        $texto = trim((string) ($filtros['q'] ?? ''));
        if ($texto !== '') {
            $like = '%'.addcslashes($texto, '%_\\').'%';
            $q->where(function ($w) use ($like, $texto) {
                $w->where('FAC.FACCCON', 'like', $like)
                    // También por lo facturado
                    ->orWhereExists(fn ($e) => $e->from('FACLIF')->whereColumn('FACLIF.FAC3DEL', 'FAC.DEL3COD')
                        ->whereColumn('FACLIF.FAC3SER', 'FAC.FAC1SER')->whereColumn('FACLIF.FAC3COD', 'FAC.FAC1COD')
                        ->whereIn('FACLIF.LIFCTIP', ['S', 'O', 'T'])->where('FACLIF.LIFCDES', 'like', $like));
                // «F2026/118» o «118»: el número de la factura
                if (preg_match('/^(?:.*\D)?(\d{1,9})$/', $texto, $m)) {
                    $w->orWhere('FAC.FAC1COD', (int) $m[1]);
                }
            });
        }

        $total = (clone $q)->count();
        $filas = self::seleccionar($q)
            ->orderByDesc('FAC.FACDFAC')->orderByDesc('FAC.FAC1COD')
            ->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA + 1)->get();
        $hayMas = $filas->count() > self::POR_PAGINA;
        $filas = $filas->take(self::POR_PAGINA);
        $servicios = self::servicios($filas->map(fn ($f) => self::clave($f))->all());
        $pdfs = self::conPdf($filas->map(fn ($f) => self::clave($f))->all());

        return [
            'data'  => $filas->map(fn ($f) => self::resumenFila($ctx, $f)
                + ['servicios' => $servicios[implode("\t", self::clave($f))] ?? [], 'pdf' => isset($pdfs[implode("\t", self::clave($f))])])->values()->all(),
            'meta'  => ['pagina' => $pagina, 'hay_mas' => $hayMas, 'total' => $total],
            'anios' => $anios,
        ];
    }

    /** @return array<string, list<string>>  por «delegación TAB serie TAB número» */
    private static function servicios(array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $filas = DB::connection('dynamic')->table('FACLIF')
            ->where(function ($w) use ($claves) {
                foreach ($claves as $c) {
                    $w->orWhere(fn ($v) => $v->where('FAC3DEL', $c[0])->where('FAC3SER', $c[1])->where('FAC3COD', $c[2]));
                }
            })
            ->orderBy('FAC3DEL')->orderBy('FAC3SER')->orderBy('FAC3COD')->orderBy('LIF1COD')
            ->get(['FAC3DEL', 'FAC3SER', 'FAC3COD', 'LIFCTIP', 'LIFCDES', 'ESC2COD']);

        return VeolabWebLineas::servicios($filas, 'LIF', fn ($l) => $l->FAC3DEL."\t".$l->FAC3SER."\t".(int) $l->FAC3COD,
            self::MAX_SERVICIOS);
    }

    private static function seleccionar(Builder $q): Builder
    {
        return $q->leftJoin('SINCLI as CLI', function ($j) {
            $j->on('CLI.DEL3COD', '=', 'FAC.CLI2DEL')->on('CLI.CLI1COD', '=', 'FAC.CLI2COD');
        })->select(['FAC.*', 'CLI.CLICNOM', DB::raw(self::rectificado().' as RECTIFICADO')]);
    }

    private static function clave(object $f): array
    {
        return [(string) $f->DEL3COD, (string) $f->FAC1SER, (int) $f->FAC1COD];
    }

    public static function codigo(array $clave): string
    {
        return VeolabCodes::format('FACFAC', (string) $clave[2], $clave[0], $clave[1]);
    }

    private static function resumenFila(array $ctx, object $f): array
    {
        $situacion = self::situacion($f);
        $total = round((float) $f->FACNTOT, 2);
        $fila = [
            'id'          => VeolabWebInformes::id(self::clave($f)),
            'codigo'      => self::codigo(self::clave($f)),
            'fecha'       => self::fecha($f->FACDFAC),
            'concepto'    => (string) ($f->FACCCON ?? ''),
            'situacion'   => $situacion,
            'vencimiento' => self::fecha($f->FACDPRV),
            'fecha_pago'  => $situacion === 'pagada' ? self::fecha($f->FACDPAG) : null,
            'total'       => $total,
        ];
        // Lo que queda, solo si ya se ha pagado una parte (FichaFactura: el pendiente vacío es todo); con
        // rectificativas, lo que dejan (su FACNPEN ya no vale: Veolab lo pone a 0)
        $pendiente = ($f->RECTIFICADO ?? null) !== null ? self::neto($f) : round((float) ($f->FACNPEN ?? 0), 2);
        if (in_array($situacion, ['pendiente', 'vencida'], true) && $pendiente > 0 && $pendiente < $total) {
            $fila['pendiente'] = $pendiente;
        }
        if (self::verCliente($ctx)) {
            $fila['cliente'] = trim((string) ($f->CLICNOM ?? '')) ?: (string) $f->CLI2COD;
        }

        return $fila;
    }

    /** Lo que ve el cliente: rectificativa, pagada, rectificada, vencida o pendiente. */
    private static function situacion(object $f): string
    {
        if (($f->FACBREC ?? '') === 'T') {
            return 'rectificativa';
        }
        if (($f->FACBCOB ?? '') === 'T') {
            return 'pagada';
        }
        if (($f->RECTIFICADO ?? null) !== null && self::neto($f) < self::SALDADA) {
            return 'rectificada';
        }
        $vence = self::fecha($f->FACDPRV);

        // Veolab 3 (FAC_FacturaVencida) solo la da por no vencida si hoy es anterior a FACDPRV.
        return $vence !== null && $vence <= substr(self::hoy(), 0, 10) ? 'vencida' : 'pendiente';
    }

    /** ¿Ve el usuario la factura con ese id? (para ligarle un mensaje, VeolabWebMensajes) */
    public static function visible(array $ctx, string $id): bool
    {
        return self::buscar($ctx, $id) !== null;
    }

    /** La factura con ese id si el usuario la ve, o null. */
    private static function buscar(array $ctx, string $id): ?object
    {
        $clave = VeolabWebInformes::claveDeId($id);
        if ($clave === null || count($clave) !== 3 || ! is_int($clave[2])) {
            return null;
        }

        return self::seleccionar(self::facturas($ctx))
            ->where('FAC.DEL3COD', (string) $clave[0])->where('FAC.FAC1SER', (string) $clave[1])->where('FAC.FAC1COD', $clave[2])
            ->first();
    }

    /** Enlace {id, codigo} a otra factura, si el usuario la ve. */
    private static function enlace(array $ctx, ?string $del, ?string $ser, $cod): ?array
    {
        if ($cod === null || $ser === null) {
            return null;
        }
        $clave = [(string) $del, (string) $ser, (int) $cod];
        $existe = self::facturas($ctx)
            ->where('FAC.DEL3COD', $clave[0])->where('FAC.FAC1SER', $clave[1])->where('FAC.FAC1COD', $clave[2])->exists();

        return $existe ? ['id' => VeolabWebInformes::id($clave), 'codigo' => self::codigo($clave)] : null;
    }

    /**
     * Ficha de la factura, o null si no existe o no la ve. $presupuestos: contexto de Presupuestos
     * o null (para enlazar el presupuesto del que sale, si lo ve).
     */
    public static function ficha(array $ctx, string $id, ?array $presupuestos): ?array
    {
        $f = self::buscar($ctx, $id);
        if (! $f) {
            return null;
        }
        $db = DB::connection('dynamic');
        $clave = self::clave($f);

        $lineas = $db->table('FACLIF')
            ->where('FAC3DEL', $clave[0])->where('FAC3SER', $clave[1])->where('FAC3COD', $clave[2])
            ->orderBy('LIF1COD')->get();
        // Cada línea con su análisis (la operación facturada), para ir a su informe
        $analisis = function (object $l): array {
            if ($l->OPE2COD === null) {
                return [];
            }
            $op = [(string) $l->OPE2DEL, (string) $l->OPE2SER, (int) $l->OPE2COD];

            return ['analisis' => [
                'id'     => VeolabWebInformes::id($op),
                'codigo' => VeolabCodes::format('LABOPE', (string) $op[2], $op[0], $op[1]),
            ]];
        };

        $rectificativas = self::facturas($ctx)
            ->where('FAC.FAC2DEL', $clave[0])->where('FAC.FAC2SER', $clave[1])->where('FAC.FAC2COD', $clave[2])
            ->where('FAC.FACBREC', 'T')->orderBy('FAC.FACDFAC')->get(['FAC.DEL3COD', 'FAC.FAC1SER', 'FAC.FAC1COD'])
            ->map(fn ($r) => ['id' => VeolabWebInformes::id(self::clave($r)), 'codigo' => self::codigo(self::clave($r))])->all();

        $presupuesto = null;
        if ($presupuestos !== null && $f->PRE2COD !== null) {
            $presupuesto = VeolabWebPresupuestos::enlace($presupuestos, [(string) $f->PRE2DEL, (string) $f->PRE2SER, (int) $f->PRE2COD]);
        }

        $cuenta = preg_replace('/\s+/', '', (string) ($f->FACCNUC ?? ''));

        return self::resumenFila($ctx, $f) + [
            'forma_pago'     => trim((string) ($f->FACCFOP ?? '')),
            // Solo las últimas cifras de la cuenta del cliente (la de la domiciliación)
            'cuenta'         => strlen($cuenta) >= 4 ? substr($cuenta, -4) : '',
            'titular'        => ['nombre' => self::titular($f), 'nif' => trim((string) ($f->FACCNIF ?? ''))],
            'rectifica'      => ($f->FACBREC ?? '') === 'T' ? self::enlace($ctx, $f->FAC2DEL, $f->FAC2SER, $f->FAC2COD) : null,
            'rectificativas' => $rectificativas,
            'presupuesto'    => $presupuesto,
            'verifactu'      => ($f->FACBVER ?? '') === 'T' && in_array((string) $f->FACCEST, ['A', 'D'], true),
            'desglose'       => in_array((string) $f->FACCTID, ['S', 'T', 'O', 'N'], true) ? (string) $f->FACCTID : 'S',
            'lineas'         => VeolabWebLineas::lineas($lineas, 'LIF', true, $analisis),
            'totales'        => VeolabWebLineas::totales($f, 'FAC'),
            'pdf'            => self::documento($clave) !== null,
        ];
    }

    /** Razón social o nombre y apellidos del cliente, como quedaron en la factura. */
    private static function titular(object $f): string
    {
        $razon = trim((string) ($f->FACCRAS ?? ''));
        if ($razon !== '') {
            return $razon;
        }

        return trim(implode(' ', array_filter([trim((string) ($f->FACCNOP ?? '')), trim((string) ($f->FACCAP1 ?? '')),
            trim((string) ($f->FACCAP2 ?? ''))])));
    }

    /** PDF de la factura (fila de DOCFAT) si el usuario la ve, o null. */
    public static function pdf(array $ctx, string $id): ?object
    {
        $f = self::buscar($ctx, $id);

        return $f ? self::documento(self::clave($f)) : null;
    }

    /** El PDF más reciente de la factura en la carpeta de facturas. */
    /** Las que tienen PDF, para el listado: [«delegación TAB serie TAB número» => true]. */
    private static function conPdf(array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $filas = DB::connection('dynamic')->table('DOCFAT')
            ->where('DIR2DEL', '')->where('DIR2COD', self::CARPETA)
            ->whereRaw('LOWER(FATCTIP) = ?', ['pdf'])
            ->where(function ($w) use ($claves) {
                foreach ($claves as $c) {
                    $w->orWhere(fn ($o) => $o->where('DEL3COD', $c[0])->where('FAC2SER', $c[1])->where('FAC2COD', $c[2]));
                }
            })
            ->get(['DEL3COD', 'FAC2SER', 'FAC2COD']);
        $out = [];
        foreach ($filas as $d) {
            $out[implode("\t", [(string) $d->DEL3COD, (string) $d->FAC2SER, (int) $d->FAC2COD])] = true;
        }

        return $out;
    }

    private static function documento(array $clave): ?object
    {
        return DB::connection('dynamic')->table('DOCFAT')
            ->where('DIR2DEL', '')->where('DIR2COD', self::CARPETA)
            ->where('DEL3COD', $clave[0])->where('FAC2SER', $clave[1])->where('FAC2COD', $clave[2])
            ->whereRaw('LOWER(FATCTIP) = ?', ['pdf'])
            ->orderByDesc('FAT1COD')
            ->first(['DEL3COD', 'FAT1COD', 'FATCNOM', 'FATCNOC', 'FATCTIP', 'FATBZIP', 'VER2COD']);
    }

    private static function fecha($valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return substr((string) $valor, 0, 10);
    }
}
