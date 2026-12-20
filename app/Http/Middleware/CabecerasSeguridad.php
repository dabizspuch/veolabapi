<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad de todas las respuestas de la API: el navegador no adivina el tipo
 * (nosniff), ninguna página la enmarca y no se envía la dirección a otros sitios. Las respuestas
 * JSON de Veolab Web llevan datos personales: no se guardan en ninguna caché. No sustituye la
 * CSP que ya traiga una respuesta (los documentos llevan la suya, con sandbox).
 * Se aplica a toda la aplicación (también /sanctum/csrf-cookie).
 */
class CabecerasSeguridad
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);
        $cabeceras = $respuesta->headers;

        $cabeceras->set('X-Content-Type-Options', 'nosniff');
        $cabeceras->set('X-Frame-Options', 'DENY');
        $cabeceras->set('Referrer-Policy', 'no-referrer');
        // Solo en JSON: a un PDF abierto en una pestaña, una CSP cerrada le puede impedir mostrarse
        $json = str_contains((string) $cabeceras->get('Content-Type'), 'json');
        if ($json && ! $cabeceras->has('Content-Security-Policy')) {
            $cabeceras->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        }
        if ($request->isSecure()) {
            $cabeceras->set('Strict-Transport-Security', 'max-age=31536000');
        }
        if ($json && $request->is('api/web/*')) {
            $cabeceras->set('Cache-Control', 'no-store, private');
        }

        return $respuesta;
    }
}
