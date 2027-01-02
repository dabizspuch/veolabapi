<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Concerns\ChecksVeolabReferences;
use App\Support\VeolabCodes;
use App\Support\VeolabCollections;
use App\Support\VeolabCustomFields;
use App\Support\VeolabDocuments;
use App\Support\VeolabEsquema;
use App\Support\VeolabLicense;
use App\Support\VeolabOperationServices;
use App\Support\VeolabStock;
use App\Support\VeolabVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Operaciones (LABOPE): datos generales, servicios al crear (LABOYS, LABRES...)
 * y campos autodefinibles (LABOYA, ver VeolabCustomFields).
 *
 * Réplica de FichaOperacion/Operaciones de Veolab:
 *  - Estado y fechas del flujo como la barra de estados: avanzar rellena las
 *    fechas vacías hasta el nuevo estado, retroceder borra las posteriores;
 *    respeta LABCON.CONBBAR (barra bloqueada) y CONBUNO (de uno en uno).
 *  - No se modifica si está en un informe validado o firmado (salvo los
 *    autodefinibles editables estando validada, AUTBVAL).
 *  - Para pasar a recibida (y guardar desde preparada) exige los campos
 *    obligatorios de LABCON.CONCCAO (CamposObligatoriosCubiertos).
 *  - Borrado con las comprobaciones de CON_BorradoFisicoPermitidoOperaciones
 *    y la cascada de Operaciones.frm (con devolución de stock si hay Almacén).
 *  - Generación desde una planificación (POST /planificaciones/generar).
 */
class OperacionController extends BaseController
{
    use ChecksVeolabReferences;

    /** Planificación de la que se genera la operación en curso, o null. */
    private ?array $planningSource = null;

    /** Fecha de planificación de la operación que se va a eliminar (se lee antes de borrarla), o null. */
    private ?object $deletedPlanningDate = null;

    /** Producto, serie y tipo de la operación borrada, para poner al día las fechas de metrología de la serie. */
    private ?object $deletedMetrology = null;

    /** Campos de la operación que se copian de la planificación (GenerarOperacion). */
    private const PLANNING_FIELDS = [
        'informacion' => 'PLOCINF', 'referencia' => 'PLOCREF', 'tipo' => 'PLOCTIP',
        'tipo_analisis' => 'PLONTIA', 'precio' => 'PLONPRE', 'descuento' => 'PLOCDTO',
        'descripcion' => 'PLOCDES', 'observaciones' => 'PLOCOBS', 'recolector' => 'PLOCREC',
        'lugar_recogida' => 'PLOCLUR', 'temperatura' => 'PLOCTEM', 'cantidad' => 'PLOCCAN',
        'unidad' => 'PLOCUNI', 'tipo_desglose' => 'PLOCTID', 'lote_muestra' => 'PLOCLOT',
        'marca' => 'PLOCMAR', 'envase' => 'PLOCENV', 'numero_envases' => 'PLONENV',
        'latitud' => 'PLOCLAT', 'longitud' => 'PLOCLNG', 'direccion_gps' => 'PLOCDIG',
        'tipo_muestreo' => 'PLOCTIM', 'id_red_sinac' => 'PLONRED',
        'codigo_localidad_sinac' => 'PLONLOC', 'direccion_sinac' => 'PLOCDIR',
        // Campos de recolección de Veolab 3 (solo si la base de datos los tiene)
        'fecha_elaboracion' => 'PLODELA', 'fecha_caducidad' => 'PLODCAD', 'cloro_libre' => 'PLOCCLO',
        'ph' => 'PLOCPHS', 'conductividad' => 'PLOCCDT', 'condiciones_recepcion' => 'PLOCCRE',
        'conformidad_recepcion' => 'PLOCCFR',
        'informacion_cliente' => 'PLOCIAC', 'pedido' => 'PLOCPED', 'transporte' => 'PLOCTRA', 'conservacion' => 'PLOCCNS',
        'condiciones_ambientales' => 'PLOCAMB', 'desviaciones_muestreo' => 'PLOCDSV',
    ];

    /** Grupos de claves foráneas que se copian de la planificación (mismas columnas). */
    private const PLANNING_REFERENCES = ['tipo_operacion', 'matriz', 'equipamiento', 'cliente', 'contrato',
        'presupuesto', 'empleado_recolector', 'lote', 'tarifa', 'proveedor', 'producto'];

    protected string $table = 'LABOPE';
    protected array $keys = [
        'delegacion' => 'DEL3COD',
        'serie'      => 'OPE1SER',
        'codigo'     => 'OPE1COD',
    ];
    protected ?string $inactiveField = 'OPEBANU';
    protected array $searchFields = ['OPECDES', 'OPECREF'];

    /** Campos fijos de la pestaña Recolección añadidos en Veolab 3. */
    protected array $since = [
        'entorno_igeo'          => '3.2',
        'fecha_elaboracion'     => VeolabVersion::V3,
        'fecha_caducidad'       => VeolabVersion::V3,
        'cloro_libre'           => VeolabVersion::V3,
        'ph'                    => VeolabVersion::V3,
        'conductividad'         => VeolabVersion::V3,
        'condiciones_recepcion' => VeolabVersion::V3,
        'conformidad_recepcion' => VeolabVersion::V3,
        'informacion_cliente'   => VeolabVersion::V3,
        'pedido'                => VeolabVersion::V3,
        'transporte'            => VeolabVersion::V3,
        'conservacion'          => VeolabVersion::V3,
        // Recogida (muestras no programadas y trazabilidad) e identificador de la toma en Veolab Web
        'recogida_delegacion'   => VeolabVersion::V3,
        'recogida_serie'        => VeolabVersion::V3,
        'recogida_codigo'       => VeolabVersion::V3,
        'uuid'                  => VeolabVersion::V3,
    ];

    /**
     * Condiciones ambientales y desviaciones del muestreo (Veolab 3.2). Se mira la columna y no la
     * versión: sin ella no se devuelven ni filtran, y escribirlas responde 422 (como los de $since).
     */
    protected function prepareForDatabase()
    {
        if ($unavailable = parent::prepareForDatabase()) {
            return $unavailable;
        }
        foreach (['condiciones_ambientales', 'desviaciones_muestreo'] as $param) {
            if (isset($this->mapping[$param]) && ! VeolabEsquema::tieneColumna('LABOPE', $this->mapping[$param])) {
                unset($this->mapping[$param]);
                $this->unsupported[$param] = '3.2';
            }
        }

        return null;
    }

    protected bool $generatesCode = true;
    protected string $codeKey = 'codigo';
    protected ?string $delegationKey = 'delegacion';
    protected ?string $seriesKey = 'serie';

    /** Estado => fecha que lo marca (barra de estados de la ficha). */
    private const STATE_DATES = [
        0 => 'fecha_registro',
        1 => 'fecha_recepcion',
        2 => 'fecha_preparada',
        3 => 'fecha_inicio',
        4 => 'fecha_fin',
        5 => 'fecha_validacion',
        6 => 'fecha_envio',
        7 => 'fecha_archivo',
    ];

