<?php

/*
|--------------------------------------------------------------------------
| CORS (lo aplica App\Http\Middleware\VeolabCors)
|--------------------------------------------------------------------------
| Veolab Web llama a la API desde su propio dominio (veolab.es reenvía /api y /sanctum a esta API,
| y en desarrollo lo hace el servidor de Vite), así que no necesita CORS; aun así, solo su origen
| (VEOLAB_WEB_URL) y, con APP_ENV=local, los de desarrollo pueden leer las respuestas desde un
| navegador. Para cualquier otro origen no hay cabeceras CORS ni credenciales.
|
| Las rutas con token del laboratorio (/api/v2, /api/login, /api/logout) siguen abiertas como antes
| (cualquier origen, sin credenciales: el token va en la cabecera Authorization, nunca en una
| cookie), porque puede haber integraciones que las llamen desde JavaScript en un navegador.
*/

$origenes = [rtrim((string) env('VEOLAB_WEB_URL', 'https://veolab.es'), '/')];
if (env('APP_ENV') === 'local') {
    array_push($origenes, 'http://localhost:5173', 'http://127.0.0.1:5173', 'https://localhost:5173');
}

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $origenes,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    // Solo afecta a los orígenes permitidos: a los demás no se les responde con cabeceras CORS
    'supports_credentials' => true,

    // Rutas con token: cualquier origen y sin credenciales (como el valor por defecto de Laravel)
    'abiertas' => ['api/v2/*', 'api/v2', 'api/login', 'api/logout'],

];
