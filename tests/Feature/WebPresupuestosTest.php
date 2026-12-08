<?php

namespace Tests\Feature;

use App\Support\VeolabAudit;
use App\Support\VeolabVersion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Presupuestos de Veolab Web (/api/web/presupuestos). Hoy es el 8-12-2026.
 *
 * Cliente C00001 «Aguas del Norte» (cliente1): 1 enviado y válido hasta el 31-12 (por servicio, con
 * tres grupos y PDF), 2 aceptado, 3 enviado que venció el 1-11, 4 rechazado, 5 validado, 6 pendiente
 * (borrador) y 7 archivado. El 8 es de C00002 «Bodegas Sur».
 */
class WebPresupuestosTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->prepararLaboratorioWeb();
        $this->crearTablasPresupuestos();
        $this->entrar()->assertOk();
    }

    protected function tearDown(): void
    {
        VeolabVersion::forget();
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function crearTablasPresupuestos(): void
    {
        $tablas = [
            'FACPRE' => [
                's' => ['DEL3COD', 'PRE1SER', 'PRECDES', 'PRECADI', 'PRECORC', 'PRECSOL', 'PRECOBS', 'PRECLUG', 'PRECHOR', 'PRECREC',
                    'PRECFAC', 'PRECNOT', 'PRECEST', 'PREBARC', 'PRECTID', 'PRECDTO', 'PRECTI1', 'PRECII1', 'PRECTI2', 'PRECII2',
                    'CLI2DEL', 'CLI2COD', 'EMP2DEL'],
                'i' => ['PRE1COD', 'EMP2COD'], 'd' => ['PREDFEC', 'PREDVEN', 'PREDENT', 'PREDACE', 'PREDSEG'],
                'f' => ['PRENSUB', 'PRENBAS', 'PRENVI1', 'PRENVI2', 'PRENSUP', 'PRENTOT'],
            ],
            'FACLIP' => [
                's' => ['PRE3DEL', 'PRE3SER', 'LIPCREF', 'LIPCDES', 'LIPCDTO', 'LIPCTIP', 'LIPBVER', 'LIPBDES', 'LIPBAGR'],
                'i' => ['PRE3COD', 'LIP1COD', 'ESC2COD'], 'f' => ['LIPNCAN', 'LIPNPRE', 'LIPNTOT'],
            ],
            'SINCLI' => ['s' => ['DEL3COD', 'CLI1COD', 'CLICNOM', 'CLI2DEL', 'CLI2COD'], 'i' => []],
            'ACCPER' => ['s' => ['DEL3COD', 'PERBPRE'], 'i' => ['PER1COD']],
            'GRHEMP' => ['s' => ['DEL3COD', 'EMPCNOM'], 'i' => ['EMP1COD']],
            'GRHCLI' => ['s' => ['EMP3DEL', 'CLI3DEL', 'CLI3COD'], 'i' => ['EMP3COD']],
            'LABSOL' => ['s' => ['DEL3COD', 'SOL1SER', 'CLI2DEL', 'CLI2COD', 'PRE2DEL', 'PRE2SER'], 'i' => ['SOL1COD', 'PRE2COD']],
            'DOCFAT' => [
                's' => ['DEL3COD', 'FATCNOM', 'FATCNOC', 'FATCTIP', 'FATBZIP', 'DIR2DEL', 'PRE2SER'],
                'i' => ['FAT1COD', 'VER2COD', 'DIR2COD', 'PRE2COD'],
            ],
            'ACCNOT' => [
                's' => ['DEL3COD', 'NOTCTIP', 'USU2DEL', 'USU2COD', 'PRE2DEL', 'PRE2SER'], 'i' => ['NOT1COD', 'PRE2COD'], 'd' => ['NOTTFEC'],
            ],
            'ACCAVI' => [
                's' => ['DEL3COD', 'AVICTIP', 'USU2DEL', 'USU2COD', 'NOT2DEL', 'MEN2DEL'], 'i' => ['AVI1COD', 'NOT2COD', 'MEN2COD'],
                'd' => ['AVITFEC'],
            ],
            'CLISEG' => [
                's' => ['CLI3DEL', 'CLI3COD', 'TSE2DEL', 'SEGCDES', 'SEGCCOM', 'SEGCCON', 'USU2DEL', 'USU2COD', 'SEGCORI', 'SEG2DEL', 'SEG2SER'],
                'i' => ['SEG1COD', 'TSE2COD', 'SEG2COD'], 'd' => ['SEGTFEC'],
            ],
            'CLITSE' => ['s' => ['DEL3COD', 'TSEBBAJ'], 'i' => ['TSE1COD']],
            'ACCCFC' => ['s' => ['CFCCNOM'], 'i' => []],
            'MENMEN' => [
                's' => ['DEL3COD', 'MENCDES', 'USO2DEL', 'USO2COD', 'USD2DEL', 'USD2COD', 'MENCTIP'], 'i' => ['MEN1COD'], 'd' => ['MENTENV'],
            ],
        ];
        foreach ($tablas as $tabla => $tipos) {
            Schema::connection('dynamic')->create($tabla, function (Blueprint $t) use ($tipos) {
                foreach ($tipos['s'] as $c) {
                    $t->string($c)->nullable();
                }
                foreach ($tipos['i'] as $c) {
                    $t->integer($c)->nullable();
                }
                foreach ($tipos['d'] ?? [] as $c) {
                    $t->dateTime($c)->nullable();
                }
                foreach ($tipos['f'] ?? [] as $c) {
                    $t->decimal($c, 18, 5)->nullable();
                }
            });
        }
        Schema::connection('dynamic')->table('ACCPAR', fn (Blueprint $t) => $t->string('PARCVBD')->nullable());

        $db = DB::connection('dynamic');
        $db->table('ACCPAR')->update(['PARCVBD' => '3.0']);
        VeolabVersion::forget();
        $db->table('ACCMOD')->insert([
            ['MOD1COD' => 'VEN', 'MODBACT' => 'T'], ['MOD1COD' => 'MEN', 'MODBACT' => 'T'], ['MOD1COD' => 'SOL', 'MODBACT' => 'T'],
        ]);
        $db->table('ACCPYF')->insert([
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'VEN_PRE', 'PYFNACC' => 3 | 4],
            // Quien atiende los mensajes de clientes: perfil 6 (otro1)
            ['DEL3COD' => '', 'PER3COD' => 6, 'FUN3COD' => 'MEN_MEN', 'PYFNACC' => 3 | 8],
        ]);
        $db->table('ACCUSU')->where('USU1COD', 'otro1')->update(['PER2COD' => 6]);
        $db->table('ACCPER')->insert(['DEL3COD' => '', 'PER1COD' => 5, 'PERBPRE' => 'F']);
        $db->table('SINCLI')->insert([
            ['DEL3COD' => '', 'CLI1COD' => 'C00001', 'CLICNOM' => 'Aguas del Norte', 'CLI2DEL' => null, 'CLI2COD' => ''],
            ['DEL3COD' => '', 'CLI1COD' => 'C00002', 'CLICNOM' => 'Bodegas Sur', 'CLI2DEL' => null, 'CLI2COD' => ''],
        ]);
        $db->table('GRHEMP')->insert(['DEL3COD' => '', 'EMP1COD' => 3, 'EMPCNOM' => 'Lucía Pérez']);
        $db->table('CLITSE')->insert([
            ['DEL3COD' => '', 'TSE1COD' => -2, 'TSEBBAJ' => 'F'], ['DEL3COD' => '', 'TSE1COD' => -3, 'TSEBBAJ' => 'F'],
        ]);

        $presupuesto = fn (int $cod, string $estado, array $mas = []) => $mas + [
            'DEL3COD' => '', 'PRE1SER' => '', 'PRE1COD' => $cod, 'PREDFEC' => sprintf('2026-11-%02d 00:00:00', $cod),
            'PRECDES' => "Presupuesto {$cod}", 'PRECEST' => $estado, 'PREBARC' => 'F', 'PRECTID' => 'S', 'CLI2DEL' => '',
            'CLI2COD' => 'C00001', 'PREDVEN' => '2026-12-31 00:00:00', 'PRENTOT' => 100, 'PRECNOT' => 'Margen 30 %',
        ];
        $filas = [
            $presupuesto(1, 'E', [
                'PRECDES' => 'Control de Legionella', 'PREDENT' => '2026-12-02 00:00:00', 'EMP2DEL' => '', 'EMP2COD' => 3,
                'PRENSUB' => 1214.4, 'PRECDTO' => '', 'PRENBAS' => 1214.4, 'PRECTI1' => 'IVA', 'PRECII1' => '21%', 'PRENVI1' => 255.02,
                'PRECTI2' => '', 'PRECII2' => '', 'PRENVI2' => 0, 'PRENSUP' => 0, 'PRENTOT' => 1469.42, 'PRECOBS' => 'Cuatro tomas',
            ]),
            $presupuesto(2, 'A', ['PREDACE' => '2026-11-20 00:00:00']),
            $presupuesto(3, 'E', ['PREDVEN' => '2026-11-01 00:00:00']),
            $presupuesto(4, 'R'),
            $presupuesto(5, 'V'),
            $presupuesto(6, 'P'),
            $presupuesto(7, 'A', ['PREBARC' => 'T']),
            $presupuesto(8, 'E', ['CLI2COD' => 'C00002']),
        ];
        foreach ($filas as $fila) {
            $db->table('FACPRE')->insert($fila);
        }
        $linea = fn (int $n, string $tipo, string $desc, bool $ver, float $can, float $pre, float $tot, array $mas = []) => $mas + [
            'PRE3DEL' => '', 'PRE3SER' => '', 'PRE3COD' => 1, 'LIP1COD' => $n, 'LIPCTIP' => $tipo, 'LIPCDES' => $desc, 'LIPCREF' => '',
            'LIPBVER' => $ver ? 'T' : 'F', 'LIPNCAN' => $can, 'LIPNPRE' => $pre, 'LIPNTOT' => $tot, 'LIPCDTO' => '', 'LIPBDES' => '', 'LIPBAGR' => 'F', 'ESC2COD' => 0,
        ];
        $filas = [
            $linea(1, 'S', 'Legionella', true, 16, 48, 768),
            $linea(2, 'T', 'Recuento de Legionella', false, 16, 0, 0),
            $linea(3, 'T', 'Identificación', false, 16, 0, 0),
            $linea(4, 'S', 'Fisicoquímico', true, 16, 18.5, 266.4, ['LIPCDTO' => '10%']),
            $linea(5, 'L', 'Toma de muestras', true, 4, 45, 180, ['LIPBDES' => 'T', 'ESC2COD' => 3]),
            $linea(6, 'S', 'Metales', true, 2, 60, 120, ['LIPBAGR' => 'T']),
            $linea(7, 'T', 'Plomo', false, 2, 0, 0),
            $linea(8, 'A', 'Gastos adicionales', false, 0, 0, 25),
            $linea(9, 'G', 'Desplazamiento', true, 1, 25, 25),
            // Presupuesto 2: técnicas sueltas, una repetida
            $linea(1, 'E', 'Técnicas', false, 0, 0, 30, ['PRE3COD' => 2]),
            $linea(2, 'T', 'pH', true, 1, 10, 10, ['PRE3COD' => 2]),
            $linea(3, 'T', 'Conductividad', true, 1, 10, 10, ['PRE3COD' => 2]),
            $linea(4, 'T', 'pH', true, 1, 10, 10, ['PRE3COD' => 2]),
        ];
        foreach ($filas as $fila) {
            $db->table('FACLIP')->insert($fila);
        }
        $db->table('DOCFAT')->insert([
            ['DEL3COD' => '', 'FAT1COD' => 1, 'FATCNOM' => 'PRE1', 'FATCTIP' => 'pdf', 'FATBZIP' => 'F', 'DIR2DEL' => '', 'DIR2COD' => 15,
                'PRE2SER' => '', 'PRE2COD' => 1, 'VER2COD' => 0],
            // Uno en la papelera y otro de otro presupuesto: no cuentan
            ['DEL3COD' => '', 'FAT1COD' => 2, 'FATCNOM' => 'PRE2', 'FATCTIP' => 'pdf', 'FATBZIP' => 'F', 'DIR2DEL' => '', 'DIR2COD' => 0,
                'PRE2SER' => '', 'PRE2COD' => 2, 'VER2COD' => 0],
        ]);
        $db->table('LABSOL')->insert(['DEL3COD' => '', 'SOL1SER' => 'W', 'SOL1COD' => 6, 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
            'PRE2DEL' => '', 'PRE2SER' => '', 'PRE2COD' => 1]);
        // Notificación de seguimiento del comercial, con su aviso
        $db->table('ACCNOT')->insert(['DEL3COD' => '', 'NOT1COD' => 1, 'NOTCTIP' => 'P', 'USU2DEL' => '', 'USU2COD' => 'tecnico1',
            'PRE2DEL' => '', 'PRE2SER' => '', 'PRE2COD' => 1, 'NOTTFEC' => '2026-12-16 00:00:00']);
        $db->table('ACCAVI')->insert(['DEL3COD' => '', 'AVI1COD' => 1, 'AVICTIP' => 'N', 'USU2DEL' => '', 'USU2COD' => 'tecnico1',
            'NOT2DEL' => '', 'NOT2COD' => 1, 'AVITFEC' => '2026-12-16 00:00:00']);
    }

    private function id(int $cod): string
    {
        return rtrim(strtr(base64_encode(json_encode(['', '', $cod])), '+/', '-_'), '=');
    }

    public function test_el_cliente_ve_los_enviados_y_respondidos_con_su_situacion(): void
    {
        $r = $this->web()->getJson('/api/web/presupuestos')->assertOk();
        $this->assertSame(['5', '4', '3', '2', '1'], array_column($r->json('data'), 'codigo'));
        $this->assertSame(['aceptado', 'rechazado', 'vencido', 'aceptado', 'por_responder'], array_column($r->json('data'), 'situacion'));
        $this->assertSame(5, $r->json('meta.total'));
        $this->assertSame(1469.42, (float) $r->json('data.4.total'));
        $this->assertSame('2026-12-31', $r->json('data.4.vencimiento'));
        $this->assertArrayNotHasKey('cliente', $r->json('data.0'));
        $this->assertTrue($r->json('precios'));
        // PDF solo el de su carpeta (el 1)
        $this->assertSame([false, false, false, false, true], array_column($r->json('data'), 'pdf'));

        $grupo = fn (string $g) => array_column($this->web()->getJson('/api/web/presupuestos?grupo='.$g)->json('data'), 'codigo');
        $this->assertSame(['1'], $grupo('por_responder'));
        $this->assertSame(['5', '2'], $grupo('aceptados'));
        $this->assertSame(['4', '3'], $grupo('cerrados'));
        $this->assertSame(['1'], array_column($this->web()->getJson('/api/web/presupuestos?q=legionella')->json('data'), 'codigo'));
        $this->assertSame(['3'], array_column($this->web()->getJson('/api/web/presupuestos?q=3')->json('data'), 'codigo'));
    }

    public function test_el_listado_trae_lo_que_se_analiza_y_se_busca_por_ello(): void
    {
        $data = $this->web()->getJson('/api/web/presupuestos')->assertOk()->json('data');
        // Servicios (también el plegado), sin el gasto en línea propia ni los gastos adicionales
        $this->assertSame(['Legionella', 'Fisicoquímico', 'Metales'], $data[4]['servicios']);
        // Técnicas sueltas, sin repetir
        $this->assertSame(['pH', 'Conductividad'], $data[3]['servicios']);
        $this->assertSame([], $data[0]['servicios']);

        $buscar = fn (string $q) => array_column($this->web()->getJson('/api/web/presupuestos?q='.$q)->json('data'), 'codigo');
        $this->assertSame(['1'], $buscar('metales'));
        $this->assertSame(['2'], $buscar('conductividad'));
        $this->assertSame([], $buscar('desplazamiento'));
    }

    public function test_la_ficha_trae_lineas_como_el_documento_totales_pdf_y_solicitud_sin_notas(): void
    {
        $f = $this->web()->getJson('/api/web/presupuestos/'.$this->id(1))->assertOk();
        $this->assertSame('por_responder', $f->json('situacion'));
        $this->assertSame(['responder' => true], $f->json('puede'));
        $this->assertSame('Lucía Pérez', $f->json('comercial'));
        $this->assertSame('2026-12-02', $f->json('fecha_envio'));
        $this->assertTrue($f->json('pdf'));
        $this->assertSame('W-6', $f->json('solicitud.codigo'));
        $this->assertArrayNotHasKey('notas', $f->json());

        $lineas = $f->json('lineas');
        // Las líneas de «Metales» no salen porque está agrupado (plegado) en el escritorio
        $this->assertSame(['Legionella', 'Recuento de Legionella', 'Identificación', 'Fisicoquímico', 'Toma de muestras', 'Metales',
            'Gastos adicionales', 'Desplazamiento'], array_column($lineas, 'descripcion'));
        $this->assertSame([0, 1, 1, 0, 0, 0, 0, 1], array_column($lineas, 'nivel'));
        $this->assertSame([true, false, false, false, false, false, true, false], array_column($lineas, 'grupo'));
        $this->assertSame(['S', 'T', 'T', 'S', 'G', 'S', 'A', 'G'], array_column($lineas, 'tipo'));
        $this->assertSame(['cantidad' => 16, 'precio' => 48, 'importe' => 768], array_intersect_key($lineas[0], array_flip(['cantidad', 'precio', 'importe'])));
        // Las técnicas de un desglose por servicio no llevan cantidad ni precio
        $this->assertArrayNotHasKey('precio', $lineas[1]);
        $this->assertArrayNotHasKey('importe', $lineas[1]);
        $this->assertSame('10%', $lineas[3]['descuento']);
        $this->assertTrue($lineas[4]['destacada']);

        $this->assertSame(1469.42, (float) $f->json('totales.total'));
        $this->assertSame([['nombre' => 'IVA', 'valor' => '21%', 'importe' => 255.02]], $f->json('totales.impuestos'));

        $this->assertNotNull($this->web()->getJson('/api/web/presupuestos/'.$this->id(2))->json('fecha_aceptacion'));
        $this->assertFalse($this->web()->getJson('/api/web/presupuestos/'.$this->id(2))->json('pdf'));
    }

    public function test_no_se_ven_borradores_archivados_ni_los_de_otros_clientes(): void
    {
        foreach ([6, 7, 8] as $cod) {
            $this->web()->getJson('/api/web/presupuestos/'.$this->id($cod))->assertNotFound();
            $this->web()->getJson('/api/web/presupuestos/'.$this->id($cod).'/pdf')->assertNotFound();
            $this->web()->postJson('/api/web/presupuestos/'.$this->id($cod).'/aceptar')->assertNotFound();
        }
        $this->web()->getJson('/api/web/presupuestos/no-es-un-id')->assertNotFound();
    }

    public function test_el_perfil_que_restringe_precios_no_ve_importes(): void
    {
        DB::connection('dynamic')->table('ACCPER')->update(['PERBPRE' => 'T']);
        $r = $this->web()->getJson('/api/web/presupuestos')->assertOk();
        $this->assertFalse($r->json('precios'));
        $this->assertArrayNotHasKey('total', $r->json('data.0'));

        $f = $this->web()->getJson('/api/web/presupuestos/'.$this->id(1))->json();
        $this->assertArrayNotHasKey('totales', $f);
        $this->assertArrayNotHasKey('precio', $f['lineas'][0]);
        $this->assertArrayNotHasKey('importe', $f['lineas'][0]);
        $this->assertSame(16, $f['lineas'][0]['cantidad']);
    }

    public function test_aceptar_apunta_fecha_orden_seguimiento_y_avisa_al_laboratorio(): void
    {
        // Una aceptación anterior que el laboratorio deshizo no cuenta: la fecha es la de hoy
        DB::connection('dynamic')->table('FACPRE')->where('PRE1COD', 1)->update(['PREDACE' => '2026-01-15 00:00:00']);
        $this->web()->postJson('/api/web/presupuestos/'.$this->id(1).'/aceptar',
            ['orden_compra' => 'PO-77', 'comentario' => 'Empezad en enero'])->assertNoContent();

        $db = DB::connection('dynamic');
        $p = $db->table('FACPRE')->where('PRE1COD', 1)->first();
        $this->assertSame('A', $p->PRECEST);
        $this->assertSame('2026-12-08', substr((string) $p->PREDACE, 0, 10));
        $this->assertSame('PO-77', $p->PRECORC);

        $seg = $db->table('CLISEG')->first();
        $this->assertSame(-2, (int) $seg->TSE2COD);
        $this->assertSame('Presupuesto 1 - Aceptado', $seg->SEGCDES);
        $this->assertSame('Empezad en enero', $seg->SEGCCOM);
        $this->assertSame('Cliente Uno', $seg->SEGCCON);

        // Sin la notificación de seguimiento, que ya no tiene sentido
        $this->assertSame(0, $db->table('ACCNOT')->where('NOTCTIP', 'P')->count());
        $this->assertSame(0, $db->table('ACCAVI')->where('AVICTIP', 'N')->count());

        // Mensaje del cliente al buzón del laboratorio, con aviso a quien lo atiende
        $m = $db->table('MENMEN')->first();
        $this->assertSame(['cliente1', '', 'C'], [$m->USO2COD, $m->USD2COD, $m->MENCTIP]);
        $this->assertStringContainsString('He aceptado el presupuesto 1', $m->MENCDES);
        $this->assertStringContainsString('Orden de compra: PO-77', $m->MENCDES);
        $this->assertSame(['otro1'], $db->table('ACCAVI')->where('AVICTIP', 'M')->pluck('USU2COD')->all());

        $f = $this->web()->getJson('/api/web/presupuestos/'.$this->id(1))->json();
        $this->assertSame('aceptado', $f['situacion']);
        $this->assertSame(['responder' => false], $f['puede']);

        // Ya respondido: no se puede volver a responder
        $this->web()->postJson('/api/web/presupuestos/'.$this->id(1).'/rechazar')
            ->assertStatus(422)->assertJson(['codigo' => 'yaRespondido']);
    }

    public function test_rechazar_guarda_el_motivo_en_el_seguimiento(): void
    {
        $this->web()->postJson('/api/web/presupuestos/'.$this->id(1).'/rechazar', ['motivo' => 'Muy caro'])->assertNoContent();

        $db = DB::connection('dynamic');
        $this->assertSame('R', $db->table('FACPRE')->where('PRE1COD', 1)->value('PRECEST'));
        $this->assertNull($db->table('FACPRE')->where('PRE1COD', 1)->value('PREDACE'));
        $this->assertSame('Muy caro', $db->table('CLISEG')->value('SEGCCOM'));
        $this->assertStringContainsString('Motivo: Muy caro', $db->table('MENMEN')->value('MENCDES'));
    }

    public function test_un_presupuesto_vencido_o_ya_respondido_no_se_responde(): void
    {
        $this->web()->postJson('/api/web/presupuestos/'.$this->id(3).'/aceptar')->assertStatus(422)->assertJson(['codigo' => 'vencido']);
        $this->web()->postJson('/api/web/presupuestos/'.$this->id(2).'/rechazar')->assertStatus(422)->assertJson(['codigo' => 'yaRespondido']);
        $this->assertSame('E', DB::connection('dynamic')->table('FACPRE')->where('PRE1COD', 3)->value('PRECEST'));
    }

    public function test_sin_mensajeria_se_responde_igual(): void
    {
        DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'MEN')->update(['MODBACT' => 'F']);
        $this->web()->postJson('/api/web/presupuestos/'.$this->id(1).'/aceptar')->assertNoContent();
        $this->assertSame(0, DB::connection('dynamic')->table('MENMEN')->count());
        $this->assertSame(1, DB::connection('dynamic')->table('CLISEG')->count());
    }

    public function test_con_solo_lectura_no_se_responde(): void
    {
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'VEN_PRE')->update(['PYFNACC' => 1 | 4]);
        $this->assertSame(['responder' => false], $this->web()->getJson('/api/web/presupuestos/'.$this->id(1))->json('puede'));
        $this->web()->postJson('/api/web/presupuestos/'.$this->id(1).'/aceptar')->assertForbidden();
    }

    public function test_el_personal_consulta_los_de_todos_los_clientes_pero_no_responde(): void
    {
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();

        $r = $this->web()->getJson('/api/web/presupuestos')->assertOk();
        $this->assertSame(['8', '5', '4', '3', '2', '1'], array_column($r->json('data'), 'codigo'));
        $this->assertSame('Bodegas Sur', $r->json('data.0.cliente'));
        $this->assertSame(['responder' => false], $this->web()->getJson('/api/web/presupuestos/'.$this->id(8))->json('puede'));
        $this->web()->postJson('/api/web/presupuestos/'.$this->id(8).'/aceptar')->assertForbidden();
    }

    public function test_los_cambios_quedan_en_el_registro_de_cambios_de_veolab(): void
    {
        DB::connection('dynamic')->table('ACCPAR')->update(['PARNAUN' => 3]);
        VeolabAudit::reset();

        $this->web()->postJson('/api/web/presupuestos/'.$this->id(1).'/aceptar', ['orden_compra' => 'PO-1'])->assertNoContent();

        $sucesos = DB::connection('dynamic')->table('ACCAUD')->where('AUDCTAB', 'FACPRE')->where('AUDCTIP', '<>', 'L')->orderBy('AUD1COD')->get();
        $this->assertSame(['C|FACPREPRECEST|A', 'C|FACPREPREDACE|08/12/2026', 'C|FACPREPRECORC|PO-1'],
            $sucesos->map(fn ($a) => "{$a->AUDCTIP}|{$a->AUDCCAM}|{$a->AUDCVAM}")->all());
    }

    public function test_sin_el_modulo_de_ventas_o_sin_permiso_no_hay_acceso(): void
    {
        DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'VEN')->update(['MODBACT' => 'F']);
        $this->web()->getJson('/api/web/presupuestos')->assertForbidden();

        DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'VEN')->update(['MODBACT' => 'T']);
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'VEN_PRE')->delete();
        $this->web()->getJson('/api/web/presupuestos')->assertForbidden();
    }
}
