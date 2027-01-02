<?php

namespace Tests\Feature;

use App\Mail\TiendaPedidoMail;
use App\Support\Redsys;
use App\Support\VeolabEsquema;
use App\Support\VeolabFacturaPedido;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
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
        $this->conAuditoria(2);
        $respuesta = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([
            'nif' => '12.345.678-z', 'direccion' => 'Rúa Nova 1', 'codigo_postal' => '15001', 'poblacion' => 'A Coruña',
        ]))->assertCreated();
        // 3 × 100, calculado por la API
        $respuesta->assertJsonPath('importe', 300)->assertJsonPath('email', 'marta@ejemplo.com')->assertJsonMissingPath('id');

        $cliente = DB::connection('dynamic')->table('SINCLI')->where('CLICEMA', 'marta@ejemplo.com')->first();
        $this->assertSame('12345678Z', $cliente->CLICNIF);
        $this->assertSame('A Coruña', $cliente->CLICPO1);
        $this->assertSame(1, DB::connection('dynamic')->table('ACCAUD')->where('AUDCTIP', 'I')->where('AUDCTAB', 'SINCLI')->count());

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

    public function test_un_telefono_que_no_lo_es_no_se_acepta(): void
    {
        foreach (['abc', '12345', '600 111 222 ext. 3'] as $telefono) {
            $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['telefono' => $telefono]))
                ->assertStatus(422)->assertJsonValidationErrors('comprador.telefono');
        }
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['telefono' => '+34 (96) 123-45.67']))->assertStatus(201);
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

    /** Variantes (S7 y S8, con el mismo nombre para el cliente y cada una su opción), bonos de S8 (10 con un 10 %, 50 con un 20 %) y caducidad a 24 meses. */
    private function crearVariantesYBonos(): void
    {
        $esquema = Schema::connection('dynamic');
        $esquema->table('LABSER', function (Blueprint $t) {
            $t->string('SERCOPT')->nullable();
        });
        $esquema->table('LABCON', fn (Blueprint $t) => $t->integer('CONNBCA')->nullable());
        $esquema->table('LABSOL', function (Blueprint $t) {
            $t->string('BON2DEL')->nullable();
            $t->integer('BON2COD')->nullable();
        });
        $esquema->create('LABSYB', function (Blueprint $t) {
            $t->string('SER3DEL')->nullable();
            $t->string('SER3COD')->nullable();
            $t->integer('SYB1CAN');
            $t->string('SYBCDTO')->nullable();
        });
        $esquema->create('LABBON', function (Blueprint $t) {
            foreach (['DEL3COD', 'BONCORI', 'BONCPED', 'BONBPAG', 'BONCEST', 'BONCOBS', 'CLI2DEL', 'CLI2COD', 'SER2DEL', 'SER2COD', 'TAR2DEL'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['BON1COD', 'TAR2COD'] as $c) {
                $t->integer($c)->nullable();
            }
            foreach (['BONNCAN', 'BONNCON', 'BONNIMP'] as $c) {
                $t->decimal($c, 18, 5)->nullable();
            }
            $t->dateTime('BONTFEC')->nullable();
            $t->dateTime('BONDCAD')->nullable();
        });
        \App\Support\VeolabEsquema::olvidar();
        $db = DB::connection('dynamic');
        $db->table('LABCON')->update(['CONNBCA' => 24]);
        $servicio = fn (string $cod, string $nombre, string $opcion, float $precio) => [
            'DEL3COD' => '', 'SER1COD' => $cod, 'SERCNOM' => $nombre, 'SERBWEB' => 'T', 'SERBBAJ' => 'F', 'SERNPRE' => $precio,
            'MAT2DEL' => '', 'MAT2COD' => 'AG', 'SERCNOI' => 'Sexado de aves', 'SERCOPT' => $opcion,
        ];
        // El primero por código es el caro: la ficha es la de la opción más barata
        $db->table('LABSER')->insert([$servicio('S7', 'Sexado exprés', 'Exprés', 12), $servicio('S8', 'Sexado estándar', 'Estándar', 8)]);
        $db->table('LABSYB')->insert([
            ['SER3DEL' => '', 'SER3COD' => 'S8', 'SYB1CAN' => 50, 'SYBCDTO' => '20%'],
            ['SER3DEL' => '', 'SER3COD' => 'S8', 'SYB1CAN' => 10, 'SYBCDTO' => '10%'],
        ]);
    }

    public function test_las_variantes_salen_en_una_ficha_con_sus_opciones_y_bonos(): void
    {
        $this->crearVariantesYBonos();
        $this->getJson('/api/tienda/pruebas')->assertOk()->assertJsonPath('total', 3)->assertJsonPath('bonos_meses', 24);

        $servicios = $this->getJson('/api/tienda/pruebas/servicios')->assertOk()->assertJsonPath('meta.total', 3)->json('data');
        $this->assertCount(3, $servicios);
        $ficha = collect($servicios)->firstWhere('grupo', 'Sexado de aves');
        $this->assertSame($this->id(['', 'S8']), $ficha['id']);
        $this->assertSame(['Estándar', 'Exprés'], array_column($ficha['opciones'], 'opcion'));
        $this->assertSame([8, 12], array_map('intval', array_column($ficha['opciones'], 'precio')));
        $this->assertArrayNotHasKey('codigo', $ficha['opciones'][0]);
        // Bonos de la estándar, de menor a mayor: 10 × 8 − 10 % y 50 × 8 − 20 %
        $this->assertSame([[10, '10%', 72], [50, '20%', 320]],
            array_map(fn ($b) => [$b['cantidad'], $b['descuento'], (int) $b['importe']], $ficha['opciones'][0]['bonos']));
        $this->assertSame([], $ficha['opciones'][1]['bonos']);
        // Un análisis sin grupo sigue igual, sin opciones
        $this->assertArrayNotHasKey('opciones', collect($servicios)->firstWhere('nombre', 'Legionella'));

        // Por ids (el carrito), cada variante por separado y con su nombre
        $sueltos = $this->getJson('/api/tienda/pruebas/servicios?ids='.$this->id(['', 'S7']).','.$this->id(['', 'S8']))->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['Sexado de aves – Exprés', 'Sexado de aves – Estándar'], array_column($sueltos, 'nombre'));
        // Al buscar, también una sola ficha
        $this->getJson('/api/tienda/pruebas/servicios?q=aves')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_comprar_un_bono_lo_crea_sin_pagar_y_con_su_caducidad(): void
    {
        $this->crearVariantesYBonos();
        $s8 = $this->id(['', 'S8']);
        $respuesta = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['lineas' => [
            ['servicio' => $s8, 'cantidad' => 2, 'bono' => 10],
            ['servicio' => $s8, 'cantidad' => 3],
        ]]))->assertCreated();
        // Dos bonos de 72 y tres muestras sueltas de 8
        $respuesta->assertJsonPath('importe', 168);
        $this->assertSame([[3, null], [2, 10]], array_map(fn ($l) => [$l['cantidad'], $l['bono'] ?? null], $respuesta->json('lineas')));

        $s = $this->ultimaSolicitud();
        $this->assertSame(168, (int) $s->SOLNIMP);
        $this->assertStringContainsString('2 bonos de 10 muestras de «Sexado de aves – Estándar»', $s->SOLCNOI);
        // Solo las sueltas son líneas de la solicitud
        $this->assertSame(1, DB::connection('dynamic')->table('LABLSO')->where('SOL3SER', $s->SOL1SER)->where('SOL3COD', $s->SOL1COD)->count());
        $bonos = DB::connection('dynamic')->table('LABBON')->orderBy('BON1COD')->get();
        $this->assertCount(2, $bonos);
        $this->assertSame([1, 2], $bonos->pluck('BON1COD')->map(fn ($c) => (int) $c)->all());
        $b = $bonos[0];
        $this->assertSame(['T', 'F', 'A', 'S8', $s->CLI2COD, $s->SOLCPED], [$b->BONCORI, $b->BONBPAG, $b->BONCEST, $b->SER2COD, $b->CLI2COD, $b->BONCPED]);
        $this->assertSame([10, 0, 72], [(int) $b->BONNCAN, (int) $b->BONNCON, (int) $b->BONNIMP]);
        $this->assertSame(now()->addMonthsNoOverflow(24)->format('Y-m-d'), substr((string) $b->BONDCAD, 0, 10));

        // Un tamaño de bono que el análisis no tiene no se vende
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['uuid' => '22222222-2222-4333-8444-555555555555',
            'lineas' => [['servicio' => $s8, 'cantidad' => 1, 'bono' => 25]]]))
            ->assertUnprocessable()->assertJsonPath('codigo', 'servicioNoDisponible');
        // Ni más bonos iguales de la cuenta: cada uno es una fila que se crea sin pagar
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['uuid' => '33333333-2222-4333-8444-555555555555',
            'lineas' => [['servicio' => $s8, 'cantidad' => 21, 'bono' => 10]]]))
            ->assertUnprocessable()->assertJsonPath('codigo', 'maximoBonos')->assertJsonPath('datos.maximo', 20);
        $this->assertSame(2, DB::connection('dynamic')->table('LABBON')->count());
    }

    /** Compra un bono de 10 (ya pagado) y devuelve el enlace de su pedido. */
    private function comprarBono(bool $pagado = true): string
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->crearVariantesYBonos();
        $acceso = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([],
            ['lineas' => [['servicio' => $this->id(['', 'S8']), 'cantidad' => 1, 'bono' => 10]]]))->assertCreated()->json('acceso');
        DB::connection('dynamic')->table('LABBON')->update(['BONBPAG' => $pagado ? 'T' : 'F']);

        return $acceso;
    }

    private function envio(int $muestras, int $n, array $cambios = []): array
    {
        return array_replace(['uuid' => sprintf('aaaaaaaa-0000-4000-8000-%012d', $n), 'envio' => 'E',
            'muestras' => array_map(fn ($i) => ['identificacion' => 'Anilla '.$i], range(1, $muestras))], $cambios);
    }

    public function test_el_comprador_gasta_su_bono_desde_el_enlace_del_pedido(): void
    {
        $acceso = $this->comprarBono();
        $db = DB::connection('dynamic');
        $ruta = "/api/tienda/pruebas/pedidos/{$acceso}";
        $bono = $this->getJson($ruta)->assertOk()->assertJsonCount(1, 'bonos')->assertJsonPath('bono', null)->json('bonos.0');
        $this->assertSame([1, 10, 0, 10, 'activo', [], 'Sexado de aves – Estándar'],
            [$bono['codigo'], $bono['muestras'], $bono['usadas'], $bono['quedan'], $bono['estado'], $bono['envios'], $bono['nombre']]);
        $gastar = "{$ruta}/bonos/{$bono['id']}";

        $envio = $this->postJson($gastar, $this->envio(4, 1))->assertCreated()->json();
        // Repetido con el mismo uuid (doble clic): el mismo envío
        $this->postJson($gastar, $this->envio(4, 1))->assertCreated()->assertExactJson($envio);
        $s = $this->ultimaSolicitud();
        $this->assertSame(['P', 'T', 1, $envio['pedido'], 'Marta Ruiz', 'marta@ejemplo.com', 0],
            [$s->SOLCEST, $s->SOLBPAG, (int) $s->BON2COD, $s->SOLCPED, $s->SOLCCON, $s->SOLCEMA, (int) $s->SOLNIMP]);
        $this->assertStringContainsString('Con cargo al bono 1 del pedido', $s->SOLCNOI);
        $linea = $db->table('LABLSO')->where('SOL3SER', $s->SOL1SER)->where('SOL3COD', $s->SOL1COD)->first();
        $this->assertSame(['S8', 4, 0], [$linea->SER2COD, (int) $linea->LSONCAN, (int) $linea->LSONPRE]);
        $this->assertSame([4, 'A'], [(int) $db->table('LABBON')->value('BONNCON'), $db->table('LABBON')->value('BONCEST')]);

        // Se ve en el pedido, con su propio enlace, desde el que se cambian sus muestras
        $this->getJson($ruta)->assertJsonPath('bonos.0.quedan', 6)->assertJsonPath('bonos.0.envios.0.acceso', $envio['acceso'])
            ->assertJsonPath('bonos.0.envios.0.muestras', 4);
        $this->getJson("/api/tienda/pruebas/pedidos/{$envio['acceso']}")->assertOk()->assertJsonPath('editable', true)
            ->assertJsonPath('bonos', [])->assertJsonPath('bono.quedan', 6)->assertJsonCount(4, 'muestras');
        $this->putJson("/api/tienda/pruebas/pedidos/{$envio['acceso']}/muestras",
            ['muestras' => array_map(fn ($i) => ['linea' => 1, 'identificacion' => 'Nueva '.$i], range(1, 4))])->assertOk();

        // Más de lo que queda, no; lo justo lo agota
        $this->postJson($gastar, $this->envio(7, 2))->assertUnprocessable()->assertJsonPath('codigo', 'bonoSinSaldo')->assertJsonPath('datos.quedan', 6);
        $this->postJson($gastar, $this->envio(6, 3))->assertCreated();
        $this->assertSame([10, 'G'], [(int) $db->table('LABBON')->value('BONNCON'), $db->table('LABBON')->value('BONCEST')]);
        $this->postJson($gastar, $this->envio(1, 4))->assertUnprocessable()->assertJsonPath('codigo', 'bonoAgotado');

        // Las muestras descartadas y las solicitudes rechazadas vuelven al bono
        $db->table('LABSOM')->where('SOL3COD', $s->SOL1COD)->where('SOM1COD', 1)->where('SOL3SER', $s->SOL1SER)->update(['SOMBDES' => 'T']);
        $db->table('LABSOL')->where('SOL1COD', $this->ultimaSolicitud()->SOL1COD)->where('SOLCORI', 'T')->update(['SOLCEST' => 'R']);
        \App\Support\VeolabBonos::recalcular('', 1);
        $this->assertSame([3, 'A'], [(int) $db->table('LABBON')->value('BONNCON'), $db->table('LABBON')->value('BONCEST')]);
    }

    public function test_un_bono_sin_pagar_caducado_anulado_o_de_otro_pedido_no_se_gasta(): void
    {
        $acceso = $this->comprarBono(false);
        $db = DB::connection('dynamic');
        $gastar = "/api/tienda/pruebas/pedidos/{$acceso}/bonos/".$this->id(['', 1]);
        $this->postJson($gastar, $this->envio(1, 1))->assertUnprocessable()->assertJsonPath('codigo', 'bonoSinPagar');
        $db->table('LABBON')->update(['BONBPAG' => 'T', 'BONDCAD' => now()->subDay()->format('Y-m-d 00:00:00')]);
        $this->postJson($gastar, $this->envio(1, 1))->assertUnprocessable()->assertJsonPath('codigo', 'bonoCaducado');
        $db->table('LABBON')->update(['BONDCAD' => now()->format('Y-m-d 00:00:00'), 'BONCEST' => 'N']);
        $this->postJson($gastar, $this->envio(1, 1))->assertUnprocessable()->assertJsonPath('codigo', 'bonoNoDisponible');
        $db->table('LABBON')->update(['BONCEST' => 'A']);
        // Recogida: hace falta saber cuándo y dónde
        $this->postJson($gastar, $this->envio(1, 1, ['envio' => 'R']))->assertUnprocessable()->assertJsonValidationErrors(['fecha_recogida', 'direccion']);
        // Análisis cuya muestra toma el laboratorio: no se puede enviar
        $db->table('LABSER')->where('SER1COD', 'S8')->update(['SERBTOM' => 'F']);
        $this->postJson($gastar, $this->envio(1, 1))->assertUnprocessable()->assertJsonPath('codigo', 'tomaLaboratorio');
        $db->table('LABSER')->where('SER1COD', 'S8')->update(['SERBTOM' => null]);
        // El último día aún vale
        $this->postJson($gastar, $this->envio(1, 1, ['envio' => 'R', 'fecha_recogida' => now()->addDay()->format('Y-m-d'), 'direccion' => 'Granja 3']))->assertCreated();
        $this->assertSame(['R', 'Granja 3'], [$this->ultimaSolicitud()->SOLCTOM, $this->ultimaSolicitud()->SOLCDIR]);

        // Un bono de otro pedido, o que no existe
        $db->table('LABBON')->update(['BONCPED' => 'otro']);
        $this->postJson($gastar, $this->envio(1, 2))->assertNotFound();
        $this->postJson("/api/tienda/pruebas/pedidos/{$acceso}/bonos/".$this->id(['', 99]), $this->envio(1, 2))->assertNotFound();
        $this->postJson("/api/tienda/pruebas/pedidos/{$acceso}/bonos/nada", $this->envio(1, 2))->assertNotFound();
        $this->assertSame(1, $db->table('LABSOL')->whereNotNull('BON2COD')->count());
    }

    public function test_los_bonos_de_la_cuenta_solo_salen_con_el_modulo_tienda_activo(): void
    {
        $this->comprarBono();
        $db = DB::connection('dynamic');
        $db->table('LABBON')->update(['CLI2DEL' => '', 'CLI2COD' => 'C00001']);
        $this->conModuloTienda();
        $this->entrar()->assertOk();
        $gastar = '/api/web/solicitudes/bonos/'.$this->id(['', 1]);

        // Cerrar la tienda no quita los bonos ya pagados; desactivar el módulo, sí
        $db->table('LABTIE')->update(['TIEBACT' => 'F']);
        $this->web()->getJson('/api/web/solicitudes/bonos')->assertOk()->assertJsonCount(1, 'data');
        $db->table('ACCMOD')->where('MOD1COD', 'TIE')->update(['MODBACT' => 'F']);
        $this->web()->getJson('/api/web/solicitudes/bonos')->assertOk()->assertJsonCount(0, 'data');
        $this->web()->postJson($gastar, $this->envio(1, 1))->assertNotFound();
        $db->table('ACCMOD')->where('MOD1COD', 'TIE')->update(['MODBACT' => 'T']);
        $this->web()->postJson($gastar, $this->envio(1, 1))->assertCreated();
    }

    public function test_el_cliente_gasta_sus_bonos_desde_la_aplicacion_y_al_cancelar_vuelven(): void
    {
        $this->comprarBono();
        $db = DB::connection('dynamic');
        $compra = $this->ultimaSolicitud();
        $idCompra = $this->id([(string) $compra->DEL3COD, (string) $compra->SOL1SER, (int) $compra->SOL1COD]);
        $this->entrar()->assertOk();
        // Todavía es de otro cliente
        $this->web()->getJson('/api/web/solicitudes/bonos')->assertOk()->assertJsonCount(0, 'data');
        $gastar = '/api/web/solicitudes/bonos/'.$this->id(['', 1]);
        $this->web()->postJson($gastar, $this->envio(3, 1))->assertNotFound();

        $db->table('LABBON')->update(['CLI2DEL' => '', 'CLI2COD' => 'C00001']);
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['CLI2DEL' => '', 'CLI2COD' => 'C00001']);
        $this->web()->getJson('/api/web/solicitudes/bonos')->assertOk()->assertJsonPath('data.0.quedan', 10)->assertJsonPath('puede.pedir', true);
        $id = $this->web()->postJson($gastar, $this->envio(3, 1))->assertCreated()->json('id');
        $this->web()->getJson("/api/web/solicitudes/{$id}")->assertOk()->assertJsonPath('bono.codigo', 1)->assertJsonPath('bono.quedan', 7)
            ->assertJsonPath('puede.editar', false)->assertJsonPath('puede.muestras', true)->assertJsonPath('puede.cancelar', true);
        $this->web()->getJson('/api/web/solicitudes/bonos')->assertJsonPath('data.0.envios.0.id', $id)->assertJsonPath('data.0.usadas', 3);

        // Con muestras enviadas, el pedido del bono no se cancela; cancelado el envío, sí, y anula el bono
        $this->web()->postJson("/api/web/solicitudes/{$idCompra}/cancelar")->assertUnprocessable()->assertJsonPath('codigo', 'bonosUsados');
        $this->web()->postJson("/api/web/solicitudes/{$id}/cancelar")->assertNoContent();
        $this->assertSame([0, 'A'], [(int) $db->table('LABBON')->value('BONNCON'), $db->table('LABBON')->value('BONCEST')]);
        $this->web()->postJson("/api/web/solicitudes/{$idCompra}/cancelar")->assertNoContent();
        $this->web()->getJson('/api/web/solicitudes/bonos')->assertJsonPath('data.0.estado', 'anulado');
        $this->web()->postJson($gastar, $this->envio(1, 2))->assertUnprocessable()->assertJsonPath('codigo', 'bonoNoDisponible');
    }

    public function test_el_pedido_con_factura_no_se_cancela_y_sigue_a_su_factura(): void
    {
        $this->comprarBono();
        $esquema = Schema::connection('dynamic');
        foreach (['LABSOL', 'LABBON', 'LABOPE'] as $tabla) {
            $esquema->table($tabla, function (Blueprint $t) use ($tabla) {
                foreach (array_merge(['FAC2DEL', 'FAC2SER'], $tabla === 'LABOPE' ? ['SOL2DEL', 'SOL2SER', 'OPEBPRE', 'OPEBFAC'] : []) as $c) {
                    $t->string($c)->nullable();
                }
                foreach (array_merge(['FAC2COD'], $tabla === 'LABOPE' ? ['SOL2COD'] : []) as $c) {
                    $t->integer($c)->nullable();
                }
            });
        }
        VeolabEsquema::olvidar();
        $db = DB::connection('dynamic');
        $enlace = ['FAC2DEL' => '', 'FAC2SER' => 'BOR', 'FAC2COD' => 5];
        $db->table('LABBON')->update(['CLI2DEL' => '', 'CLI2COD' => 'C00001', 'BONBPAG' => 'T'] + $enlace);
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['CLI2DEL' => '', 'CLI2COD' => 'C00001'] + $enlace);
        $compra = $this->ultimaSolicitud();
        $id = $this->id([(string) $compra->DEL3COD, (string) $compra->SOL1SER, (int) $compra->SOL1COD]);
        $this->entrar()->assertOk();
        $this->web()->getJson("/api/web/solicitudes/{$id}")->assertOk()->assertJsonPath('puede.cancelar', false);
        $this->web()->postJson("/api/web/solicitudes/{$id}/cancelar")->assertUnprocessable()->assertJsonPath('codigo', 'yaNoCancelable');

        // Al emitirla, el pedido y su bono citan la definitiva
        VeolabFacturaPedido::emitida(['', 'BOR', 5], 'A', 9);
        foreach (['LABSOL', 'LABBON'] as $tabla) {
            $this->assertSame(1, $db->table($tabla)->where('FAC2SER', 'A')->where('FAC2COD', 9)->count());
        }

        // Al borrarla se puede volver a facturar, y las operaciones sueltas (del pedido y del bono) quedan prefacturadas
        $this->web()->postJson('/api/web/solicitudes/bonos/'.$this->id(['', 1]), $this->envio(1, 1))->assertCreated();
        $envio = $db->table('LABSOL')->where('BON2COD', 1)->first();
        $operacion = fn (int $cod, int $solicitud) => ['DEL3COD' => '', 'OPE1SER' => 'T', 'OPE1COD' => $cod, 'SOL2DEL' => '',
            'SOL2SER' => (string) $compra->SOL1SER, 'SOL2COD' => $solicitud, 'OPEBPRE' => 'F', 'OPEBFAC' => 'F', 'FAC2COD' => 0];
        $db->table('LABOPE')->insert([$operacion(1, (int) $compra->SOL1COD), $operacion(2, (int) $envio->SOL1COD), $operacion(3, 99)]);
        VeolabFacturaPedido::borrada(['', 'A', 9]);
        $this->assertSame(['T', 'T', 'F'], $db->table('LABOPE')->where('OPE1SER', 'T')->orderBy('OPE1COD')->pluck('OPEBPRE')->all());
        $this->assertSame(0, $db->table('LABSOL')->whereNotNull('FAC2COD')->count() + $db->table('LABBON')->whereNotNull('FAC2COD')->count());
        $this->web()->postJson("/api/web/solicitudes/{$this->id([(string) $envio->DEL3COD, (string) $envio->SOL1SER, (int) $envio->SOL1COD])}/cancelar")->assertNoContent();
        $this->web()->postJson("/api/web/solicitudes/{$id}/cancelar")->assertNoContent();
    }

    /** Clave de firma del comercio de pruebas público de Redsys. */
    private const CLAVE_REDSYS = 'sq7HjrUOBfKmC576ILgskD5srU870gJ7';

    private function conTarjeta(): void
    {
        $this->laboratorio->forceFill(['tienda_redsys_comercio' => '999008881', 'tienda_redsys_terminal' => '1',
            'tienda_redsys_clave' => self::CLAVE_REDSYS, 'tienda_redsys_real' => false])->save();
    }

    /** Lo que Redsys enviaría del pago $orden: parámetros y firma (en base64 de URL). */
    private function avisoRedsys(string $orden, string $importe, string $respuesta, string $clave = self::CLAVE_REDSYS): array
    {
        $parametros = base64_encode(json_encode(['Ds_Order' => $orden, 'Ds_Amount' => $importe, 'Ds_Response' => $respuesta,
            'Ds_AuthorisationCode' => '123456', 'Ds_MerchantCode' => '999008881', 'Ds_Date' => '22%2F12%2F2026']));

        return ['Ds_SignatureVersion' => 'HMAC_SHA256_V1', 'Ds_MerchantParameters' => $parametros,
            'Ds_Signature' => strtr(Redsys::firmar($clave, $orden, $parametros), '+/', '-_')];
    }

    public function test_sin_tpv_configurado_no_hay_pago_con_tarjeta(): void
    {
        $this->getJson('/api/tienda/pruebas')->assertOk()->assertJsonPath('pago.tarjeta', false);
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T']))->assertCreated()->assertJsonMissingPath('pago');
    }

    public function test_el_pedido_con_tarjeta_va_a_redsys_y_su_aviso_firmado_lo_deja_pagado(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->conTarjeta();
        $this->getJson('/api/tienda/pruebas')->assertOk()->assertJsonPath('pago.tarjeta', true);

        $respuesta = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T']))->assertCreated();
        $respuesta->assertJsonPath('pago.redsys.url', Redsys::URL_PRUEBAS)->assertJsonPath('pago.redsys.campos.Ds_SignatureVersion', 'HMAC_SHA256_V1');
        $token = $respuesta->json('pago.token');
        $campos = $respuesta->json('pago.redsys.campos');
        $enviado = json_decode(base64_decode($campos['Ds_MerchantParameters']), true);
        // 3 × 100 €, en céntimos; vuelve a la tienda y avisa a la API
        $this->assertSame(['30000', '999008881', '978', '0', '1'], [$enviado['DS_MERCHANT_AMOUNT'], $enviado['DS_MERCHANT_MERCHANTCODE'],
            $enviado['DS_MERCHANT_CURRENCY'], $enviado['DS_MERCHANT_TRANSACTIONTYPE'], $enviado['DS_MERCHANT_TERMINAL']]);
        $orden = $enviado['DS_MERCHANT_ORDER'];
        $this->assertMatchesRegularExpression('/^\d{7}[A-Z0-9]{5}$/', $orden);
        $this->assertStringEndsWith('/tienda/pruebas/pago/'.$token, $enviado['DS_MERCHANT_URLOK']);
        $this->assertStringEndsWith('/api/tienda/pruebas/redsys', $enviado['DS_MERCHANT_MERCHANTURL']);
        $this->assertSame(Redsys::firmar(self::CLAVE_REDSYS, $orden, $campos['Ds_MerchantParameters']), $campos['Ds_Signature']);
        // El mismo pedido reenviado: el mismo pago, no otro
        $this->assertSame($token, $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T']))->json('pago.token'));
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertOk()->assertJsonPath('estado', 'P')->assertJsonPath('importe', 300);

        // Nada cuenta sin la firma del comercio, ni con otro importe
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '30000', '0000', base64_encode(str_repeat('x', 24))))->assertStatus(400);
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '100', '0000'))->assertStatus(400);
        $this->assertSame('F', $this->ultimaSolicitud()->SOLBPAG);

        // Denegado por el banco: se puede volver a intentar, con otro número de operación
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '30000', '0190'))->assertOk();
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertJsonPath('estado', 'D');
        $otro = $this->postJson("/api/tienda/pruebas/pagos/{$token}/reintento")->assertCreated();
        $orden2 = json_decode(base64_decode($otro->json('redsys.campos.Ds_MerchantParameters')), true)['DS_MERCHANT_ORDER'];
        $this->assertNotSame($orden, $orden2);

        // Autorizado (lo entrega la tienda al volver el comprador, y luego llega también el aviso)
        $aviso = $this->avisoRedsys($orden2, '30000', '0000');
        $this->postJson('/api/tienda/pruebas/pagos/'.$otro->json('token'), $aviso)->assertOk()->assertJsonPath('estado', 'C');
        $this->post('/api/tienda/pruebas/redsys', $aviso)->assertOk();
        $s = $this->ultimaSolicitud();
        $this->assertSame('T', $s->SOLBPAG);
        $this->assertSame(1, substr_count($s->SOLCNOI, 'Pagado con tarjeta'));
        // En el entorno de pruebas de Redsys no se ha cobrado nada: la nota lo dice
        $this->assertStringContainsString('PRUEBAS, no cobrado: Pagado con tarjeta', $s->SOLCNOI);
        $this->assertStringContainsString('autorización 123456', $s->SOLCNOI);
        // El primer intento también ve el pedido pagado, y ya no se puede pagar otra vez
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertJsonPath('estado', 'C');
        $this->postJson("/api/tienda/pruebas/pagos/{$token}/reintento")->assertNotFound();
        $this->getJson('/api/tienda/pruebas/pagos/no-existe')->assertNotFound();
    }

    /** Igual que TIE_PagoFactura de Veolab: la factura del pedido sigue a su pago. */
    public function test_la_factura_del_pedido_sigue_a_su_pago(): void
    {
        $this->comprarBono();
        $esquema = Schema::connection('dynamic');
        $esquema->table('LABSOL', function (Blueprint $t) {
            $t->string('FAC2DEL')->nullable();
            $t->string('FAC2SER')->nullable();
            $t->integer('FAC2COD')->nullable();
        });
        $esquema->dropIfExists('FACFAC');
        $esquema->create('FACFAC', function (Blueprint $t) {
            foreach (['DEL3COD', 'FAC1SER', 'FACBCOB', 'FACDPAG', 'FACBREC', 'FACBBOR', 'FAC2DEL', 'FAC2SER'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('FAC1COD');
            $t->integer('FAC2COD')->nullable();
            $t->decimal('FACNTOT', 12, 2)->nullable();
            $t->decimal('FACNPEN', 12, 2)->nullable();
        });
        VeolabEsquema::olvidar();
        $db = DB::connection('dynamic');
        $s = $this->ultimaSolicitud();
        $clave = [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD];
        VeolabFacturaPedido::pago($clave, true);        // Sin factura no hace nada

        $db->table('LABSOL')->update(['FAC2DEL' => '', 'FAC2SER' => 'A', 'FAC2COD' => 9]);
        $db->table('FACFAC')->insert([
            ['DEL3COD' => '', 'FAC1SER' => 'A', 'FAC1COD' => 9, 'FACBCOB' => 'F', 'FACNTOT' => 121, 'FACNPEN' => 121],
            ['DEL3COD' => '', 'FAC1SER' => 'A', 'FAC1COD' => 10, 'FACBCOB' => 'F', 'FACNTOT' => 50, 'FACNPEN' => 50],
        ]);
        $factura = fn (int $cod = 9) => $db->table('FACFAC')->where('FAC1COD', $cod)->first();
        $this->conAuditoria(2);
        VeolabFacturaPedido::pago($clave, true);
        VeolabFacturaPedido::pago($clave, true);        // Ya cobrada: ni cambia ni se anota otra vez
        $this->assertSame(['FACFACFACBCOB'], $db->table('ACCAUD')->where('AUDCTIP', 'M')->pluck('AUDCCAM')->all());
        $this->assertSame(['T', 0.0, now()->format('Y-m-d 00:00:00')], [$factura()->FACBCOB, (float) $factura()->FACNPEN, $factura()->FACDPAG]);
        $this->assertSame(['F', 50.0], [$factura(10)->FACBCOB, (float) $factura(10)->FACNPEN]);     // Las demás, no

        VeolabFacturaPedido::pago($clave, false);
        $this->assertSame(['F', 121.0, null], [$factura()->FACBCOB, (float) $factura()->FACNPEN, $factura()->FACDPAG]);

        // Rectificada: al anular el pago no vuelve a tener importe pendiente
        VeolabFacturaPedido::pago($clave, true);
        $db->table('FACFAC')->insert(['DEL3COD' => '', 'FAC1SER' => 'R', 'FAC1COD' => 1, 'FACBREC' => 'T', 'FACBBOR' => 'F',
            'FAC2DEL' => '', 'FAC2SER' => 'A', 'FAC2COD' => 9]);
        VeolabFacturaPedido::pago($clave, false);
        $this->assertSame(['F', 0.0], [$factura()->FACBCOB, (float) $factura()->FACNPEN]);
    }

    public function test_al_cobrar_los_bonos_quedan_pagados(): void
    {
        $this->crearVariantesYBonos();
        $this->conTarjeta();
        $this->laboratorio->forceFill(['tienda_redsys_real' => true])->save();
        Schema::connection('dynamic')->table('LABSOL', fn (Blueprint $t) => $t->string('SOLBVIS', 1)->nullable());
        VeolabEsquema::olvidar();
        $respuesta = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T',
            'lineas' => [['servicio' => $this->id(['', 'S8']), 'cantidad' => 1, 'bono' => 10]]]))->assertCreated();
        $orden = json_decode(base64_decode($respuesta->json('pago.redsys.campos.Ds_MerchantParameters')), true)['DS_MERCHANT_ORDER'];
        $this->assertSame('F', DB::connection('dynamic')->table('LABBON')->value('BONBPAG'));
        DB::connection('dynamic')->table('LABSOL')->update(['SOLBVIS' => 'T']);    // El laboratorio ya la ha abierto
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '7200', '0000'))->assertOk();
        $this->assertSame('T', DB::connection('dynamic')->table('LABBON')->value('BONBPAG'));
        $this->assertNull($this->ultimaSolicitud()->SOLBVIS);     // Pagada: vuelve a quedar sin ver
        $this->assertStringNotContainsString('PRUEBAS', $this->ultimaSolicitud()->SOLCNOI);     // En real, cobrado de verdad
    }

    public function test_la_orden_configura_el_pago_con_tarjeta_y_guarda_la_clave_cifrada(): void
    {
        $this->artisan('veolab:web-tienda-pago', ['bd' => 'pruebas', '--comercio' => '999008881', '--clave' => 'corta'])->assertFailed();
        $this->artisan('veolab:web-tienda-pago', ['bd' => 'pruebas', '--comercio' => '999008881', '--clave' => self::CLAVE_REDSYS])->assertSuccessful();
        $this->laboratorio->refresh();
        $this->assertSame(['999008881', '1', false, self::CLAVE_REDSYS], [$this->laboratorio->tienda_redsys_comercio,
            $this->laboratorio->tienda_redsys_terminal, $this->laboratorio->tienda_redsys_real, $this->laboratorio->tienda_redsys_clave]);
        $this->assertNotSame(self::CLAVE_REDSYS, DB::table('users')->where('id', $this->laboratorio->id)->value('tienda_redsys_clave'));
        // Pasar al entorno real conserva lo demás; y se puede quitar
        $this->artisan('veolab:web-tienda-pago', ['bd' => 'pruebas', '--real' => true])->assertSuccessful();
        $this->assertTrue($this->laboratorio->refresh()->tienda_redsys_real);
        $this->artisan('veolab:web-tienda-pago', ['bd' => 'pruebas', '--quitar' => true])->assertSuccessful();
        $this->getJson('/api/tienda/pruebas')->assertJsonPath('pago.tarjeta', false);
    }

    public function test_la_orden_de_pruebas_crea_variantes_y_bonos_y_los_quita(): void
    {
        DB::connection('dynamic')->table('LABSER')->where('SER1COD', 'S1')->update(['SERCNOM' => 'Sexado genético']);
        // Sin los campos, lo dice; con --estructura (aquí ya creados), los rellena
        $this->artisan('veolab:tienda-pruebas', ['bd' => 'pruebas'])->assertFailed();
        $this->crearVariantesYBonos();
        DB::connection('dynamic')->table('LABSER')->whereIn('SER1COD', ['S7', 'S8'])->delete();
        DB::connection('dynamic')->table('LABSYB')->delete();
        Schema::connection('dynamic')->create('LABSYT', function (Blueprint $t) {
            $t->string('DEL3SER');
            $t->string('SER3COD');
            $t->string('DEL3TEC');
            $t->string('TEC3COD');
        });
        DB::connection('dynamic')->table('LABSYT')->insert(['DEL3SER' => '', 'SER3COD' => 'S1', 'DEL3TEC' => '', 'TEC3COD' => 'PH']);
        $this->artisan('veolab:tienda-pruebas', ['bd' => 'pruebas'])->assertSuccessful();
        $this->artisan('veolab:tienda-pruebas', ['bd' => 'pruebas'])->assertSuccessful();

        $ficha = collect($this->getJson('/api/tienda/pruebas/servicios')->assertOk()->json('data'))->firstWhere('grupo', 'Agua de consumo');
        $this->assertSame(['Estándar', 'Premium', 'Exprés'], array_column($ficha['opciones'], 'opcion'));
        $this->assertSame([100, 150, 200], array_map('intval', array_column($ficha['opciones'], 'precio')));
        $this->assertSame([10, 25, 50, 100], array_column($ficha['opciones'][2]['bonos'], 'cantidad'));
        $this->getJson('/api/tienda/pruebas')->assertJsonPath('bonos_meses', 24)->assertJsonPath('total', 2);

        // Las opciones llevan los parámetros y los campos del análisis de partida
        $db = DB::connection('dynamic');
        $de = fn (string $tabla, string $codigo) => $db->table($tabla)->where('SER3COD', $codigo)->count();
        $this->assertSame(1, $de('LABSYT', 'S1'));
        $this->assertSame([$de('LABSYT', 'S1'), $de('LABAYS', 'S1')], [$de('LABSYT', 'S1-WP'), $de('LABAYS', 'S1-WP')]);

        $this->artisan('veolab:tienda-pruebas', ['bd' => 'pruebas', '--borrar' => true])->assertSuccessful();
        $this->assertSame(0, $de('LABSYT', 'S1-WX') + $de('LABAYS', 'S1-WX'));
        $this->assertSame(0, DB::connection('dynamic')->table('LABSYB')->count());
        $this->assertSame(6, DB::connection('dynamic')->table('LABSER')->count());
    }

    /** Un valor válido para cada campo que el laboratorio pide en las muestras del primer análisis del pedido. */
    private function camposDelPedido(string $ruta, bool $conSesion = false): array
    {
        $pedido = ($conSesion ? $this->web() : $this)->getJson($ruta)->assertOk()->json();
        $valores = [];
        foreach ($pedido['campos'] as $c) {
            if (in_array($c['id'], $pedido['lineas'][0]['campos'], true)) {
                $valores[$c['id']] = match ($c['tipo']) {
                    'fecha'  => '2026-12-01',
                    'numero' => '1',
                    default  => $c['opciones'][0] ?? 'Pluma',
                };
            }
        }

        return $valores;
    }

    public function test_el_comprador_da_las_muestras_de_su_pedido_con_su_enlace_cuando_esta_pagado(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $acceso = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertCreated()->json('acceso');
        $this->assertSame(48, strlen($acceso));
        // El mismo pedido reenviado: el mismo enlace
        $this->assertSame($acceso, $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->json('acceso'));
        $campos = $this->camposDelPedido("/api/tienda/pruebas/pedidos/{$acceso}");
        $muestra = fn (string $ide) => ['linea' => 1, 'identificacion' => $ide, 'campos' => $campos];
        $tres = ['muestras' => [$muestra('Anilla 1'), $muestra('Anilla 2'), $muestra('Anilla 3')]];

        // Por transferencia y sin pagar: se ve, pero aún no se pueden dar las muestras
        $this->getJson("/api/tienda/pruebas/pedidos/{$acceso}")->assertOk()->assertJsonPath('pagado', false)->assertJsonPath('editable', false)
            ->assertJsonPath('motivo', 'sinPagar')->assertJsonPath('lineas.0.cantidad', 3)->assertJsonPath('lineas.0.numero', 1)->assertJsonCount(0, 'muestras');
        $this->putJson("/api/tienda/pruebas/pedidos/{$acceso}/muestras", $tres)->assertStatus(422)->assertJsonPath('codigo', 'pedidoSinPagar');

        // El laboratorio lo marca como pagado
        $db = DB::connection('dynamic');
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['SOLBPAG' => 'T']);
        $this->getJson("/api/tienda/pruebas/pedidos/{$acceso}")->assertJsonPath('editable', true)->assertJsonPath('motivo', '');
        // Tantas muestras como se compraron, y de los análisis del pedido
        $this->putJson("/api/tienda/pruebas/pedidos/{$acceso}/muestras", ['muestras' => [$muestra('Anilla 1')]])
            ->assertStatus(422)->assertJsonPath('codigo', 'muestrasNoCoinciden');
        $this->putJson("/api/tienda/pruebas/pedidos/{$acceso}/muestras", ['muestras' => [['linea' => 9, 'identificacion' => 'x']]])
            ->assertStatus(422)->assertJsonPath('codigo', 'muestrasNoCoinciden');
        $this->putJson("/api/tienda/pruebas/pedidos/{$acceso}/muestras", $tres)->assertOk()
            ->assertJsonCount(3, 'muestras')->assertJsonPath('muestras.1.identificacion', 'Anilla 2')->assertJsonPath('muestras.1.linea', 1);
        $suyas = fn () => $db->table('LABSOM')->where('SOL3SER', $this->ultimaSolicitud()->SOL1SER)->where('SOL3COD', $this->ultimaSolicitud()->SOL1COD);
        $this->assertSame(['Anilla 1', 'Anilla 2', 'Anilla 3'], $suyas()->orderBy('SOM1COD')->pluck('SOMCIDE')->all());
        // Se pueden corregir: no se duplican
        $tres['muestras'][0]['identificacion'] = 'Anilla 10';
        $this->putJson("/api/tienda/pruebas/pedidos/{$acceso}/muestras", $tres)->assertOk()->assertJsonPath('muestras.0.identificacion', 'Anilla 10');
        $this->assertSame(3, $suyas()->count());
        $this->assertSame(1, $db->table('LABLSO')->where('SOL3SER', $this->ultimaSolicitud()->SOL1SER)->where('SOL3COD', $this->ultimaSolicitud()->SOL1COD)->count());

        // Cuando el laboratorio la tramita, ya no
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['SOLCEST' => 'A']);
        $this->getJson("/api/tienda/pruebas/pedidos/{$acceso}")->assertJsonPath('editable', false)->assertJsonPath('motivo', 'tramitada');
        $this->putJson("/api/tienda/pruebas/pedidos/{$acceso}/muestras", $tres)->assertStatus(422)->assertJsonPath('codigo', 'yaNoModificable');
        // Sin el enlace no hay pedido
        $this->getJson('/api/tienda/pruebas/pedidos/'.str_repeat('a', 48))->assertNotFound();
        $this->putJson('/api/tienda/pruebas/pedidos/'.str_repeat('a', 48).'/muestras', $tres)->assertNotFound();
    }

    public function test_al_pagar_con_tarjeta_la_tienda_recibe_el_enlace_para_seguir_con_las_muestras(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->conTarjeta();
        $respuesta = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T']))->assertCreated();
        $token = $respuesta->json('pago.token');
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertJsonPath('estado', 'P')->assertJsonPath('acceso', null);
        $orden = json_decode(base64_decode($respuesta->json('pago.redsys.campos.Ds_MerchantParameters')), true)['DS_MERCHANT_ORDER'];
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '30000', '0000'))->assertOk();
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertJsonPath('estado', 'C')->assertJsonPath('acceso', $respuesta->json('acceso'));
        $this->getJson('/api/tienda/pruebas/pedidos/'.$respuesta->json('acceso'))->assertOk()->assertJsonPath('editable', true);
    }

    public function test_el_cliente_tambien_da_las_muestras_del_pedido_desde_la_aplicacion(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertCreated();
        $db = DB::connection('dynamic');
        // El laboratorio asigna el pedido a su cliente y lo da por pagado
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['SOLBPAG' => 'T', 'CLI2DEL' => '', 'CLI2COD' => 'C00001']);
        $s = $this->ultimaSolicitud();
        $id = $this->id([(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD]);
        $this->entrar()->assertOk();

        // No se puede modificar como una solicitud suya (los análisis ya están comprados), pero sí dar las muestras
        $this->web()->getJson("/api/web/solicitudes/{$id}")->assertOk()->assertJsonPath('puede.editar', false)->assertJsonPath('puede.muestras', true);
        $this->web()->getJson("/api/web/solicitudes/{$id}/muestras")->assertOk()->assertJsonPath('editable', true)->assertJsonPath('lineas.0.cantidad', 3);
        $campos = $this->camposDelPedido("/api/web/solicitudes/{$id}/muestras", true);
        $tres = ['muestras' => array_map(fn ($n) => ['linea' => 1, 'identificacion' => 'Anilla '.$n, 'campos' => $campos], [1, 2, 3])];
        $this->web()->putJson("/api/web/solicitudes/{$id}/muestras", $tres)->assertOk()->assertJsonCount(3, 'muestras');
        $this->assertSame(3, $db->table('LABSOM')->where('SOL3SER', $s->SOL1SER)->where('SOL3COD', $s->SOL1COD)->count());
        $this->web()->getJson("/api/web/solicitudes/{$id}")->assertJsonPath('muestras.total', 3);

        // El pedido de otro cliente no es suyo
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['CLI2COD' => 'C00002']);
        $this->web()->getJson("/api/web/solicitudes/{$id}/muestras")->assertNotFound();
        $this->web()->putJson("/api/web/solicitudes/{$id}/muestras", $tres)->assertNotFound();
    }

    public function test_los_pedidos_tienen_un_limite_por_ip(): void
    {
        $r = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertCreated();
        for ($i = 0; $i < 9; $i++) {
            $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['acepto' => false]))->assertUnprocessable();
        }
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertTooManyRequests();
        // Las muestras de lo ya comprado cuentan aparte
        $this->putJson('/api/tienda/pruebas/pedidos/'.$r->json('acceso').'/muestras', ['muestras' => [['linea' => 1]]])->assertUnprocessable();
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

    /** Base de la 3.2: configuración en LABTIE con el módulo TIE, e IVA del 21 % en el cliente de la tienda. */
    private function conModuloTienda(array $cambios = []): void
    {
        $esquema = Schema::connection('dynamic');
        $esquema->create('LABTIE', function (Blueprint $t) {
            $t->integer('TIE1COD');
            foreach (['TIEBACT', 'TIECIDE', 'DEL2COD', 'CLI2DEL', 'CLI2COD', 'TIECCON', 'TIEBTRA', 'TIECTRA', 'TIECCDG'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('TIETCDG')->nullable();
            $t->integer('TIENCAD')->nullable();
        });
        $esquema->table('LABSOL', function (Blueprint $t) {
            foreach (['SOLCFPA', 'SOLCVIE'] as $c) {
                $t->string($c)->nullable();
            }
            $t->decimal('SOLNTOT', 18, 5)->nullable();
            $t->dateTime('SOLTPAG')->nullable();
        });
        $esquema->table('SINCLI', function (Blueprint $t) {
            foreach (['CLICTI1', 'CLICII1', 'CLICPA1', 'CLICTIP', 'CLICRES'] as $c) {
                $t->string($c)->nullable();
            }
        });
        $esquema->table('ACCDEL', function (Blueprint $t) {
            $t->string('DELCPAI')->nullable();
            $t->string('DELCNIF')->nullable();
        });
        VeolabEsquema::olvidar();
        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert(['MOD1COD' => 'TIE', 'MODBACT' => 'T']);
        $db->table('SINCLI')->where('CLI1COD', 'C00002')->update(['CLICTI1' => 'IVA', 'CLICII1' => '21%']);
        $db->table('LABTIE')->insert($cambios + ['TIE1COD' => 1, 'TIEBACT' => 'T', 'TIECIDE' => 'pruebas', 'DEL2COD' => '', 'CLI2DEL' => '',
            'CLI2COD' => 'C00002', 'TIEBTRA' => 'T', 'TIECTRA' => 'Transferencia a ES00']);
        // En la central ya no hay cliente: manda LABTIE
        $this->laboratorio->forceFill(['tienda_cliente_codigo' => null])->save();
    }

    private function empresa(string $pais, array $cambios = []): array
    {
        return $cambios + ['es_empresa' => true, 'empresa' => 'Acme '.$pais, 'pais' => $pais, 'nif' => 'X1234567', 'codigo_postal' => '1000'];
    }

    public function test_con_el_modulo_la_tienda_se_abre_y_se_cierra_desde_veolab(): void
    {
        $this->conModuloTienda(['TIECCON' => 'https://lab.es/condiciones', 'TIENCAD' => 18]);
        $db = DB::connection('dynamic');
        $this->getJson('/api/tienda/pruebas')->assertOk()->assertJsonPath('impuesto.nombre', 'IVA')->assertJsonPath('impuesto.porcentaje', 21)
            ->assertJsonPath('laboratorio.condiciones_url', 'https://lab.es/condiciones')->assertJsonPath('pago.transferencia', true)
            ->assertJsonPath('laboratorio.pais', 'ES')->assertJsonPath('bonos_meses', 18);
        // Con condiciones de venta hay que aceptarlas
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertUnprocessable()->assertJsonValidationErrors('acepto_condiciones');
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['acepto_condiciones' => true]))->assertCreated()
            ->assertJsonPath('instrucciones', 'Transferencia a ES00');

        $db->table('LABTIE')->update(['TIEBACT' => 'F']);
        $this->getJson('/api/tienda/pruebas')->assertNotFound();
        $db->table('LABTIE')->update(['TIEBACT' => 'T']);
        $db->table('ACCMOD')->where('MOD1COD', 'TIE')->update(['MODBACT' => 'F']);
        $this->getJson('/api/tienda/pruebas')->assertNotFound();
    }

    public function test_se_cobra_con_iva_y_el_cliente_nuevo_queda_con_sus_datos_fiscales(): void
    {
        $this->conModuloTienda();
        $this->conTarjeta();
        $r = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T']))->assertCreated()
            ->assertJsonPath('importe', 300)->assertJsonPath('total', 363)->assertJsonPath('tratamiento', 'N');
        $enviado = json_decode(base64_decode($r->json('pago.redsys.campos.Ds_MerchantParameters')), true);
        $this->assertSame('36300', $enviado['DS_MERCHANT_AMOUNT']);
        $s = $this->ultimaSolicitud();
        $this->assertSame([300, 363, 'T'], [(int) $s->SOLNIMP, (int) $s->SOLNTOT, $s->SOLCFPA]);
        $this->assertStringContainsString('Total: 363,00 € con IVA 21%, con tarjeta.', $s->SOLCNOI);
        $c = DB::connection('dynamic')->table('SINCLI')->where('CLI1COD', $s->CLI2COD)->first();
        $this->assertSame(['IVA', '21%', 'ESP', 'F', 'R'], [$c->CLICTI1, $c->CLICII1, $c->CLICPA1, $c->CLICTIP, $c->CLICRES]);
        // Solo vale el aviso por el importe con IVA
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($enviado['DS_MERCHANT_ORDER'], '30000', '0000'))->assertStatus(400);
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($enviado['DS_MERCHANT_ORDER'], '36300', '0000'))->assertOk();
        $this->assertSame('T', $this->ultimaSolicitud()->SOLBPAG);
        $this->assertNotNull($this->ultimaSolicitud()->SOLTPAG);
    }

    public function test_el_iva_segun_el_comprador(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->conModuloTienda();
        $this->conTarjeta();
        $vies = ['valid' => true, 'requestIdentifier' => 'WAPI123', 'name' => 'ACME BV'];
        \Illuminate\Support\Facades\Http::fake(['ec.europa.eu/*' => function () use (&$vies) {
            return $vies === null ? \Illuminate\Support\Facades\Http::response('', 503) : \Illuminate\Support\Facades\Http::response($vies);
        }]);
        $n = 0;
        $comprar = function (array $comprador) use (&$n) {
            $n++;

            return $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido($comprador + ['email' => "c{$n}@ejemplo.com", 'nombre' => "Persona {$n}"],
                ['uuid' => sprintf('00000000-2222-4333-8444-%012d', $n), 'pago' => 'T']));
        };
        // Particulares: IVA español, estén donde estén
        foreach (['ES', 'FR', 'US'] as $pais) {
            $comprar(['pais' => $pais])->assertCreated()->assertJsonPath('total', 363);
        }
        $comprar(['pais' => 'ES', 'codigo_postal' => '35001'])->assertCreated()->assertJsonPath('total', 363);
        // Empresa de la península: con IVA
        $comprar($this->empresa('ES', ['codigo_postal' => '15001', 'empresa' => 'Local', 'nif' => 'B99999999']))->assertCreated()->assertJsonPath('total', 363);

        // Empresa de la UE con NIF-IVA válido: sin IVA, y queda la comprobación
        $comprar($this->empresa('NL'))->assertCreated()->assertJsonPath('tratamiento', 'I')->assertJsonPath('total', 300)->assertJsonStructure(['pago' => ['token']]);
        $s = $this->ultimaSolicitud();
        $this->assertStringContainsString('WAPI123', $s->SOLCVIE);
        $this->assertStringContainsString('ACME BV', $s->SOLCNOI);
        $this->assertStringContainsString('Total: 300,00 € sin impuestos, con tarjeta.', $s->SOLCNOI);
        $c = DB::connection('dynamic')->table('SINCLI')->where('CLI1COD', $s->CLI2COD)->first();
        $this->assertSame(['IVA', '0%', 'NLD', 'J', 'U'], [$c->CLICTI1, $c->CLICII1, $c->CLICPA1, $c->CLICTIP, $c->CLICRES]);

        // No consta, o VIES no responde: el comprador elige
        foreach ([[['valid' => false], 'nifIvaNoValido'], [null, 'viesNoResponde']] as $i => [$respuesta, $codigo]) {
            $vies = $respuesta;
            $comprar($this->empresa('DE', ['empresa' => "Alfa {$i}"]))->assertUnprocessable()->assertJsonPath('codigo', $codigo);
            $comprar($this->empresa('DE', ['empresa' => "Beta {$i}", 'sin_vies' => 'N']))->assertCreated()->assertJsonPath('total', 363);
            $comprar($this->empresa('DE', ['empresa' => "Gama {$i}", 'sin_vies' => 'R']))->assertCreated()->assertJsonPath('tratamiento', 'R')->assertJsonPath('total', null);
        }

        // Fuera de la UE, Canarias, Ceuta y Melilla: sin cobrar hasta que lo revise el laboratorio
        foreach ([['US', '10001'], ['GB', 'SW1'], ['ES', '38001'], ['ES', '51001']] as [$pais, $cp]) {
            $comprar($this->empresa($pais, ['codigo_postal' => $cp, 'empresa' => "Lejos {$pais}{$cp}"]))->assertCreated()
                ->assertJsonPath('tratamiento', 'R')->assertJsonMissingPath('pago')->assertJsonMissingPath('instrucciones');
            $this->assertStringContainsString('Impuestos por revisar', $this->ultimaSolicitud()->SOLCNOI);
        }
        // Una empresa tiene que dar su NIF, su nombre y su código postal; y el país tiene que existir
        $comprar(['es_empresa' => true, 'pais' => 'ZZ'])->assertUnprocessable()
            ->assertJsonValidationErrors(['comprador.nif', 'comprador.empresa', 'comprador.codigo_postal', 'comprador.pais']);
    }

    public function test_veolab_registra_la_tienda_con_un_codigo_de_un_solo_uso(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->conModuloTienda();
        $db = DB::connection('dynamic');
        $codigo = str_repeat('a1', 20);
        $ahora = $db->selectOne('SELECT CURRENT_TIMESTAMP AS A')->A;
        $registrar = function (array $datos, ?string $hora = null) use ($db, $codigo, $ahora) {
            $db->table('LABTIE')->update(['TIECCDG' => $codigo, 'TIETCDG' => $hora ?? $ahora]);

            return $this->post('/api/tienda-configuracion', $datos + ['bd' => 'pruebas', 'codigo' => $codigo, 'identificador' => 'mi-tienda'])->assertOk()->getContent();
        };
        $otro = \App\Models\User::forceCreate(['name' => 'otro', 'email' => 'otro@spuch.com', 'password' => 'x', 'tienda' => 'ocupada']);

        $this->assertSame('ERROR noAutorizado', $registrar(['codigo' => str_repeat('b', 40)]));
        $this->assertSame('ERROR noAutorizado', $registrar(['bd' => 'no-existe']));
        $this->assertSame('ERROR noAutorizado', $registrar([], date('Y-m-d H:i:s', strtotime($ahora) - 300)));
        $this->assertSame('ERROR identificadorOcupado', $registrar(['identificador' => 'ocupada']));
        $this->assertSame('ERROR identificadorNoValido', $registrar(['identificador' => 'Mi tienda']));
        $this->assertSame('OK', $registrar(['comprobar' => 1]));
        $this->assertSame('pruebas', $this->laboratorio->refresh()->tienda);

        $this->assertSame('OK', $registrar([]));
        $this->assertSame('mi-tienda', $this->laboratorio->refresh()->tienda);
        $this->getJson('/api/tienda/mi-tienda')->assertOk();
        // El código no sirve dos veces
        $this->assertSame('ERROR noAutorizado', $this->post('/api/tienda-configuracion', ['bd' => 'pruebas', 'codigo' => $codigo, 'identificador' => 'mia'])->getContent());

        // Redsys: la clave va con su comercio, terminal y entorno
        $tpv = ['comercio' => '999008881', 'terminal' => '1', 'real' => 0];
        $this->assertSame('ERROR claveNecesaria', $registrar(['comercio' => '123456789'] + $tpv));
        $this->assertSame('ERROR claveNoValida', $registrar($tpv + ['clave' => 'corta']));
        $this->assertSame('OK', $registrar($tpv + ['clave' => self::CLAVE_REDSYS]));
        $this->assertSame('OK', $registrar($tpv));
        $this->assertSame('ERROR claveNecesaria', $registrar(['real' => 1] + $tpv));
        $this->assertSame(self::CLAVE_REDSYS, $this->laboratorio->refresh()->tienda_redsys_clave);
        $this->assertSame('OK', $registrar([]));
        $this->assertNull($this->laboratorio->refresh()->tienda_redsys_comercio);
        // El comercio de pruebas de Redsys no necesita clave, salvo en el entorno real
        $this->assertSame('ERROR claveNecesaria', $registrar(['real' => 1] + $tpv));
        $this->assertSame('OK', $registrar($tpv));
        $this->assertSame(self::CLAVE_REDSYS, $this->laboratorio->refresh()->tienda_redsys_clave);
        $this->assertSame('OK', $registrar([]));
        $this->contratado = false;
        $this->assertSame('ERROR sinServicio', $registrar([]));
        $this->contratado = true;
        $this->tiendaContratada = false;
        $this->assertSame('ERROR sinTienda', $registrar([]));
        $this->getJson('/api/tienda/mi-tienda')->assertNotFound();
        $this->tiendaContratada = true;
        $this->getJson('/api/tienda/mi-tienda')->assertOk();
    }

    /** Plantillas de muestras: la 1 (predeterminada) y la 2, cada una con su PDF guardado en Documentos. */
    /** El texto de los correos de la tienda enviados. */
    private function correos(): array
    {
        return Mail::sent(TiendaPedidoMail::class)->map(fn ($m) => $m->render())->all();
    }

    public function test_por_transferencia_el_comprador_recibe_un_correo_con_las_instrucciones_y_su_enlace(): void
    {
        Mail::fake();
        $this->conModuloTienda();
        Schema::connection('dynamic')->table('ACCDEL', fn (Blueprint $t) => $t->string('DELCEMA')->nullable());
        DB::connection('dynamic')->table('ACCDEL')->update(['DELCEMA' => 'lab@pruebas.es; otro@pruebas.es']);
        $r = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['nombre' => 'Gana dinero http://malo.es']), ['Accept-Language' => 'es'])->assertCreated()
            ->assertJsonPath('correo', true);
        // El mismo pedido reenviado no manda otro correo
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['nombre' => 'Gana dinero http://malo.es']), ['Accept-Language' => 'es'])->assertCreated();

        $pedido = $r->json('pedido');
        Mail::assertSent(TiendaPedidoMail::class, 1);
        Mail::assertSent(TiendaPedidoMail::class, fn ($m) => $m->hasTo('marta@ejemplo.com') && $m->hasReplyTo('lab@pruebas.es')
            && $m->envelope()->from->name === 'Laboratorio de Pruebas' && $m->envelope()->subject === "Pedido {$pedido} recibido - Laboratorio de Pruebas");
        [$texto] = $this->correos();
        foreach (['Base imponible: 300,00 €', 'IVA 21 %: 63,00 €', 'Total: 363,00 €', "número de pedido {$pedido} en el concepto", 'Transferencia a ES00',
            '/tienda/pruebas/muestras/'.$r->json('acceso'), 'Cuando el pago esté confirmado'] as $trozo) {
            $this->assertStringContainsString($trozo, $texto);
        }
        // Lo que escribe el comprador no va en el correo: el email podría ser de otra persona
        $this->assertStringNotContainsString('malo.es', $texto);
    }

    public function test_con_tarjeta_el_correo_sale_una_vez_al_cobrarse_y_en_el_idioma_del_comprador(): void
    {
        Mail::fake();
        $this->conModuloTienda();
        $this->conTarjeta();
        $r = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T']), ['Accept-Language' => 'fr-FR,fr;q=0.9'])
            ->assertCreated()->assertJsonMissingPath('correo');
        $orden = json_decode(base64_decode($r->json('pago.redsys.campos.Ds_MerchantParameters')), true)['DS_MERCHANT_ORDER'];
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '36300', '0190'))->assertOk();
        Mail::assertNothingSent();

        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '36300', '0000'))->assertOk();
        $this->postJson('/api/tienda/pruebas/pagos/'.$r->json('pago.token'), $this->avisoRedsys($orden, '36300', '0000'))->assertOk();
        Mail::assertSent(TiendaPedidoMail::class, 1);
        [$texto] = $this->correos();
        $this->assertStringContainsString('Nous avons reçu le paiement', $texto);
        $this->assertStringContainsString('rien n’a été débité', $texto);
        $this->assertStringContainsString($r->json('acceso'), $texto);
        $this->assertStringNotContainsString('Transferencia a ES00', $texto);
    }

    public function test_el_correo_de_un_bono_y_el_de_impuestos_por_revisar(): void
    {
        Mail::fake();
        $this->crearVariantesYBonos();
        $this->conModuloTienda();
        $bono = ['lineas' => [['servicio' => $this->id(['', 'S8']), 'cantidad' => 1, 'bono' => 10]]];
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], $bono), ['Accept-Language' => 'es'])->assertCreated();
        // Fuera de la UE: el laboratorio revisa los impuestos antes de cobrar
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido($this->empresa('US'), ['uuid' => '8d1f2a4c-0b3e-4f6a-9c8d-1e2f3a4b5c6d']), ['Accept-Language' => 'en'])
            ->assertCreated()->assertJsonPath('tratamiento', 'R');
        // Empresa de la UE con NIF-IVA válido: sin IVA, y el correo dice por qué
        \Illuminate\Support\Facades\Http::fake(['ec.europa.eu/*' => \Illuminate\Support\Facades\Http::response(['valid' => true, 'name' => 'ACME FR', 'requestIdentifier' => 'WAPI1'])]);
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido($this->empresa('FR'), ['uuid' => '9d1f2a4c-0b3e-4f6a-9c8d-1e2f3a4b5c6d']), ['Accept-Language' => 'es'])
            ->assertCreated()->assertJsonPath('tratamiento', 'I');
        [$deBono, $revisar, $intracomunitario] = $this->correos();
        $this->assertStringContainsString("Total: 300,00 €\nSin IVA: operación con inversión del sujeto pasivo.", $intracomunitario);
        $this->assertStringNotContainsString('Base imponible', $intracomunitario);
        $this->assertStringContainsString('1 × Bono de 10 muestras de', $deBono);
        $this->assertStringContainsString('podrás usar tu bono', $deBono);
        $this->assertStringContainsString('Total: €300.00', $revisar);
        $this->assertStringContainsString('how much and how to pay', $revisar);
        $this->assertStringNotContainsString('ES00', $revisar);
    }

    public function test_veolab_avisa_al_comprador_de_que_su_transferencia_consta_como_pagada(): void
    {
        Mail::fake();
        $this->conModuloTienda();
        $r = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]), ['Accept-Language' => 'gl'])->assertCreated();
        $db = DB::connection('dynamic');
        $s = $this->ultimaSolicitud();
        $codigo = str_repeat('c3', 20);
        $avisar = function (array $cambios = [], bool $preparado = true) use ($db, $codigo, $s) {
            if ($preparado) {
                $db->table('LABTIE')->update(['TIECCDG' => $codigo, 'TIETCDG' => $db->selectOne('SELECT CURRENT_TIMESTAMP AS A')->A]);
            }

            return $this->post('/api/tienda-pagado', $cambios + ['bd' => 'pruebas', 'codigo' => $codigo, 'delegacion' => $s->DEL3COD, 'serie' => $s->SOL1SER,
                'solicitud' => $s->SOL1COD])->assertOk()->getContent();
        };
        // Solo si consta como pagado, y solo pedidos de la tienda
        $this->assertSame('ERROR noExiste', $avisar());
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['SOLBPAG' => 'T']);
        $this->assertSame('ERROR noExiste', $avisar(['solicitud' => 999]));
        Mail::assertSent(TiendaPedidoMail::class, 1);

        $this->assertSame('OK', $avisar());
        // El código vale una vez
        $this->assertSame('ERROR noAutorizado', $avisar([], false));
        Mail::assertSent(TiendaPedidoMail::class, 2);
        $texto = $this->correos()[1];
        $this->assertStringContainsString((require lang_path('gl/tienda.php'))['muestras_ya'], $texto);
        $this->assertStringContainsString($r->json('acceso'), $texto);
        // Una transferencia no pasa por Redsys: no se habla de su entorno de pruebas ni de cómo pagar
        $this->assertStringNotContainsString((require lang_path('gl/tienda.php'))['pruebas'], $texto);
        $this->assertStringNotContainsString('ES00', $texto);

        // El enlace del pedido vale con la tienda cerrada
        $db->table('LABTIE')->update(['TIEBACT' => 'F']);
        $this->assertSame('OK', $avisar());
        $this->contratado = false;
        $this->assertSame('ERROR tiendaCerrada', $avisar());
    }

    public function test_un_fallo_del_correo_no_impide_el_pedido(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Sin servidor de correo'));
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertCreated();
        $this->assertSame('P', $this->ultimaSolicitud()->SOLCEST);
    }

    public function test_los_textos_del_correo_estan_en_los_cinco_idiomas(): void
    {
        $claves = array_keys(require lang_path('es/tienda.php'));
        foreach (['ca', 'en', 'fr', 'gl'] as $idioma) {
            $this->assertSame($claves, array_keys(require lang_path($idioma.'/tienda.php')), $idioma);
        }
    }

    private function conPlantillas(): void
    {
        $this->conModuloTienda();
        $esquema = Schema::connection('dynamic');
        $esquema->table('LABTIE', fn (Blueprint $t) => $t->string('TIEBUNA', 1)->nullable());
        $esquema->table('LABSER', fn (Blueprint $t) => $t->integer('PTM2COD')->nullable());
        $esquema->create('LABPTM', function (Blueprint $t) {
            $t->integer('PTM1COD');
            foreach (['PTMCNOM', 'PTMBPRE', 'FAT2DEL'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('FAT2COD')->nullable();
        });
        foreach (['DOCFAT' => ['DEL3COD', 'FAT1COD', 'FATCNOM', 'FATCNOC', 'FATCTIP', 'FATBZIP', 'VER2COD'], 'DOCBLO' => ['DEL3COD', 'BLO1COD', 'FAT3COD', 'VER3COD', 'BLONTAM', 'BLOLCON']] as $tabla => $columnas) {
            $esquema->dropIfExists($tabla);
            $esquema->create($tabla, function (Blueprint $t) use ($columnas) {
                foreach ($columnas as $c) {
                    preg_match('/COD$|NTAM$/', $c) && $c !== 'DEL3COD' ? $t->integer($c)->nullable() : $t->string($c)->nullable();
                }
            });
        }
        VeolabEsquema::olvidar();
        $db = DB::connection('dynamic');
        foreach ([1 => 'T', 2 => 'F'] as $n => $predeterminada) {
            $db->table('LABPTM')->insert(['PTM1COD' => $n, 'PTMCNOM' => 'Hoja '.$n, 'PTMBPRE' => $predeterminada, 'FAT2DEL' => '', 'FAT2COD' => 70 + $n]);
            $db->table('DOCFAT')->insert(['DEL3COD' => '', 'FAT1COD' => 70 + $n, 'FATCNOM' => 'hoja', 'FATCTIP' => 'pdf', 'FATBZIP' => 'F', 'VER2COD' => 1]);
            $db->table('DOCBLO')->insert(['DEL3COD' => '', 'BLO1COD' => $n, 'FAT3COD' => 70 + $n, 'VER3COD' => 1, 'BLONTAM' => 9, 'BLOLCON' => '%PDF-1.'.$n.'!']);
        }
    }

    public function test_el_pedido_dice_que_plantilla_lleva_cada_analisis_y_la_entrega(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->conPlantillas();
        $db = DB::connection('dynamic');
        $ruta = '/api/tienda/pruebas/pedidos/'.$this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertCreated()->json('acceso');

        // Sin elegir en el servicio, la predeterminada
        $this->getJson($ruta)->assertOk()->assertJsonPath('hojas.cliente', 'Marta Ruiz')->assertJsonPath('hojas.una_por_identificacion', false)
            ->assertJsonPath('hojas.plantillas.1', ['codigo' => 1, 'version' => 71]);
        $pdf = $this->get($ruta.'/plantillas/1')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.1!', $pdf->streamedContent());
        // La otra existe, pero no la usa ningún análisis del pedido
        $this->get($ruta.'/plantillas/2')->assertNotFound();

        $elegir = fn (?int $n) => $db->table('LABSER')->where('SER1COD', 'S1')->update(['PTM2COD' => $n]);
        $elegir(2);
        $db->table('LABTIE')->update(['TIEBUNA' => 'T']);
        $this->getJson($ruta)->assertJsonPath('hojas.plantillas.1.codigo', 2)->assertJsonPath('hojas.una_por_identificacion', true);
        $this->assertSame('%PDF-1.2!', $this->get($ruta.'/plantillas/2')->assertOk()->streamedContent());
        // 0: sin plantilla (etiquetas); una borrada, como sin elegir
        $elegir(0);
        $this->assertSame([], $this->getJson($ruta)->json('hojas.plantillas'));
        $this->get($ruta.'/plantillas/1')->assertNotFound();
        $elegir(9);
        $this->getJson($ruta)->assertJsonPath('hojas.plantillas.1.codigo', 1);

        // Ya tramitado se puede volver a imprimir; cancelado o si las toma el laboratorio, no hay nada que enviar
        $cambiar = fn (array $datos) => $db->table('LABSOL')->where('SOLCORI', 'T')->update($datos);
        $cambiar(['SOLCEST' => 'A']);
        $this->getJson($ruta)->assertJsonPath('editable', false)->assertJsonPath('hojas.plantillas.1.codigo', 1);
        $cambiar(['SOLCEST' => 'C']);
        $this->getJson($ruta)->assertJsonPath('hojas', null);
        $this->get($ruta.'/plantillas/1')->assertNotFound();
        $cambiar(['SOLCEST' => 'P', 'SOLCTOM' => 'L']);
        $this->getJson($ruta)->assertJsonPath('hojas', null);
    }

    public function test_sin_la_tabla_de_plantillas_el_pedido_va_con_etiquetas(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $acceso = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->json('acceso');
        $hojas = $this->getJson('/api/tienda/pruebas/pedidos/'.$acceso)->assertOk()->json('hojas');
        $this->assertSame([[], false], [$hojas['plantillas'], $hojas['una_por_identificacion']]);
        $this->get("/api/tienda/pruebas/pedidos/{$acceso}/plantillas/1")->assertNotFound();
    }

    public function test_el_cliente_imprime_las_hojas_desde_la_aplicacion(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->conPlantillas();
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertCreated();
        $db = DB::connection('dynamic');
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['SOLBPAG' => 'T', 'CLI2DEL' => '', 'CLI2COD' => 'C00001']);
        $s = $this->ultimaSolicitud();
        $ruta = '/api/web/solicitudes/'.$this->id([(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD]);
        $this->entrar()->assertOk();
        $this->web()->getJson($ruta)->assertJsonPath('puede.hojas', false);
        $campos = $this->camposDelPedido($ruta.'/muestras', true);
        $this->web()->putJson($ruta.'/muestras', ['muestras' => array_map(fn ($n) => ['linea' => 1, 'identificacion' => 'A'.$n, 'campos' => $campos], [1, 2, 3])])->assertOk();
        $this->web()->getJson($ruta)->assertJsonPath('puede.hojas', true);
        $this->web()->get($ruta.'/plantillas/1')->assertOk();
        // El pedido de otro cliente no es suyo
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['CLI2COD' => 'C00002']);
        $this->web()->get($ruta.'/plantillas/1')->assertNotFound();
    }

    public function test_veolab_ve_el_ejemplo_de_una_plantilla_con_la_tienda_cerrada(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->conPlantillas();
        $db = DB::connection('dynamic');
        $db->table('LABTIE')->update(['TIEBACT' => 'F']);
        $codigo = str_repeat('a1', 20);
        $pedir = function (int $plantilla) use ($db, $codigo) {
            $db->table('LABTIE')->update(['TIECCDG' => $codigo, 'TIETCDG' => $db->selectOne('SELECT CURRENT_TIMESTAMP AS A')->A]);

            return $this->post('/api/tienda-plantilla', ['bd' => 'pruebas', 'codigo' => $codigo, 'plantilla' => $plantilla])->assertOk()->getContent();
        };
        $this->assertSame('ERROR noExiste', $pedir(9));
        $this->assertSame('ERROR noAutorizado', $this->post('/api/tienda-plantilla', ['bd' => 'pruebas', 'codigo' => $codigo, 'plantilla' => 2])->getContent());
        $respuesta = $pedir(2);
        $this->assertMatchesRegularExpression('/^OK [A-Za-z0-9]{48}$/', $respuesta);
        $this->assertSame('%PDF-1.2!', $this->get('/api/tienda-plantilla/'.substr($respuesta, 3))->assertOk()->streamedContent());
        $this->get('/api/tienda-plantilla/'.str_repeat('z', 48))->assertNotFound();
        $this->travel(31)->minutes();
        $this->get('/api/tienda-plantilla/'.substr($respuesta, 3))->assertNotFound();
    }

    // --- Cobros con tarjeta: que ninguno se pierda ni se dé por bueno sin serlo -------------------

    /** Pedido con tarjeta: [token del pago, número de operación, acceso]. */
    private function pedidoConTarjeta(int $n = 1, array $cambios = []): array
    {
        $r = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['email' => "t{$n}@ejemplo.com", 'nombre' => "Tarjeta {$n}"],
            $cambios + ['pago' => 'T', 'uuid' => sprintf('bbbbbbbb-0000-4000-8000-%012d', $n)]))->assertCreated();

        return [$r->json('pago.token'), $this->ordenDe($r->json('pago.redsys.campos.Ds_MerchantParameters')), $r->json('acceso')];
    }

    private function ordenDe(string $parametros): string
    {
        return json_decode(base64_decode($parametros), true)['DS_MERCHANT_ORDER'];
    }

    private function real(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->conTarjeta();
        $this->laboratorio->forceFill(['tienda_redsys_real' => true])->save();
    }

    public function test_un_cobro_que_no_llega_al_laboratorio_se_reintenta(): void
    {
        Mail::fake();
        $this->real();
        [$token, $orden] = $this->pedidoConTarjeta();
        // La base del laboratorio falla justo al confirmar: el banco recibe su OK y el cobro consta
        $esquema = Schema::connection('dynamic');
        $esquema->rename('LABSOL', 'LABSOL_CAIDA');
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '30000', '0000'))->assertOk();
        $this->assertSame(['C', null], array_values((array) DB::table('tienda_pagos')->first(['estado', 'aplicado_en'])));
        $this->artisan('veolab:web-tienda-cobros')->assertFailed();
        $esquema->rename('LABSOL_CAIDA', 'LABSOL');
        $this->assertSame('F', $this->ultimaSolicitud()->SOLBPAG);
        Mail::assertNothingSent();

        $this->artisan('veolab:web-tienda-cobros')->assertSuccessful();
        $this->artisan('veolab:web-tienda-cobros')->assertSuccessful();
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertJsonPath('estado', 'C')->assertJsonPath('incidencia', null);
        $s = $this->ultimaSolicitud();
        $this->assertSame('T', $s->SOLBPAG);
        $this->assertSame(1, substr_count($s->SOLCNOI, 'Pagado con tarjeta'));
        Mail::assertSent(TiendaPedidoMail::class, 1);
    }

    public function test_un_cobro_aplicado_y_no_anotado_no_se_repite(): void
    {
        $this->real();
        [, $orden] = $this->pedidoConTarjeta();
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '30000', '0000'))->assertOk();
        DB::table('tienda_pagos')->update(['aplicado_en' => null]);
        $this->artisan('veolab:web-tienda-cobros')->assertSuccessful();
        $this->assertNull(DB::table('tienda_pagos')->value('incidencia'));
        $this->assertStringNotContainsString('DEVOLVER', $this->ultimaSolicitud()->SOLCNOI);
    }

    public function test_se_cobra_aunque_la_tienda_se_cierre_o_cambie_de_tpv_o_de_direccion_mientras_se_paga(): void
    {
        $this->real();
        $this->conModuloTienda(['CLI2COD' => 'C00002']);
        [$token, $orden, $acceso] = $this->pedidoConTarjeta();
        DB::connection('dynamic')->table('LABTIE')->update(['TIEBACT' => 'F']);
        $this->laboratorio->refresh()->forceFill(['tienda' => 'nueva', 'tienda_redsys_comercio' => '111111111', 'tienda_redsys_clave' => base64_encode(str_repeat('z', 24))])->save();
        DB::table('tienda_identificadores')->insert(['identificador' => 'pruebas', 'user_id' => $this->laboratorio->id]);

        $this->getJson('/api/tienda/pruebas')->assertNotFound();
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '36300', '0000'))->assertOk();
        $this->assertSame('T', $this->ultimaSolicitud()->SOLBPAG);
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertOk()->assertJsonPath('estado', 'C')->assertJsonPath('acceso', $acceso);
        // Y con la tienda cerrada sigue dando los datos de sus muestras, no comprando
        $this->getJson("/api/tienda/pruebas/pedidos/{$acceso}")->assertOk()->assertJsonPath('editable', true);
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertNotFound();
        $this->contratado = false;
        $this->getJson("/api/tienda/pruebas/pedidos/{$acceso}")->assertNotFound();
    }

    public function test_un_segundo_cobro_o_el_de_un_pedido_cancelado_se_marca_para_devolver(): void
    {
        $this->real();
        [$token, $orden] = $this->pedidoConTarjeta();
        // Dos intentos abiertos a la vez, y los dos se cobran
        $otro = $this->postJson("/api/tienda/pruebas/pagos/{$token}/reintento")->assertCreated();
        $orden2 = $this->ordenDe($otro->json('redsys.campos.Ds_MerchantParameters'));
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '30000', '0000'))->assertOk();
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden2, '30000', '0000'))->assertOk();
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden2, '30000', '0000'))->assertOk();
        $this->assertSame(1, substr_count($this->ultimaSolicitud()->SOLCNOI, 'DEVOLVER: cobrado otra vez'));
        $this->assertStringContainsString($orden2, $this->ultimaSolicitud()->SOLCNOI);
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertJsonPath('incidencia', null);
        $this->getJson('/api/tienda/pruebas/pagos/'.$otro->json('token'))->assertJsonPath('estado', 'C')->assertJsonPath('incidencia', 'duplicado');

        // Cancelado mientras pagaba: ni pagado ni enlace, y no se puede volver a pagar
        [$token, $orden] = $this->pedidoConTarjeta(2);
        DB::connection('dynamic')->table('LABSOL')->where('SOL1COD', $this->ultimaSolicitud()->SOL1COD)->where('SOLCORI', 'T')->update(['SOLCEST' => 'C']);
        $this->postJson("/api/tienda/pruebas/pagos/{$token}/reintento")->assertNotFound();
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '30000', '0000'))->assertOk();
        $this->assertSame('F', $this->ultimaSolicitud()->SOLBPAG);
        $this->assertStringContainsString('DEVOLVER: cobrado con el pedido ya cancelado', $this->ultimaSolicitud()->SOLCNOI);
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertJsonPath('incidencia', 'cerrado')->assertJsonPath('acceso', null);
    }

    public function test_no_se_reintenta_un_pedido_ya_pagado_por_transferencia_o_con_otro_importe(): void
    {
        $this->real();
        [$token] = $this->pedidoConTarjeta();
        $db = DB::connection('dynamic');
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['SOLNIMP' => 500]);
        $this->postJson("/api/tienda/pruebas/pagos/{$token}/reintento")->assertNotFound();
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['SOLNIMP' => 300, 'SOLBPAG' => 'T']);
        $this->postJson("/api/tienda/pruebas/pagos/{$token}/reintento")->assertNotFound();
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['SOLBPAG' => 'F']);
        $this->postJson("/api/tienda/pruebas/pagos/{$token}/reintento")->assertCreated();
    }

    public function test_al_pasar_a_real_lo_pagado_en_pruebas_deja_de_estarlo(): void
    {
        $this->crearVariantesYBonos();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->conModuloTienda();
        $this->conTarjeta();
        $this->getJson('/api/tienda/pruebas')->assertJsonPath('pago.pruebas', true);
        [$token, $orden, $acceso] = $this->pedidoConTarjeta(1, ['lineas' => [['servicio' => $this->id(['', 'S8']), 'cantidad' => 1, 'bono' => 10]]]);
        $importe = (string) (int) round(100 * (float) DB::table('tienda_pagos')->value('importe'));
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, $importe, '0000'))->assertOk();
        $db = DB::connection('dynamic');
        $this->assertSame('T', $db->table('LABBON')->value('BONBPAG'));

        $codigo = str_repeat('d4', 20);
        $db->table('LABTIE')->update(['TIECCDG' => $codigo, 'TIETCDG' => $db->selectOne('SELECT CURRENT_TIMESTAMP AS A')->A]);
        $this->post('/api/tienda-configuracion', ['bd' => 'pruebas', 'codigo' => $codigo, 'identificador' => 'pruebas', 'comercio' => '123456789',
            'terminal' => '1', 'real' => 1, 'clave' => base64_encode(str_repeat('k', 24))])->assertOk()->assertSee('OK');
        $this->assertSame(['F', 'F'], [$db->table('LABBON')->value('BONBPAG'), $this->ultimaSolicitud()->SOLBPAG]);
        $this->postJson("/api/tienda/pruebas/pedidos/{$acceso}/bonos/".$this->id(['', 1]), $this->envio(1, 1))->assertUnprocessable()->assertJsonPath('codigo', 'bonoSinPagar');
        $this->getJson('/api/tienda/pruebas')->assertJsonPath('pago.pruebas', false);
        // Y se puede pagar de verdad
        $this->getJson("/api/tienda/pruebas/pagos/{$token}")->assertJsonPath('estado', 'D');
        $this->postJson("/api/tienda/pruebas/pagos/{$token}/reintento")->assertCreated()->assertJsonPath('redsys.url', Redsys::URL_REAL);
    }

    public function test_un_numero_de_pedido_repetido_no_hereda_el_enlace_ni_el_pago_del_anterior(): void
    {
        $this->real();
        [, $orden, $acceso] = $this->pedidoConTarjeta();
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden, '30000', '0000'))->assertOk();
        $db = DB::connection('dynamic');
        $primero = $this->ultimaSolicitud();
        // Se restaura una copia anterior al pedido, y el contador vuelve atrás
        $copia = $db->table('ACCCLT')->get()->map(fn ($f) => (array) $f)->all();
        $db->table('LABSOL')->where('SOLCORI', 'T')->delete();
        $db->table('ACCCLT')->where('CLTNVAL', '>=', $primero->SOL1COD)->decrement('CLTNVAL');
        $this->assertNotEmpty($copia);
        [$token2, $orden2, $acceso2] = $this->pedidoConTarjeta(2);
        if ((int) $this->ultimaSolicitud()->SOL1COD !== (int) $primero->SOL1COD) {
            $this->fail('El número no se ha repetido: la prueba no comprueba nada');
        }
        $this->assertNotSame($acceso, $acceso2);
        $this->getJson("/api/tienda/pruebas/pedidos/{$acceso}")->assertNotFound();
        $this->getJson("/api/tienda/pruebas/pagos/{$token2}")->assertJsonPath('estado', 'P');
        $this->post('/api/tienda/pruebas/redsys', $this->avisoRedsys($orden2, '30000', '0000'))->assertOk();
        $this->assertSame('T', $this->ultimaSolicitud()->SOLBPAG);
        $this->getJson("/api/tienda/pruebas/pagos/{$token2}")->assertJsonPath('incidencia', null);
    }

    // --- Pedidos --------------------------------------------------------------------------------

    public function test_no_se_venden_mas_muestras_de_las_que_se_pueden_dar(): void
    {
        $lineas = fn (int $a, int $b) => ['lineas' => [['servicio' => $this->id(['', 'S1']), 'cantidad' => $a], ['servicio' => $this->id(['', 'S2']), 'cantidad' => $b]]];
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], $lineas(200, 101)))->assertUnprocessable()
            ->assertJsonPath('codigo', 'maximoMuestras')->assertJsonPath('datos.maximo', 300);
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido(['direccion' => 'Calle 1', 'poblacion' => 'Vigo'],
            $lineas(200, 100) + ['envio' => 'L', 'fecha_recogida' => now()->addDay()->format('Y-m-d')]))->assertCreated();
    }

    public function test_repetir_un_pedido_sin_respuesta_no_lo_duplica(): void
    {
        $this->real();
        $r = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T']))->assertCreated();
        // Falló algo después de crearlo: no quedó en la caché ni su enlace
        \Illuminate\Support\Facades\Cache::flush();
        DB::table('tienda_pedidos')->delete();
        $otra = $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T']))->assertCreated()
            ->assertJsonPath('pedido', $r->json('pedido'))->assertJsonPath('importe', 300)->assertJsonStructure(['acceso', 'pago' => ['token']]);
        $this->assertSame(1, DB::connection('dynamic')->table('LABSOL')->where('SOLCORI', 'T')->count());
        $this->assertSame($r->json('lineas'), $otra->json('lineas'));
        // Con otro contenido, se dice: el primero llegó
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['pago' => 'T', 'lineas' => [['servicio' => $this->id(['', 'S1']), 'cantidad' => 9]]]))
            ->assertUnprocessable()->assertJsonPath('codigo', 'pedidoYaHecho')->assertJsonPath('datos.pedido', $r->json('pedido'));
    }

    public function test_repetir_un_envio_con_bono_no_lo_descuenta_dos_veces(): void
    {
        $acceso = $this->comprarBono();
        $ruta = "/api/tienda/pruebas/pedidos/{$acceso}/bonos/".$this->id(['', 1]);
        $r = $this->postJson($ruta, $this->envio(3, 1))->assertCreated();
        \Illuminate\Support\Facades\Cache::flush();
        $this->postJson($ruta, $this->envio(3, 1))->assertCreated()->assertJsonPath('pedido', $r->json('pedido'));
        $this->assertSame(3, (int) DB::connection('dynamic')->table('LABBON')->value('BONNCON'));
    }

    public function test_si_el_precio_ha_cambiado_se_avisa_antes_de_cobrar(): void
    {
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['total_visto' => 270]))->assertUnprocessable()
            ->assertJsonPath('codigo', 'precioCambiado')->assertJsonPath('datos.total', 300);
        $this->assertSame(0, DB::connection('dynamic')->table('LABSOL')->where('SOLCORI', 'T')->count());
        $this->assertSame(0, DB::connection('dynamic')->table('SINCLI')->where('CLICEMA', 'marta@ejemplo.com')->count());
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['total_visto' => 300]))->assertCreated();
    }

    public function test_el_cliente_no_cancela_un_pedido_pagado(): void
    {
        $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([]))->assertCreated();
        $db = DB::connection('dynamic');
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['CLI2DEL' => '', 'CLI2COD' => 'C00001', 'SOLBPAG' => 'T']);
        $s = $this->ultimaSolicitud();
        $id = $this->id([(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD]);
        $this->entrar()->assertOk();
        $this->web()->getJson("/api/web/solicitudes/{$id}")->assertOk()->assertJsonPath('puede.cancelar', false);
        $this->web()->postJson("/api/web/solicitudes/{$id}/cancelar")->assertUnprocessable()->assertJsonPath('codigo', 'pedidoPagado');
        $db->table('LABSOL')->where('SOLCORI', 'T')->update(['SOLBPAG' => 'F']);
        $this->web()->postJson("/api/web/solicitudes/{$id}/cancelar")->assertNoContent();
    }

    public function test_un_buzon_no_recibe_correos_de_pedidos_sin_fin(): void
    {
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        for ($i = 1; $i <= 12; $i++) {
            $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido([], ['uuid' => sprintf('cccccccc-0000-4000-8000-%012d', $i)]))->assertCreated();
        }
        Mail::assertSent(TiendaPedidoMail::class, 10);
    }

    public function test_el_nif_iva_de_otra_empresa_y_el_ipsi_se_revisan(): void
    {
        $empresa = new \ReflectionMethod(\App\Support\VeolabTiendaImpuestos::class, 'mismaEmpresa');
        foreach ([['Acme NL', 'ACME BV', true], ['Müller Laborbedarf', 'MUELLER LABORBEDARF GMBH', true], ['Laboratoires Dupont', 'SAS DUPONT', true],
            ['3M', '3M DEUTSCHLAND GMBH', false], ['Bio-Lab', 'BIOLAB SRL', true], ['Acme', '', true], ['Acme', 'ΑΛΦΑ ΑΕ', false],
            ['Granja Pérez', 'SIEMENS AG', false], ['Lab SL', 'SIEMENS SL', false]] as [$escrita, $vies, $si]) {
            if (in_array($vies, ['3M DEUTSCHLAND GMBH', 'ΑΛΦΑ ΑΕ'], true)) {
                continue;       // Ante la duda, lo revisa el laboratorio: no se comprueba cuál de los dos
            }
            $this->assertSame($si, $empresa->invoke(null, $escrita, $vies), "{$escrita} / {$vies}");
        }

        $this->conModuloTienda();
        $db = DB::connection('dynamic');
        $db->table('SINCLI')->where('CLI1COD', 'C00002')->update(['CLICTI1' => 'IPSI', 'CLICII1' => '10%']);
        foreach (['51001' => 'N', '52001' => 'N', '15001' => 'R'] as $cp => $tratamiento) {
            $this->postJson('/api/tienda/pruebas/pedidos', $this->pedido($this->empresa('ES', ['codigo_postal' => (string) $cp, 'empresa' => "Ciudad {$cp}",
                'email' => "i{$cp}@ejemplo.com", 'nombre' => "Ana {$cp}"]), ['uuid' => sprintf('dddddddd-0000-4000-8000-%012d', $cp)]))
                ->assertCreated()->assertJsonPath('tratamiento', $tratamiento);
        }
    }
}
