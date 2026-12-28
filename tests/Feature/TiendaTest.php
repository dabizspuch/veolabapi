<?php

namespace Tests\Feature;

use App\Support\Redsys;
use App\Support\VeolabEsquema;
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
        $this->assertSame('ERROR claveNecesaria', $registrar($tpv));
        $this->assertSame('ERROR claveNoValida', $registrar($tpv + ['clave' => 'corta']));
        $this->assertSame('OK', $registrar($tpv + ['clave' => self::CLAVE_REDSYS]));
        $this->assertSame('OK', $registrar($tpv));
        $this->assertSame('ERROR claveNecesaria', $registrar(['real' => 1] + $tpv));
        $this->assertSame(self::CLAVE_REDSYS, $this->laboratorio->refresh()->tienda_redsys_clave);
        $this->assertSame('OK', $registrar([]));
        $this->assertNull($this->laboratorio->refresh()->tienda_redsys_comercio);
        $this->contratado = false;
        $this->assertSame('ERROR sinServicio', $registrar([]));
        $this->contratado = true;
        $this->tiendaContratada = false;
        $this->assertSame('ERROR sinTienda', $registrar([]));
        $this->getJson('/api/tienda/mi-tienda')->assertNotFound();
        $this->tiendaContratada = true;
        $this->getJson('/api/tienda/mi-tienda')->assertOk();
    }
}
