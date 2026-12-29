<?php

namespace App\Providers;

use App\Support\ApiValidator;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Login: 5 intentos por minuto por laboratorio e IP, y 20 por IP
        // (el token da acceso total al laboratorio).
        // Y 30 por hora a un mismo laboratorio desde cualquier IP: sin él, con muchas IP se
        // prueban muchas contraseñas contra un laboratorio.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by(mb_strtolower((string) $request->input('name')).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
            Limit::perHour(30)->by('laboratorio|'.(is_string($n = $request->input('name')) ? mb_strtolower(trim($n)) : '')),
        ]);

        // Veolab Web: 5 intentos por minuto por email e IP, 20 por IP y 30 por hora a una misma cuenta
        // desde cualquier IP (sin él, con muchas IP se prueban muchas contraseñas contra una cuenta).
        // El email puede no ser texto (email[]=…): se trata como vacío y lo rechaza la validación.
        $email = fn (Request $request) => is_string($e = $request->input('email')) ? mb_strtolower(trim($e)) : '';
        RateLimiter::for('web-login', fn (Request $request) => [
            Limit::perMinute(5)->by($email($request).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
            Limit::perHour(30)->by('cuenta|'.$email($request)),
        ]);
        // Enlaces por email: 3 cada 15 minutos por email (no inundar un buzón) y 10 por IP.
        RateLimiter::for('web-enlace', fn (Request $request) => [
            Limit::perMinutes(15, 3)->by('email|'.$email($request)),
            Limit::perMinutes(15, 10)->by('ip|'.$request->ip()),
        ]);
        RateLimiter::for('web-enlace-verificar', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        // Cambio de contraseña, por cuenta (no lleva email: con web-login todas las cuentas
        // compartirían el mismo contador)
        RateLimiter::for('web-contrasena', fn (Request $request) => Limit::perHour(10)
            ->by('contrasena|'.(Auth::guard('web_usuario')->id() ?? $request->ip())));
        // Cookie CSRF: la pide la web al cargar; sin tope, un bot llenaría la tabla de sesiones
        RateLimiter::for('csrf-cookie', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        // Con sesión de Veolab Web, por cuenta: el throttle:n,m de Laravel cuenta por IP cuando
        // $request->user() está vacío (lo está: la sesión web es de otro guard), y en una oficina
        // todos salen por la misma IP.
        $cuentaWeb = fn (Request $request) => 'cuenta|'.(Auth::guard('web_usuario')->id() ?? $request->ip());
        // Todo /api/web, por cuenta: muy por encima del uso normal (la hoja de resultados calcula al
        // salir de cada casilla), pero frena un script que descargue o consulte sin parar
        RateLimiter::for('web-general', fn (Request $request) => Limit::perMinute(600)->by('general|'.$cuentaWeb($request)));
        // PDF, documentos, firmas, actas y fotos sueltos
        RateLimiter::for('web-descargas', fn (Request $request) => Limit::perMinute(120)->by('descargas|'.$cuentaWeb($request)));
        // Subida de fotos de muestreo (hasta 8 MB cada una): la cola del dispositivo reintenta tras un 429
        RateLimiter::for('web-fotos', fn (Request $request) => Limit::perMinute(40)->by('fotos|'.$cuentaWeb($request)));
        RateLimiter::for('web-exportar', fn (Request $request) => Limit::perMinute(10)->by($cuentaWeb($request)));
        RateLimiter::for('web-pdfs', fn (Request $request) => Limit::perMinute(5)->by($cuentaWeb($request)));
        RateLimiter::for('web-push', fn (Request $request) => Limit::perMinute(30)->by($cuentaWeb($request)));
        RateLimiter::for('web-solicitudes', fn (Request $request) => Limit::perMinute(20)->by($cuentaWeb($request)));
        // Mensajes al laboratorio: cada uno avisa a los empleados que atienden a clientes
        RateLimiter::for('web-mensajes', fn (Request $request) => [
            Limit::perMinute(10)->by($cuentaWeb($request)),
            Limit::perDay(200)->by('dia|'.$cuentaWeb($request)),
        ]);
        // Muestreo: al recuperar la conexión, el dispositivo envía de golpe las tomas guardadas
        RateLimiter::for('web-muestreo', fn (Request $request) => Limit::perMinute(120)->by($cuentaWeb($request)));
        // Resultados: la hoja calcula al salir de cada casilla (sin grabar); quien teclea deprisa hace muchas
        RateLimiter::for('web-resultados', fn (Request $request) => Limit::perMinute(300)->by($cuentaWeb($request)));

        // Tienda online, sin sesión: por IP (las IPv6, por su red /64: cada equipo tiene millones de
        // direcciones). Consultar el catálogo es frecuente (búsqueda al escribir); los pedidos, pocos:
        // 10 cada 10 minutos y 40 al día por IP, contando los que no pasan la validación. El tope por
        // tienda y día cuenta solo los pedidos hechos (TiendaController::pedido).
        $red = function (Request $request): string {
            $ip = (string) $request->ip();
            $binaria = str_contains($ip, ':') ? @inet_pton($ip) : false;

            return $binaria !== false && strlen($binaria) === 16 ? bin2hex(substr($binaria, 0, 8)).'::/64' : $ip;
        };
        RateLimiter::for('tienda', fn (Request $request) => Limit::perMinute(120)->by('tienda|'.$red($request)));
        // Verificar informes: quien compra varios animales lee varios QR seguidos; nadie necesita cientos
        RateLimiter::for('verificar', fn (Request $request) => [
            Limit::perMinute(30)->by('verificar|'.$red($request)),
            Limit::perDay(500)->by('verificar-dia|'.$red($request)),
        ]);
        RateLimiter::for('tienda-configuracion', fn (Request $request) => Limit::perMinutes(10, 30)->by('tienda-configuracion|'.$red($request)));
        RateLimiter::for('tienda-pedido', fn (Request $request) => [
            Limit::perMinutes(10, 10)->by('tienda-pedido|'.$red($request)),
            Limit::perDay(40)->by('tienda-pedido-dia|'.$red($request)),
        ]);
        // Lo que hace quien ya ha comprado (sus muestras, sus bonos, volver a pagar): aparte de los pedidos
        RateLimiter::for('tienda-comprador', fn (Request $request) => [
            Limit::perMinutes(10, 40)->by('tienda-comprador|'.sha1((string) $request->route('token')).'|'.$red($request)),
            Limit::perMinutes(10, 120)->by('tienda-comprador-red|'.$red($request)),
        ]);

        // Mensajes de validación con el nombre del campo tal como se envía.
        Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) =>
            new ApiValidator($translator, $data, $rules, $messages, $attributes));
    }
}
