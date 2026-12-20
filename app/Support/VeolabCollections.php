<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

/**
 * Recogidas (LABRCG) de Veolab 3: cada salida a un cliente con sus muestras,
 * que son fechas de planificación (LABFEP.RCG2*) y operaciones no programadas
 * (LABOPE.RCG2* sin PLO2COD/FEP2COD). Réplica de Planificaciones.CrearRecogida,
 * FichaRecogida.Grabar / EliminarSiVacia y Laboratorio.bas (LAB_EstadoRecogida,
 * LAB_SQLNoProgramadasRecogida, LAB_SQLDocumentosRecogidaAPapelera).
 *
 *  - La serie vacía y la nula valen lo mismo en las muestras (RCG2SER).
 *  - Solo entran fechas sin operación y que no estén en otra recogida; las
 *    que entran toman el recolector de la recogida, si lo tiene.
 *  - Cambiar el recolector de la recogida lo cambia en todas sus fechas sin
 *    generar.
 *  - Al quitar una fecha, su operación (si la tiene) deja también la recogida.
 *  - Una operación existente solo entra si es suelta: ni en otra recogida ni
 *    generada desde una fecha planificada (entra con su planificación).
 *  - Al borrarla, sus muestras quedan sueltas y sus documentos van a la
 *    papelera. Una recogida sin muestras se elimina (deleteIfEmpty).
 *
 * Estado deducido de sus muestras: prevista (ninguna hecha ni anulada), en
 * curso, realizada (todas hechas), con incidencias (todas hechas o anuladas,
 * alguna hecha) y anulada (todas anuladas). Una no programada anulada cuenta
 * como anulada y si no, como hecha.
 *
 * Lógica compartida por los controladores v2 y las rutas de Veolab Web: el
 * parámetro $actor (usuario de Veolab que actúa) se anota en la auditoría.
 * Debe llamarse dentro de una transacción.
 */
class VeolabCollections
{
    public const PREVISTA = 'prevista';
    public const EN_CURSO = 'en_curso';
    public const REALIZADA = 'realizada';
    public const CON_INCIDENCIAS = 'con_incidencias';
    public const ANULADA = 'anulada';

    /** Condición de las muestras (LABFEP o LABOPE) que pertenecen a la recogida. */
    public static function whereMember($query, string $del, string $ser, int $cod, string $alias = '')
    {
        $p = $alias === '' ? '' : "{$alias}.";

        return $query->where("{$p}RCG2DEL", $del)
            ->where(fn ($q) => $ser === '' ? $q->where("{$p}RCG2SER", '')->orWhereNull("{$p}RCG2SER") : $q->where("{$p}RCG2SER", $ser))
            ->where("{$p}RCG2COD", $cod);
    }

    /** Condición de las operaciones no programadas (sin fecha planificada de origen). */
    public static function whereUnplanned($query, string $alias = '')
    {
        $p = $alias === '' ? '' : "{$alias}.";

        return $query->where(fn ($q) => $q->whereNull("{$p}PLO2COD")->orWhere("{$p}PLO2COD", 0)
            ->orWhereNull("{$p}FEP2COD")->orWhere("{$p}FEP2COD", 0));
    }

