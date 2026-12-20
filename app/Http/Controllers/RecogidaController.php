<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Concerns\ChecksVeolabReferences;
use App\Support\ServerError;
use App\Support\VeolabCollections;
use App\Support\VeolabPlanningDates;
use App\Support\VeolabVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Recogidas (LABRCG, desde Veolab 3): cada salida a un cliente con sus
 * muestras, que son fechas de planificación y operaciones no programadas.
 * Réplica de la vista Recogidas del planificador y de FichaRecogida; la
 * lógica está en App\Support\VeolabCollections (compartida con Veolab Web).
 *
 *  - Alta (POST) con 'fechas' [{planificacion_delegacion, planificacion_codigo,
 *    fecha}] y 'operaciones' [{delegacion, serie, codigo}]: sin cliente, día o
 *    recolector se toman de las fechas (el recolector, si es el mismo en todas).
 *  - Cambiar el recolector lo cambia en todas sus fechas sin generar.
 *  - Borrar: sus muestras quedan sueltas y sus documentos van a la papelera.
 *  - Quitar la última muestra elimina la recogida (como la ficha al cerrarse).
 *  - Cada fila lleva estado (prevista, en_curso, realizada, con_incidencias,
 *    anulada; null sin muestras) y totales; con la clave completa o
 *    ?con_muestras=T, también sus muestras.
 *  - GET /recogidas/ruta: la ruta del día de un recolector.
 */
class RecogidaController extends BaseController
{
    use ChecksVeolabReferences;

    protected string $table = 'LABRCG';
    protected ?string $sinceVersion = VeolabVersion::V3;
    protected array $keys = [
        'delegacion' => 'DEL3COD',
        'serie'      => 'RCG1SER',
        'codigo'     => 'RCG1COD',
    ];
    protected array $searchFields = ['RCGCOBS', 'RCGCFIR'];

    protected bool $generatesCode = true;
    protected ?string $seriesKey = 'serie';

    protected array $foreignKeys = [
        'cliente'             => 'string',
        'empleado_recolector' => 'int',
    ];

    protected array $mapping = [
        'delegacion'                     => 'DEL3COD',
        'serie'                          => 'RCG1SER',
        'codigo'                         => 'RCG1COD',
        'fecha'                          => 'RCGDFEC',
        'cliente_delegacion'             => 'CLI2DEL',
        'cliente_codigo'                 => 'CLI2COD',
        'empleado_recolector_delegacion' => 'EMP2DEL',
        'empleado_recolector_codigo'     => 'EMP2COD',
        'orden'                          => 'RCGNORD',
        'llegada'                        => 'RCGTLLE',
        'salida'                         => 'RCGTSAL',
        'firma'                          => 'RCGCFIR',
        'latitud'                        => 'RCGCLAT',
        'longitud'                       => 'RCGCLNG',
        'observaciones'                  => 'RCGCOBS',
    ];

    protected function rules(): array
    {
        return [
            'delegacion'                     => 'nullable|string|max:10',
            'serie'                          => 'nullable|string|max:10|not_regex:/[+*]/',
            'codigo'                         => 'nullable|integer|min:1',
            'fecha'                          => 'nullable|date',
            'cliente_delegacion'             => 'nullable|string|max:10',
            'cliente_codigo'                 => 'nullable|string|max:15',
            'empleado_recolector_delegacion' => 'nullable|string|max:10',
            'empleado_recolector_codigo'     => 'nullable|integer',
            'orden'                          => 'nullable|integer|min:0',
            'llegada'                        => 'nullable|date',
            'salida'                         => 'nullable|date',
            'firma'                          => 'nullable|string|max:100',
            'latitud'                        => 'nullable|string|max:20',
            'longitud'                       => 'nullable|string|max:20',
            'observaciones'                  => 'nullable|string',
        ];
    }

