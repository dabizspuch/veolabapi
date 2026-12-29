<?php

use App\Models\User;
use App\Models\WebAviso;
use App\Models\WebEnlace;
use App\Models\WebUsuario;
use App\Support\Redsys;
use App\Support\VeolabLicense;
use App\Support\VeolabServicioWeb;
use App\Support\VeolabTenant;
use App\Support\VeolabTienda;
use App\Support\VeolabTiendaPago;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('veolab:licencia {bd : Nombre de la BD del laboratorio}', function (string $bd) {
    config([
        'database.connections.dynamic' => array_merge(config('database.connections.mysql'), ['database' => $bd]),
    ]);

    $names = [1 => 'Gratuita', 2 => 'Profesional', 3 => 'Empresarial', 4 => 'Empresarial* (Verifactu)', 5 => 'Corporativa'];
    $type = VeolabLicense::type('dynamic', $bd);

    $this->line('Patrones configurados: '.(VeolabLicense::configured() ? 'sí' : 'NO'));
    $this->line('Tipo de licencia: '.($type === null ? 'no determinado' : ($names[$type] ?? "desconocido ({$type})")));
    $this->line('Restricciones Verifactu: '.(VeolabLicense::isVerifactu('dynamic', $bd) ? 'SÍ' : 'no'));
    $this->line('Veolab Web contratado: '.(VeolabServicioWeb::contratado($bd) ? 'sí' : 'no'));
})->purpose('Muestra el tipo de licencia Veolab de un laboratorio');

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
    if (! VeolabServicioWeb::contratado($bd)) {
        $this->warn("{$bd} no tiene Veolab Web contratado (Veolab Web en la aplicación de licencias): no podrá entrar");
    }
    if ($this->option('enlace') && $cuenta->activo) {
        $token = WebEnlace::crear($cuenta, false, 24 * 60);
        $this->line('Enlace de primer acceso (24 h, un solo uso):');
        $this->line(rtrim((string) config('veolab.web.url'), '/').'/acceso/enlace?token='.$token);
    }
})->purpose('Crea o actualiza una cuenta de Veolab Web ligada a un usuario de Veolab');

Artisan::command('veolab:web-avisos-email {bd : Nombre de la BD del laboratorio} {estado : si o no}', function (string $bd, string $estado) {
    $laboratorio = User::where('name', $bd)->first();
    if (! $laboratorio || ! in_array($estado, ['si', 'no'], true)) {
        $this->error($laboratorio ? 'El estado es «si» o «no»' : "No existe el laboratorio {$bd}");

        return 1;
    }
    $laboratorio->forceFill(['web_avisos_email' => $estado === 'si'])->save();
    $this->info("Avisos por email de Veolab Web en {$bd}: ".($estado === 'si' ? 'activados' : 'desactivados'));
})->purpose('Activa o desactiva los avisos por email de Veolab Web de un laboratorio (la campana y push siguen)');

Artisan::command('veolab:web-privacidad {bd : Nombre de la BD del laboratorio} {url? : Dirección https de su política de privacidad; vacío la quita}', function (string $bd, ?string $url = null) {
    $laboratorio = User::where('name', $bd)->first();
    if (! $laboratorio) {
        $this->error("No existe el laboratorio {$bd}");

        return 1;
    }
    $url = trim((string) $url);
    if ($url !== '' && (! filter_var($url, FILTER_VALIDATE_URL) || ! str_starts_with($url, 'https://') || strlen($url) > 500)) {
        $this->error('La dirección debe empezar por https:// y tener como mucho 500 caracteres');

        return 1;
    }
    $laboratorio->forceFill(['web_privacidad_url' => $url === '' ? null : $url])->save();
    $this->info("Política de privacidad de {$bd} en Veolab Web: ".($url === '' ? 'sin enlace' : $url));
})->purpose('Indica la política de privacidad del laboratorio (responsable del tratamiento) que enlaza Veolab Web');