    public static function find(string $del, string $ser, int $cod, bool $lock = false): ?object
    {
        $query = DB::connection('dynamic')->table('LABRCG')->where('DEL3COD', $del)->where('RCG1SER', $ser)->where('RCG1COD', $cod);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public static function require(string $del, string $ser, int $cod, bool $lock = true): object
    {
        $row = self::find($del, $ser, $cod, $lock);
        if (! $row) {
            throw new BusinessRuleException('La recogida no existe');
        }

        return $row;
    }

    /**
     * Crea una recogida con las fechas indicadas (Planificaciones.CrearRecogida):
     * todas del mismo cliente; sin cliente, fecha o recolector indicados se
     * toman de las fechas (el recolector, solo si es el mismo en todas).
     *
     * @param  array  $data  delegacion, serie, fecha, cliente_delegacion, cliente_codigo,
     *                       empleado_recolector_delegacion, empleado_recolector_codigo, observaciones, orden
     * @param  array  $dates  [[planificacion_delegacion, planificacion_codigo, fecha], ...]
     * @param  array  $operations  [[delegacion, serie, codigo], ...] no programadas
     * @return array [delegacion, serie, codigo]
     */
    public static function create(array $data, array $dates = [], array $operations = [], ?string $actor = null): array
    {
        VeolabVersion::require(VeolabVersion::V3, 'Las recogidas');
        $db = DB::connection('dynamic');
        $del = (string) ($data['delegacion'] ?? '');
        $ser = (string) ($data['serie'] ?? '');

        // Lo que se propone a partir de las fechas
        $proposal = self::proposalFromDates($dates);
        $client = array_key_exists('cliente_codigo', $data)
            ? [(string) ($data['cliente_delegacion'] ?? ''), (string) ($data['cliente_codigo'] ?? '')]
            : $proposal['cliente'];
        if ($proposal['cliente'] && $client && $client !== $proposal['cliente']) {
            throw new BusinessRuleException('Las fechas son de otro cliente que el de la recogida');
        }
        $employee = array_key_exists('empleado_recolector_codigo', $data)
            ? [(string) ($data['empleado_recolector_delegacion'] ?? ''), (int) ($data['empleado_recolector_codigo'] ?? 0)]
            : ($proposal['recolector'] ?? ['', 0]);
        if ($employee[1] > 0 && ! $db->table('GRHEMP')->where('DEL3COD', $employee[0])->where('EMP1COD', $employee[1])->exists()) {
            throw new BusinessRuleException('El empleado recolector no existe');
        }
        $day = ! empty($data['fecha']) ? substr((string) $data['fecha'], 0, 10) : ($proposal['fecha'] ?? substr((string) $db->selectOne('SELECT NOW() AS n')->n, 0, 10));

        $cod = isset($data['codigo']) && (int) $data['codigo'] > 0 ? (int) $data['codigo'] : null;
        if ($cod !== null && self::find($del, $ser, $cod)) {
            throw new BusinessRuleException('El código ya está en uso');
        }
        if ($cod === null) {
            do {
                $cod = VeolabCodes::next('LABRCG', $ser, $del);
            } while (self::find($del, $ser, $cod));
        }

        $db->table('LABRCG')->insert([
            'DEL3COD' => $del, 'RCG1SER' => $ser, 'RCG1COD' => $cod,
            'RCGDFEC' => $day.' 00:00:00',
            'CLI2DEL' => $client ? $client[0] : null, 'CLI2COD' => $client ? $client[1] : null,
            'EMP2DEL' => $employee[1] > 0 ? $employee[0] : null, 'EMP2COD' => $employee[1] > 0 ? $employee[1] : null,
            'RCGNORD' => isset($data['orden']) ? (int) $data['orden'] : null,
            'RCGCOBS' => isset($data['observaciones']) ? (string) $data['observaciones'] : null,
        ]);
        VeolabAudit::recordAs($actor, VeolabAudit::INSERCION, 'LABRCG', VeolabCodes::format('LABRCG', (string) $cod, $del, $ser));

        if ($dates) {
            self::addDates($del, $ser, $cod, $dates, $actor, false);
        }
        if ($operations) {
            self::addOperations($del, $ser, $cod, $operations, $actor, false);
        }

        return [$del, $ser, $cod];
    }

    /** Cliente, día y recolector comunes de unas fechas (null si no hay fechas). */
    private static function proposalFromDates(array $dates): array
    {
        $out = ['cliente' => null, 'fecha' => null, 'recolector' => null];
        $employees = [];
        foreach ($dates as $i => [$pDel, $pCod, $fCod]) {
            $row = DB::connection('dynamic')->table('LABFEP as f')
                ->join('LABPLO as p', fn ($j) => $j->on('p.DEL3COD', '=', 'f.PLO3DEL')->on('p.PLO1COD', '=', 'f.PLO3COD'))
                ->where('f.PLO3DEL', (string) $pDel)->where('f.PLO3COD', (int) $pCod)->where('f.FEP1COD', (int) $fCod)
                ->first(['f.FEPTINI', 'f.EMP2DEL', 'f.EMP2COD', 'p.CLI2DEL', 'p.CLI2COD', 'p.EMP2DEL as PDEL', 'p.EMP2COD as PCOD']);
            if (! $row) {
                continue;
            }
            $client = [(string) $row->CLI2DEL, (string) $row->CLI2COD];
            if ($out['cliente'] === null) {
                $out['cliente'] = $client;
                $out['fecha'] = $row->FEPTINI ? substr((string) $row->FEPTINI, 0, 10) : null;
            } elseif ($out['cliente'] !== $client) {
                throw new BusinessRuleException('Las fechas de una recogida tienen que ser del mismo cliente');
            }
            $employees[] = (int) $row->EMP2COD !== 0 ? [(string) $row->EMP2DEL, (int) $row->EMP2COD]
                : ((int) $row->PCOD !== 0 ? [(string) $row->PDEL, (int) $row->PCOD] : ['', 0]);
        }
        $unique = array_unique(array_map(fn ($e) => $e[0]."\x1B".$e[1], $employees));
        if (count($unique) === 1 && $employees[0][1] > 0) {
            $out['recolector'] = $employees[0];
        }

        return $out;
    }

    /**
     * Modifica la recogida: fecha, recolector (pasa a sus fechas sin generar),
     * observaciones, orden en la ruta y los datos de la visita (llegada,
     * salida, firma, latitud, longitud).
     */
    public static function update(string $del, string $ser, int $cod, array $fields, ?string $actor = null): void
    {
        $current = self::require($del, $ser, $cod);
        $map = [
            'fecha' => 'RCGDFEC', 'observaciones' => 'RCGCOBS', 'orden' => 'RCGNORD',
            'llegada' => 'RCGTLLE', 'salida' => 'RCGTSAL', 'firma' => 'RCGCFIR', 'latitud' => 'RCGCLAT', 'longitud' => 'RCGCLNG',
        ];
        // Hora de la firma del cliente (Veolab 3.1)
        if (VeolabEsquema::tieneColumna('LABRCG', 'RCGTFIR')) {
            $map['firmada'] = 'RCGTFIR';
        }
        $update = [];
        foreach ($map as $param => $column) {
            if (array_key_exists($param, $fields)) {
                $value = $fields[$param];
                if ($value !== null && in_array($param, ['llegada', 'salida', 'firmada'], true)) {
                    $value = (new \DateTimeImmutable((string) $value))->format('Y-m-d H:i:s');
                } elseif ($value !== null && $param === 'fecha') {
                    $value = substr((string) $value, 0, 10).' 00:00:00';
                } elseif ($value !== null && $param === 'orden') {
                    $value = (int) $value;
                }
                $update[$column] = $value;
            }
        }
        if ($update) {
            DB::connection('dynamic')->table('LABRCG')->where('DEL3COD', $del)->where('RCG1SER', $ser)->where('RCG1COD', $cod)->update($update);
        }
        if (array_key_exists('empleado_recolector_codigo', $fields)) {
            $empDel = (string) ($fields['empleado_recolector_delegacion'] ?? '');
            $empCode = (int) ($fields['empleado_recolector_codigo'] ?? 0);
            if ($empDel !== (string) $current->EMP2DEL || $empCode !== (int) $current->EMP2COD) {
                self::setCollector($del, $ser, $cod, $empDel, $empCode, null);
            }
        }
        VeolabAudit::recordAs($actor, VeolabAudit::MODIFICACION, 'LABRCG', VeolabCodes::format('LABRCG', (string) $cod, $del, $ser));
    }

    /** Tabla de la firma del cliente como imagen (Veolab 3.1) y tamaño de cada trozo (cabe en un blob de MySQL). */
    public const SIGNATURE_TABLE = 'LABRFI';
    private const SIGNATURE_CHUNK = 60000;

    /** La base de datos guarda la firma del cliente como imagen (LABRFI, Veolab 3.1). */
    public static function signatureAvailable(): bool
    {
        return VeolabEsquema::tieneTabla(self::SIGNATURE_TABLE);
    }

    /**
     * Firma del cliente en la recogida: el PNG tal cual, en trozos de RFINTAM bytes numerados desde
     * 1 (como el logotipo de la delegación en ACCLGO). Null si no tiene o la base no la guarda.
     */
    public static function signature(string $del, string $ser, int $cod): ?string
    {
        if (! self::signatureAvailable()) {
            return null;
        }
        $png = '';
        foreach (DB::connection('dynamic')->table(self::SIGNATURE_TABLE)->where('DEL3COD', $del)->where('RCG3SER', $ser)
            ->where('RCG3COD', $cod)->where('RFI1COD', '>', 0)->orderBy('RFI1COD')->get(['RFINTAM', 'RFILIMA']) as $trozo) {
            $png .= substr((string) $trozo->RFILIMA, 0, (int) $trozo->RFINTAM ?: null);
        }

        return str_starts_with($png, "\x89PNG") ? $png : null;
    }

    /** La recogida tiene firma como imagen (sin leerla). */
    public static function hasSignature(string $del, string $ser, int $cod): bool
    {
        return self::signatureAvailable() && DB::connection('dynamic')->table(self::SIGNATURE_TABLE)
            ->where('DEL3COD', $del)->where('RCG3SER', $ser)->where('RCG3COD', $cod)->exists();
    }

    /**
     * Guarda (o, con null, borra) la firma del cliente: un PNG. Con firma, la hora de la firma
     * (RCGTFIR, si la base la tiene) pasa a ser ahora, salvo $conservarHora (quien llama ya ha
     * grabado la hora que trae la petición, p. ej. el campo `firmada` de la web); sin firma, se vacía.
     */
    public static function setSignature(string $del, string $ser, int $cod, ?string $png, ?string $actor = null, bool $conservarHora = false): void
    {
        if (! self::signatureAvailable()) {
            throw new BusinessRuleException('La base de datos no guarda la firma como imagen (hace falta Veolab 3.1)');
        }
        if ($png !== null && ! str_starts_with($png, "\x89PNG\r\n\x1A\n")) {
            throw new BusinessRuleException('La firma tiene que ser una imagen PNG');
        }
        self::require($del, $ser, $cod);
        $db = DB::connection('dynamic');
        $db->transaction(function () use ($db, $del, $ser, $cod, $png, $conservarHora) {
            $db->table(self::SIGNATURE_TABLE)->where('DEL3COD', $del)->where('RCG3SER', $ser)->where('RCG3COD', $cod)->delete();
            foreach ($png === null ? [] : str_split($png, self::SIGNATURE_CHUNK) as $n => $trozo) {
                $db->table(self::SIGNATURE_TABLE)->insert(['DEL3COD' => $del, 'RCG3SER' => $ser, 'RCG3COD' => $cod,
                    'RFI1COD' => $n + 1, 'RFINTAM' => strlen($trozo), 'RFILIMA' => $trozo]);
            }
            // Sin firma dibujada no queda hora de firma (como FichaRecogida al quitarla); con firma
            // nueva, la hora es la de ahora si no viene otra
            if (($png === null || ! $conservarHora) && VeolabEsquema::tieneColumna('LABRCG', 'RCGTFIR')) {
                $db->table('LABRCG')->where('DEL3COD', $del)->where('RCG1SER', $ser)->where('RCG1COD', $cod)
                    ->update(['RCGTFIR' => $png === null ? null : now()->format('Y-m-d H:i:s')]);
            }
        });
        $row = VeolabCodes::format('LABRCG', (string) $cod, $del, $ser);
        // Mismo campo que anota FichaRecogida al cambiar la firma dibujada (rótulo CAM_LABRFI)
        VeolabAudit::recordAs($actor, VeolabAudit::MODIFICACION_CAMPO, 'LABRCG', $row, 'LABRFI',
            $png === null ? '' : 'Imagen', '');
    }

    /** Recolector de la recogida y de todas sus fechas sin generar (0 = sin recolector). */
    public static function setCollector(string $del, string $ser, int $cod, string $empDel, int $empCode, ?string $actor = null): void
    {
        $db = DB::connection('dynamic');
        if ($empCode > 0 && ! $db->table('GRHEMP')->where('DEL3COD', $empDel)->where('EMP1COD', $empCode)->exists()) {
            throw new BusinessRuleException('El empleado recolector no existe');
        }
        $employee = $empCode > 0 ? ['EMP2DEL' => $empDel, 'EMP2COD' => $empCode] : ['EMP2DEL' => null, 'EMP2COD' => null];
        $db->table('LABRCG')->where('DEL3COD', $del)->where('RCG1SER', $ser)->where('RCG1COD', $cod)->update($employee);
        self::whereMember($db->table('LABFEP'), $del, $ser, $cod)
            ->where(fn ($q) => $q->whereNull('FEPBCOM')->orWhere('FEPBCOM', '<>', 'T'))
            ->update($employee);
        if ($actor !== null) {
            VeolabAudit::recordAs($actor, VeolabAudit::MODIFICACION, 'LABRCG', VeolabCodes::format('LABRCG', (string) $cod, $del, $ser), 'LABRCGEMP2COD', (string) $empCode);
        }
    }

    /**
     * Añade fechas de planificación: solo las que no tienen operación ni
     * están en otra recogida, y del cliente de la recogida. Devuelve cuántas
     * han entrado; las demás se informan en la excepción si no entra ninguna.
     *
     * @param  array  $dates  [[planificacion_delegacion, planificacion_codigo, fecha], ...]
     */
    public static function addDates(string $del, string $ser, int $cod, array $dates, ?string $actor = null, bool $audit = true): int
    {
        $collection = self::require($del, $ser, $cod);
        $db = DB::connection('dynamic');
        $set = ['RCG2DEL' => $del, 'RCG2SER' => $ser, 'RCG2COD' => $cod];
        if ((int) $collection->EMP2COD > 0) {
            $set += ['EMP2DEL' => (string) $collection->EMP2DEL, 'EMP2COD' => (int) $collection->EMP2COD];
        }
        $added = 0;
        $rejected = [];
        foreach ($dates as [$pDel, $pCod, $fCod]) {
            $row = $db->table('LABFEP as f')
                ->join('LABPLO as p', fn ($j) => $j->on('p.DEL3COD', '=', 'f.PLO3DEL')->on('p.PLO1COD', '=', 'f.PLO3COD'))
                ->where('f.PLO3DEL', (string) $pDel)->where('f.PLO3COD', (int) $pCod)->where('f.FEP1COD', (int) $fCod)
                ->whereNotNull('f.FEPTINI')
                ->first(['f.FEPBCOM', 'f.RCG2DEL', 'f.RCG2SER', 'f.RCG2COD', 'p.CLI2DEL', 'p.CLI2COD']);
            $label = "{$pCod}/{$fCod}";
            if (! $row) {
                $rejected[] = "{$label}: no existe";
                continue;
            }
            $same = (string) $row->RCG2DEL === $del && (string) ($row->RCG2SER ?? '') === $ser && (int) $row->RCG2COD === $cod;
            if ($same) {
                continue;
            }
            if ((int) $row->RCG2COD > 0) {
                $rejected[] = "{$label}: ya está en otra recogida";
                continue;
            }
            if ($row->FEPBCOM === 'T') {
                $rejected[] = "{$label}: ya tiene operación";
                continue;
            }
            if ((string) $collection->CLI2COD !== '' && $collection->CLI2COD !== null
                && ((string) $row->CLI2DEL !== (string) $collection->CLI2DEL || (string) $row->CLI2COD !== (string) $collection->CLI2COD)) {
                $rejected[] = "{$label}: es de otro cliente";
                continue;
            }
            $added += $db->table('LABFEP')->where('PLO3DEL', (string) $pDel)->where('PLO3COD', (int) $pCod)->where('FEP1COD', (int) $fCod)
                ->where(fn ($q) => $q->whereNull('RCG2COD')->orWhere('RCG2COD', 0))
                ->where(fn ($q) => $q->whereNull('FEPBCOM')->orWhere('FEPBCOM', '<>', 'T'))
                ->update($set);
        }
        if ($rejected && $added === 0) {
            throw new BusinessRuleException('No se ha añadido ninguna fecha ('.implode('; ', $rejected).')');
        }
        if ($audit && $added > 0) {
            VeolabAudit::recordAs($actor, VeolabAudit::MODIFICACION, 'LABRCG', VeolabCodes::format('LABRCG', (string) $cod, $del, $ser));
        }

        return $added;
    }

    /** Quita fechas de la recogida; su operación, si la tienen, también la deja. */
    public static function removeDates(string $del, string $ser, int $cod, array $dates, ?string $actor = null): int
    {
        self::require($del, $ser, $cod);
        $db = DB::connection('dynamic');
        $none = ['RCG2DEL' => null, 'RCG2SER' => null, 'RCG2COD' => null];
        $removed = 0;
        foreach ($dates as [$pDel, $pCod, $fCod]) {
            $removed += self::whereMember($db->table('LABFEP'), $del, $ser, $cod)
                ->where('PLO3DEL', (string) $pDel)->where('PLO3COD', (int) $pCod)->where('FEP1COD', (int) $fCod)->update($none);
            self::whereMember($db->table('LABOPE'), $del, $ser, $cod)
                ->where('PLO2DEL', (string) $pDel)->where('PLO2COD', (int) $pCod)->where('FEP2COD', (int) $fCod)->update($none);
        }
        if ($removed > 0) {
            VeolabAudit::recordAs($actor, VeolabAudit::MODIFICACION, 'LABRCG', VeolabCodes::format('LABRCG', (string) $cod, $del, $ser));
        }

        return $removed;
    }

    /**
     * Liga operaciones existentes como muestras no programadas (solo las
     * sueltas: ni en otra recogida ni generadas desde una fecha planificada).
     *
     * @param  array  $operations  [[delegacion, serie, codigo], ...]
     */
    public static function addOperations(string $del, string $ser, int $cod, array $operations, ?string $actor = null, bool $audit = true): int
    {
        self::require($del, $ser, $cod);
        $db = DB::connection('dynamic');
        $added = 0;
        $rejected = [];
        foreach ($operations as [$oDel, $oSer, $oCod]) {
            $row = $db->table('LABOPE')->where('DEL3COD', (string) $oDel)->where('OPE1SER', (string) $oSer)->where('OPE1COD', (int) $oCod)
                ->first(['RCG2DEL', 'RCG2SER', 'RCG2COD', 'PLO2COD', 'FEP2COD']);
            $label = VeolabCodes::format('LABOPE', (string) $oCod, (string) $oDel, (string) $oSer);
            if (! $row) {
                $rejected[] = "{$label}: no existe";
                continue;
            }
            if ((string) $row->RCG2DEL === $del && (string) ($row->RCG2SER ?? '') === $ser && (int) $row->RCG2COD === $cod) {
                continue;
            }
            if ((int) $row->RCG2COD > 0) {
                $rejected[] = "{$label}: ya está en una recogida";
                continue;
            }
            if ((int) $row->PLO2COD > 0 && (int) $row->FEP2COD > 0) {
                $rejected[] = "{$label}: sale de una fecha planificada (se añade con su planificación)";
                continue;
            }
            $added += $db->table('LABOPE')->where('DEL3COD', (string) $oDel)->where('OPE1SER', (string) $oSer)->where('OPE1COD', (int) $oCod)
                ->where(fn ($q) => $q->whereNull('RCG2COD')->orWhere('RCG2COD', 0))
                ->update(['RCG2DEL' => $del, 'RCG2SER' => $ser, 'RCG2COD' => $cod]);
        }
        if ($rejected && $added === 0) {
            throw new BusinessRuleException('No se ha añadido ninguna operación ('.implode('; ', $rejected).')');
        }
        if ($audit && $added > 0) {
            VeolabAudit::recordAs($actor, VeolabAudit::MODIFICACION, 'LABRCG', VeolabCodes::format('LABRCG', (string) $cod, $del, $ser));
        }

        return $added;
    }

    /** Suelta operaciones no programadas de la recogida. */
    public static function removeOperations(string $del, string $ser, int $cod, array $operations, ?string $actor = null): int
    {
        self::require($del, $ser, $cod);
        $removed = 0;
        foreach ($operations as [$oDel, $oSer, $oCod]) {
            $removed += self::whereMember(DB::connection('dynamic')->table('LABOPE'), $del, $ser, $cod)
                ->where('DEL3COD', (string) $oDel)->where('OPE1SER', (string) $oSer)->where('OPE1COD', (int) $oCod)
                ->update(['RCG2DEL' => null, 'RCG2SER' => null, 'RCG2COD' => null]);
        }
        if ($removed > 0) {
            VeolabAudit::recordAs($actor, VeolabAudit::MODIFICACION, 'LABRCG', VeolabCodes::format('LABRCG', (string) $cod, $del, $ser));
        }

        return $removed;
    }

    /**
     * Operación nueva: la liga a su recogida (FichaOperacion.ActualizarRecogida):
     * la indicada (no programada) o la de la fecha planificada de la que sale.
     */
    public static function linkNewOperation(string $oDel, string $oSer, int $oCod, ?array $collection, ?string $pDel, ?int $pCod, ?int $fCod): void
    {
        if (! VeolabVersion::isV3()) {
            return;
        }
        $db = DB::connection('dynamic');
        if ($collection === null && $pCod && $fCod) {
            $date = $db->table('LABFEP')->where('PLO3DEL', (string) $pDel)->where('PLO3COD', $pCod)->where('FEP1COD', $fCod)
                ->first(['RCG2DEL', 'RCG2SER', 'RCG2COD']);
            if ($date && (int) $date->RCG2COD > 0) {
                $collection = [(string) $date->RCG2DEL, (string) ($date->RCG2SER ?? ''), (int) $date->RCG2COD];
            }
        }
        if ($collection === null) {
            return;
        }
        $db->table('LABOPE')->where('DEL3COD', $oDel)->where('OPE1SER', $oSer)->where('OPE1COD', $oCod)
            ->update(['RCG2DEL' => $collection[0], 'RCG2SER' => $collection[1], 'RCG2COD' => $collection[2]]);
    }

    /**
     * Antes de borrar la fila: sus muestras quedan sueltas y sus documentos van
     * a la papelera (guardando la carpeta de origen).
     */
    public static function releaseMembers(string $del, string $ser, int $cod): void
    {
        $db = DB::connection('dynamic');
        $none = ['RCG2DEL' => null, 'RCG2SER' => null, 'RCG2COD' => null];
        self::whereMember($db->table('LABFEP'), $del, $ser, $cod)->update($none);
        self::whereMember($db->table('LABOPE'), $del, $ser, $cod)->update($none);
        $db->table('DOCFAT')->where('DEL3COD', $del)->where('RCG2SER', $ser)->where('RCG2COD', $cod)
            ->where(fn ($q) => $q->whereNull('DIR2COD')->orWhere('DIR2COD', '<>', 0))
            ->update(VeolabDocuments::trashUpdate($del));
    }

    /** Borra la recogida (sus muestras quedan sueltas y sus documentos, en la papelera). */
    public static function delete(string $del, string $ser, int $cod, ?string $actor = null): void
    {
        self::require($del, $ser, $cod);
        self::releaseMembers($del, $ser, $cod);
        // La firma dibujada del cliente (LABRFI, Veolab 3.1) se va con la recogida, como en Veolab
        if (self::signatureAvailable()) {
            DB::connection('dynamic')->table(self::SIGNATURE_TABLE)->where('DEL3COD', $del)->where('RCG3SER', $ser)->where('RCG3COD', $cod)->delete();
        }
        DB::connection('dynamic')->table('LABRCG')->where('DEL3COD', $del)->where('RCG1SER', $ser)->where('RCG1COD', $cod)->delete();
        VeolabAudit::recordAs($actor, VeolabAudit::BORRADO, 'LABRCG', VeolabCodes::format('LABRCG', (string) $cod, $del, $ser));
    }

    /** Elimina la recogida si se ha quedado sin muestras (FichaRecogida.EliminarSiVacia). Devuelve si la ha eliminado. */
    public static function deleteIfEmpty(string $del, string $ser, int $cod, ?string $actor = null): bool
    {
        $db = DB::connection('dynamic');
        if (! self::find($del, $ser, $cod)) {
            return false;
        }
        if (self::whereMember($db->table('LABFEP'), $del, $ser, $cod)->exists()
            || self::whereMember($db->table('LABOPE'), $del, $ser, $cod)->exists()) {
            return false;
        }
        self::delete($del, $ser, $cod, $actor);

        return true;
    }

    /**
     * Totales y estado de varias recogidas a la vez.
     *
     * @param  array  $keys  [[delegacion, serie, codigo], ...]
     * @return array clave "del\x1Bser\x1Bcod" => [total, hechas, anuladas, estado]
     */
    public static function summaries(array $keys): array
    {
        $out = [];
        if (! $keys) {
            return $out;
        }
        $db = DB::connection('dynamic');
        $byKey = fn ($r) => (string) $r->RCG2DEL."\x1B".(string) ($r->RCG2SER ?? '')."\x1B".(int) $r->RCG2COD;
        $filter = function ($q) use ($keys) {
            foreach ($keys as [$del, $ser, $cod]) {
                $q->orWhere(fn ($w) => self::whereMember($w, (string) $del, (string) $ser, (int) $cod));
            }
        };
        $counts = [];
        foreach ($db->table('LABFEP')->where($filter)->get(['RCG2DEL', 'RCG2SER', 'RCG2COD', 'FEPBCOM', 'FEPCEST']) as $r) {
            $k = $byKey($r);
            $counts[$k] ??= [0, 0, 0];
            $counts[$k][0]++;
            if ($r->FEPBCOM === 'T') {
                $counts[$k][1]++;
            } elseif ($r->FEPCEST === 'N') {
                $counts[$k][2]++;
            }
        }
        foreach (self::whereUnplanned($db->table('LABOPE')->where($filter))->get(['RCG2DEL', 'RCG2SER', 'RCG2COD', 'OPEBANU']) as $r) {
            $k = $byKey($r);
            $counts[$k] ??= [0, 0, 0];
            $counts[$k][0]++;
            $r->OPEBANU === 'T' ? $counts[$k][2]++ : $counts[$k][1]++;
        }
        foreach ($keys as [$del, $ser, $cod]) {
            $k = (string) $del."\x1B".(string) $ser."\x1B".(int) $cod;
            [$t, $h, $n] = $counts[$k] ?? [0, 0, 0];
            $out[$k] = ['total' => $t, 'hechas' => $h, 'anuladas' => $n, 'estado' => self::state($t, $h, $n)];
        }

        return $out;
    }

    /** Estado deducido (LAB_EstadoRecogida); null sin muestras. */
    public static function state(int $total, int $done, int $annulled): ?string
    {
        return match (true) {
            $total === 0 => null,
            $done === $total => self::REALIZADA,
            $done + $annulled === $total && $done > 0 => self::CON_INCIDENCIAS,
            $annulled === $total => self::ANULADA,
            $done + $annulled === 0 => self::PREVISTA,
            default => self::EN_CURSO,
        };
    }

    /**
     * Muestras de una recogida: fechas de planificación (con la descripción de
     * la planificación y la operación generada) y operaciones no programadas.
     */
    public static function members(string $del, string $ser, int $cod): array
    {
        $db = DB::connection('dynamic');
        $dates = self::whereMember($db->table('LABFEP as f'), $del, $ser, $cod, 'f')
            ->join('LABPLO as p', fn ($j) => $j->on('p.DEL3COD', '=', 'f.PLO3DEL')->on('p.PLO1COD', '=', 'f.PLO3COD'))
            ->orderByRaw('CASE WHEN f.FEPNORD IS NULL THEN 1 ELSE 0 END')->orderBy('f.FEPNORD')->orderBy('f.FEPTINI')
            ->get(array_merge(VeolabPlanningDates::columns('f'), ['p.PLOCDES', 'p.PLOCLUR']));
        $generated = [];
        if ($dates->isNotEmpty()) {
            $ops = $db->table('LABOPE')->where(function ($q) use ($dates) {
                foreach ($dates as $d) {
                    $q->orWhere(fn ($w) => $w->where('PLO2DEL', $d->PLO3DEL)->where('PLO2COD', $d->PLO3COD)->where('FEP2COD', $d->FEP1COD));
                }
            })->get(['DEL3COD', 'OPE1SER', 'OPE1COD', 'PLO2DEL', 'PLO2COD', 'FEP2COD', 'OPEBANU']);
            foreach ($ops as $o) {
                $generated[$o->PLO2DEL."\x1B".$o->PLO2COD."\x1B".$o->FEP2COD] = [
                    'delegacion' => (string) $o->DEL3COD, 'serie' => (string) $o->OPE1SER, 'codigo' => (int) $o->OPE1COD,
                    'es_baja' => $o->OPEBANU === 'T' ? 'T' : 'F',
                ];
            }
        }
        $unplanned = self::whereUnplanned(self::whereMember($db->table('LABOPE'), $del, $ser, $cod))
            ->orderBy('OPE1SER')->orderBy('OPE1COD')
            ->get(['DEL3COD', 'OPE1SER', 'OPE1COD', 'OPECDES', 'OPEBANU', 'OPETREC', 'OPECUUI']);

        return [
            'fechas' => $dates->map(fn ($d) => [
                'planificacion_delegacion' => (string) $d->PLO3DEL,
                'planificacion_codigo'     => (int) $d->PLO3COD,
                'descripcion'              => $d->PLOCDES,
                'lugar_recogida'           => $d->PLOCLUR,
                'operacion'                => $generated[$d->PLO3DEL."\x1B".$d->PLO3COD."\x1B".$d->FEP1COD] ?? null,
            ] + VeolabPlanningDates::toArray($d))->all(),
            'operaciones' => $unplanned->map(fn ($o) => [
                'delegacion'     => (string) $o->DEL3COD,
                'serie'          => (string) $o->OPE1SER,
                'codigo'         => (int) $o->OPE1COD,
                'descripcion'    => $o->OPECDES,
                'fecha_recogida' => $o->OPETREC,
                'es_baja'        => $o->OPEBANU === 'T' ? 'T' : 'F',
                'uuid'           => $o->OPECUUI,
            ])->all(),
        ];
    }
}
