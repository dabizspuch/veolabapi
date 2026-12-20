<?php

use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Controllers\CsrfCookieController;

// La de Sanctum (config sanctum.routes = false), con límite: cada visita sin cookie crea una sesión
Route::get('/sanctum/csrf-cookie', [CsrfCookieController::class, 'show'])
    ->middleware('throttle:csrf-cookie')->name('sanctum.csrf-cookie');

Route::get('/', function () {
    return redirect()->away('https://spuch.com');
});

