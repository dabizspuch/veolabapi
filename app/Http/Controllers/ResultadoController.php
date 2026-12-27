<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\ServerError;
use App\Support\VeolabAudit;
use App\Support\VeolabAuthorizations;
use App\Support\VeolabCodes;
use App\Support\VeolabControlCharts;
use App\Support\VeolabFormat;
use App\Support\VeolabFirmas;
use App\Support\VeolabFormulas;
use App\Support\VeolabLicense;
use App\Support\VeolabResults;
use App\Support\VeolabStock;
use App\Support\VeolabVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Resultados de las operaciones: técnicas (LABRES) con sus celdas (LABCOR).
 *
 * GET es el listado estándar de LABRES (filtrable, p. ej. por analista o
 * fechas) y cada técnica lleva sus columnas. Las técnicas se añaden con los
 * servicios de la operación, así que no hay POST ni DELETE.
 *
 * PUT graba como FichaResultados.Grabar de Veolab, sobre una operación
 * (?operacion_delegacion=&operacion_serie=&operacion_codigo=, cuerpo con
 * "tecnicas") o sobre una técnica (además ?tecnica_delegacion=&tecnica_codigo=,
 * cuerpo con los campos de la técnica):
 *  - Valores de celdas editables por letra de columna; marcas por rangos y
 *    sustitución por límites (VeolabResults) y marcas manuales.
 *  - Analista de la técnica: el del usuario indicado si no tenía (EstablecerAnalista).
 *  - Fechas de técnica y de operación, estado y dictamen como la ficha
 *    (CONBMAI/CONBMAF/CONCFIN, ConfigurarActualizacion).
 *  - No se graba si algún informe de la operación está validado o tiene la
 *    firma total (InformesSinValidar); con la operación finalizada se borran
 *    las firmas de sus informes, que vuelven a pendientes.
 *  - Formato de columna (COTCFOR) sobre los valores recibidos y fórmulas
 *    (COTCFOM) recalculadas como al editar en la ficha (VeolabFormat,
 *    VeolabFormulas); "recalcular" fuerza las de una técnica.
 *  - Cartas de control (módulo CDC, VeolabControlCharts): no se graba en
 *    una técnica cuya carta está en error (RevisarBloqueosCartas) y los
 *    resultados de control de una operación de control alimentan las cartas
 *    (AcumulaGrabarControl), con sus notificaciones. La "delegación de la
 *    sesión" de Veolab es la del usuario indicado, o la de la operación.
 *  - Veolab 3: analistas sin autorización vigente (LABCON.CONCAUT) y equipos
 *    vencidos o fuera de uso (LABCON.CONCVEN, módulo ALM) en las técnicas
 *    con valores o marcas: aviso en "avisos" o 422 según la configuración.
 */
class ResultadoController extends BaseController
{
    protected string $table = 'LABRES';
    protected array $keys = [
        'operacion_delegacion' => 'OPE3DEL',
        'operacion_serie'      => 'OPE3SER',
        'operacion_codigo'     => 'OPE3COD',
        'tecnica_delegacion'   => 'TEC3DEL',
        'tecnica_codigo'       => 'TEC3COD',
    ];
    protected array $searchFields = ['RESCNOM', 'RESCNOI'];

    /** Medida in situ (copia de LABTEC.TECBCAM al crear la técnica), desde Veolab 3. */
    protected array $since = [
        'en_campo' => VeolabVersion::V3,
    ];

    protected array $foreignKeys = [
        'seccion'  => 'int',
        'analista' => 'int',
        'servicio' => 'string',
    ];

    protected array $mapping = [
        'operacion_delegacion'    => 'OPE3DEL',
        'operacion_serie'         => 'OPE3SER',
        'operacion_codigo'        => 'OPE3COD',
        'tecnica_delegacion'      => 'TEC3DEL',
        'tecnica_codigo'          => 'TEC3COD',
        'nombre'                  => 'RESCNOM',
        'nombre_informes'         => 'RESCNOI',
        'es_cursiva'              => 'RESBCUR',
        'fecha_acreditacion'      => 'RESDACR',
        'parametro'               => 'RESCPAR',
        'abreviatura'             => 'RESCABR',
        'numero_cas'              => 'RESCCAS',
        'precio'                  => 'RESNPRE',
        'descuento'               => 'RESCDTO',
        'unidades'                => 'RESCUNI',
        'leyenda'                 => 'RESCLEY',
        'metodologia'             => 'RESCMET',
        'metodologia_abreviada'   => 'RESCMEA',
        'normativa'               => 'RESCNOR',
        'tiempo_prueba'           => 'RESNTIE',
        'limite_cuantificacion'   => 'RESCLIM',
        'valor_minimo_detectable' => 'RESCMIN',
        'incertidumbre'           => 'RESCINC',
        'instruccion'             => 'RESCINS',
        'es_exportable'           => 'RESBEXP',
        'orden'                   => 'RESNORD',
        'es_agrupada'             => 'RESBAGR',
        'fecha_inicio'            => 'RESTINI',
        'fecha_fin'               => 'RESTFIN',
        'observaciones'           => 'RESCOBS',
        'referencia_igeo'         => 'RESCREF',
        'seccion_delegacion'      => 'SEC2DEL',
        'seccion_codigo'          => 'SEC2COD',
        'analista_delegacion'     => 'EMP2DEL',
        'analista_codigo'         => 'EMP2COD',
        'servicio_delegacion'     => 'SER2DEL',
        'servicio_codigo'         => 'SER2COD',
        // Veolab 3: la técnica se mide en campo (solo lectura: lo pone la operación al crearla)
        'en_campo'                => 'RESBCAM',
    ];

    /** Campos de la técnica que se pueden grabar. */
    private const TECHNIQUE_RULES = [
        'tecnica_delegacion'  => 'nullable|string|max:10',
        'tecnica_codigo'      => 'required|string|max:30',
        'valores'             => 'nullable|array',
        'marcas'              => 'nullable|array',
        'fecha_inicio'        => 'nullable|date',
        'fecha_fin'           => 'nullable|date',
        'analista_delegacion' => 'nullable|string|max:10',
        'analista_codigo'     => 'nullable|integer|min:0',
        'observaciones'       => 'nullable|string|max:255',
        'recalcular'          => 'nullable|string|in:T,F',
    ];

    // ------------------------------------------------------------------
    // Lectura
    // ------------------------------------------------------------------

