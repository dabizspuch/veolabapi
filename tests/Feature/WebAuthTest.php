<?php

namespace Tests\Feature;

use App\Mail\WebEnlaceMail;
use App\Models\User;
use App\Models\WebEnlace;
use App\Models\WebUsuario;
use App\Support\VeolabConnections;
use App\Support\VeolabServicioWeb;
use App\Support\VeolabTenant;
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
    use RefreshDatabase;

    private const ORIGEN = 'http://localhost:5173';

    private User $laboratorio;

    /** Servicio Veolab Web contratado (lo que respondería spuch.com). */
    private bool $contratado = true;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sanctum.stateful' => ['localhost:5173'],
            'database.connections.dynamic' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        VeolabTenant::$conector = fn (string $bd) => null;
        VeolabConnections::reiniciar();
        VeolabWebUser::reiniciar();
        VeolabConnections::$licencias = fn (string $bd) => 2;
        VeolabServicioWeb::$comprobador = fn (string $bd) => $this->contratado;
        $this->crearBaseLaboratorio();

        $this->laboratorio = User::forceCreate([
            'name' => 'pruebas', 'email' => 'pruebas@spuch.com', 'password' => 'secreta-del-token',
        ]);
        WebUsuario::create([
            'email' => 'Cliente@Ejemplo.com', 'password' => 'clave-correcta-1', 'laboratorio_id' => $this->laboratorio->id,
            'usuario_delegacion' => '', 'usuario_codigo' => 'cliente1',
        ]);
        WebUsuario::create([
            'email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1', 'laboratorio_id' => $this->laboratorio->id,
            'usuario_delegacion' => '', 'usuario_codigo' => 'tecnico1',
        ]);
    }

    protected function tearDown(): void
    {
        VeolabTenant::$conector = null;
        VeolabConnections::$licencias = null;
        VeolabServicioWeb::$comprobador = null;
        VeolabConnections::reiniciar();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function crearBaseLaboratorio(): void
    {
        $esquema = Schema::connection('dynamic');
        $esquema->create('ACCMOD', function (Blueprint $t) {
            $t->string('MOD1COD');
            $t->string('MODBACT')->nullable();
        });
        $esquema->create('ACCDEL', function (Blueprint $t) {
            $t->string('DEL1COD');
            $t->string('DELCNOM')->nullable();
        });
        $esquema->create('ACCUSU', function (Blueprint $t) {
            foreach (['DEL3COD', 'USU1COD', 'USUCNOM', 'USUCEMA', 'USUBBAJ', 'PER2DEL', 'EMP2DEL', 'CLI2DEL', 'CLI2COD'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['USUNTIP', 'USUNIDI', 'PER2COD', 'EMP2COD'] as $c) {
                $t->integer($c)->nullable();
            }
        });
        $esquema->create('ACCPAR', function (Blueprint $t) {
            $t->integer('PAR1COD');
        });
        $esquema->create('ACCCLT', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->string('CLTCTAB');
            $t->string('CLTCSER');
            $t->integer('CLTNVAL');
        });
        $esquema->create('ACCCNX', function (Blueprint $t) {
            $t->integer('CNX1COD');
            foreach (['USU2DEL', 'USU2COD', 'CNXCORI', 'CNXCEQU', 'CNXCTOK'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('CNXTINI')->nullable();
            $t->dateTime('CNXTACT')->nullable();
            $t->integer('SES2COD')->nullable();
        });
        $esquema->create('ACCPYF', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->integer('PER3COD');
            $t->string('FUN3COD');
            $t->integer('PYFNACC');
        });

        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert(['MOD1COD' => 'WEB', 'MODBACT' => 'T']);
        $db->table('ACCPAR')->insert(['PAR1COD' => 1]);
        $db->table('ACCDEL')->insert(['DEL1COD' => '', 'DELCNOM' => 'Central']);
        $db->table('ACCUSU')->insert([
            'DEL3COD' => '', 'USU1COD' => 'cliente1', 'USUCNOM' => 'Cliente Uno', 'USUNTIP' => 1, 'USUBBAJ' => 'F',
            'PER2DEL' => '', 'PER2COD' => 5, 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
        ]);
        foreach (['tecnico1', 'otro1', 'otro2'] as $codigo) {
            $db->table('ACCUSU')->insert([
                'DEL3COD' => '', 'USU1COD' => $codigo, 'USUCNOM' => ucfirst($codigo), 'USUNTIP' => 0, 'USUBBAJ' => 'F',
                'PER2DEL' => '', 'PER2COD' => 5,
            ]);
        }
        $db->table('ACCPYF')->insert([
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_INF', 'PYFNACC' => 1 | 4],
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_SOL', 'PYFNACC' => 3 | 4],
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_MUE', 'PYFNACC' => 0],
        ]);
    }

    private function web(): static
    {
        return $this->withHeaders(['Origin' => self::ORIGEN, 'Referer' => self::ORIGEN.'/acceso']);
    }

    private function entrar(string $password = 'clave-correcta-1')
    {
        return $this->web()->postJson('/api/web/login', ['email' => 'cliente@ejemplo.com', 'password' => $password]);
    }

    public function test_entra_con_email_y_contrasena_y_devuelve_el_usuario(): void
    {
        $this->entrar()->assertOk()->assertExactJson([
            'email'       => 'cliente@ejemplo.com',
            'nombre'      => 'Cliente Uno',
            'laboratorio' => 'pruebas',
            'delegacion'  => ['codigo' => '', 'nombre' => 'Central'],
            'tipo'        => 'cliente',
            'permisos'    => ['LAB_INF' => 'L', 'LAB_SOL' => 'E'],
            'tiene_contrasena' => true,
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

        DB::connection('dynamic')->table('ACCMOD')->update(['MODBACT' => 'F']);
        $this->entrar()->assertUnauthorized();
        DB::connection('dynamic')->table('ACCMOD')->update(['MODBACT' => 'T']);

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

    public function test_si_cambia_el_email_en_veolab_la_cuenta_pasa_al_nuevo(): void
    {
        Mail::fake();
        $this->emailVeolab('tecnico1', 'tecnico.nuevo@ejemplo.com');

        // El email antiguo ya no entra
        $this->entrarTecnico()->assertUnauthorized();

        // El nuevo pide enlace: es la misma cuenta, con el email cambiado
        $this->pedirEnlace('tecnico.nuevo@ejemplo.com')->assertStatus(202);
        $cuenta = WebUsuario::where('usuario_codigo', 'tecnico1')->sole();
        $this->assertSame('tecnico.nuevo@ejemplo.com', $cuenta->email);
        $this->assertNotNull($cuenta->password);
        Mail::assertSent(WebEnlaceMail::class, fn ($mail) => $mail->hasTo('tecnico.nuevo@ejemplo.com'));
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico.nuevo@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();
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
