<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

/**
 * Fechas de planificación (LABFEP) de Veolab 3: estado, recolector del día,
 * observaciones, orden en la ruta y recogida. Réplica de Planificaciones.frm
 * (MarcarGenerada, MarcarNoRealizada = «Anular», AsignarTecnico),
 * FichaFechaPlanificacion y FichaPlanificacion.Grabar («Periodicidad»).
 *
 * Estado de una fecha:
 *  - generada: FEPBCOM = 'T' (tiene operación).
 *  - anulada: FEPCEST = 'N' con motivo (FEPCMOT) y hora (FEPTREA); se
 *    deshace marcándola pendiente. Una generada no se anula.
 *  - pendiente: lo demás.
 *
 * Recolector del día (LABFEP.EMP2*): vacío = el de la planificación. Si la
 * fecha está en una recogida, el recolector es el de la recogida y cambia en
 * ella y en todas sus fechas sin generar. Elegir el de la planificación deja
 * la fecha sin uno propio.
 *
 * Lógica compartida por los controladores v2 y las rutas de Veolab Web: el
 * parámetro $actor (usuario de Veolab que actúa) se anota en la auditoría
 * (VeolabAudit::actingAs). Debe llamarse dentro de una transacción.
 */
class VeolabPlanningDates
{
    public const PENDIENTE = 'pendiente';
    public const GENERADA = 'generada';
    public const ANULADA = 'anulada';

    /** Columnas de LABFEP que se leen (las de Veolab 3 solo en bases 3.0). */
    public static function columns(string $alias = ''): array
    {
        $p = $alias === '' ? '' : "{$alias}.";
        $cols = ['PLO3DEL', 'PLO3COD', 'FEP1COD', 'FEPTINI', 'FEPBCOM'];
        if (VeolabVersion::isV3()) {
            $cols = array_merge($cols, ['FEPCEST', 'FEPCMOT', 'FEPTREA', 'FEPCOBS', 'FEPNORD',
                'EMP2DEL', 'EMP2COD', 'RCG2DEL', 'RCG2SER', 'RCG2COD']);
        }
        if (self::conPlazoMensual()) {
            $cols[] = 'FEPBDIA';
        }

        return array_map(fn ($c) => $p.$c, $cols);
    }

    /**
     * ¿Tiene la base el plazo de la toma (Veolab 3.1)? LABPLO.PLOCPLZ: vacío o 'D', la fecha es el
     * día de la toma; 'M', cualquier día de su mes. LABFEP.FEPBDIA = 'T': una fecha de plazo
     * mensual a la que ya se le ha dado un día concreto (entonces cuenta como de ese día).
     */
    public static function conPlazoMensual(): bool
    {
        return VeolabEsquema::tieneColumna('LABPLO', 'PLOCPLZ') && VeolabEsquema::tieneColumna('LABFEP', 'FEPBDIA');
    }

    /**
     * Limita una consulta de LABFEP (alias $f) unida a LABPLO (alias $p) a las fechas «del mes»
     * (plazo mensual sin día fijado) o, con $delMes false, a las que tienen día. Sin plazo
     * mensual en la base todas tienen día.
     */
    public static function whereDelMes($query, bool $delMes, string $f = 'f', string $p = 'p')
    {
        if (! self::conPlazoMensual()) {
            return $delMes ? $query->whereRaw('1 = 0') : $query;
        }
        $mensual = fn ($q) => $q->where("{$p}.PLOCPLZ", 'M')->where(fn ($w) => $w->whereNull("{$f}.FEPBDIA")->orWhere("{$f}.FEPBDIA", '<>', 'T'));

        return $delMes
            ? $query->where($mensual)
            : $query->where(fn ($q) => $q->whereNull("{$p}.PLOCPLZ")->orWhere("{$p}.PLOCPLZ", '<>', 'M')->orWhere("{$f}.FEPBDIA", 'T'));
    }

