<?php

namespace App\Http\Middleware;

use App\Models\WebUsuario;
use App\Support\ServerError;
use App\Support\VeolabWebUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Rutas de Veolab Web con sesión iniciada: exige la cookie de sesión de una
 * cuenta web, conecta con la BD de su laboratorio y comprueba en cada
 * petición que la cuenta sigue pudiendo entrar. Si no, cierra la sesión.
 *
 * Deja en la petición:
 *  - web_cuenta:  la cuenta (WebUsuario)
 *  - web_usuario: su fila de ACCUSU (perfil, tipo, cliente, empleado)
 */
class WebSesion
{
    public function handle(Request $request, Closure $next)
    {
        $guard = Auth::guard('web_usuario');
        $cuenta = $request->hasSession() ? $guard->user() : null;
        if (! $cuenta instanceof WebUsuario) {
            return response()->json(['message' => 'No autenticado'], 401);
        }

        try {
            $usuario = VeolabWebUser::comprobar($cuenta);
        } catch (\Exception $e) {
            return ServerError::response('web conexión BD '.$cuenta->laboratorio?->name, $e, 'No se ha podido conectar con la base de datos del laboratorio');
        }

        if (! $usuario) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'No autenticado'], 401);
        }

        $request->attributes->set('web_cuenta', $cuenta);
        $request->attributes->set('web_usuario', $usuario);

        return $next($request);
    }
}
