<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\ServerError;
use App\Support\VeolabTasks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Tareas manuales (ACCTMA, desde Veolab 3.1): el «por hacer» que un usuario
 * anota a mano en la ventana Tareas pendientes, para sí o para otro usuario.
 * Pendientes, salen en las tareas pendientes de su asignado como tipo TM
 * (App\Support\VeolabTasks::readManual).
 *
 *  - GET /tareas-manuales?usuario_delegacion=&usuario_codigo=
 *    [&realizada=T|F&asignadas_a_mi=T&encargadas_a_otros=T]: las que el
 *    usuario creó o tiene asignadas (con la clave completa, esa tarea).
 *  - POST /tareas-manuales?usuario_*: la crea el usuario, en su delegación,
 *    con el código del contador ACCCLT 'ACCTMA' (serie vacía); sin asignado,
 *    para él mismo.
 *  - PUT /tareas-manuales?delegacion=&codigo=&usuario_*: modificarla o
 *    marcarla realizada (realizada: true) o pendiente (false).
 *  - DELETE /tareas-manuales?delegacion=&codigo=&usuario_*.
 *
 * La API no tiene sesión: el usuario que actúa va en la query, como en
 * /tareas-pendientes, y debe tener acceso a ellas (módulo COM y funcionalidad
 * COM_TAR; ni de baja ni de tipo cliente). Solo su creador y su asignado ven,
 * cambian y borran una tarea (422 para el resto, como las demás reglas).
 */
class TareaManualController extends BaseController
{
    protected string $table = 'ACCTMA';
    protected ?string $sinceVersion = VeolabTasks::MANUAL_VERSION;
    protected ?string $auditDescription = 'TMACTIT';
    protected array $keys = [
        'delegacion' => 'DEL3COD',
        'codigo'     => 'TMA1COD',
    ];
    protected array $searchFields = ['TMACTIT', 'TMACDES'];

    protected bool $generatesCode = true;

    protected array $mapping = [
        'delegacion'               => 'DEL3COD',
        'codigo'                   => 'TMA1COD',
        'tarea'                    => 'TMACTIT',
        'notas'                    => 'TMACDES',
        'fecha_limite'             => 'TMADLIM',
        'asignada_delegacion'      => 'USU2DEL',
        'asignada_codigo'          => 'USU2COD',
        'creada_por_delegacion'    => 'USC2DEL',   // solo lectura: quien la crea
        'creada_por_codigo'        => 'USC2COD',
        'creada_el'                => 'TMATCRE',   // solo lectura
        'realizada_el'             => 'TMATFIN',   // solo lectura: se pone con realizada
        'realizada_por_delegacion' => 'USF2DEL',
        'realizada_por_codigo'     => 'USF2COD',
        'relacionado_tabla'        => 'TMACTAB',
        'relacionado_delegacion'   => 'TMACDEL',
        'relacionado_serie'        => 'TMACSER',
        'relacionado_codigo'       => 'TMACCOD',
    ];

    /** Tablas que admite el registro relacionado (las de las fichas que abre la tarea). */
    public const RELATED_TABLES = [
        'LABOPE', 'LABINF', 'SINCLI', 'SINPRO', 'GRHEMP', 'LABTEC', 'ALMSEL', 'ALMPRD',
        'CALINC', 'LABCDC', 'CALEAP', 'CALAUI', 'CALRDI', 'CALOBJ', 'FACPRE', 'LABSOL',
    ];

    /** Usuario de tipo cliente (ACCUSU.USUNTIP, SES_USUARIO_CLIENTE). */
    private const CUSTOMER_USER = 1;

    /** Usuario que actúa: [delegación, código]. */
    private array $actor = ['', ''];

    // ------------------------------------------------------------------
    // Endpoints: todos exigen el usuario que actúa
    // ------------------------------------------------------------------

    public function index(Request $request)
    {
        return $this->resolveActor($request) ?? parent::index($request);
    }

    public function store(Request $request)
    {
        return $this->resolveActor($request) ?? parent::store($request);
    }

    public function update(Request $request)
    {
        return $this->resolveActor($request) ?? parent::update($request);
    }

    public function destroy(Request $request)
    {
        return $this->resolveActor($request) ?? parent::destroy($request);
    }

