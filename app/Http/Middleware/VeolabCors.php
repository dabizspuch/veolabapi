<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\HandleCors;

/**
 * CORS de la API (config/cors.php): las rutas de Veolab Web, la tienda y Sanctum solo admiten el
 * origen de Veolab Web (con credenciales); las rutas con token del laboratorio («abiertas») siguen
 * admitiendo cualquier origen, sin credenciales, como el valor por defecto de Laravel.
 */
class VeolabCors extends HandleCors
{
    public function handle($request, Closure $next)
    {
        foreach (static::$skipCallbacks as $callback) {
            if ($callback($request)) {
                return $next($request);
            }
        }
        if (! $this->hasMatchingPath($request)) {
            return $next($request);
        }

        $opciones = (array) $this->container['config']->get('cors', []);
        foreach ((array) ($opciones['abiertas'] ?? []) as $ruta) {
            if ($request->is($ruta)) {
                $opciones['allowed_origins'] = ['*'];
                $opciones['supports_credentials'] = false;
                break;
            }
        }
        unset($opciones['abiertas'], $opciones['paths']);
        $this->cors->setOptions($opciones);

        if ($this->cors->isPreflightRequest($request)) {
            $respuesta = $this->cors->handlePreflightRequest($request);
            $this->cors->varyHeader($respuesta, 'Access-Control-Request-Method');

            return $respuesta;
        }

        $respuesta = $next($request);
        if ($request->getMethod() === 'OPTIONS') {
            $this->cors->varyHeader($respuesta, 'Access-Control-Request-Method');
        }

        return $this->cors->addActualRequestHeaders($respuesta, $request);
    }
}
