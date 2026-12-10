<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Models\User;
use App\Support\ServerError;
use App\Support\VeolabLanguage;
use App\Support\VeolabTienda;
use App\Support\VeolabWebSolicitudes;
use App\Support\VeolabWebUser;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tienda online de Veolab Web (/api/tienda/{tienda}), sin sesión: datos del
 * laboratorio, catálogo, logotipo y pedidos. Las reglas están en VeolabTienda.
 */
class TiendaController extends Controller
{
    /** GET /api/tienda/{tienda}: el laboratorio y las categorías del catálogo. */
    public function show(Request $request, string $tienda)
    {
        $laboratorio = $this->abrir($tienda);
        $catalogo = VeolabWebSolicitudes::catalogo(VeolabTienda::contexto($laboratorio), null, VeolabLanguage::fromRequest($request));
        abort_if($catalogo === null, 404, 'La tienda no está disponible');

        return response()->json([
            'laboratorio' => VeolabTienda::datos($laboratorio),
            'total'       => $catalogo['total'],
            'matrices'    => $catalogo['matrices'],
        ]);
    }

    /** GET /api/tienda/{tienda}/servicios[?q&matriz&ids&pagina]: análisis del catálogo por páginas. */
    public function servicios(Request $request, string $tienda)
    {
        $laboratorio = $this->abrir($tienda);
        $datos = $request->validate([
            'q'      => 'nullable|string|max:100',
            'matriz' => 'nullable|string|max:300',
            'ids'    => 'nullable|string|max:20000',
            'pagina' => 'nullable|integer|min:1|max:1000',
        ]);
        $filtros = ['q' => $datos['q'] ?? '', 'matriz' => $datos['matriz'] ?? ''];
        if (($datos['ids'] ?? '') !== '') {
            $filtros['ids'] = array_slice(explode(',', $datos['ids']), 0, VeolabTienda::MAXIMO_LINEAS);
        }
        $pagina = VeolabWebSolicitudes::serviciosPagina(VeolabTienda::contexto($laboratorio), null, $filtros,
            (int) ($datos['pagina'] ?? 1), VeolabLanguage::fromRequest($request));
        abort_if($pagina === null, 404, 'La tienda no está disponible');
        // La tienda no pide los datos de las muestras al comprar: se anuncian después
        $pagina['data'] = array_map(fn ($s) => array_diff_key($s, ['campos' => true, 'codigo' => true]), $pagina['data']);

        return response()->json($pagina);
    }

    /** GET /api/tienda/{tienda}/logo: logotipo del laboratorio (la web lo pide con ?v=versión). */
    public function logo(string $tienda)
    {
        $laboratorio = $this->abrir($tienda);
        $logo = VeolabWebUser::logo(VeolabTienda::delegacionDatos($laboratorio));
        abort_if($logo === null, 404, 'El laboratorio no tiene logotipo');

        return response($logo['contenido'], 200, [
            'Content-Type'           => $logo['tipo'],
            'Content-Length'         => strlen($logo['contenido']),
            'Cache-Control'          => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * POST /api/tienda/{tienda}/pedidos: crea el pedido (solicitud de la tienda, sin pagar). Con el
     * mismo `uuid` no se crea dos veces (reintentos o doble clic): devuelve el que ya se creó.
     * `web` es un campo trampa que una persona nunca ve: si llega relleno, es un robot.
     */
    public function pedido(Request $request, string $tienda)
    {
        $laboratorio = $this->abrir($tienda);
        $datos = $request->validate([
            'uuid'                     => 'required|uuid',
            'web'                      => 'nullable|string|max:0',
            'acepto'                   => 'accepted',
            'comprador'                => 'required|array',
            'comprador.nombre'         => 'required|string|max:100',
            'comprador.email'          => 'required|email|max:255',
            'comprador.telefono'       => 'required|string|max:40',
            'comprador.nif'            => 'nullable|string|max:30',
            'comprador.empresa'        => 'nullable|string|max:255',
            // Si el laboratorio recoge o toma las muestras, necesita saber dónde
            'comprador.direccion'      => 'nullable|required_if:envio,R,L|string|max:255',
            'comprador.codigo_postal'  => 'nullable|string|max:10',
            'comprador.poblacion'      => 'nullable|required_if:envio,R,L|string|max:100',
            'comprador.provincia'      => 'nullable|string|max:100',
            'lineas'                   => 'required|array|min:1|max:'.VeolabTienda::MAXIMO_LINEAS,
            'lineas.*.servicio'        => 'required|string|max:300',
            'lineas.*.cantidad'        => 'required|integer|min:1|max:'.VeolabTienda::MAXIMO_CANTIDAD,
            'envio'                    => 'required|in:E,R,L',
            'fecha_recogida'           => 'nullable|required_if:envio,R,L|date_format:Y-m-d|after_or_equal:today',
            'franja'                   => 'nullable|string|max:255',
            'observaciones'            => 'nullable|string|max:2000',
        ]);

        $clave = 'tienda.pedido.'.$laboratorio->id.'.'.$datos['uuid'];
        try {
            $pedido = Cache::lock($clave.'.bloqueo', 30)->block(10, function () use ($clave, $laboratorio, $datos, $request) {
                return Cache::get($clave) ?? tap(
                    VeolabTienda::pedido($laboratorio, $datos, VeolabLanguage::fromRequest($request)),
                    fn ($nuevo) => Cache::put($clave, $nuevo, now()->addDay())
                );
            });
        } catch (BusinessRuleException $e) {
            return response()->json($e->cuerpo(), 422);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'El pedido se está enviando; espera un momento', 'codigo' => 'enviando', 'datos' => (object) []], 409);
        }

        // El comprador no necesita el id interno de la solicitud
        return response()->json(array_diff_key($pedido, ['id' => true]), 201);
    }

    /** El laboratorio de la tienda, con su BD conectada; 404 si la tienda no está disponible. */
    private function abrir(string $tienda): User
    {
        try {
            $laboratorio = VeolabTienda::abrir($tienda);
        } catch (Throwable $e) {
            abort(ServerError::response('tienda '.$tienda, $e, 'No se ha podido abrir la tienda'));
        }
        abort_if($laboratorio === null, 404, 'La tienda no está disponible');

        return $laboratorio;
    }
}
