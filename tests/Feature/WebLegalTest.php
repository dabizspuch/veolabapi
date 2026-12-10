<?php

namespace Tests\Feature;

use App\Models\WebAviso;
use App\Models\WebUsuario;
use App\Support\VeolabWebUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Requisitos legales de Veolab Web: aceptación de las condiciones de uso con su prueba,
 * laboratorio responsable del tratamiento, conservación de los avisos y borrado de cuentas.
 */
class WebLegalTest extends TestCase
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

    private function cliente(): ?WebUsuario
    {
        return WebUsuario::where('email', 'cliente@ejemplo.com')->first();
    }

    private function sinAceptar(): void
    {
        WebUsuario::query()->update(['condiciones_version' => null, 'condiciones_aceptadas' => null]);
    }

    public function test_sin_aceptar_las_condiciones_no_se_accede_a_los_datos(): void
    {
        $this->sinAceptar();
        $this->entrar()->assertOk()->assertJsonPath('condiciones.aceptadas', false)
            ->assertJsonPath('condiciones.version', '1.0');

        $this->web()->getJson('/api/web/inicio')->assertStatus(403)->assertJsonPath('codigo', 'condiciones');
        $this->web()->getJson('/api/web/avisos')->assertStatus(403)->assertJsonPath('codigo', 'condiciones');
        $this->web()->getJson('/api/web/me')->assertOk();
    }

    public function test_aceptar_guarda_version_fecha_e_ip(): void
    {
        $this->sinAceptar();
        $this->entrar()->assertOk();

        $this->web()->postJson('/api/web/condiciones', ['version' => '0.9'])->assertStatus(422);
        $this->assertNull($this->cliente()->condiciones_aceptadas);

        $this->web()->postJson('/api/web/condiciones', ['version' => '1.0'])->assertOk()
            ->assertJsonPath('condiciones.aceptadas', true);
        $cuenta = $this->cliente();
        $this->assertSame('1.0', $cuenta->condiciones_version);
        $this->assertNotNull($cuenta->condiciones_aceptadas);
        $this->assertSame('127.0.0.1', $cuenta->condiciones_ip);

        $this->web()->getJson('/api/web/avisos')->assertOk();
    }

    public function test_una_version_nueva_de_las_condiciones_se_vuelve_a_pedir(): void
    {
        $this->entrar()->assertOk()->assertJsonPath('condiciones.aceptadas', true);

        config(['veolab.web.condiciones_version' => '2.0']);
        $this->web()->getJson('/api/web/me')->assertOk()->assertJsonPath('condiciones.aceptadas', false)
            ->assertJsonPath('condiciones.version', '2.0');
        $this->web()->getJson('/api/web/inicio')->assertStatus(403);
    }

    public function test_me_identifica_al_laboratorio_responsable(): void
    {
        $this->entrar()->assertOk()->assertJsonPath('responsable.nombre', 'Laboratorio Registrado, S.A.')
            ->assertJsonPath('responsable.privacidad_url', null);

        $this->artisan('veolab:web-privacidad pruebas http://sin-cifrar.example/privacidad')->assertExitCode(1);
        $this->artisan('veolab:web-privacidad pruebas https://laboratorio.example/privacidad')->assertExitCode(0);
        $this->web()->getJson('/api/web/me')->assertOk()
            ->assertJsonPath('responsable.privacidad_url', 'https://laboratorio.example/privacidad');

        $this->artisan('veolab:web-privacidad pruebas')->assertExitCode(0);
        $this->web()->getJson('/api/web/me')->assertJsonPath('responsable.privacidad_url', null);
    }

    public function test_la_politica_de_la_delegacion_manda_sobre_la_del_laboratorio(): void
    {
        Schema::connection('dynamic')->table('ACCDEL', fn (Blueprint $t) => $t->string('DELCPRI')->nullable());
        $this->artisan('veolab:web-privacidad pruebas https://laboratorio.example/privacidad')->assertExitCode(0);
        $this->entrar()->assertOk();

        // Sin la de la delegación, o si no es https, la del laboratorio
        DB::connection('dynamic')->table('ACCDEL')->update(['DELCPRI' => 'http://sin-cifrar.example']);
        $this->web()->getJson('/api/web/me')
            ->assertJsonPath('responsable.privacidad_url', 'https://laboratorio.example/privacidad');

        DB::connection('dynamic')->table('ACCDEL')->update(['DELCPRI' => ' https://delegacion.example/privacidad ']);
        $this->web()->getJson('/api/web/me')
            ->assertJsonPath('responsable.privacidad_url', 'https://delegacion.example/privacidad');
    }

    public function test_el_logotipo_de_la_delegacion(): void
    {
        // Base anterior a Veolab 3.1, sin la tabla: no hay logotipo
        $this->entrar()->assertOk()->assertJsonPath('delegacion.logo', null);
        $this->web()->get('/api/web/delegacion/logo')->assertNotFound();

        Schema::connection('dynamic')->create('ACCLGO', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->integer('LGO1COD');
            $t->integer('LGONTAM')->default(0);
            $t->binary('LGOLIMA')->nullable();
        });
        // La versión del logotipo se recuerda unos minutos: tras cada cambio se olvida
        VeolabWebUser::reiniciar();
        $this->web()->getJson('/api/web/me')->assertJsonPath('delegacion.logo', null);

        // En trozos, con relleno al final de cada uno; los de otra delegación no cuentan
        $png = "\x89PNG\r\n\x1A\n".str_repeat('x', 20);
        DB::connection('dynamic')->table('ACCLGO')->insert([
            ['DEL3COD' => '', 'LGO1COD' => 2, 'LGONTAM' => 18, 'LGOLIMA' => substr($png, 10).'relleno'],
            ['DEL3COD' => '', 'LGO1COD' => 1, 'LGONTAM' => 10, 'LGOLIMA' => substr($png, 0, 10).'relleno'],
            ['DEL3COD' => 'OTRA', 'LGO1COD' => 1, 'LGONTAM' => 4, 'LGOLIMA' => 'GIF8'],
        ]);
        VeolabWebUser::reiniciar();
        $version = $this->web()->getJson('/api/web/me')->json('delegacion.logo');
        $this->assertSame(substr(md5($png), 0, 12), $version);

        $respuesta = $this->web()->get('/api/web/delegacion/logo?v='.$version)->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->assertSame($png, $respuesta->getContent());

        // Lo que no es una imagen conocida no se sirve
        DB::connection('dynamic')->table('ACCLGO')->delete();
        DB::connection('dynamic')->table('ACCLGO')->insert(['DEL3COD' => '', 'LGO1COD' => 1, 'LGONTAM' => 9, 'LGOLIMA' => '<script>']);
        VeolabWebUser::reiniciar();
        $this->web()->getJson('/api/web/me')->assertJsonPath('delegacion.logo', null);
        $this->web()->get('/api/web/delegacion/logo')->assertNotFound();

        // El usuario no tiene delegación (ve todas): el de la primera delegación con logotipo
        DB::connection('dynamic')->table('ACCLGO')->where('DEL3COD', '')->delete();
        DB::connection('dynamic')->table('ACCLGO')->insert(['DEL3COD' => 'CENTRAL', 'LGO1COD' => 1, 'LGONTAM' => 28, 'LGOLIMA' => $png]);
        VeolabWebUser::reiniciar();
        $this->assertSame(substr(md5($png), 0, 12), $this->web()->getJson('/api/web/me')->json('delegacion.logo'));
        $this->web()->get('/api/web/delegacion/logo')->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_los_avisos_antiguos_se_purgan(): void
    {
        $cuenta = $this->cliente();
        foreach (['viejo' => now()->subMonths(13), 'reciente' => now()->subMonths(11)] as $clave => $fecha) {
            $aviso = new WebAviso(['tipo' => 'informe', 'clave' => $clave]);
            $aviso->web_usuario_id = $cuenta->id;
            $aviso->created_at = $fecha;
            $aviso->updated_at = $fecha;
            $aviso->save();
        }

        Artisan::call('schedule:run');
        // La purga es diaria (medianoche): se ejecuta el cierre programado directamente
        collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => $e instanceof \Illuminate\Console\Scheduling\CallbackEvent)
            ->each(fn ($e) => $e->run(app()));

        $this->assertSame(['reciente'], WebAviso::pluck('clave')->all());
    }

    public function test_borrar_una_cuenta_o_todas_las_del_laboratorio(): void
    {
        $cuenta = $this->cliente();
        $aviso = new WebAviso(['tipo' => 'informe', 'clave' => 'a']);
        $aviso->web_usuario_id = $cuenta->id;
        $aviso->save();

        $this->artisan('veolab:web-borrar pruebas nadie@ejemplo.com')->assertExitCode(1);
        $this->artisan('veolab:web-borrar pruebas cliente@ejemplo.com')
            ->expectsConfirmation('Se borran 1 cuenta(s) de pruebas con sus avisos, suscripciones push, enlaces y sesiones. No se puede deshacer. ¿Continuar?', 'yes')
            ->assertExitCode(0);
        $this->assertNull($this->cliente());
        $this->assertSame(0, WebAviso::count());
        $this->assertSame(1, WebUsuario::count());

        $this->artisan('veolab:web-borrar pruebas')
            ->expectsConfirmation('Se borran 1 cuenta(s) de pruebas con sus avisos, suscripciones push, enlaces y sesiones. No se puede deshacer. ¿Continuar?', 'yes')
            ->assertExitCode(0);
        $this->assertSame(0, WebUsuario::count());
    }
}
