<?php

namespace Tests\Feature;

use App\Support\VeolabLicense;
use App\Support\VeolabVersion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Facturas de Veolab Web (/api/web/facturas). Hoy es el 8-12-2026.
 *
 * Cliente C00001 «Aguas del Norte» (cliente1): 1 pendiente que vence el 31-12 (con líneas, análisis,
 * PDF, Veri*factu y presupuesto), 2 vencida el 1-11 con una parte pagada, 3 pagada, 4 rectificativa
 * de la 3 y 5 de 2025, pagada. La 6 es un borrador y la 7 es de C00002 «Bodegas Sur».
 */
class WebFacturasTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->prepararLaboratorioWeb();
        // La facturación exige una licencia que la incluya
        VeolabLicense::fijar(DB::connection('dynamic')->getDatabaseName(), VeolabLicense::EMPRESARIAL, 5);
        $this->crearTablasFacturas();
        $this->entrar()->assertOk();
    }

    protected function tearDown(): void
    {
        VeolabVersion::forget();
        VeolabLicense::fijar(null);
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function crearTablasFacturas(): void
    {
        $tablas = [
            'FACFAC' => [
                's' => ['DEL3COD', 'FAC1SER', 'FACBREC', 'FACBENV', 'FACBCOB', 'FACCCON', 'FACCCAT', 'FACCNOT', 'FACCRAS', 'FACCNOP',
                    'FACCAP1', 'FACCAP2', 'FACCNIF', 'FACCFOP', 'FACCNUC', 'FACCDTO', 'FACCTI1', 'FACCTI2', 'FACCII1', 'FACCII2',
                    'FACCTID', 'FACCEST', 'FACBBOR', 'FACBVER', 'FAC2DEL', 'FAC2SER', 'CLI2DEL', 'CLI2COD', 'PRE2DEL', 'PRE2SER'],
                'i' => ['FAC1COD', 'FAC2COD', 'PRE2COD'], 'd' => ['FACDFAC', 'FACDPRV', 'FACDPAG'],
                'f' => ['FACNPEN', 'FACNSUB', 'FACNBAS', 'FACNVI1', 'FACNVI2', 'FACNSUP', 'FACNTOT'],
            ],
            'FACLIF' => [
                's' => ['FAC3DEL', 'FAC3SER', 'LIFCREF', 'LIFCDES', 'LIFCDTO', 'LIFCTIP', 'LIFBVER', 'LIFBDES', 'LIFBAGR', 'OPE2DEL', 'OPE2SER'],
                'i' => ['FAC3COD', 'LIF1COD', 'ESC2COD', 'OPE2COD'], 'f' => ['LIFNCAN', 'LIFNPRE', 'LIFNTOT'],
            ],
            'FACPRE' => [
                's' => ['DEL3COD', 'PRE1SER', 'PRECEST', 'PREBARC', 'CLI2DEL', 'CLI2COD'], 'i' => ['PRE1COD'], 'd' => ['PREDFEC', 'PREDVEN'],
            ],
            'SINCLI' => ['s' => ['DEL3COD', 'CLI1COD', 'CLICNOM', 'CLI2DEL', 'CLI2COD'], 'i' => []],
            'ACCPER' => ['s' => ['DEL3COD', 'PERBPRE'], 'i' => ['PER1COD']],
            'GRHCLI' => ['s' => ['EMP3DEL', 'CLI3DEL', 'CLI3COD'], 'i' => ['EMP3COD']],
            'DOCFAT' => [
                's' => ['DEL3COD', 'FATCNOM', 'FATCNOC', 'FATCTIP', 'FATBZIP', 'DIR2DEL', 'FAC2SER'],
                'i' => ['FAT1COD', 'VER2COD', 'DIR2COD', 'FAC2COD'],
            ],
            'ACCCFC' => ['s' => ['CFCCNOM'], 'i' => []],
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
        $db->table('ACCMOD')->insert([['MOD1COD' => 'FAC', 'MODBACT' => 'T'], ['MOD1COD' => 'VEN', 'MODBACT' => 'T']]);
        $db->table('ACCPYF')->insert([
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'FAC_FAC', 'PYFNACC' => 3],
            ['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'VEN_PRE', 'PYFNACC' => 3],
        ]);
        // Un perfil que oculta precios: en Facturas no cuenta
        $db->table('ACCPER')->insert(['DEL3COD' => '', 'PER1COD' => 5, 'PERBPRE' => 'T']);
        $db->table('SINCLI')->insert([
            ['DEL3COD' => '', 'CLI1COD' => 'C00001', 'CLICNOM' => 'Aguas del Norte', 'CLI2DEL' => null, 'CLI2COD' => ''],
            ['DEL3COD' => '', 'CLI1COD' => 'C00002', 'CLICNOM' => 'Bodegas Sur', 'CLI2DEL' => null, 'CLI2COD' => ''],
        ]);
        $db->table('FACPRE')->insert(['DEL3COD' => '', 'PRE1SER' => '', 'PRE1COD' => 9, 'PRECEST' => 'A', 'PREBARC' => 'F',
            'CLI2DEL' => '', 'CLI2COD' => 'C00001', 'PREDFEC' => '2026-10-01 00:00:00']);

        $factura = fn (int $cod, array $mas = []) => $mas + [
            'DEL3COD' => '', 'FAC1SER' => 'F', 'FAC1COD' => $cod, 'FACDFAC' => sprintf('2026-11-%02d 00:00:00', $cod),
            'FACCCON' => "Factura {$cod}", 'FACBREC' => 'F', 'FACBCOB' => 'F', 'FACBBOR' => 'F', 'FACBENV' => 'F', 'FACCTID' => 'S',
            'CLI2DEL' => '', 'CLI2COD' => 'C00001', 'FACDPRV' => '2026-12-31 00:00:00', 'FACNTOT' => 100, 'FACNPEN' => 100,
            'FACCNOT' => 'Cliente moroso', 'FACCRAS' => 'Aguas del Norte, S.L.', 'FACCNIF' => 'B12345678',
        ];
        foreach ([
            $factura(1, [
                'FACCCON' => 'Controles de noviembre', 'FACCFOP' => 'Domiciliación', 'FACCNUC' => 'ES12 3456 7890 1234 5678 4821',
                'FACNSUB' => 1000, 'FACCDTO' => '', 'FACNBAS' => 1000, 'FACCTI1' => 'IVA', 'FACCII1' => '21%', 'FACNVI1' => 210,
                'FACNVI2' => 0, 'FACNSUP' => 0, 'FACNTOT' => 1210, 'FACNPEN' => 1210, 'FACBVER' => 'T', 'FACCEST' => 'A',
                'PRE2DEL' => '', 'PRE2SER' => '', 'PRE2COD' => 9,
            ]),
            $factura(2, ['FACDPRV' => '2026-11-01 00:00:00', 'FACNTOT' => 640, 'FACNPEN' => 320]),
            $factura(3, ['FACBCOB' => 'T', 'FACDPAG' => '2026-11-28 00:00:00', 'FACNPEN' => 0]),
            $factura(4, ['FACBREC' => 'T', 'FACNTOT' => -48.4, 'FACNPEN' => 0, 'FAC2DEL' => '', 'FAC2SER' => 'F', 'FAC2COD' => 3]),
            $factura(5, ['FACDFAC' => '2025-06-01 00:00:00', 'FACBCOB' => 'T', 'FACDPAG' => '2025-06-20 00:00:00']),
            $factura(6, ['FACBBOR' => 'T']),
            $factura(7, ['CLI2COD' => 'C00002']),
        ] as $fila) {
            $db->table('FACFAC')->insert($fila);
        }

        $linea = fn (int $n, string $tipo, string $desc, bool $ver, float $can, float $pre, float $tot, array $mas = []) => $mas + [
            'FAC3DEL' => '', 'FAC3SER' => 'F', 'FAC3COD' => 1, 'LIF1COD' => $n, 'LIFCTIP' => $tipo, 'LIFCDES' => $desc, 'LIFCREF' => '',
            'LIFBVER' => $ver ? 'T' : 'F', 'LIFNCAN' => $can, 'LIFNPRE' => $pre, 'LIFNTOT' => $tot, 'LIFCDTO' => '', 'LIFBDES' => '',
            'LIFBAGR' => 'F', 'ESC2COD' => 0, 'OPE2DEL' => null, 'OPE2SER' => null, 'OPE2COD' => null,
        ];
        foreach ([
            $linea(1, 'S', 'Legionella', true, 2, 48, 96, ['OPE2DEL' => '', 'OPE2SER' => 'A', 'OPE2COD' => 31]),
            $linea(2, 'T', 'Recuento de Legionella', false, 2, 0, 0),
            $linea(3, 'S', 'Metales', true, 1, 60, 60, ['LIFBAGR' => 'T']),
            $linea(4, 'T', 'Plomo', false, 1, 0, 0),
            $linea(5, 'A', 'Gastos adicionales', false, 0, 0, 90),
            $linea(6, 'G', 'Desplazamiento', true, 2, 45, 90),
            $linea(1, 'S', 'Agua de consumo', true, 1, 100, 100, ['FAC3COD' => 2]),
        ] as $fila) {
            $db->table('FACLIF')->insert($fila);
        }
        $db->table('DOCFAT')->insert([
            ['DEL3COD' => '', 'FAT1COD' => 1, 'FATCNOM' => 'FAC1', 'FATCTIP' => 'pdf', 'FATBZIP' => 'F', 'DIR2DEL' => '', 'DIR2COD' => 16,
                'FAC2SER' => 'F', 'FAC2COD' => 1, 'VER2COD' => 0],
            // En otra carpeta: no cuenta
            ['DEL3COD' => '', 'FAT1COD' => 2, 'FATCNOM' => 'FAC2', 'FATCTIP' => 'pdf', 'FATBZIP' => 'F', 'DIR2DEL' => '', 'DIR2COD' => 0,
                'FAC2SER' => 'F', 'FAC2COD' => 2, 'VER2COD' => 0],
        ]);
    }

    private function id(int $cod, string $ser = 'F'): string
    {
        return rtrim(strtr(base64_encode(json_encode(['', $ser, $cod])), '+/', '-_'), '=');
    }

    private function codigos(string $consulta = ''): array
    {
        return array_column($this->web()->getJson('/api/web/facturas'.$consulta)->assertOk()->json('data'), 'codigo');
    }

    public function test_el_cliente_ve_sus_facturas_emitidas_con_su_situacion(): void
    {
        $r = $this->web()->getJson('/api/web/facturas')->assertOk();
        $data = $r->json('data');
        // Sin el borrador ni la de otro cliente; también las no enviadas
        $this->assertSame(['F-4', 'F-3', 'F-2', 'F-1', 'F-5'], array_column($data, 'codigo'));
        $this->assertSame(['rectificativa', 'pagada', 'vencida', 'pendiente', 'pagada'], array_column($data, 'situacion'));
        $this->assertSame([2026, 2025], $r->json('anios'));
        $this->assertSame(5, $r->json('meta.total'));
        $this->assertArrayNotHasKey('cliente', $data[0]);

        // Importes aunque el perfil oculte precios
        $this->assertSame(1210.0, (float) $data[3]['total']);
        $this->assertSame('2026-12-31', $data[3]['vencimiento']);
        // Lo que queda, solo si ya se pagó una parte
        $this->assertSame(320.0, (float) $data[2]['pendiente']);
        $this->assertArrayNotHasKey('pendiente', $data[3]);
        $this->assertSame('2026-11-28', $data[1]['fecha_pago']);
        $this->assertSame(['Legionella', 'Metales'], $data[3]['servicios']);
        // PDF solo el de su carpeta (la F-1)
        $this->assertSame([false, false, false, true, false], array_column($data, 'pdf'));

        $this->assertSame(['F-2', 'F-1'], $this->codigos('?grupo=pendientes'));
        $this->assertSame(['F-3', 'F-5'], $this->codigos('?grupo=pagadas'));
        $this->assertSame(['F-5'], $this->codigos('?anio=2025'));

        // Una rectificativa cobrada no sale entre las pagadas; el filtro solo ofrece años con facturas
        DB::connection('dynamic')->table('FACFAC')->where('FAC1COD', 4)->update(['FACBCOB' => 'T']);
        DB::connection('dynamic')->table('FACFAC')->where('FAC1COD', 5)->update(['FACDFAC' => '2023-06-01 00:00:00']);
        $this->assertSame(['F-3', 'F-5'], $this->codigos('?grupo=pagadas'));
        $this->assertSame([2026, 2023], $this->web()->getJson('/api/web/facturas')->json('anios'));
        DB::connection('dynamic')->table('FACFAC')->where('FAC1COD', 4)->update(['FACBCOB' => 'F']);
        DB::connection('dynamic')->table('FACFAC')->where('FAC1COD', 5)->update(['FACDFAC' => '2025-06-01 00:00:00']);
        $this->assertSame(['F-1'], $this->codigos('?q=metales'));
        $this->assertSame(['F-1'], $this->codigos('?q=noviembre'));
        $this->assertSame(['F-2'], $this->codigos('?q=F-2'));
        $this->assertSame([], $this->codigos('?q=desplazamiento'));
    }

    public function test_una_factura_rectificada_sin_cobrar_debe_lo_que_dejan_sus_rectificativas(): void
    {
        // Al emitir la rectificativa, Veolab 3 pone FACNPEN a 0 en la original sin marcarla cobrada
        $db = DB::connection('dynamic');
        $db->table('FACFAC')->where('FAC1COD', 1)->update(['FACNPEN' => 0]);
        $rectificativa = fn (int $cod, float $total, array $mas = []) => $mas + [
            'DEL3COD' => '', 'FAC1SER' => 'R', 'FAC1COD' => $cod, 'FACDFAC' => '2026-12-01 00:00:00', 'FACCCON' => 'Rectificación',
            'FACBREC' => 'T', 'FACBCOB' => 'F', 'FACBBOR' => 'F', 'FACBENV' => 'F', 'FACCTID' => 'S', 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
            'FACNTOT' => $total, 'FACNPEN' => 0, 'FAC2DEL' => '', 'FAC2SER' => 'F', 'FAC2COD' => 1,
        ];
        $f1 = fn () => collect($this->web()->getJson('/api/web/facturas')->assertOk()->json('data'))->firstWhere('codigo', 'F-1');

        // Por diferencias, rebaja una parte: se debe el resto
        $db->table('FACFAC')->insert($rectificativa(1, -210));
        $this->assertSame(['pendiente', 1000.0], [$f1()['situacion'], (float) $f1()['pendiente']]);
        $this->assertContains('F-1', $this->codigos('?grupo=pendientes'));
        // Un borrador de rectificativa aún no cuenta
        $db->table('FACFAC')->insert($rectificativa(2, -1000, ['FACBBOR' => 'T']));
        $this->assertSame(1000.0, (float) $f1()['pendiente']);
        // Otra emitida la deja a cero: rectificada, ya no está pendiente
        $db->table('FACFAC')->where('FAC1SER', 'R')->where('FAC1COD', 2)->update(['FACBBOR' => 'F']);
        $this->assertSame('rectificada', $f1()['situacion']);
        $this->assertArrayNotHasKey('pendiente', $f1());
        $this->assertNotContains('F-1', $this->codigos('?grupo=pendientes'));
        // Un resto de redondeo (menos de una unidad) también la deja saldada
        $db->table('FACFAC')->where('FAC1SER', 'R')->where('FAC1COD', 2)->update(['FACNTOT' => -999.86]);
        $this->assertSame('rectificada', $f1()['situacion']);
        $this->assertNotContains('F-1', $this->codigos('?grupo=pendientes'));
        $db->table('FACFAC')->where('FAC1SER', 'R')->where('FAC1COD', 2)->update(['FACNTOT' => -999]);
        $this->assertSame(['pendiente', 1.0], [$f1()['situacion'], (float) $f1()['pendiente']]);
        $db->table('FACFAC')->where('FAC1SER', 'R')->where('FAC1COD', 2)->update(['FACNTOT' => -1000]);
        $this->assertSame('rectificada', $this->web()->getJson('/api/web/facturas/'.$this->id(1))
            ->assertOk()->json('situacion'));
    }

    public function test_el_dia_del_vencimiento_ya_esta_vencida_como_en_veolab(): void
    {
        // FAC_FacturaVencida: solo no vencida si hoy es anterior a FACDPRV
        DB::connection('dynamic')->table('FACFAC')->where('FAC1COD', 1)->update(['FACDPRV' => '2026-12-08 00:00:00']);
        $this->assertSame('vencida', $this->web()->getJson('/api/web/facturas?grupo=pendientes')->assertOk()->json('data.1.situacion'));
        DB::connection('dynamic')->table('FACFAC')->where('FAC1COD', 1)->update(['FACDPRV' => '2026-12-09 00:00:00']);
        $this->assertSame('pendiente', $this->web()->getJson('/api/web/facturas?grupo=pendientes')->assertOk()->json('data.1.situacion'));
    }

    public function test_la_ficha_trae_lineas_con_su_analisis_totales_pdf_y_enlaces(): void
    {
        $f = $this->web()->getJson('/api/web/facturas/'.$this->id(1))->assertOk();
        $this->assertSame('pendiente', $f->json('situacion'));
        $this->assertSame('Domiciliación', $f->json('forma_pago'));
        $this->assertSame('4821', $f->json('cuenta'));
        $this->assertSame(['nombre' => 'Aguas del Norte, S.L.', 'nif' => 'B12345678'], $f->json('titular'));
        $this->assertTrue($f->json('verifactu'));
        $this->assertTrue($f->json('pdf'));
        $this->assertSame('9', $f->json('presupuesto.codigo'));
        $this->assertArrayNotHasKey('notas', $f->json());

        $lineas = $f->json('lineas');
        // Las líneas de «Metales» no salen porque está agrupado en el escritorio
        $this->assertSame(['Legionella', 'Recuento de Legionella', 'Metales', 'Gastos adicionales', 'Desplazamiento'],
            array_column($lineas, 'descripcion'));
        $this->assertSame(['S', 'T', 'S', 'A', 'G'], array_column($lineas, 'tipo'));
        $this->assertSame([0, 1, 0, 0, 1], array_column($lineas, 'nivel'));
        $this->assertSame(['id' => $this->id(31, 'A'), 'codigo' => 'A-31'], $lineas[0]['analisis']);
        $this->assertArrayNotHasKey('analisis', $lineas[1]);
        $this->assertSame(96.0, (float) $lineas[0]['importe']);

        $this->assertSame(1210.0, (float) $f->json('totales.total'));
        $this->assertSame([['nombre' => 'IVA', 'valor' => '21%', 'importe' => 210]], $f->json('totales.impuestos'));

        // La rectificativa enlaza la factura que rectifica, y al revés
        $this->assertSame('F-3', $this->web()->getJson('/api/web/facturas/'.$this->id(4))->json('rectifica.codigo'));
        $this->assertSame(['F-4'], array_column($this->web()->getJson('/api/web/facturas/'.$this->id(3))->json('rectificativas'), 'codigo'));

        $this->assertFalse($this->web()->getJson('/api/web/facturas/'.$this->id(2))->json('pdf'));
        $this->web()->getJson('/api/web/facturas/'.$this->id(2).'/pdf')->assertNotFound();
    }

    public function test_sin_acceso_a_presupuestos_no_enlaza_el_presupuesto(): void
    {
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'VEN_PRE')->delete();
        $this->assertNull($this->web()->getJson('/api/web/facturas/'.$this->id(1))->json('presupuesto'));
    }

    public function test_no_se_ven_borradores_ni_las_de_otros_clientes(): void
    {
        foreach ([6, 7] as $cod) {
            $this->web()->getJson('/api/web/facturas/'.$this->id($cod))->assertNotFound();
            $this->web()->getJson('/api/web/facturas/'.$this->id($cod).'/pdf')->assertNotFound();
        }
        $this->web()->getJson('/api/web/facturas/no-es-un-id')->assertNotFound();
    }

    public function test_el_personal_consulta_las_de_todos_los_clientes(): void
    {
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();

        $r = $this->web()->getJson('/api/web/facturas')->assertOk();
        $this->assertSame(['F-7', 'F-4', 'F-3', 'F-2', 'F-1', 'F-5'], array_column($r->json('data'), 'codigo'));
        $this->assertSame('Bodegas Sur', $r->json('data.0.cliente'));
        $this->assertTrue($r->json('ver_cliente'));
    }

    public function test_con_auditoria_de_lecturas_la_consulta_queda_en_el_registro_de_cambios_de_veolab(): void
    {
        DB::connection('dynamic')->table('ACCPAR')->update(['PARBAUL' => 'T']);
        \App\Support\VeolabAudit::reset();

        $this->web()->getJson('/api/web/facturas/'.$this->id(1))->assertOk();
        $this->web()->getJson('/api/web/facturas/'.$this->id(1))->assertOk();
        // Una vez por sesión
        $this->assertSame(1, DB::connection('dynamic')->table('ACCAUD')->where('AUDCTAB', 'FACFAC')->where('AUDCTIP', 'L')->count());
    }

    public function test_sin_el_modulo_de_facturacion_o_sin_permiso_no_hay_acceso(): void
    {
        DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'FAC')->update(['MODBACT' => 'F']);
        $this->web()->getJson('/api/web/facturas')->assertForbidden();

        DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'FAC')->update(['MODBACT' => 'T']);
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'FAC_FAC')->delete();
        $this->web()->getJson('/api/web/facturas')->assertForbidden();
    }
}