Artisan::command('veolab:web-tienda {bd : Nombre de la BD del laboratorio} {identificador? : Identificador público de la URL (veolab.es/tienda/<identificador>)} {--cliente= : Cliente genérico de la tienda: código, o delegación/código; sin indicar, se crea «Venta web»} {--delegacion= : Delegación de los pedidos y del catálogo (vacía: la común)} {--desactivar : Cierra la tienda (conserva su configuración)}', function (string $bd, ?string $identificador = null) {
    $laboratorio = User::where('name', $bd)->first();
    if (! $laboratorio) {
        $this->error("No existe el laboratorio {$bd}");

        return 1;
    }
    if ($this->option('desactivar')) {
        $laboratorio->forceFill(['tienda_activa' => false])->save();
        $this->info("Tienda de {$bd} desactivada");

        return 0;
    }
    $identificador = mb_strtolower(trim((string) ($identificador ?? $laboratorio->tienda)));
    if (! VeolabTienda::identificadorValido($identificador)) {
        $this->error('El identificador lleva solo minúsculas, números y guiones (sin empezar ni acabar en guion), hasta 50 caracteres');

        return 1;
    }
    if (User::where('tienda', $identificador)->where('id', '<>', $laboratorio->id)->exists()) {
        $this->error("El identificador {$identificador} ya es de otro laboratorio");

        return 1;
    }
    $cliente = $this->option('cliente');
    if ($cliente !== null) {
        $partes = explode('/', (string) $cliente, 2);
        [$cliDel, $cliCod] = count($partes) === 2 ? [trim($partes[0]), trim($partes[1])] : ['', trim($partes[0])];
    } else {
        [$cliDel, $cliCod] = [(string) $laboratorio->tienda_cliente_delegacion, (string) $laboratorio->tienda_cliente_codigo];
    }
    $delegacion = $this->option('delegacion') ?? (string) $laboratorio->tienda_delegacion;
    VeolabTenant::conectar($bd);
    if ($cliCod === '') {
        // Sin cliente indicado: el genérico «Venta web» (se crea la primera vez)
        try {
            [$cliDel, $cliCod, $creado] = VeolabTienda::clienteGenerico();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return 1;
        }
        $this->line($creado ? "Creado el cliente {$cliCod} «Venta web»" : "Se usa el cliente {$cliCod} «Venta web», que ya existía");
    }
    $fila = DB::connection('dynamic')->table('SINCLI')->where('DEL3COD', $cliDel)->where('CLI1COD', $cliCod)->first(['CLICNOM', 'CLIBBAJ']);
    if (! $fila || $fila->CLIBBAJ === 'T') {
        $this->error("No existe el cliente {$cliDel}/{$cliCod} o está de baja");

        return 1;
    }
    $laboratorio->forceFill([
        'tienda'                    => $identificador,
        'tienda_activa'             => true,
        'tienda_cliente_delegacion' => $cliDel,
        'tienda_cliente_codigo'     => $cliCod,
        'tienda_delegacion'         => $delegacion,
    ])->save();
    $this->info("Tienda de {$bd} activa en /tienda/{$identificador}, con el cliente {$cliCod} ({$fila->CLICNOM})");
    if (! VeolabServicioWeb::contratado($bd)) {
        $this->warn('Aviso: el laboratorio no tiene Veolab Web contratado; la tienda no se verá hasta que lo tenga');
    }
})->purpose('Activa la tienda online de Veolab Web de un laboratorio, o la desactiva');

Artisan::command('veolab:web-tienda-pago {bd : Nombre de la BD del laboratorio} {--comercio= : Código de comercio (FUC) que da el banco} {--terminal= : Número de terminal (por defecto, 1)} {--clave= : Clave de firma SHA-256 del comercio; sin indicar, se pregunta sin mostrarla} {--real : Entorno real (cobra de verdad)} {--pruebas : Entorno de pruebas de Redsys} {--quitar : Quita el pago con tarjeta}', function (string $bd) {
    $laboratorio = User::where('name', $bd)->first();
    if (! $laboratorio) {
        $this->error("No existe el laboratorio {$bd}");

        return 1;
    }
    if ($this->option('quitar')) {
        $laboratorio->forceFill(['tienda_redsys_comercio' => null, 'tienda_redsys_terminal' => null, 'tienda_redsys_clave' => null, 'tienda_redsys_real' => false])->save();
        $this->info("La tienda de {$bd} ya no cobra con tarjeta");

        return 0;
    }
    $comercio = trim((string) ($this->option('comercio') ?? $laboratorio->tienda_redsys_comercio));
    $terminal = trim((string) ($this->option('terminal') ?? $laboratorio->tienda_redsys_terminal)) ?: '1';
    if (! preg_match('/^\d{1,15}$/', $comercio) || ! preg_match('/^\d{1,3}$/', $terminal)) {
        $this->error('Indica el código de comercio (--comercio) y, si no es el 1, el terminal (--terminal): solo cifras');

        return 1;
    }
    $clave = $this->option('clave');
    if ($clave === null && ((string) $laboratorio->tienda_redsys_clave === '' || $this->option('comercio') !== null)) {
        $clave = $this->secret('Clave de firma SHA-256 del comercio');
    }
    $clave = $clave === null ? (string) $laboratorio->tienda_redsys_clave : trim((string) $clave);
    if (! Redsys::claveValida($clave)) {
        $this->error('La clave no es válida: es la «clave de firma SHA-256» del comercio, de 32 caracteres');

        return 1;
    }
    $real = $this->option('real') ? true : ($this->option('pruebas') ? false : (bool) $laboratorio->tienda_redsys_real);
    if ($real && ! $laboratorio->tienda_redsys_real) {
        // Lo «pagado» en pruebas deja de estarlo
        VeolabTenant::conectar($bd);
        VeolabTiendaPago::anularPruebas($laboratorio);
    }
    $laboratorio->forceFill([
        'tienda_redsys_comercio' => $comercio, 'tienda_redsys_terminal' => $terminal, 'tienda_redsys_clave' => $clave, 'tienda_redsys_real' => $real,
    ])->save();
    $this->info("La tienda de {$bd} cobra con tarjeta: comercio {$comercio}, terminal {$terminal}, entorno ".($real ? 'REAL' : 'de pruebas'));
    if (! $real) {
        $this->line('En pruebas no se cobra de verdad. Cuando el banco dé el visto bueno, repite la orden con --real y la clave real.');
    }
})->purpose('Configura el pago con tarjeta de la tienda de un laboratorio con su TPV virtual de Redsys, o lo quita');

