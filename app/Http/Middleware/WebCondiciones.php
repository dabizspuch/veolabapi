<?php

namespace App\Http\Middleware;

use App\Support\VeolabWebUser;
use Closure;
use Illuminate\Http\Request;

/**
 * Veolab Web: sin aceptar la versión vigente de las condiciones de uso no se
 * pueden usar los datos. Va después de WebSesion y deja fuera las rutas de la
 * propia sesión (me, logout, contraseña y la aceptación).
 */
class WebCondiciones
{
    public function handle(Request $request, Closure $next)
    {
        if (! VeolabWebUser::condicionesAceptadas($request->attributes->get('web_cuenta'))) {
            return response()->json([
                'message' => 'Hay que aceptar las condiciones de uso',
                'codigo'  => 'condiciones',
            ], 403);
        }

        return $next($request);
    }
}