    /**
     * Da a una fecha de plazo mensual un día concreto ($dia, Y-m-d, conservando la hora) y la marca
     * como de día fijado; con $dia null la devuelve al mes (el día 1, sin marca). Como la ficha de
     * la fecha de Veolab: el día tiene que ser del mes de la toma (la fecha se reconoce por su mes)
     * y el aviso de la agenda se rehace. Dentro de la transacción del cambio.
     */
    public static function fixDay(string $del, int $plan, int $date, ?string $dia, ?string $actor = null): void
    {
        $row = self::find($del, $plan, $date);
        $mes = substr((string) $row->FEPTINI, 0, 7);
        if ($dia !== null && substr($dia, 0, 7) !== $mes) {
            throw new BusinessRuleException('El día tiene que ser del mes de la toma', 'dia_fuera_del_mes');
        }
        $hora = strlen((string) $row->FEPTINI) >= 19 ? substr((string) $row->FEPTINI, 11, 8) : '00:00:00';
        self::where($del, $plan, $date)->update(['FEPTINI' => ($dia ?? $mes.'-01').' '.$hora, 'FEPBDIA' => $dia === null ? null : 'T']);
        self::audit($del, $plan, 'LABFEPFEPTINI', $dia ?? $mes, $actor);
        // Con aviso en la agenda, sus fechas se rehacen para que el evento quede en su día
        $planificacion = DB::connection('dynamic')->table('LABPLO')->where('DEL3COD', $del)->where('PLO1COD', $plan)->first();
        if (($planificacion->PLOBAVI ?? null) === 'T') {
            VeolabAgenda::syncPlanning($del, $plan);
        }
    }

    /** Estado de una fila de LABFEP. */
    public static function state(object $row): string
    {
        if (($row->FEPBCOM ?? null) === 'T') {
            return self::GENERADA;
        }

        return ($row->FEPCEST ?? null) === 'N' ? self::ANULADA : self::PENDIENTE;
    }

    /**
     * Fecha tal como la devuelve la API: {codigo, fecha, completada} y, en
     * Veolab 3, estado, motivo, fecha_real, observaciones, orden, recolector
     * propio (null = el de la planificación) y recogida (null = ninguna).
     */
    public static function toArray(object $row): array
    {
        $out = [
            'codigo'     => (int) $row->FEP1COD,
            'fecha'      => $row->FEPTINI,
            'completada' => ($row->FEPBCOM ?? null) === 'T' ? 'T' : 'F',
        ];
        if (property_exists($row, 'FEPCEST')) {
            $out += [
                'estado'        => self::state($row),
                'motivo'        => $row->FEPCMOT,
                'fecha_real'    => $row->FEPTREA,
                'observaciones' => $row->FEPCOBS,
                'orden'         => $row->FEPNORD !== null ? (int) $row->FEPNORD : null,
                'empleado_recolector_delegacion' => (int) $row->EMP2COD !== 0 ? (string) $row->EMP2DEL : null,
                'empleado_recolector_codigo'     => (int) $row->EMP2COD !== 0 ? (int) $row->EMP2COD : null,
                'recogida' => (int) $row->RCG2COD > 0 ? [
                    'delegacion' => (string) $row->RCG2DEL,
                    'serie'      => (string) ($row->RCG2SER ?? ''),
                    'codigo'     => (int) $row->RCG2COD,
                ] : null,
            ];
        }
        if (property_exists($row, 'FEPBDIA')) {
            $out['dia_fijado'] = ($row->FEPBDIA ?? null) === 'T' ? 'T' : 'F';
        }

        return $out;
    }

    /** Fila de la fecha (activa, con FEPTINI) bloqueada; BusinessRuleException si no existe. */
    public static function find(string $del, int $plan, int $date, bool $lock = true): object
    {
        $query = DB::connection('dynamic')->table('LABFEP')
            ->where('PLO3DEL', $del)->where('PLO3COD', $plan)->where('FEP1COD', $date)->whereNotNull('FEPTINI');
        $row = ($lock ? $query->lockForUpdate() : $query)->first(self::columns());
        if (! $row) {
            throw new BusinessRuleException('Fecha de planificación no encontrada');
        }

        return $row;
    }