    protected array $foreignKeys = [
        'tipo_operacion'      => 'int',
        'matriz'              => 'int',
        'equipamiento'        => 'string',
        'cliente'             => 'string',
        'punto_muestreo'      => 'int',
        'contrato'            => 'int',
        'presupuesto'         => 'int',
        'empleado_recolector' => 'int',
        'lote'                => 'string',
        'lote_relacionado'    => 'string',
        'factura'             => 'int',
        'planificacion'       => 'int',
        'planificacion_fecha' => 'int',
        'dictamen'            => 'int',
        'tarifa'              => 'int',
        'proveedor'           => 'string',
        'producto'            => 'string',
        'producto_serie_lote' => 'string',
        'tecnica'             => 'string',
        'operacion_control'   => 'int',
    ];

    protected array $mapping = [
        'delegacion'                     => 'DEL3COD',
        'serie'                          => 'OPE1SER',
        'codigo'                         => 'OPE1COD',
        'informacion'                    => 'OPECINF',
        'tanda'                          => 'OPENTAN',
        'estado'                         => 'OPENEST',
        'fecha_registro'                 => 'OPEDREG',
        'fecha_recogida'                 => 'OPETREC',
        'fecha_recepcion'                => 'OPETREP',
        'fecha_preparada'                => 'OPEDPRE',
        'fecha_inicio'                   => 'OPEDINI',
        'fecha_fin'                      => 'OPEDFIN',
        'fecha_validacion'               => 'OPEDVAL',
        'fecha_informe'                  => 'OPEDINF',
        'fecha_envio'                    => 'OPEDENV',
        'fecha_archivo'                  => 'OPEDARC',
        'fecha_anulacion'                => 'OPEDANU',
        'fecha_compromiso'               => 'OPEDCOM',
        'fecha_descarte'                 => 'OPEDDES',
        'referencia'                     => 'OPECREF',
        'tipo'                           => 'OPECTIP',
        'tipo_analisis'                  => 'OPENTIA',
        'precio'                         => 'OPENPRE',
        'descuento'                      => 'OPECDTO',
        'descripcion'                    => 'OPECDES',
        'observaciones'                  => 'OPECOBS',
        'tecnicas'                       => 'OPECTEC',
        'recolector'                     => 'OPECREC',
        'lugar_recogida'                 => 'OPECLUR',
        'temperatura'                    => 'OPECTEM',
        'fecha_elaboracion'              => 'OPEDELA',
        'fecha_caducidad'                => 'OPEDCAD',
        'cloro_libre'                    => 'OPECCLO',
        'ph'                             => 'OPECPHS',
        'conductividad'                  => 'OPECCDT',
        'condiciones_recepcion'          => 'OPECCRE',
        'conformidad_recepcion'          => 'OPECCFR',   // ISO 17025 7.4: vacía sin evaluar, C conforme, N no conforme, D con desviación
        'informacion_cliente'            => 'OPECIAC',
        'pedido'                         => 'OPECPED',
        'transporte'                     => 'OPECTRA',
        'conservacion'                   => 'OPECCNS',
        'condiciones_ambientales'        => 'OPECAMB',
        'desviaciones_muestreo'          => 'OPECDSV',
        'es_urgente'                     => 'OPEBURG',
        'es_baja'                        => 'OPEBANU',
        'es_prefacturada'                => 'OPEBPRE',
        'es_facturada'                   => 'OPEBFAC',
        'es_facturable'                  => 'OPEBFAB',
        'precios_modificados'            => 'OPEBMOP',
        'estado_igeo'                    => 'OPECIGE',
        'identificador_igeo'             => 'OPECIDG',
        'entorno_igeo'                   => 'OPECIGO',
        'error_mapeo_igeo'               => 'OPEBMAP',
        'cantidad'                       => 'OPECCAN',
        'unidad'                         => 'OPECUNI',
        'tipo_desglose'                  => 'OPECTID',
        'lote_muestra'                   => 'OPECLOT',
        'marca'                          => 'OPECMAR',
        'envase'                         => 'OPECENV',
        'numero_envases'                 => 'OPENENV',
        'latitud'                        => 'OPECLAT',
        'longitud'                       => 'OPECLNG',
        'direccion_gps'                  => 'OPECDIG',
        'tipo_muestreo'                  => 'OPECTIM',
        'es_control'                     => 'OPEBCON',
        'es_visible_sinac'               => 'OPEBVIS',
        'id_red_sinac'                   => 'OPENRED',
        'codigo_localidad_sinac'         => 'OPENLOC',
        'direccion_sinac'                => 'OPECDIR',
        'tipo_operacion_delegacion'      => 'TIO2DEL',
        'tipo_operacion_codigo'          => 'TIO2COD',
        'matriz_delegacion'              => 'MAT2DEL',
        'matriz_codigo'                  => 'MAT2COD',
        'equipamiento_delegacion'        => 'EQU2DEL',
        'equipamiento_codigo'            => 'EQU2COD',
        'cliente_delegacion'             => 'CLI2DEL',
        'cliente_codigo'                 => 'CLI2COD',
        'punto_muestreo_codigo'          => 'PUM2COD',
        'contrato_delegacion'            => 'CON2DEL',
        'contrato_serie'                 => 'CON2SER',
        'contrato_codigo'                => 'CON2COD',
        'presupuesto_delegacion'         => 'PRE2DEL',
        'presupuesto_serie'              => 'PRE2SER',
        'presupuesto_codigo'             => 'PRE2COD',
        'empleado_recolector_delegacion' => 'EMP2DEL',
        'empleado_recolector_codigo'     => 'EMP2COD',
        'lote_delegacion'                => 'LOT2DEL',
        'lote_serie'                     => 'LOT2SER',
        'lote_codigo'                    => 'LOT2COD',
        'lote_relacionado_delegacion'    => 'LOT4DEL',
        'lote_relacionado_serie'         => 'LOT4SER',
        'lote_relacionado_codigo'        => 'LOT4COD',
        'factura_delegacion'             => 'FAC2DEL',
        'factura_serie'                  => 'FAC2SER',
        'factura_codigo'                 => 'FAC2COD',
        'planificacion_delegacion'       => 'PLO2DEL',
        'planificacion_codigo'           => 'PLO2COD',
        'planificacion_fecha_codigo'     => 'FEP2COD',
        'dictamen_delegacion'            => 'DIC2DEL',
        'dictamen_codigo'                => 'DIC2COD',
        'tarifa_delegacion'              => 'TAR2DEL',
        'tarifa_codigo'                  => 'TAR2COD',
        'proveedor_delegacion'           => 'PRO2DEL',
        'proveedor_codigo'               => 'PRO2COD',
        'producto_delegacion'            => 'PRD2DEL',
        'producto_codigo'                => 'PRD2COD',
        'producto_serie_lote_codigo'     => 'SEL2COD',
        'tecnica_delegacion'             => 'TEC2DEL',
        'tecnica_codigo'                 => 'TEC2COD',
        'operacion_control_delegacion'   => 'OPE2DEL',
        'operacion_control_serie'        => 'OPE2SER',
        'operacion_control_codigo'       => 'OPE2COD',
        'recogida_delegacion'            => 'RCG2DEL',
        'recogida_serie'                 => 'RCG2SER',
        'recogida_codigo'                => 'RCG2COD',
        'uuid'                           => 'OPECUUI',
    ];

