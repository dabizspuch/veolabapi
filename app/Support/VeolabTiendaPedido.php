<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Enlace de los pedidos de la tienda (tienda_pedidos). Quien compra en la tienda no tiene cuenta:
 * el token de su pedido, que solo tiene él, le deja volver a dar los datos de sus muestras
 * (VeolabWebSolicitudes::muestrasPedido). No da acceso a nada más que a ese pedido.
 */
class VeolabTiendaPedido
{
    /**
     * Enlace de un pedido recién hecho. Si ese número ya tenía uno es que se restauró una copia de la base y se ha
     * repetido: el enlace anterior, que tiene otra persona, deja de valer.
     */
    public static function nuevo(User $laboratorio, string $pedido, array $solicitud): string
    {
        DB::table('tienda_pedidos')->where('user_id', $laboratorio->id)->where('solicitud_delegacion', (string) $solicitud[0])
            ->where('solicitud_serie', (string) $solicitud[1])->where('solicitud_codigo', (int) $solicitud[2])->delete();

        return self::acceso($laboratorio, $pedido, $solicitud);
    }

    /** Token del pedido de esa solicitud [delegación, serie, código]; lo crea si aún no tiene. */
    public static function acceso(User $laboratorio, string $pedido, array $solicitud): string
    {
        $suyo = fn () => DB::table('tienda_pedidos')->where('user_id', $laboratorio->id)->where('solicitud_delegacion', (string) $solicitud[0])
            ->where('solicitud_serie', (string) $solicitud[1])->where('solicitud_codigo', (int) $solicitud[2])->value('token');
        $token = $suyo();
        if ($token !== null) {
            return (string) $token;
        }
        $token = Str::random(48);
        try {
            DB::table('tienda_pedidos')->insert([
                'user_id' => $laboratorio->id, 'token' => $token, 'pedido' => mb_substr($pedido, 0, 50),
                'solicitud_delegacion' => (string) $solicitud[0], 'solicitud_serie' => (string) $solicitud[1], 'solicitud_codigo' => (int) $solicitud[2],
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Dos peticiones a la vez (el aviso del banco y la vuelta del comprador): vale el que entró
            return (string) $suyo();
        }

        return $token;
    }

    /** La solicitud [delegación, serie, código] de ese token, o null si no existe. */
    public static function solicitud(User $laboratorio, string $token): ?array
    {
        if ($token === '' || strlen($token) > 64) {
            return null;
        }
        $fila = DB::table('tienda_pedidos')->where('user_id', $laboratorio->id)->where('token', $token)->first();

        return $fila ? [(string) $fila->solicitud_delegacion, (string) $fila->solicitud_serie, (int) $fila->solicitud_codigo] : null;
    }
}
