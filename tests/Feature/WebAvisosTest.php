<?php

namespace Tests\Feature;

use App\Mail\WebAvisosMail;
use App\Models\WebAviso;
use App\Models\WebPush;
use App\Models\WebUsuario;
use App\Support\VeolabLicense;
use App\Support\VeolabWebAvisos;
use App\Support\VeolabWebInformes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Avisos de Veolab Web: la tarea veolab:web-avisos toma la foto inicial, avisa de los informes
 * que aparecen después (campana, email y push) y el aviso queda leído al abrir el informe.
 */
class WebAvisosTest extends TestCase
{
    use InformesDePrueba;
    use LaboratorioWeb;
    use RefreshDatabase;

    /** Notificaciones push «enviadas» en el test. */
    private array $push = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-11-20 12:00:00', new \DateTimeZone('Europe/Madrid')));
        $this->prepararLaboratorioWeb();
        $this->crearTablasInformes();
        $this->entrar()->assertOk();   // solo se avisa a quien ya ha entrado alguna vez
        config(['veolab.web.push.publica' => 'publica-de-prueba', 'veolab.web.push.privada' => 'privada-de-prueba']);
        VeolabWebAvisos::$enviarPush = function (WebPush $s, array $contenido) {
            $this->push[] = [$s->endpoint, $contenido];
        };
        Mail::fake();
    }

    protected function tearDown(): void
    {
        VeolabWebAvisos::$enviarPush = null;
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function cliente(): WebUsuario
    {
        return WebUsuario::where('email', 'cliente@ejemplo.com')->first();
    }

    /** Un informe nuevo visible de la operación 2 (hasta ahora sin informes visibles). */
    private function publicarInforme(): void
    {
        $db = DB::connection('dynamic');
        $db->table('LABINF')->insert(['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 13, 'INFCVAL' => 'V', 'INFBVIS' => 'T',
            'INFBSUS' => 'F', 'INFBVIC' => 'F', 'INFDCRE' => '2026-11-19 00:00:00', 'INFDENV' => '2026-11-20 09:00:00']);
        $db->table('LABIYO')->insert(['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 2, 'INF3DEL' => '', 'INF3SER' => '',
            'INF3COD' => 13, 'IYOBHIS' => 'F']);
    }

    private function suscribir(string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc')
    {
        return $this->web()->postJson('/api/web/avisos/push', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'clave', 'auth' => 'secreto']]);
    }

    public function test_la_primera_vez_solo_toma_la_foto_y_despues_avisa_de_lo_nuevo(): void
    {
        $this->suscribir()->assertNoContent();

        // Ya tenía el informe 11 sin abrir: queda en la campana como leído, sin email ni push
        $this->artisan('veolab:web-avisos')->assertSuccessful();
        $this->assertNotNull($this->cliente()->avisos_iniciados);
        $campana = $this->web()->getJson('/api/web/avisos')->assertOk()->json();
        $this->assertSame(0, $campana['pendientes']);
        $this->assertSame(['11'], array_column($campana['data'], 'codigo'));
        Mail::assertNothingSent();
        $this->assertSame([], $this->push);

        // Aparece el 13: aviso sin leer, un email con el enlace y una notificación push
        $this->publicarInforme();
        $this->artisan('veolab:web-avisos')->assertSuccessful();
        $campana = $this->web()->getJson('/api/web/avisos')->assertOk()->json();
        $this->assertSame(1, $campana['pendientes']);
        $this->assertEquals(['codigo' => '13', 'analisis' => 'A-2', 'descripcion' => 'Agua de red 2', 'leido' => false],
            array_intersect_key($campana['data'][0], array_flip(['codigo', 'analisis', 'descripcion', 'leido'])));

        Mail::assertSent(WebAvisosMail::class, function (WebAvisosMail $m) {
            $texto = $m->render();

            return $m->hasTo('cliente@ejemplo.com') && count($m->lista) === 1
                && str_contains($texto, 'Informe 13 · Muestra A-2 · Agua de red 2')
                && str_contains($texto, $m->lista[0]['url']) && str_starts_with($m->lista[0]['url'], 'https://veolab.es/informes/')
                && ! str_contains($texto, '7,4');   // nunca resultados
        });
        $this->assertCount(1, $this->push);
        $this->assertSame('Nuevo informe disponible', $this->push[0][1]['titulo']);
        $this->assertSame('Informe 13 · Agua de red 2', $this->push[0][1]['texto']);

        // La siguiente ronda no repite nada
        $this->artisan('veolab:web-avisos')->assertSuccessful();
        Mail::assertSentCount(1);
        $this->assertCount(1, $this->push);
    }

    public function test_lo_de_antes_de_la_foto_no_se_avisa_y_lleva_la_fecha_del_informe(): void
    {
        $this->artisan('veolab:web-avisos');
        // El de la foto sale con la fecha de su envío (10-11, medianoche en Madrid), no la de la foto
        $this->assertSame('2026-11-09T23:00:00+00:00', $this->web()->getJson('/api/web/avisos')->json('data.0.fecha'));

        // Un informe fechado antes del día de la foto que aparece después: en silencio
        $db = DB::connection('dynamic');
        $db->table('LABINF')->insert(['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 16, 'INFCVAL' => 'V', 'INFBVIS' => 'T',
            'INFBSUS' => 'F', 'INFBVIC' => 'F', 'INFDCRE' => '2026-11-15 00:00:00', 'INFDENV' => '2026-11-15 00:00:00']);
        $db->table('LABIYO')->insert(['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 2, 'INF3DEL' => '', 'INF3SER' => '',
            'INF3COD' => 16, 'IYOBHIS' => 'F']);
        $this->artisan('veolab:web-avisos')->expectsOutputToContain('Avisos nuevos: 0');
        $this->assertSame(0, $this->web()->getJson('/api/web/avisos')->json('pendientes'));
        Mail::assertNothingSent();

        // Uno del mismo día de la foto sí (la fecha de envío no lleva hora)
        $this->publicarInforme();
        $this->artisan('veolab:web-avisos')->expectsOutputToContain('Avisos nuevos: 1');
    }

    public function test_abrir_el_informe_deja_leido_su_aviso(): void
    {
        $this->artisan('veolab:web-avisos');
        $this->publicarInforme();
        $this->artisan('veolab:web-avisos');
        $this->assertSame(1, $this->web()->getJson('/api/web/avisos')->json('pendientes'));

        $operacion = WebAviso::where('clave', VeolabWebInformes::id(['', '', 13]))->value('operacion');
        $this->web()->getJson("/api/web/informes/operaciones/{$operacion}")->assertOk();
        $this->assertSame(0, $this->web()->getJson('/api/web/avisos')->json('pendientes'));
    }

    /** Notificación a clientes que crea Veolab (ACCNOT) para el usuario cliente1. */
    private function notificar(string $tipo, int $operacion, string $fecha, ?string $aviso = null, string $usuario = 'cliente1'): void
    {
        $db = DB::connection('dynamic');
        // Como Veolab: al notificar otra vez borra la anterior de la operación y crea otra
        $db->table('ACCNOT')->where('NOTCTIP', $tipo)->where('OPE2COD', $operacion)->where('USU2COD', $usuario)->delete();
        $db->table('ACCNOT')->insert([
            'DEL3COD' => '', 'NOT1COD' => (int) $db->table('ACCNOT')->max('NOT1COD') + 1, 'NOTTFEC' => $fecha, 'NOTCTIP' => $tipo,
            'NOTCAVI' => $aviso, 'USU2DEL' => '', 'USU2COD' => $usuario, 'OPE2DEL' => '', 'OPE2SER' => 'A', 'OPE2COD' => $operacion,
        ]);
    }

    public function test_notificaciones_de_veolab_a_clientes(): void
    {
        // De antes de la foto: en silencio
        $this->notificar('B', 2, '2026-11-18 09:00:00');
        $this->artisan('veolab:web-avisos')->expectsOutputToContain('Avisos nuevos: 0');
        $this->suscribir()->assertNoContent();

        // Valores marcados, recibida de otra operación que no ve (5, otro cliente), de otro usuario
        // y de un tipo interno: solo la primera
        $this->notificar('M', 1, '2026-11-20 11:00:00', 'Valor fuera de límite');
        $this->notificar('B', 5, '2026-11-20 11:00:00');
        $this->notificar('B', 1, '2026-11-20 11:00:00', null, 'otro');
        $this->notificar('A', 1, '2026-11-20 11:00:00');
        $this->artisan('veolab:web-avisos')->expectsOutputToContain('Avisos nuevos: 1');

        $campana = $this->web()->getJson('/api/web/avisos')->assertOk()->json();
        $this->assertSame(1, $campana['pendientes']);
        $this->assertEquals(['tipo' => 'marcas', 'analisis' => 'A-1', 'descripcion' => 'Agua de red 1', 'aviso' => 'Valor fuera de límite',
            'leido' => false], array_intersect_key($campana['data'][0], array_flip(['tipo', 'analisis', 'descripcion', 'aviso', 'leido'])));
        $this->assertSame('recibida', $campana['data'][1]['tipo']);
        // Push sin el texto de la marca; por email no (ya lo envía Veolab si se configura)
        $this->assertSame([['titulo' => 'Resultados con avisos', 'texto' => 'Muestra A-1 · Agua de red 1',
            'ruta' => '/informes/'.$campana['data'][0]['operacion'], 'etiqueta' => 'veolab-informes']], array_column($this->push, 1));
        Mail::assertNothingSent();

        // La siguiente ronda no repite; abrir la ficha la deja leída
        $this->artisan('veolab:web-avisos')->expectsOutputToContain('Avisos nuevos: 0');
        $this->web()->getJson('/api/web/informes/operaciones/'.$campana['data'][0]['operacion'])->assertOk();
        $this->assertSame(0, $this->web()->getJson('/api/web/avisos')->json('pendientes'));

        // Veolab vuelve a notificarla: otra vez sin leer y se avisa de nuevo, sin duplicar el aviso
        $this->notificar('M', 1, '2026-11-20 11:30:00', 'Valor fuera de límite; Requiere repetición');
        $this->artisan('veolab:web-avisos')->expectsOutputToContain('Avisos nuevos: 1');
        $campana = $this->web()->getJson('/api/web/avisos')->json();
        $this->assertSame(1, $campana['pendientes']);
        $this->assertSame(['marcas', 'recibida', 'informe'], array_column($campana['data'], 'tipo'));
        $this->assertSame('Valor fuera de límite; Requiere repetición', $campana['data'][0]['aviso']);
        $this->assertCount(2, $this->push);
    }

    public function test_marcar_todos_leidos(): void
    {
        $this->artisan('veolab:web-avisos');
        $this->publicarInforme();
        $this->artisan('veolab:web-avisos');

        $this->web()->postJson('/api/web/avisos/leidos')->assertNoContent();
        $this->assertSame(0, $this->web()->getJson('/api/web/avisos')->json('pendientes'));
    }

    public function test_preferencias_de_email(): void
    {
        $this->assertSame(['email' => 'inmediato', 'email_laboratorio' => true, 'push' => 'publica-de-prueba'],
            $this->web()->getJson('/api/web/me')->json('avisos'));
        $this->web()->putJson('/api/web/avisos/preferencias', ['email' => 'otro'])->assertUnprocessable();
        $this->web()->putJson('/api/web/avisos/preferencias', ['email' => 'diario'])->assertNoContent();

        // Con resumen diario, la ronda de 15 minutos no envía el email; el resumen de la mañana sí
        $this->artisan('veolab:web-avisos');
        $this->publicarInforme();
        $this->artisan('veolab:web-avisos');
        Mail::assertNothingSent();
        $this->artisan('veolab:web-avisos --resumen');
        Mail::assertSent(WebAvisosMail::class, 1);

        // Sin email: ni inmediato ni resumen
        $this->web()->putJson('/api/web/avisos/preferencias', ['email' => 'no'])->assertNoContent();
        DB::connection('dynamic')->table('LABINF')->where('INF1COD', 13)->update(['INF1COD' => 14]);
        DB::connection('dynamic')->table('LABIYO')->where('INF3COD', 13)->update(['INF3COD' => 14]);
        $this->artisan('veolab:web-avisos');
        $this->artisan('veolab:web-avisos --resumen');
        Mail::assertSent(WebAvisosMail::class, 1);
    }

    public function test_el_laboratorio_puede_desactivar_el_email(): void
    {
        $this->artisan('veolab:web-avisos-email', ['bd' => 'pruebas', 'estado' => 'no'])->assertSuccessful();
        $this->assertFalse($this->laboratorio->fresh()->web_avisos_email);

        $this->artisan('veolab:web-avisos');
        $this->publicarInforme();
        $this->artisan('veolab:web-avisos');
        Mail::assertNothingSent();
        $this->assertSame(1, $this->web()->getJson('/api/web/avisos')->json('pendientes'));   // la campana sigue
        $this->assertSame([], $this->push);   // sin dispositivos suscritos
    }

    public function test_suscripcion_push_por_dispositivo(): void
    {
        $this->suscribir('http://inseguro.ejemplo.com/x')->assertUnprocessable();
        // Solo servicios de push de navegador: la API hace POST a esa dirección
        $this->suscribir('https://servidor-interno.ejemplo.com/x')->assertUnprocessable();
        $this->suscribir('https://fcm.googleapis.com.ejemplo.com/x')->assertUnprocessable();
        $this->suscribir()->assertNoContent();
        $this->suscribir()->assertNoContent();   // repetir no duplica
        $this->assertSame(1, WebPush::count());

        $this->web()->deleteJson('/api/web/avisos/push', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc'])->assertNoContent();
        $this->assertSame(0, WebPush::count());
    }

    public function test_tras_recargar_los_datos_de_prueba_vuelve_a_avisar(): void
    {
        $this->artisan('veolab:web-avisos')->assertSuccessful();
        $iniciados = $this->cliente()->avisos_iniciados;
        $this->assertSame(1, $this->cliente()->avisos()->count());

        // Base de Veolab 3.1: anota en ACCPAR.PARTPRU cada carga de los datos de prueba
        Schema::connection('dynamic')->table('ACCPAR', fn (Blueprint $t) => $t->string('PARTPRU')->nullable());
        $this->artisan('veolab:web-avisos')->assertSuccessful();
        $this->assertTrue($this->cliente()->avisos_iniciados->equalTo($iniciados));   // sin carga, nada

        // Una carga de hace más de 30 días después de la foto: borra los avisos y la foto pasa a 30 días antes
        $this->travelTo(new \DateTimeImmutable('2027-01-15 12:00:00', new \DateTimeZone('Europe/Madrid')));
        DB::connection('dynamic')->table('ACCPAR')->update(['PARTPRU' => '2027-01-15 10:00:00']);
        $this->artisan('veolab:web-avisos')->assertSuccessful();
        $this->assertSame('2026-12-16 10:00', $this->cliente()->avisos_iniciados->setTimezone('Europe/Madrid')->format('Y-m-d H:i'));

        // Con la misma carga ya no se reinicia; con un valor que no es una fecha, tampoco
        $this->artisan('veolab:web-avisos')->assertSuccessful();
        $this->assertSame('2026-12-16 10:00', $this->cliente()->avisos_iniciados->setTimezone('Europe/Madrid')->format('Y-m-d H:i'));
        DB::connection('dynamic')->table('ACCPAR')->update(['PARTPRU' => 'basura']);
        $this->artisan('veolab:web-avisos')->assertSuccessful();
        $this->assertSame('2026-12-16 10:00', $this->cliente()->avisos_iniciados->setTimezone('Europe/Madrid')->format('Y-m-d H:i'));
    }

    public function test_avisa_de_los_presupuestos_por_responder_y_de_las_facturas_nuevas(): void
    {
        $esquema = Schema::connection('dynamic');
        $esquema->table('ACCPER', fn (Blueprint $t) => $t->string('PERBPRE')->nullable());
        $esquema->create('FACPRE', function (Blueprint $t) {
            foreach (['DEL3COD', 'PRE1SER', 'PRECEST', 'PREBARC', 'PRECDES', 'CLI2DEL', 'CLI2COD'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('PRE1COD')->nullable();
            foreach (['PREDFEC', 'PREDVEN', 'PREDENT'] as $c) {
                $t->dateTime($c)->nullable();
            }
        });
        $esquema->create('FACFAC', function (Blueprint $t) {
            foreach (['DEL3COD', 'FAC1SER', 'FACCCON', 'FACBBOR', 'CLI2DEL', 'CLI2COD'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('FAC1COD')->nullable();
            $t->dateTime('FACDFAC')->nullable();
        });
        $db = DB::connection('dynamic');
        VeolabLicense::fijar($db->getDatabaseName(), VeolabLicense::EMPRESARIAL, 5);
        $db->table('ACCMOD')->insert([['MOD1COD' => 'FAC', 'MODBACT' => 'T'], ['MOD1COD' => 'VEN', 'MODBACT' => 'T']]);
        $db->table('ACCPYF')->insert([
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'FAC_FAC', 'PYFNACC' => 3],
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'VEN_PRE', 'PYFNACC' => 3],
        ]);
        $presupuesto = fn (int $cod, string $estado, string $entrega, array $mas = []) => $mas + [
            'DEL3COD' => '', 'PRE1SER' => '', 'PRE1COD' => $cod, 'PRECEST' => $estado, 'PREBARC' => 'F', 'PRECDES' => "Presupuesto {$cod}",
            'CLI2DEL' => '', 'CLI2COD' => 'C00001', 'PREDFEC' => $entrega, 'PREDENT' => $entrega, 'PREDVEN' => '2026-12-31 00:00:00',
        ];
        $factura = fn (int $cod, string $fecha, array $mas = []) => $mas + [
            'DEL3COD' => '', 'FAC1SER' => 'F', 'FAC1COD' => $cod, 'FACCCON' => "Factura {$cod}", 'FACBBOR' => 'F',
            'CLI2DEL' => '', 'CLI2COD' => 'C00001', 'FACDFAC' => $fecha,
        ];
        // De antes de la foto: quedan en silencio
        $db->table('FACPRE')->insert($presupuesto(1, 'E', '2026-11-10 00:00:00'));
        $db->table('FACFAC')->insert($factura(1, '2026-11-10 00:00:00'));

        try {
            $this->suscribir()->assertNoContent();
            $this->artisan('veolab:web-avisos')->assertSuccessful();
            $this->assertSame(0, $this->web()->getJson('/api/web/avisos')->json('pendientes'));

            // Uno por responder, otro ya aceptado, un borrador y otra de otro cliente: avisan el primero y la factura suya
            $this->travelTo(new \DateTimeImmutable('2026-11-21 12:00:00', new \DateTimeZone('Europe/Madrid')));
            $db->table('FACPRE')->insert([$presupuesto(2, 'E', '2026-11-21 00:00:00'), $presupuesto(3, 'A', '2026-11-21 00:00:00')]);
            $db->table('FACFAC')->insert([$factura(2, '2026-11-21 00:00:00'), $factura(3, '2026-11-21 00:00:00', ['FACBBOR' => 'T']),
                $factura(4, '2026-11-21 00:00:00', ['CLI2COD' => 'C00002'])]);
            $this->artisan('veolab:web-avisos')->expectsOutputToContain('Avisos nuevos: 2');
            $campana = $this->web()->getJson('/api/web/avisos')->assertOk()->json();
            $this->assertSame(2, $campana['pendientes']);
            $nuevos = collect($campana['data'])->where('leido', false)->keyBy('tipo');
            $this->assertSame('Presupuesto 2', $nuevos['presupuesto']['descripcion']);
            $this->assertSame('Factura 2', $nuevos['factura']['descripcion']);
            Mail::assertNothingSent();
            $this->assertCount(1, $this->push);
            $this->assertSame('2 avisos nuevos', $this->push[0][1]['titulo']);

            // Abrir la ficha deja leído su aviso (aquí, la del presupuesto: la ficha completa no se prueba)
            VeolabWebAvisos::documentoLeido($this->cliente(), 'presupuesto', $nuevos['presupuesto']['presupuesto']);
            $this->assertSame(1, $this->web()->getJson('/api/web/avisos')->json('pendientes'));

            // La siguiente ronda no repite nada
            $this->artisan('veolab:web-avisos')->expectsOutputToContain('Avisos nuevos: 0');
        } finally {
            VeolabLicense::fijar(null);
        }
    }

    public function test_los_usuarios_internos_no_tienen_avisos(): void
    {
        $this->web()->postJson('/api/web/logout');
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();
        $this->assertNull($this->web()->getJson('/api/web/me')->json('avisos'));

        $this->artisan('veolab:web-avisos');
        $this->assertSame(0, WebAviso::count() - $this->cliente()->avisos()->count());
    }
}
