<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
 *  - Cobrado: primero se anota en la base central y después se aplica en la del laboratorio (aplicar): la
 *    solicitud queda pagada (SOLBPAG) y sus bonos, pagados y con la caducidad contando desde ese momento. Son dos
 *    bases: si la segunda falla, el cobro queda sin aplicar (aplicado_en) y se reintenta al consultarlo y cada
 *    pocos minutos (veolab:web-tienda-cobros). Solo se da por cobrado lo que firma Redsys y por el importe del pedido.
 *  - Un cobro que no corresponde (pedido ya pagado, cancelado o que ya no existe) no se da por bueno: queda anotado
 *    en la solicitud y se avisa por correo al laboratorio para que lo devuelva.
 *
 * iniciar y reintentar requieren 'dynamic' en la BD del laboratorio; confirmar y estado, no: un cobro se reconoce
 * aunque la tienda esté cerrada o la base del laboratorio no responda.
 */
class VeolabTiendaPago
{
    public const PENDIENTE = 'P';

    public const COBRADO = 'C';

    public const DENEGADO = 'D';

    /** Cobros que hay que devolver o revisar (incidencia). */
    public const DUPLICADO = 'duplicado';

    public const CERRADO = 'cerrado';           // Pedido cancelado o rechazado

    public const NO_EXISTE = 'noExiste';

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
            (float) ($pedido['total'] ?? $pedido['importe']), (string) ($pedido['uuid'] ?? ''));
    }

    /** Otro intento de un pago que no se llegó a cobrar; null si no existe o el pedido ya no se puede pagar así. */
    public static function reintentar(User $laboratorio, string $token): ?array
    {
        $pago = self::buscar($laboratorio, $token);
        if (! $pago || self::cobroDelPedido($pago) !== null) {
            return null;
        }
        $solicitud = self::solicitud($pago);
        // Ya pagado por transferencia, cancelado, rechazado o con otro importe: que lo vea con el laboratorio
        if (! VeolabWebSolicitudes::pedidoPagable($solicitud, (string) $pago->huella, (float) $pago->importe)) {
            return null;
        }

        return self::nuevo($laboratorio, (string) $pago->pedido, $solicitud, (float) $pago->importe, (string) $pago->huella);
    }

    /** Cómo va un pago, para la tienda: pedido, importe, estado (P, C o D) e incidencia. Null si no existe. */
    public static function estado(User $laboratorio, string $token): ?array
    {
        $pago = self::buscar($laboratorio, $token);
        if (! $pago) {
            return null;
        }
        if ($pago->estado === self::COBRADO && $pago->aplicado_en === null) {
            self::aplicarPendiente($laboratorio, $pago);
            $pago = self::buscar($laboratorio, $token);
        }
        // Si otro intento del mismo pedido se cobró, el pedido está pagado
        $cobro = $pago->estado === self::COBRADO ? $pago : self::cobroDelPedido($pago);

        return [
            'pedido'     => (string) $pago->pedido,
            'importe'    => (float) $pago->importe,
            'estado'     => $cobro !== null ? self::COBRADO : (string) $pago->estado,
            // El laboratorio tiene que devolver este cobro
            'incidencia' => $cobro?->incidencia,
            // Pagado: el enlace del pedido, para seguir con los datos de las muestras
            'acceso'     => $cobro !== null && in_array($cobro->incidencia, [null, self::DUPLICADO], true)
                ? VeolabTiendaPedido::acceso($laboratorio, (string) $pago->pedido, self::solicitud($pago)) : null,
        ];
    }

    /**
     * Resultado que comunica Redsys (su aviso o la vuelta del comprador). Solo cuenta si la firma
     * es la del comercio y el importe, el del pago. Devuelve si se ha reconocido.
     */
    public static function confirmar(User $laboratorio, string $parametros, string $firma): bool
    {
        // La operación, sin fiarse todavía: solo sirve para buscar el pago y la clave con la que empezó
        $orden = Redsys::orden($parametros);
        $pago = $orden === '' ? null : DB::table('tienda_pagos')->where('user_id', $laboratorio->id)->where('orden', $orden)->first();
        if (! $pago) {
            return false;
        }
        $clave = $pago->clave !== null ? Crypt::decryptString((string) $pago->clave) : (string) $laboratorio->tienda_redsys_clave;
        $datos = $clave === '' ? null : Redsys::leer($clave, $parametros, $firma);
        if ($datos === null || (int) ($datos['Ds_Amount'] ?? -1) !== (int) round((float) $pago->importe * 100)) {
            Log::warning('tienda pago: aviso no reconocido de la operación '.$orden.' ('.($datos === null ? 'firma' : 'importe').')');

            return false;
        }

        $respuesta = mb_substr((string) ($datos['Ds_Response'] ?? ''), 0, 10);
        if (! Redsys::autorizado($datos)) {
            // Una denegación atrasada no deshace un cobro
            DB::table('tienda_pagos')->where('id', $pago->id)->where('estado', '<>', self::COBRADO)
                ->update(['estado' => self::DENEGADO, 'respuesta' => $respuesta, 'updated_at' => now()]);

            return true;
        }

        // Lo primero, que conste el cobro: aunque lo demás falle, ya no se pierde
        DB::table('tienda_pagos')->where('id', $pago->id)->where('estado', '<>', self::COBRADO)->update([
            'estado' => self::COBRADO, 'respuesta' => $respuesta, 'pagado_en' => now(), 'updated_at' => now(),
            'autorizacion' => mb_substr(trim((string) ($datos['Ds_AuthorisationCode'] ?? '')), 0, 20),
        ]);
        self::aplicarPendiente($laboratorio, $pago);

        return true;
    }

    /** Vuelve a intentar los cobros que no se pudieron llevar a la base del laboratorio. Devuelve cuántos quedan. */
    public static function aplicarPendientes(): int
    {
        $quedan = 0;
        foreach (DB::table('tienda_pagos')->where('estado', self::COBRADO)->whereNull('aplicado_en')->orderBy('id')->limit(200)->get() as $pago) {
            $laboratorio = User::find($pago->user_id);
            $quedan += $laboratorio && self::aplicarPendiente($laboratorio, $pago) ? 0 : 1;
        }

        return $quedan;
    }

    /** Lleva el cobro a la base del laboratorio. Un fallo se registra y queda para el siguiente intento. */
    private static function aplicarPendiente(User $laboratorio, object $pago): bool
    {
        try {
            // De uno en uno por pedido: el aviso y la vuelta del comprador llegan casi a la vez
            return Cache::lock('tienda.cobro.'.$laboratorio->id.'.'.$pago->pedido, 60)
                ->block(10, fn () => self::aplicar($laboratorio, (int) $pago->id));
        } catch (\Throwable $e) {
            ServerError::log('tienda cobro sin aplicar, operación '.$pago->orden, $e);

            return false;
        }
    }

    private static function aplicar(User $laboratorio, int $id): bool
    {
        $pago = DB::table('tienda_pagos')->where('id', $id)->first();
        if ($pago->estado !== self::COBRADO || $pago->aplicado_en !== null) {
            return true;
        }
        VeolabTienda::conectar($laboratorio);
        $solicitud = self::solicitud($pago);
        $real = (bool) ($pago->real ?? $laboratorio->tienda_redsys_real);
        // En el entorno de pruebas de Redsys no se cobra: que el laboratorio no lo tome por un cobro
        $nota = ($real ? '' : 'PRUEBAS, no cobrado: ').'Pagado con tarjeta en la tienda online el '.now()->parse($pago->pagado_en)->format('d/m/Y H:i')
            .' (operación '.$pago->orden.((string) $pago->autorizacion === '' ? '' : ', autorización '.$pago->autorizacion).').';
        $resultado = VeolabWebSolicitudes::cobrarPedido($solicitud, (string) $pago->pedido, (string) $pago->huella, (string) $pago->orden, $nota);
        DB::table('tienda_pagos')->where('id', $id)->update(['aplicado_en' => now(), 'incidencia' => $resultado === '' ? null : $resultado, 'updated_at' => now()]);

        if ($resultado === '') {
            VeolabTiendaCorreo::enviar($laboratorio, $solicitud, true, true, ! $real);
        } else {
            $importe = number_format((float) $pago->importe, 2, ',', '.').' €';
            Log::warning("tienda pago: cobro por devolver ({$resultado}), operación {$pago->orden}, {$laboratorio->name}");
            if ($real) {
                VeolabTiendaCorreo::avisarLaboratorio($laboratorio, 'Cobro por devolver: pedido '.$pago->pedido,
                    'Se ha cobrado con tarjeta un pedido de la tienda online que '.match ($resultado) {
                        self::DUPLICADO => 'ya estaba pagado',
                        self::CERRADO   => 'está cancelado o rechazado',
                        default         => 'ya no existe en Veolab',
                    }.".\n\nPedido: {$pago->pedido}\nImporte: {$importe}\nOperación de Redsys: {$pago->orden}\nAutorización: {$pago->autorizacion}"
                    ."\n\nDevuélvelo desde el panel de Redsys de tu banco, si procede.");
            }
        }

        return true;
    }

    /**
     * Al pasar del entorno de pruebas al real, lo «pagado» en pruebas deja de estarlo: los pedidos y sus bonos vuelven
     * a quedar sin pagar y se pueden pagar de verdad. Requiere 'dynamic' en la BD del laboratorio.
     */
    public static function anularPruebas(User $laboratorio): void
    {
        $pagos = DB::table('tienda_pagos')->where('user_id', $laboratorio->id)->where('estado', self::COBRADO)
            ->where(fn ($w) => $w->where('real', false)->orWhereNull('real'))->get();
        foreach ($pagos as $pago) {
            if ($pago->incidencia === null) {
                VeolabWebSolicitudes::anularCobroPruebas(self::solicitud($pago), (string) $pago->pedido, (string) $pago->huella, (string) $pago->orden);
            }
            DB::table('tienda_pagos')->where('id', $pago->id)->update(['estado' => self::DENEGADO, 'respuesta' => 'pruebas', 'updated_at' => now()]);
        }
    }

    /** El cobro de ese mismo pedido, si lo hay: el bueno antes que uno por devolver. */
    private static function cobroDelPedido(object $pago): ?object
    {
        return DB::table('tienda_pagos')->where('user_id', $pago->user_id)->where('estado', self::COBRADO)
            ->tap(fn (Builder $q) => (string) $pago->huella !== '' ? $q->where('huella', $pago->huella)
                : $q->where('pedido', $pago->pedido)->whereNull('huella'))
            ->orderByRaw('CASE WHEN incidencia IS NULL THEN 0 ELSE 1 END')->orderBy('id')->first();
    }

    private static function solicitud(object $pago): array
    {
        return [(string) $pago->solicitud_delegacion, (string) $pago->solicitud_serie, (int) $pago->solicitud_codigo];
    }

    private static function buscar(User $laboratorio, string $token): ?object
    {
        if ($token === '' || strlen($token) > 64) {
            return null;
        }

        return DB::table('tienda_pagos')->where('user_id', $laboratorio->id)->where('token', $token)->first();
    }

    private static function nuevo(User $laboratorio, string $pedido, array $solicitud, float $importe, string $huella): array
    {
        $token = Str::random(48);
        $comercio = (string) $laboratorio->tienda_redsys_comercio;
        $terminal = (string) ($laboratorio->tienda_redsys_terminal ?: '1');
        $clave = (string) $laboratorio->tienda_redsys_clave;
        $real = (bool) $laboratorio->tienda_redsys_real;
        $id = DB::table('tienda_pagos')->insertGetId([
            'user_id' => $laboratorio->id, 'token' => $token, 'pedido' => $pedido, 'huella' => $huella === '' ? null : $huella,
            'solicitud_delegacion' => $solicitud[0], 'solicitud_serie' => $solicitud[1], 'solicitud_codigo' => $solicitud[2],
            'importe' => round($importe, 2), 'estado' => self::PENDIENTE, 'created_at' => now(), 'updated_at' => now(),
            // El TPV con el que empieza: si el laboratorio lo cambia mientras tanto, el aviso se firma con este
            'comercio' => $comercio, 'terminal' => $terminal, 'clave' => Crypt::encryptString($clave), 'real' => $real,
        ]);
        // Número de operación de Redsys: 12 caracteres, los primeros cifras, y distinto en cada
        // intento (Redsys no admite repetirlo). El id lo hace único; las letras, que no choque
        // con las operaciones de otro sistema del mismo comercio
        $orden = str_pad((string) ($id % 10000000), 7, '0', STR_PAD_LEFT).strtoupper(Str::random(5));
        DB::table('tienda_pagos')->where('id', $id)->update(['orden' => $orden]);

        $web = rtrim((string) config('veolab.web.url'), '/');
        $tienda = rawurlencode((string) $laboratorio->tienda);
        $vuelta = "{$web}/tienda/{$tienda}/pago/{$token}";
        $formulario = Redsys::formulario($clave, $real, [
            'DS_MERCHANT_AMOUNT'             => (string) (int) round($importe * 100),
            'DS_MERCHANT_ORDER'              => $orden,
            'DS_MERCHANT_MERCHANTCODE'       => $comercio,
            'DS_MERCHANT_CURRENCY'           => '978',
            'DS_MERCHANT_TRANSACTIONTYPE'    => '0',
            'DS_MERCHANT_TERMINAL'           => $terminal,
            'DS_MERCHANT_MERCHANTURL'        => "{$web}/api/tienda/{$tienda}/redsys",
            'DS_MERCHANT_URLOK'              => $vuelta,
            'DS_MERCHANT_URLKO'              => $vuelta,
            'DS_MERCHANT_PRODUCTDESCRIPTION' => mb_substr('Pedido '.$pedido, 0, 125),
        ]);

        return ['token' => $token, 'redsys' => $formulario];
    }
}
