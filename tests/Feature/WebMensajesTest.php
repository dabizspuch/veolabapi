<?php

namespace Tests\Feature;

use App\Models\WebUsuario;
use App\Support\VeolabVersion;
use App\Support\VeolabWebAvisos;
use App\Support\VeolabWebMensajes;
use App\Support\VeolabWebUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Mensajes de Veolab Web (/api/web/mensajes): cliente1 (perfil 5, MEN_MEN escritura) habla con el
 * laboratorio; otro1 (perfil 6) atiende los mensajes de clientes. Operaciones de InformesDePrueba:
 * la 1 es de su cliente y la ve; la 5 es de otro cliente.
 */
class WebMensajesTest extends TestCase
{
    use InformesDePrueba;
    use LaboratorioWeb;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararLaboratorioWeb();
        $this->crearTablasInformes();
        $this->crearTablasMensajes();
        $this->entrar()->assertOk();
    }

    protected function tearDown(): void
    {
        VeolabVersion::forget();
        VeolabWebMensajes::reiniciar();
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function crearTablasMensajes(): void
    {
        $esquema = Schema::connection('dynamic');
        $esquema->create('MENMEN', function (Blueprint $t) {
            foreach (['DEL3COD', 'MENCDES', 'USO2DEL', 'USO2COD', 'USD2DEL', 'USD2COD', 'USL2DEL', 'USL2COD', 'MENCTIP',
                'OPE2DEL', 'OPE2SER', 'SOL2DEL', 'SOL2SER', 'FAC2DEL', 'FAC2SER'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['MEN1COD', 'OPE2COD', 'SOL2COD', 'FAC2COD'] as $c) {
                $t->integer($c)->nullable();
            }
            $t->dateTime('MENTENV')->nullable();
            $t->dateTime('MENTLEI')->nullable();
        });
        $esquema->create('ACCAVI', function (Blueprint $t) {
            foreach (['DEL3COD', 'AVICTIP', 'USU2DEL', 'USU2COD', 'MEN2DEL'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['AVI1COD', 'MEN2COD'] as $c) {
                $t->integer($c)->nullable();
            }
            $t->dateTime('AVITFEC')->nullable();
        });
        $esquema->create('LABSOL', function (Blueprint $t) {
            $t->string('DEL3COD')->nullable();
            $t->string('SOL1SER')->nullable();
            $t->integer('SOL1COD')->nullable();
        });
        $esquema->create('FACFAC', function (Blueprint $t) {
            $t->string('DEL3COD')->nullable();
            $t->string('FAC1SER')->nullable();
            $t->integer('FAC1COD')->nullable();
        });
        if (! $esquema->hasColumn('ACCPAR', 'PARCVBD')) {
            $esquema->table('ACCPAR', fn (Blueprint $t) => $t->string('PARCVBD')->nullable());
        }

        $db = DB::connection('dynamic');
        $db->table('ACCPAR')->update(['PARCVBD' => '3.1']);
        VeolabVersion::forget();
        $db->table('ACCMOD')->insert(['MOD1COD' => 'MEN', 'MODBACT' => 'T']);
        $db->table('ACCPYF')->insert([
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'MEN_MEN', 'PYFNACC' => 3],
            // Quien atiende los mensajes de clientes: perfil 6 (otro1)
            ['DEL3COD' => '', 'PER3COD' => 6, 'FUN3COD' => 'MEN_MEN', 'PYFNACC' => 3 | 8],
        ]);
        $db->table('ACCUSU')->where('USU1COD', 'otro1')->update(['PER2COD' => 6]);
    }

    private function id(array $clave): string
    {
        return rtrim(strtr(base64_encode(json_encode($clave)), '+/', '-_'), '=');
    }

    private function delLaboratorio(int $cod, string $texto, string $fecha, array $mas = []): void
    {
        DB::connection('dynamic')->table('MENMEN')->insert($mas + [
            'DEL3COD' => '', 'MEN1COD' => $cod, 'MENCDES' => $texto, 'MENTENV' => $fecha, 'MENCTIP' => 'C',
            'USO2DEL' => '', 'USO2COD' => 'otro1', 'USD2DEL' => '', 'USD2COD' => 'cliente1',
        ]);
    }

    public function test_envia_un_mensaje_sobre_un_informe_y_avisa_a_quien_atiende_a_clientes(): void
    {
        $respuesta = $this->web()->postJson('/api/web/mensajes', [
            'texto' => "  ¿Podéis revisar el pH?\r\nGracias  ", 'referencia' => ['tipo' => 'informe', 'id' => $this->id(['', 'A', 1])],
        ])->assertCreated();

        $respuesta->assertJsonPath('propio', true)->assertJsonPath('texto', "¿Podéis revisar el pH?\nGracias")
            ->assertJsonPath('referencia.tipo', 'informe')->assertJsonPath('referencia.enlace', true);
        $m = DB::connection('dynamic')->table('MENMEN')->first();
        $this->assertSame(['cliente1', '', '', 'C'], [$m->USO2COD, $m->USD2DEL, $m->USD2COD, $m->MENCTIP]);
        $this->assertSame(['', 'A', 1], [$m->OPE2DEL, $m->OPE2SER, (int) $m->OPE2COD]);
        $this->assertSame(['otro1'], DB::connection('dynamic')->table('ACCAVI')->where('AVICTIP', 'M')->pluck('USU2COD')->all());
    }

    public function test_con_el_mismo_uuid_no_envia_el_mensaje_dos_veces(): void
    {
        $uuid = '8f14e45f-ceea-467a-9575-2f6c1a7b3d10';
        $primero = $this->web()->postJson('/api/web/mensajes', ['texto' => 'Hola', 'uuid' => $uuid])->assertCreated()->json();
        $segundo = $this->web()->postJson('/api/web/mensajes', ['texto' => 'Hola', 'uuid' => $uuid])->assertCreated()->json();

        $this->assertSame($primero['id'], $segundo['id']);
        $this->assertSame(1, DB::connection('dynamic')->table('MENMEN')->count());
        // Otro uuid (u otro mensaje sin uuid) sí es otro mensaje
        $this->web()->postJson('/api/web/mensajes', ['texto' => 'Hola', 'uuid' => '9a2c1b7e-0d3f-4e5a-8b6c-7d8e9f0a1b2c'])->assertCreated();
        $this->web()->postJson('/api/web/mensajes', ['texto' => 'Hola'])->assertCreated();
        $this->assertSame(3, DB::connection('dynamic')->table('MENMEN')->count());
        $this->web()->postJson('/api/web/mensajes', ['texto' => 'Hola', 'uuid' => 'no-es-un-uuid'])->assertStatus(422);
    }

    public function test_no_liga_lo_que_el_usuario_no_ve(): void
    {
        $this->web()->postJson('/api/web/mensajes', [
            'texto' => 'Hola', 'referencia' => ['tipo' => 'informe', 'id' => $this->id(['', 'A', 5])],
        ])->assertStatus(422)->assertJsonPath('codigo', 'mensajes_referencia');
        $this->web()->postJson('/api/web/mensajes', [
            'texto' => 'Hola', 'referencia' => ['tipo' => 'factura', 'id' => $this->id(['', '', 1])],
        ])->assertStatus(422);
        $this->assertSame(0, DB::connection('dynamic')->table('MENMEN')->count());
    }

    public function test_la_conversacion_deja_leidos_los_del_laboratorio(): void
    {
        $this->web()->postJson('/api/web/mensajes', ['texto' => 'Primera pregunta'])->assertCreated();
        $this->delLaboratorio(90, 'Respuesta', '2099-01-01 10:00:00', ['OPE2DEL' => '', 'OPE2SER' => 'A', 'OPE2COD' => 1]);
        // De otro usuario: no se ve
        DB::connection('dynamic')->table('MENMEN')->insert([
            'DEL3COD' => '', 'MEN1COD' => 91, 'MENCDES' => 'Ajeno', 'MENTENV' => '2099-01-02 00:00:00', 'MENCTIP' => 'U',
            'USO2DEL' => '', 'USO2COD' => 'otro1', 'USD2DEL' => '', 'USD2COD' => 'tecnico1',
        ]);

        $r = $this->web()->getJson('/api/web/mensajes')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('escritura', true);
        $r->assertJsonPath('data.0.texto', 'Primera pregunta')->assertJsonPath('data.1.autor', 'Otro1')
            ->assertJsonPath('data.1.referencia.codigo', fn ($c) => str_contains((string) $c, '1'))
            ->assertJsonPath('data.1.referencia.enlace', true);
        $this->assertSame('cliente1', DB::connection('dynamic')->table('MENMEN')->where('MEN1COD', 90)->value('USL2COD'));
    }

    public function test_avisa_en_la_campana_de_los_mensajes_del_laboratorio(): void
    {
        $cuenta = WebUsuario::where('usuario_codigo', 'cliente1')->first();
        $cuenta->forceFill(['avisos_iniciados' => now()->subDay(), 'ultimo_acceso' => now()])->save();
        $this->delLaboratorio(90, 'Ya está', now('Europe/Madrid')->format('Y-m-d H:i:s'));

        $usuario = VeolabWebUser::comprobar($cuenta);
        $this->assertSame(1, VeolabWebAvisos::revisar($cuenta, null, $usuario));
        $aviso = $cuenta->avisos()->where('tipo', 'mensaje')->first();
        $this->assertNull($aviso->leido);
        $this->assertSame('Otro1', $aviso->datos['autor']);
        $this->assertSame(0, VeolabWebAvisos::revisar($cuenta, null, $usuario));

        // Abrir la conversación deja leído el aviso
        $this->web()->getJson('/api/web/mensajes')->assertOk();
        $this->assertNotNull($aviso->fresh()->leido);
    }

    public function test_las_paginas_antiguas_van_por_cursor_y_no_se_repiten_al_llegar_otro(): void
    {
        $n = VeolabWebMensajes::POR_PAGINA + 5;
        for ($i = 1; $i <= $n; $i++) {
            $this->delLaboratorio($i, "M$i", sprintf('2026-01-01 10:%02d:00', $i));
        }
        $primera = $this->web()->getJson('/api/web/mensajes')->assertOk()->assertJsonPath('hay_mas', true);
        $this->assertSame('M6', $primera->json('data.0.texto'));
        $this->assertSame('2026-01-01T10:06:00+01:00', $primera->json('data.0.fecha'));
        // Llega uno nuevo antes de pedir la anterior: con páginas por número, M6 saldría otra vez
        $this->delLaboratorio(500, 'Nuevo', '2026-02-01 09:00:00');
        $antes = $primera->json('data.0.id');
        $r = $this->web()->getJson('/api/web/mensajes?antes='.$antes)->assertOk()->assertJsonPath('hay_mas', false);
        $this->assertSame(['M1', 'M2', 'M3', 'M4', 'M5'], array_column($r->json('data'), 'texto'));
        $this->web()->getJson('/api/web/mensajes?antes=nada')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_desde_otra_web_no_deja_nada_leido_ni_muestra_lo_que_no_ve(): void
    {
        // Un mensaje del laboratorio sobre una operación de otro cliente
        $this->delLaboratorio(90, 'Sobre otra', '2026-01-01 10:00:00', ['OPE2DEL' => '', 'OPE2SER' => 'A', 'OPE2COD' => 5]);
        $this->web()->withHeader('Sec-Fetch-Site', 'cross-site')->getJson('/api/web/mensajes')->assertOk()
            ->assertJsonPath('data.0.referencia.enlace', false)->assertJsonPath('data.0.referencia.codigo', null);
        $this->assertNull(DB::connection('dynamic')->table('MENMEN')->where('MEN1COD', 90)->value('MENTLEI'));
        $this->web()->withHeader('Sec-Fetch-Site', 'same-origin')->getJson('/api/web/mensajes')->assertOk();
        $this->assertNotNull(DB::connection('dynamic')->table('MENMEN')->where('MEN1COD', 90)->value('MENTLEI'));
    }

    public function test_sin_mensajeria_no_hay_conversacion(): void
    {
        DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'MEN')->update(['MODBACT' => 'F']);
        $this->web()->getJson('/api/web/mensajes')->assertForbidden();
        $this->web()->postJson('/api/web/mensajes', ['texto' => 'Hola'])->assertForbidden();
    }

    public function test_solo_lectura_no_escribe(): void
    {
        DB::connection('dynamic')->table('ACCPYF')->where('PER3COD', 5)->where('FUN3COD', 'MEN_MEN')->update(['PYFNACC' => 1]);
        $this->web()->getJson('/api/web/mensajes')->assertOk()->assertJsonPath('escritura', false);
        $this->web()->postJson('/api/web/mensajes', ['texto' => 'Hola'])->assertForbidden();
    }
}