    /**
     * Veolab 3: 'recogida_*' solo al crear una muestra no programada (la de
     * una fecha planificada la toma de su fecha); después se cambia con
     * /recogidas/muestras. 'uuid' (OPECUUI): identificador de la toma en el
     * dispositivo; crear otra vez con el mismo uuid devuelve la operación ya
     * creada (200) en vez de repetirla.
     *
     * Sin regla (solo lectura, los mantiene Veolab): tanda, tecnicas,
     * es_facturable (se deriva del tipo y del cliente), es_prefacturada,
     * es_facturada, factura_*, precios_modificados y los campos de IGEO.
     *
     * 'servicios' solo al crear: genera servicios, parámetros, columnas de
     * resultado, gastos, analistas, departamentos y consumos como Veolab.
     *
     * 'autodefinibles': {"nombre": valor} (fichero: {delegacion, codigo});
     * valor vacío = se borra. Solo se tocan los indicados.
     */
    protected function rules(): array
    {
        return [
            'delegacion'                     => 'nullable|string|max:10',
            'serie'                          => 'nullable|string|max:10',
            'codigo'                         => 'nullable|integer|min:1',
            'informacion'                    => 'nullable|string|max:20',
            'estado'                         => 'nullable|integer|between:0,7',
            'fecha_registro'                 => 'nullable|date',
            'fecha_recogida'                 => 'nullable|date',
            'fecha_recepcion'                => 'nullable|date',
            'fecha_preparada'                => 'nullable|date',
            'fecha_inicio'                   => 'nullable|date',
            'fecha_fin'                      => 'nullable|date',
            'fecha_validacion'               => 'nullable|date',
            'fecha_informe'                  => 'nullable|date',
            'fecha_envio'                    => 'nullable|date',
            'fecha_archivo'                  => 'nullable|date',
            'fecha_anulacion'                => 'nullable|date',
            'fecha_compromiso'               => 'nullable|date',
            'fecha_descarte'                 => 'nullable|date',
            'referencia'                     => 'nullable|string|max:255',
            'tipo'                           => 'nullable|string|in:I,E',
            'tipo_analisis'                  => 'nullable|integer',
            'precio'                         => 'nullable|numeric|min:0|max:9999999999999.99999',
            'descuento'                      => 'nullable|string|max:15',
            'descripcion'                    => 'nullable|string',
            'observaciones'                  => 'nullable|string',
            'recolector'                     => 'nullable|string|max:100',
            'lugar_recogida'                 => 'nullable|string|max:100',
            'temperatura'                    => 'nullable|string|max:50',
            'fecha_elaboracion'              => 'nullable|date',
            'fecha_caducidad'                => 'nullable|date',
            'cloro_libre'                    => 'nullable|string|max:20',
            'ph'                             => 'nullable|string|max:20',
            'conductividad'                  => 'nullable|string|max:20',
            'condiciones_recepcion'          => 'nullable|string|max:255',
            'conformidad_recepcion'          => 'nullable|string|in:C,N,D',
            'informacion_cliente'            => 'nullable|string|max:255',
            'pedido'                         => 'nullable|string|max:50',
            'transporte'                     => 'nullable|string|max:100',
            'conservacion'                   => 'nullable|string|max:100',
            'condiciones_ambientales'        => 'nullable|string|max:255',
            'desviaciones_muestreo'          => 'nullable|string|max:255',
            'es_urgente'                     => 'nullable|string|in:T,F',
            'es_baja'                        => 'nullable|string|in:T,F',
            'cantidad'                       => 'nullable|string|max:50',
            'unidad'                         => 'nullable|string|max:15',
            'tipo_desglose'                  => 'nullable|string|in:S,T,N,O',
            'lote_muestra'                   => 'nullable|string|max:70',
            'marca'                          => 'nullable|string|max:50',
            'envase'                         => 'nullable|string|max:255',
            'numero_envases'                 => 'nullable|numeric|min:0|max:9999999999999.99999',
            'latitud'                        => 'nullable|string|max:20',
            'longitud'                       => 'nullable|string|max:20',
            'direccion_gps'                  => 'nullable|string|max:255',
            'tipo_muestreo'                  => 'nullable|string|in:P,C,I',
            'es_control'                     => 'nullable|string|in:T,F',
            'es_visible_sinac'               => 'nullable|string|in:T,F',
            'id_red_sinac'                   => 'nullable|integer',
            'codigo_localidad_sinac'         => 'nullable|integer',
            'direccion_sinac'                => 'nullable|string|max:200',
            'tipo_operacion_delegacion'      => 'nullable|string|max:10',
            'tipo_operacion_codigo'          => 'nullable|integer',
            'matriz_delegacion'              => 'nullable|string|max:10',
            'matriz_codigo'                  => 'nullable|integer',
            'equipamiento_delegacion'        => 'nullable|string|max:10',
            'equipamiento_codigo'            => 'nullable|string|max:20',
            'cliente_delegacion'             => 'nullable|string|max:10',
            'cliente_codigo'                 => 'nullable|string|max:15',
            'punto_muestreo_codigo'          => 'nullable|integer',
            'contrato_delegacion'            => 'nullable|string|max:10',
            'contrato_serie'                 => 'nullable|string|max:10',
            'contrato_codigo'                => 'nullable|integer',
            'presupuesto_delegacion'         => 'nullable|string|max:10',
            'presupuesto_serie'              => 'nullable|string|max:10',
            'presupuesto_codigo'             => 'nullable|integer',
            'empleado_recolector_delegacion' => 'nullable|string|max:10',
            'empleado_recolector_codigo'     => 'nullable|integer',
            'lote_delegacion'                => 'nullable|string|max:10',
            'lote_serie'                     => 'nullable|string|max:10',
            'lote_codigo'                    => 'nullable|string|max:50',
            'lote_relacionado_delegacion'    => 'nullable|string|max:10',
            'lote_relacionado_serie'         => 'nullable|string|max:10',
            'lote_relacionado_codigo'        => 'nullable|string|max:50',
            'planificacion_delegacion'       => 'nullable|string|max:10',
            'planificacion_codigo'           => 'nullable|integer',
            'planificacion_fecha_codigo'     => 'nullable|integer',
            'dictamen_delegacion'            => 'nullable|string|max:10',
            'dictamen_codigo'                => 'nullable|integer',
            'tarifa_delegacion'              => 'nullable|string|max:10',
            'tarifa_codigo'                  => 'nullable|integer',
            'proveedor_delegacion'           => 'nullable|string|max:10',
            'proveedor_codigo'               => 'nullable|string|max:15',
            'producto_delegacion'            => 'nullable|string|max:10',
            'producto_codigo'                => 'nullable|string|max:15',
            'producto_serie_lote_codigo'     => 'nullable|string|max:30',
            'tecnica_delegacion'             => 'nullable|string|max:10',
            'tecnica_codigo'                 => 'nullable|string|max:30',
            'operacion_control_delegacion'   => 'nullable|string|max:10',
            'operacion_control_serie'        => 'nullable|string|max:10',
            'operacion_control_codigo'       => 'nullable|integer',
            'recogida_delegacion'            => 'nullable|string|max:10',
            'recogida_serie'                 => 'nullable|string|max:10',
            'recogida_codigo'                => 'nullable|integer|min:0',
            'uuid'                           => 'nullable|string|max:36',
            'servicios'                      => 'nullable|array|min:1',
            'servicios.*.delegacion'         => 'nullable|string|max:10',
            'servicios.*.codigo'             => 'required|string|max:20',
            'servicios.*.linea_presupuesto'  => 'nullable|integer|min:1',
            'autodefinibles'                 => 'nullable|array',
        ];
    }

