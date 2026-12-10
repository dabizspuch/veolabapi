<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tienda online de Veolab Web (/api/tienda/{tienda}), sin sesión. Mismo
 * laboratorio que WebSolicitudesTest; el cliente de la tienda es C00002
 * «Bodegas Sur» (sin precios propios: los del servicio).
 */
class TiendaTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;
    use TablasSolicitudes;

    private const UUID = '7d1f2a4c-0b3e-4f6a-9c8d-1e2f3a4b5c6d';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararLaboratorioWeb();
        $this->crearTablasSolicitudes();
        $esquema = Schema::connection('dynamic');
        $esquema->table('LABSOL', function (Blueprint $t) {
            foreach (['SOLCPED', 'SOLBPAG', 'SOLCJSO'] as $c) {
                $t->string($c)->nullable();
            }
        });
        $esquema->table('SINCLI', function (Blueprint $t) {
            foreach (['CLICRAS', 'CLICNIF', 'CLIBBAJ', 'CLIDALT', 'CLICOBS'] as $c) {
                $t->string($c)->nullable();
            }
        });
        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert(['MOD1COD' => 'WEB', 'MODBACT' => 'T']);
        $db->table('ACCDEL')->update(['DELCNOM' => 'Laboratorio de Pruebas']);
        $db->table('SINCLI')->where('CLI1COD', 'C00001')->update(['CLICNIF' => 'B-12345678']);
        $this->laboratorio->forceFill([
            'tienda' => 'pruebas', 'tienda_activa' => true, 'tienda_cliente_delegacion' => '', 'tienda_cliente_codigo' => 'C00002',
        ])->save();
    }

    protected function tearDown(): void
    {
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function id(array $clave): string
    {
        return rtrim(strtr(base64_encode(json_encode($clave)), '+/', '-_'), '=');
    }

    private function pedido(array $comprador, array $cambios = []): array
    {
        return array_replace([
            'uuid'      => self::UUID,
            'acepto'    => true,
            'envio'     => 'E',
            'comprador' => $comprador + ['nombre' => 'Marta Ruiz', 'email' => 'marta@ejemplo.com', 'telefono' => '600 111 222'],
            'lineas'    => [['servicio' => $this->id(['', 'S1']), 'cantidad' => 3]],
        ], $cambios);
    }

    private function ultimaSolicitud(): object
    {
        // Las de la tienda van en la serie de la web (W); las de prueba, en la vacía
        return DB::connection('dynamic')->table('LABSOL')->where('SOLCORI', 'T')->orderByDesc('SOL1COD')->first();
    }

    public function test_cualquiera_ve_el_laboratorio_y_el_catalogo_con_los_precios_de_la_tienda(): void
    {
        $this->getJson('/api/tienda/pruebas')->assertOk()
            ->assertJsonPath('laboratorio.nombre', 'Laboratorio de Pruebas')
            ->assertJsonPath('total', 2)
            ->assertJsonMissingPath('contacto');

        $servicios = $this->getJson('/api/tienda/pruebas/servicios')->assertOk()->json('data');
        // S5 es exclusivo de C00001: no sale. Sin precio especial: el del servicio
        $this->assertEqualsCanonicalizing(['Agua de consumo', 'Legionella'], array_column($servicios, 'nombre'));
        $s1 = collect($servicios)->firstWhere('nombre', 'Agua de consumo');
        $this->assertSame(100, (int) $s1['precio']);
        $this->assertArrayNotHasKey('campos', $s1);
    }

    public function test_una_tienda_inexistente_cerrada_o_sin_servicio_no_esta(): void
    {
        $this->getJson('/api/tienda/otra')->assertNotFound();
        $this->getJson('/api/tienda/NO_VALIDO!')->assertNotFound();

        $this->contratado = false;
        $this->getJson('/api/tienda/pruebas')->assertNotFound();
        $this->contratado = true;

        $this->laboratorio->forceFill(['tienda_activa' => false])->save();
        $this->getJson('/api/tienda/pruebas')->assertNotFound();
    }

    public function test_el_pedido_de_un_comprador_nuevo_con_nif_da_de_alta_su_cliente(): void
    {
        $respuesta = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([
            'nif' => '12.345.678-z', 'direccion' => 'Rúa Nova 1', 'codigo_postal' => '15001', 'poblacion' => 'A Coruña',
        ]))->assertCreated();
        // 3 × 100, calculado por la API
        $respuesta->assertJsonPath('importe', 300)->assertJsonPath('email', 'marta@ejemplo.com')->assertJsonMissingPath('id');

        $cliente = DB::connection('dynamic')->table('SINCLI')->where('CLICEMA', 'marta@ejemplo.com')->first();
        $this->assertSame('12345678Z', $cliente->CLICNIF);
        $this->assertSame('A Coruña', $cliente->CLICPO1);

        $s = $this->ultimaSolicitud();
        $this->assertSame(['T', 'P', 'F', 'E'], [$s->SOLCORI, $s->SOLCEST, $s->SOLBPAG, $s->SOLCTOM]);
        $this->assertSame($cliente->CLI1COD, $s->CLI2COD);
        $this->assertSame((string) $respuesta->json('pedido'), $s->SOLCPED);
        $this->assertStringContainsString('dado de alta automáticamente', $s->SOLCNOI);
        $this->assertSame('Rúa Nova 1, 15001 A Coruña', $s->SOLCDIR);
        $this->assertSame('Marta Ruiz', json_decode($s->SOLCJSO, true)['comprador']['nombre']);
        // Sin muestras: se anuncian después; y el laboratorio recibe el aviso de solicitud nueva
        $this->assertSame(0, DB::connection('dynamic')->table('LABSOM')->where('SOL3SER', $s->SOL1SER)->where('SOL3COD', $s->SOL1COD)->count());
        $this->assertSame(1, DB::connection('dynamic')->table('LABLSO')->where('SOL3SER', $s->SOL1SER)->where('SOL3COD', $s->SOL1COD)->count());
        $this->assertTrue(DB::connection('dynamic')->table('ACCNOT')->where('SOL2SER', $s->SOL1SER)->where('SOL2COD', $s->SOL1COD)->where('NOTCTIP', 'L')->exists());
    }

    public function test_un_cliente_que_ya_existe_solo_se_sugiere_nunca_se_asigna(): void
    {
        $antes = DB::connection('dynamic')->table('SINCLI')->count();
        // Por NIF: cualquiera puede escribir el de otro, así que no se le asigna
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['nif' => 'b12345678']))->assertCreated();
        $s = $this->ultimaSolicitud();
        $this->assertSame('C00002', $s->CLI2COD);
        $this->assertStringContainsString('podría ser del cliente C00001', $s->SOLCNOI);

        // Por uno de sus emails (Veolab los guarda separados por «;»)
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['email' => 'OTRA@aguas.es'],
            ['uuid' => '11111111-2222-4333-8444-555555555555']))->assertCreated();
        $this->assertSame('C00002', $this->ultimaSolicitud()->CLI2COD);
        $this->assertStringContainsString('C00001', $this->ultimaSolicitud()->SOLCNOI);

        // Por su nombre, sin distinguir mayúsculas
        $nombre = DB::connection('dynamic')->table('SINCLI')->where('CLI1COD', 'C00001')->value('CLICNOM');
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['empresa' => mb_strtolower($nombre), 'email' => 'x@y.es'],
            ['uuid' => '11111111-2222-4333-8444-666666666666']))->assertCreated();
        $this->assertStringContainsString('C00001', $this->ultimaSolicitud()->SOLCNOI);
        $this->assertSame($antes, DB::connection('dynamic')->table('SINCLI')->count());
    }

    public function test_sin_nif_tambien_da_de_alta_al_comprador(): void
    {
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertCreated();
        $s = $this->ultimaSolicitud();
        $cliente = DB::connection('dynamic')->table('SINCLI')->where('CLICEMA', 'marta@ejemplo.com')->first();
        $this->assertNotNull($cliente);
        $this->assertSame($cliente->CLI1COD, $s->CLI2COD);
        $this->assertSame('', (string) $cliente->CLICNIF);
        $this->assertStringContainsString('dado de alta automáticamente', $s->SOLCNOI);
    }

    public function test_recogida_sin_direccion_no_se_acepta(): void
    {
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['envio' => 'R', 'fecha_recogida' => now()->addDay()->format('Y-m-d')]))
            ->assertUnprocessable()->assertJsonValidationErrors(['comprador.direccion', 'comprador.poblacion']);
    }

    public function test_recogida_reintentos_y_errores(): void
    {
        // Muchos pedidos seguidos: sin el límite por IP (lo prueba el test siguiente)
        $this->withoutMiddleware(ThrottleRequests::class);
        $dir = ['direccion' => 'Rúa Nova 1', 'poblacion' => 'Lugo'];
        $datos = $this->pedido($dir, ['envio' => 'R', 'fecha_recogida' => now()->addDays(3)->format('Y-m-d'), 'franja' => 'Mañana']);
        $primera = $this->postJson('/api/tienda/pruebas/pedidos', $datos)->assertCreated()->json('pedido');
        // Mismo uuid: el mismo pedido, no otro
        $this->assertSame($primera, $this->postJson('/api/tienda/pruebas/pedidos', $datos)->assertCreated()->json('pedido'));
        $this->assertSame(1, DB::connection('dynamic')->table('LABSOL')->where('SOLCORI', 'T')->count());
        $this->assertSame(['R', 'Mañana'], [$this->ultimaSolicitud()->SOLCTOM, $this->ultimaSolicitud()->SOLCHOR]);

        // Un análisis que solo toma el laboratorio (S2) no se puede enviar: lo toma el laboratorio el día indicado
        $conS2 = ['lineas' => [['servicio' => $this->id(['', 'S2']), 'cantidad' => 1]]];
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido($dir, ['uuid' => '77777777-2222-4333-8444-555555555555'] + $conS2))
            ->assertUnprocessable()->assertJsonPath('codigo', 'tomaLaboratorio');
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido($dir, ['uuid' => '66666666-2222-4333-8444-555555555555', 'envio' => 'L',
            'fecha_recogida' => now()->addDays(5)->format('Y-m-d')] + $conS2))->assertCreated()->assertJsonPath('importe', 50);
        $this->assertSame('L', $this->ultimaSolicitud()->SOLCTOM);

        $otro = fn (array $cambios) => $this->pedido($dir, ['uuid' => '99999999-2222-4333-8444-555555555555'] + $cambios);
        // Recogida sin día, sin aceptar, campo trampa relleno o un servicio que no está a la venta
        $this->postJson('/api/tienda/pruebas/pedidos', $otro(['envio' => 'R']))->assertUnprocessable()->assertJsonValidationErrors('fecha_recogida');
        $this->postJson('/api/tienda/pruebas/pedidos', $otro(['acepto' => false]))->assertUnprocessable()->assertJsonValidationErrors('acepto');
        $this->postJson('/api/tienda/pruebas/pedidos', $otro(['web' => 'http://spam']))->assertUnprocessable()->assertJsonValidationErrors('web');
        $this->postJson('/api/tienda/pruebas/pedidos', $otro(['lineas' => [['servicio' => $this->id(['', 'S3']), 'cantidad' => 1]]]))
            ->assertUnprocessable()->assertJsonPath('codigo', 'servicioNoDisponible');
        // Si el pedido falla, tampoco queda el cliente dado de alta
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['nif' => '87654321X', 'email' => 'nuevo@ejemplo.com'],
            ['uuid' => '88888888-2222-4333-8444-555555555555', 'lineas' => [['servicio' => $this->id(['', 'S3']), 'cantidad' => 1]]]))
            ->assertUnprocessable();
        $this->assertSame(0, DB::connection('dynamic')->table('SINCLI')->where('CLICEMA', 'nuevo@ejemplo.com')->count());
    }

    public function test_los_pedidos_tienen_un_limite_por_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['acepto' => false]))->assertUnprocessable();
        }
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertTooManyRequests();
        // Ver el catálogo sigue funcionando
        $this->getJson('/api/tienda/pruebas')->assertOk();
    }

    public function test_la_orden_activa_la_tienda_y_crea_su_cliente_generico_si_no_se_indica(): void
    {
        $this->laboratorio->forceFill(['tienda' => null, 'tienda_activa' => false, 'tienda_cliente_delegacion' => null, 'tienda_cliente_codigo' => null])->save();
        $this->artisan('veolab:web-tienda', ['bd' => 'pruebas', 'identificador' => 'mi-lab'])->assertSuccessful();
        $generico = DB::connection('dynamic')->table('SINCLI')->where('CLICNOM', 'Venta web')->get();
        $this->assertCount(1, $generico);
        $this->laboratorio->refresh();
        $this->assertSame([true, 'mi-lab', $generico[0]->CLI1COD], [$this->laboratorio->tienda_activa, $this->laboratorio->tienda, $this->laboratorio->tienda_cliente_codigo]);
        $this->getJson('/api/tienda/mi-lab')->assertOk();

        // Otra vez, sin cliente: reutiliza el que creó, no hace otro
        $this->laboratorio->forceFill(['tienda_cliente_codigo' => null])->save();
        $this->artisan('veolab:web-tienda', ['bd' => 'pruebas'])->assertSuccessful();
        $this->assertSame(1, DB::connection('dynamic')->table('SINCLI')->where('CLICNOM', 'Venta web')->count());
        $this->assertSame($generico[0]->CLI1COD, $this->laboratorio->refresh()->tienda_cliente_codigo);

        // Con --cliente, el indicado
        $this->artisan('veolab:web-tienda', ['bd' => 'pruebas', '--cliente' => 'C00002'])->assertSuccessful();
        $this->assertSame('C00002', $this->laboratorio->refresh()->tienda_cliente_codigo);
    }
}
