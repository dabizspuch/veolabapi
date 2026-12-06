<?php

namespace Tests\Feature;

use App\Models\WebAviso;
use App\Models\WebUsuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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
        $this->entrar()->assertOk()->assertJsonPath('responsable.nombre', 'Central')
            ->assertJsonPath('responsable.privacidad_url', null);

        $this->artisan('veolab:web-privacidad pruebas http://sin-cifrar.example/privacidad')->assertExitCode(1);
        $this->artisan('veolab:web-privacidad pruebas https://laboratorio.example/privacidad')->assertExitCode(0);
        $this->web()->getJson('/api/web/me')->assertOk()
            ->assertJsonPath('responsable.privacidad_url', 'https://laboratorio.example/privacidad');

        $this->artisan('veolab:web-privacidad pruebas')->assertExitCode(0);
        $this->web()->getJson('/api/web/me')->assertJsonPath('responsable.privacidad_url', null);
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
