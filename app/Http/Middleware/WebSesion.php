<?php

namespace App\Http\Middleware;

use App\Models\WebUsuario;
use App\Support\ServerError;
use App\Support\VeolabConnections;
use App\Support\VeolabWebRegistro;
use App\Support\VeolabWebUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Rutas de Veolab Web con sesión iniciada: exige la cookie de sesión de una
 * cuenta web, conecta con la BD de su laboratorio y comprueba en cada
 * petición que la cuenta sigue pudiendo entrar. Si no, cierra la sesión.
 *
 * También mantiene su conexión en ACCCNX (licencias, como Veolab 3): la abre
 * si la sesión no la tiene (por ejemplo, al volver con «Mantener la sesión
 * iniciada»), anota el latido como mucho una vez por minuto y cierra la
 * sesión si un administrador la ha liberado o si no quedan licencias.
 *
 * Con la conexión abre también, si falta, su sesión en el registro de cambios
 * de Veolab (VeolabWebRegistro).
 *
 * Cambiar la contraseña cierra las demás sesiones de la cuenta: cada sesión guarda una huella de
 * la contraseña con la que se abrió y deja de valer si ya no coincide.
 *
 * Deja en la petición:
 *  - web_cuenta:  la cuenta (WebUsuario)
 *  - web_usuario: su fila de ACCUSU (perfil, tipo, cliente, empleado)
 */
class WebSesion
{
    public const SIN_LICENCIAS = 'No quedan licencias libres en el laboratorio';

    private const CLAVE = 'web_conexion';

    private const HUELLA = 'web_clave';

    public function handle(Request $request, Closure $next)
    {
        $guard = Auth::guard('web_usuario');
        $cuenta = $request->hasSession() ? $guard->user() : null;
        if (! $cuenta instanceof WebUsuario) {
            return response()->json(['message' => 'No autenticado'], 401);
        }

        try {
            $usuario = VeolabWebUser::comprobar($cuenta);
            $error = ! self::claveVigente($request, $cuenta) ? 'La sesión se ha cerrado porque la contraseña ha cambiado'
                : ($usuario ? $this->mantenerConexion($request, $cuenta, $usuario) : 'No autenticado');
        } catch (\Exception $e) {
            if ($request->routeIs('web.logout')) {
                // Salir no depende de la BD del laboratorio: la sesión se cierra igualmente. Su
                // conexión de ACCCNX caduca sola y la sesión del registro queda sin hora de salida
                ServerError::log('web logout sin BD '.$cuenta->laboratorio?->name, $e);
                $guard->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->noContent();
            }

            return ServerError::response('web conexión BD '.$cuenta->laboratorio?->name, $e, 'No se ha podido conectar con la base de datos del laboratorio');
        }

        if ($error !== null) {
            if ($usuario) {
                VeolabWebRegistro::cerrar($request, $cuenta->laboratorio->name);
                self::cerrarConexion($request, $cuenta->laboratorio->name);
            }
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $error === self::SIN_LICENCIAS
                ? response()->json(['message' => $error, 'codigo' => 'sin_licencias'], 403)
                : response()->json(['message' => $error], 401);
        }

        $request->attributes->set('web_cuenta', $cuenta);
        $request->attributes->set('web_usuario', $usuario);
        VeolabWebRegistro::abrir($request, $cuenta, $usuario, self::conexionGuardada($request));

        return $next($request);
    }

    /** Guarda en la sesión la huella de la contraseña actual de la cuenta. */
    public static function guardarHuella(Request $request, WebUsuario $cuenta): void
    {
        $request->session()->put(self::HUELLA, self::huella($cuenta));
    }

    /** ¿Sigue siendo la contraseña con la que se abrió la sesión? Una sesión sin huella la toma ahora. */
    private static function claveVigente(Request $request, WebUsuario $cuenta): bool
    {
        $guardada = $request->session()->get(self::HUELLA);
        if (! is_string($guardada)) {
            self::guardarHuella($request, $cuenta);

            return true;
        }

        return hash_equals($guardada, self::huella($cuenta));
    }

    private static function huella(WebUsuario $cuenta): string
    {
        return hash_hmac('sha256', (string) $cuenta->getAuthPassword(), (string) config('app.key'));
    }

    /** Abre la conexión si falta y anota el latido. Devuelve el error que cierra la sesión, o null. */
    private function mantenerConexion(Request $request, WebUsuario $cuenta, object $usuario): ?string
    {
        $bd = $cuenta->laboratorio->name;
        $guardada = $request->session()->get(self::CLAVE);

        if (! is_array($guardada) || ($guardada['bd'] ?? null) !== $bd) {
            $id = self::abrirConexion($request, $cuenta, $usuario);
            if ($id === null) {
                return self::SIN_LICENCIAS;
            }
            self::guardarConexion($request, $cuenta, $id);

            return null;
        }

        if (now()->getTimestamp() - \Illuminate\Support\Carbon::parse((string) $guardada['latido'])->getTimestamp() < VeolabConnections::SEGUNDOS_LATIDO) {
            return null;
        }
        $id = VeolabConnections::latido($bd, (int) $guardada['id'], (string) $guardada['latido'], $usuario,
            self::equipo($request), self::token($cuenta));
        if ($id === null) {
            // Liberada por un administrador en Gestión de licencias
            return 'No autenticado';
        }
        self::guardarConexion($request, $cuenta, $id);

        return null;
    }

    /** Registra la conexión del usuario (null si no quedan licencias). La BD ya está conectada. */
    public static function abrirConexion(Request $request, WebUsuario $cuenta, object $usuario): ?int
    {
        return VeolabConnections::abrir($cuenta->laboratorio->name, $usuario, self::equipo($request), self::token($cuenta));
    }

    public static function guardarConexion(Request $request, WebUsuario $cuenta, int $id): void
    {
        $request->session()->put(self::CLAVE, [
            'bd' => $cuenta->laboratorio->name, 'id' => $id, 'latido' => VeolabConnections::ahora(),
        ]);
    }

    /** Fila de ACCCNX de esta sesión (o null). */
    private static function conexionGuardada(Request $request): ?int
    {
        $guardada = $request->session()->get(self::CLAVE);

        return is_array($guardada) && isset($guardada['id']) ? (int) $guardada['id'] : null;
    }

    /**
     * Borra la conexión de esta sesión, si la hay (al salir o al cambiar de sesión).
     * Solo si es del laboratorio al que está conectada la BD ($bd): una conexión de
     * otro laboratorio no se puede borrar aquí y caduca sola.
     */
    public static function cerrarConexion(Request $request, string $bd): void
    {
        $guardada = $request->hasSession() ? $request->session()->pull(self::CLAVE) : null;
        if (is_array($guardada) && ($guardada['bd'] ?? null) === $bd && isset($guardada['id'])) {
            try {
                VeolabConnections::cerrar((string) $guardada['bd'], (int) $guardada['id']);
            } catch (\Exception $e) {
                // Si no se puede borrar, caduca sola en MINUTOS_CADUCIDAD
                ServerError::log('web cerrar conexión ACCCNX', $e);
            }
        }
    }

    /** Navegador, para «Equipo o navegador» en Gestión de licencias. */
    private static function equipo(Request $request): string
    {
        return 'Veolab Web · '.mb_substr((string) $request->userAgent(), 0, 230);
    }

    /** Identifica la cuenta web en CNXCTOK (sin secretos: no es el identificador de la sesión). */
    private static function token(WebUsuario $cuenta): string
    {
        return 'web:'.$cuenta->id;
    }
}
