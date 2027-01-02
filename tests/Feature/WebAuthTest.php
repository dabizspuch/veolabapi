<?php

namespace Tests\Feature;

use App\Mail\WebContrasenaMail;
use App\Mail\WebEnlaceMail;
use App\Models\WebPush;
use App\Models\User;
use App\Models\WebEnlace;
use App\Models\WebUsuario;
use App\Support\VeolabConnections;
use App\Support\VeolabServicioWeb;
use App\Support\VeolabTenant;
use App\Support\VeolabWebRegistro;
use App\Support\VeolabWebUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Acceso de Veolab Web (/api/web): base central y base del laboratorio en
 * SQLite en memoria, con las tablas de Veolab mínimas (ACCMOD, ACCUSU,
 * ACCDEL, ACCPYF).
 */
class WebAuthTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararLaboratorioWeb();
    }

    protected function tearDown(): void
    {
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    public function test_guarda_y_restablece_las_fichas_del_inicio(): void
    {
        $this->entrar()->assertOk();
        $fichas = ['fichas' => ['informes_ultimos', 'accesos'], 'conocidas' => ['accesos', 'informes_cifras', 'informes_ultimos']];
        $this->web()->putJson('/api/web/inicio/fichas', $fichas)->assertNoContent();
        $this->web()->getJson('/api/web/me')->assertJsonPath('inicio', $fichas);

        // Vacía vale (no quiere ninguna); nombres raros, no
        $this->web()->putJson('/api/web/inicio/fichas', ['fichas' => [], 'conocidas' => ['accesos']])->assertNoContent();
        $this->web()->putJson('/api/web/inicio/fichas', ['fichas' => ['<b>'], 'conocidas' => []])->assertUnprocessable();
        $this->web()->getJson('/api/web/me')->assertJsonPath('inicio.fichas', []);

        $this->web()->deleteJson('/api/web/inicio/fichas')->assertNoContent();
        $this->web()->getJson('/api/web/me')->assertJsonPath('inicio', null);
    }

    public function test_los_permisos_de_un_modulo_desactivado_no_cuentan(): void
    {
        // LAB_SOL es del módulo SOL (ACCMYF): desactivado en ACCMOD, el menú no debe ofrecerlo,
        // porque /api/web/solicitudes lo negaría
        $db = DB::connection('dynamic');
        $db->table('ACCMYF')->insert(['MOD3COD' => 'SOL', 'FUN3COD' => 'LAB_SOL']);
        $db->table('ACCMOD')->insert(['MOD1COD' => 'SOL', 'MODBACT' => 'F']);
        $this->entrar()->assertOk()->assertJsonPath('permisos', ['LAB_INF' => 'L']);

        $db->table('ACCMOD')->where('MOD1COD', 'SOL')->update(['MODBACT' => 'T']);
        $this->web()->getJson('/api/web/me')->assertJsonPath('permisos', ['LAB_INF' => 'L', 'LAB_SOL' => 'E']);
    }

    public function test_la_razon_social_de_la_delegacion_es_el_nombre_que_ve_el_cliente(): void
    {
        Schema::connection('dynamic')->table('ACCDEL', fn (Blueprint $t) => $t->string('DELCRAS')->nullable());
        DB::connection('dynamic')->table('ACCDEL')->update(['DELCRAS' => ' Laboratorio Ejemplo, S.L. ']);

        $this->entrar()->assertOk()
            ->assertJsonPath('delegacion.nombre', 'Central')
            ->assertJsonPath('delegacion.razon_social', 'Laboratorio Ejemplo, S.L.')
            ->assertJsonPath('delegacion.laboratorio', 'Laboratorio Ejemplo, S.L.')
            ->assertJsonPath('responsable.nombre', 'Laboratorio Ejemplo, S.L.');
    }

    public function test_sin_razon_social_el_laboratorio_es_la_delegacion_o_la_empresa_registrada(): void
    {
        // «Central» es el nombre de serie: se usa la empresa registrada
        $this->entrar()->assertOk()->assertJsonPath('delegacion.laboratorio', 'Laboratorio Registrado, S.A.');

        DB::connection('dynamic')->table('ACCDEL')->update(['DELCNOM' => 'Laboratorio de Vigo']);
        $this->web()->getJson('/api/web/me')->assertJsonPath('delegacion.laboratorio', 'Laboratorio de Vigo');
    }

    public function test_sin_delegacion_propia_usa_los_datos_de_la_central(): void
    {
        // Como Veolab de una sola delegación: los usuarios en la común (vacía) y ACCDEL solo con la central
        Schema::connection('dynamic')->table('ACCDEL', function (Blueprint $t) {
            $t->string('DELCRAS')->nullable();
            $t->string('DELCEMA')->nullable();
        });
        $db = DB::connection('dynamic');
        $db->table('ACCDEL')->delete();
        $db->table('ACCDEL')->insert(['DEL1COD' => 'CENTRAL', 'DELCNOM' => 'Delegación Central', 'DELCEMA' => 'lab@ejemplo.com']);
        $this->entrar()->assertOk()
            ->assertJsonPath('delegacion.codigo', '')
            ->assertJsonPath('delegacion.laboratorio', 'Laboratorio Registrado, S.A.')
            ->assertJsonPath('responsable.email', 'lab@ejemplo.com');

        $db->table('ACCDEL')->update(['DELCRAS' => 'IberoGen']);
        $this->web()->getJson('/api/web/me')
            ->assertJsonPath('delegacion.laboratorio', 'IberoGen')
            ->assertJsonPath('responsable.nombre', 'IberoGen');
    }

    public function test_entra_con_email_y_contrasena_y_devuelve_el_usuario(): void
    {
        $this->entrar()->assertOk()->assertExactJson([
            'email'       => 'cliente@ejemplo.com',
            'nombre'      => 'Cliente Uno',
            'laboratorio' => VeolabWebUser::idLaboratorio(WebUsuario::where('email', 'cliente@ejemplo.com')->first()),
            'delegacion'  => ['codigo' => '', 'nombre' => 'Central', 'razon_social' => '', 'laboratorio' => 'Laboratorio Registrado, S.A.', 'logo' => null],
            'tipo'        => 'cliente',
            'permisos'    => ['LAB_INF' => 'L', 'LAB_SOL' => 'E'],
            'tiene_contrasena' => true,
            'contrasena_sin_actual' => false,
            'avisos'      => ['email' => 'inmediato', 'email_laboratorio' => true, 'push' => null],
            'inicio'      => null,
            'condiciones' => ['version' => '1.0', 'aceptadas' => true],
            'responsable' => ['nombre' => 'Laboratorio Registrado, S.A.', 'nif' => '', 'direccion' => '', 'email' => '', 'telefono' => '', 'privacidad_url' => null],
        ]);
        $this->web()->getJson('/api/web/me')->assertOk()->assertJsonPath('email', 'cliente@ejemplo.com');
        $this->assertNotNull(WebUsuario::first()->ultimo_acceso);
    }

    public function test_el_email_no_distingue_mayusculas(): void
    {
        $this->web()->postJson('/api/web/login', ['email' => ' CLIENTE@ejemplo.COM ', 'password' => 'clave-correcta-1'])->assertOk();
    }

    public function test_contrasena_incorrecta_y_email_desconocido_dan_el_mismo_401(): void
    {
        $mal = $this->entrar('otra-clave')->assertUnauthorized()->json('message');
        $desconocido = $this->web()->postJson('/api/web/login', ['email' => 'nadie@ejemplo.com', 'password' => 'x'])
            ->assertUnauthorized()->json('message');
        $this->assertSame($mal, $desconocido);
        $this->web()->getJson('/api/web/me')->assertUnauthorized();
    }

    public function test_no_entra_sin_servicio_sin_modulo_de_baja_o_bloqueada(): void
    {
        $this->contratado = false;
        $this->entrar()->assertUnauthorized();
        $this->contratado = true;

        // El módulo WEB se recuerda un minuto: se olvida para no esperar
        DB::connection('dynamic')->table('ACCMOD')->update(['MODBACT' => 'F']);
        VeolabWebUser::reiniciar();
        $this->entrar()->assertUnauthorized();
        DB::connection('dynamic')->table('ACCMOD')->update(['MODBACT' => 'T']);
        VeolabWebUser::reiniciar();

        DB::connection('dynamic')->table('ACCUSU')->update(['USUBBAJ' => 'T']);
        $this->entrar()->assertUnauthorized();
        DB::connection('dynamic')->table('ACCUSU')->update(['USUBBAJ' => 'F']);

        WebUsuario::query()->update(['activo' => false]);
        $this->entrar()->assertUnauthorized();
    }

    public function test_una_baja_en_veolab_corta_la_sesion_abierta(): void
    {
        $this->entrar()->assertOk();
        DB::connection('dynamic')->table('ACCUSU')->update(['USUBBAJ' => 'T']);
        $this->web()->getJson('/api/web/me')->assertUnauthorized();
    }

    public function test_sin_origen_de_veolab_web_no_hay_sesion(): void
    {
        $this->postJson('/api/web/login', ['email' => 'cliente@ejemplo.com', 'password' => 'clave-correcta-1'])->assertStatus(400);
        $this->getJson('/api/web/me')->assertUnauthorized();
    }

    public function test_las_lecturas_no_necesitan_origen_y_las_escrituras_si(): void
    {
        // «Ver PDF» en otra pestaña, recargado o desde un marcador llega sin Origin ni Referer,
        // pero con la cookie de sesión.
        $cookie = $this->entrar()->assertOk()->getCookie((string) config('session.cookie'), false);
        $this->flushHeaders();
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        $this->getJson('/api/web/me')->assertOk();
        $this->postJson('/api/web/logout')->assertUnauthorized();
        $this->web()->getJson('/api/web/me')->assertOk();
    }

    public function test_sin_origen_ni_cookie_no_se_abre_sesion(): void
    {
        // Un bot que pide sin cookie no crea una sesión en cada petición
        $this->entrar()->assertOk();
        $this->flushHeaders();
        $this->getJson('/api/web/me')->assertUnauthorized();
    }

    public function test_la_sesion_web_no_da_acceso_a_la_api_v2(): void
    {
        $this->entrar()->assertOk();
        $this->web()->getJson('/api/v2/clientes')->assertUnauthorized();
    }

    public function test_salir_cierra_la_sesion(): void
    {
        $this->entrar()->assertOk();
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->getJson('/api/web/me')->assertUnauthorized();
    }

    public function test_salir_cierra_la_sesion_aunque_no_conecte_con_la_base_del_laboratorio(): void
    {
        $this->entrar()->assertOk();
        \App\Support\VeolabTenant::$conector = fn (string $bd) => throw new \RuntimeException('Base caída');

        // Las demás rutas avisan del error sin cerrar la sesión...
        $this->web()->getJson('/api/web/me')->assertStatus(500);
        // ...pero salir la cierra igualmente
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->getJson('/api/web/me')->assertUnauthorized();
    }

    public function test_el_enlace_responde_igual_exista_o_no_la_cuenta(): void
    {
        Mail::fake();
        $this->web()->postJson('/api/web/enlace', ['email' => 'nadie@ejemplo.com'])->assertStatus(202);
        Mail::assertNothingSent();

        $this->web()->postJson('/api/web/enlace', ['email' => 'cliente@ejemplo.com', 'remember' => true])->assertStatus(202);
        Mail::assertSent(WebEnlaceMail::class, fn ($mail) => $mail->hasTo('cliente@ejemplo.com'));
        $this->assertSame(1, WebEnlace::count());
        $this->assertTrue(WebEnlace::first()->recordar);
    }

    public function test_el_enlace_abre_la_sesion_una_sola_vez(): void
    {
        $token = WebEnlace::crear(WebUsuario::first(), false, 15);
        $this->assertSame(hash('sha256', $token), WebEnlace::first()->token_hash);

        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $token])->assertOk()->assertJsonPath('tipo', 'cliente');
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $token])->assertUnauthorized();
    }

    public function test_un_enlace_caducado_o_inventado_no_entra(): void
    {
        $token = WebEnlace::crear(WebUsuario::first(), false, 15);
        WebEnlace::query()->update(['caduca' => now()->subMinute()]);
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $token])->assertUnauthorized();
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => 'inventado'])->assertUnauthorized();
        $this->web()->postJson('/api/web/enlace/verificar', [])->assertUnauthorized();
    }

    public function test_solo_vale_el_ultimo_enlace_pedido(): void
    {
        $primero = WebEnlace::crear(WebUsuario::first(), false, 15);
        $segundo = WebEnlace::crear(WebUsuario::first(), false, 15);

        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $primero])->assertUnauthorized();
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $segundo])->assertOk();
    }

    public function test_cambiar_la_contrasena_anula_los_enlaces_pendientes(): void
    {
        $cuenta = WebUsuario::where('email', 'cliente@ejemplo.com')->first();
        $pendiente = WebEnlace::crear($cuenta, false, 15);
        $this->entrar()->assertOk();
        $this->web()->putJson('/api/web/contrasena', ['actual' => 'clave-correcta-1', 'nueva' => 'nueva-clave-2026'])->assertNoContent();
        $this->assertSame(0, WebEnlace::where('web_usuario_id', $cuenta->id)->whereNull('usado')->count());

        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $pendiente])->assertUnauthorized();
    }

    public function test_cambiar_la_contrasena_quita_los_avisos_de_otros_dispositivos_y_lo_avisa(): void
    {
        Mail::fake();
        $cuenta = WebUsuario::where('email', 'cliente@ejemplo.com')->first();
        foreach (['https://fcm.googleapis.com/fcm/send/este', 'https://fcm.googleapis.com/fcm/send/otro'] as $endpoint) {
            WebPush::create(['web_usuario_id' => $cuenta->id, 'endpoint' => $endpoint, 'endpoint_hash' => WebPush::hash($endpoint), 'p256dh' => 'p', 'auth' => 'a']);
        }
        $this->entrar()->assertOk();
        $this->web()->putJson('/api/web/contrasena', ['actual' => 'clave-correcta-1', 'nueva' => 'nueva-clave-2026',
            'push' => 'https://fcm.googleapis.com/fcm/send/este'])->assertNoContent();
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/este'], WebPush::where('web_usuario_id', $cuenta->id)->pluck('endpoint')->all());
        app()->terminate();
        Mail::assertSent(WebContrasenaMail::class, fn ($m) => $m->hasTo('cliente@ejemplo.com'));
    }

    public function test_primera_contrasena_sin_la_actual_y_cambio_con_ella(): void
    {
        WebUsuario::query()->update(['password' => null]);
        $this->entrar()->assertUnauthorized();

        $token = WebEnlace::crear(WebUsuario::first(), false, 15);
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $token])->assertOk();
        $this->web()->putJson('/api/web/contrasena', ['nueva' => 'corta'])->assertStatus(422);
        $this->web()->putJson('/api/web/contrasena', ['nueva' => 'nueva-clave-2026'])->assertNoContent();

        $this->web()->putJson('/api/web/contrasena', ['nueva' => 'otra-clave-2027'])->assertStatus(422);
        $this->web()->putJson('/api/web/contrasena', ['actual' => 'mal', 'nueva' => 'otra-clave-2027'])->assertStatus(422);
        $this->web()->putJson('/api/web/contrasena', ['actual' => 'nueva-clave-2026', 'nueva' => 'otra-clave-2027'])->assertNoContent();

        $this->web()->postJson('/api/web/logout');
        $this->entrar('otra-clave-2027')->assertOk();
    }

    public function test_quien_olvida_la_contrasena_entra_con_un_enlace_y_pone_otra_sin_la_actual(): void
    {
        // Con contraseña: entrar con ella no permite cambiarla sin la actual
        $this->entrar()->assertOk()->assertJsonPath('contrasena_sin_actual', false);
        $this->web()->putJson('/api/web/contrasena', ['nueva' => 'nueva-clave-2026'])->assertStatus(422);
        $this->web()->postJson('/api/web/logout');

        // Con un enlace, sí, una vez
        $token = WebEnlace::crear(WebUsuario::where('email', 'cliente@ejemplo.com')->first(), false, 15);
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $token])->assertOk()->assertJsonPath('contrasena_sin_actual', true);
        $this->web()->getJson('/api/web/me')->assertOk()->assertJsonPath('contrasena_sin_actual', true);
        $this->web()->putJson('/api/web/contrasena', ['nueva' => 'nueva-clave-2026'])->assertNoContent();
        $this->web()->getJson('/api/web/me')->assertOk()->assertJsonPath('contrasena_sin_actual', false);
        $this->web()->putJson('/api/web/contrasena', ['nueva' => 'otra-clave-2027'])->assertStatus(422);

        $this->web()->postJson('/api/web/logout');
        $this->entrar('nueva-clave-2026')->assertOk();
    }

    public function test_el_cambio_sin_la_actual_caduca_una_hora_despues_de_entrar_con_el_enlace(): void
    {
        $token = WebEnlace::crear(WebUsuario::where('email', 'cliente@ejemplo.com')->first(), false, 15);
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $token])->assertOk();

        $this->travel(61)->minutes();
        $this->web()->getJson('/api/web/me')->assertOk()->assertJsonPath('contrasena_sin_actual', false);
        $this->web()->putJson('/api/web/contrasena', ['nueva' => 'nueva-clave-2026'])->assertStatus(422);
    }

    public function test_cambiar_la_contrasena_en_otro_dispositivo_cierra_esta_sesion(): void
    {
        $this->entrar()->assertOk();
        $this->web()->getJson('/api/web/me')->assertOk();

        // Otro dispositivo cambia la contraseña
        WebUsuario::where('email', 'cliente@ejemplo.com')->first()->forceFill(['password' => 'cambiada-en-otro-2026'])->save();
        $this->app['auth']->forgetGuards();   // cada petición real vuelve a leer la cuenta

        $this->web()->getJson('/api/web/me')->assertUnauthorized();
    }

    public function test_limita_los_intentos_de_login(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->entrar('mal')->assertUnauthorized();
        }
        $this->entrar()->assertStatus(429);
    }

    // --- Licencias (ACCCNX, como Licencias.bas de Veolab 3) ---

    private function entrarTecnico()
    {
        return $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1']);
    }

    private function conexion(string $usuario, int $minutosSinLatido = 0, string $origen = 'E'): void
    {
        $momento = now()->subMinutes($minutosSinLatido)->format('Y-m-d H:i:s');
        DB::connection('dynamic')->table('ACCCNX')->insert([
            'CNX1COD' => 900 + DB::connection('dynamic')->table('ACCCNX')->count(), 'USU2DEL' => '', 'USU2COD' => $usuario,
            'CNXCORI' => $origen, 'CNXTINI' => $momento, 'CNXTACT' => $momento,
        ]);
    }

    private function conexionesWeb(string $usuario)
    {
        return DB::connection('dynamic')->table('ACCCNX')->where('USU2COD', $usuario)->where('CNXCORI', 'W')->get();
    }

    public function test_con_auditoria_de_accesos_entrar_y_salir_quedan_en_el_registro_de_cambios(): void
    {
        DB::connection('dynamic')->table('ACCPAR')->update(['PARNAUN' => 1]);

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36')->entrarTecnico()->assertOk();
        $sesion = DB::connection('dynamic')->table('ACCSES')->sole();
        $this->assertSame(['', 1, 'tecnico1', 'F', 'F', 'F'],
            [$sesion->DEL3COD, (int) $sesion->SES1COD, $sesion->USU2COD, $sesion->SESBERR, $sesion->SESBWIN, $sesion->SESBCON]);
        $this->assertSame('Veolab Web · Chrome en Windows · 127.0.0.1', $sesion->SESCOBS);
        $this->assertNotNull($sesion->SESTINI);
        $this->assertNull($sesion->SESTFIN);
        // Como Veolab 3, Gestión de licencias enlaza la conexión con su sesión
        $this->assertSame(1, (int) $this->conexionesWeb('tecnico1')->sole()->SES2COD);

        // Las peticiones siguientes son de la misma sesión
        $this->web()->getJson('/api/web/me')->assertOk();
        $this->assertSame(1, DB::connection('dynamic')->table('ACCSES')->count());

        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->assertNotNull(DB::connection('dynamic')->table('ACCSES')->value('SESTFIN'));
    }

    public function test_con_auditoria_de_accesos_una_contrasena_incorrecta_es_un_acceso_fallido(): void
    {
        DB::connection('dynamic')->table('ACCPAR')->update(['PARNAUN' => 1]);
        // Se anota después de responder (defer), también siendo un 401

        $this->entrar('clave-incorrecta-1')->assertUnauthorized();
        $sesion = DB::connection('dynamic')->table('ACCSES')->sole();
        $this->assertSame(['cliente1', 'T'], [$sesion->USU2COD, $sesion->SESBERR]);
        $this->assertNotNull($sesion->SESTFIN);

        // Un email sin cuenta no es de ningún usuario de Veolab
        $this->web()->postJson('/api/web/login', ['email' => 'nadie@ejemplo.com', 'password' => 'clave-incorrecta-1'])->assertUnauthorized();
        $this->assertSame(1, DB::connection('dynamic')->table('ACCSES')->count());
    }

    public function test_sin_auditoria_de_accesos_no_se_anotan_sesiones(): void
    {
        $this->entrar()->assertOk();
        $this->entrar('clave-incorrecta-1');
        $this->web()->postJson('/api/web/logout')->assertNoContent();

        $this->assertSame(0, DB::connection('dynamic')->table('ACCSES')->count());
        // Ni se gastan números de sesión
        $this->assertSame(0, DB::connection('dynamic')->table('ACCCLT')->where('CLTCTAB', 'ACCSES')->count());
    }

    public function test_reconoce_navegador_y_sistema(): void
    {
        $this->assertSame('Safari en iPhone', VeolabWebRegistro::navegador(
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Edge en Windows', VeolabWebRegistro::navegador(
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0'));
        $this->assertSame('Firefox en Linux', VeolabWebRegistro::navegador('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'));
        $this->assertSame('Chrome en Android', VeolabWebRegistro::navegador(
            'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'));
        $this->assertSame('', VeolabWebRegistro::navegador('curl/8.0'));
    }

    public function test_entrar_registra_la_conexion_web_y_salir_la_borra(): void
    {
        $this->entrarTecnico()->assertOk();
        $conexion = $this->conexionesWeb('tecnico1')->sole();
        $this->assertSame('web:2', $conexion->CNXCTOK);
        $this->assertStringStartsWith('Veolab Web', $conexion->CNXCEQU);

        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->assertCount(0, $this->conexionesWeb('tecnico1'));
    }

    public function test_sin_licencias_libres_no_entra(): void
    {
        $this->conexion('otro1');
        $this->conexion('otro2', 0, 'W');
        $this->entrarTecnico()->assertForbidden()->assertJsonPath('codigo', 'sin_licencias');
        $this->assertCount(0, $this->conexionesWeb('tecnico1'));
        $this->web()->getJson('/api/web/me')->assertUnauthorized();
    }

    public function test_las_conexiones_sin_latido_no_cuentan(): void
    {
        $this->conexion('otro1');
        $this->conexion('otro2', VeolabConnections::MINUTOS_CADUCIDAD + 1);
        $this->entrarTecnico()->assertOk();
    }

    public function test_quien_ya_esta_conectado_no_consume_otra_licencia(): void
    {
        $this->conexion('otro1');
        $this->conexion('tecnico1');
        $this->entrarTecnico()->assertOk();
    }

    public function test_los_clientes_no_consumen_ni_quedan_fuera(): void
    {
        $this->conexion('otro1');
        $this->conexion('otro2');
        $this->entrar()->assertOk();
        $this->assertCount(1, $this->conexionesWeb('cliente1'));
        $this->assertSame(2, VeolabConnections::enUso(VeolabConnections::ahora()));
    }

    public function test_el_latido_se_anota_como_mucho_una_vez_por_minuto(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->entrarTecnico()->assertOk();

        Carbon::setTestNow('2026-12-02 10:00:30');
        $this->web()->getJson('/api/web/me')->assertOk();
        $this->assertSame('2026-12-02 10:00:00', $this->conexionesWeb('tecnico1')->sole()->CNXTACT);

        Carbon::setTestNow('2026-12-02 10:01:05');
        $this->web()->getJson('/api/web/me')->assertOk();
        $this->assertSame('2026-12-02 10:01:05', $this->conexionesWeb('tecnico1')->sole()->CNXTACT);
    }

    public function test_dos_latidos_en_el_mismo_segundo_no_cierran_la_sesion(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->entrarTecnico()->assertOk();

        // Otra petición simultánea ya anotó esta misma hora: el UPDATE no cambia nada en MySQL
        Carbon::setTestNow('2026-12-02 10:01:05');
        DB::connection('dynamic')->table('ACCCNX')->update(['CNXTACT' => '2026-12-02 10:01:05']);
        $this->web()->getJson('/api/web/me')->assertOk();
        $this->assertCount(1, $this->conexionesWeb('tecnico1'));
    }

    public function test_una_conexion_liberada_por_un_administrador_cierra_la_sesion(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->entrarTecnico()->assertOk();
        DB::connection('dynamic')->table('ACCCNX')->delete();

        Carbon::setTestNow('2026-12-02 10:02:00');
        $this->web()->getJson('/api/web/me')->assertUnauthorized();
    }

    public function test_tras_mucho_tiempo_sin_latido_se_registra_de_nuevo(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->entrarTecnico()->assertOk();
        // La conexión caducó y otro proceso la limpió mientras el navegador estaba dormido
        DB::connection('dynamic')->table('ACCCNX')->delete();

        Carbon::setTestNow('2026-12-02 10:30:00');
        $this->web()->getJson('/api/web/me')->assertOk();
        $this->assertCount(1, $this->conexionesWeb('tecnico1'));
    }

    public function test_sin_tabla_de_conexiones_entra_igual(): void
    {
        Schema::connection('dynamic')->drop('ACCCNX');
        VeolabConnections::reiniciar();
        $this->entrarTecnico()->assertOk();
        $this->web()->postJson('/api/web/logout')->assertNoContent();
    }

    // --- Alta automática por el email del usuario de Veolab (ACCUSU.USUCEMA, Veolab 3) ---

    private function emailVeolab(string $usuario, ?string $email, string $baja = 'F'): void
    {
        DB::connection('dynamic')->table('ACCUSU')->where('USU1COD', $usuario)->update(['USUCEMA' => $email, 'USUBBAJ' => $baja]);
    }

    private function pedirEnlace(string $email)
    {
        return $this->web()->postJson('/api/web/enlace', ['email' => $email]);
    }

    public function test_el_email_de_veolab_crea_la_cuenta_sin_contrasena_y_envia_el_enlace(): void
    {
        Mail::fake();
        $this->emailVeolab('otro1', ' Nuevo@Ejemplo.com ');
        $this->pedirEnlace('nuevo@ejemplo.com')->assertStatus(202);

        $cuenta = WebUsuario::where('email', 'nuevo@ejemplo.com')->sole();
        $this->assertSame(['', 'otro1', null], [$cuenta->usuario_delegacion, $cuenta->usuario_codigo, $cuenta->password]);
        Mail::assertSent(WebEnlaceMail::class, fn ($mail) => $mail->hasTo('nuevo@ejemplo.com'));

        $token = WebEnlace::where('web_usuario_id', $cuenta->id)->count();
        $this->assertSame(1, $token);
    }

    public function test_entra_con_el_enlace_y_sabe_que_no_tiene_contrasena(): void
    {
        $this->emailVeolab('otro1', 'nuevo@ejemplo.com');
        Mail::fake();
        $this->pedirEnlace('nuevo@ejemplo.com')->assertStatus(202);
        $token = null;
        Mail::assertSent(WebEnlaceMail::class, function ($mail) use (&$token) {
            preg_match('/token=([A-Za-z0-9]+)/', $mail->render(), $m);
            $token = $m[1] ?? null;

            return true;
        });
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $token])
            ->assertOk()->assertJsonPath('tiene_contrasena', false)->assertJsonPath('nombre', 'Otro1');
    }

    public function test_un_email_repetido_en_veolab_no_crea_cuenta(): void
    {
        Mail::fake();
        $this->emailVeolab('otro1', 'compartido@ejemplo.com');
        $this->emailVeolab('otro2', 'compartido@ejemplo.com');
        $this->pedirEnlace('compartido@ejemplo.com')->assertStatus(202);
        $this->assertSame(0, WebUsuario::where('email', 'compartido@ejemplo.com')->count());
        Mail::assertNothingSent();
    }

    public function test_sin_alta_si_el_usuario_esta_de_baja_o_el_laboratorio_sin_servicio(): void
    {
        Mail::fake();
        $this->emailVeolab('otro1', 'nuevo@ejemplo.com', 'T');
        $this->pedirEnlace('nuevo@ejemplo.com')->assertStatus(202);

        $this->emailVeolab('otro1', 'nuevo@ejemplo.com');
        $this->contratado = false;
        $this->pedirEnlace('nuevo@ejemplo.com')->assertStatus(202);

        $this->assertSame(0, WebUsuario::where('email', 'nuevo@ejemplo.com')->count());
        Mail::assertNothingSent();
    }

    public function test_si_cambia_el_email_en_veolab_la_cuenta_pasa_al_nuevo_sin_la_contrasena_anterior(): void
    {
        Mail::fake();
        $anterior = WebEnlace::crear(WebUsuario::where('usuario_codigo', 'tecnico1')->sole(), false, 15);
        $this->emailVeolab('tecnico1', 'tecnico.nuevo@ejemplo.com');

        // El email antiguo ya no entra
        $this->entrarTecnico()->assertUnauthorized();

        // La persona anterior tenía las notificaciones activadas en su móvil
        $endpoint = 'https://fcm.googleapis.com/fcm/send/anterior';
        WebPush::create(['web_usuario_id' => WebUsuario::where('email', 'tecnico@ejemplo.com')->value('id'), 'endpoint' => $endpoint,
            'endpoint_hash' => WebPush::hash($endpoint), 'p256dh' => 'p', 'auth' => 'a']);

        // El nuevo pide enlace: es la misma cuenta, con el email cambiado
        $this->pedirEnlace('tecnico.nuevo@ejemplo.com')->assertStatus(202);
        $cuenta = WebUsuario::where('usuario_codigo', 'tecnico1')->sole();
        $this->assertSame('tecnico.nuevo@ejemplo.com', $cuenta->email);
        $this->assertSame(0, WebPush::count());
        Mail::assertSent(WebEnlaceMail::class, fn ($mail) => $mail->hasTo('tecnico.nuevo@ejemplo.com'));

        // Puede ser otra persona (usuario reutilizado): la contraseña y los enlaces de la anterior no valen
        $this->assertNull($cuenta->password);
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico.nuevo@ejemplo.com', 'password' => 'clave-correcta-1'])->assertUnauthorized();
        $this->web()->postJson('/api/web/enlace/verificar', ['token' => $anterior])->assertUnauthorized();
    }

    public function test_sin_email_en_veolab_las_cuentas_creadas_a_mano_siguen_valiendo(): void
    {
        $this->emailVeolab('tecnico1', null);
        $this->entrarTecnico()->assertOk();
    }

    public function test_en_bases_sin_email_de_usuario_no_hay_alta_automatica(): void
    {
        Mail::fake();
        Schema::connection('dynamic')->table('ACCUSU', fn (Blueprint $t) => $t->dropColumn('USUCEMA'));
        VeolabWebUser::reiniciar();
        $this->pedirEnlace('nuevo@ejemplo.com')->assertStatus(202);
        Mail::assertNothingSent();
        $this->entrar()->assertOk();
    }

    public function test_servicio_contratado_segun_la_respuesta_de_spuch(): void
    {
        config(['veolab.web.servicio_url' => 'https://spuch.test/getversion.php']);
        Http::fake([
            'spuch.test/*' => Http::sequence()
                ->push('web=1')->push('web=0')->push('web=-1')->push('0'."
")->push('', 500),
        ]);

        $this->assertTrue(VeolabServicioWeb::consultar('123'));
        $this->assertFalse(VeolabServicioWeb::consultar('123'));
        $this->assertFalse(VeolabServicioWeb::consultar('123'));
        $this->assertNull(VeolabServicioWeb::consultar('123'));
        $this->assertNull(VeolabServicioWeb::consultar('123'));

        Http::assertSent(fn ($r) => $r['servicio'] === 'web' && $r['cliente'] === '123');
    }

    public function test_la_tienda_contratada_se_consulta_y_se_recuerda_aparte(): void
    {
        config(['veolab.web.servicio_url' => 'https://spuch.test/getversion.php']);
        Http::fake(['spuch.test/*' => Http::sequence()->push('web=1')->push('tienda=0')->push('web=1')->push('tienda=1')->push('', 500)]);

        $this->assertTrue(VeolabServicioWeb::segunCliente('pruebas', '123'));
        $this->assertFalse(VeolabServicioWeb::segunCliente('pruebas', '123', VeolabServicioWeb::TIENDA));
        // La respuesta de otro servicio no vale: sigue el último valor de la tienda
        $this->assertFalse(VeolabServicioWeb::segunCliente('pruebas', '123', VeolabServicioWeb::TIENDA));
        $this->assertTrue(VeolabServicioWeb::segunCliente('pruebas', '123', VeolabServicioWeb::TIENDA));
        $this->assertTrue(VeolabServicioWeb::segunCliente('pruebas', '123', VeolabServicioWeb::TIENDA));
        Http::assertSent(fn ($r) => $r['servicio'] === 'tienda' && $r['cliente'] === '123');
    }

    public function test_servicio_sin_patrones_de_licencia_no_hay_servicio_ni_consulta(): void
    {
        VeolabServicioWeb::$comprobador = null;
        config(['veolab.license.busqueda' => null]);
        Http::fake();

        $this->assertFalse(VeolabServicioWeb::contratado('pruebas'));
        Http::assertNothingSent();
    }

    public function test_servicio_sin_respuesta_usa_el_ultimo_valor_conocido(): void
    {
        config(['veolab.web.servicio_url' => 'https://spuch.test/getversion.php']);
        Http::fake([
            'spuch.test/*' => Http::sequence()->push('', 500)->push('web=1')->push('', 500)->push('web=0')->push('', 500),
        ]);

        // Nunca ha respondido: no hay servicio
        $this->assertFalse(VeolabServicioWeb::segunCliente('pruebas', '123'));
        // Responde que sí y luego falla: sigue valiendo el sí
        $this->assertTrue(VeolabServicioWeb::segunCliente('pruebas', '123'));
        $this->assertTrue(VeolabServicioWeb::segunCliente('pruebas', '123'));
        // Se da de baja y luego falla: sigue valiendo el no
        $this->assertFalse(VeolabServicioWeb::segunCliente('pruebas', '123'));
        $this->assertFalse(VeolabServicioWeb::segunCliente('pruebas', '123'));
        // Sin número de cliente no se consulta
        $this->assertFalse(VeolabServicioWeb::segunCliente('pruebas', null));
        Http::assertSentCount(5);
    }

    public function test_servicio_se_guarda_unos_minutos_por_laboratorio(): void
    {
        VeolabServicioWeb::$comprobador = null;
        Cache::put('veolab.web.servicio.pruebas', true, now()->addMinutes(10));
        Http::fake();

        $this->assertTrue(VeolabServicioWeb::contratado('pruebas'));
        Http::assertNothingSent();
    }
}