Artisan::command('veolab:web-tienda-cobros', function () {
    $quedan = VeolabTiendaPago::aplicarPendientes();
    $this->line($quedan === 0 ? 'No quedan cobros por aplicar' : "Quedan {$quedan} cobros sin aplicar: mira el registro");

    return $quedan === 0 ? 0 : 1;
})->purpose('Vuelve a intentar los cobros con tarjeta de la tienda que no llegaron a la base del laboratorio');

Artisan::command('veolab:web-borrar {bd : Nombre de la BD del laboratorio} {email? : Cuenta que se borra; sin email, todas las del laboratorio (fin del servicio)}', function (string $bd, ?string $email = null) {
    $laboratorio = User::where('name', $bd)->first();
    if (! $laboratorio) {
        $this->error("No existe el laboratorio {$bd}");

        return 1;
    }
    $cuentas = WebUsuario::where('laboratorio_id', $laboratorio->id)
        ->when($email !== null, fn ($q) => $q->where('email', mb_strtolower(trim((string) $email))))
        ->get();
    if ($cuentas->isEmpty()) {
        $this->error($email !== null ? "No existe la cuenta {$email} en {$bd}" : "{$bd} no tiene cuentas de Veolab Web");

        return 1;
    }
    if (! $this->confirm('Se borran '.$cuentas->count().' cuenta(s) de '.$bd.' con sus avisos, suscripciones push, enlaces y sesiones. No se puede deshacer. ¿Continuar?')) {
        return 1;
    }
    foreach ($cuentas as $cuenta) {
        // Sus sesiones abiertas (driver database); avisos, push y enlaces se borran en cascada
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $cuenta->id)->delete();
        }
        $cuenta->delete();
        $this->line("Borrada {$cuenta->email}");
    }
    $this->warn('Si el usuario sigue en Veolab con ese email y sin baja, la cuenta se creará de nuevo cuando pida un enlace.');
})->purpose('Borra del todo una cuenta de Veolab Web o todas las de un laboratorio (baja o fin del servicio)');

// Veolab Web: informes nuevos de los clientes (campana, push y emails inmediatos) y, cada mañana,
// el resumen diario por email
Schedule::command('veolab:web-avisos')->everyFifteenMinutes()->withoutOverlapping(30);
Schedule::command('veolab:web-avisos --resumen')->dailyAt('08:00')->timezone('Europe/Madrid')->withoutOverlapping(60);

// Tienda: cobros confirmados por el banco que no se pudieron llevar a la base del laboratorio
Schedule::command('veolab:web-tienda-cobros')->everyFiveMinutes()->withoutOverlapping(10);

// Veolab Web: enlaces de acceso caducados hace más de un día
Schedule::call(fn () => WebEnlace::where('caduca', '<', now()->subDay())->delete())->daily();

// Veolab Web: los avisos de la campana se conservan unos meses (veolab.web.avisos_meses)
Schedule::call(fn () => WebAviso::where('created_at', '<', now()->subMonths((int) config('veolab.web.avisos_meses')))->delete())->daily();

// Borra los tokens caducados (requiere el cron de "php artisan schedule:run").
Schedule::command('sanctum:prune-expired --hours=24')->daily();
