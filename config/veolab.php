<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Licencia de Veolab
    |--------------------------------------------------------------------------
    |
    | Patrones de cifrado de la licencia (Encriptacion.bas), en base64. Son
    | SECRETOS: van solo en el .env del servidor, nunca en el repositorio.
    | Sin ellos la licencia no se puede descifrar y la API aplica siempre las
    | restricciones de Verifactu (el caso de una API desplegada por un cliente).
    |
    */

    'license' => [
        'busqueda'          => env('VEOLAB_ENC_BUSQUEDA'),
        'encripta3'         => env('VEOLAB_ENC_ENCRIPTA3'),
        'busqueda_numeros'  => env('VEOLAB_ENC_BUSQUEDA_NUMEROS'),
        'encriptan'         => env('VEOLAB_ENC_ENCRIPTAN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Contraseñas de los usuarios de Veolab
    |--------------------------------------------------------------------------
    |
    | Desde la base de datos 3.0 ACCUSU.USUCCON es un hash PBKDF2 y no usa
    | patrones (VeolabPassword). En las anteriores se guarda con ENC_Encripta
    | (Encriptacion.bas) con los patrones ENC_PATRON_BUSQUEDA (el mismo
    | 'busqueda' de la licencia) y ENC_PATRON_ENCRIPTA1, en base64 de
    | Windows-1252. SECRETOS: solo en el .env. Sin ellos la API no puede poner
    | contraseñas en bases anteriores a 3.0 (422).
    |
    */

    'password' => [
        'busqueda'  => env('VEOLAB_ENC_BUSQUEDA'),
        'encripta1' => env('VEOLAB_ENC_ENCRIPTA1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Veolab Web
    |--------------------------------------------------------------------------
    |
    | Dirección pública de la aplicación (para los enlaces de los correos) y
    | caducidad de los enlaces de acceso por email. Los dominios desde los que
    | se abre sesión van en SANCTUM_STATEFUL_DOMAINS.
    |
    | Los servicios contratados (Veolab Web y la tienda, en la aplicación de
    | licencias de SPUCH) se consultan en getversion.php y se guardan unos minutos.
    |
    */

    'web' => [
        'url'              => env('VEOLAB_WEB_URL', 'https://veolab.es'),
        'enlace_minutos'   => 15,
        'servicio_url'     => env('VEOLAB_SERVICIO_URL', 'https://www.spuch.com/private/getversion.php'),
        'servicio_minutos' => 10,
        // Comprobación del NIF-IVA de las empresas de la UE que compran en la tienda
        'vies_url'         => env('VEOLAB_VIES_URL', 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number'),

        // Versión vigente de las condiciones de uso (la misma que publica la web). Al cambiarla,
        // todas las cuentas tienen que aceptarlas de nuevo en su siguiente acceso.
        'condiciones_version' => '1.0',
        // Los avisos de la campana se borran pasados estos meses (información de privacidad)
        'avisos_meses'        => 12,

        // Notificaciones push (Web Push con VAPID). Claves SECRETAS solo en el .env; se crean con
        // «php artisan veolab:web-push-claves». Sin ellas no se ofrece push.
        'push' => [
            'publica' => env('VEOLAB_PUSH_PUBLICA'),
            'privada' => env('VEOLAB_PUSH_PRIVADA'),
            'asunto'  => env('VEOLAB_PUSH_ASUNTO', env('VEOLAB_WEB_URL', 'https://veolab.es')),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Separador decimal
    |--------------------------------------------------------------------------
    |
    | Veolab escribe los números de los campos de texto (resultados, rangos,
    | descuentos...) con la configuración regional de cada equipo; dentro de
    | un laboratorio es la misma para todos. La API lo toma de aquí (uno por
    | servidor: los laboratorios de cada VPS comparten país) para guardar los
    | números que recibe y los textos que genera. "," o ".".
    |
    */

    'decimal_separator' => env('VEOLAB_SEPARADOR_DECIMAL', ',') === '.' ? '.' : ',',

    /*
    |--------------------------------------------------------------------------
    | Avisos de servicio de SPUCH
    |--------------------------------------------------------------------------
    |
    | GET /avisos-servicio los lee de getnotice.php en spuch.com, como Veolab.
    | 'server' es el nombre del VPS tal como lo tienen los clientes en su
    | conexión (veolab.es): sirve para los avisos dirigidos a un VPS. Si está
    | vacío, el VPS se toma de la ficha del cliente en la web de licencias.
    |
    */

    'service_notices' => [
        'url'           => env('VEOLAB_AVISOS_URL', 'https://www.spuch.com/private/getnotice.php'),
        'server'        => env('VEOLAB_AVISOS_SERVIDOR', ''),
        'cache_seconds' => 60,
    ],

];