    /**
     * Lee y comprueba el usuario que actúa (usuario_delegacion y
     * usuario_codigo de la query): null si puede seguir; si no, la respuesta
     * 422. Primero la versión de la base de datos, como el resto de recursos.
     */
    private function resolveActor(Request $request)
    {
        if ($unavailable = $this->prepareForDatabase()) {
            return $unavailable;
        }
        // Base 3.1 sin la tabla (su script sin ejecutar): 422 como con una versión anterior, no un error 500
        if (! VeolabTasks::manualAvailable()) {
            return response()->json(['message' => 'La base de datos no tiene las tareas manuales (falta la tabla ACCTMA)'], 422);
        }
        $validator = Validator::make($request->query(), [
            'usuario_delegacion' => 'nullable|string|max:10',
            'usuario_codigo'     => 'required|string|max:15',
            'realizada'          => 'nullable|string|in:T,F',
            'asignadas_a_mi'     => 'nullable|string|in:T,F',
            'encargadas_a_otros' => 'nullable|string|in:T,F',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        $del = (string) ($request->query('usuario_delegacion') ?? '');
        $cod = (string) $request->query('usuario_codigo');
        try {
            // Mismo acceso que las tareas pendientes: existe, activo, no cliente, COM y COM_TAR
            VeolabTasks::forUser($del, $cod);
            // El código tal como está en ACCUSU (MySQL compara sin distinguir mayúsculas)
            $cod = (string) (DB::connection('dynamic')->table('ACCUSU')->where('DEL3COD', $del)->where('USU1COD', $cod)->value('USU1COD') ?? $cod);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return ServerError::response('v2 tareas manuales', $e, 'Error al comprobar el usuario');
        }
        $this->actor = [$del, $cod];

        return null;
    }

    // ------------------------------------------------------------------
    // Listado
    // ------------------------------------------------------------------

    /**
     * Solo las tareas que el usuario creó o tiene asignadas; realizada=T|F,
     * asignadas_a_mi=T (asignadas al usuario, las cree quien las cree) y
     * encargadas_a_otros=T (creadas por el usuario para otro).
     */
    protected function applyCustomFilters(Request $request, $query): void
    {
        [$del, $cod] = $this->actor;
        $query->where(fn ($q) => $q->where(fn ($w) => $w->where('USU2DEL', $del)->where('USU2COD', $cod))
            ->orWhere(fn ($w) => $w->where('USC2DEL', $del)->where('USC2COD', $cod)));

        $realizada = $request->query('realizada');
        if ($realizada === 'T') {
            $query->whereNotNull('TMATFIN');
        } elseif ($realizada === 'F') {
            $query->whereNull('TMATFIN');
        }

        $mine = $request->query('asignadas_a_mi') === 'T';
        $others = $request->query('encargadas_a_otros') === 'T';
        if ($mine && $others) {
            throw new BusinessRuleException('asignadas_a_mi y encargadas_a_otros se excluyen: indique solo uno');
        }
        if ($mine) {
            $query->where('USU2DEL', $del)->where('USU2COD', $cod);
        } elseif ($others) {
            $query->where('USC2DEL', $del)->where('USC2COD', $cod)
                ->where(fn ($w) => $w->where('USU2DEL', '<>', $del)->orWhere('USU2COD', '<>', $cod));
        }
    }

    /** realizada (calculado) y el nombre de los usuarios. */
    protected function appendRelatedData(array $rows): array
    {
        $names = [];
        $name = function ($del, $cod) use (&$names): ?string {
            if ($cod === null || (string) $cod === '') {
                return null;
            }
            $key = $del."\x1F".$cod;
            if (! array_key_exists($key, $names)) {
                $names[$key] = DB::connection('dynamic')->table('ACCUSU')->where('DEL3COD', (string) ($del ?? ''))
                    ->where('USU1COD', (string) $cod)->value('USUCNOM');
            }

            return $names[$key];
        };

        foreach ($rows as &$row) {
            $row['realizada'] = $row['realizada_el'] !== null;
            $row['asignada_nombre'] = $name($row['asignada_delegacion'], $row['asignada_codigo']);
            $row['creada_por_nombre'] = $name($row['creada_por_delegacion'], $row['creada_por_codigo']);
            $row['realizada_por_nombre'] = $name($row['realizada_por_delegacion'], $row['realizada_por_codigo']);
        }

        return $rows;
    }

    // ------------------------------------------------------------------
    // Escritura
    // ------------------------------------------------------------------

    protected function rules(): array
    {
        $post = request()->isMethod('post');

        return [
            'delegacion'             => 'nullable|string|max:10',
            'codigo'                 => 'nullable|integer|min:1',
            'tarea'                  => ($post ? 'required' : 'sometimes').'|string|max:255',
            'notas'                  => 'nullable|string',
            'fecha_limite'           => 'nullable|date',
            'asignada_delegacion'    => 'nullable|string|max:10',
            'asignada_codigo'        => 'nullable|string|max:15',
            'realizada'              => ['nullable', function ($attribute, $value, $fail) {
                if (self::flag($value) === null) {
                    $fail('El campo realizada debe ser true o false (o T / F).');
                }
            }],
            'relacionado_tabla'      => 'nullable|string|in:'.implode(',', self::RELATED_TABLES),
            'relacionado_delegacion' => 'nullable|string|max:10',
            // Con el ancho de ACCTMA.TMACSER y TMACCOD (como CALIYE): una serie de inventario llega a 30
            'relacionado_serie'      => 'nullable|string|max:30',
            'relacionado_codigo'     => 'nullable|string|max:50',
        ];
    }

    protected function validateAdditionalCriteria(array $data, array $keys = []): array
    {
        $db = DB::connection('dynamic');
        $isNew = ! $keys;
        [$actorDel, $actorCod] = $this->actor;
        $current = null;

        if ($isNew) {
            // La delegación es la del usuario que la crea y el código, el del contador
            if (isset($data['codigo']) && $data['codigo'] !== '') {
                throw new BusinessRuleException('El código de la tarea se asigna automáticamente y no se puede indicar');
            }
            if (array_key_exists('delegacion', $data) && $data['delegacion'] !== null && (string) $data['delegacion'] !== $actorDel) {
                throw new BusinessRuleException('La tarea se crea en la delegación del usuario que la crea');
            }
            unset($data['codigo']);
            $data['delegacion'] = $actorDel;
        } else {
            $current = $db->table('ACCTMA')->where('DEL3COD', (string) $keys['delegacion'])->where('TMA1COD', (int) $keys['codigo'])->first();
            $this->assertParticipant($current);
        }

        if (array_key_exists('tarea', $data)) {
            $data['tarea'] = trim((string) $data['tarea']);
            if ($data['tarea'] === '') {
                throw new BusinessRuleException('Escriba la tarea');
            }
        }
        if (array_key_exists('notas', $data)) {
            $data['notas'] = ($data['notas'] ?? '') === '' ? null : $data['notas'];
        }
        if (array_key_exists('fecha_limite', $data)) {
            $data['fecha_limite'] = empty($data['fecha_limite']) ? null : (new \DateTime((string) $data['fecha_limite']))->format('Y-m-d 00:00:00');
        }

        // Asignada a: sin indicar, el propio usuario al crear; al cambiarla, debe ser asignable
        if (array_key_exists('asignada_codigo', $data) || array_key_exists('asignada_delegacion', $data)) {
            $del = (string) ($data['asignada_delegacion'] ?? ($current->USU2DEL ?? ''));
            $cod = trim((string) ($data['asignada_codigo'] ?? ($current->USU2COD ?? '')));
            if ($cod === '') {
                if (! $isNew) {
                    throw new BusinessRuleException('Indique a quién se asigna la tarea');
                }
                [$del, $cod] = [$actorDel, $actorCod];
            } elseif ($isNew || $del !== (string) $current->USU2DEL || mb_strtolower($cod) !== mb_strtolower((string) $current->USU2COD)) {
                $cod = $this->assertAssignable($del, $cod);
            }
            $data['asignada_delegacion'] = $del;
            $data['asignada_codigo'] = $cod;
        } elseif ($isNew) {
            $data['asignada_delegacion'] = $actorDel;
            $data['asignada_codigo'] = $actorCod;
        }

        // Registro relacionado: tabla de la lista y su clave en texto; sin tabla, ninguno
        $relatedParams = ['relacionado_tabla', 'relacionado_delegacion', 'relacionado_serie', 'relacionado_codigo'];
        if (array_intersect($relatedParams, array_keys($data))) {
            $table = array_key_exists('relacionado_tabla', $data) ? (string) ($data['relacionado_tabla'] ?? '') : (string) ($current->TMACTAB ?? '');
            if ($table === '') {
                foreach ($relatedParams as $param) {
                    $data[$param] = null;
                }
            } else {
                $code = trim((string) (array_key_exists('relacionado_codigo', $data) ? ($data['relacionado_codigo'] ?? '') : ($current->TMACCOD ?? '')));
                if ($code === '') {
                    throw new BusinessRuleException('Indique el código del registro relacionado (relacionado_codigo)');
                }
                $data['relacionado_tabla'] = $table;
                $data['relacionado_codigo'] = $code;
                foreach (['relacionado_delegacion' => 'TMACDEL', 'relacionado_serie' => 'TMACSER'] as $param => $column) {
                    $data[$param] = (string) (array_key_exists($param, $data) ? ($data[$param] ?? '') : ($current->{$column} ?? ''));
                }
            }
        }

        if ($isNew) {
            $data['creada_por_delegacion'] = $actorDel;
            $data['creada_por_codigo'] = $actorCod;
            $data['creada_el'] = $this->now();
        }

        // Realizada: fecha y usuario al marcarla; los tres a NULL al volver a pendiente
        if (array_key_exists('realizada', $data)) {
            $done = self::flag($data['realizada']);
            unset($data['realizada']);
            if ($done === true && ($isNew || $current->TMATFIN === null)) {
                $data['realizada_el'] = $this->now();
                $data['realizada_por_delegacion'] = $actorDel;
                $data['realizada_por_codigo'] = $actorCod;
            } elseif ($done === false && ! $isNew && $current->TMATFIN !== null) {
                $data['realizada_el'] = null;
                $data['realizada_por_delegacion'] = null;
                $data['realizada_por_codigo'] = null;
            }
        }

        return $data;
    }

    protected function validateBeforeDelete(array $keys): void
    {
        $this->assertParticipant(DB::connection('dynamic')->table('ACCTMA')
            ->where('DEL3COD', (string) $keys['delegacion'])->where('TMA1COD', (int) $keys['codigo'])->first());
    }

    // ------------------------------------------------------------------
    // Reglas
    // ------------------------------------------------------------------

    /** Solo su creador y su asignado ven, cambian y borran la tarea. */
    private function assertParticipant(?object $row): void
    {
        if (! $row) {
            throw new BusinessRuleException('La tarea no existe');
        }
        [$del, $cod] = $this->actor;
        $is = fn ($rowDel, $rowCod) => (string) $rowDel === $del && mb_strtolower((string) $rowCod) === mb_strtolower($cod);
        if (! $is($row->USC2DEL, $row->USC2COD) && ! $is($row->USU2DEL, $row->USU2COD)) {
            throw new BusinessRuleException('Solo pueden cambiar o eliminar la tarea quien la creó y a quien está asignada');
        }
    }

    /**
     * Asignable: usuario activo (USUBBAJ distinto de T o nulo) que no es de
     * tipo cliente, cuyo perfil tiene acceso a COM_TAR (ACCPYF.PYFNACC > 0);
     * si quien asigna tiene delegación, de la suya o de la central. No se
     * llama si el asignado no cambia en un PUT. Devuelve el código tal como
     * está en ACCUSU.
     */
    private function assertAssignable(string $del, string $cod): string
    {
        $user = DB::connection('dynamic')->table('ACCUSU')->where('DEL3COD', $del)->where('USU1COD', $cod)
            ->first(['USU1COD', 'USUBBAJ', 'USUNTIP']);
        if (! $user) {
            throw new BusinessRuleException('El usuario al que se asigna la tarea no existe');
        }
        if ($user->USUBBAJ === 'T') {
            throw new BusinessRuleException('El usuario al que se asigna la tarea está dado de baja');
        }
        if ((int) ($user->USUNTIP ?? 0) === self::CUSTOMER_USER) {
            throw new BusinessRuleException('No se pueden asignar tareas a usuarios de tipo cliente');
        }
        $actorDel = $this->actor[0];
        if ($actorDel !== '' && $del !== '' && $del !== $actorDel) {
            throw new BusinessRuleException('Solo se pueden asignar tareas a usuarios de su delegación o de la central');
        }
        // Como el escritorio: su perfil debe tener acceso a las tareas pendientes (COM_TAR)
        $access = DB::connection('dynamic')->table('ACCUSU')->where('ACCUSU.DEL3COD', $del)->where('ACCUSU.USU1COD', $cod)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('ACCPYF as p')
                ->whereColumn('p.DEL3COD', 'ACCUSU.PER2DEL')->whereColumn('p.PER3COD', 'ACCUSU.PER2COD')
                ->where('p.FUN3COD', VeolabTasks::FUNCTIONALITY)->where('p.PYFNACC', '>', 0))
            ->exists();
        if (! $access) {
            throw new BusinessRuleException('El usuario al que se asigna la tarea no tiene acceso a las tareas pendientes (funcionalidad '.VeolabTasks::FUNCTIONALITY.')');
        }

        return (string) $user->USU1COD;
    }

    /** Fecha y hora del servidor de base de datos. */
    private function now(): string
    {
        return (string) DB::connection('dynamic')->selectOne('SELECT NOW() AS n')->n;
    }

    /** true/false de un valor booleano de la petición (true, false, 1, 0, T, F), o null si no lo es. */
    private static function flag($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1' || $value === 'T' || $value === 'true') {
            return true;
        }
        if ($value === 0 || $value === '0' || $value === 'F' || $value === 'false') {
            return false;
        }

        return null;
    }
}
