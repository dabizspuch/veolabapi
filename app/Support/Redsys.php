<?php

namespace App\Support;

/**
 * TPV virtual de Redsys por redirección: el comprador paga en la página del banco y Redsys avisa
 * del resultado. Solo la firma y el formato (HMAC_SHA256_V1); qué se cobra y qué se hace al
 * cobrar está en VeolabTiendaPago.
 *
 * La firma: la clave del comercio (base64) cifra con 3DES el número de operación, y con el
 * resultado se hace el HMAC-SHA256 de los parámetros (JSON en base64).
 */
class Redsys
{
    public const URL_REAL = 'https://sis.redsys.es/sis/realizarPago';

    public const URL_PRUEBAS = 'https://sis-t.redsys.es:25443/sis/realizarPago';

    public const VERSION = 'HMAC_SHA256_V1';

    /** Comercio de pruebas de la documentación de Redsys y su clave, que es pública: no cobra nada */
    public const COMERCIO_PRUEBAS = '999008881';

    public const CLAVE_PRUEBAS = 'sq7HjrUOBfKmC576ILgskD5srU870gJ7';

    /** ¿Es una clave de comercio válida? (24 bytes en base64, la de 3DES) */
    public static function claveValida(string $clave): bool
    {
        $bytes = base64_decode($clave, true);

        return $bytes !== false && strlen($bytes) === 24;
    }

    /** Firma en base64 de los parámetros (ya en base64) para ese número de operación. */
    public static function firmar(string $clave, string $orden, string $parametros): string
    {
        $bloques = str_pad($orden, (int) (ceil(strlen($orden) / 8) * 8), "\0");
        $deOperacion = openssl_encrypt($bloques, 'des-ede3-cbc', (string) base64_decode($clave, true),
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 8));
        if ($deOperacion === false) {
            throw new \RuntimeException('No se ha podido firmar la operación de Redsys');
        }

        return base64_encode(hash_hmac('sha256', $parametros, $deOperacion, true));
    }

    /**
     * Lo que el navegador envía a Redsys para empezar el pago: la dirección y los tres campos del
     * formulario. $datos: los DS_MERCHANT_* (con DS_MERCHANT_ORDER).
     *
     * @return array{url: string, campos: array<string, string>}
     */
    public static function formulario(string $clave, bool $real, array $datos): array
    {
        $parametros = base64_encode(json_encode($datos, JSON_UNESCAPED_SLASHES));

        return [
            'url'    => $real ? self::URL_REAL : self::URL_PRUEBAS,
            'campos' => [
                'Ds_SignatureVersion'   => self::VERSION,
                'Ds_MerchantParameters' => $parametros,
                'Ds_Signature'          => self::firmar($clave, (string) $datos['DS_MERCHANT_ORDER'], $parametros),
            ],
        ];
    }

    /** Número de operación de unos parámetros, SIN comprobar su firma: solo para buscar con qué clave comprobarla. */
    public static function orden(string $parametros): string
    {
        $datos = json_decode((string) base64_decode(strtr($parametros, '-_', '+/'), true), true);
        $orden = is_array($datos) ? ($datos['Ds_Order'] ?? $datos['DS_ORDER'] ?? '') : '';

        return is_scalar($orden) ? substr(urldecode((string) $orden), 0, 12) : '';
    }

    /**
     * Lo que dice Redsys (en su aviso o en la vuelta del comprador), solo si la firma es suya:
     * los parámetros Ds_* decodificados. Null si no se entiende o la firma no coincide.
     */
    public static function leer(string $clave, string $parametros, string $firma): ?array
    {
        $json = base64_decode(strtr($parametros, '-_', '+/'), true);
        $datos = $json === false ? null : json_decode($json, true);
        if (! is_array($datos)) {
            return null;
        }
        $datos = array_map(fn ($v) => is_string($v) ? urldecode($v) : $v, $datos);
        $orden = (string) ($datos['Ds_Order'] ?? $datos['DS_ORDER'] ?? '');
        if ($orden === '') {
            return null;
        }
        // Redsys firma en base64 «de URL» (- y _ en lugar de + y /)
        $esperada = strtr(self::firmar($clave, $orden, $parametros), '+/', '-_');

        return hash_equals($esperada, strtr($firma, '+/', '-_')) ? $datos : null;
    }

    /** ¿Autorizó el banco el cobro? (Ds_Response de 0000 a 0099) */
    public static function autorizado(array $datos): bool
    {
        $respuesta = (string) ($datos['Ds_Response'] ?? '');

        return ctype_digit($respuesta) && (int) $respuesta <= 99;
    }
}
