<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\VeolabLanguage;
use App\Support\VeolabWebInformes;
use App\Support\VeolabWebAvisos;
use App\Support\VeolabWebPresupuestos;
use App\Support\VeolabWebSolicitudes;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Solicitudes de Veolab Web (/api/web/solicitudes): las del usuario, su ficha,
 * el catálogo para pedir y pedir, modificar o cancelar. Las reglas están en
 * VeolabWebSolicitudes.
 */
class WebSolicitudController extends Controller
{
    /** GET /api/web/solicitudes: listado paginado. */
    public function index(Request $request)
    {
        $ctx = $this->contexto($request);
        $filtros = $request->validate([
            'grupo'   => 'nullable|in:todas,en_curso,terminadas,cerradas',
            'q'       => 'nullable|string|max:100',
            'cliente' => 'nullable|string|max:300',
            'desde'   => 'nullable|date_format:Y-m-d',
            'hasta'   => 'nullable|date_format:Y-m-d',
            'orden'   => 'nullable|in:codigo,fecha,referencia',
            'sentido' => 'nullable|in:asc,desc',
            'pagina'  => 'nullable|integer|between:1,10000',
        ]);

        return response()->json(VeolabWebSolicitudes::listado($ctx, $filtros, (int) ($filtros['pagina'] ?? 1))
            + ['puede' => ['pedir' => $ctx['escritura']], 'precios' => $ctx['precios'],
                'ver_cliente' => VeolabWebSolicitudes::verCliente($ctx)]);
    }

    /** GET /api/web/solicitudes/catalogo[?cliente=id]: categorías, habituales, campos, puntos y contacto para pedir. */
    public function catalogo(Request $request)
    {
        $ctx = $this->contexto($request);
        abort_unless($ctx['escritura'], 403, 'No puedes pedir análisis');
        $cliente = $request->validate(['cliente' => 'nullable|string|max:300'])['cliente'] ?? null;
        $catalogo = VeolabWebSolicitudes::catalogo($ctx, $cliente, VeolabLanguage::fromRequest($request));
        abort_if($catalogo === null, 404, 'Cliente no encontrado');

        return response()->json($catalogo);
    }

    /** GET /api/web/solicitudes/servicios[?cliente&q&matriz&ids&pagina]: servicios del catálogo por páginas. */
    public function servicios(Request $request)
    {
        $ctx = $this->contexto($request);
        abort_unless($ctx['escritura'], 403, 'No puedes pedir análisis');
        $datos = $request->validate([
            'cliente' => 'nullable|string|max:300',
            'q'       => 'nullable|string|max:100',
            'matriz'  => 'nullable|string|max:300',
            'ids'     => 'nullable|string|max:20000',
            'pagina'  => 'nullable|integer|min:1|max:1000',
        ]);
        $filtros = ['q' => $datos['q'] ?? '', 'matriz' => $datos['matriz'] ?? ''];
        if (($datos['ids'] ?? '') !== '') {
            $filtros['ids'] = array_slice(explode(',', $datos['ids']), 0, 100);
        }
        $pagina = VeolabWebSolicitudes::serviciosPagina($ctx, $datos['cliente'] ?? null, $filtros,
            (int) ($datos['pagina'] ?? 1), VeolabLanguage::fromRequest($request));
        abort_if($pagina === null, 404, 'Cliente no encontrado');

        return response()->json($pagina);
    }

    /** GET /api/web/solicitudes/{id}: ficha. */
    public function show(Request $request, string $id)
    {
        $ficha = VeolabWebSolicitudes::ficha($this->contexto($request), $id, VeolabLanguage::fromRequest($request),
            VeolabWebPresupuestos::contexto($request->attributes->get('web_usuario')));
        abort_if($ficha === null, 404, 'Solicitud no encontrada');
        // Un cliente que abre la solicitud deja leído su aviso de decisión
        if ((int) $request->attributes->get('web_usuario')->USUNTIP === 1) {
            VeolabWebAvisos::solicitudLeida($request->attributes->get('web_cuenta'), $id);
        }

        return response()->json($ficha);
    }

