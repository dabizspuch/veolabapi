<?php

namespace Tests\Feature;

use App\Mail\WebEnlaceMail;
use App\Models\User;
use App\Models\WebEnlace;
use App\Models\WebUsuario;
use App\Support\VeolabTenant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sanctum.stateful' => ['localhost:5173'],
            'database.connections.dynamic' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        VeolabTenant::$conector = fn (string $bd) => null;
        $this->crearBaseLaboratorio();

        $this->laboratorio = User::forceCreate([
            'name' => 'pruebas', 'email' => 'pruebas@spuch.com', 'password' => 'secreta-del-token', 'web_activa' => true,
        ]);
        WebUsuario::create([
            'email' => 'Cliente@Ejemplo.com', 'password' => 'clave-correcta-1', 'laboratorio_id' => $this->laboratorio->id,
            'usuario_delegacion' => '', 'usuario_codigo' => 'cliente1',
        ]);
    }

    protected function tearDown(): void
    {
        VeolabTenant::$conector = null;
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
            foreach (['DEL3COD', 'USU1COD', 'USUCNOM', 'USUBBAJ', 'PER2DEL', 'EMP2DEL', 'CLI2DEL', 'CLI2COD'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['USUNTIP', 'USUNIDI', 'PER2COD', 'EMP2COD'] as $c) {
                $t->integer($c)->nullable();
            }
        });
        $esquema->create('ACCPYF', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->integer('PER3COD');
            $t->string('FUN3COD');
            $t->integer('PYFNACC');
        });

        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert(['MOD1COD' => 'WEB', 'MODBACT' => 'T']);
        $db->table('ACCDEL')->insert(['DEL1COD' => '', 'DELCNOM' => 'Central']);
        $db->table('ACCUSU')->insert([
            'DEL3COD' => '', 'USU1COD' => 'cliente1', 'USUCNOM' => 'Cliente Uno', 'USUNTIP' => 1, 'USUBBAJ' => 'F',
            'PER2DEL' => '', 'PER2COD' => 5, 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
        ]);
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
        $this->laboratorio->forceFill(['web_activa' => false])->save();
        $this->entrar()->assertUnauthorized();
        $this->laboratorio->forceFill(['web_activa' => true])->save();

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
}
