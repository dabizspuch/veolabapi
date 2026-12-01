<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\ServerError;
use App\Support\VeolabLabels;
use App\Support\VeolabVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Etiquetas genéricas preimpresas y de envase (LABETI, desde Veolab 3): se
 * imprimen en lote antes de saber a qué muestra irán y se ligan a la
 * operación al recibirla. La lógica está en App\Support\VeolabLabels, que
 * comparten las rutas de Veolab Web.
 *
 *  - GET /etiquetas: listado de las filas de LABETI (solo existen las
 *    ligadas o anuladas; las emitidas y libres no tienen fila), con su
 *    estado, código de barras y texto del QR.
 *  - POST /etiquetas/emitir {delegacion, serie, cantidad}: reserva los
 *    números del contador de LABETI y devuelve cada código con su QR.
 *  - GET /etiquetas/estado?lectura= (lo leído, con o sin la dirección web)
 *    o ?delegacion=&serie=&codigo=: estado 0 no emitida, 1 libre, 2 ligada
 *    (con su operación) o 3 anulada.
 *  - PUT /etiquetas/ligar (etiqueta por lectura o clave en la query string)
 *    {operacion_delegacion, operacion_serie, operacion_codigo,
 *    usuario_delegacion, usuario_codigo}: liga una etiqueta libre.
 *  - PUT /etiquetas/anular (etiqueta igual): anula una etiqueta libre.
 *
 * No hay POST, PUT ni DELETE genéricos: las filas solo las crean ligar y
 * anular. En bases anteriores a Veolab 3 todo responde 422.
 */
class EtiquetaController extends BaseController
{
    protected string $table = 'LABETI';
    protected ?string $sinceVersion = VeolabVersion::V3;

    protected array $keys = [
        'delegacion' => 'DEL3COD',
        'serie'      => 'ETI1SER',
        'codigo'     => 'ETI1COD',
    ];
    protected ?string $seriesKey = 'serie';
    protected ?string $inactiveField = 'ETIBANU';
    protected array $searchFields = ['ETICEXT', 'ETICENV'];

    protected array $foreignKeys = [
        'operacion' => 'int',
        'usuario'   => 'string',
    ];

    protected array $mapping = [
        'delegacion'           => 'DEL3COD',
        'serie'                => 'ETI1SER',
        'codigo'               => 'ETI1COD',
        'codigo_externo'       => 'ETICEXT',    // El de la solicitud (SOMCETI) o el de un envase de terceros
        'operacion_delegacion' => 'OPE2DEL',
        'operacion_serie'      => 'OPE2SER',
        'operacion_codigo'     => 'OPE2COD',
        'envase'               => 'ETICENV',    // Envase o fracción
        'fecha_ligado'         => 'ETITASI',
        'usuario_delegacion'   => 'USU2DEL',    // Usuario que la ligó
        'usuario_codigo'       => 'USU2COD',
        'anulada'              => 'ETIBANU',
    ];

    /** Estado (1 libre, 2 ligada, 3 anulada), código de barras y QR de cada fila del listado. */
    protected function appendRelatedData(array $rows): array
    {
        foreach ($rows as &$row) {
            $state = VeolabLabels::rowState([
                'ETIBANU' => $row['anulada'] ?? null,
                'OPE2COD' => $row['operacion_codigo'] ?? 0,
            ]);
            $row['estado'] = $state;
            $row['estado_nombre'] = VeolabLabels::STATE_NAMES[$state];
            $row['codigo_barras'] = VeolabLabels::barcode((string) $row['delegacion'], (string) $row['serie'], (int) $row['codigo']);
            $row['qr'] = VeolabLabels::qrText((string) $row['delegacion'], (string) $row['serie'], (int) $row['codigo']);
        }

        return $rows;
    }

    /** POST /etiquetas/emitir: reserva un lote de números y devuelve sus códigos y QR (201). */
    public function issue(Request $request)
    {
        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }

