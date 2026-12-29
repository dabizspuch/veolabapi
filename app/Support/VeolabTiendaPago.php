<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pago con tarjeta de los pedidos de la tienda (VeolabTienda) por el TPV virtual de Redsys del
 * laboratorio: lo configura el laboratorio en Veolab (VeolabTiendaRegistro) o
 * veolab:web-tienda-pago, con los datos que le da su banco, y el dinero
 * va directo a su cuenta (Veolab Web no lo toca).
 *
 *  - Al hacer el pedido con tarjeta se crea un pago pendiente (tienda_pagos) y el navegador va a
 *    Redsys con el formulario firmado.
 *  - Redsys avisa del resultado a la API (confirmar) y devuelve al comprador a la tienda, que
 *    pregunta cómo ha ido (estado) con el token del pago. Por si el aviso no llega, la tienda
 *    también entrega lo que Redsys pone en la dirección de vuelta: va firmado igual.
 *  - Cobrado: la solicitud queda pagada (SOLBPAG) y sus bonos, pagados y con la caducidad
 *    contando desde ese momento. Solo se da por cobrado lo que firma Redsys y por el importe
 *    del pedido.
 *
 * Requiere 'dynamic' en la BD del laboratorio (VeolabTienda::abrir).
 */
class VeolabTiendaPago
{
    public const PENDIENTE = 'P';

    public const COBRADO = 'C';

    public const DENEGADO = 'D';

    /** ¿Tiene el laboratorio el pago con tarjeta configurado? */
    public static function activo(User $laboratorio): bool
    {
        return (string) $laboratorio->tienda_redsys_comercio !== '' && (string) $laboratorio->tienda_redsys_clave !== '';
    }

    /**
     * Empieza el pago de un pedido recién creado ($pedido: el resultado de VeolabTienda::pedido).
     * Devuelve el token del pago y el formulario para ir a Redsys.
     *
     * @return array{token: string, redsys: array{url: string, campos: array<string, string>}}
     */
    public static function iniciar(User $laboratorio, array $pedido): array
    {
        $clave = VeolabWebInformes::claveDe((string) $pedido['id'], 3);

        return self::nuevo($laboratorio, (string) $pedido['pedido'], [(string) $clave[0], (string) $clave[1], (int) $clave[2]],
            (float) ($pedido['total'] ?? $pedido['importe']));
    }

    /** Otro intento de un pago que no se llegó a cobrar; null si no existe o el pedido ya está pagado. */
    public static function reintentar(User $laboratorio, string $token): ?array
    {
        $pago = self::buscar($laboratorio, $token);
        if (! $pago || self::pedidoCobrado($laboratorio, (string) $pago->pedido)) {
            return null;
        }

        return self::nuevo($laboratorio, (string) $pago->pedido,
            [(string) $pago->solicitud_delegacion, (string) $pago->solicitud_serie, (int) $pago->solicitud_codigo], (float) $pago->importe);
    }

    /** Cómo va un pago, para la tienda: pedido, importe y estado (P, C o D). Null si no existe. */
    public static function estado(User $laboratorio, string $token): ?array
    {
        $pago = self::buscar($laboratorio, $token);
        if (! $pago) {
            return null;
        }
        // Si otro intento del mismo pedido se cobró, el pedido está pagado
        $cobrado = $pago->estado === self::COBRADO || self::pedidoCobrado($laboratorio, (string) $pago->pedido);

        return [
            'pedido'  => (string) $pago->pedido,
            'importe' => (float) $pago->importe,
            'estado'  => $cobrado ? self::COBRADO : (string) $pago->estado,
            // Pagado: el enlace del pedido, para seguir con los datos de las muestras
            'acceso'  => $cobrado ? VeolabTiendaPedido::acceso($laboratorio, (string) $pago->pedido,
                [(string) $pago->solicitud_delegacion, (string) $pago->solicitud_serie, (int) $pago->solicitud_codigo]) : null,
        ];
    }