    /** Reglas de las listas de muestras (alta y acciones). */
    private const MEMBER_RULES = [
        'fechas'                              => 'nullable|array',
        'fechas.*.planificacion_delegacion'   => 'nullable|string|max:10',
        'fechas.*.planificacion_codigo'       => 'required|integer|min:1',
        'fechas.*.fecha'                      => 'required|integer|min:1',
        'operaciones'                         => 'nullable|array',
        'operaciones.*.delegacion'            => 'nullable|string|max:10',
        'operaciones.*.serie'                 => 'nullable|string|max:10',
        'operaciones.*.codigo'                => 'required|integer|min:1',
    ];

    protected function validateRelationships(array $data): void
    {
        $this->checkReferences($data);
    }

    protected function validateAdditionalCriteria(array $data, array $keys = []): array
    {
        if (! empty($data['fecha'])) {
            $data['fecha'] = substr((new \DateTimeImmutable($data['fecha']))->format('Y-m-d'), 0, 10).' 00:00:00';
        }
        foreach (['llegada', 'salida'] as $param) {
            if (! empty($data[$param])) {
                $data[$param] = (new \DateTimeImmutable($data[$param]))->format('Y-m-d H:i:s');
            }
        }
        if ($keys && array_key_exists('cliente_codigo', $data)) {
            $current = VeolabCollections::require((string) $keys['delegacion'], (string) $keys['serie'], (int) $keys['codigo']);
            $changed = (string) ($data['cliente_codigo'] ?? '') !== (string) $current->CLI2COD
                || (string) ($data['cliente_delegacion'] ?? '') !== (string) $current->CLI2DEL;
            if ($changed && VeolabCollections::whereMember(DB::connection('dynamic')->table('LABFEP'),
                (string) $keys['delegacion'], (string) $keys['serie'], (int) $keys['codigo'])->exists()) {
                throw new BusinessRuleException('La recogida tiene fechas de planificación: el cliente es el de ellas');
            }
        }

        return $data;
    }

    /** Recolector cambiado: pasa a todas sus fechas sin generar. */
    protected function updateAdditionalData(array $data, array $keys): array
    {
        if (array_key_exists('empleado_recolector_codigo', $data)) {
            VeolabCollections::setCollector((string) $keys['delegacion'], (string) $keys['serie'], (int) $keys['codigo'],
                (string) ($data['empleado_recolector_delegacion'] ?? ''), (int) ($data['empleado_recolector_codigo'] ?? 0));
        }

        return $data;
    }

    /** Antes del suceso de borrado: muestras sueltas y documentos a la papelera. */
    protected function deleteRelatedRecords(array $keys): void
    {
        VeolabCollections::releaseMembers((string) $keys['delegacion'], (string) ($keys['serie'] ?? ''), (int) $keys['codigo']);
    }

    /** Estado y totales; las muestras con la clave completa o ?con_muestras=T. */
    protected function appendRelatedData(array $rows): array
    {
        $keys = array_map(fn ($r) => [(string) $r['delegacion'], (string) ($r['serie'] ?? ''), (int) $r['codigo']], $rows);
        $summaries = VeolabCollections::summaries($keys);
        $request = request();
        $withMembers = $request->query('con_muestras') === 'T'
            || ($request->has('codigo') && $request->has('delegacion') && $request->has('serie') && count($rows) === 1);

        foreach ($rows as $i => &$row) {
            [$del, $ser, $cod] = $keys[$i];
            $summary = $summaries[$del."\x1B".$ser."\x1B".$cod];
            $row['estado'] = $summary['estado'];
            $row['total_muestras'] = $summary['total'];
            $row['muestras_hechas'] = $summary['hechas'];
            $row['muestras_anuladas'] = $summary['anuladas'];
            if ($withMembers) {
                $row += VeolabCollections::members($del, $ser, $cod);
            }
        }

        return $rows;
    }