    protected function validateRelationships(array $data): void
    {
        $this->checkReferences($data);
    }

    protected function validateAdditionalCriteria(array $data, array $keys = []): array
    {
        $current = null;

        $delegation = (string) (empty($keys) ? ($data['delegacion'] ?? '') : $keys['delegacion']);
        $customFields = VeolabCustomFields::resolve($delegation, $data['autodefinibles'] ?? null);
        unset($data['autodefinibles']);

        // Las fechas de recolección se guardan sin hora (se escriben como texto en la ficha).
        foreach (['fecha_elaboracion', 'fecha_caducidad'] as $param) {
            if (! empty($data[$param])) {
                $data[$param] = (new \DateTime($data[$param]))->format('Y-m-d 00:00:00');
            }
        }

        if ($this->planningSource) {
            $this->assertPlanningDateAvailable();
            // Los autodefinibles de la planificación, con los indicados encima.
            $customFields += VeolabCustomFields::stored('LABPLO',
                [$this->planningSource['delegacion'], $this->planningSource['codigo']], $delegation);
        }

        if (empty($keys)) {
            // Valores por defecto de una operación nueva.
            $data['tipo'] ??= 'E';
            $data['es_urgente'] ??= 'F';
            $data['es_baja'] ??= 'F';
            $data['descuento'] ??= ''; // Veolab guarda '' sin descuento
            $data['tipo_desglose'] ??= $this->defaultBreakdown();

            $data = $this->applyServiceClient($data);

            // Tarifa por defecto: la del cliente (CargarTarifaCliente).
            $data = $this->applyClientTariff($data);

            $this->validateServices($data['servicios'] ?? [], $data);

            // Serie por cliente (ACCCFC.CFCBCLI): sin serie, la del cliente.
            if (($data['serie'] ?? null) === null && VeolabCodes::seriesPerClient($this->table)) {
                $data['serie'] = mb_substr((string) ($data['cliente_codigo'] ?? ''), 0, 10);
            }
        } else {
            $current = DB::connection('dynamic')->table($this->table)
                ->where('DEL3COD', $keys['delegacion'])
                ->where('OPE1SER', $keys['serie'])
                ->where('OPE1COD', $keys['codigo'])
                ->first();

            try {
                $this->assertNotInValidatedReport($keys['delegacion'], $keys['serie'], (int) $keys['codigo']);
            } catch (BusinessRuleException $e) {
                // Solo autodefinibles editables estando validada (AUTBVAL).
                $onlyCustomFields = array_diff(array_keys($data), array_keys($this->keys)) === [];
                if (! $onlyCustomFields || ! VeolabCustomFields::allEditableWhenValidated($customFields)) {
                    throw $e;
                }
            }

            if (array_key_exists('servicios', $data)) {
                throw new BusinessRuleException('Los servicios solo se indican al crear la operación');
            }
        }

        $data = $this->checkCollection($data, $current);
        $data = $this->applyBillable($data, $current);
        $data = $this->applyStateRules($data, $current);
        [$data, $customFields] = $this->applyFieldDefaults($data, $current, $delegation, $customFields, $keys);

        $opKey = $current ? [$keys['delegacion'], $keys['serie'], (int) $keys['codigo']] : null;
        $this->assertRequiredFields($data, $current, $delegation, $opKey, $customFields);

        $data['_autodefinibles'] = $customFields;

        return $data;
    }

    /**
     * Veolab 3: recogida y uuid. La recogida solo se indica al crear una
     * muestra no programada (FichaRecogida, «Muestra no programada»): la
     * recogida existe y la operación no sale de una fecha planificada. En una
     * modificación, recogida y uuid iguales a los que tiene se ignoran.
     */
    private function checkCollection(array $data, ?object $current): array
    {
        if ($current) {
            $same = [
                'recogida_delegacion' => (string) ($current->RCG2DEL ?? ''), 'recogida_serie' => (string) ($current->RCG2SER ?? ''),
                'recogida_codigo' => (int) ($current->RCG2COD ?? 0), 'uuid' => (string) ($current->OPECUUI ?? ''),
            ];
            foreach ($same as $param => $value) {
                if (! array_key_exists($param, $data)) {
                    continue;
                }
                $given = is_int($value) ? (int) ($data[$param] ?? 0) : (string) ($data[$param] ?? '');
                if ($given !== $value) {
                    throw new BusinessRuleException($param === 'uuid'
                        ? 'El uuid de una operación no se cambia'
                        : 'La recogida de una operación se cambia con /recogidas/muestras');
                }
                unset($data[$param]);
            }

            return $data;
        }

        if ((int) ($data['recogida_codigo'] ?? 0) > 0) {
            if ($this->planningSource || ((int) ($data['planificacion_codigo'] ?? 0) > 0 && (int) ($data['planificacion_fecha_codigo'] ?? 0) > 0)) {
                throw new BusinessRuleException('Una operación de una fecha planificada va en la recogida de su fecha');
            }
            $data['recogida_delegacion'] = (string) ($data['recogida_delegacion'] ?? '');
            $data['recogida_serie'] = (string) ($data['recogida_serie'] ?? '');
            VeolabCollections::require($data['recogida_delegacion'], $data['recogida_serie'], (int) $data['recogida_codigo'], false);
        } else {
            unset($data['recogida_delegacion'], $data['recogida_serie'], $data['recogida_codigo']);
        }
        if (isset($data['uuid']) && trim((string) $data['uuid']) === '') {
            unset($data['uuid']);
        }

        return $data;
    }

