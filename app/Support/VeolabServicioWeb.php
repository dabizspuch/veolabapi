<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * ¿Tiene el laboratorio contratado Veolab Web? Lo decide SPUCH en la
 * aplicación de licencias (ACCCLI.CLIBONL, «Veolab Online») y se consulta en
 * getversion.php de spuch.com con el número de cliente de la BD, el mismo que
 * envía Veolab al buscar actualizaciones (LIC_ObtenNumeroUnicoBD).
 *
 * La respuesta se guarda unos minutos por BD. Si spuch.com no responde se usa
 * el último valor conocido, para que una caída no deje fuera a todos; sin
 * ninguno, no hay servicio. Sin los patrones de la licencia no se puede
 * calcular el número de cliente: no hay servicio.
 *
 * Requiere la conexión 'dynamic' ya apuntando a la BD del laboratorio.
 */
class VeolabServicioWeb
{
    /** Sustituye la comprobación en los tests: fn (string $bd): bool. */
    public static ?\Closure $comprobador = null;

    public static function contratado(string $bd): bool
    {
        if (self::$comprobador !== null) {
            return (self::$comprobador)($bd);
        }

        $minutos = (int) config('veolab.web.servicio_minutos', 10);

        return (bool) Cache::remember("veolab.web.servicio.{$bd}", now()->addMinutes($minutos),
            fn () => self::segunCliente($bd, VeolabLicense::clientNumber('dynamic', $bd)));
    }

    /** Consulta spuch.com y, si no responde, usa el último valor conocido del laboratorio. */
    public static function segunCliente(string $bd, ?string $cliente): bool
    {
        if ($cliente === null) {
            return false;
        }

        $contratado = self::consultar($cliente);
        if ($contratado === null) {
            return (bool) Cache::get("veolab.web.servicio.{$bd}.ultimo", false);
        }
        Cache::forever("veolab.web.servicio.{$bd}.ultimo", $contratado);

        return $contratado;
    }

    /**
     * Pregunta a spuch.com por el número de cliente: true si tiene Veolab Web,
     * false si no (o el cliente no existe), null si no se ha podido saber.
     */
    public static function consultar(string $cliente): ?bool
    {
        try {
            $respuesta = Http::timeout(5)->get((string) config('veolab.web.servicio_url'), [
                'servicio' => 'web',
                'cliente'  => $cliente,
            ]);
            if ($respuesta->successful() && preg_match('/^web=(-1|0|1)$/', trim($respuesta->body()), $m)) {
                return $m[1] === '1';
            }
            throw new \RuntimeException('Respuesta no válida ('.$respuesta->status().')');
        } catch (\Throwable $e) {
            ServerError::log('web servicio contratado', $e);

            return null;
        }
    }
}