    /** Alta con sus muestras (VeolabCollections::create). */
    public function store(Request $request)
    {
        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }
        $body = json_decode($request->getContent(), true) ?? [];
        $validator = Validator::make($body, $this->rules() + self::MEMBER_RULES);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        return $this->transaction('v2 store LABRCG', 'Error al crear la recogida', function () use ($body) {
            $this->validateRelationships($body);
            [$del, $ser, $cod] = VeolabCollections::create($body, $this->datesFrom($body), $this->operationsFrom($body));

            return response()->json([
                'message' => 'Registro creado correctamente',
                'data'    => ['delegacion' => $del, 'serie' => $ser, 'codigo' => $cod],
            ], 201);
        });
    }

    /** POST /recogidas/muestras?delegacion=&serie=&codigo= con {fechas, operaciones}: añade muestras. */
    public function addMembers(Request $request)
    {
        return $this->members($request, true);
    }

    /**
     * DELETE /recogidas/muestras?delegacion=&serie=&codigo= con {fechas,
     * operaciones}: las quita; si no le queda ninguna, la recogida se elimina.
     */
    public function removeMembers(Request $request)
    {
        return $this->members($request, false);
    }

    private function members(Request $request, bool $add)
    {
        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }
        [$del, $ser, $cod] = $this->keyFrom($request);
        $body = json_decode($request->getContent(), true) ?? [];
        $validator = Validator::make($body, self::MEMBER_RULES);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        return $this->transaction('v2 recogidas/muestras', 'Error al cambiar las muestras de la recogida',
            function () use ($del, $ser, $cod, $body, $add) {
                $dates = $this->datesFrom($body);
                $operations = $this->operationsFrom($body);
                if ($add) {
                    $nDates = $dates ? VeolabCollections::addDates($del, $ser, $cod, $dates) : 0;
                    $nOps = $operations ? VeolabCollections::addOperations($del, $ser, $cod, $operations) : 0;

                    return response()->json(['message' => 'Muestras añadidas', 'fechas' => $nDates, 'operaciones' => $nOps]);
                }
                $nDates = $dates ? VeolabCollections::removeDates($del, $ser, $cod, $dates) : 0;
                $nOps = $operations ? VeolabCollections::removeOperations($del, $ser, $cod, $operations) : 0;
                $deleted = VeolabCollections::deleteIfEmpty($del, $ser, $cod);

                return response()->json([
                    'message' => $deleted ? 'La recogida se ha quedado sin muestras y se ha eliminado' : 'Muestras quitadas',
                    'fechas' => $nDates, 'operaciones' => $nOps, 'recogida_eliminada' => $deleted,
                ]);
            });
    }

    /**
     * GET /recogidas/ruta?fecha=Y-m-d&recolector_delegacion=&recolector_codigo=:
     * la ruta del día de un recolector. 'recogidas' en su orden (RCGNORD; sin
     * orden, por cliente), con estado y muestras; 'fechas_sueltas', las fechas
     * de ese día que tiene asignadas fuera de una recogida.
     */
    public function route(Request $request)
    {
        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }
        $validator = Validator::make($request->query(), [
            'fecha'                 => 'required|date',
            'recolector_delegacion' => 'nullable|string|max:10',
            'recolector_codigo'     => 'required|integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }
        $day = (new \DateTimeImmutable((string) $request->query('fecha')))->format('Y-m-d');
        $empDel = (string) ($request->query('recolector_delegacion') ?? '');
        $empCode = (int) $request->query('recolector_codigo');

        try {
            $rows = DB::connection('dynamic')->table('LABRCG as r')
                ->leftJoin('SINCLI as c', fn ($j) => $j->on('c.DEL3COD', '=', 'r.CLI2DEL')->on('c.CLI1COD', '=', 'r.CLI2COD'))
                ->where('r.EMP2DEL', $empDel)->where('r.EMP2COD', $empCode)
                ->where('r.RCGDFEC', '>=', "{$day} 00:00:00")->where('r.RCGDFEC', '<=', "{$day} 23:59:59")
                ->orderByRaw('CASE WHEN r.RCGNORD IS NULL THEN 1 ELSE 0 END')->orderBy('r.RCGNORD')
                ->orderBy('c.CLICNOM')->orderBy('r.RCG1COD')
                ->get(['r.*', 'c.CLICNOM']);

            $collections = [];
            foreach ($rows as $r) {
                $item = [];
                foreach ($this->mapping as $param => $column) {
                    $item[$param] = $r->{$column} ?? null;
                }
                $item['cliente_nombre'] = $r->CLICNOM;
                $collections[] = $item;
            }
            $collections = $this->appendRelatedDataWithMembers($collections);

            return response()->json([
                'data' => [
                    'recogidas'      => $collections,
                    'fechas_sueltas' => VeolabPlanningDates::listBetween([
                        'desde' => $day, 'hasta' => $day, 'recolector_delegacion' => $empDel,
                        // Solo las que tienen día: las de plazo mensual sin día fijado no son del día 1
                        'recolector_codigo' => $empCode, 'recogida' => 'F', 'plazo' => 'dia',
                    ]),
                ],
            ]);
        } catch (\Throwable $e) {
            return ServerError::response('v2 recogidas/ruta', $e, 'Error al leer la ruta');
        }
    }

    /**
     * PUT /recogidas/orden con {recogidas: [{delegacion, serie, codigo}, ...]}:
     * orden en la ruta (RCGNORD = 1, 2, 3...).
     */
    public function order(Request $request)
    {
        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }
        $body = json_decode($request->getContent(), true) ?? [];
        $validator = Validator::make($body, [
            'recogidas'              => 'required|array|min:1',
            'recogidas.*.delegacion' => 'nullable|string|max:10',
            'recogidas.*.serie'      => 'nullable|string|max:10',
            'recogidas.*.codigo'     => 'required|integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        return $this->transaction('v2 recogidas/orden', 'Error al ordenar las recogidas', function () use ($body) {
            foreach (array_values($body['recogidas']) as $i => $c) {
                VeolabCollections::update((string) ($c['delegacion'] ?? ''), (string) ($c['serie'] ?? ''), (int) $c['codigo'], ['orden' => $i + 1]);
            }

            return response()->json(['message' => 'Orden actualizado']);
        });
    }

    private function appendRelatedDataWithMembers(array $rows): array
    {
        $keys = array_map(fn ($r) => [(string) $r['delegacion'], (string) ($r['serie'] ?? ''), (int) $r['codigo']], $rows);
        $summaries = VeolabCollections::summaries($keys);
        foreach ($rows as $i => &$row) {
            [$del, $ser, $cod] = $keys[$i];
            $s = $summaries[$del."\x1B".$ser."\x1B".$cod];
            $row += ['estado' => $s['estado'], 'total_muestras' => $s['total'], 'muestras_hechas' => $s['hechas'],
                'muestras_anuladas' => $s['anuladas']] + VeolabCollections::members($del, $ser, $cod);
        }

        return $rows;
    }

    private function keyFrom(Request $request): array
    {
        if (! $request->has('codigo')) {
            abort(response()->json(['message' => "Falta la clave 'codigo'"], 400));
        }

        return [(string) ($request->query('delegacion') ?? ''), (string) ($request->query('serie') ?? ''), (int) $request->query('codigo')];
    }

    private function datesFrom(array $body): array
    {
        return array_map(fn ($f) => [(string) ($f['planificacion_delegacion'] ?? ''), (int) $f['planificacion_codigo'], (int) $f['fecha']],
            $body['fechas'] ?? []);
    }

    private function operationsFrom(array $body): array
    {
        return array_map(fn ($o) => [(string) ($o['delegacion'] ?? ''), (string) ($o['serie'] ?? ''), (int) $o['codigo']],
            $body['operaciones'] ?? []);
    }

    /** Ejecuta en una transacción: reglas de negocio = 422, lo demás = 500 sin detalle. */
    private function transaction(string $context, string $message, callable $work)
    {
        $db = DB::connection('dynamic');
        try {
            $db->beginTransaction();
            $response = $work();
            $db->commit();

            return $response;
        } catch (BusinessRuleException $e) {
            $db->rollBack();

            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            $db->rollBack();

            return ServerError::response($context, $e, $message);
        }
    }
}
