<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ServerError;
use App\Support\VeolabTenant;
use Closure;

class SetClientDatabase
{
    public function handle($request, Closure $next)
    {
        $user = $request->user();

        // Las rutas v2 son solo para el token del laboratorio, que da acceso
        // total. Las sesiones de Veolab Web nunca llegan aquí (sanctum.guard
        // vacío), pero si algún día lo hicieran, se rechazan.
        if ($user && ! $user instanceof User) {
            return response()->json(['message' => 'No autenticado'], 401);
        }

        if ($user) {
            // El nombre del laboratorio es el nombre de su base de datos
            try {
                VeolabTenant::conectar($user->name);
            } catch (\Exception $e) {
                return ServerError::response('v2 conexión BD '.$user->name, $e, 'No se ha podido conectar con la base de datos del laboratorio');
            }
        }

        return $next($request);
    }
}
