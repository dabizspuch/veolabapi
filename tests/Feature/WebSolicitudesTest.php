<?php

namespace Tests\Feature;

use App\Support\VeolabVersion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Solicitudes de Veolab Web (/api/web/solicitudes).
 *
 * Cliente C00001 «Aguas del Norte» (cliente1): solicitudes 1 (pendiente, una
 * muestra), 2 (aceptada, su muestra ya tiene una operación enviada) y 3
 * (rechazada). La 4 es de C00002 «Bodegas Sur». Catálogo: S1 (precio especial
 * del cliente 80 con 10 %), S2 (la toma el laboratorio), S5 (exclusivo de
 * C00001); S3 no es visible para clientes, S4 es exclusivo de otro cliente y
 * S6 está de baja.
 */
class WebSolicitudesTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;

    private const UUID = '0b6a3c1e-5f1d-4c39-9f43-2b8c0d1e6a77';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararLaboratorioWeb();
        $this->crearTablasSolicitudes();
        $this->entrar()->assertOk();
    }

    protected function tearDown(): void
    {
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function crearTablasSolicitudes(): void
    {
        $tablas = [
            'LABSOL' => [
                's' => ['DEL3COD', 'SOL1SER', 'SOLCORI', 'SOLCEST', 'SOLCREF', 'SOLCDES', 'SOLCOBS', 'SOLCNOI', 'SOLCTOM', 'SOLBPRE',
                    'SOLBURG', 'SOLCHOR', 'SOLCLUR', 'SOLCDIR', 'SOLCCON', 'SOLCEMA', 'SOLCTEL', 'SOLCMOT', 'SOLCDST', 'CLI2DEL',
                    'CLI2COD', 'TAR2DEL', 'USU2DEL', 'USU2COD', 'USR2DEL', 'USR2COD', 'PLO2DEL', 'PRE2DEL', 'PRE2SER'],
                'i' => ['SOL1COD', 'PUM2COD', 'TAR2COD', 'PLO2COD', 'PRE2COD'], 'd' => ['SOLTFEC', 'SOLDDES', 'SOLTDEC'], 'f' => ['SOLNIMP'],
            ],
            'LABLSO' => [
                's' => ['SOL3DEL', 'SOL3SER', 'LSOCTIP', 'SER2DEL', 'SER2COD', 'LSOCDES', 'LSOCDTO'],
                'i' => ['SOL3COD', 'LSO1COD'], 'f' => ['LSONCAN', 'LSONPRE'],
            ],
            'FACPRE' => ['s' => ['DEL3COD', 'PRE1SER', 'PRECEST', 'PREBARC', 'CLI2DEL', 'CLI2COD'], 'i' => ['PRE1COD']],
            'LABSOM' => [
                's' => ['SOL3DEL', 'SOL3SER', 'SOMCIDE', 'SOMCDES', 'SOMCTIM', 'SOMBDES', 'OPE2DEL', 'OPE2SER'],
                'i' => ['SOL3COD', 'SOM1COD', 'LSO2COD', 'PUM2COD', 'OPE2COD'], 'd' => ['SOMTTOM'],
            ],
            'LABSMA' => ['s' => ['SOL3DEL', 'SOL3SER', 'AUT3DEL', 'SMACVAL'], 'i' => ['SOL3COD', 'SOM3COD', 'AUT3COD']],
            'LABSER' => [
                's' => ['DEL3COD', 'SER1COD', 'SERCNOM', 'SERCNOI', 'SERCDEW', 'SERBWEB', 'SERBTOM', 'SERBBAJ', 'SERCDTO', 'CLI2DEL', 'CLI2COD',
                    'MAT2DEL', 'MAT2COD'],
                'i' => [], 'f' => ['SERNPRE'],
            ],
            'LABSYC' => ['s' => ['SER3DEL', 'SER3COD', 'CLI3DEL', 'CLI3COD', 'SYCCDTO'], 'i' => [], 'f' => ['SYCNPRE']],
            'LABSYF' => ['s' => ['SER3DEL', 'SER3COD', 'TAR3DEL', 'SYFCDTO'], 'i' => ['TAR3COD'], 'f' => ['SYFNPRE']],
            'SINCLI' => [
                's' => ['DEL3COD', 'CLI1COD', 'CLICNOM', 'CLI2DEL', 'CLI2COD', 'TAR2DEL', 'CLICPEC', 'CLICEMA', 'CLICTEL',
                    'CLICDI1', 'CLICCO1', 'CLICPO1', 'CLICPR1', 'CLIBDF1', 'CLICDI2', 'CLICCO2', 'CLICPO2', 'CLICPR2', 'CLIBDF2',
                    'CLICDI3', 'CLICCO3', 'CLICPO3', 'CLICPR3', 'CLIBDF3'],
                'i' => ['TAR2COD'],
            ],
            'LABPUM' => ['s' => ['DEL3COD', 'CLI3COD', 'PUMCDES', 'PUMBBAJ'], 'i' => ['PUM1COD']],
            'LABAUT' => [
                's' => ['DEL3COD', 'AUTCNOM', 'AUTCTIP', 'AUTCTDD', 'AUTCFOR', 'AUTBWEB', 'AUTBOBL', 'AUTBBAJ', 'AUTBCAT', 'AUTCPRE', 'AUTBVAL'],
                'i' => ['AUT1COD', 'AUTNORD'],
            ],
            'LABAYS' => ['s' => ['AUT3DEL', 'SER3DEL', 'SER3COD'], 'i' => ['AUT3COD']],
            'LABCON' => ['s' => ['CONBTAR', 'CONCSOW', 'CONBSOL'], 'i' => ['CON1COD']],
            'ACCPER' => ['s' => ['DEL3COD', 'PERBPRE'], 'i' => ['PER1COD']],
            'LABOPE' => ['s' => ['DEL3COD', 'OPE1SER', 'OPEBANU', 'CLI2DEL', 'CLI2COD', 'OPECINF', 'OPECDES'], 'i' => ['OPE1COD', 'OPENEST']],
            'LABOYS' => ['s' => ['OPE3DEL', 'OPE3SER', 'SER3DEL', 'SER3COD'], 'i' => ['OPE3COD']],
            'LABMAT' => ['s' => ['DEL3COD', 'MAT1COD', 'MATCDES'], 'i' => []],
            'LABTEM' => ['s' => ['TEMCVAL'], 'i' => []],
            'IDICAD' => ['s' => ['CAD1COD', 'CADCDES'], 'i' => ['IDI3COD']],
            'ACCCFC' => ['s' => ['CFCCNOM'], 'i' => []],
            'GRHCLI' => ['s' => ['EMP3DEL', 'CLI3DEL', 'CLI3COD'], 'i' => ['EMP3COD']],
            'ACCNOT' => [
                's' => ['DEL3COD', 'NOTCTIP', 'NOTCAVI', 'USU2DEL', 'USU2COD', 'SOL2DEL', 'SOL2SER'], 'i' => ['NOT1COD', 'SOL2COD'],
                'd' => ['NOTTFEC'],
            ],
            'ACCAVI' => ['s' => ['DEL3COD', 'AVICTIP', 'USU2DEL', 'USU2COD', 'NOT2DEL'], 'i' => ['AVI1COD', 'NOT2COD'], 'd' => ['AVITFEC']],
            'LABFEP' => ['s' => ['PLO3DEL', 'FEPBCOM', 'FEPCEST'], 'i' => ['PLO3COD', 'FEP1COD'], 'd' => ['FEPTINI']],
            // Informes, vacías: la tarea de avisos también busca los informes nuevos
            'LABIYO' => ['s' => ['OPE3DEL', 'OPE3SER', 'INF3DEL', 'INF3SER', 'IYOBHIS'], 'i' => ['OPE3COD', 'INF3COD']],
            'LABINF' => ['s' => ['DEL3COD', 'INF1SER', 'INFBSUS', 'INFBVIS', 'INFBVIC'], 'i' => ['INF1COD'], 'd' => ['INFDENV', 'INFDCRE']],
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
        Schema::connection('dynamic')->table('ACCCLT', fn (Blueprint $t) => $t->string('CLTBPRE')->nullable());

        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert([['MOD1COD' => 'SOL', 'MODBACT' => 'T'], ['MOD1COD' => 'COM', 'MODBACT' => 'T']]);
        $db->table('ACCPER')->insert(['DEL3COD' => '', 'PER1COD' => 5, 'PERBPRE' => 'F']);
        $db->table('LABCON')->insert(['CON1COD' => 1, 'CONBTAR' => 'F', 'CONCSOW' => 'W', 'CONBSOL' => 'T']);
        $db->table('SINCLI')->insert([
            ['DEL3COD' => '', 'CLI1COD' => 'C00001', 'CLICNOM' => 'Aguas del Norte', 'CLI2DEL' => null, 'CLI2COD' => '',
                'CLICPEC' => 'Ana Pérez', 'CLICEMA' => 'ana@aguas.es;otra@aguas.es', 'CLICTEL' => '600 000 001',
                'CLICDI1' => 'Calle Mayor 1', 'CLICCO1' => '30001', 'CLICPO1' => 'Murcia', 'CLICPR1' => 'Murcia', 'CLIBDF1' => 'F'],
            ['DEL3COD' => '', 'CLI1COD' => 'C00002', 'CLICNOM' => 'Bodegas Sur', 'CLI2DEL' => null, 'CLI2COD' => '',
                'CLICPEC' => null, 'CLICEMA' => null, 'CLICTEL' => null, 'CLICDI1' => null, 'CLICCO1' => null, 'CLICPO1' => null,
                'CLICPR1' => null, 'CLIBDF1' => null],
        ]);
        $servicio = fn (string $cod, string $nombre, array $mas = []) => $mas + [
            'DEL3COD' => '', 'SER1COD' => $cod, 'SERCNOM' => $nombre, 'SERCNOI' => null, 'SERCDEW' => null, 'SERBWEB' => 'T',
            'SERBTOM' => null, 'SERBBAJ' => 'F', 'SERCDTO' => null, 'CLI2DEL' => null, 'CLI2COD' => null, 'SERNPRE' => 100,
            'MAT2DEL' => '', 'MAT2COD' => 'AG',
        ];
        $db->table('LABSER')->insert([
            $servicio('S1', 'AGUA-CONS', ['SERCNOI' => 'Agua de consumo', 'SERCDEW' => 'Control analítico completo']),
            $servicio('S2', 'Legionella', ['SERBTOM' => 'F', 'SERNPRE' => 50]),
            $servicio('S3', 'Interno', ['SERBWEB' => 'F']),
            $servicio('S4', 'De otro', ['CLI2DEL' => '', 'CLI2COD' => 'C00009']),
            $servicio('S5', 'Exclusivo', ['CLI2DEL' => '', 'CLI2COD' => 'C00001', 'SERNPRE' => 30, 'MAT2COD' => null]),
            $servicio('S6', 'Antiguo', ['SERBBAJ' => 'T']),
        ]);
        $db->table('LABMAT')->insert(['DEL3COD' => '', 'MAT1COD' => 'AG', 'MATCDES' => 'AGUAS DE CONSUMO']);
        $db->table('LABSYC')->insert(['SER3DEL' => '', 'SER3COD' => 'S1', 'CLI3DEL' => '', 'CLI3COD' => 'C00001', 'SYCNPRE' => 80, 'SYCCDTO' => '10%']);
        $db->table('LABPUM')->insert([
            ['DEL3COD' => '', 'CLI3COD' => 'C00001', 'PUM1COD' => 1, 'PUMCDES' => 'Pozo 1', 'PUMBBAJ' => 'F'],
            ['DEL3COD' => '', 'CLI3COD' => 'C00001', 'PUM1COD' => 2, 'PUMCDES' => 'Grifo viejo', 'PUMBBAJ' => 'T'],
        ]);
        $campo = fn (int $cod, string $nombre, string $tdd, array $mas = []) => $mas + [
            'DEL3COD' => '', 'AUT1COD' => $cod, 'AUTCNOM' => $nombre, 'AUTCTIP' => 'O', 'AUTCTDD' => $tdd, 'AUTCFOR' => null,
            'AUTBWEB' => 'T', 'AUTBOBL' => 'F', 'AUTBBAJ' => 'F', 'AUTBCAT' => 'F', 'AUTCPRE' => null, 'AUTNORD' => $cod,
        ];
        $db->table('LABAUT')->insert([
            $campo(1, '', 'X', ['AUTCFOR' => 'OPECTEM']),
            $campo(2, 'Origen del agua', 'S', ['AUTCFOR' => 'Red;Pozo', 'AUTBOBL' => 'T']),
            $campo(3, 'Nota interna', 'T', ['AUTBWEB' => 'F']),
            $campo(4, '', 'X', ['AUTCFOR' => 'OPEDELA']),
            $campo(5, 'Volumen', 'N', ['AUTCPRE' => '=1+1']),
        ]);
        $db->table('LABAYS')->insert(['AUT3DEL' => '', 'AUT3COD' => 2, 'SER3DEL' => '', 'SER3COD' => 'S1']);
        $db->table('LABTEM')->insert([['TEMCVAL' => 'Refrigerada'], ['TEMCVAL' => 'Ambiente']]);
        $db->table('IDICAD')->insert([
            ['CAD1COD' => 'CAM_LABOPEOPECTEM', 'IDI3COD' => 1, 'CADCDES' => 'Temperatura'],
            ['CAD1COD' => 'CAM_LABOPEOPEDELA', 'IDI3COD' => 1, 'CADCDES' => 'Fecha de elaboración'],
        ]);

        // Solicitudes existentes (serie vacía)
        $solicitud = fn (int $cod, string $estado, string $cli, array $mas = []) => $mas + [
            'DEL3COD' => '', 'SOL1SER' => '', 'SOL1COD' => $cod, 'SOLTFEC' => "2026-11-0{$cod} 10:00:00", 'SOLCORI' => 'W',
            'SOLCEST' => $estado, 'SOLCDES' => "Solicitud {$cod}", 'SOLCREF' => null, 'SOLCMOT' => null, 'SOLCDST' => null,
            'SOLCNOI' => 'Nota del laboratorio', 'CLI2DEL' => '', 'CLI2COD' => $cli, 'USU2DEL' => '', 'USU2COD' => 'cliente1',
        ];
        $db->table('LABSOL')->insert([
            $solicitud(1, 'P', 'C00001', ['SOLCREF' => 'REF-1']),
            $solicitud(2, 'A', 'C00001', ['SOLCDST' => 'O']),
            $solicitud(3, 'R', 'C00001', ['SOLCMOT' => 'No hacemos ese análisis']),
            $solicitud(4, 'P', 'C00002'),
        ]);
        foreach ([1, 2, 4] as $cod) {
            $db->table('LABLSO')->insert(['SOL3DEL' => '', 'SOL3SER' => '', 'SOL3COD' => $cod, 'LSO1COD' => 1, 'LSOCTIP' => 'S',
                'SER2DEL' => '', 'SER2COD' => 'S1', 'LSOCDES' => 'Agua de consumo', 'LSONCAN' => 1, 'LSONPRE' => 80, 'LSOCDTO' => '10%']);
            $db->table('LABSOM')->insert(['SOL3DEL' => '', 'SOL3SER' => '', 'SOL3COD' => $cod, 'SOM1COD' => 1, 'LSO2COD' => 1,
                'SOMCIDE' => "Muestra {$cod}", 'SOMBDES' => 'F', 'PUM2COD' => 1,
                'OPE2DEL' => $cod === 2 ? '' : null, 'OPE2SER' => $cod === 2 ? 'A' : null, 'OPE2COD' => $cod === 2 ? 7 : null]);
        }
        $db->table('LABSMA')->insert(['SOL3DEL' => '', 'SOL3SER' => '', 'SOL3COD' => 1, 'SOM3COD' => 1, 'AUT3DEL' => '', 'AUT3COD' => 2, 'SMACVAL' => 'Pozo']);
        $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => 7, 'OPENEST' => 6, 'OPEBANU' => 'F']);
    }

    private function id(array $clave): string
    {
        return rtrim(strtr(base64_encode(json_encode($clave)), '+/', '-_'), '=');
    }

    private function pedido(array $cambios = []): array
    {
        return array_replace([
            'uuid'        => self::UUID,
            'referencia'  => 'Pedido 7',
            'descripcion' => 'Control de diciembre',
            'urgente'     => true,
            'toma'        => 'R',
            'fecha_deseada' => '2026-12-15',
            'franja'      => 'Mañana',
            'direccion'   => 'Calle Mayor 1, 30001 Murcia',
            'punto'       => $this->id(['', 'C00001', 1]),
            'lineas'      => [
                ['servicio' => $this->id(['', 'S1']), 'cantidad' => 2],
                ['servicio' => $this->id(['', 'S2']), 'cantidad' => 1],
            ],
            'muestras'    => [
                ['linea' => 0, 'identificacion' => 'Grifo cocina', 'campos' => [$this->id(['', 2]) => 'Red', $this->id(['', 1]) => 'Refrigerada']],
                ['linea' => 0, 'identificacion' => 'Grifo baño', 'fecha_toma' => '2026-12-14T09:30',
                    'campos' => [$this->id(['', 2]) => 'Pozo', $this->id(['', 4]) => '2026-12-01', $this->id(['', 5]) => '2.5']],
                ['linea' => 1, 'identificacion' => 'Torre'],
            ],
        ], $cambios);
    }

    public function test_el_cliente_ve_sus_solicitudes_con_su_fase_y_por_grupos(): void
    {
        $r = $this->web()->getJson('/api/web/solicitudes')->assertOk();
        $this->assertSame(['3', '2', '1'], array_column($r->json('data'), 'codigo'));
        $this->assertSame(['rechazada', 'terminada', 'pendiente'], array_column($r->json('data'), 'fase'));
        $this->assertSame(72.0, (float) $r->json('data.2.importe'));            // 80 menos el 10 %
        $this->assertArrayNotHasKey('cliente', $r->json('data.0'));             // un solo cliente: sin columna
        $this->assertSame(['pedir' => true], $r->json('puede'));
        $this->assertSame(['total' => 1, 'recibidas' => 1, 'terminadas' => 1], $r->json('data.1.muestras'));

        $grupo = fn (string $g) => array_column($this->web()->getJson('/api/web/solicitudes?grupo='.$g)->json('data'), 'codigo');
        $this->assertSame(['1'], $grupo('en_curso'));
        $this->assertSame(['2'], $grupo('terminadas'));
        $this->assertSame(['3'], $grupo('cerradas'));
        $this->assertSame(['1'], array_column($this->web()->getJson('/api/web/solicitudes?q=REF')->json('data'), 'codigo'));
    }

    public function test_el_listado_trae_lo_que_pide_cada_solicitud_y_se_busca_por_ello(): void
    {
        $db = DB::connection('dynamic');
        foreach ([[2, 'T', 'pH'], [3, 'S', 'Agua de consumo'], [4, 'S', 'Legionella']] as [$n, $tipo, $nombre]) {
            $db->table('LABLSO')->insert(['SOL3DEL' => '', 'SOL3SER' => '', 'SOL3COD' => 1, 'LSO1COD' => $n, 'LSOCTIP' => $tipo,
                'LSOCDES' => $nombre, 'LSONCAN' => 1, 'LSONPRE' => 0]);
        }
        $data = $this->web()->getJson('/api/web/solicitudes')->assertOk()->json('data');
        $this->assertSame(['Agua de consumo', 'pH', 'Legionella'], $data[2]['servicios']);   // en orden y sin repetir
        $this->assertSame([], $data[0]['servicios']);

        $buscar = fn (string $q) => array_column($this->web()->getJson('/api/web/solicitudes?q='.$q)->json('data'), 'codigo');
        $this->assertSame(['1'], $buscar('legionella'));
        $this->assertSame(['2', '1'], $buscar('consumo'));
    }

    public function test_la_ficha_enlaza_el_presupuesto_si_tiene_acceso_a_presupuestos(): void
    {
        $db = DB::connection('dynamic');
        $db->table('FACPRE')->insert(['DEL3COD' => '', 'PRE1SER' => '', 'PRE1COD' => 3, 'PRECEST' => 'E', 'CLI2DEL' => '', 'CLI2COD' => 'C00001']);
        $db->table('LABSOL')->where('SOL1COD', 2)->update(['SOLCDST' => 'P', 'PRE2DEL' => '', 'PRE2SER' => '', 'PRE2COD' => 3]);
        $ficha = fn () => $this->web()->getJson('/api/web/solicitudes/'.$this->id(['', '', 2]))->assertOk();

        // Sin Presupuestos (VEN_PRE con el módulo VEN), solo el código
        $this->assertNotNull($ficha()->json('presupuesto_codigo'));
        $this->assertNull($ficha()->json('presupuesto_enlace'));

        $db->table('ACCMOD')->insert(['MOD1COD' => 'VEN', 'MODBACT' => 'T']);
        $db->table('ACCPYF')->insert(['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'VEN_PRE', 'PYFNACC' => 1 | 4]);
        $f = $ficha();
        $this->assertSame(['id' => $this->id(['', '', 3]), 'codigo' => $f->json('presupuesto_codigo')], $f->json('presupuesto_enlace'));

        // Un presupuesto que no ve (de otro cliente) no se enlaza
        $db->table('FACPRE')->update(['CLI2COD' => 'C00002']);
        $this->assertNull($ficha()->json('presupuesto_enlace'));
    }

    public function test_la_ficha_trae_lineas_muestras_y_enlace_al_analisis_sin_notas_internas(): void
    {
        $f = $this->web()->getJson('/api/web/solicitudes/'.$this->id(['', '', 1]))->assertOk();
        $this->assertSame('REF-1', $f->json('referencia'));
        $this->assertSame(['editar' => true, 'cancelar' => true, 'repetir' => true], $f->json('puede'));
        $this->assertSame(80.0, (float) $f->json('lineas.0.precio'));
        $this->assertSame('Pozo 1', $f->json('muestras_detalle.0.punto_nombre'));
        $this->assertSame('Pozo', $f->json('muestras_detalle.0.campos.'.$this->id(['', 2])));
        $this->assertStringNotContainsString('Nota del laboratorio', $f->getContent());

        $aceptada = $this->web()->getJson('/api/web/solicitudes/'.$this->id(['', '', 2]))->assertOk();
        $this->assertSame(['id' => $this->id(['', 'A', 7]), 'codigo' => 'A-7', 'estado' => 6, 'anulada' => false],
            $aceptada->json('muestras_detalle.0.operacion'));
        $this->assertSame(['editar' => false, 'cancelar' => false, 'repetir' => true], $aceptada->json('puede'));

        // La de otro cliente no existe para él
        $this->web()->getJson('/api/web/solicitudes/'.$this->id(['', '', 4]))->assertNotFound();
    }

    public function test_el_catalogo_trae_categorias_habituales_y_los_campos_de_las_muestras(): void
    {
        // Habituales: lo que más pide en operaciones y solicitudes (S2 en dos operaciones, S1 en sus solicitudes)
        $db = DB::connection('dynamic');
        $db->table('LABOPE')->insert([
            ['DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => 8, 'OPENEST' => 6, 'OPEBANU' => 'F', 'CLI2DEL' => '', 'CLI2COD' => 'C00001'],
            ['DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => 9, 'OPENEST' => 6, 'OPEBANU' => 'F', 'CLI2DEL' => '', 'CLI2COD' => 'C00001'],
        ]);
        foreach ([8, 9] as $ope) {
            $db->table('LABOYS')->insert(['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => $ope, 'SER3DEL' => '', 'SER3COD' => 'S2']);
            $db->table('LABOYS')->insert(['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => $ope, 'SER3DEL' => '', 'SER3COD' => 'S3']);
        }

        $c = $this->web()->getJson('/api/web/solicitudes/catalogo')->assertOk();
        $this->assertSame(3, $c->json('total'));
        $this->assertSame([
            ['id' => $this->id(['', 'AG']), 'nombre' => 'Aguas de consumo', 'total' => 2],
            ['id' => 'sin', 'nombre' => '', 'total' => 1],
        ], $c->json('matrices'));
        // S3 no es visible en la web: no se propone aunque lo pida
        $this->assertSame(['Legionella', 'Agua de consumo'], array_column($c->json('habituales'), 'nombre'));
        $this->assertSame(['precio' => 80.0, 'descuento' => '10%'],
            ['precio' => (float) $c->json('habituales.1.precio'), 'descuento' => $c->json('habituales.1.descuento')]);
        $this->assertTrue($c->json('habituales.0.toma_laboratorio'));
        $this->assertSame('Control analítico completo', $c->json('habituales.1.texto'));

        // Campos: fijos marcados (con su nombre de Veolab) y autodefinibles web; «Origen» solo para S1
        $campos = collect($c->json('campos'))->keyBy('id');
        $this->assertSame(['Temperatura', 'Origen del agua', 'Fecha de elaboración', 'Volumen'], $campos->pluck('nombre')->all());
        $this->assertSame(['Ambiente', 'Refrigerada'], $campos[$this->id(['', 1])]['opciones']);
        $this->assertSame('fecha', $campos[$this->id(['', 4])]['tipo']);
        $this->assertTrue($campos[$this->id(['', 2])]['obligatorio']);
        $this->assertSame('', $campos[$this->id(['', 5])]['predeterminado']);   // fórmula: se deja a la operación
        $this->assertContains($this->id(['', 2]), $c->json('habituales.1.campos'));
        $this->assertNotContains($this->id(['', 2]), $c->json('habituales.0.campos'));

        $this->assertSame([['id' => $this->id(['', 'C00001', 1]), 'nombre' => 'Pozo 1']], $c->json('puntos'));
        $this->assertSame(['contacto' => 'Ana Pérez', 'email' => 'ana@aguas.es', 'telefono' => '600 000 001',
            'direccion' => 'Calle Mayor 1, 30001 Murcia'], $c->json('contacto'));
    }

    public function test_los_servicios_se_buscan_por_texto_categoria_o_id_y_van_por_paginas(): void
    {
        $nombres = fn (string $consulta) => array_column(
            $this->web()->getJson('/api/web/solicitudes/servicios'.$consulta)->assertOk()->json('data'), 'nombre');

        $todos = $this->web()->getJson('/api/web/solicitudes/servicios')->assertOk();
        $this->assertSame(['Agua de consumo', 'Exclusivo', 'Legionella'], array_column($todos->json('data'), 'nombre'));
        $this->assertSame(['pagina' => 1, 'hay_mas' => false, 'total' => 3], $todos->json('meta'));
        $this->assertSame(80.0, (float) $todos->json('data.0.precio'));
        $this->assertSame(30.0, (float) $todos->json('data.1.precio'));
        $this->assertSame([$this->id(['', 'AG']), 'sin'], [$todos->json('data.0.matriz'), $todos->json('data.1.matriz')]);

        $this->assertSame(['Legionella'], $nombres('?q=legio'));
        $this->assertSame(['Agua de consumo'], $nombres('?q=analítico'));   // descripción web
        $this->assertSame(['Agua de consumo', 'Legionella'], $nombres('?matriz='.$this->id(['', 'AG'])));
        $this->assertSame(['Exclusivo'], $nombres('?matriz=sin'));
        $this->assertSame(['Legionella'], $nombres('?ids='.$this->id(['', 'S2']).','.$this->id(['', 'S3'])));
        $this->assertSame([], $nombres('?pagina=2'));
        $this->assertSame(['Legionella'], $nombres('?pagina=2&ids='.$this->id(['', 'S2'])));   // por ids, todos de una vez
    }

    public function test_el_perfil_que_restringe_precios_no_los_ve_pero_se_guardan(): void
    {
        DB::connection('dynamic')->table('ACCPER')->update(['PERBPRE' => 'T']);

        $this->assertArrayNotHasKey('precio', $this->web()->getJson('/api/web/solicitudes/servicios')->json('data.0'));
        $this->assertArrayNotHasKey('importe', $this->web()->getJson('/api/web/solicitudes')->json('data.0'));
        $this->assertStringNotContainsString('precio', $this->web()->getJson('/api/web/solicitudes/'.$this->id(['', '', 1]))->getContent());

        $this->web()->postJson('/api/web/solicitudes', $this->pedido())->assertCreated();
        $this->assertSame(80.0, (float) DB::connection('dynamic')->table('LABLSO')->where('SOL3SER', 'W')->where('LSO1COD', 1)->value('LSONPRE'));
    }

    public function test_el_cliente_pide_analisis_con_sus_muestras_y_se_avisa_al_laboratorio(): void
    {
        $id = $this->web()->postJson('/api/web/solicitudes', $this->pedido())->assertCreated()->json('id');
        $this->assertSame($this->id(['', 'W', 1]), $id);

        $db = DB::connection('dynamic');
        $sol = $db->table('LABSOL')->where('SOL1SER', 'W')->sole();
        $this->assertSame(['W', 'P', 'C00001', 'cliente1', 'Pedido 7', 'R', 'T'],
            [$sol->SOLCORI, $sol->SOLCEST, $sol->CLI2COD, $sol->USU2COD, $sol->SOLCREF, $sol->SOLCTOM, $sol->SOLBURG]);
        $this->assertSame(194.0, (float) $sol->SOLNIMP);                       // 2 × 80 − 10 % + 50
        $this->assertSame(1, (int) $sol->PUM2COD);

        $lineas = $db->table('LABLSO')->where('SOL3SER', 'W')->orderBy('LSO1COD')->get();
        $this->assertSame(['S1', 'S2'], $lineas->pluck('SER2COD')->all());
        $this->assertSame(['Agua de consumo', 'Legionella'], $lineas->pluck('LSOCDES')->all());

        $muestras = $db->table('LABSOM')->where('SOL3SER', 'W')->orderBy('SOM1COD')->get();
        $this->assertSame([1, 1, 2], $muestras->pluck('LSO2COD')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('2026-12-14 09:30:00', $muestras[1]->SOMTTOM);
        $this->assertSame(1, (int) $muestras[0]->PUM2COD);                      // el de la solicitud

        $valores = $db->table('LABSMA')->where('SOL3SER', 'W')->orderBy('SOM3COD')->orderBy('AUT3COD')
            ->get()->map(fn ($v) => $v->SOM3COD.':'.$v->AUT3COD.'='.$v->SMACVAL)->all();
        $this->assertSame(['1:1=Refrigerada', '1:2=Red', '2:2=Pozo', '2:4=01/12/2026', '2:5=2,5'], $valores);

        // Aviso al personal con escritura en LAB_SOL (no a quien la pide)
        $avisos = $db->table('ACCNOT')->where('NOTCTIP', 'L')->orderBy('USU2COD')->get();
        $this->assertSame(['otro1', 'otro2', 'tecnico1'], $avisos->pluck('USU2COD')->all());
        $this->assertSame('Aguas del Norte: Control de diciembre', $avisos[0]->NOTCAVI);
        $this->assertSame(3, $db->table('ACCAVI')->count());

        // El mismo uuid no la duplica
        $this->assertSame($id, $this->web()->postJson('/api/web/solicitudes', $this->pedido())->assertCreated()->json('id'));
        $this->assertSame(1, $db->table('LABSOL')->where('SOL1SER', 'W')->count());
    }

    public function test_al_pedir_se_comprueban_catalogo_toma_muestras_y_obligatorios(): void
    {
        $falla = fn (array $cambios, string $texto) => $this->assertStringContainsString($texto,
            $this->web()->postJson('/api/web/solicitudes', $this->pedido($cambios))->assertStatus(422)->json('message'));

        $falla(['toma' => 'C'], 'la tome el laboratorio');
        $falla(['lineas' => [['servicio' => $this->id(['', 'S3']), 'cantidad' => 1]], 'muestras' => [['linea' => 0]]], 'no está disponible');
        $falla(['lineas' => [['servicio' => $this->id(['', 'S4']), 'cantidad' => 1]], 'muestras' => [['linea' => 0]]], 'no está disponible');
        $falla(['lineas' => [['servicio' => $this->id(['', 'S1']), 'cantidad' => 2]], 'muestras' => [['linea' => 0, 'campos' => [$this->id(['', 2]) => 'Red']]]], 'no coincide');
        $falla(['lineas' => [['servicio' => $this->id(['', 'S1']), 'cantidad' => 1]], 'muestras' => [['linea' => 0]]], 'Falta «Origen del agua»');
        $falla(['punto' => $this->id(['', 'C00001', 2])], 'punto de muestreo');
        // Con código y datos, para que la web lo muestre en su idioma
        $this->web()->postJson('/api/web/solicitudes', $this->pedido(['lineas' => [['servicio' => $this->id(['', 'S1']), 'cantidad' => 1]], 'muestras' => [['linea' => 0]]]))
            ->assertStatus(422)->assertJsonPath('codigo', 'faltaCampo')->assertJsonPath('datos', ['campo' => 'Origen del agua', 'muestra' => 1]);
        $falla(['muestras' => [
            ['linea' => 0, 'campos' => [$this->id(['', 2]) => 'Red', $this->id(['', 5]) => 'mucho']],
            ['linea' => 0, 'campos' => [$this->id(['', 2]) => 'Red']], ['linea' => 1],
        ]], 'número');

        $this->assertSame(0, DB::connection('dynamic')->table('LABSOL')->where('SOL1SER', 'W')->count());
    }

    public function test_el_cliente_modifica_y_cancela_una_solicitud_pendiente(): void
    {
        $id = $this->id(['', '', 1]);
        $this->web()->putJson('/api/web/solicitudes/'.$id, array_diff_key($this->pedido(['referencia' => 'REF-1b']), ['uuid' => 1]))->assertOk();

        $db = DB::connection('dynamic');
        $this->assertSame('REF-1b', $db->table('LABSOL')->where('SOL1COD', 1)->value('SOLCREF'));
        $this->assertSame(3, $db->table('LABSOM')->where('SOL3SER', '')->where('SOL3COD', 1)->count());
        $this->assertSame(1, $db->table('LABSOL')->where('SOL1COD', 1)->value('SOLCORI') === 'W' ? 1 : 0);

        $this->web()->postJson('/api/web/solicitudes/'.$id.'/cancelar', ['motivo' => 'Ya no la necesito'])->assertNoContent();
        $sol = $db->table('LABSOL')->where('SOL1COD', 1)->first();
        $this->assertSame(['C', 'Ya no la necesito', 'cliente1'], [$sol->SOLCEST, $sol->SOLCMOT, $sol->USR2COD]);
        $this->assertNotNull($sol->SOLTDEC);

        // Cancelada (o aceptada) ya no se toca
        $this->web()->postJson('/api/web/solicitudes/'.$id.'/cancelar')->assertStatus(422);
        $this->web()->putJson('/api/web/solicitudes/'.$this->id(['', '', 2]), array_diff_key($this->pedido(), ['uuid' => 1]))->assertStatus(422);
        $this->web()->postJson('/api/web/solicitudes/'.$this->id(['', '', 4]).'/cancelar')->assertNotFound();
    }

    public function test_la_ficha_da_la_proxima_toma_planificada(): void
    {
        $db = DB::connection('dynamic');
        $id = $this->id(['', '', 2]);
        $this->assertNull($this->web()->getJson('/api/web/solicitudes/'.$id)->json('toma_prevista'));

        // Base de Veolab 3, la que tiene fechas anuladas (FEPCEST)
        if (! Schema::connection('dynamic')->hasColumn('ACCPAR', 'PARCVBD')) {
            Schema::connection('dynamic')->table('ACCPAR', fn (Blueprint $t) => $t->string('PARCVBD')->nullable());
        }
        $db->table('ACCPAR')->update(['PARCVBD' => '3.0']);
        VeolabVersion::forget();
        $db->table('LABSOL')->where('SOL1COD', 2)->update(['SOLCDST' => 'T', 'PLO2DEL' => '', 'PLO2COD' => 7]);
        $fecha = fn (int $cod, string $dia, ?string $hecha = null, ?string $estado = null) => [
            'PLO3DEL' => '', 'PLO3COD' => 7, 'FEP1COD' => $cod, 'FEPTINI' => $dia, 'FEPBCOM' => $hecha, 'FEPCEST' => $estado,
        ];
        $db->table('LABFEP')->insert([
            $fecha(1, '2026-12-01 09:00:00', 'T'),          // ya generada
            $fecha(2, '2026-12-03 09:00:00', null, 'N'),    // anulada
            $fecha(3, '2026-12-20 10:30:00'),
            $fecha(4, '2026-12-15 08:00:00', 'F'),
            ['PLO3DEL' => '', 'PLO3COD' => 8, 'FEP1COD' => 1, 'FEPTINI' => '2026-12-02 08:00:00', 'FEPBCOM' => null, 'FEPCEST' => null],
        ]);
        $this->assertSame('2026-12-15T08:00:00', $this->web()->getJson('/api/web/solicitudes/'.$id)->json('toma_prevista'));
        VeolabVersion::forget();
    }

    public function test_un_presupuesto_sigue_el_camino_normal_en_cuanto_tiene_operaciones(): void
    {
        $db = DB::connection('dynamic');
        $db->table('FACPRE')->insert(['DEL3COD' => '', 'PRE1SER' => '', 'PRE1COD' => 3, 'PRECEST' => 'E', 'CLI2DEL' => '', 'CLI2COD' => 'C00001']);
        $db->table('LABSOL')->where('SOL1COD', 2)->update(['SOLCDST' => 'P', 'PRE2DEL' => '', 'PRE2SER' => '', 'PRE2COD' => 3]);
        $db->table('LABSOL')->where('SOL1COD', 1)->update(['SOLCEST' => 'A', 'SOLCDST' => 'P', 'PRE2DEL' => '', 'PRE2SER' => '', 'PRE2COD' => 3]);

        $fases = fn () => array_column($this->web()->getJson('/api/web/solicitudes')->json('data'), 'fase', 'codigo');
        $this->assertSame(['3' => 'rechazada', '2' => 'terminada', '1' => 'presupuesto'], $fases());
        $this->assertSame(['2'], array_column($this->web()->getJson('/api/web/solicitudes?grupo=terminadas')->json('data'), 'codigo'));
    }

    public function test_la_fase_sigue_el_estado_del_presupuesto_como_en_veolab(): void
    {
        // SOL_EstadoDestino: Veolab 3 enseña el estado del presupuesto junto al destino
        $db = DB::connection('dynamic');
        $db->table('FACPRE')->insert(['DEL3COD' => '', 'PRE1SER' => '', 'PRE1COD' => 3, 'PRECEST' => 'E', 'CLI2DEL' => '', 'CLI2COD' => 'C00001']);
        $db->table('LABSOL')->where('SOL1COD', 1)->update(['SOLCEST' => 'A', 'SOLCDST' => 'P', 'PRE2DEL' => '', 'PRE2SER' => '', 'PRE2COD' => 3]);
        $fase = fn () => $this->web()->getJson('/api/web/solicitudes')->json('data.2.fase');
        $grupo = fn (string $g) => array_column($this->web()->getJson('/api/web/solicitudes?grupo='.$g)->json('data'), 'codigo');

        $this->assertSame('presupuesto', $fase());
        foreach (['A' => 'presupuesto_aceptado', 'V' => 'presupuesto_aceptado', 'R' => 'presupuesto_rechazado', 'C' => 'presupuesto_cancelado'] as $estado => $esperada) {
            $db->table('FACPRE')->update(['PRECEST' => $estado]);
            $this->assertSame($esperada, $fase(), $estado);
        }
        // Rechazado o cancelado, la solicitud ya no está en curso
        $this->assertSame(['3', '1'], $grupo('cerradas'));
        $this->assertNotContains('1', $grupo('en_curso'));
        $db->table('FACPRE')->update(['PRECEST' => 'A']);
        $this->assertContains('1', $grupo('en_curso'));

        // Presupuesto borrado (SOL_LiberarDestino deja la solicitud sin él): aceptada
        $db->table('LABSOL')->where('SOL1COD', 1)->update(['PRE2DEL' => null, 'PRE2SER' => null, 'PRE2COD' => null]);
        $this->assertSame('aceptada', $fase());
    }

    public function test_modificar_conserva_los_precios_y_no_se_puede_si_el_laboratorio_la_ajusto(): void
    {
        $db = DB::connection('dynamic');
        $id = $this->id(['', '', 1]);
        $cuerpo = array_diff_key($this->pedido(), ['uuid' => 1]);
        // Precio puesto a mano por el laboratorio: se conserva; lo nuevo (S2) va a tarifa
        // y el nombre que vio el cliente, aunque el servicio se haya renombrado después (Veolab 3 no lo reescribe)
        $db->table('LABLSO')->where('SOL3COD', 1)->update(['LSONPRE' => 60, 'LSOCDTO' => null, 'LSOCDES' => 'Nombre que vio el cliente']);
        $this->web()->putJson('/api/web/solicitudes/'.$id, $cuerpo)->assertOk();
        $lineas = $db->table('LABLSO')->where('SOL3SER', '')->where('SOL3COD', 1)->orderBy('LSO1COD')->get();
        $this->assertSame([60.0, 50.0], $lineas->pluck('LSONPRE')->map(fn ($v) => (float) $v)->all());
        $this->assertSame('Nombre que vio el cliente', $lineas[0]->LSOCDES);
        $this->assertNotSame('Nombre que vio el cliente', $lineas[1]->LSOCDES);
        $this->assertSame(170.0, (float) $db->table('LABSOL')->where('SOL1COD', 1)->value('SOLNIMP'));

        // Con una muestra descartada (o una técnica, o hecha en el laboratorio) ya no: solo cancelar
        $db->table('LABSOM')->where('SOL3COD', 1)->where('SOM1COD', 2)->update(['SOMBDES' => 'T']);
        $this->assertSame(['editar' => false, 'cancelar' => true, 'repetir' => true], $this->web()->getJson('/api/web/solicitudes/'.$id)->json('puede'));
        $this->assertStringContainsString('ajustado', $this->web()->putJson('/api/web/solicitudes/'.$id, $cuerpo)->assertStatus(422)->json('message'));

        $db->table('LABSOM')->where('SOL3COD', 1)->update(['SOMBDES' => 'F']);
        $db->table('LABLSO')->insert(['SOL3DEL' => '', 'SOL3SER' => '', 'SOL3COD' => 1, 'LSO1COD' => 3, 'LSOCTIP' => 'T', 'LSOCDES' => 'Desplazamiento', 'LSONCAN' => 1]);
        $this->assertFalse($this->web()->getJson('/api/web/solicitudes/'.$id)->json('puede.editar'));
        $db->table('LABLSO')->where('LSOCTIP', 'T')->delete();
        $db->table('LABSOL')->where('SOL1COD', 1)->update(['SOLCORI' => 'M']);
        $this->assertFalse($this->web()->getJson('/api/web/solicitudes/'.$id)->json('puede.editar'));
    }

    public function test_al_cancelar_se_borran_los_recordatorios_y_se_avisa_a_quien_la_registro(): void
    {
        $db = DB::connection('dynamic');
        $db->table('LABSOL')->where('SOL1COD', 1)->update(['USU2COD' => 'tecnico1']);   // la registró el laboratorio
        $db->table('ACCNOT')->insert(['DEL3COD' => '', 'NOT1COD' => 50, 'NOTCTIP' => 'T', 'NOTCAVI' => 'Pendiente', 'USU2DEL' => '',
            'USU2COD' => 'otro1', 'SOL2DEL' => '', 'SOL2SER' => '', 'SOL2COD' => 1, 'NOTTFEC' => '2026-11-10 08:00:00']);
        $db->table('ACCAVI')->insert(['DEL3COD' => '', 'AVI1COD' => 50, 'AVICTIP' => 'N', 'USU2DEL' => '', 'USU2COD' => 'otro1', 'NOT2DEL' => '', 'NOT2COD' => 50]);

        $this->web()->postJson('/api/web/solicitudes/'.$this->id(['', '', 1]).'/cancelar', ['motivo' => 'Ya no hace falta'])->assertNoContent();
        $this->assertSame(0, $db->table('ACCNOT')->where('NOTCTIP', 'T')->count());
        $this->assertSame(0, $db->table('ACCAVI')->where('NOT2COD', 50)->count());
        $this->assertSame(['tecnico1', 'Cancelada: Ya no hace falta'],
            [$db->table('ACCNOT')->where('NOTCTIP', 'D')->value('USU2COD'), $db->table('ACCNOT')->where('NOTCTIP', 'D')->value('NOTCAVI')]);
        $this->assertSame('cliente', $this->web()->getJson('/api/web/solicitudes/'.$this->id(['', '', 1]))->json('cancelada_por'));
    }

    public function test_la_decision_del_laboratorio_llega_a_la_campana_del_cliente(): void
    {
        // Aunque no tenga Informes: solo Solicitudes
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'LAB_INF')->update(['PYFNACC' => 0]);
        $this->artisan('veolab:web-avisos')->assertSuccessful();   // la primera vez solo toma la foto
        DB::connection('dynamic')->table('ACCNOT')->insert(['DEL3COD' => '', 'NOT1COD' => 60, 'NOTCTIP' => 'D',
            'NOTCAVI' => 'Rechazada: No hacemos ese análisis', 'USU2DEL' => '', 'USU2COD' => 'cliente1', 'SOL2DEL' => '', 'SOL2SER' => '',
            'SOL2COD' => 3, 'NOTTFEC' => now('Europe/Madrid')->format('Y-m-d H:i:s')]);
        $this->artisan('veolab:web-avisos')->expectsOutputToContain('Avisos nuevos: 1');

        $campana = $this->web()->getJson('/api/web/avisos')->assertOk()->json();
        $this->assertSame(1, $campana['pendientes']);
        $this->assertSame(['solicitud', $this->id(['', '', 3]), '3', 'R', 'rechazada'],
            [$campana['data'][0]['tipo'], $campana['data'][0]['solicitud'], $campana['data'][0]['codigo'], $campana['data'][0]['estado'],
                $campana['data'][0]['fase']]);

        // Abrir la solicitud deja el aviso leído
        $this->web()->getJson('/api/web/solicitudes/'.$this->id(['', '', 3]))->assertOk();
        $this->assertSame(0, $this->web()->getJson('/api/web/avisos')->json('pendientes'));
    }

    public function test_un_id_manipulado_no_da_error_del_servidor(): void
    {
        $raro = rtrim(strtr(base64_encode(json_encode([['x'], 'S1'])), '+/', '-_'), '=');
        $this->web()->getJson('/api/web/solicitudes/servicios?ids='.$raro)->assertOk()->assertJsonPath('data', []);
        $this->web()->getJson('/api/web/solicitudes/catalogo?cliente='.$raro)->assertNotFound();
    }

    public function test_un_cliente_principal_ve_y_pide_para_sus_subclientes(): void
    {
        DB::connection('dynamic')->table('SINCLI')->where('CLI1COD', 'C00002')->update(['CLI2DEL' => '', 'CLI2COD' => 'C00001']);

        $r = $this->web()->getJson('/api/web/solicitudes')->assertOk();
        $this->assertSame(['4', '3', '2', '1'], array_column($r->json('data'), 'codigo'));
        $this->assertSame('Bodegas Sur', $r->json('data.0.cliente'));

        $c = $this->web()->getJson('/api/web/solicitudes/catalogo?cliente='.$this->id(['', 'C00002']))->assertOk();
        $this->assertSame(['Aguas del Norte', 'Bodegas Sur'], array_column($c->json('clientes'), 'nombre'));
        $this->assertSame([], $c->json('puntos'));
        $s = $this->web()->getJson('/api/web/solicitudes/servicios?cliente='.$this->id(['', 'C00002']))->assertOk();
        $this->assertSame(100.0, (float) $s->json('data.0.precio'));     // sin precio especial para el subcliente
        $this->assertSame(['Agua de consumo', 'Legionella'], array_column($s->json('data'), 'nombre'));

        $this->web()->getJson('/api/web/solicitudes/catalogo?cliente='.$this->id(['', 'C00009']))->assertNotFound();
    }

    public function test_el_personal_consulta_las_de_todos_los_clientes_pero_no_pide(): void
    {
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();

        $r = $this->web()->getJson('/api/web/solicitudes')->assertOk();
        $this->assertSame(['4', '3', '2', '1'], array_column($r->json('data'), 'codigo'));
        $this->assertSame('Bodegas Sur', $r->json('data.0.cliente'));
        $this->assertSame(['pedir' => false], $r->json('puede'));
        $this->web()->getJson('/api/web/solicitudes/catalogo')->assertForbidden();
        $this->web()->getJson('/api/web/solicitudes/servicios')->assertForbidden();
        $this->assertSame(['editar' => false, 'cancelar' => false, 'repetir' => false],
            $this->web()->getJson('/api/web/solicitudes/'.$this->id(['', '', 1]))->json('puede'));

        // Con clientes asociados, solo los suyos
        DB::connection('dynamic')->table('ACCUSU')->where('USU1COD', 'tecnico1')->update(['EMP2DEL' => '', 'EMP2COD' => 3]);
        DB::connection('dynamic')->table('GRHCLI')->insert(['EMP3DEL' => '', 'EMP3COD' => 3, 'CLI3DEL' => '', 'CLI3COD' => 'C00002']);
        $this->assertSame(['4'], array_column($this->web()->getJson('/api/web/solicitudes')->json('data'), 'codigo'));
    }

    public function test_los_cambios_quedan_en_el_registro_de_cambios_de_veolab(): void
    {
        DB::connection('dynamic')->table('ACCPAR')->update(['PARNAUN' => 3]);
        \App\Support\VeolabAudit::reset();

        $this->web()->postJson('/api/web/solicitudes', $this->pedido())->assertCreated();
        $this->web()->postJson('/api/web/solicitudes/'.$this->id(['', 'W', 1]).'/cancelar')->assertNoContent();

        $sucesos = DB::connection('dynamic')->table('ACCAUD')->orderBy('AUD1COD')->get();
        $this->assertSame(['I|LABSOL|W-1|', 'C|LABSOL|W-1|LABSOLSOLCEST'],
            $sucesos->map(fn ($a) => "{$a->AUDCTIP}|{$a->AUDCTAB}|{$a->AUDCFIL}|{$a->AUDCCAM}")->all());
        $this->assertNotNull($sucesos[0]->SES2COD);
    }

    public function test_sin_el_modulo_de_solicitudes_no_hay_acceso(): void
    {
        DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'SOL')->update(['MODBACT' => 'F']);
        $this->web()->getJson('/api/web/solicitudes')->assertForbidden();
    }
}