    /**
     * POST /api/web/solicitudes: pide análisis. Con el mismo `uuid` no se crea dos veces (reintentos
     * del navegador o doble clic): devuelve la que ya se creó.
     */
    public function store(Request $request)
    {
        $ctx = $this->contexto($request);
        abort_unless($ctx['escritura'], 403, 'No puedes pedir análisis');
        $datos = $request->validate($this->reglas() + ['uuid' => 'required|uuid', 'cliente' => 'nullable|string|max:300']);

        $cuenta = $request->attributes->get('web_cuenta');
        $claveUuid = 'web.solicitud.'.$cuenta->id.'.'.$datos['uuid'];
        return $this->conReglas(function () use ($claveUuid, $request, $ctx, $datos) {
            $id = Cache::lock($claveUuid.'.bloqueo', 30)->block(10, function () use ($claveUuid, $request, $ctx, $datos) {
                return Cache::get($claveUuid) ?? tap(
                    VeolabWebSolicitudes::crear($request, $ctx, $datos, VeolabLanguage::fromRequest($request)),
                    fn ($nuevo) => Cache::put($claveUuid, $nuevo, now()->addDay())
                );
            });

            return response()->json(['id' => $id], 201);
        });
    }

    /** PUT /api/web/solicitudes/{id}: modifica una solicitud pendiente. */
    public function update(Request $request, string $id)
    {
        $ctx = $this->contexto($request);
        $datos = $request->validate($this->reglas());
        return $this->conReglas(function () use ($request, $ctx, $id, $datos) {
            abort_unless(VeolabWebSolicitudes::editar($request, $ctx, $id, $datos, VeolabLanguage::fromRequest($request)), 404, 'Solicitud no encontrada');

            return response()->json(['id' => $id]);
        });
    }

    /**
     * GET /api/web/solicitudes/{id}/muestras: un pedido de la tienda, para dar los datos de sus
     * muestras desde la aplicación (lo mismo que hace el comprador con el enlace de su pedido).
     */
    public function muestras(Request $request, string $id)
    {
        $clave = VeolabWebInformes::claveDe($id, 3);
        $pedido = $clave === null ? null : VeolabWebSolicitudes::muestrasPedido($clave, VeolabLanguage::fromRequest($request), $this->contexto($request));
        abort_if($pedido === null, 404, 'Solicitud no encontrada');

        return response()->json($pedido);
    }

    /** GET /api/web/solicitudes/{id}/plantillas/{plantilla}: PDF de una plantilla de las hojas de ese pedido. */
    public function plantilla(Request $request, string $id, string $plantilla)
    {
        $clave = VeolabWebInformes::claveDe($id, 3);
        $pdf = $clave === null ? null : VeolabWebSolicitudes::plantillaPedido($clave, (int) $plantilla, $this->contexto($request));

        return $pdf ?? abort(404, 'No existe esa plantilla');
    }

    /** PUT /api/web/solicitudes/{id}/muestras: guarda los datos de las muestras de un pedido de la tienda. */
    public function guardarMuestras(Request $request, string $id)
    {
        $ctx = $this->contexto($request);
        $datos = $request->validate(VeolabWebSolicitudes::reglasMuestras());
        $clave = VeolabWebInformes::claveDe($id, 3);

        return $this->conReglas(function () use ($request, $ctx, $clave, $datos) {
            $idioma = VeolabLanguage::fromRequest($request);
            abort_unless($clave !== null && VeolabWebSolicitudes::guardarMuestrasPedido($clave, $datos['muestras'], $idioma, $ctx, $request),
                404, 'Solicitud no encontrada');

            return response()->json(VeolabWebSolicitudes::muestrasPedido($clave, $idioma, $ctx));
        });
    }

    /** GET /api/web/solicitudes/bonos: bonos de muestras del cliente, con lo que les queda y sus envíos. */
    public function bonos(Request $request)
    {
        return response()->json(VeolabWebSolicitudes::bonos($this->contexto($request), VeolabLanguage::fromRequest($request)));
    }

