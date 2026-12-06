<?php

namespace App\Support;

use App\Models\User;
use App\Models\WebUsuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comprobaciones y datos de una cuenta de Veolab Web en su laboratorio.
 *
 * Una cuenta solo puede entrar si están activos la cuenta, el servicio
 * contratado por el laboratorio (VeolabServicioWeb, en la aplicación de
 * licencias de SPUCH) y el módulo WEB de Veolab (ACCMOD), y si su
 * usuario de Veolab existe y no está de baja. Se comprueba al entrar y en
 * cada petición, para que una baja en Veolab corte el acceso en el momento.
 *
 * Desde Veolab 3 el usuario tiene email (ACCUSU.USUCEMA): manda el de
 * Veolab. Una cuenta cuyo usuario tiene ahora otro email deja de valer, y la
 * cuenta se crea o se cambia sola al pedir un enlace con el email nuevo
 * (localizarPorEmail).
 */
class VeolabWebUser
{
    /** ¿Tiene ACCUSU la columna USUCEMA (Veolab 3)? Caché por BD durante la petición. */
    private static array $conEmail = [];

    /**
     * Conecta 'dynamic' a la BD del laboratorio y devuelve la fila ACCUSU del
     * usuario si la cuenta puede usar la web; null si no.
     */
    public static function comprobar(WebUsuario $cuenta): ?object
    {
        $laboratorio = $cuenta->laboratorio;
        if (! $cuenta->activo || ! $laboratorio) {
            return null;
        }

        VeolabTenant::conectar($laboratorio->name);
        if (! self::moduloWeb() || ! VeolabServicioWeb::contratado($laboratorio->name)) {
            return null;
        }

        $columnas = ['DEL3COD', 'USU1COD', 'USUCNOM', 'USUNTIP', 'USUNIDI', 'USUBBAJ',
            'PER2DEL', 'PER2COD', 'EMP2DEL', 'EMP2COD', 'CLI2DEL', 'CLI2COD'];
        $conEmail = self::conEmail($laboratorio->name);
        if ($conEmail) {
            $columnas[] = 'USUCEMA';
        }
        $usuario = DB::connection('dynamic')->table('ACCUSU')
            ->where('DEL3COD', $cuenta->usuario_delegacion)
            ->where('USU1COD', $cuenta->usuario_codigo)
            ->first($columnas);
        if (! $usuario || $usuario->USUBBAJ === 'T') {
            return null;
        }
        // Si el laboratorio le ha puesto otro email en Veolab, el de esta cuenta ya no vale
        $email = $conEmail ? self::normalizar((string) $usuario->USUCEMA) : '';
        if ($email !== '' && $email !== $cuenta->email) {
            return null;
        }

        return $usuario;
    }

    /**
     * Alta automática: busca el email en ACCUSU.USUCEMA de los laboratorios
     * con el módulo WEB y Veolab Web contratado. Si corresponde a un único usuario de Veolab sin
     * baja, crea su cuenta web (sin contraseña: entrará con el enlace) o, si
     * ese usuario ya tenía una con otro email, se lo cambia. Null si no hay
     * ninguno o hay varios (email repetido: lo resuelve el laboratorio).
     */
    public static function localizarPorEmail(string $email): ?WebUsuario
    {
        $email = self::normalizar($email);
        if ($email === '') {
            return null;
        }

        $encontrados = [];
        foreach (User::orderBy('id')->get() as $laboratorio) {
            try {
                VeolabTenant::conectar($laboratorio->name);
                if (! self::conEmail($laboratorio->name) || ! self::moduloWeb()) {
                    continue;
                }
                $filas = DB::connection('dynamic')->table('ACCUSU')
                    ->whereRaw('LOWER(TRIM(USUCEMA)) = ?', [$email])
                    ->where(fn ($q) => $q->whereNull('USUBBAJ')->orWhere('USUBBAJ', '<>', 'T'))
                    ->get(['DEL3COD', 'USU1COD']);
                // El servicio se consulta solo donde está el email: es una petición a spuch.com
                if ($filas->isNotEmpty() && ! VeolabServicioWeb::contratado($laboratorio->name)) {
                    continue;
                }
            } catch (\Throwable $e) {
                ServerError::log('web alta por email '.$laboratorio->name, $e);

                continue;
            }
            foreach ($filas as $fila) {
                $encontrados[] = [$laboratorio, (string) $fila->DEL3COD, (string) $fila->USU1COD];
            }
        }

        if (count($encontrados) !== 1) {
            if (count($encontrados) > 1) {
                ServerError::log('web alta por email', new \RuntimeException(
                    'El email está en '.count($encontrados).' usuarios de Veolab: no se crea la cuenta'));
            }

            return null;
        }

        [$laboratorio, $delegacion, $codigo] = $encontrados[0];
        $cuenta = WebUsuario::where('laboratorio_id', $laboratorio->id)
            ->where('usuario_delegacion', $delegacion)->where('usuario_codigo', $codigo)->first()
            ?? new WebUsuario([
                'laboratorio_id'     => $laboratorio->id,
                'usuario_delegacion' => $delegacion,
                'usuario_codigo'     => $codigo,
                'activo'             => true,
            ]);
        $cuenta->email = $email;
        $cuenta->save();

        return $cuenta;
    }

    /** Respuesta de GET /api/web/me (y del login): lo que necesita la web. */
    public static function datos(WebUsuario $cuenta, object $usuario): array
    {
        $db = DB::connection('dynamic');

        $delegacion = $db->table('ACCDEL')->where('DEL1COD', $usuario->DEL3COD)->value('DELCNOM');

        $permisos = [];
        if ($usuario->PER2COD !== null) {
            foreach (VeolabPermissions::values((string) $usuario->PER2DEL, (int) $usuario->PER2COD) as $funcion => $valor) {
                $acceso = VeolabPermissions::access($valor);
                if ($acceso !== null) {
                    $permisos[$funcion] = $acceso;
                }
            }
        }

        return [
            'email'             => $cuenta->email,
            'nombre'            => (string) ($usuario->USUCNOM ?: $usuario->USU1COD),
            'laboratorio'       => $cuenta->laboratorio->name,
            'delegacion'        => ['codigo' => (string) $usuario->DEL3COD, 'nombre' => (string) ($delegacion ?? '')],
            'tipo'              => match ((int) $usuario->USUNTIP) {
                1       => 'cliente',
                2       => 'otro',
                default => 'empleado',
            },
            'permisos'          => (object) $permisos,
            'tiene_contrasena'  => $cuenta->password !== null,
            // Avisos de informes nuevos: solo para clientes (push null si el servidor no lo tiene)
            'avisos'            => (int) $usuario->USUNTIP === 1 ? [
                'email'             => $cuenta->avisos_email,
                'email_laboratorio' => (bool) $cuenta->laboratorio->web_avisos_email,
                'push'              => VeolabWebAvisos::clavePublica(),
            ] : null,
            // Fichas del inicio que ha elegido ({fichas, conocidas}) o null, las de por defecto
            'inicio'            => $cuenta->inicio,
        ];
    }

    /** Olvida las cachés por BD (tests). */
    public static function reiniciar(): void
    {
        self::$conEmail = [];
    }

    private static function moduloWeb(): bool
    {
        return DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'WEB')->where('MODBACT', 'T')->exists();
    }

    private static function conEmail(string $database): bool
    {
        return self::$conEmail[$database] ??= Schema::connection('dynamic')->hasColumn('ACCUSU', 'USUCEMA');
    }

    private static function normalizar(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