    /**
     * Veolab Web: crear otra vez una toma con el mismo uuid (un reenvío)
     * devuelve la operación que ya se creó, sin repetirla.
     */
    protected function create(array $data)
    {
        if (! empty($data['uuid']) && is_string($data['uuid'])) {
            if ($unavailable = $this->prepareForDatabase()) {
                return $unavailable;
            }
            if ($this->supports('uuid')) {
                $existing = DB::connection('dynamic')->table('LABOPE')->where('OPECUUI', $data['uuid'])
                    ->first(['DEL3COD', 'OPE1SER', 'OPE1COD']);
                if ($existing) {
                    return response()->json([
                        'message' => 'La operación ya estaba creada con ese uuid',
                        'data'    => ['delegacion' => (string) $existing->DEL3COD, 'serie' => (string) $existing->OPE1SER,
                            'codigo' => (int) $existing->OPE1COD],
                    ], 200);
                }
            }
        }

        return parent::create($data);
    }

    /**
     * Veolab 3: valores predeterminados y fórmulas (LABAUT.AUTCPRE) de los
     * autodefinibles y de los campos fijos de recolección, como la ficha
     * (ver VeolabCustomFields::applyDefaults). Al generar desde una
     * planificación no se ponen los valores fijos (es una copia), solo las
     * fórmulas de los campos vacíos.
     */
    private function applyFieldDefaults(array $data, ?object $current, string $delegation, array $customFields, array $keys): array
    {
        $isNew = $current === null;
        $db = DB::connection('dynamic');
        if ($isNew) {
            $stored = [];
            if ($this->planningSource) {
                $services = $db->table('LABPYS')
                    ->where('PLO3DEL', $this->planningSource['delegacion'])->where('PLO3COD', $this->planningSource['codigo'])
                    ->get(['SER3DEL', 'SER3COD'])->map(fn ($s) => [(string) $s->SER3DEL, (string) $s->SER3COD])->all();
            } else {
                $services = array_map(fn ($s) => [(string) ($s['delegacion'] ?? ''), (string) $s['codigo']], $data['servicios'] ?? []);
            }
        } else {
            $stored = VeolabCustomFields::stored('LABOPE', [$keys['delegacion'], $keys['serie'], (int) $keys['codigo']], $delegation);
            $services = $db->table('LABOYS')
                ->where('OPE3DEL', $keys['delegacion'])->where('OPE3SER', $keys['serie'])->where('OPE3COD', (int) $keys['codigo'])
                ->get(['SER3DEL', 'SER3COD'])->map(fn ($s) => [(string) $s->SER3DEL, (string) $s->SER3COD])->all();
        }

        [$changedCustom, $changedFixed] = VeolabCustomFields::applyDefaults('LABOPE', $delegation, $customFields, $stored,
            VeolabCustomFields::fixedValues('LABOPE', $data, $current, $this->mapping),
            VeolabCustomFields::fixedGiven('LABOPE', $data, $this->mapping),
            $services, $isNew, $isNew && ! $this->planningSource);

        return [
            array_replace($data, VeolabCustomFields::fixedToData('LABOPE', $changedFixed, $this->mapping)),
            $changedCustom + $customFields,
        ];
    }

    /**
     * CamposObligatoriosCubiertos: LABCON.CONCCAO lista (';') los campos que
     * deben estar cubiertos para recibir la operación: columnas de LABOPE y
     * autodefinibles ("AU_<del>_<cod>.OYACVAL"). Veolab lo exige al pasar a
     * recibida y al guardar en un estado posterior.
     */
    private function assertRequiredFields(array $data, ?object $current, string $delegation, ?array $opKey, array $customFields): void
    {
        $newState = (int) $data['estado'];
        $currentState = $current ? (int) $current->OPENEST : 0;
        if ($newState < 1 || ($newState === 1 && $current && $currentState >= 1)) {
            return;
        }

        $list = trim((string) DB::connection('dynamic')->table('LABCON')->where('CON1COD', 1)->value('CONCCAO'));
        if ($list === '') {
            return;
        }

        $params = array_flip($this->mapping);
        $missing = [];
        $customEntries = [];
        foreach (array_filter(array_map('trim', explode(';', $list))) as $column) {
            if (str_starts_with($column, 'AU_')) {
                $customEntries[] = $column;
                continue;
            }
            $param = $params[$column] ?? null;
            if ($param === null) {
                continue;
            }
            $value = array_key_exists($param, $data) ? $data[$param] : ($current->{$column} ?? null);
            // Vacío: nulo o '' ; en claves foráneas y nº de envases también 0
            // (Veolab marca el nº de envases al revés, cuando es > 0: no se replica).
            $zeroIsEmpty = str_ends_with($column, '2COD') || $column === 'OPENENV';
            if ($value === null || trim((string) $value) === '' || ($zeroIsEmpty && (float) $value == 0)) {
                $missing[] = $param;
            }
        }

        $missing = array_merge($missing, VeolabCustomFields::missingRequired($customEntries, $delegation, $opKey, $customFields));
        if ($missing) {
            throw new BusinessRuleException('Faltan campos obligatorios para recibir la operación: '.implode(', ', $missing));
        }
    }

    /**
     * Facturable (GrabarCamposOperacion): interna => 'F'; externa => 'T' si el
     * cliente existe y su modo de facturación (CLICMDF) no es 'N'. Se
     * recalcula al crear y cuando cambia el tipo o el cliente.
     */
    private function applyBillable(array $data, ?object $current): array
    {
        $clientChanged = array_key_exists('cliente_codigo', $data) || array_key_exists('cliente_delegacion', $data);
        if ($current !== null && ! array_key_exists('tipo', $data) && ! $clientChanged) {
            return $data;
        }

        $type = $data['tipo'] ?? $current?->OPECTIP;
        $clientDel = array_key_exists('cliente_delegacion', $data) ? (string) $data['cliente_delegacion'] : (string) ($current?->CLI2DEL ?? '');
        $clientCode = array_key_exists('cliente_codigo', $data) ? (string) $data['cliente_codigo'] : (string) ($current?->CLI2COD ?? '');

        if ($type === 'I' || $clientCode === '') {
            $data['es_facturable'] = 'F';
        } else {
            $mode = DB::connection('dynamic')->table('SINCLI')
                ->where('DEL3COD', $clientDel)->where('CLI1COD', $clientCode)
                ->first(['CLICMDF']);
            $data['es_facturable'] = $mode && $mode->CLICMDF !== 'N' ? 'T' : 'F';
        }

        return $data;
    }

