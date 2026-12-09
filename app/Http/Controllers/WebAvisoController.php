<?php

namespace App\Http\Controllers;

use App\Models\WebPush;
use App\Models\WebUsuario;
use App\Support\VeolabWebAvisos;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Avisos de Veolab Web (/api/web/avisos): la campana, las preferencias de email y las
 * suscripciones push de los dispositivos de la cuenta. Ver VeolabWebAvisos.
 */
class WebAvisoController extends Controller
{
    /** GET /api/web/avisos: avisos recientes y cuántos hay sin leer. */
    public function index(Request $request)
    {
        return response()->json(VeolabWebAvisos::campana($this->cuenta($request)));
    }

    /** POST /api/web/avisos/leidos {ids?}: marca leídos los indicados o, sin ids, todos. */
    public function leidos(Request $request)
    {
        $datos = $request->validate(['ids' => 'sometimes|array|max:100', 'ids.*' => 'integer']);
        VeolabWebAvisos::marcarLeidos($this->cuenta($request), $datos['ids'] ?? null);

        return response()->noContent();
    }

    /** PUT /api/web/avisos/preferencias {email}: cómo quiere los avisos por email. */
    public function preferencias(Request $request)
    {
        $datos = $request->validate(['email' => ['required', Rule::in(WebUsuario::AVISOS_EMAIL)]]);
        $this->cuenta($request)->forceFill(['avisos_email' => $datos['email']])->save();

        return response()->noContent();
    }

    /** POST /api/web/avisos/push {endpoint, keys: {p256dh, auth}}: suscribe este dispositivo. */
    public function suscribir(Request $request)
    {
        $datos = $request->validate([
            // Solo los servicios de push de los navegadores: la API hace un POST a esta dirección en
            // cada aviso, y no debe poder apuntarse a otro servidor (ni a uno interno)
            'endpoint'    => ['required', 'url:https', 'max:500', function ($atributo, $valor, $falla) {
                if (! self::servicioPush((string) $valor)) {
                    $falla('El servicio de avisos del navegador no es válido');
                }
            }],
            'keys.p256dh' => 'required|string|max:200',
            'keys.auth'   => 'required|string|max:100',
        ]);
        // Un dispositivo es de una sola cuenta: si otra persona entra en él, pasa a ser suyo
        WebPush::updateOrCreate(['endpoint_hash' => WebPush::hash($datos['endpoint'])], [
            'web_usuario_id' => $this->cuenta($request)->id,
            'endpoint'       => $datos['endpoint'],
            'p256dh'         => $datos['keys']['p256dh'],
            'auth'           => $datos['keys']['auth'],
        ]);

        return response()->noContent();
    }

    /** ¿Es la dirección de un servicio de push de navegador (Chrome/Edge, Firefox, Safari, Windows)? */
    public static function servicioPush(string $endpoint): bool
    {
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        foreach (['fcm.googleapis.com', 'push.services.mozilla.com', 'push.apple.com', 'notify.windows.com'] as $servicio) {
            if ($host === $servicio || str_ends_with($host, '.'.$servicio)) {
                return true;
            }
        }

        return false;
    }

    /** DELETE /api/web/avisos/push {endpoint}: deja de enviar a este dispositivo. */
    public function desuscribir(Request $request)
    {
        $datos = $request->validate(['endpoint' => 'required|string|max:500']);
        $this->cuenta($request)->suscripcionesPush()->where('endpoint_hash', WebPush::hash($datos['endpoint']))->delete();

        return response()->noContent();
    }

    private function cuenta(Request $request): WebUsuario
    {
        return $request->attributes->get('web_cuenta');
    }
}
