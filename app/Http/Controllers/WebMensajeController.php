<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\VeolabWebMensajes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * Mensajes de Veolab Web (/api/web/mensajes): la conversación del usuario cliente con el
 * laboratorio, sobre la mensajería de Veolab. Las reglas están en VeolabWebMensajes.
 */
class WebMensajeController extends Controller
{
    /**
     * GET /api/web/mensajes[?antes=id]: la conversación, la página más reciente o la anterior al mensaje
     * «antes» (?pagina=n, la forma antigua, sigue valiendo). La más reciente deja leídos los del
     * laboratorio, salvo si la petición llega desde otra web (un enlace o una imagen en otra página
     * no debe dar por leído nada).
     */
    public function index(Request $request)
    {
        $datos = $request->validate(['pagina' => 'nullable|integer|between:1,10000', 'antes' => 'nullable|string|max:200']);

        return response()->json(VeolabWebMensajes::conversacion($this->contexto($request), (int) ($datos['pagina'] ?? 1),
            $request->attributes->get('web_cuenta'), $datos['antes'] ?? null,
            $request->headers->get('Sec-Fetch-Site') !== 'cross-site'));
    }

    /**
     * POST /api/web/mensajes {texto, referencia?: {tipo, id}, uuid?}: envía un mensaje al laboratorio.
     * Con el mismo `uuid` no se envía dos veces (reintentos del navegador o doble clic): devuelve el
     * que ya se envió. MENMEN no tiene un campo libre para guardarlo (es la tabla de Veolab), así que
     * se recuerda en la caché un día, como las solicitudes.
     */
    public function store(Request $request)
    {
        $ctx = $this->contexto($request);
        abort_unless($ctx['escritura'], 403, 'Tu perfil no permite escribir mensajes');
        $datos = $request->validate([
            'texto'           => 'required|string|max:'.VeolabWebMensajes::MAX_TEXTO,
            'referencia'      => 'nullable|array',
            'referencia.tipo' => ['required_with:referencia', Rule::in(VeolabWebMensajes::TIPOS)],
            'referencia.id'   => 'required_with:referencia|string|max:200',
            'uuid'            => 'nullable|uuid',
        ]);
        $texto = trim(str_replace("\r\n", "\n", $datos['texto']));
        abort_if($texto === '', 422, 'Escribe el mensaje');

        try {
            $enviar = fn () => VeolabWebMensajes::enviar($ctx, $texto, $datos['referencia'] ?? null);
            if (empty($datos['uuid'])) {
                return response()->json($enviar(), 201);
            }
            $clave = 'web.mensaje.'.$request->attributes->get('web_cuenta')->id.'.'.mb_strtolower($datos['uuid']);
            $mensaje = Cache::lock($clave.'.bloqueo', 30)->block(10, fn () => Cache::get($clave)
                ?? tap($enviar(), fn ($nuevo) => Cache::put($clave, $nuevo, now()->addDay())));

            return response()->json($mensaje, 201);
        } catch (BusinessRuleException $e) {
            return response()->json($e->cuerpo(), 422);
        }
    }

    private function contexto(Request $request): array
    {
        $ctx = VeolabWebMensajes::contexto($request->attributes->get('web_usuario'));
        abort_if($ctx === null, 403, 'Sin acceso a los mensajes');

        return $ctx;
    }
}
