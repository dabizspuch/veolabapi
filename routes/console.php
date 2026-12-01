<?php

use App\Models\User;
use App\Models\WebEnlace;
use App\Models\WebUsuario;
use App\Support\VeolabLicense;
use App\Support\VeolabTenant;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('veolab:licencia {bd : Nombre de la BD del laboratorio}', function (string $bd) {
    config([
        'database.connections.dynamic' => array_merge(config('database.connections.mysql'), ['database' => $bd]),
    ]);

    $names = [1 => 'Gratuita', 2 => 'Profesional', 3 => 'Empresarial', 4 => 'Empresarial* (Verifactu)', 5 => 'Corporativa'];
    $type = VeolabLicense::type('dynamic', $bd);

    $this->line('Patrones configurados: '.(VeolabLicense::configured() ? 'sí' : 'NO'));
    $this->line('Tipo de licencia: '.($type === null ? 'no determinado' : ($names[$type] ?? "desconocido ({$type})")));
    $this->line('Restricciones Verifactu: '.(VeolabLicense::isVerifactu('dynamic', $bd) ? 'SÍ' : 'no'));
})->purpose('Muestra el tipo de licencia Veolab de un laboratorio');

Artisan::command('veolab:web-laboratorio {bd : Nombre de la BD del laboratorio} {--desactivar : Retira el servicio}', function (string $bd) {
    $laboratorio = User::where('name', $bd)->first();
    if (! $laboratorio) {
        $this->error("No existe el laboratorio {$bd}");

        return 1;
    }
    $laboratorio->forceFill(['web_activa' => ! $this->option('desactivar')])->save();
    $this->info("Veolab Web en {$bd}: ".($laboratorio->web_activa ? 'activo' : 'desactivado'));
})->purpose('Activa o desactiva Veolab Web en un laboratorio');

Artisan::command('veolab:web-usuario {email} {bd : Nombre de la BD del laboratorio} {usuario : Usuario de Veolab, «delegacion.codigo» o «codigo»} {--enlace : Muestra un enlace de primer acceso (24 h)} {--desactivar : Bloquea la cuenta}', function (string $email, string $bd, string $usuario) {
    $laboratorio = User::where('name', $bd)->first();
    if (! $laboratorio) {
        $this->error("No existe el laboratorio {$bd}");

        return 1;
    }
    [$delegacion, $codigo] = str_contains($usuario, '.') ? explode('.', $usuario, 2) : ['', $usuario];

    VeolabTenant::conectar($bd);
    $fila = DB::connection('dynamic')->table('ACCUSU')->where('DEL3COD', $delegacion)->where('USU1COD', $codigo)->first(['USUCNOM', 'USUBBAJ']);
    if (! $fila) {
        $this->error("No existe el usuario de Veolab «{$usuario}» en {$bd}");

        return 1;
    }

    $email = mb_strtolower(trim($email));
    $porEmail = WebUsuario::where('email', $email)->first();
    $porUsuario = WebUsuario::where('laboratorio_id', $laboratorio->id)->where('usuario_delegacion', $delegacion)->where('usuario_codigo', $codigo)->first();
    if ($porEmail && $porUsuario && $porEmail->id !== $porUsuario->id) {
        $this->error("El email {$email} ya es de otra cuenta");

        return 1;
    }
    if ($porEmail && ! $porUsuario) {
        $this->error("El email {$email} ya es de la cuenta de otro usuario de Veolab");

        return 1;
    }
    // Una cuenta por usuario de Veolab: si ya tiene una, se le cambia el email
    $cuenta = $porUsuario ?? new WebUsuario;
    $cuenta->fill([
        'email'              => $email,
        'laboratorio_id'     => $laboratorio->id,
        'usuario_delegacion' => $delegacion,
        'usuario_codigo'     => $codigo,
        'activo'             => ! $this->option('desactivar'),
    ])->save();

    $this->info("Cuenta {$cuenta->email} → {$bd} / {$usuario} ({$fila->USUCNOM})".($cuenta->activo ? '' : ' BLOQUEADA'));
    if ($fila->USUBBAJ === 'T') {
        $this->warn('El usuario de Veolab está de baja: no podrá entrar');
    }
    if (! $laboratorio->web_activa) {
        $this->warn("Veolab Web no está activo en {$bd}: php artisan veolab:web-laboratorio {$bd}");
    }
    if ($this->option('enlace') && $cuenta->activo) {
        $token = WebEnlace::crear($cuenta, false, 24 * 60);
        $this->line('Enlace de primer acceso (24 h, un solo uso):');
        $this->line(rtrim((string) config('veolab.web.url'), '/').'/acceso/enlace?token='.$token);
    }
})->purpose('Crea o actualiza una cuenta de Veolab Web ligada a un usuario de Veolab');

// Veolab Web: enlaces de acceso caducados hace más de un día
Schedule::call(fn () => WebEnlace::where('caduca', '<', now()->subDay())->delete())->daily();

// Borra los tokens caducados (requiere el cron de "php artisan schedule:run").
Schedule::command('sanctum:prune-expired --hours=24')->daily();
