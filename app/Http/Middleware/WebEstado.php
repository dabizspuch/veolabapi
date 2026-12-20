<?php

namespace App\Http\Middleware;

use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/**
 * Veolab Web: la sesión por cookie de Sanctum, que solo se activa si la petición
 * llega con Origin o Referer de SANCTUM_STATEFUL_DOMAINS. Las lecturas de /api/web
 * (GET y HEAD) la activan también sin ellos: «Ver PDF» o un documento abiertos en
 * otra pestaña, recargados, desde un marcador o desde la PWA no siempre los envían.
 *
 * No abre ninguna puerta: la cookie es SameSite=Lax (otra web no la hace llegar
 * salvo navegando a la página, y entonces el cliente ve sus propios datos), las
 * lecturas no cambian nada y las escrituras siguen pidiendo Origin o Referer y el
 * token CSRF. /api/v2 no cambia: solo acepta el token del laboratorio.
 *
 * Sin Origin ni Referer, solo si ya trae la cookie de sesión: una pestaña de la propia
 * persona la trae siempre, y así un bot no crea una sesión en la base en cada petición.
 */
class WebEstado extends EnsureFrontendRequestsAreStateful
{
    public static function fromFrontend($request)
    {
        return parent::fromFrontend($request)
            || ($request->isMethodSafe() && $request->is('api/web/*')
                && $request->cookies->has((string) config('session.cookie')));
    }
}