        $body = json_decode($request->getContent(), true) ?? [];
        $validator = Validator::make($body, [
            'delegacion' => 'nullable|string|max:10',
            'serie'      => 'nullable|string|max:15',
            'cantidad'   => 'required|integer|min:1|max:'.VeolabLabels::MAX_BATCH,
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        try {
            $batch = VeolabLabels::issue((string) ($body['delegacion'] ?? ''), (string) ($body['serie'] ?? ''), (int) $body['cantidad']);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ServerError::response('v2 emitir LABETI', $e, 'Error al emitir las etiquetas');
        }

        return response()->json(['message' => 'Etiquetas emitidas correctamente', 'data' => $batch], 201);
    }

    /** GET /etiquetas/estado: estado de la etiqueta leída o indicada por su clave. */
    public function status(Request $request)
    {
        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }

        $label = $this->labelFromQuery($request);
        if (! is_array($label)) {
            return $label;
        }

        try {
            $status = VeolabLabels::status(...$label);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ServerError::response('v2 estado LABETI', $e, 'Error al consultar la etiqueta');
        }

        return response()->json(['data' => $status, 'meta' => ['version_bd' => VeolabVersion::current()]]);
    }

    /** PUT /etiquetas/ligar: liga una etiqueta libre a una operación (sin cambios si ya lo estaba a esa). */
    public function link(Request $request)
    {
        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }

        $label = $this->labelFromQuery($request);
        if (! is_array($label)) {
            return $label;
        }

        $body = json_decode($request->getContent(), true) ?? [];
        $validator = Validator::make($body, [
            'operacion_delegacion' => 'nullable|string|max:10',
            'operacion_serie'      => 'nullable|string|max:10',
            'operacion_codigo'     => 'required|integer|min:1',
            'usuario_delegacion'   => 'nullable|string|max:10',
            'usuario_codigo'       => 'nullable|string|max:15',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        try {
            [$delegation, $series, $code] = $label;
            $result = VeolabLabels::link($delegation, $series, $code,
                (string) ($body['operacion_delegacion'] ?? ''),
                (string) ($body['operacion_serie'] ?? ''),
                (int) $body['operacion_codigo'],
                (string) ($body['usuario_delegacion'] ?? ''),
                (string) ($body['usuario_codigo'] ?? ''));
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ServerError::response('v2 ligar LABETI', $e, 'Error al ligar la etiqueta');
        }

        return response()->json([
            'message' => $result['ya_ligada'] ? 'La etiqueta ya estaba ligada a esa operación' : 'Etiqueta ligada correctamente',
            'data'    => $result,
        ]);
    }

    /** PUT /etiquetas/anular: anula una etiqueta libre (sin cambios si ya lo estaba). */
    public function cancel(Request $request)
    {
        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }

        $label = $this->labelFromQuery($request);
        if (! is_array($label)) {
            return $label;
        }

        try {
            $result = VeolabLabels::cancel(...$label);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ServerError::response('v2 anular LABETI', $e, 'Error al anular la etiqueta');
        }

        return response()->json([
            'message' => $result['ya_anulada'] ? 'La etiqueta ya estaba anulada' : 'Etiqueta anulada correctamente',
            'data'    => $result,
        ]);
    }

    /**
     * Etiqueta de la query string: ?lectura= (código de barras o QR leído) o
     * la clave ?delegacion=&serie=&codigo=. Devuelve [delegación, serie,
     * número] o la respuesta de error (400 si falta la clave, 422 si la
     * lectura no es de una etiqueta).
     */
    private function labelFromQuery(Request $request)
    {
        $reading = $request->query('lectura');
        if (is_string($reading) && trim($reading) !== '') {
            $parts = VeolabLabels::parseReading($reading);
            if ($parts === null || $parts['tipo'] !== VeolabLabels::BARCODE_TYPE || ! preg_match('/^\d{1,10}$/', $parts['codigo'])) {
                return response()->json(['message' => 'Parámetros de consulta no válidos',
                    'errors' => ['lectura' => ['Lo leído no es una etiqueta de Veolab']]], 422);
            }

            return [$parts['delegacion'], $parts['serie'], (int) $parts['codigo']];
        }

        foreach (array_keys($this->keys) as $param) {
            if (! $request->has($param)) {
                return response()->json(['message' => "Falta la clave '{$param}' (o la lectura)"], 400);
            }
        }
        $code = (string) $request->query('codigo');
        if (! preg_match('/^\d{1,10}$/', $code) || (int) $code <= 0) {
            return response()->json(['message' => 'Parámetros de consulta no válidos',
                'errors' => ['codigo' => ['El número de la etiqueta debe ser un entero positivo']]], 422);
        }

        return [(string) ($request->query('delegacion') ?? ''), (string) ($request->query('serie') ?? ''), (int) $code];
    }
}