    /**
     * Marca la fecha generada o pendiente (Planificaciones.MarcarGenerada): en
     * los dos casos deja de estar anulada.
     */
    public static function markGenerated(string $del, int $plan, int $date, bool $generated, ?string $actor = null): void
    {
        self::find($del, $plan, $date);
        $update = ['FEPBCOM' => $generated ? 'T' : 'F'];
        if (VeolabVersion::isV3()) {
            $update += ['FEPCEST' => null, 'FEPCMOT' => null];
        }
        self::where($del, $plan, $date)->update($update);
        self::audit($del, $plan, 'LABFEPFEPBCOM', $generated ? 'Sí' : 'No', $actor);
    }

    /**
     * Anula una fecha sin operación (Planificaciones.MarcarNoRealizada): se
     * guarda el motivo y la hora; con $when, la de la visita o del intento.
     */
    public static function annul(string $del, int $plan, int $date, string $reason, ?string $when = null, ?string $actor = null): void
    {
        VeolabVersion::require(VeolabVersion::V3, 'Anular fechas de planificación');
        $reason = mb_substr(trim($reason), 0, 100);
        if ($reason === '') {
            throw new BusinessRuleException('Falta el motivo de la anulación');
        }
        $row = self::find($del, $plan, $date);
        if ($row->FEPBCOM === 'T') {
            throw new BusinessRuleException('La fecha ya tiene operación: anule la operación');
        }
        self::where($del, $plan, $date)->update([
            'FEPCEST' => 'N',
            'FEPCMOT' => $reason,
            'FEPTREA' => $when ? (new \DateTimeImmutable($when))->format('Y-m-d H:i:s') : DB::raw('NOW()'),
        ]);
        self::audit($del, $plan, 'LABFEPFEPCEST', 'Anulada: '.$reason, $actor);
    }

    /**
     * Recolector de una fecha sin operación (Planificaciones.AsignarTecnico).
     * Con la fecha en una recogida cambia el de la recogida y el de todas sus
     * fechas sin generar. Con $empCode = 0 la fecha vuelve al recolector de la
     * planificación.
     */
    public static function assignCollector(string $del, int $plan, int $date, string $empDel, int $empCode, ?string $actor = null): void
    {
        VeolabVersion::require(VeolabVersion::V3, 'El recolector de una fecha');
        $row = self::find($del, $plan, $date);
        if ($row->FEPBCOM === 'T') {
            throw new BusinessRuleException('La fecha ya tiene operación: cambie el recolector en la operación');
        }
        $db = DB::connection('dynamic');
        $employee = $empCode > 0 ? ['EMP2DEL' => $empDel, 'EMP2COD' => $empCode] : ['EMP2DEL' => null, 'EMP2COD' => null];
        if ($empCode > 0 && ! $db->table('GRHEMP')->where('DEL3COD', $empDel)->where('EMP1COD', $empCode)->exists()) {
            throw new BusinessRuleException('El empleado recolector no existe');
        }

        self::where($del, $plan, $date)->update($employee);
        if ((int) $row->RCG2COD > 0) {
            VeolabCollections::setCollector((string) $row->RCG2DEL, (string) ($row->RCG2SER ?? ''), (int) $row->RCG2COD, $empDel, $empCode, $actor);
        }
        self::clearIfPlanningCollector($del, $plan, $date);

        $name = $empCode > 0 ? (string) $db->table('GRHEMP')->where('DEL3COD', $empDel)->where('EMP1COD', $empCode)->value('EMPCNOM') : '';
        self::audit($del, $plan, 'LABFEPEMP2COD', $name, $actor);
    }

