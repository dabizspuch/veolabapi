<?php

namespace App\Providers;

use App\Support\ApiValidator;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by(mb_strtolower((string) $request->input('name')).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        // Veolab Web: 5 intentos por minuto por email e IP, y 20 por IP.
        RateLimiter::for('web-login', fn (Request $request) => [
            Limit::perMinute(5)->by(mb_strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);
        // Enlaces por email: 3 cada 15 minutos por email (no inundar un buzón) y 10 por IP.
        RateLimiter::for('web-enlace', fn (Request $request) => [
            Limit::perMinutes(15, 3)->by('email|'.mb_strtolower((string) $request->input('email'))),
            Limit::perMinutes(15, 10)->by('ip|'.$request->ip()),
        ]);
        RateLimiter::for('web-enlace-verificar', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Mensajes de validación con el nombre del campo tal como se envía.
        Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) =>
            new ApiValidator($translator, $data, $rules, $messages, $attributes));
    }
}