    /** POST /api/web/solicitudes/bonos/{bono}: envío de muestras con cargo a un bono (una vez por `uuid`). */
    public function gastarBono(Request $request, string $bono)
    {
        $ctx = $this->contexto($request);
        abort_unless($ctx['escritura'], 403, 'No puedes pedir análisis');
        $datos = $request->validate(VeolabWebSolicitudes::reglasEnvioBono());
        $fila = VeolabWebSolicitudes::bonoDeCuenta($ctx, $bono);
        abort_if($fila === null, 404, 'No existe ese bono');

        $claveUuid = 'web.bono.'.$request->attributes->get('web_cuenta')->id.'.'.$datos['uuid'];

        return $this->conReglas(function () use ($claveUuid, $request, $ctx, $fila, $datos) {
            $envio = Cache::lock($claveUuid.'.bloqueo', 30)->block(10, fn () => Cache::get($claveUuid) ?? tap(
                VeolabWebSolicitudes::enviarConBono($fila, $datos, VeolabLanguage::fromRequest($request), $ctx, $request),
                fn ($nuevo) => Cache::put($claveUuid, $nuevo, now()->addDay())
            ));

            return response()->json(['id' => VeolabWebInformes::id($envio['clave']), 'pedido' => $envio['pedido']], 201);
        });
    }

    /** POST /api/web/solicitudes/{id}/cancelar: cancela una solicitud pendiente. */
    public function cancelar(Request $request, string $id)
    {
        $ctx = $this->contexto($request);
        $motivo = $request->validate(['motivo' => 'nullable|string|max:255'])['motivo'] ?? '';
        return $this->conReglas(function () use ($request, $ctx, $id, $motivo) {
            abort_unless(VeolabWebSolicitudes::cancelar($request, $ctx, $id, (string) $motivo), 404, 'Solicitud no encontrada');

            return response()->noContent();
        });
    }

    private function reglas(): array
    {
        $maximo = VeolabWebSolicitudes::MAXIMO_MUESTRAS;

        return [
            'referencia'              => 'nullable|string|max:100',
            'descripcion'             => 'nullable|string|max:255',
            'observaciones'           => 'nullable|string|max:5000',
            'urgente'                 => 'boolean',
            'presupuesto'             => 'boolean',
            'toma'                    => 'nullable|in:'.implode(',', VeolabWebSolicitudes::TOMAS),
            'fecha_deseada'           => 'nullable|date_format:Y-m-d',
            'franja'                  => 'nullable|string|max:255',
            'lugar'                   => 'nullable|string|max:100',
            'direccion'               => 'nullable|string|max:200',
            'contacto'                => 'nullable|string|max:100',
            'email'                   => 'nullable|email|max:255',
            'telefono'                => 'nullable|string|max:40',
            'punto'                   => 'nullable|string|max:300',
            'lineas'                  => 'required|array|min:1|max:50',
            'lineas.*.servicio'       => 'required|string|max:300',
            'lineas.*.cantidad'       => "required|integer|between:1,{$maximo}",
            'muestras'                => "required|array|min:1|max:{$maximo}",
            'muestras.*.linea'        => 'required|integer|min:0',
            'muestras.*.identificacion' => 'nullable|string|max:100',
            'muestras.*.descripcion'  => 'nullable|string|max:255',
            'muestras.*.tipo'         => 'nullable|string|max:100',
            'muestras.*.punto'        => 'nullable|string|max:300',
            'muestras.*.fecha_toma'   => 'nullable|date',
            'muestras.*.campos'       => 'nullable|array',
            'muestras.*.campos.*'     => 'nullable|max:2000',
        ];
    }

    /** Una regla de negocio incumplida (servicio no disponible, falta un dato…) es un 422 con su mensaje. */
    private function conReglas(callable $accion)
    {
        try {
            return $accion();
        } catch (BusinessRuleException $e) {
            return response()->json($e->cuerpo(), 422);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'La solicitud se está enviando; espera un momento', 'codigo' => 'enviando', 'datos' => (object) []], 409);
        }
    }

    private function contexto(Request $request): array
    {
        $ctx = VeolabWebSolicitudes::contexto($request->attributes->get('web_usuario'));
        abort_if($ctx === null, 403, 'Sin acceso a Solicitudes');

        return $ctx;
    }
}