    /**
     * Servicios de una operación nueva: existen y respetan CONBSER.
     * 'linea_presupuesto' (código de la línea en GET /presupuestos) elige de
     * qué línea del presupuesto de la operación salen el precio y las técnicas
     * de un servicio que está varias veces en él.
     */
    private function validateServices(array $services, array $data = []): void
    {
        $db = DB::connection('dynamic');
        $config = $db->table('LABCON')->where('CON1COD', 1)->first(['CONBSER', 'CONBSDP']);

        if (count($services) > 1 && $config?->CONBSER === 'T') {
            throw new BusinessRuleException(
                'Este laboratorio está configurado con una operación por servicio: cree una operación por cada servicio'
            );
        }

        $this->checkServicesExist($services);

        $lines = [];
        foreach ($services as $service) {
            $del = (string) ($service['delegacion'] ?? '');
            $cod = (string) $service['codigo'];
            $line = empty($service['linea_presupuesto']) ? null : (int) $service['linea_presupuesto'];
            $key = $del."\x1B".$cod;

            if (array_key_exists($key, $lines) && $lines[$key] !== $line) {
                throw new BusinessRuleException(
                    "El servicio {$cod} solo puede estar una vez en la operación: cree una operación por cada línea del presupuesto"
                );
            }
            $lines[$key] = $line;
            if ($line === null) {
                continue;
            }

            if ((int) ($data['presupuesto_codigo'] ?? 0) <= 0) {
                throw new BusinessRuleException("'linea_presupuesto' necesita el presupuesto de la operación (presupuesto_serie, presupuesto_codigo)");
            }
            if ($config?->CONBSDP !== 'T') {
                throw new BusinessRuleException(
                    "'linea_presupuesto' necesita activada la selección de servicios desde el presupuesto (seleccion_desde_presupuesto en /configuracion/laboratorio)"
                );
            }
            $exists = $db->table('FACLIP')
                ->where('PRE3DEL', (string) ($data['presupuesto_delegacion'] ?? ''))
                ->where('PRE3SER', (string) ($data['presupuesto_serie'] ?? ''))
                ->where('PRE3COD', (int) $data['presupuesto_codigo'])
                ->where('LIP1COD', $line)->where('SER2DEL', $del)->where('SER2COD', $cod)
                ->exists();
            if (! $exists) {
                throw new BusinessRuleException("La línea {$line} del presupuesto no es una línea del servicio {$cod}");
            }
        }
    }