    /** Si el recolector de la fecha es el de la planificación, la fecha vuelve a no tener uno propio. */
    public static function clearIfPlanningCollector(string $del, int $plan, ?int $date = null): void
    {
        $owner = DB::connection('dynamic')->table('LABPLO')->where('DEL3COD', $del)->where('PLO1COD', $plan)->first(['EMP2DEL', 'EMP2COD']);
        if (! $owner || (int) $owner->EMP2COD === 0) {
            return;
        }
        DB::connection('dynamic')->table('LABFEP')->where('PLO3DEL', $del)->where('PLO3COD', $plan)
            ->when($date !== null, fn ($q) => $q->where('FEP1COD', $date))
            ->where('EMP2DEL', (string) $owner->EMP2DEL)->where('EMP2COD', (int) $owner->EMP2COD)
            ->update(['EMP2DEL' => null, 'EMP2COD' => null]);
    }

    /**
     * Recolector de la planificación cambiado (FichaPlanificacion.Grabar): vale
     * para todas sus fechas sin generar, también las que tenían otro.
     */
    public static function resetCollectors(string $del, int $plan): void
    {
        if (! VeolabVersion::isV3()) {
            return;
        }
        DB::connection('dynamic')->table('LABFEP')->where('PLO3DEL', $del)->where('PLO3COD', $plan)
            ->where(fn ($q) => $q->whereNull('FEPBCOM')->orWhere('FEPBCOM', '<>', 'T'))
            ->whereNotNull('EMP2COD')
            ->update(['EMP2DEL' => null, 'EMP2COD' => null]);
    }

    /**
     * Observaciones, orden en la ruta y hora real de una fecha
     * (FichaFechaPlanificacion y Veolab Web). Solo los indicados en $fields:
     * observaciones, orden, fecha_real.
     */
    public static function updateDetails(string $del, int $plan, int $date, array $fields, ?string $actor = null): void
    {
        VeolabVersion::require(VeolabVersion::V3, 'Los datos de una fecha');
        self::find($del, $plan, $date);
        $update = [];
        if (array_key_exists('observaciones', $fields)) {
            $update['FEPCOBS'] = $fields['observaciones'] === null ? null : mb_substr(trim((string) $fields['observaciones']), 0, 255);
        }
        if (array_key_exists('orden', $fields)) {
            $update['FEPNORD'] = $fields['orden'] === null ? null : (int) $fields['orden'];
        }
        if (array_key_exists('fecha_real', $fields)) {
            $update['FEPTREA'] = $fields['fecha_real'] ? (new \DateTimeImmutable($fields['fecha_real']))->format('Y-m-d H:i:s') : null;
        }
        if (! $update) {
            return;
        }
        self::where($del, $plan, $date)->update($update);
        foreach ($update as $column => $value) {
            self::audit($del, $plan, 'LABFEP'.$column, (string) $value, $actor);
        }
    }

