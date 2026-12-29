<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Models\User;
use App\Support\ServerError;
use App\Support\VeolabLanguage;
use App\Support\VeolabPlantillasMuestras;
use App\Support\VeolabTienda;
use App\Support\VeolabTiendaCorreo;
use App\Support\VeolabTiendaImpuestos;
use App\Support\VeolabTiendaPago;
use App\Support\VeolabTiendaPedido;
use App\Support\VeolabTiendaRegistro;
use App\Support\VeolabWebInformes;
use App\Support\VeolabWebSolicitudes;
use App\Support\VeolabWebUser;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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
            // Meses que dura un bono desde la compra (0: no caduca)
            'bonos_meses' => VeolabWebSolicitudes::mesesBono(),
            // Formas de pago: con tarjeta, si el laboratorio tiene su TPV virtual configurado (y si aún es el de pruebas)
            'pago'        => ['tarjeta' => VeolabTiendaPago::activo($laboratorio), 'transferencia' => VeolabTienda::opciones($laboratorio)['transferencia'],
                'pruebas' => VeolabTiendaPago::activo($laboratorio) && ! $laboratorio->tienda_redsys_real],
            // Impuesto que se añade a los precios (null: se enseñan sin impuestos)
            'impuesto'    => VeolabTiendaImpuestos::impuesto($laboratorio),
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
        $limpio = fn (array $s) => array_diff_key($s, ['campos' => true, 'codigo' => true]);
        $pagina['data'] = array_map(fn ($s) => isset($s['opciones'])
            ? ['opciones' => array_map($limpio, $s['opciones'])] + $limpio($s) : $limpio($s), $pagina['data']);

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
        $conImpuestos = VeolabTiendaImpuestos::impuesto($laboratorio) !== null;
        $opciones = VeolabTienda::opciones($laboratorio);
        $empresa = $conImpuestos && $request->boolean('comprador.es_empresa');
        $datos = $request->validate([
            'uuid'                     => 'required|uuid',
            'web'                      => 'nullable|string|max:0',
            'acepto'                   => 'accepted',
            'comprador'                => 'required|array',
            'comprador.nombre'         => 'required|string|max:100',
            'comprador.email'          => 'required|email|max:255',
            // Cifras, espacios y signos habituales, con seis cifras al menos (lo mismo que comprueba la tienda)
            'comprador.telefono'       => ['required', 'string', 'max:40', 'regex:/^\+?[\d\s().\/-]+$/', 'regex:/^(?:\D*\d){6}/'],
            // Condiciones de venta del laboratorio, si las ha indicado
            'acepto_condiciones'       => $opciones['condiciones_url'] === null ? 'nullable' : 'accepted',
            // País y si compra como empresa: de ahí depende el IVA (VeolabTiendaImpuestos)
            'comprador.pais'           => ['nullable', 'string', 'size:2', fn ($a, $v, $fallo) => VeolabTiendaImpuestos::paisValido(strtoupper((string) $v)) ?: $fallo('El país no es válido')],
            'comprador.es_empresa'     => 'nullable|boolean',
            'comprador.sin_vies'       => 'nullable|in:N,R',
            'comprador.nif'            => ($empresa ? 'required' : 'nullable').'|string|max:30',
            'comprador.empresa'        => ($empresa ? 'required' : 'nullable').'|string|max:255',
            // Si el laboratorio recoge o toma las muestras, necesita saber dónde
            'comprador.direccion'      => 'nullable|required_if:envio,R,L|string|max:255',
            'comprador.codigo_postal'  => ($empresa ? 'required' : 'nullable').'|string|max:10',
            'comprador.poblacion'      => 'nullable|required_if:envio,R,L|string|max:100',
            'comprador.provincia'      => 'nullable|string|max:100',
            'lineas'                   => 'required|array|min:1|max:'.VeolabTienda::MAXIMO_LINEAS,
            'lineas.*.servicio'        => 'required|string|max:300',
            'lineas.*.cantidad'        => 'required|integer|min:1|max:'.VeolabTienda::MAXIMO_CANTIDAD,
            // Con bono: se compran `cantidad` bonos de ese análisis, de `bono` muestras cada uno
            'lineas.*.bono'            => 'nullable|integer|min:2|max:100000',
            'envio'                    => 'required|in:E,R,L',
            'fecha_recogida'           => 'nullable|required_if:envio,R,L|date_format:Y-m-d|after_or_equal:today',
            'franja'                   => 'nullable|string|max:255',
            'observaciones'            => 'nullable|string|max:2000',
            // T: con tarjeta ahora (si el laboratorio la admite); si no, se lo indica el laboratorio
            'pago'                     => 'nullable|in:T,B',
            // Total que ve el comprador: si ya no es ese, se le dice antes de cobrar
            'total_visto'              => 'nullable|numeric|min:0',
        ]);
        if (($datos['pago'] ?? 'B') === 'B' && ! $opciones['transferencia'] && VeolabTiendaPago::activo($laboratorio)) {
            return response()->json(['message' => 'La tienda solo admite el pago con tarjeta', 'codigo' => 'soloTarjeta', 'datos' => (object) []], 422);
        }

        // Tope de la tienda entre todos los compradores: cuentan los pedidos hechos, no los intentos
        $deHoy = 'tienda-pedidos-hechos|'.$laboratorio->id.'|'.now()->format('Y-m-d');
        abort_if(RateLimiter::tooManyAttempts($deHoy, VeolabTienda::MAXIMO_PEDIDOS_DIA), 429, 'La tienda no admite más pedidos por hoy');

        $clave = 'tienda.pedido.'.$laboratorio->id.'.'.$datos['uuid'];
        try {
            $pedido = Cache::lock($clave.'.bloqueo', 30)->block(10, function () use ($clave, $laboratorio, $datos, $request, $deHoy) {
                $guardado = Cache::get($clave);
                if ($guardado) {
                    VeolabWebSolicitudes::pedidoConHuella($datos['uuid'], $datos['lineas']);     // Si ahora pide otra cosa, avisa

                    return $guardado;
                }
                // El idioma del comprador se guarda con el pedido: el aviso de cobro del banco no lo trae
                $datos['idioma'] = VeolabTiendaCorreo::idioma($request);
                $nuevo = VeolabTienda::pedido($laboratorio, $datos, VeolabLanguage::fromRequest($request));
                // El enlace del pedido: con él vuelve el comprador a dar los datos de sus muestras
                $claveSolicitud = VeolabWebInformes::claveDe((string) $nuevo['id'], 3);
                RateLimiter::hit($deHoy, 86400);
                $nuevo['acceso'] = VeolabTiendaPedido::nuevo($laboratorio, (string) $nuevo['pedido'], $claveSolicitud);
                if (($datos['pago'] ?? '') === 'T' && $nuevo['importe'] > 0 && VeolabTiendaPago::activo($laboratorio)
                    && ($nuevo['tratamiento'] ?? '') !== VeolabTiendaImpuestos::REVISAR) {
                    // Con tarjeta, el correo sale cuando el banco confirma el cobro (VeolabTiendaPago::confirmar)
                    $nuevo['pago'] = VeolabTiendaPago::iniciar($laboratorio, $nuevo);
                } else {
                    $nuevo['correo'] = VeolabTiendaCorreo::cabe((string) $nuevo['email'])
                        && VeolabTiendaCorreo::enviar($laboratorio, $claveSolicitud, false);
                }
                Cache::put($clave, $nuevo, now()->addDay());

                return $nuevo;
            });
        } catch (BusinessRuleException $e) {
            return response()->json($e->cuerpo(), 422);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'El pedido se está enviando; espera un momento', 'codigo' => 'enviando', 'datos' => (object) []], 409);
        }

        // El comprador no necesita el id interno de la solicitud
        return response()->json(array_diff_key($pedido, ['id' => true, 'uuid' => true]), 201);
    }

    /**
     * GET o POST /api/tienda/{tienda}/pagos/{token}: cómo va el pago de un pedido (estado P, C o
     * D). Con POST, la tienda entrega lo que Redsys puso en la dirección de vuelta, por si su
     * aviso aún no ha llegado.
     */
    public function pago(Request $request, string $tienda, string $token)
    {
        $laboratorio = $this->laboratorio($tienda);
        $vuelta = $request->validate([
            'Ds_MerchantParameters' => 'nullable|string|max:8000',
            'Ds_Signature'          => 'nullable|string|max:200',
        ]);
        if ($request->isMethod('post') && ($vuelta['Ds_MerchantParameters'] ?? '') !== '' && ($vuelta['Ds_Signature'] ?? '') !== '') {
            VeolabTiendaPago::confirmar($laboratorio, $vuelta['Ds_MerchantParameters'], $vuelta['Ds_Signature']);
        }
        $estado = VeolabTiendaPago::estado($laboratorio, $token);
        abort_if($estado === null, 404, 'No existe ese pago');

        return response()->json($estado);
    }

    /** POST /api/tienda/{tienda}/pagos/{token}/reintento: otro intento de pago de ese pedido. */
    public function reintento(string $tienda, string $token)
    {
        $laboratorio = $this->abrirPedidos($tienda);
        abort_unless(VeolabTiendaPago::activo($laboratorio), 404, 'La tienda no admite el pago con tarjeta');
        $pago = VeolabTiendaPago::reintentar($laboratorio, $token);
        abort_if($pago === null, 404, 'No existe ese pago o el pedido ya está pagado');

        return response()->json($pago, 201);
    }

    /**
     * GET /api/tienda/{tienda}/pedidos/{token}: el pedido de ese enlace, para dar los datos de sus
     * muestras: análisis, campos que se piden, lo ya guardado y si se puede cambiar.
     */
    public function muestras(Request $request, string $tienda, string $token)
    {
        $laboratorio = $this->abrirPedidos($tienda);
        $clave = VeolabTiendaPedido::solicitud($laboratorio, $token);
        $pedido = $clave === null ? null : VeolabWebSolicitudes::muestrasPedido($clave, VeolabLanguage::fromRequest($request), null, $this->enlace($laboratorio));
        abort_if($pedido === null, 404, 'No existe ese pedido');

        return response()->json($pedido);
    }

    /** GET /api/tienda/{tienda}/pedidos/{token}/plantillas/{plantilla}: PDF de una plantilla de las hojas de ese pedido. */
    public function plantilla(string $tienda, string $token, string $plantilla)
    {
        $clave = VeolabTiendaPedido::solicitud($this->abrirPedidos($tienda), $token);

        return ($clave === null ? null : VeolabWebSolicitudes::plantillaPedido($clave, (int) $plantilla)) ?? abort(404, 'No existe esa plantilla');
    }

    /** PUT /api/tienda/{tienda}/pedidos/{token}/muestras: guarda los datos de las muestras del pedido. */
    public function guardarMuestras(Request $request, string $tienda, string $token)
    {
        $laboratorio = $this->abrirPedidos($tienda);
        $datos = $request->validate(VeolabWebSolicitudes::reglasMuestras());
        $clave = VeolabTiendaPedido::solicitud($laboratorio, $token);
        try {
            $guardado = $clave !== null && VeolabWebSolicitudes::guardarMuestrasPedido($clave, $datos['muestras'], VeolabLanguage::fromRequest($request));
        } catch (BusinessRuleException $e) {
            return response()->json($e->cuerpo(), 422);
        }
        abort_unless($guardado, 404, 'No existe ese pedido');

        return response()->json(VeolabWebSolicitudes::muestrasPedido($clave, VeolabLanguage::fromRequest($request), null, $this->enlace($laboratorio)));
    }

    /**
     * POST /api/tienda/{tienda}/pedidos/{token}/bonos/{bono}: envío de muestras con cargo a un bono de
     * ese pedido. Devuelve su número y el enlace para cambiarlas. Con el mismo `uuid` no se envía dos veces.
     */
    public function gastarBono(Request $request, string $tienda, string $token, string $bono)
    {
        $laboratorio = $this->abrirPedidos($tienda);
        $datos = $request->validate(VeolabWebSolicitudes::reglasEnvioBono());
        $clave = VeolabTiendaPedido::solicitud($laboratorio, $token);
        $fila = $clave === null ? null : VeolabWebSolicitudes::bonoDePedido($clave, $bono);
        abort_if($fila === null, 404, 'No existe ese bono');

        $claveUuid = 'tienda.bono.'.$laboratorio->id.'.'.$datos['uuid'];
        try {
            $envio = Cache::lock($claveUuid.'.bloqueo', 30)->block(10, fn () => Cache::get($claveUuid) ?? tap(
                VeolabWebSolicitudes::enviarConBono($fila, $datos, VeolabLanguage::fromRequest($request)),
                function ($nuevo) use ($claveUuid, $laboratorio) {
                    VeolabTiendaPedido::nuevo($laboratorio, $nuevo['pedido'], $nuevo['clave']);
                    Cache::put($claveUuid, $nuevo, now()->addDay());
                }
            ));
        } catch (BusinessRuleException $e) {
            return response()->json($e->cuerpo(), 422);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'El envío se está registrando; espera un momento', 'codigo' => 'enviando', 'datos' => (object) []], 409);
        }

        return response()->json(['pedido' => $envio['pedido'], 'acceso' => $this->enlace($laboratorio)($envio['pedido'], $envio['clave'])], 201);
    }

    /** Enlace (token) de cada solicitud de la tienda de ese laboratorio. */
    private function enlace(User $laboratorio): callable
    {
        return fn (string $pedido, array $clave) => VeolabTiendaPedido::acceso($laboratorio, $pedido, $clave);
    }

    /**
     * POST /api/tienda/{tienda}/redsys: aviso de Redsys con el resultado de un pago (firmado). Vale aunque la tienda se
     * haya cerrado mientras tanto: el dinero ya está cobrado.
     */
    public function redsys(Request $request, string $tienda)
    {
        $laboratorio = $this->laboratorio($tienda);
        $reconocido = VeolabTiendaPago::confirmar($laboratorio, (string) $request->input('Ds_MerchantParameters', ''),
            (string) $request->input('Ds_Signature', ''));

        return response($reconocido ? 'OK' : 'KO', $reconocido ? 200 : 400)->header('Content-Type', 'text/plain');
    }

    /**
     * POST /api/tienda-configuracion: Veolab registra (o comprueba, con `comprobar`) el identificador
     * de la tienda y los datos de Redsys del laboratorio. Responde siempre texto: «OK» o «ERROR
     * código», que Veolab traduce.
     */
    public function configuracion(Request $request)
    {
        $datos = $request->validate([
            'bd'            => 'required|string|max:100',
            'codigo'        => 'required|string|max:100',
            'identificador' => 'required|string|max:100',
            'comercio'      => 'nullable|string|max:30',
            'terminal'      => 'nullable|string|max:10',
            'real'          => 'nullable|boolean',
            'clave'         => 'nullable|string|max:200',
            'comprobar'     => 'nullable|boolean',
        ]);
        $error = VeolabTiendaRegistro::registrar($datos);

        return response($error === '' ? 'OK' : 'ERROR '.$error)->header('Content-Type', 'text/plain');
    }

    /**
     * POST /api/tienda-plantilla: Veolab pide el enlace de «Ver ejemplo» de una plantilla de muestras. Responde
     * «OK token» o «ERROR código», como configuracion().
     */
    public function enlacePlantilla(Request $request)
    {
        $datos = $request->validate([
            'bd'        => 'required|string|max:100',
            'codigo'    => 'required|string|max:100',
            'plantilla' => 'required|integer|min:1',
        ]);
        $laboratorio = VeolabTiendaRegistro::identificar($datos);
        $token = $laboratorio instanceof User ? VeolabPlantillasMuestras::enlaceEjemplo($laboratorio->name, (int) $datos['plantilla']) : null;

        return response($token !== null ? 'OK '.$token : 'ERROR '.(is_string($laboratorio) ? $laboratorio : 'noExiste'))->header('Content-Type', 'text/plain');
    }

    /**
     * POST /api/tienda-pagado: el laboratorio ha marcado como pagado un pedido en Veolab y avisa al comprador. Responde
     * «OK» o «ERROR código», como configuracion().
     */
    public function pagado(Request $request)
    {
        $datos = $request->validate([
            'bd'         => 'required|string|max:100',
            'codigo'     => 'required|string|max:100',
            'delegacion' => 'nullable|string|max:10',
            'serie'      => 'nullable|string|max:10',
            'solicitud'  => 'required|integer|min:1',
        ]);
        $laboratorio = VeolabTiendaRegistro::identificar($datos);
        $error = is_string($laboratorio) ? $laboratorio
            : self::avisarPagado($laboratorio, [(string) ($datos['delegacion'] ?? ''), (string) ($datos['serie'] ?? ''), (int) $datos['solicitud']]);

        return response($error === '' ? 'OK' : 'ERROR '.$error)->header('Content-Type', 'text/plain');
    }

    private static function avisarPagado(User $laboratorio, array $solicitud): string
    {
        try {
            // El correo lleva el enlace del pedido, que funciona aunque la tienda esté cerrada, pero no sin Veolab Web
            $tienda = (string) $laboratorio->tienda === '' ? null : VeolabTienda::abrirPedidos((string) $laboratorio->tienda);
            if (! $tienda) {
                return 'tiendaCerrada';
            }
            $pagado = DB::connection('dynamic')->table('LABSOL')->where('DEL3COD', $solicitud[0])->where('SOL1SER', $solicitud[1])
                ->where('SOL1COD', $solicitud[2])->where('SOLCORI', 'T')->where('SOLBPAG', 'T')->exists();

            return ! $pagado ? 'noExiste' : (VeolabTiendaCorreo::enviar($tienda, $solicitud, true) ? '' : 'sinCorreo');
        } catch (Throwable $e) {
            ServerError::log('tienda pagado', $e);

            return 'sinConexion';
        }
    }

    /** GET /api/tienda-plantilla/{token}: el PDF de ese enlace, mientras no caduque. */
    public function ejemploPlantilla(string $token)
    {
        try {
            $pdf = VeolabPlantillasMuestras::ejemplo($token);
        } catch (Throwable $e) {
            abort(ServerError::response('tienda plantilla', $e, 'No se ha podido abrir la plantilla'));
        }

        return $pdf ?? abort(404, 'El enlace ha caducado');
    }

    /** El laboratorio de la tienda, con su BD conectada; 404 si la tienda no está disponible. */
    private function abrir(string $tienda): User
    {
        return $this->conectada($tienda, fn () => VeolabTienda::abrir($tienda));
    }

    /** Como abrir(), para los pedidos ya hechos: vale con la tienda cerrada. */
    private function abrirPedidos(string $tienda): User
    {
        return $this->conectada($tienda, fn () => VeolabTienda::abrirPedidos($tienda));
    }

    /** El laboratorio sin conectar con su base: para los cobros, que no pueden depender de ella. */
    private function laboratorio(string $tienda): User
    {
        return VeolabTienda::laboratorio($tienda) ?? abort(404, 'La tienda no está disponible');
    }

    private function conectada(string $tienda, callable $abrir): User
    {
        try {
            $laboratorio = $abrir();
        } catch (Throwable $e) {
            abort(ServerError::response('tienda '.$tienda, $e, 'No se ha podido abrir la tienda'));
        }
        abort_if($laboratorio === null, 404, 'La tienda no está disponible');

        return $laboratorio;
    }
}
