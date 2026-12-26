<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\VeolabAudit;
use App\Support\VeolabCodes;
use App\Support\VeolabEsquema;
use App\Support\VeolabPassword;
use App\Support\VeolabPermissions;
use App\Support\VeolabVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UsuarioController extends BaseController
{
    protected string $table = 'ACCUSU';
    protected array $keys = [
        'delegacion' => 'DEL3COD',
        'codigo'     => 'USU1COD',
    ];
    protected ?string $inactiveField = 'USUBBAJ';
    protected array $searchFields = ['USUCNOM', 'USUCOBS'];

    // El código es el nombre de inicio de sesión: se indica siempre (como en
    // FichaUsuario), no se genera.
    protected bool $generatesCode = false;

    protected array $foreignKeys = [
        'perfil'   => 'int',
        'empleado' => 'int',
        'cliente'  => 'string',
    ];

    // es_conectado, sid_windows y fecha_ultimo_acceso los mantiene Veolab:
    // se leen pero no se escriben (no tienen regla de validación). La
    // contraseña (USUCCON) nunca se devuelve: 'contrasena' solo se escribe y
    // la respuesta lleva tiene_contrasena y fecha_contrasena.
    protected array $mapping = [
        'delegacion'              => 'DEL3COD',
        'codigo'                  => 'USU1COD',
        'nombre'                  => 'USUCNOM',
        'es_conectado'            => 'USUBCON',
        'idioma'                  => 'USUNIDI',
        'certificado'             => 'USUCCER',
        'usuario_windows'         => 'USUCWIN',
        'sid_windows'             => 'USUCSID',
        'ocultar_aviso_minimizar' => 'USUBOAP',
        'observaciones'           => 'USUCOBS',
        'tipo'                    => 'USUNTIP',
        'fecha_alta'              => 'USUDALT',
        'fecha_baja'              => 'USUDBAJ',
        'es_baja'                 => 'USUBBAJ',
        'fecha_ultimo_acceso'     => 'USUTULT',
        'fecha_contrasena'        => 'USUDCON',
        'perfil_delegacion'       => 'PER2DEL',
        'perfil_codigo'           => 'PER2COD',
        'empleado_delegacion'     => 'EMP2DEL',
        'empleado_codigo'         => 'EMP2COD',
        'cliente_delegacion'      => 'CLI2DEL',
        'cliente_codigo'          => 'CLI2COD',
        'abrir_tareas_al_iniciar' => 'USUBTAP',   // Veolab 3: abrir las tareas pendientes al iniciar sesión (T/F)
    ];

    /** Desde Veolab 3 (y con el script que crea la columna; ver prepareForDatabase). */
    protected array $since = [
        'abrir_tareas_al_iniciar' => VeolabVersion::V3,
    ];

    /** Tipos de usuario (USUNTIP; 2 = otro). */
    private const TIPO_EMPLEADO = 0;
    private const TIPO_CLIENTE = 1;

    /** La petición en curso es un alta (lo fija validateAdditionalCriteria). */
    private bool $creating = false;

    protected function rules(): array
    {
        return [
            'delegacion'              => 'nullable|string|max:10',
            // Sin puntos ni el carácter reservado ¶ (FichaUsuario.CamposValidos).
            'codigo'                  => ['nullable', 'string', 'max:15', 'not_regex:/[.¶]/u'],
            'nombre'                  => 'nullable|string|max:100',
            // Vacía o null quita la contraseña, como el botón de FichaUsuario.
            'contrasena'              => 'nullable|string|max:40',
            'idioma'                  => 'nullable|integer|min:0',
            'certificado'             => 'nullable|string|max:100',
            'usuario_windows'         => 'nullable|string|max:50',
            'ocultar_aviso_minimizar' => 'nullable|string|in:T,F|max:1',
            'observaciones'           => 'nullable|string',
            'tipo'                    => 'nullable|integer|in:0,1,2',
            'fecha_alta'              => 'nullable|date',
            'fecha_baja'              => 'nullable|date',
            'es_baja'                 => 'nullable|string|in:T,F|max:1',
            'perfil_delegacion'       => 'nullable|string|max:10',
            'perfil_codigo'           => 'nullable|integer',
            'empleado_delegacion'     => 'nullable|string|max:10',
            'empleado_codigo'         => 'nullable|integer',
            'cliente_delegacion'      => 'nullable|string|max:10',
            'cliente_codigo'          => 'nullable|string|max:15',
            'abrir_tareas_al_iniciar' => 'nullable|string|in:T,F|max:1',
        ];
    }

    /**
     * Además de lo de BaseController: en una base de Veolab 3 sin el script de
     * las tareas pendientes (ACCUSU.USUBTAP), el campo se trata como no
     * disponible.
     */
    protected function prepareForDatabase()
    {
        if ($unavailable = parent::prepareForDatabase()) {
            return $unavailable;
        }
        if ($this->supports('abrir_tareas_al_iniciar')) {
            try {
                $exists = Schema::connection('dynamic')->hasColumn('ACCUSU', 'USUBTAP');
            } catch (\Throwable) {
                $exists = false;
            }
            if (! $exists) {
                $this->unsupported['abrir_tareas_al_iniciar'] = VeolabVersion::V3;
                unset($this->mapping['abrir_tareas_al_iniciar']);
            }
        }

        return null;
    }

    protected function validateRelationships(array $data): void
    {
        if (! empty($data['delegacion'])) {
            $exists = DB::connection('dynamic')->table('ACCDEL')
                ->where('DEL1COD', $data['delegacion'])->exists();
            if (! $exists) {
                throw new BusinessRuleException('La delegación no existe');
            }
        }

        if (! empty($data['perfil_codigo'])) {
            $exists = DB::connection('dynamic')->table('ACCPER')
                ->where('DEL3COD', $data['perfil_delegacion'] ?? '')
                ->where('PER1COD', $data['perfil_codigo'])->exists();
            if (! $exists) {
                throw new BusinessRuleException('El perfil de usuario no existe');
            }
        }

        if (! empty($data['empleado_codigo'])) {
            $exists = DB::connection('dynamic')->table('GRHEMP')
                ->where('DEL3COD', $data['empleado_delegacion'] ?? '')
                ->where('EMP1COD', $data['empleado_codigo'])->exists();
            if (! $exists) {
                throw new BusinessRuleException('El empleado no existe');
            }
        }

        if (! empty($data['cliente_codigo'])) {
            $exists = DB::connection('dynamic')->table('SINCLI')
                ->where('DEL3COD', $data['cliente_delegacion'] ?? '')
                ->where('CLI1COD', $data['cliente_codigo'])->exists();
            if (! $exists) {
                throw new BusinessRuleException('El cliente no existe');
            }
        }
    }

    protected function validateAdditionalCriteria(array $data, array $keys = []): array
    {
        $isCreating = empty($keys);
        $this->creating = $isCreating;
        $before = null;

        if (isset($data['contrasena']) && $data['contrasena'] !== '') {
            if (! VeolabPassword::configured()) {
                throw new BusinessRuleException('La API no tiene configurado el cifrado de contraseñas de Veolab');
            }
            if (! VeolabPassword::secure($data['contrasena'])) {
                throw new BusinessRuleException('La contraseña no es segura: debe tener al menos 8 caracteres con mayúsculas, minúsculas, números y algún símbolo');
            }
        }

        if ($isCreating) {
            $data['delegacion'] = $data['delegacion'] ?? '';
            if (trim((string) ($data['codigo'] ?? '')) === '') {
                throw new BusinessRuleException('El código del usuario es obligatorio');
            }
            if (trim((string) ($data['nombre'] ?? '')) === '') {
                throw new BusinessRuleException('El nombre del usuario es obligatorio');
            }
            $delegation = $data['delegacion'];
            $code = $data['codigo'];

            $exists = DB::connection('dynamic')->table('ACCUSU')
                ->where('DEL3COD', $delegation)->where('USU1COD', $code)->exists();
            if ($exists) {
                throw new BusinessRuleException('El código del usuario ya está en uso');
            }
        } else {
            $delegation = $keys['delegacion'] ?? '';
            $code = $keys['codigo'] ?? null;
            if (array_key_exists('nombre', $data) && trim((string) $data['nombre']) === '') {
                throw new BusinessRuleException('El nombre del usuario es obligatorio');
            }
            $before = DB::connection('dynamic')->table('ACCUSU')
                ->where('DEL3COD', $delegation)->where('USU1COD', $code)->first();
        }

        // Nombre único en la delegación del usuario y en la común (''), como FichaUsuario.
        if (! empty($data['nombre'])) {
            $query = DB::connection('dynamic')->table('ACCUSU')
                ->where('USUCNOM', $data['nombre'])
                ->whereIn('DEL3COD', array_unique(['', $delegation]));
            if (! $isCreating) {
                $query->where(function ($q) use ($code, $delegation) {
                    $q->where('USU1COD', '!=', $code)->orWhere('DEL3COD', '!=', $delegation);
                });
            }
            if ($query->exists()) {
                throw new BusinessRuleException('El nombre del usuario ya está en uso');
            }
        }

        if ($isCreating) {
            $data['tipo'] = $data['tipo'] ?? self::TIPO_EMPLEADO;
            $data['fecha_alta'] = $data['fecha_alta'] ?? date('Y-m-d 00:00:00');
        }

        // Como FichaUsuario: el empleado solo se guarda en usuarios de tipo
        // empleado y el cliente solo en los de tipo cliente.
        $type = (int) ($data['tipo'] ?? $before->USUNTIP ?? self::TIPO_EMPLEADO);
        if ($type !== self::TIPO_EMPLEADO) {
            if (! empty($data['empleado_codigo'])) {
                throw new BusinessRuleException('Solo los usuarios de tipo empleado pueden tener empleado');
            }
            $data['empleado_delegacion'] = null;
            $data['empleado_codigo'] = null;
        }
        if ($type !== self::TIPO_CLIENTE) {
            if (! empty($data['cliente_codigo'])) {
                throw new BusinessRuleException('Solo los usuarios de tipo cliente pueden tener cliente');
            }
            $data['cliente_delegacion'] = null;
            $data['cliente_codigo'] = null;
        }

        // Baja: la marca y la fecha van juntas (T con fecha, F sin ella).
        if (($data['es_baja'] ?? null) === 'T') {
            $data['fecha_baja'] = $data['fecha_baja'] ?? $before->USUDBAJ ?? date('Y-m-d 00:00:00');
        } elseif (($data['es_baja'] ?? null) === 'F') {
            $data['fecha_baja'] = null;
        } else {
            unset($data['es_baja']);
            if (array_key_exists('fecha_baja', $data)) {
                $data['es_baja'] = empty($data['fecha_baja']) ? 'F' : 'T';
            } elseif ($isCreating) {
                $data['es_baja'] = 'F';
            }
        }

        // 24-12-2026: como FichaUsuario.GestionUsuariosProtegida, si con lo que
        // se graba deja de poder gestionar usuarios (baja, tipo cliente o
        // perfil sin escritura en Usuarios) debe quedar otro que pueda.
        if (! $isCreating && $before
            && array_intersect_key($data, array_flip(['es_baja', 'tipo', 'perfil_delegacion', 'perfil_codigo']))) {
            $inactive = ($data['es_baja'] ?? $before->USUBBAJ ?? 'F') === 'T';
            $profileDelegation = array_key_exists('perfil_delegacion', $data)
                ? (string) $data['perfil_delegacion'] : (string) ($before->PER2DEL ?? '');
            $profileCode = array_key_exists('perfil_codigo', $data)
                ? (int) $data['perfil_codigo'] : (int) ($before->PER2COD ?? 0);
            if ($inactive || $type === self::TIPO_CLIENTE
                || ! $this->profileManagesUsers($profileDelegation, $profileCode)) {
                $this->protectUserManagement((string) $delegation, (string) $code);
            }
        }

        // El SID es el de la cuenta de Windows anterior: si la cuenta cambia
        // se vacía (Veolab lo vuelve a tomar al iniciar sesión con ella).
        if (array_key_exists('usuario_windows', $data)
            && ($isCreating || (string) $data['usuario_windows'] !== (string) ($before->USUCWIN ?? ''))) {
            $data['sid_windows'] = '';
        }

        return $data;
    }

    /**
     * Contraseña: se graba aparte para no exponerla ni auditar su valor. Como
     * FichaUsuario: con VeolabPassword::make (hash en bases 3.0, ENC_Encripta
     * en las anteriores) o vacía, USUDCON = hoy y sin contraseña temporal de
     * la web; en un alta sin contraseña también se fija la fecha. Al
     * modificarla se audita el campo ACCUSUUSUCCON sin valores.
     */
    protected function updateAdditionalData(array $data, array $keys): array
    {
        $given = array_key_exists('contrasena', $data);
        if (! $given && ! $this->creating) {
            return $data;
        }

        $plain = (string) ($data['contrasena'] ?? '');
        $values = [
            'USUCCON' => VeolabPassword::make($plain),
            'USUDCON' => date('Y-m-d 00:00:00'),
        ];
        if (VeolabPassword::hashed()) {
            // La temporal de la web solo existe desde la base de datos 3.0
            $values['USUCTMP'] = null;
            $values['USUTTMP'] = null;
        }
        DB::connection('dynamic')->table('ACCUSU')
            ->where('DEL3COD', $keys['delegacion'] ?? '')->where('USU1COD', $keys['codigo'])
            ->update($values);

        if ($given && ! $this->creating) {
            $row = VeolabCodes::format($this->table, (string) $keys['codigo'], (string) ($keys['delegacion'] ?? ''));
            // Sin otros campos el BaseController no registra el suceso de fila.
            if (! array_intersect_key($data, $this->mapping)) {
                VeolabAudit::record(VeolabAudit::MODIFICACION_FILA, $this->table, $row);
            }
            if (VeolabAudit::enabled(VeolabAudit::MODIFICACION_CAMPO)) {
                VeolabAudit::record(VeolabAudit::MODIFICACION_CAMPO, $this->table, $row, $this->table.'USUCCON');
            }
        }

        return $data;
    }

    /** tiene_contrasena (T/F) de cada usuario, sin devolver la contraseña. */
    protected function appendRelatedData(array $rows): array
    {
        if (! $rows) {
            return $rows;
        }

        $query = DB::connection('dynamic')->table('ACCUSU');
        $query->where(function ($q) use ($rows) {
            foreach ($rows as $row) {
                $q->orWhere(fn ($w) => $w->where('DEL3COD', $row['delegacion'] ?? '')->where('USU1COD', $row['codigo']));
            }
        });
        $withPassword = [];
        foreach ($query->get(['DEL3COD', 'USU1COD', 'USUCCON']) as $user) {
            $withPassword[$user->DEL3COD.'|'.$user->USU1COD] = (string) $user->USUCCON !== '';
        }

        foreach ($rows as &$row) {
            $row['tiene_contrasena'] = ($withPassword[($row['delegacion'] ?? '').'|'.$row['codigo']] ?? false) ? 'T' : 'F';
        }

        return $rows;
    }

    protected function validateBeforeDelete(array $keys): void
    {
        $delegation = $keys['delegacion'] ?? '';
        $code = $keys['codigo'] ?? null;

        // 24-12-2026: debe quedar alguien que pueda gestionar usuarios
        // (Usuarios.QuedanGestoresUsuarios).
        $this->protectUserManagement((string) $delegation, (string) $code);

        $references = [
            ['DOCVER', 'está siendo referenciado en alguna versión de documento'],
            ['ALMMOV', 'está siendo referenciado en algún movimiento de inventario'],
            ['LABINF', 'está siendo referenciado en algún informe'],
            ['LABFIR', 'está siendo referenciado en alguna firma'],
        ];
        foreach ($references as [$table, $reason]) {
            $used = DB::connection('dynamic')->table($table)
                ->where('USU2DEL', $delegation)->where('USU2COD', $code)->exists();
            if ($used) {
                throw new BusinessRuleException("El usuario no puede ser eliminado porque {$reason}");
            }
        }

        // 24-12-2026: el resto de SES_UsuarioBorrable (Sesiones.bas). Son tablas
        // de Veolab 3 (no existen en una base 2.4): se miran por versión y solo
        // si la base tiene la columna. Prefijo USU2 = quien lo registró; USV2 y
        // USR2 = quien verificó, decidió o es responsable.
        if (VeolabVersion::isV3()) {
            $referencesV3 = [
                ['LABSOL', 'USU2', 'está siendo referenciado en alguna solicitud'],
                ['LABBON', 'USU2', 'está siendo referenciado en algún bono'],
                ['CLISEG', 'USU2', 'está siendo referenciado en algún seguimiento comercial'],
                ['ALMPED', 'USU2', 'está siendo referenciado en algún pedido'],
                ['ALMALB', 'USU2', 'está siendo referenciado en alguna entrega'],
                ['SINEVA', 'USU2', 'está siendo referenciado en alguna evaluación de proveedor'],
                ['CALINC', 'USU2', 'está siendo referenciado en alguna incidencia de calidad'],
                ['CALAUI', 'USU2', 'está siendo referenciado en alguna auditoría'],
                ['CALEAP', 'USU2', 'está siendo referenciado en algún ensayo de aptitud'],
                ['CALRDI', 'USU2', 'está siendo referenciado en alguna revisión por la dirección'],
                ['LABETI', 'USU2', 'está siendo referenciado en alguna etiqueta'],
                ['LABRMU', 'USU2', 'está siendo referenciado en el historial de muestreo'],
                ['ALMALB', 'USV2', 'verificó alguna entrega'],
                ['LABSOL', 'USR2', 'decidió alguna solicitud'],
                ['CLISEG', 'USR2', 'es responsable de algún seguimiento comercial'],
            ];
            foreach ($referencesV3 as [$table, $prefix, $reason]) {
                if (! VeolabEsquema::tieneColumna($table, $prefix.'COD')) {
                    continue;
                }
                $used = DB::connection('dynamic')->table($table)
                    ->where($prefix.'DEL', $delegation)->where($prefix.'COD', $code)->exists();
                if ($used) {
                    throw new BusinessRuleException("El usuario no puede ser eliminado porque {$reason}");
                }
            }
        }

        // 24-12-2026: tampoco el dueño de eventos de agenda de planificaciones
        // (los que llevan PLO2COD): se borrarían con él. Sus eventos personales no
        // lo impiden. Solo en Veolab 3: el 2.4 no lo comprueba (26-12-2026).
        $used = VeolabVersion::isV3() && DB::connection('dynamic')->table('AGEAGE')
            ->where('USU3DEL', $delegation)->where('USU3COD', $code)->where('PLO2COD', '>', 0)->exists();
        if ($used) {
            throw new BusinessRuleException('El usuario no puede ser eliminado porque es el dueño de eventos de agenda de alguna planificación');
        }
    }

    /**
     * Usuarios activos (no de baja ni de tipo cliente) cuyo perfil tiene
     * acceso y escritura en la gestión de usuarios (ACC_USU), con la misma
     * consulta que SES_ContarGestoresUsuarios (24-12-2026). Devuelve
     * [los demás, 1 si el indicado es uno de ellos]; sin distinguir mayúsculas.
     */
    private function countUserManagers(string $delegation, string $code): array
    {
        $rows = DB::connection('dynamic')->table('ACCPYF')
            ->join('ACCUSU', function ($join) {
                $join->on('ACCUSU.PER2DEL', '=', 'ACCPYF.DEL3COD')->on('ACCUSU.PER2COD', '=', 'ACCPYF.PER3COD');
            })
            ->where('ACCPYF.FUN3COD', 'ACC_USU')
            ->where(function ($q) {
                $q->where('ACCUSU.USUBBAJ', '<>', 'T')->orWhereNull('ACCUSU.USUBBAJ');
            })
            ->get(['ACCUSU.DEL3COD', 'ACCUSU.USU1COD', 'ACCUSU.USUNTIP', 'ACCPYF.PYFNACC']);

        $others = 0;
        $own = 0;
        foreach ($rows as $row) {
            if (((int) $row->PYFNACC & VeolabPermissions::GRUPO) !== VeolabPermissions::GRUPO
                || (int) $row->USUNTIP === self::TIPO_CLIENTE) {
                continue;
            }
            if (mb_strtolower((string) $row->DEL3COD) === mb_strtolower($delegation)
                && mb_strtolower((string) $row->USU1COD) === mb_strtolower($code)) {
                $own++;
            } else {
                $others++;
            }
        }

        return [$others, $own];
    }

    /** ¿Tiene el perfil acceso y escritura en la gestión de usuarios? (SES_PerfilGestionaUsuarios, 24-12-2026) */
    private function profileManagesUsers(string $delegation, int $profile): bool
    {
        if ($profile === 0) {
            return false;
        }
        $access = (int) DB::connection('dynamic')->table('ACCPYF')
            ->where('DEL3COD', $delegation)->where('PER3COD', $profile)
            ->where('FUN3COD', 'ACC_USU')->value('PYFNACC');

        return ($access & VeolabPermissions::GRUPO) === VeolabPermissions::GRUPO;
    }

    /**
     * No se puede dejar la base sin ningún usuario activo con escritura en la
     * gestión de usuarios: se rechaza si el indicado puede hoy y es el último
     * (Usuarios.QuedanGestoresUsuarios, FichaUsuario.GestionUsuariosProtegida; 24-12-2026).
     */
    private function protectUserManagement(string $delegation, string $code): void
    {
        [$others, $own] = $this->countUserManagers($delegation, $code);
        if ($others === 0 && $own > 0) {
            throw new BusinessRuleException('No se puede dejar la base de datos sin ningún usuario activo que pueda gestionar los usuarios');
        }
    }

    protected function deleteRelatedRecords(array $keys): void
    {
        $delegation = $keys['delegacion'] ?? '';
        $code = $keys['codigo'] ?? null;

        DB::connection('dynamic')->table('ACCUYV')
            ->where('DEL3COD', $delegation)->where('USU3COD', $code)->delete();

        // 24-12-2026: conexiones de licencia del usuario (ACCCNX, Veolab 3), como SES_BorrarUsuariosBD
        if (VeolabVersion::isV3() && VeolabEsquema::tieneTabla('ACCCNX')) {
            DB::connection('dynamic')->table('ACCCNX')
                ->where('USU2DEL', $delegation)->where('USU2COD', $code)->delete();
        }

        DB::connection('dynamic')->table('ACCSES')
            ->where('DEL3COD', $delegation)->where('USU2COD', $code)->delete();

        DB::connection('dynamic')->table('ACCAVI')
            ->where('USU2DEL', $delegation)->where('USU2COD', $code)->delete();

        // 24-12-2026: también los avisos a otros usuarios de los eventos de agenda
        // del usuario, que se borran más abajo (quedaban sin evento)
        DB::connection('dynamic')->table('ACCAVI')
            ->where('AGE2DEL', $delegation)->where('AGE2USU', $code)->delete();

        DB::connection('dynamic')->table('ACCNOT')
            ->where('USU2DEL', $delegation)->where('USU2COD', $code)->delete();

        // Tareas manuales asignadas al usuario (Veolab 3.1); las que encargó a otros se quedan: son de su asignado
        if (\App\Support\VeolabEsquema::tieneTabla('ACCTMA')) {
            DB::connection('dynamic')->table('ACCTMA')
                ->where('USU2DEL', $delegation)->where('USU2COD', $code)->delete();
        }

        DB::connection('dynamic')->table('ACCFIR')
            ->where('DEL3COD', $delegation)->where('USU3COD', $code)->delete();

        DB::connection('dynamic')->table('AGEAGE')
            ->where('USU3DEL', $delegation)->where('USU3COD', $code)->delete();

        DB::connection('dynamic')->table('AGEFEC')
            ->where('USU3DEL', $delegation)->where('USU3COD', $code)->delete();

        DB::connection('dynamic')->table('AGEASI')
            ->where('USU3DEL', $delegation)->where('USU3COD', $code)->delete();

        DB::connection('dynamic')->table('AGEASI')
            ->where('USA3DEL', $delegation)->where('USA3COD', $code)->delete();
    }
}
