<?php

use App\Http\Middleware\CabecerasSeguridad;
use App\Http\Middleware\VeolabCors;
use App\Http\Middleware\WebEstado;
use App\Support\ServerError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // No hay pantalla de login web: sin token no se redirige a ninguna
        // parte (route('login') no existe y daría un 500).
        $middleware->redirectGuestsTo(fn () => null);

        // Veolab Web: sesión por cookie y CSRF solo para las peticiones que llegan
        // de los dominios de SANCTUM_STATEFUL_DOMAINS (las integraciones con token
        // no la usan). La sesión solo autentica en /api/web (sanctum.guard vacío).
        // WebEstado es el middleware de Sanctum (y hereda su prioridad), salvo que las
        // lecturas de /api/web no necesitan Origin ni Referer (véase la clase).
        $middleware->api(prepend: [WebEstado::class]);

        // CORS: solo el origen de Veolab Web, salvo las rutas con token (config/cors.php)
        $middleware->replace(HandleCors::class, VeolabCors::class);

        // veolab.es reenvía /api y /sanctum a esta API desde el propio servidor: sin esto,
        // todas las peticiones de Veolab Web llegarían con la IP del servidor y los límites
        // de intentos por IP serían comunes a todos. Solo se confía en las IP del propio
        // servidor (VEOLAB_PROXIES, separadas por comas); la IP real se toma de
        // X-Forwarded-For por la derecha, así que un cliente no la puede falsear.
        // Solo X-Forwarded-For y -Proto: el host y el puerto los pondría el cliente, porque el
        // proxy de veolab.es no los sobrescribe.
        $middleware->trustProxies(at: array_values(array_filter(array_map('trim',
            explode(',', (string) env('VEOLAB_PROXIES', '127.0.0.1,::1'))))),
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        // Cabeceras de seguridad en todas las respuestas (el .htaccess de la web no cubre /api)
        $middleware->append(CabecerasSeguridad::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // La API responde siempre en JSON, aunque el cliente no envíe
        // Accept: application/json (sin ella Laravel redirige o devuelve HTML).
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'No autenticado'], 401);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(
                    ['message' => 'Demasiados intentos; vuelva a intentarlo más tarde'],
                    429,
                    $e->getHeaders()
                );
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Recurso no encontrado'], 404);
            }
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Método no permitido'], 405, $e->getHeaders());
            }
        });

        // Errores no controlados: se registran con una referencia (sin que un
        // fallo del propio registro tape el error) y la API responde 500 con
        // esa referencia en lugar del "Server Error" genérico de Laravel.
        $exceptions->report(function (Throwable $e) {
            $request = request();
            $request->attributes->set('error_reference',
                ServerError::log('v2 no controlado '.$request->method().' '.$request->path(), $e));

            return false;
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') || $e instanceof HttpExceptionInterface || $e instanceof HttpResponseException
                || $e instanceof ValidationException || $e instanceof AuthenticationException) {
                return null;
            }
            $reference = $request->attributes->get('error_reference')
                ?? ServerError::log('v2 no controlado '.$request->method().' '.$request->path(), $e);

            return response()->json(['message' => 'Error interno del servidor', 'referencia' => $reference], 500);
        });
    })->create();