    /**
     * Regenera las fechas de una planificación (FichaPlanificacion.Grabar,
     * «Periodicidad»). Las generadas y las anuladas se conservan tal cual. Las
     * pendientes que siguen en el calendario nuevo conservan su código (valen
     * sus etiquetas, la ruta descargada en Veolab Web, su recolector y su
     * recogida); las demás se desactivan (FEPTINI = NULL, se conservan por el
     * vínculo de los códigos de barras) y salen de su recogida, que se elimina
     * si se queda vacía (24-12-2026). Se crean las que faltan.
     *
     * @param  string[]  $dates  'Y-m-d H:i:s'
     */
    public static function regenerate(string $del, int $plan, array $dates, bool $isNew): void
    {
        $db = DB::connection('dynamic');
        $where = ['PLO3DEL' => $del, 'PLO3COD' => $plan];
        $v3 = VeolabVersion::isV3();
        $notGenerated = fn ($q) => $q->where(fn ($w) => $w->whereNull('FEPBCOM')->orWhere('FEPBCOM', 'F'));
        $notAnnulled = fn ($q) => $v3 ? $q->where(fn ($w) => $w->whereNull('FEPCEST')->orWhere('FEPCEST', '<>', 'N')) : $q;

        // Con plazo mensual cada fecha vale por su mes, tenga el día que tenga (fijado o no): la
        // pendiente de un mes sigue siendo la de ese mes y la hecha o anulada de un mes no se repite
        $mensual = self::conPlazoMensual()
            && $db->table('LABPLO')->where('DEL3COD', $del)->where('PLO1COD', $plan)->value('PLOCPLZ') === 'M';
        $clave = fn ($d) => substr((string) $d, 0, $mensual ? 7 : 19);
        $wanted = [];
        foreach ($dates as $d) {
            $wanted[$clave($d)] ??= substr((string) $d, 0, 19);
        }
        $kept = [];
        if (! $isNew) {
            $pending = $db->table('LABFEP')->where($where)->whereNotNull('FEPTINI')
                ->where($notGenerated)->where($notAnnulled)->orderBy('FEP1COD')
                ->get(array_merge(['FEP1COD', 'FEPTINI'], $mensual ? ['FEPBDIA'] : []));
            foreach ($pending as $p) {
                $key = $clave($p->FEPTINI);
                if (isset($wanted[$key]) && ! isset($kept[$key])) {
                    $kept[$key] = (int) $p->FEP1COD;
                    // Sin día fijado sigue el calendario nuevo (día y hora); con él, se queda en su día
                    if ($mensual && ($p->FEPBDIA ?? null) !== 'T' && substr((string) $p->FEPTINI, 0, 19) !== $wanted[$key]) {
                        $db->table('LABFEP')->where($where)->where('FEP1COD', (int) $p->FEP1COD)->update(['FEPTINI' => $wanted[$key]]);
                    }
                }
            }
            // Además salen de su recogida, que se elimina si se queda vacía (24-12-2026)
            self::annulLeavingCollection(fn ($q) => $q->where($where)->where($notGenerated)->where($notAnnulled)
                ->when($kept, fn ($w) => $w->whereNotIn('FEP1COD', array_values($kept))));
        }

        // Fechas ya generadas o anuladas en ese mismo momento: no se repiten
        $marked = $db->table('LABFEP')->where($where)->whereNotNull('FEPTINI')
            ->where(fn ($q) => $v3 ? $q->where('FEPBCOM', 'T')->orWhere('FEPCEST', 'N') : $q->where('FEPBCOM', 'T'))
            ->pluck('FEPTINI')->map($clave)->flip()->all();

        foreach ($dates as $date) {
            $key = $clave($date);
            if (isset($marked[$key]) || isset($kept[$key])) {
                continue;
            }
            do {
                $code = VeolabCodes::next('LABFEP', '', $del);
            } while ($db->table('LABFEP')->where($where)->where('FEP1COD', $code)->exists());

            $db->table('LABFEP')->insert($where + ['FEP1COD' => $code, 'FEPTINI' => substr((string) $date, 0, 19)]);
            $kept[$key] = $code;
        }
    }

    /**
     * Anula (FEPTINI = NULL) las fechas de LABFEP que cumplen $filter (recibe la consulta sobre
     * LABFEP) y, en Veolab 3, las saca de su recogida; la recogida que con ello se queda sin fechas
     * ni operaciones se elimina. Como LAB_AnularFechasSacandoDeRecogida y
     * LAB_EliminarRecogidasVacias del escritorio (24-12-2026). Dentro de la transacción de quien llama.
     */
    public static function annulLeavingCollection(callable $filter): void
    {
        $db = DB::connection('dynamic');
        $v3 = VeolabVersion::isV3();
        // Las recogidas afectadas se leen antes de vaciar las columnas
        $collections = [];
        if ($v3) {
            $query = $db->table('LABFEP');
            $filter($query);
            $collections = $query->where('RCG2COD', '>', 0)->distinct()->get(['RCG2DEL', 'RCG2SER', 'RCG2COD']);
        }
        $query = $db->table('LABFEP');
        $filter($query);
        $query->update(['FEPTINI' => null] + ($v3 ? ['RCG2DEL' => null, 'RCG2SER' => null, 'RCG2COD' => null] : []));
        foreach ($collections as $c) {
            VeolabCollections::deleteIfEmpty((string) $c->RCG2DEL, (string) ($c->RCG2SER ?? ''), (int) $c->RCG2COD);
        }
    }