    /**
     * POST /planificaciones/generar: operación a partir de una planificación
     * (Planificaciones.GenerarOperacion, generación sin abrir la ficha). Cuerpo:
     * {delegacion, codigo, fecha?, operacion?}; "fecha" es el código de la fecha
     * planificada (LABFEP) y "operacion" campos que sustituyen a los copiados.
     * Una fecha ya generada no se vuelve a generar (se puede marcar como
     * pendiente). Tandas (PLONNOP > 1) y "una operación por servicio" con
     * varios servicios se generan desde Veolab.
     */
    public function generateFromPlanning(Request $request)
    {
        $body = json_decode($request->getContent(), true) ?? [];
        $validator = Validator::make($body, [
            'delegacion' => 'nullable|string|max:10',
            'codigo'     => 'required|integer',
            'fecha'      => 'nullable|integer',
            'operacion'  => 'nullable|array',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        $del = (string) ($body['delegacion'] ?? '');
        $plan = DB::connection('dynamic')->table('LABPLO')
            ->where('DEL3COD', $del)->where('PLO1COD', (int) $body['codigo'])->first();
        if (! $plan) {
            return response()->json(['message' => 'Planificación no encontrada'], 404);
        }

        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }
        try {
            $payload = $this->payloadFromPlanning($plan, $body['fecha'] ?? null, $body['operacion'] ?? []);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->planningSource = [
            'delegacion' => $del,
            'codigo'     => (int) $plan->PLO1COD,
            'fecha'      => isset($body['fecha']) ? (int) $body['fecha'] : null,
            'compromiso' => $plan->PLOBCOM === 'T',
        ];

        return $this->create($payload);
    }

    /** Datos de la operación copiados de la planificación, con las sustituciones. */
    private function payloadFromPlanning(object $plan, $date, array $overrides): array
    {
        if ((int) $plan->PLONNOP > 1) {
            throw new BusinessRuleException('La planificación genera una tanda de operaciones: genérela desde Veolab');
        }
        $services = DB::connection('dynamic')->table('LABPYS')
            ->where('PLO3DEL', $plan->DEL3COD)->where('PLO3COD', $plan->PLO1COD)->count();
        if ($services > 1 && DB::connection('dynamic')->table('LABCON')->where('CON1COD', 1)->value('CONBSER') === 'T') {
            throw new BusinessRuleException(
                'Este laboratorio crea una operación por servicio y la planificación tiene varios: genérela desde Veolab'
            );
        }
        foreach (['delegacion', 'servicios', 'planificacion_delegacion', 'planificacion_codigo', 'planificacion_fecha_codigo',
            'recogida_delegacion', 'recogida_serie', 'recogida_codigo'] as $param) {
            if (array_key_exists($param, $overrides)) {
                throw new BusinessRuleException("El campo '{$param}' no se puede indicar al generar desde una planificación");
            }
        }

        $payload = [];
        foreach (self::PLANNING_FIELDS as $param => $column) {
            if ($this->supports($param) && property_exists($plan, $column) && $plan->{$column} !== null && $plan->{$column} !== '') {
                $payload[$param] = $plan->{$column};
            }
        }
        foreach (self::PLANNING_REFERENCES as $group) {
            foreach (['delegacion', 'serie', 'codigo'] as $suffix) {
                $param = "{$group}_{$suffix}";
                if (isset($this->mapping[$param]) && $plan->{$this->mapping[$param]} !== null) {
                    $payload[$param] = $plan->{$this->mapping[$param]};
                }
            }
        }
        if ((int) $plan->PUM2COD !== 0) {
            $payload['punto_muestreo_codigo'] = (int) $plan->PUM2COD;
        }
        if ((string) $plan->SEL2COD !== '') {
            $payload['producto_serie_lote_codigo'] = (string) $plan->SEL2COD;
        }
        if ((string) $plan->PLOCSER !== '') {
            $payload['serie'] = mb_substr((string) $plan->PLOCSER, 0, 10);
        }
        $payload['es_urgente'] = $plan->PLOBURG === 'T' ? 'T' : 'F';
        $payload['es_visible_sinac'] = $plan->PLOBVIS === 'F' ? 'F' : 'T';

        $payload['delegacion'] = (string) $plan->DEL3COD;
        $payload['planificacion_delegacion'] = (string) $plan->DEL3COD;
        $payload['planificacion_codigo'] = (int) $plan->PLO1COD;
        if ($date !== null) {
            $payload['planificacion_fecha_codigo'] = (int) $date;
            // Veolab 3 (LAB_TecnicoFecha): el recolector propio de la fecha (un sustituto, el de su recogida)
            if (VeolabVersion::isV3()) {
                $own = DB::connection('dynamic')->table('LABFEP')
                    ->where('PLO3DEL', $plan->DEL3COD)->where('PLO3COD', $plan->PLO1COD)->where('FEP1COD', (int) $date)
                    ->first(['EMP2DEL', 'EMP2COD']);
                if ($own && (int) $own->EMP2COD !== 0) {
                    $payload['empleado_recolector_delegacion'] = (string) $own->EMP2DEL;
                    $payload['empleado_recolector_codigo'] = (int) $own->EMP2COD;
                }
            }
        }

        return array_merge($payload, $overrides);
    }

    /** La fecha planificada existe, está activa y no se ha generado ya (con bloqueo). */
    private function assertPlanningDateAvailable(): void
    {
        if ($this->planningSource['fecha'] === null) {
            return;
        }

        $row = DB::connection('dynamic')->table('LABFEP')
            ->where('PLO3DEL', $this->planningSource['delegacion'])
            ->where('PLO3COD', $this->planningSource['codigo'])
            ->where('FEP1COD', $this->planningSource['fecha'])
            ->lockForUpdate()->first();

        if (! $row || $row->FEPTINI === null) {
            throw new BusinessRuleException('La fecha de planificación no existe');
        }
        if ($row->FEPBCOM === 'T') {
            throw new BusinessRuleException(
                'Esa fecha de la planificación ya está generada (márquela como pendiente para volver a generarla)'
            );
        }
    }

    /**
     * Rejilla de servicios de la planificación, fecha de compromiso (PLOBCOM,
     * desde la recepción o ahora) y fecha planificada como completada
     * (FichaOperacion.ActualizarPlanificacion).
     */
    private function completeFromPlanning(array $data, string $del, string $ser, int $cod): void
    {
        $source = $this->planningSource;
        $commitmentFrom = null;
        if ($source['compromiso'] && empty($data['fecha_compromiso'])) {
            $commitmentFrom = ! empty($data['fecha_recepcion'])
                ? (string) $data['fecha_recepcion']
                : (string) DB::connection('dynamic')->selectOne('SELECT NOW() AS n')->n;
        }

        VeolabOperationServices::addFromPlanning($del, $ser, $cod, $source['delegacion'], $source['codigo'], $commitmentFrom);

        if ($source['fecha'] !== null) {
            // Veolab 3: al generarse la operación, la fecha deja de estar anulada y la operación entra en su recogida
            DB::connection('dynamic')->table('LABFEP')
                ->where('PLO3DEL', $source['delegacion'])->where('PLO3COD', $source['codigo'])
                ->where('FEP1COD', $source['fecha'])
                ->update(['FEPBCOM' => 'T'] + (VeolabVersion::isV3() ? ['FEPCEST' => null, 'FEPCMOT' => null] : []));
            VeolabCollections::linkNewOperation($del, $ser, $cod, null, $source['delegacion'], $source['codigo'], $source['fecha']);
        }
    }

    /** Tras crear: estructura de los servicios (fase 2). Siempre: autodefinibles. */
    protected function updateAdditionalData(array $data, array $keys): array
    {
        [$del, $ser, $cod] = [(string) $keys['delegacion'], (string) $keys['serie'], (int) $keys['codigo']];

        if (! empty($data['servicios'])) {
            VeolabOperationServices::add($del, $ser, $cod, $data['servicios'], $data);
        }

        if ($this->planningSource) {
            $this->completeFromPlanning($data, $del, $ser, $cod);
        }

        if (! request()->isMethod('post') && (! empty($data['servicios']) || ! empty($data['_autodefinibles']))) {
            $this->auditOnlyLists($data, $keys);
        }
        VeolabCustomFields::save('LABOPE', [$del, $ser, $cod], $data['_autodefinibles'] ?? [], $this->auditRow($keys));

        // Veolab 3: próxima calibración, verificación o mantenimiento de la serie (al finalizar, anular, generar...)
        VeolabStock::syncOperationMetrology(VeolabStock::operationForMetrology($del, $ser, $cod));

        return $data;
    }

    /** Cada operación del listado lleva sus autodefinibles ({nombre: valor}). */
    protected function appendRelatedData(array $rows): array
    {
        $values = VeolabCustomFields::valuesFor('LABOPE', array_map(
            fn ($row) => [(string) $row['delegacion'], (string) $row['serie'], (int) $row['codigo']], $rows
        ));

        foreach ($rows as &$row) {
            $key = $row['delegacion']."\x1B".$row['serie']."\x1B".$row['codigo'];
            $row['autodefinibles'] = (object) ($values[$key] ?? []);
        }

        return $rows;
    }

    /**
     * Barra de estados (FichaOperacion.CambiarEstado) y anulación.
     */
    private function applyStateRules(array $data, ?object $current): array
    {
        $currentState = $current ? (int) $current->OPENEST : 0;
        $newState = isset($data['estado']) ? (int) $data['estado'] : $currentState;
        $now = (string) DB::connection('dynamic')->selectOne('SELECT NOW() AS n')->n;
        $today = substr($now, 0, 10);

        if ($newState !== $currentState) {
            $config = DB::connection('dynamic')->table('LABCON')->where('CON1COD', 1)->first(['CONBBAR', 'CONBUNO']);
            if ($config && $config->CONBBAR === 'T') {
                throw new BusinessRuleException('El cambio de estado está bloqueado en la configuración del laboratorio');
            }
            if ($config && $config->CONBUNO === 'T' && abs($newState - $currentState) > 1) {
                throw new BusinessRuleException('Solo se permite avanzar o retroceder un estado cada vez');
            }
        }

        if ($current === null || $newState > $currentState) {
            // Avance: las fechas vacías hasta el nuevo estado toman la actual
            // (la de preparación solo con fecha, como en Veolab).
            for ($i = $current === null ? 0 : $currentState; $i <= $newState; $i++) {
                $param = self::STATE_DATES[$i];
                $given = isset($data[$param]) && $data[$param] !== '';
                $stored = $current && $current->{$this->mapping[$param]} !== null;
                if (! $given && ! $stored) {
                    $data[$param] = $i === 2 ? $today : $now;
                }
            }
        } elseif ($newState < $currentState) {
            // Retroceso: se borran las fechas de los estados posteriores.
            for ($i = $currentState; $i > $newState; $i--) {
                $data[self::STATE_DATES[$i]] = null;
            }
        }

        // Cambiar de estado "desanula" (salvo que se anule a la vez).
        $annulled = $current && $current->OPEBANU === 'T';
        if ($current && $newState !== $currentState && $annulled && ($data['es_baja'] ?? null) !== 'T') {
            $data['es_baja'] = 'F';
        }

        if (array_key_exists('es_baja', $data)) {
            if ($data['es_baja'] === 'T') {
                if (empty($data['fecha_anulacion']) && ! ($annulled && $current->OPEDANU !== null)) {
                    $data['fecha_anulacion'] = $today;
                }
                // Si está archivada y se anula, deja de estar archivada.
                if ($newState === 7) {
                    $newState = 6;
                    $data['fecha_archivo'] = null;
                }
            } else {
                $data['fecha_anulacion'] = null;
            }
        }

        $data['estado'] = $newState;

        return $data;
    }

    /**
     * FichaOperacion.InformesSinValidar: no se modifica si alguno de sus
     * informes (no históricos) está validado, o pendiente con firma válida.
     */
    private function assertNotInValidatedReport(string $delegation, string $series, int $code): void
    {
        $reports = DB::connection('dynamic')->table('LABIYO')
            ->join('LABINF', function ($join) {
                $join->on('LABIYO.INF3DEL', '=', 'LABINF.DEL3COD')
                    ->on('LABIYO.INF3SER', '=', 'LABINF.INF1SER')
                    ->on('LABIYO.INF3COD', '=', 'LABINF.INF1COD');
            })
            ->where('LABIYO.OPE3DEL', $delegation)
            ->where('LABIYO.OPE3SER', $series)
            ->where('LABIYO.OPE3COD', $code)
            ->where(fn ($q) => $q->whereNull('LABIYO.IYOBHIS')->orWhere('LABIYO.IYOBHIS', '<>', 'T'))
            // Veolab 3: un informe sustituido no bloquea sus operaciones.
            ->when(VeolabVersion::isV3(), fn ($q) => $q->where(fn ($w) => $w->whereNull('LABINF.INFBSUS')->orWhere('LABINF.INFBSUS', '<>', 'T')))
            ->get(['LABINF.DEL3COD', 'LABINF.INF1SER', 'LABINF.INF1COD', 'LABINF.INFCVAL']);

        foreach ($reports as $report) {
            if ($report->INFCVAL === 'V') {
                throw new BusinessRuleException('La operación está en un informe validado y no puede modificarse');
            }
            if ($report->INFCVAL !== 'R') {
                $signed = DB::connection('dynamic')->table('LABFIR')
                    ->where('INF3DEL', $report->DEL3COD)
                    ->where('INF3SER', $report->INF1SER)
                    ->where('INF3COD', $report->INF1COD)
                    ->whereNotNull('FIRDFEC')
                    ->where('FIRBVAL', 'T')
                    ->exists();
                if ($signed) {
                    throw new BusinessRuleException('La operación está en un informe firmado y no puede modificarse');
                }
            }
        }
    }

    /** CON_BorradoFisicoPermitidoOperaciones. */
    protected function validateBeforeDelete(array $keys): void
    {
        [$del, $ser, $cod] = [$keys['delegacion'], $keys['serie'], (int) $keys['codigo']];

        $references = [
            ['LABOYO', 'OPE3', 'está incluida en órdenes'],
            ['LABIYO', 'OPE3', 'está incluida en informes'],
            ['FACLIF', 'OPE2', 'está en líneas de factura'],
            ['LABRED', 'OPE2', 'está referenciada en residuos'],
            ['LABRCD', 'OPE2', 'está referenciada en gráficos de control'],
            ['LABOPE', 'OPE2', 'es operación de control de otra operación'],
            ['ALMPRE', 'OPE2', 'está referenciada en préstamos'],
        ];
        foreach ($references as [$table, $prefix, $reason]) {
            $used = DB::connection('dynamic')->table($table)
                ->where("{$prefix}DEL", $del)->where("{$prefix}SER", $ser)->where("{$prefix}COD", $cod)
                ->exists();
            if ($used) {
                throw new BusinessRuleException("La operación no puede eliminarse porque {$reason}");
            }
        }

        $invoice = DB::connection('dynamic')->table('LABOPE')
            ->where('DEL3COD', $del)->where('OPE1SER', $ser)->where('OPE1COD', $cod)
            ->value('FAC2COD');
        if ((int) $invoice > 0) {
            throw new BusinessRuleException('La operación no puede eliminarse porque está facturada');
        }

        $this->deletedMetrology = VeolabStock::operationForMetrology($del, $ser, $cod);

        // Fecha de planificación que generó, para dejarla pendiente al terminar el borrado
        $this->deletedPlanningDate = DB::connection('dynamic')->table('LABOPE')
            ->where('DEL3COD', $del)->where('OPE1SER', $ser)->where('OPE1COD', $cod)
            ->first(['PLO2DEL', 'PLO2COD', 'FEP2COD']);
    }

    /** Cascada de Operaciones.frm (borrado múltiple). */
    protected function deleteRelatedRecords(array $keys): void
    {
        [$del, $ser, $cod] = [$keys['delegacion'], $keys['serie'], (int) $keys['codigo']];
        $db = DB::connection('dynamic');

        // Devuelve al almacén lo consumido (antes de borrar los movimientos).
        if (VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'ALM')) {
            VeolabStock::cancelOperationConsumptions($del, $ser, $cod);
        }

        // Veolab 3: la fecha de planificación que generó vuelve a quedar pendiente si no le queda otra operación
        // (LAB_LiberarFechasPlanificacion, que Veolab 2.4.5 no tiene). La operación ya está borrada: se leyó en
        // validateBeforeDelete.
        $origen = $this->deletedPlanningDate;
        if ($origen && VeolabVersion::isV3() &&(int) $origen->PLO2COD > 0 && (int) $origen->FEP2COD > 0) {
            $otras = $db->table('LABOPE')
                ->where('PLO2DEL', $origen->PLO2DEL)->where('PLO2COD', $origen->PLO2COD)->where('FEP2COD', $origen->FEP2COD)
                ->exists();
            if (! $otras) {
                $db->table('LABFEP')
                    ->where('PLO3DEL', $origen->PLO2DEL)->where('PLO3COD', $origen->PLO2COD)->where('FEP1COD', $origen->FEP2COD)
                    ->where('FEPBCOM', 'T')
                    ->update(['FEPBCOM' => 'F']);
            }
        }

        foreach (['LABRES', 'LABCOR', 'LABOYS', 'LABOYE', 'LABOYD', 'LABOYG', 'LABOYA'] as $table) {
            $db->table($table)->where('OPE3DEL', $del)->where('OPE3SER', $ser)->where('OPE3COD', $cod)->delete();
        }
        if (VeolabVersion::isV3()) {
            $db->table('LABOYN')->where('OPE3DEL', $del)->where('OPE3SER', $ser)->where('OPE3COD', $cod)->delete();
            // SOL_LiberarMuestras: su muestra de solicitud vuelve a quedar pendiente (la solicitud conserva su estado).
            $db->table('LABSOM')->where('OPE2DEL', $del)->where('OPE2SER', $ser)->where('OPE2COD', $cod)
                ->update(['OPE2DEL' => null, 'OPE2SER' => null, 'OPE2COD' => null]);
            // Sus etiquetas genéricas quedan libres para ligarlas a otra operación, como en Operaciones y Recepción (24-12-2026)
            if (VeolabEsquema::tieneTabla('LABETI')) {
                $db->table('LABETI')->where('OPE2DEL', $del)->where('OPE2SER', $ser)->where('OPE2COD', $cod)
                    ->update(['OPE2DEL' => null, 'OPE2SER' => null, 'OPE2COD' => null]);
            }
        }
        foreach (['ALMMOV', 'ACCNOT'] as $table) {
            $db->table($table)->where('OPE2DEL', $del)->where('OPE2SER', $ser)->where('OPE2COD', $cod)->delete();
        }

        // Documentos a la papelera.
        $db->table('DOCFAT')->where('DEL3COD', $del)->where('OPE2SER', $ser)->where('OPE2COD', $cod)
            ->update(VeolabDocuments::trashUpdate($del));

        // Veolab 3: con la fecha de planificación otra vez pendiente, la próxima fecha de la serie vuelve a ser esa
        VeolabStock::syncOperationMetrology($this->deletedMetrology);
    }

}
