<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * ¿Tiene el laboratorio contratado Veolab Web o la tienda online? Lo decide SPUCH en la
 * aplicación de licencias (ACCCLI.CLIBONL y CLIBTIE) y se consulta en
 * getversion.php de spuch.com con el número de cliente de la BD, el mismo que
 * envía Veolab al buscar actualizaciones (LIC_ObtenNumeroUnicoBD).
 *
 * La tienda funciona sobre Veolab Web: spuch.com solo la da por contratada con los dos.
 *
 * La respuesta se guarda unos minutos por BD y servicio. Si spuch.com no responde se usa
 * el último valor conocido, para que una caída no deje fuera a todos; sin
 * ninguno, no hay servicio. Sin los patrones de la licencia no se puede
 * calcular el número de cliente: no hay servicio.
 *
 * Requiere la conexión 'dynamic' ya apuntando a la BD del laboratorio.
 */
class VeolabServicioWeb
{
    public const WEB = 'web';
    public const TIENDA = 'tienda';

    /** Sustituye la comprobación en los tests: fn (string $bd, string $servicio): bool. */
    public static ?\Closure $comprobador = null;

    public static function contratado(string $bd, string $servicio = self::WEB): bool
    {
        if (self::$comprobador !== null) {
            return (self::$comprobador)($bd, $servicio);
        }

        $minutos = (int) config('veolab.web.servicio_minutos', 10);

        return (bool) Cache::remember(self::clave($bd, $servicio), now()->addMinutes($minutos),
            fn () => self::segunCliente($bd, VeolabLicense::clientNumber('dynamic', $bd), $servicio));
    }

    private static function clave(string $bd, string $servicio): string
    {
        return "veolab.{$servicio}.servicio.{$bd}";
    }

    /** Consulta spuch.com y, si no responde, usa el último valor conocido del laboratorio. */
    public static function segunCliente(string $bd, ?string $cliente, string $servicio = self::WEB): bool
    {
        if ($cliente === null) {
            return false;
        }

        $contratado = self::consultar($cliente, $servicio);
        if ($contratado === null) {
            return (bool) Cache::get(self::clave($bd, $servicio).'.ultimo', false);
        }
        Cache::forever(self::clave($bd, $servicio).'.ultimo', $contratado);

        return $contratado;
    }

    /**
     * Pregunta a spuch.com por el número de cliente: true si tiene el servicio,
     * false si no (o el cliente no existe), null si no se ha podido saber.
     */
    public static function consultar(string $cliente, string $servicio = self::WEB): ?bool
    {
        try {
            $respuesta = Http::timeout(5)->get((string) config('veolab.web.servicio_url'), [
                'servicio' => $servicio,
                'cliente'  => $cliente,
            ]);
            if ($respuesta->successful() && preg_match('/^'.$servicio.'=(-1|0|1)$/', trim($respuesta->body()), $m)) {
                return $m[1] === '1';
            }
            throw new \RuntimeException('Respuesta no válida ('.$respuesta->status().')');
        } catch (\Throwable $e) {
            ServerError::log($servicio.' servicio contratado', $e);

            return null;
        }
    }
}