    /**
     * Fechas activas en un periodo, para la agenda o la ruta de un recolector
     * (el propio de la fecha o, si no tiene, el de la planificación). Filtros:
     * desde, hasta ('Y-m-d'), recolector_delegacion, recolector_codigo,
     * sin_recolector (true: solo las que no tienen ni en la fecha ni en la planificación),
     * estado (pendiente | generada | anulada), recogida (T = solo en
     * recogida, F = solo sueltas), plazo (dia = las que tienen día; mes =
     * las de plazo mensual sin día fijado; mensual = todas las de plazo
     * mensual, con día fijado o sin él). Orden: orden en la ruta, hora.
     * Con desde/hasta, las de plazo mensual sin día fijado entran si su mes
     * toca el periodo (PLN_SQLEntreFechas del escritorio); para la ruta o la
     * agenda de un día, plazo = dia las deja fuera.
     */
    public static function listBetween(array $filters, int $limit = 500): array
    {
        $db = DB::connection('dynamic');
        $v3 = VeolabVersion::isV3();
        $query = $db->table('LABFEP as f')
            ->join('LABPLO as p', function ($j) {
                $j->on('p.DEL3COD', '=', 'f.PLO3DEL')->on('p.PLO1COD', '=', 'f.PLO3COD');
            })
            ->whereNotNull('f.FEPTINI');
        // Periodo (como PLN_SQLEntreFechas): las fechas con día, entre los dos días; las de plazo
        // mensual sin día fijado, si su mes toca el periodo (se pueden hacer cualquier día del mes)
        $desde = ! empty($filters['desde']) ? substr((string) $filters['desde'], 0, 10) : null;
        $hasta = ! empty($filters['hasta']) ? substr((string) $filters['hasta'], 0, 10) : null;
        if ($desde !== null || $hasta !== null) {
            $entre = function ($q, ?string $desde, ?string $hasta) {
                if ($desde !== null) {
                    $q->where('f.FEPTINI', '>=', $desde.' 00:00:00');
                }
                if ($hasta !== null) {
                    $q->where('f.FEPTINI', '<=', $hasta.' 23:59:59');
                }
            };
            if (self::conPlazoMensual()) {
                $mesDesde = $desde !== null ? substr($desde, 0, 7).'-01' : null;
                $mesHasta = $hasta !== null ? (new \DateTimeImmutable($hasta))->modify('last day of this month')->format('Y-m-d') : null;
                $query->where(fn ($q) => $q->where(fn ($d) => $entre($d, $desde, $hasta))
                    ->orWhere(fn ($m) => self::whereDelMes($m->where(fn ($r) => $entre($r, $mesDesde, $mesHasta)), true)));
            } else {
                $entre($query, $desde, $hasta);
            }
        }
        if (isset($filters['recolector_codigo']) && (int) $filters['recolector_codigo'] > 0) {
            $empDel = (string) ($filters['recolector_delegacion'] ?? '');
            $empCode = (int) $filters['recolector_codigo'];
            $query->where(function ($q) use ($empDel, $empCode, $v3) {
                if ($v3) {
                    $q->where(fn ($w) => $w->where('f.EMP2DEL', $empDel)->where('f.EMP2COD', $empCode))
                        ->orWhere(fn ($w) => $w->where(fn ($n) => $n->whereNull('f.EMP2COD')->orWhere('f.EMP2COD', 0))
                            ->where('p.EMP2DEL', $empDel)->where('p.EMP2COD', $empCode));
                } else {
                    $q->where('p.EMP2DEL', $empDel)->where('p.EMP2COD', $empCode);
                }
            });
        }
        if (! empty($filters['sin_recolector'])) {
            if ($v3) {
                $query->where(fn ($n) => $n->whereNull('f.EMP2COD')->orWhere('f.EMP2COD', 0));
            }
            $query->where(fn ($n) => $n->whereNull('p.EMP2COD')->orWhere('p.EMP2COD', 0));
        }
        switch ($filters['estado'] ?? null) {
            case self::GENERADA:
                $query->where('f.FEPBCOM', 'T');
                break;
            case self::ANULADA:
                $v3 ? $query->where('f.FEPCEST', 'N')->where(fn ($q) => $q->whereNull('f.FEPBCOM')->orWhere('f.FEPBCOM', '<>', 'T'))
                    : $query->whereRaw('1 = 0');
                break;
            case self::PENDIENTE:
                $query->where(fn ($q) => $q->whereNull('f.FEPBCOM')->orWhere('f.FEPBCOM', '<>', 'T'));
                if ($v3) {
                    $query->where(fn ($q) => $q->whereNull('f.FEPCEST')->orWhere('f.FEPCEST', '<>', 'N'));
                }
                break;
        }
        if ($v3 && isset($filters['recogida']) && in_array($filters['recogida'], ['T', 'F'], true)) {
            $filters['recogida'] === 'T'
                ? $query->where('f.RCG2COD', '>', 0)
                : $query->where(fn ($q) => $q->whereNull('f.RCG2COD')->orWhere('f.RCG2COD', 0));
        }
        if (in_array($filters['plazo'] ?? null, ['dia', 'mes'], true)) {
            self::whereDelMes($query, $filters['plazo'] === 'mes');
        } elseif (($filters['plazo'] ?? null) === 'mensual') {
            self::conPlazoMensual() ? $query->where('p.PLOCPLZ', 'M') : $query->whereRaw('1 = 0');
        }
        if ($v3) {
            $query->orderByRaw('CASE WHEN f.FEPNORD IS NULL THEN 1 ELSE 0 END')->orderBy('f.FEPNORD');
        }
        $plazo = self::conPlazoMensual();
        $rows = $query->orderBy('f.FEPTINI')->orderBy('f.PLO3DEL')->orderBy('f.PLO3COD')->limit(max(1, min($limit, 2000)))
            ->get(array_merge(self::columns('f'), ['p.PLOCDES', 'p.PLOCLUR', 'p.CLI2DEL', 'p.CLI2COD',
                'p.EMP2DEL as PLOEMPDEL', 'p.EMP2COD as PLOEMPCOD'], $plazo ? ['p.PLOCPLZ'] : []));

        return $rows->map(function ($r) use ($plazo) {
            $own = (int) ($r->EMP2COD ?? 0) !== 0;

            return [
                'planificacion_delegacion' => (string) $r->PLO3DEL,
                'planificacion_codigo'     => (int) $r->PLO3COD,
                'descripcion'              => $r->PLOCDES,
                'lugar_recogida'           => $r->PLOCLUR,
                'cliente_delegacion'       => $r->CLI2DEL,
                'cliente_codigo'           => $r->CLI2COD,
                // Recolector efectivo: el propio de la fecha o el de la planificación
                'recolector_delegacion'    => $own ? (string) $r->EMP2DEL : ((int) $r->PLOEMPCOD !== 0 ? (string) $r->PLOEMPDEL : null),
                'recolector_codigo'        => $own ? (int) $r->EMP2COD : ((int) $r->PLOEMPCOD !== 0 ? (int) $r->PLOEMPCOD : null),
            ] + ($plazo ? ['plazo' => $r->PLOCPLZ === 'M' ? 'M' : 'D'] : []) + self::toArray($r);
        })->all();
    }

    /** Dentro de la transacción: suceso de modificación de la planificación. */
    private static function audit(string $del, int $plan, string $field, string $value, ?string $actor): void
    {
        VeolabAudit::recordAs($actor, VeolabAudit::MODIFICACION, 'LABPLO', VeolabCodes::format('LABPLO', (string) $plan, $del), $field, $value);
    }

    private static function where(string $del, int $plan, int $date)
    {
        return DB::connection('dynamic')->table('LABFEP')->where('PLO3DEL', $del)->where('PLO3COD', $plan)->where('FEP1COD', $date);
    }
}
