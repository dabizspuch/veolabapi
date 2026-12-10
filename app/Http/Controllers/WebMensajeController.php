<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\VeolabWebMensajes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Mensajes de Veolab Web (/api/web/mensajes): la conversación del usuario cliente con el
 * laboratorio, sobre la mensajería de Veolab. Las reglas están en VeolabWebMensajes.
 */
class WebMensajeController extends Controller
{
    /** GET /api/web/mensajes[?pagina=n]: la conversación; la primera página deja leídos los del laboratorio. */
    public function index(Request $request)
    {
        $datos = $request->validate(['pagina' => 'nullable|integer|between:1,10000']);

        return response()->json(VeolabWebMensajes::conversacion($this->contexto($request), (int) ($datos['pagina'] ?? 1),
            $request->attributes->get('web_cuenta')));
    }

    /** POST /api/web/mensajes {texto, referencia?: {tipo, id}}: envía un mensaje al laboratorio. */
    public function store(Request $request)
    {
        $ctx = $this->contexto($request);
        abort_unless($ctx['escritura'], 403, 'Tu perfil no permite escribir mensajes');
        $datos = $request->validate([
            'texto'           => 'required|string|max:'.VeolabWebMensajes::MAX_TEXTO,
            'referencia'      => 'nullable|array',
            'referencia.tipo' => ['required_with:referencia', Rule::in(VeolabWebMensajes::TIPOS)],
            'referencia.id'   => 'required_with:referencia|string|max:200',
        ]);
        $texto = trim(str_replace("\r\n", "\n", $datos['texto']));
        abort_if($texto === '', 422, 'Escribe el mensaje');

        try {
            return response()->json(VeolabWebMensajes::enviar($ctx, $texto, $datos['referencia'] ?? null), 201);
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