    /** Cada técnica lleva sus columnas (LABCOR + definición LABCOT). */
    protected function appendRelatedData(array $rows): array
    {
        if (! $rows) {
            return $rows;
        }

        $cells = DB::connection('dynamic')->table('LABCOR')
            ->leftJoin('LABCOT', function ($join) {
                $join->on('LABCOR.TEC3DEL', '=', 'LABCOT.TEC3DEL')
                    ->on('LABCOR.TEC3COD', '=', 'LABCOT.TEC3COD')
                    ->on('LABCOR.COR1COD', '=', 'LABCOT.COT1COD');
            })
            ->where(function ($q) use ($rows) {
                foreach ($rows as $row) {
                    $q->orWhere(fn ($w) => $w->where('LABCOR.OPE3DEL', $row['operacion_delegacion'])
                        ->where('LABCOR.OPE3SER', $row['operacion_serie'])
                        ->where('LABCOR.OPE3COD', $row['operacion_codigo'])
                        ->where('LABCOR.TEC3DEL', $row['tecnica_delegacion'])
                        ->where('LABCOR.TEC3COD', $row['tecnica_codigo']));
                }
            })
            ->orderBy('LABCOR.COR1COD')
            ->get(['LABCOR.*', 'LABCOT.COTCTIP', 'LABCOT.COTCFOR', 'LABCOT.COTCSEL', 'LABCOT.COTCPRE', 'LABCOT.COTCFOM']);

        $grouped = [];
        foreach ($cells as $cell) {
            $grouped[$this->rowKey($cell->OPE3DEL, $cell->OPE3SER, $cell->OPE3COD, $cell->TEC3DEL, $cell->TEC3COD)][] = [
                'columna'               => (int) $cell->COR1COD,
                'letra'                 => VeolabResults::letter((int) $cell->COR1COD),
                'valor'                 => $cell->CORCVAL,
                'titulo'                => $cell->CORCTIT,
                'titulo2'               => $cell->CORCTI2,
                'titulo3'               => $cell->CORCTI3,
                'tipo'                  => $cell->COTCTIP,
                'formato'               => $cell->COTCFOR,
                'seleccionables'        => $cell->COTCSEL,
                'predeterminado'        => $cell->COTCPRE,
                'formula'               => $cell->COTCFOM,
                'es_activa'             => $cell->CORBACT,
                'es_editable'           => $cell->CORBEDI,
                'es_visible_informe'    => $cell->CORBINF,
                'es_visible_resultados' => $cell->CORBRES,
                'es_control_exactitud'  => $cell->CORBCON,
                'es_control_precision'  => $cell->CORBCOP,
                'marca_delegacion'      => (int) $cell->MAR2COD === 0 ? null : (string) $cell->MAR2DEL,
                'marca_codigo'          => (int) $cell->MAR2COD === 0 ? null : (int) $cell->MAR2COD,
            ];
        }

        foreach ($rows as &$row) {
            $row['columnas'] = $grouped[$this->rowKey($row['operacion_delegacion'], $row['operacion_serie'],
                $row['operacion_codigo'], $row['tecnica_delegacion'], $row['tecnica_codigo'])] ?? [];
        }

        return $rows;
    }

    private function rowKey($opDel, $opSer, $opCod, $tecDel, $tecCod): string
    {
        return implode("\x1B", [(string) $opDel, (string) $opSer, (int) $opCod, (string) $tecDel, (string) $tecCod]);
    }

    // ------------------------------------------------------------------
    // Grabación
    // ------------------------------------------------------------------

    public function update(Request $request)
    {
        foreach (['operacion_delegacion', 'operacion_serie', 'operacion_codigo'] as $param) {
            if (! $request->has($param)) {
                return response()->json(['message' => "Falta la clave '{$param}'"], 400);
            }
        }
        $operation = [(string) ($request->query('operacion_delegacion') ?? ''),
            (string) ($request->query('operacion_serie') ?? ''), (int) $request->query('operacion_codigo')];

        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];

        if ($request->has('tecnica_codigo')) {
            // Una técnica: el cuerpo son sus campos (y el usuario).
            $technique = array_diff_key($body, array_flip(['usuario_delegacion', 'usuario_codigo', 'tecnicas']));
            $technique['tecnica_delegacion'] = (string) ($request->query('tecnica_delegacion') ?? '');
            $technique['tecnica_codigo'] = (string) $request->query('tecnica_codigo');
            $body = ['tecnicas' => [$technique]]
                + array_intersect_key($body, array_flip(['usuario_delegacion', 'usuario_codigo']));
        }