    /**
     * Resultado que comunica Redsys (su aviso o la vuelta del comprador). Solo cuenta si la firma
     * es la del comercio y el importe, el del pago. Devuelve si se ha reconocido.
     */
    public static function confirmar(User $laboratorio, string $parametros, string $firma): bool
    {
        if (! self::activo($laboratorio)) {
            return false;
        }
        $datos = Redsys::leer((string) $laboratorio->tienda_redsys_clave, $parametros, $firma);
        if ($datos === null) {
            return false;
        }
        $pago = DB::table('tienda_pagos')->where('user_id', $laboratorio->id)->where('orden', (string) $datos['Ds_Order'])->first();
        if (! $pago || (int) ($datos['Ds_Amount'] ?? -1) !== (int) round((float) $pago->importe * 100)) {
            return false;
        }
        if ($pago->estado === self::COBRADO) {
            return true;
        }
        $respuesta = mb_substr((string) ($datos['Ds_Response'] ?? ''), 0, 10);
        if (! Redsys::autorizado($datos)) {
            DB::table('tienda_pagos')->where('id', $pago->id)->update(['estado' => self::DENEGADO, 'respuesta' => $respuesta, 'updated_at' => now()]);

            return true;
        }

        // Solo uno marca el cobro, aunque el aviso y la vuelta del comprador lleguen a la vez
        $autorizacion = mb_substr(trim((string) ($datos['Ds_AuthorisationCode'] ?? '')), 0, 20);
        $marcado = DB::table('tienda_pagos')->where('id', $pago->id)->where('estado', '<>', self::COBRADO)->update([
            'estado' => self::COBRADO, 'respuesta' => $respuesta, 'autorizacion' => $autorizacion, 'pagado_en' => now(), 'updated_at' => now(),
        ]);
        if ($marcado === 1 && ! self::pedidoCobrado($laboratorio, (string) $pago->pedido, (int) $pago->id)) {
            // En el entorno de pruebas de Redsys no se cobra: que el laboratorio no lo tome por un cobro
            $nota = ($laboratorio->tienda_redsys_real ? '' : 'PRUEBAS, no cobrado: ').'Pagado con tarjeta en la tienda online el '.now()->format('d/m/Y H:i').' (operación '.$pago->orden
                .($autorizacion === '' ? '' : ', autorización '.$autorizacion).').';
            $solicitud = [(string) $pago->solicitud_delegacion, (string) $pago->solicitud_serie, (int) $pago->solicitud_codigo];
            VeolabWebSolicitudes::marcarPagada($solicitud, (string) $pago->pedido, $nota);
            VeolabTiendaCorreo::enviar($laboratorio, $solicitud, true, true);
        }

        return true;
    }

    /** ¿Hay ya un cobro de ese pedido? ($salvo: sin contar ese pago) */
    private static function pedidoCobrado(User $laboratorio, string $pedido, int $salvo = 0): bool
    {
        return DB::table('tienda_pagos')->where('user_id', $laboratorio->id)->where('pedido', $pedido)
            ->where('estado', self::COBRADO)->where('id', '<>', $salvo)->exists();
    }

    private static function buscar(User $laboratorio, string $token): ?object
    {
        if ($token === '' || strlen($token) > 64) {
            return null;
        }

        return DB::table('tienda_pagos')->where('user_id', $laboratorio->id)->where('token', $token)->first();
    }

    private static function nuevo(User $laboratorio, string $pedido, array $solicitud, float $importe): array
    {
        $token = Str::random(48);
        $id = DB::table('tienda_pagos')->insertGetId([
            'user_id' => $laboratorio->id, 'token' => $token, 'pedido' => $pedido,
            'solicitud_delegacion' => $solicitud[0], 'solicitud_serie' => $solicitud[1], 'solicitud_codigo' => $solicitud[2],
            'importe' => round($importe, 2), 'estado' => self::PENDIENTE, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Número de operación de Redsys: 12 caracteres, los primeros cifras, y distinto en cada
        // intento (Redsys no admite repetirlo). El id lo hace único; las letras, que no choque
        // con las operaciones de otro sistema del mismo comercio
        $orden = str_pad((string) ($id % 10000000), 7, '0', STR_PAD_LEFT).strtoupper(Str::random(5));
        DB::table('tienda_pagos')->where('id', $id)->update(['orden' => $orden]);

        $web = rtrim((string) config('veolab.web.url'), '/');
        $tienda = rawurlencode((string) $laboratorio->tienda);
        $vuelta = "{$web}/tienda/{$tienda}/pago/{$token}";
        $formulario = Redsys::formulario((string) $laboratorio->tienda_redsys_clave, (bool) $laboratorio->tienda_redsys_real, [
            'DS_MERCHANT_AMOUNT'             => (string) (int) round($importe * 100),
            'DS_MERCHANT_ORDER'              => $orden,
            'DS_MERCHANT_MERCHANTCODE'       => (string) $laboratorio->tienda_redsys_comercio,
            'DS_MERCHANT_CURRENCY'           => '978',
            'DS_MERCHANT_TRANSACTIONTYPE'    => '0',
            'DS_MERCHANT_TERMINAL'           => (string) ($laboratorio->tienda_redsys_terminal ?: '1'),
            'DS_MERCHANT_MERCHANTURL'        => "{$web}/api/tienda/{$tienda}/redsys",
            'DS_MERCHANT_URLOK'              => $vuelta,
            'DS_MERCHANT_URLKO'              => $vuelta,
            'DS_MERCHANT_PRODUCTDESCRIPTION' => mb_substr('Pedido '.$pedido, 0, 125),
        ]);

        return ['token' => $token, 'redsys' => $formulario];
    }
}