        // aplicar() ya deshace su transacción si algo falla (y solo la suya: el muestreo de Veolab
        // Web llama aquí desde dentro de otra).
        try {
            $data = $this->aplicar($operation, $body);
            if ($data === null) {
                return response()->json(['message' => 'Registro no encontrado'], 404);
            }
            unset($data['rejilla']);

            return response()->json(['message' => 'Resultados actualizados correctamente', 'data' => $data]);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $e->errors()], 422);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ServerError::response('v2 update LABRES', $e, 'Error al grabar los resultados');
        }
    }

    /**
     * Valida el cuerpo del PUT y lo aplica a la operación: con $grabar, en una transacción con la
     * operación bloqueada; sin él, solo calcula lo que quedaría (Veolab Web lo usa para enseñar
     * fórmulas, marcas y avisos mientras se teclea). null si la operación no existe; lanza
     * ValidationException o BusinessRuleException como el PUT. $departamentosFirma: las firmas
     * que bloquean con acceso por departamento (null, cualquiera; ver VeolabFirmas).
     */
    public function aplicar(array $operation, array $body, bool $grabar = true, ?array $departamentosFirma = null): ?array
    {
        $rules = [
            'tecnicas'            => 'nullable|array',
            'tecnicas.*'          => 'array',
            'fecha_inicio'        => 'nullable|date',
            'fecha_fin'           => 'nullable|date',
            'dictamen_delegacion' => 'nullable|string|max:10',
            'dictamen_codigo'     => 'nullable|integer|min:0',
            'usuario_delegacion'  => 'nullable|string|max:10',
            'usuario_codigo'      => 'nullable|string|max:15',
        ];
        foreach (self::TECHNIQUE_RULES as $field => $rule) {
            $rules["tecnicas.*.{$field}"] = $rule;
        }
        $validator = Validator::make($body, $rules);
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $db = DB::connection('dynamic');
        $query = $db->table('LABOPE')
            ->where('DEL3COD', $operation[0])->where('OPE1SER', $operation[1])->where('OPE1COD', $operation[2]);
        if (! $grabar) {
            $current = $query->first();

            return $current ? $this->save($operation, $current, $body, false) : null;
        }

        $db->beginTransaction();
        try {
            $current = $query->lockForUpdate()->first();
            if (! $current) {
                $db->rollBack();

                return null;
            }
            $this->assertReportsNotValidated($operation, $departamentosFirma);
            $data = $this->save($operation, $current, $body);
            $db->commit();

            return $data;
        } catch (\Throwable $e) {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Aplica los cambios de la petición y, con $grabar, los graba. Devuelve el estado de la
     * operación y los avisos, y en "rejilla" las técnicas, las celdas y los cambios de LABRES como
     * quedan (con $grabar = false, lo que quedaría: nada se escribe).
     */
    private function save(array $operation, object $current, array $body, bool $grabar = true): array
    {
        [$del, $ser, $cod] = $operation;
        $db = DB::connection('dynamic');
        $now = (string) $db->selectOne('SELECT NOW() AS n')->n;
        $config = $db->table('LABCON')->where('CON1COD', 1)->first(['CONBMAI', 'CONBMAF', 'CONCFIN', 'CONBDSL', 'CONBEFD']);

        $techniques = VeolabResults::techniques($del, $ser, $cod);
        $cells = VeolabResults::cells($del, $ser, $cod);
        $marks = VeolabResults::marks();
        $formulas = new VeolabFormulas($cells, $techniques, $operation, $marks, ($config->CONBEFD ?? '') === 'T');
        $hasFormulas = $formulas->hasFormulas();

        $charts = VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'CDC');
        $sessionDel = isset($body['usuario_codigo']) && (string) $body['usuario_codigo'] !== ''
            ? (string) ($body['usuario_delegacion'] ?? '') : $del;
        if ($charts) {
            $this->assertChartsNotInError($operation, $body, $sessionDel);
        }

        $resChanges = [];       // técnica => [columna LABRES => valor]
        $valueRows = [];        // técnicas con valores modificados
        $analystRows = [];      // técnicas a las que asignar el analista del usuario
        $explicitDates = [];    // técnica => [RESTINI|RESTFIN => true] indicadas en la petición
        $manualMarks = [];      // técnica => [columna => true] con la marca indicada en la petición
        $marksChanged = false;

        foreach ($body['tecnicas'] ?? [] as $input) {
            $tec = VeolabResults::key($input['tecnica_delegacion'] ?? '', (string) $input['tecnica_codigo']);
            $label = trim(($input['tecnica_delegacion'] ?? '').' '.$input['tecnica_codigo']);
            if (! isset($techniques[$tec])) {
                throw new BusinessRuleException("La técnica {$label} no está en la operación");
            }
            if (isset($resChanges[$tec])) {
                throw new BusinessRuleException("La técnica {$label} está repetida");
            }
            $resChanges[$tec] = [];
            $rowValuesChanged = false;

            foreach ($input['valores'] ?? [] as $letter => $value) {
                $cell = &$this->cell($cells, $tec, (string) $letter, $label, true);
                $value = $this->cellValue($value, $cell, $label);
                if ($value === $cell['value']) {
                    unset($cell);
                    continue;
                }

                $cell['value'] = $value;
                $cell['changed'] = true;
                if ($value !== '' && ($cell['type'] !== 'C' || $value === VeolabResults::yesNo()[0])) {
                    $analystRows[$tec] = true;
                }
                // Con CONBDSL no se sustituye por el límite una celda con fórmula modificada a mano.
                $keepLimit = ($config->CONBDSL ?? '') === 'T' && $cell['formula'] !== '';
                if (VeolabResults::applyRangeMark($cell, $marks, $del, $keepLimit, $formulas)) {
                    $marksChanged = true;
                }
                if ($cell['formula'] !== '') {
                    // Modificada a mano: su fórmula ya no se recalcula (salvo "recalcular").
                    $formulas->markManual($tec, $cell['column']);
                }
                $valueRows[$tec] = true;
                $rowValuesChanged = true;
                unset($cell);
            }

            foreach ($input['marcas'] ?? [] as $letter => $mark) {
                $cell = &$this->cell($cells, $tec, (string) $letter, $label, false);
                if ($mark === null) {
                    VeolabResults::applyMark($cell, '', 0, $marks);
                } else {
                    $markDel = (string) (is_array($mark) ? ($mark['delegacion'] ?? '') : '');
                    $markCod = is_array($mark) ? filter_var($mark['codigo'] ?? null, FILTER_VALIDATE_INT) : false;
                    if ($markCod === false || $markCod === 0 || ! isset($marks[VeolabResults::key($markDel, $markCod)])) {
                        throw new BusinessRuleException("La marca de la columna {$letter} de la técnica {$label} no existe");
                    }
                    VeolabResults::applyMark($cell, $markDel, $markCod, $marks);
                }
                $cell['changed'] = true;
                $marksChanged = true;
                $analystRows[$tec] = true;
                $manualMarks[$tec][$cell['column']] = true;
                unset($cell);
            }

            // Fórmulas de la fila (y las de result() de toda la operación), como
            // tras editar una celda en Veolab; "recalcular" fuerza todas.
            $forced = ($input['recalcular'] ?? 'F') === 'T';
            if ($hasFormulas && ($rowValuesChanged || $forced)) {
                $formulas->recalculate($tec, $forced);
            }

            if (array_key_exists('observaciones', $input)) {
                $resChanges[$tec]['RESCOBS'] = (string) ($input['observaciones'] ?? '');
            }
            if (array_key_exists('analista_codigo', $input) || array_key_exists('analista_delegacion', $input)) {
                $empCod = (int) ($input['analista_codigo'] ?? 0);
                $empDel = $empCod === 0 ? '' : (string) ($input['analista_delegacion'] ?? '');
                if ($empCod !== 0 && ! $db->table('GRHEMP')->where('DEL3COD', $empDel)->where('EMP1COD', $empCod)->exists()) {
                    throw new BusinessRuleException("El analista de la técnica {$label} no existe");
                }
                $resChanges[$tec]['EMP2DEL'] = $empDel;
                $resChanges[$tec]['EMP2COD'] = $empCod;
            }
            foreach (['fecha_inicio' => 'RESTINI', 'fecha_fin' => 'RESTFIN'] as $param => $column) {
                if (array_key_exists($param, $input)) {
                    $resChanges[$tec][$column] = $this->date($input[$param]);
                    $explicitDates[$tec][$column] = true;
                }
            }
        }

        if ($formulas->marksChanged()) {
            $marksChanged = true;
        }

        // Veolab 3 (RecalcularRangosDinamicos): con los valores ya definitivos, los
        // resultados cuyos rangos dependen de otras celdas (letras de columna,
        // result() o incertidumbre con fórmula) se vuelven a evaluar. Solo los
        // editables con valor numérico y sin marca indicada en la petición.
        if ($valueRows) {
            foreach ($cells as $tec => &$columns) {
                foreach ($columns as $column => &$cell) {
                    if (! $cell['editable'] || isset($manualMarks[$tec][$column])
                        || ! VeolabResults::dependsOnOtherCells($cell) || ! VeolabResults::recalculableValue($cell['value'])) {
                        continue;
                    }
                    $before = [$cell['mark'], $cell['value']];
                    VeolabResults::applyRangeMark($cell, $marks, $del, false, $formulas);
                    if ([$cell['mark'], $cell['value']] !== $before) {
                        $cell['changed'] = true;
                        $marksChanged = true;
                    }
                }
                unset($cell);
            }
            unset($columns);
        }

        $this->assignAnalyst($body, $analystRows, $techniques, $resChanges);

        // Fechas, estado y dictamen de la operación (en memoria hasta grabar).
        $op = [
            'start'   => $current->OPEDINI,
            'end'     => $current->OPEDFIN,
            'state'   => (int) $current->OPENEST,
            'verdict' => (int) $current->DIC2COD === 0 ? null : [(string) $current->DIC2DEL, (int) $current->DIC2COD],
        ];
        $verdict = fn () => VeolabResults::verdict($cells);

        if ($marksChanged) {
            VeolabResults::marksChanged($op, $verdict);
        }
        // Veolab 3: técnicas que se miden en campo; no marcan las fechas de la operación (FilaInSitu).
        $inSitu = $this->inSituTechniques($techniques);
        if ($valueRows) {
            $this->markDates($op, $cells, $valueRows, $techniques, $resChanges, $explicitDates, $config, $now, $verdict, $inSitu);
        }

        // Fecha de inicio de técnica indicada: la de la operación es la menor de las técnicas
        // (ObtenerFechaInicioPorTecnicaMenor). La de una técnica in situ es la de la toma, no
        // el inicio del análisis: ni la mueve ni cuenta para la menor.
        if (array_filter(array_diff_key($explicitDates, $inSitu), fn ($dates) => isset($dates['RESTINI']))) {
            $starts = [];
            foreach ($techniques as $tec => $technique) {
                if (isset($inSitu[$tec])) {
                    continue;
                }
                $start = array_key_exists('RESTINI', $resChanges[$tec] ?? []) ? $resChanges[$tec]['RESTINI'] : $technique->RESTINI;
                if ($start !== null) {
                    $starts[] = (string) $start;
                }
            }
            VeolabResults::setStart($op, $starts ? min($starts) : null);
        }

        if (array_key_exists('fecha_inicio', $body)) {
            VeolabResults::setStart($op, $this->date($body['fecha_inicio']));
        }
        if (array_key_exists('fecha_fin', $body)) {
            VeolabResults::setEnd($op, $this->date($body['fecha_fin']), $verdict);
        }
        if (array_key_exists('dictamen_codigo', $body)) {
            VeolabResults::setVerdict($op, $this->verdictFromBody($body), $now);
        }

        // Veolab 3 (RevisarAutorizaciones, ISO 17025 6.2): analistas sin autorización vigente en técnicas acreditadas.
        $authorizationWarnings = $this->checkAuthorizations($current, $techniques, $resChanges,
            array_keys($valueRows + $manualMarks), $op['start'], $inSitu);

        // Veolab 3 (RevisarEquiposVencidos, LABCON.CONCVEN): técnicas que usan equipos vencidos o fuera de uso.
        $equipmentWarnings = $this->checkExpiredEquipment($operation, $current, array_keys($valueRows + $manualMarks), $op['start'], $inSitu);

        // Cartas de control: antes de grabar LABCOR, como Veolab (el promedio
        // de una carta nueva no incluye los valores de esta grabación).
        $chartEvents = [];
        $chartWarnings = [];
        if ($grabar && $charts && $current->OPEBCON === 'T') {
            $chartWarnings = $this->recordControlResults($operation, $cells, $sessionDel, $chartEvents);
        }

        $rejilla = ['tecnicas' => $techniques, 'celdas' => $cells, 'cambios' => $resChanges];
        if (! $grabar) {
            // Solo el cálculo (Veolab Web: la hoja de resultados enseña lo que quedaría al grabar).
            return $this->outcome($op, $cells, $formulas, $authorizationWarnings, $equipmentWarnings, []) + ['rejilla' => $rejilla];
        }

        // Grabación y auditoría.
        $opRow = VeolabCodes::format('LABOPE', (string) $cod, $del, $ser);
        $changed = $this->saveOperation($operation, $current, $op, $opRow, $now);
        $changed = $this->saveTechniques($operation, $techniques, $resChanges, $opRow) || $changed;
        $changed = $this->saveCells($operation, $cells, $opRow) || $changed;

        // Veolab 3: fecha del análisis y analista de los puntos de carta de la operación (LABRES ya grabada).
        if ($charts && $current->OPEBCON === 'T') {
            VeolabControlCharts::refreshPoints($operation);
        }

        if ($changed && $op['end'] !== null) {
            $this->resetReportSignatures($operation);
        }

        // Veolab 3: al finalizar una calibración, verificación o mantenimiento, la próxima fecha de su serie
        if ($changed) {
            VeolabStock::syncOperationMetrology(VeolabStock::operationForMetrology($del, $ser, (int) $cod));
        }

        if ($chartEvents) {
            $user = isset($body['usuario_codigo']) && (string) $body['usuario_codigo'] !== ''
                ? [(string) ($body['usuario_delegacion'] ?? ''), (string) $body['usuario_codigo']] : null;
            VeolabControlCharts::notify($chartEvents, $user);
        }

        return $this->outcome($op, $cells, $formulas, $authorizationWarnings, $equipmentWarnings, $chartWarnings) + ['rejilla' => $rejilla];
    }

    /** Estado de la operación y avisos tras aplicar los cambios (lo que devuelve el PUT). */
    private function outcome(array $op, array $cells, VeolabFormulas $formulas, array $authorizationWarnings,
        array $equipmentWarnings, array $chartWarnings): array
    {
        $warnings = [];
        foreach ($cells as $tec => $columns) {
            foreach ($columns as $cell) {
                if ($cell['changed'] && $cell['warning'] !== '') {
                    [$tecDel, $tecCod] = explode("\x1B", $tec, 2);
                    $warnings[] = ['tecnica_delegacion' => $tecDel, 'tecnica_codigo' => $tecCod,
                        'columna' => $cell['letter'], 'aviso' => $cell['warning']];
                }
            }
        }

        return [
            'estado'              => $op['state'],
            'fecha_inicio'        => $op['start'],
            'fecha_fin'           => $op['end'],
            'dictamen_delegacion' => $op['verdict'][0] ?? null,
            'dictamen_codigo'     => $op['verdict'][1] ?? null,
            'avisos'              => array_merge($warnings, $formulas->warnings(), $authorizationWarnings, $equipmentWarnings, $chartWarnings),
        ];
    }

    /**
     * RevisarAutorizaciones (Veolab 3, LABCON.CONCAUT): técnicas acreditadas
     * (LABTEC.TECDACR) con resultados o marcas en la petición cuyo analista
     * (el que queda tras la grabación) tiene una autorización registrada
     * para la técnica (GRHAUT) que no está vigente en la fecha de inicio de
     * la operación (hoy si no la tiene; en las que se miden en campo, la de la toma). Con «Bloquear» (B) no se graba
     * (422); con «Avisar» (A) se graba y se devuelve un aviso por técnica.
     * Sin autorización registrada no cuenta.
     */
    private function checkAuthorizations(object $current, array $techniques, array $resChanges, array $editedRows, $start, array $inSitu): array
    {
        if (! $editedRows || ! VeolabAuthorizations::available()) {
            return [];
        }
        $db = DB::connection('dynamic');
        $mode = (string) $db->table('LABCON')->where('CON1COD', 1)->value('CONCAUT');
        if ($mode !== VeolabAuthorizations::AVISAR && $mode !== VeolabAuthorizations::BLOQUEAR) {
            return [];
        }

        $start = $current->OPEDINI ?? $start;
        $analysisDate = $start ? substr((string) $start, 0, 10) : date('Y-m-d');
        $sampled = $this->sampledDate($current);
        $warnings = [];
        foreach ($editedRows as $tec) {
            $technique = $techniques[$tec];
            $date = $sampled !== null && isset($inSitu[$tec]) ? $sampled : $analysisDate;
            $empDel = array_key_exists('EMP2COD', $resChanges[$tec] ?? []) ? (string) $resChanges[$tec]['EMP2DEL'] : (string) $technique->EMP2DEL;
            $empCod = array_key_exists('EMP2COD', $resChanges[$tec] ?? []) ? (int) $resChanges[$tec]['EMP2COD'] : (int) $technique->EMP2COD;
            if ($empCod === 0) {
                continue;
            }
            [$tecDel, $tecCod] = explode("\x1B", $tec, 2);
            $accredited = $db->table('LABTEC')->where('DEL3COD', $tecDel)->where('TEC1COD', $tecCod)
                ->whereNotNull('TECDACR')->exists();
            if (! $accredited) {
                continue;
            }
            $authorization = $db->table('GRHAUT')
                ->where('EMP3DEL', $empDel)->where('EMP3COD', $empCod)->where('TEC3DEL', $tecDel)->where('TEC3COD', $tecCod)
                ->first(['AUTCEST', 'AUTDCAD']);
            if (! $authorization || VeolabAuthorizations::isValid($authorization->AUTCEST, $authorization->AUTDCAD, $date)) {
                continue;
            }

            $name = (string) $db->table('GRHEMP')->where('DEL3COD', $empDel)->where('EMP1COD', $empCod)->value('EMPCNOM');
            $situation = VeolabAuthorizations::situationText($authorization->AUTCEST, $authorization->AUTDCAD, $date);
            $text = "El analista {$name} no tiene autorización vigente para la técnica {$tecCod} ({$situation})";
            if ($mode === VeolabAuthorizations::BLOQUEAR) {
                throw new BusinessRuleException($text.': no se pueden grabar sus resultados');
            }
            $warnings[] = ['tecnica_delegacion' => $tecDel, 'tecnica_codigo' => $tecCod, 'columna' => null, 'aviso' => $text];
        }

        return $warnings;
    }

    /**
     * RevisarEquiposVencidos (Veolab 3, LABCON.CONCVEN, módulo ALM): técnicas
     * con valores o marcas en la petición que tienen registrado el uso
     * (ALMMOV tipo U) de un equipo vencido o fuera de uso en la fecha de
     * inicio de la operación (hoy si no la tiene; en las que se miden en
     * campo, la de la toma): estado F o B, o próxima
     * calibración, verificación, mantenimiento o caducidad ya alcanzadas.
     * Con «Bloquear» (vacío, el predeterminado) no se graba (422), como la
     * ficha, que deja esos resultados sin editar; con «Avisar» (A) se graba y
     * se devuelve un aviso por técnica. «No comprobar» (N) no hace nada.
     */
    private function checkExpiredEquipment(array $operation, object $current, array $editedRows, $start, array $inSitu): array
    {
        if (! $editedRows) {
            return [];
        }
        $mode = VeolabStock::expiredEquipmentMode();
        if ($mode === null) {
            return [];
        }

        $start = $current->OPEDINI ?? $start;
        $date = $start ? substr((string) $start, 0, 10) : date('Y-m-d');
        $expired = VeolabStock::expiredEquipment($operation[0], $operation[1], (int) $operation[2], $date,
            $this->sampledDate($current), $inSitu);
        $warnings = [];
        foreach ($editedRows as $tec) {
            if (! isset($expired[$tec])) {
                continue;
            }
            [$tecDel, $tecCod] = explode("\x1B", $tec, 2);
            $text = "La técnica {$tecCod} usa equipos vencidos o fuera de uso en la fecha del análisis: ".implode('; ', $expired[$tec]);
            if ($mode === VeolabStock::VENCIDOS_BLOQUEAR) {
                throw new BusinessRuleException($text.'. No se pueden grabar sus resultados: cambie el equipo en los consumos de la operación o ponga el equipo al día');
            }
            $warnings[] = ['tecnica_delegacion' => $tecDel, 'tecnica_codigo' => $tecCod, 'columna' => null, 'aviso' => $text];
        }

        return $warnings;
    }

    /** Celda de la técnica por letra de columna (editable para cambiar el valor). */
    private function &cell(array &$cells, string $tec, string $letter, string $label, bool $mustBeEditable): array
    {
        if (! preg_match('/^[A-Z]{1,3}$/', $letter)) {
            throw new BusinessRuleException("La columna '{$letter}' no es válida (se indica con su letra: A, B...)");
        }
        $column = VeolabResults::column($letter);
        if (! isset($cells[$tec][$column])) {
            throw new BusinessRuleException("La técnica {$label} no tiene la columna {$letter}");
        }
        if ($mustBeEditable && ! $cells[$tec][$column]['editable']) {
            throw new BusinessRuleException("La columna {$letter} de la técnica {$label} no es editable");
        }

        return $cells[$tec][$column];
    }

    /**
     * Valor de celda como lo guarda Veolab (texto). Los números (JSON, o
     * texto con coma o punto en las columnas numéricas) se escriben con el
     * separador decimal del laboratorio (config veolab.decimal_separator),
     * el mismo para todos sus equipos. Casillas: Sí/No (también T/F o booleano).
     */
    private function cellValue($value, array $cell, string $label): string
    {
        $where = "la columna {$cell['letter']} de la técnica {$label}";
        [$yes, $no] = VeolabResults::yesNo();

        if ($cell['type'] === 'C') {
            if ($value === true || $value === 'T' || $value === $yes) {
                return $yes;
            }
            if ($value === false || $value === null || $value === 'F' || $value === $no || $value === '') {
                return $no;
            }
            throw new BusinessRuleException("El valor de {$where} debe ser T o F");
        }

        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            if (in_array($cell['type'], ['F', 'H'], true)) {
                throw new BusinessRuleException("El valor de {$where} no es válido");
            }

            return $this->formatted(VeolabResults::numberText($value), $cell, $where);
        }
        if (! is_string($value)) {
            throw new BusinessRuleException("El valor de {$where} no es válido");
        }
        $value = mb_substr($value, 0, 255);
        if (trim($value) === '') {
            return $value;
        }

        switch ($cell['type']) {
            case 'N':
                $value = VeolabResults::numberText($value);
                if ($value === null) {
                    throw new BusinessRuleException("El valor de {$where} debe ser numérico");
                }
                break;
            case 'F':
                if (! preg_match('#^\s*(\d{1,2})/(\d{1,2})/(\d{2,4})(\s+\d{1,2}:\d{2}(:\d{2})?)?\s*$#', $value, $m)
                    || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
                    throw new BusinessRuleException("El valor de {$where} debe ser una fecha dd/mm/aaaa");
                }
                break;
            case 'H':
                if (! preg_match('/^\s*([01]?\d|2[0-3]):[0-5]\d(:[0-5]\d)?\s*$/', $value)) {
                    throw new BusinessRuleException("El valor de {$where} debe ser una hora hh:mm");
                }
                break;
        }

        return $this->formatted($value, $cell, $where);
    }

    /**
     * Formato de la columna (COTCFOR) sobre el valor introducido, como al
     * confirmar la edición en la ficha (CAD_FormatoCondicional); en columnas
     * numéricas el resultado debe seguir siendo un número.
     */
    private function formatted(string $value, array $cell, string $where): string
    {
        if ($cell['format'] === '' || $value === '') {
            return $value;
        }
        try {
            $formatted = VeolabFormat::conditional($value, $cell['format']);
        } catch (\InvalidArgumentException) {
            return $value; // formato condicional mal escrito: Veolab deja el valor sin formato
        }
        if ($cell['type'] === 'N' && trim($formatted) !== '' && ! VeolabFormat::isNumeric($formatted)) {
            throw new BusinessRuleException("El valor de {$where} no es numérico con el formato de la columna");
        }

        return mb_substr($formatted, 0, 255);
    }

    private function date($value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    /** Dictamen indicado en la petición (null = sin dictamen). */
    private function verdictFromBody(array $body): ?array
    {
        $cod = (int) ($body['dictamen_codigo'] ?? 0);
        if ($cod === 0) {
            return null;
        }
        $del = (string) ($body['dictamen_delegacion'] ?? '');
        $exists = DB::connection('dynamic')->table('LABDIC')
            ->where('DEL3COD', $del)->where('DIC1COD', $cod)
            ->where(fn ($q) => $q->whereNull('DICBBAJ')->orWhere('DICBBAJ', '<>', 'T'))
            ->exists();
        if (! $exists) {
            throw new BusinessRuleException('El dictamen no existe o está de baja');
        }

        return [$del, $cod];
    }

    /**
     * MarcarFechas con CONBMAI/CONBMAF: la operación se inicia al tener algún
     * valor y se finaliza con todas las celdas editables cubiertas (CONCFIN
     * 'P': solo la primera columna); cada técnica modificada, igual con sus
     * celdas. Las casillas no cuentan (siempre tienen valor).
     *
     * Veolab 3 (medidas in situ, $inSitu): las técnicas que se miden en campo
     * no cuentan para las fechas de la operación, que son las del análisis en
     * el laboratorio. Lleno y vacío se miran solo en las de laboratorio y, si
     * todas las técnicas modificadas son in situ, las fechas de la operación no
     * se tocan. Una operación con solo técnicas in situ sigue como siempre. Las
     * fechas de cada técnica se marcan igual, sea in situ o no.
     */
    private function markDates(array &$op, array $cells, array $valueRows, array $techniques, array &$resChanges,
        array $explicitDates, ?object $config, string $now, callable $verdict, array $inSitu = []): void
    {
        $markStart = ($config->CONBMAI ?? '') === 'T';
        $markEnd = ($config->CONBMAF ?? '') === 'T';
        if (! $markStart && ! $markEnd) {
            return;
        }

        $firstOnly = ($config->CONCFIN ?? '') === 'P';
        $empty = true;
        $full = true;
        $rowEmpty = [];
        $rowFull = [];
        $labCells = 0;          // celdas que cuentan de técnicas de laboratorio (no in situ)
        $labEmpty = true;
        $labFull = true;
        foreach ($cells as $tec => $columns) {
            $rowEmpty[$tec] = true;
            $rowFull[$tec] = true;
            foreach ($columns as $cell) {
                if (! $cell['editable'] || $cell['type'] === 'C') {
                    continue;
                }
                $filled = $cell['value'] !== '';
                $rowEmpty[$tec] = $rowEmpty[$tec] && ! $filled;
                $rowFull[$tec] = $rowFull[$tec] && $filled;
                if (! $firstOnly || $cell['column'] === 1) {
                    $empty = $empty && ! $filled;
                    $full = $full && $filled;
                    if (! isset($inSitu[$tec])) {
                        $labCells++;
                        $labEmpty = $labEmpty && ! $filled;
                        $labFull = $labFull && $filled;
                    }
                }
            }
        }

        // Solo técnicas in situ modificadas (y hay de laboratorio): las fechas de la operación no cambian.
        $keepOperationDates = $labCells > 0 && ! array_diff_key($valueRows, $inSitu);
        if ($labCells > 0) {
            $empty = $labEmpty;
            $full = $labFull;
        }

        $techniqueDate = function (string $tec, string $column) use ($techniques, &$resChanges) {
            return array_key_exists($column, $resChanges[$tec] ?? []) ? $resChanges[$tec][$column] : $techniques[$tec]->$column;
        };

        if ($markStart) {
            if (! $keepOperationDates && $empty && $op['start'] !== null) {
                VeolabResults::setStart($op, null);
            }
            if (! $keepOperationDates && ! $empty && $op['start'] === null) {
                VeolabResults::setStart($op, $now);
            }
            foreach (array_keys($valueRows) as $tec) {
                if (isset($explicitDates[$tec]['RESTINI'])) {
                    continue;
                }
                $start = $techniqueDate($tec, 'RESTINI');
                if ($rowEmpty[$tec] && $start !== null) {
                    $resChanges[$tec]['RESTINI'] = null;
                }
                if (! $rowEmpty[$tec] && $start === null) {
                    $resChanges[$tec]['RESTINI'] = $now;
                }
            }
        }

        if ($markEnd) {
            if (! $keepOperationDates && $full && $op['end'] === null) {
                VeolabResults::setEnd($op, $now, $verdict);
            }
            if (! $keepOperationDates && ! $full && $op['end'] !== null) {
                VeolabResults::setEnd($op, null, $verdict);
            }
            foreach (array_keys($valueRows) as $tec) {
                if (isset($explicitDates[$tec]['RESTFIN'])) {
                    continue;
                }
                $end = $techniqueDate($tec, 'RESTFIN');
                if ($rowFull[$tec] && $end === null) {
                    $resChanges[$tec]['RESTFIN'] = $now;
                }
                if (! $rowFull[$tec] && $end !== null) {
                    $resChanges[$tec]['RESTFIN'] = null;
                }
            }
        }
    }

    /** Día en que se tomó la muestra, o null: con él se comprueba lo que se midió en campo. */
    private function sampledDate(object $current): ?string
    {
        return empty($current->OPETREC) ? null : substr((string) $current->OPETREC, 0, 10);
    }

    /**
     * Veolab 3 (FilaInSitu): técnicas de la operación que se miden en campo
     * (LABTEC.TECBCAM = 'T', como la ficha de resultados), "del\x1Bcod" => true.
     * Vacío en bases anteriores o si no hay ninguna.
     */
    private function inSituTechniques(array $techniques): array
    {
        if (! $techniques || ! VeolabVersion::isV3()) {
            return [];
        }

        $inSitu = [];
        $rows = DB::connection('dynamic')->table('LABTEC')->where('TECBCAM', 'T')->get(['DEL3COD', 'TEC1COD']);
        foreach ($rows as $row) {
            $tec = VeolabResults::key($row->DEL3COD, $row->TEC1COD);
            if (isset($techniques[$tec])) {
                $inSitu[$tec] = true;
            }
        }

        return $inSitu;
    }

    /**
     * EstablecerAnalista: las técnicas con resultados sin analista toman el
     * empleado del usuario de Veolab indicado (ACCUSU.EMP2*), si lo tiene.
     */
    private function assignAnalyst(array $body, array $analystRows, array $techniques, array &$resChanges): void
    {
        $user = (string) ($body['usuario_codigo'] ?? '');
        if (! $analystRows || $user === '') {
            return;
        }

        $employee = DB::connection('dynamic')->table('ACCUSU')
            ->where('DEL3COD', (string) ($body['usuario_delegacion'] ?? ''))->where('USU1COD', $user)
            ->first(['EMP2DEL', 'EMP2COD']);
        if (! $employee) {
            throw new BusinessRuleException('El usuario no existe');
        }
        if ((int) $employee->EMP2COD <= 0) {
            return;
        }

        foreach (array_keys($analystRows) as $tec) {
            if (! array_key_exists('EMP2COD', $resChanges[$tec] ?? []) && (int) $techniques[$tec]->EMP2COD === 0) {
                $resChanges[$tec]['EMP2DEL'] = (string) $employee->EMP2DEL;
                $resChanges[$tec]['EMP2COD'] = (int) $employee->EMP2COD;
            }
        }
    }

    /**
     * RevisarBloqueosCartas: con el módulo CDC, una técnica cuya carta de
     * control (la que ya tiene un resultado de la operación o, si no, la
     * última de la delegación de la sesión) está en error no se puede editar.
     */
    private function assertChartsNotInError(array $operation, array $body, string $sessionDel): void
    {
        foreach ($body['tecnicas'] ?? [] as $input) {
            $tecDel = (string) ($input['tecnica_delegacion'] ?? '');
            $tecCod = (string) ($input['tecnica_codigo'] ?? '');
            if ($tecCod !== '' && VeolabControlCharts::blocked($tecDel, $tecCod, $operation, $sessionDel)) {
                throw new BusinessRuleException("La técnica {$tecCod} tiene el gráfico de control en error: hay que corregirlo antes de grabar sus resultados");
            }
        }
    }

    /**
     * AcumulaGrabarControl: cada valor modificado (no vacío ni N/A) de una
     * columna de control de exactitud o precisión se graba en la carta del
     * tipo de su técnica. Con varias columnas de control del mismo tipo, la
     * carta sigue la primera que tiene valor (PrimeraColumnaControl, Veolab 3);
     * en Veolab 2.4 cada columna sobrescribía el punto de la anterior.
     * Veolab 3: cada columna va a la carta de su número (chartE / chartP), así
     * que "primera" es por tipo y número de carta. Devuelve un aviso por
     * técnica, tipo y número sin carta (el valor no va a ninguna), como el
     * globo de FichaResultados (LAB_AvisarControlSinCarta).
     */
    private function recordControlResults(array $operation, array $cells, string $sessionDel, array &$events): array
    {
        $noChart = [];
        $firstOnly = VeolabVersion::isV3();
        $types = ['controlE' => [VeolabControlCharts::EXACTITUD, 'chartE'], 'controlP' => [VeolabControlCharts::PRECISION, 'chartP']];
        foreach ($cells as $tec => $columns) {
            [$tecDel, $tecCod] = explode("\x1B", $tec, 2);
            ksort($columns);
            $first = [];   // primera columna de control con valor por tipo y número de carta: "controlE#2" => columna
            foreach ($columns as $column => $cell) {
                foreach ($types as $flag => [, $chartKey]) {
                    $slot = $flag.'#'.$cell[$chartKey];
                    if (! isset($first[$slot]) && $cell[$flag] && $cell['type'] !== 'C' && trim($cell['value']) !== '' && trim($cell['value']) !== 'N/A') {
                        $first[$slot] = $column;
                    }
                }
            }
            foreach ($columns as $column => $cell) {
                if (! $cell['changed'] || $cell['value'] === '' || $cell['value'] === 'N/A' || $cell['value'] === $cell['original']) {
                    continue;
                }
                foreach ($types as $flag => [$type, $chartKey]) {
                    if ($cell[$flag] && (! $firstOnly || ($first[$flag.'#'.$cell[$chartKey]] ?? null) === $column)) {
                        $recorded = VeolabControlCharts::record($type, $tecDel, $tecCod, $operation, $cell['value'], $sessionDel, $events, $cell[$chartKey]);
                        $slot = $tec."\x1B".$type."\x1B".$cell[$chartKey];
                        if (! $recorded && $firstOnly && ! isset($noChart[$slot])) {
                            $chart = ($type === VeolabControlCharts::EXACTITUD ? 'exactitud' : 'precisión')
                                .($cell[$chartKey] > 1 ? ', carta '.$cell[$chartKey] : '');
                            $noChart[$slot] = ['tecnica_delegacion' => $tecDel, 'tecnica_codigo' => $tecCod,
                                'columna' => $cell['letter'],
                                'aviso' => "El valor de control no se ha guardado en ninguna carta porque el parámetro no tiene carta de {$chart}"];
                        }
                    }
                }
            }
        }

        return array_values($noChart);
    }

    /**
     * InformesSinValidar: no se graba si algún informe de la operación (no
     * histórico ni sustituido) está validado o, estando pendiente, tiene
     * alguna firma aplicada (con acceso por departamento, la de uno de sus
     * departamentos o la total; VeolabFirmas).
     */
    private function assertReportsNotValidated(array $operation, ?array $departamentosFirma = null): void
    {
        $reports = $this->reports($operation);

        foreach ($reports as $report) {
            if ($report->INFCVAL === 'V') {
                throw new BusinessRuleException('La operación está en un informe validado y sus resultados no pueden modificarse');
            }
            if ($report->INFCVAL !== 'R') {
                if (VeolabFirmas::bloquean((string) $report->DEL3COD, (string) $report->INF1SER, (int) $report->INF1COD, $departamentosFirma)) {
                    throw new BusinessRuleException('La operación está en un informe firmado y sus resultados no pueden modificarse');
                }
            }
        }
    }

    /** Informes (no históricos) de la operación. */
    private function reports(array $operation)
    {
        return DB::connection('dynamic')->table('LABIYO')
            ->join('LABINF', function ($join) {
                $join->on('LABIYO.INF3DEL', '=', 'LABINF.DEL3COD')
                    ->on('LABIYO.INF3SER', '=', 'LABINF.INF1SER')
                    ->on('LABIYO.INF3COD', '=', 'LABINF.INF1COD');
            })
            ->where('LABIYO.OPE3DEL', $operation[0])->where('LABIYO.OPE3SER', $operation[1])->where('LABIYO.OPE3COD', $operation[2])
            ->where(fn ($q) => $q->whereNull('LABIYO.IYOBHIS')->orWhere('LABIYO.IYOBHIS', '<>', 'T'))
            // Veolab 3: un informe sustituido ni bloquea la operación ni pierde sus firmas.
            ->when(VeolabVersion::isV3(), fn ($q) => $q->where(fn ($w) => $w->whereNull('LABINF.INFBSUS')->orWhere('LABINF.INFBSUS', '<>', 'T')))
            ->distinct()
            ->get(['LABINF.DEL3COD', 'LABINF.INF1SER', 'LABINF.INF1COD', 'LABINF.INFCVAL']);
    }

    /**
     * Grabar con la operación finalizada: se borran las firmas de sus informes
     * (p. ej. tras un rechazo) y estos vuelven a pendientes.
     */
    private function resetReportSignatures(array $operation): void
    {
        $db = DB::connection('dynamic');
        foreach ($this->reports($operation) as $report) {
            $row = VeolabCodes::format('LABINF', (string) $report->INF1COD, $report->DEL3COD, $report->INF1SER);

            $db->table('LABFIR')
                ->where('INF3DEL', $report->DEL3COD)->where('INF3SER', $report->INF1SER)->where('INF3COD', $report->INF1COD)
                ->delete();
            VeolabAudit::record(VeolabAudit::BORRADO, 'LABFIR', $row);

            $db->table('LABINF')
                ->where('DEL3COD', $report->DEL3COD)->where('INF1SER', $report->INF1SER)->where('INF1COD', $report->INF1COD)
                ->update(['INFCVAL' => 'P', 'INFDVAL' => null]);
            VeolabAudit::record(VeolabAudit::MODIFICACION, 'LABINF', $row, 'LABINFINFCVAL', 'P');
        }
    }

    /**
     * Fechas, dictamen y estado de la operación. Si el estado avanza, las
     * fechas vacías de recepción y preparación toman la fecha de hoy
     * (LAB_ActualizarFechasEstados; Veolab lo llama con estado 0 y no las rellena).
     */
    private function saveOperation(array $operation, object $current, array $op, string $opRow, string $now): bool
    {
        $db = DB::connection('dynamic');
        $update = [];
        $audit = [];

        foreach (['OPEDINI' => 'start', 'OPEDFIN' => 'end'] as $column => $key) {
            if ((string) $op[$key] !== (string) $current->$column) {
                $update[$column] = $op[$key];
                $audit[] = ['LABOPE'.$column, VeolabAudit::value($op[$key]), VeolabAudit::value($current->$column)];
            }
        }

        $verdict = $op['verdict'] ?? ['', 0];
        if ($verdict[0] !== (string) $current->DIC2DEL || $verdict[1] !== (int) $current->DIC2COD) {
            $update['DIC2DEL'] = $verdict[0];
            $update['DIC2COD'] = $verdict[1];
            $audit[] = ['LABOPEDICCDES', $this->verdictName($verdict), $this->verdictName([(string) $current->DIC2DEL, (int) $current->DIC2COD])];
        }

        if ($op['state'] !== (int) $current->OPENEST) {
            $update['OPENEST'] = $op['state'];
            $audit[] = ['LABOPEOPENEST', (string) $op['state'], (string) $current->OPENEST];
            if ($op['state'] > (int) $current->OPENEST) {
                foreach ([1 => 'OPETREP', 2 => 'OPEDPRE'] as $state => $column) {
                    if ($op['state'] >= $state && $current->$column === null) {
                        $update[$column] = substr($now, 0, 10);
                    }
                }
            }
        }

        // Veolab deja rastro de fila de cada operación grabada.
        VeolabAudit::record(VeolabAudit::MODIFICACION_FILA, 'LABOPE', $opRow);
        if (! $update) {
            return false;
        }

        $db->table('LABOPE')
            ->where('DEL3COD', $operation[0])->where('OPE1SER', $operation[1])->where('OPE1COD', $operation[2])
            ->update($update);
        foreach ($audit as [$field, $new, $old]) {
            VeolabAudit::record(VeolabAudit::MODIFICACION_CAMPO, 'LABOPE', $opRow, $field, $new, $old);
        }

        return true;
    }

    private function verdictName(array $verdict): string
    {
        if ($verdict[1] === 0) {
            return '';
        }

        return (string) DB::connection('dynamic')->table('LABDIC')
            ->where('DEL3COD', $verdict[0])->where('DIC1COD', $verdict[1])->value('DICCDES');
    }

    /** Fechas, analista y observaciones de las técnicas (auditoría con el valor nuevo). */
    private function saveTechniques(array $operation, array $techniques, array $resChanges, string $opRow): bool
    {
        $db = DB::connection('dynamic');
        $changed = false;
        $analystChanged = false;

        foreach ($resChanges as $tec => $changes) {
            $technique = $techniques[$tec];
            $requested = $changes;
            $changes = array_filter($changes, fn ($value, $column) => (string) $value !== (string) $technique->$column,
                ARRAY_FILTER_USE_BOTH);
            // El analista se graba con su delegación aunque esta no cambie
            // (p. ej. EMP2DEL NULL en la técnica y '' en el empleado).
            if (array_key_exists('EMP2COD', $changes) || array_key_exists('EMP2DEL', $changes)) {
                $changes['EMP2DEL'] = $requested['EMP2DEL'];
                $changes['EMP2COD'] = $requested['EMP2COD'];
            }
            if (! $changes) {
                continue;
            }

            $db->table('LABRES')
                ->where('OPE3DEL', $operation[0])->where('OPE3SER', $operation[1])->where('OPE3COD', $operation[2])
                ->where('TEC3DEL', $technique->TEC3DEL)->where('TEC3COD', $technique->TEC3COD)
                ->update($changes);
            $changed = true;

            $row = $opRow.' '.VeolabCodes::format('LABTEC', (string) $technique->TEC3COD, (string) $technique->TEC3DEL);
            foreach (['RESTINI', 'RESTFIN', 'RESCOBS'] as $column) {
                if (array_key_exists($column, $changes)) {
                    VeolabAudit::record(VeolabAudit::MODIFICACION_CAMPO, 'LABRES', $row, 'LABRES'.$column,
                        VeolabAudit::value($changes[$column]));
                }
            }
            if (array_key_exists('EMP2COD', $changes)) {
                VeolabAudit::record(VeolabAudit::MODIFICACION_CAMPO, 'LABRES', $row, 'LABRESEMP2COD',
                    $changes['EMP2DEL'].' '.$changes['EMP2COD']);
                $analystChanged = true;
            }
        }

        if ($analystChanged) {
            $this->syncOperationAnalysts($operation);
        }

        return $changed;
    }

    /**
     * Analistas de la operación (LABOYE) rehechos con los de sus técnicas
     * (FichaResultados.SincronizarAnalistasOperaciones): de ellos dependen el
     * filtro por analista y el acceso restringido a las operaciones propias.
     */
    private function syncOperationAnalysts(array $operation): void
    {
        $db = DB::connection('dynamic');
        $key = ['OPE3DEL' => $operation[0], 'OPE3SER' => $operation[1], 'OPE3COD' => $operation[2]];

        $analysts = [];
        foreach ($db->table('LABRES')->where($key)->where('EMP2COD', '<>', 0)->get(['EMP2DEL', 'EMP2COD']) as $r) {
            $analysts[(string) $r->EMP2DEL."\x1B".(int) $r->EMP2COD] = [(string) $r->EMP2DEL, (int) $r->EMP2COD];
        }

        $db->table('LABOYE')->where($key)->delete();
        foreach ($analysts as [$empDel, $empCod]) {
            $db->table('LABOYE')->insert($key + ['EMP3DEL' => $empDel, 'EMP3COD' => $empCod]);
        }
    }

    /** Valor y marca de las celdas modificadas (auditoría con el título de la columna). */
    private function saveCells(array $operation, array $cells, string $opRow): bool
    {
        $db = DB::connection('dynamic');
        $changed = false;

        foreach ($cells as $tec => $columns) {
            [$tecDel, $tecCod] = explode("\x1B", $tec, 2);
            $row = $opRow.' '.VeolabCodes::format('LABTEC', $tecCod, $tecDel);

            foreach ($columns as $cell) {
                if (! $cell['changed'] || ($cell['value'] === $cell['original'] && $cell['mark'] === $cell['markBefore'])) {
                    continue;
                }

                $db->table('LABCOR')
                    ->where('OPE3DEL', $operation[0])->where('OPE3SER', $operation[1])->where('OPE3COD', $operation[2])
                    ->where('TEC3DEL', $tecDel)->where('TEC3COD', $tecCod)->where('COR1COD', $cell['column'])
                    ->update(['CORCVAL' => mb_substr($cell['value'], 0, 255), 'MAR2DEL' => $cell['mark'][0], 'MAR2COD' => $cell['mark'][1]]);
                $changed = true;

                VeolabAudit::record(VeolabAudit::MODIFICACION_CAMPO, 'LABRES', $row.' '.$cell['column'],
                    trim($cell['title']) !== '' ? $cell['title'] : 'LABCORCORCVAL', $cell['value'], $cell['original']);
            }
        }

        return $changed;
    }
}
