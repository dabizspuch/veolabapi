<?php

namespace Tests\Feature;

use App\Http\Controllers\DocumentoController;
use App\Http\Controllers\OperacionController;
use App\Http\Controllers\ResultadoController;
use App\Support\VeolabAuthorizations;
use App\Support\VeolabEsquema;
use App\Support\VeolabLicense;
use App\Support\VeolabVersion;
use App\Support\VeolabStock;
use App\Support\VeolabWebInformes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Muestreo de Veolab Web (/api/web/muestreo). Hoy es el 9-12-2026.
 *
 * tecnico1 es el empleado 7 (Marta). Su ruta de hoy: la recogida 5 en Aguas del Norte (C00001)
 * con la fecha 1 de la planificación 10 y una muestra no programada (operación 3), y una muestra
 * suelta en Bodegas Sur (C00002): la fecha 1 de la planificación 20, cuyo recolector es el de la
 * planificación. La planificación 30 es de otro técnico (8) y la 40 es de mañana.
 * La toma real (generar la operación) se prueba contra una base de Veolab: aquí, ruta, permisos,
 * «no se pudo tomar» y los datos de la visita.
 */
class WebMuestreoTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->prepararLaboratorioWeb();
        VeolabLicense::fijar(DB::connection('dynamic')->getDatabaseName(), VeolabLicense::EMPRESARIAL, 5);
        $this->crearTablasMuestreo();
    }

    protected function tearDown(): void
    {
        VeolabVersion::forget();
        VeolabLicense::fijar(null);
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function crearTablasMuestreo(): void
    {
        $tablas = [
            'LABRCG' => ['s' => ['DEL3COD', 'RCG1SER', 'CLI2DEL', 'CLI2COD', 'EMP2DEL', 'PGM2DEL', 'RCGCEST', 'RCGCFIR', 'RCGCLAT', 'RCGCLNG', 'RCGCOBS'],
                'i' => ['RCG1COD', 'EMP2COD', 'PGM2COD', 'RCGNORD'], 'd' => ['RCGDFEC', 'RCGTLLE', 'RCGTSAL']],
            'LABFEP' => ['s' => ['PLO3DEL', 'FEPBCOM', 'FEPCEST', 'FEPCMOT', 'FEPCOBS', 'EMP2DEL', 'RCG2DEL', 'RCG2SER'],
                'i' => ['PLO3COD', 'FEP1COD', 'FEPNORD', 'EMP2COD', 'RCG2COD'], 'd' => ['FEPTINI', 'FEPTREA']],
            'LABPLO' => ['s' => ['DEL3COD', 'PLOCDES', 'PLOCLUR', 'PLOCREF', 'CLI2DEL', 'CLI2COD', 'EMP2DEL'],
                'i' => ['PLO1COD', 'PUM2COD', 'EMP2COD']],
            'LABOPE' => ['s' => ['DEL3COD', 'OPE1SER', 'OPECDES', 'OPECREF', 'OPECLUR', 'OPEBANU', 'OPECINF', 'OPECUUI', 'CLI2DEL', 'CLI2COD',
                'PLO2DEL', 'EMP2DEL', 'RCG2DEL', 'RCG2SER'],
                'i' => ['OPE1COD', 'OPENEST', 'PUM2COD', 'PLO2COD', 'FEP2COD', 'EMP2COD', 'RCG2COD'], 'd' => ['OPETREC']],
            'LABPYS' => ['s' => ['PLO3DEL', 'SER3DEL', 'SER3COD'], 'i' => ['PLO3COD', 'PYSNPOS']],
            'LABOYS' => ['s' => ['OPE3DEL', 'OPE3SER', 'SER3DEL', 'SER3COD'], 'i' => ['OPE3COD', 'OYSNPOS']],
            'LABSER' => ['s' => ['DEL3COD', 'SER1COD', 'SERCNOM'], 'i' => []],
            'LABPUM' => ['s' => ['DEL3COD', 'CLI3COD', 'PUMCDES', 'PUMCUBI', 'PUMCLAT', 'PUMCLON', 'PUMBBAJ', 'PUMBCAT'], 'i' => ['PUM1COD']],
            'SINCLI' => ['s' => ['DEL3COD', 'CLI1COD', 'CLICNOM', 'CLICDI1', 'CLICPO1', 'CLICPR1', 'CLICTEL', 'CLICMOV', 'CLICPEC'], 'i' => []],
            'GRHEMP' => ['s' => ['DEL3COD', 'EMPCNOM', 'EMPBBAJ'], 'i' => ['EMP1COD']],
            'GRHCLI' => ['s' => ['EMP3DEL', 'CLI3DEL', 'CLI3COD'], 'i' => ['EMP3COD']],
            'LABMOT' => ['s' => ['DEL3COD', 'MOTCVAL'], 'i' => ['MOT1COD']],
            'ACCCFC' => ['s' => ['CFCCNOM'], 'i' => []],
            'LABTEC' => ['s' => ['DEL3COD', 'TEC1COD', 'TECCNOM', 'TECCUNI', 'TECBCAM'], 'i' => []],
            'LABPYT' => ['s' => ['PLO3DEL', 'TEC3DEL', 'TEC3COD'], 'i' => ['PLO3COD', 'PYTNORD']],
            'LABCOT' => ['s' => ['TEC3DEL', 'TEC3COD', 'COTCTIP', 'COTCSEL', 'COTCFOM', 'COTBEDI', 'COTBACT'], 'i' => ['COT1COD']],
            'LABRES' => ['s' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'RESCNOM', 'RESCUNI'], 'i' => ['OPE3COD', 'RESNORD']],
            'LABCOR' => ['s' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'CORCVAL'], 'i' => ['OPE3COD', 'COR1COD']],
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
            });
        }
        Schema::connection('dynamic')->table('ACCPAR', fn (Blueprint $t) => $t->string('PARCVBD')->nullable());

        $db = DB::connection('dynamic');
        $db->table('ACCPAR')->update(['PARCVBD' => '3.0']);
        VeolabVersion::forget();
        $db->table('ACCUSU')->where('USU1COD', 'tecnico1')->update(['EMP2DEL' => '', 'EMP2COD' => 7]);
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_MUE')->update(['PYFNACC' => 3]);
        $db->table('GRHEMP')->insert([
            ['DEL3COD' => '', 'EMP1COD' => 7, 'EMPCNOM' => 'Marta', 'EMPBBAJ' => 'F'],
            ['DEL3COD' => '', 'EMP1COD' => 8, 'EMPCNOM' => 'Luis', 'EMPBBAJ' => 'F'],
        ]);
        $db->table('SINCLI')->insert([
            ['DEL3COD' => '', 'CLI1COD' => 'C00001', 'CLICNOM' => 'Aguas del Norte', 'CLICDI1' => 'Rúa Nova 1', 'CLICPO1' => 'Lugo', 'CLICPR1' => 'Lugo',
                'CLICTEL' => '982 000 000', 'CLICMOV' => null, 'CLICPEC' => 'Ana'],
            ['DEL3COD' => '', 'CLI1COD' => 'C00002', 'CLICNOM' => 'Bodegas Sur', 'CLICDI1' => null, 'CLICPO1' => null, 'CLICPR1' => null,
                'CLICTEL' => null, 'CLICMOV' => null, 'CLICPEC' => null],
        ]);
        $db->table('LABPUM')->insert(['DEL3COD' => '', 'CLI3COD' => 'C00001', 'PUM1COD' => 1, 'PUMCDES' => 'Depósito',
            'PUMCLAT' => '43,0100', 'PUMCLON' => '-7.5560', 'PUMBBAJ' => 'F']);
        $db->table('LABSER')->insert(['DEL3COD' => '', 'SER1COD' => 'S1', 'SERCNOM' => 'Control de grifo']);
        $db->table('LABMOT')->insert([['DEL3COD' => '', 'MOT1COD' => 1, 'MOTCVAL' => 'Cerrado'], ['DEL3COD' => '', 'MOT1COD' => 2, 'MOTCVAL' => 'Sin acceso']]);
        $db->table('LABRCG')->insert(['DEL3COD' => '', 'RCG1SER' => '', 'RCG1COD' => 5, 'RCGDFEC' => '2026-12-09 00:00:00',
            'CLI2DEL' => '', 'CLI2COD' => 'C00001', 'EMP2DEL' => '', 'EMP2COD' => 7, 'RCGNORD' => 1]);
        $plan = fn (int $cod, string $cli, int $emp, string $des, int $pum = 0) => ['DEL3COD' => '', 'PLO1COD' => $cod,
            'PLOCDES' => $des, 'CLI2DEL' => '', 'CLI2COD' => $cli, 'EMP2DEL' => '', 'EMP2COD' => $emp, 'PUM2COD' => $pum];
        $db->table('LABPLO')->insert([
            $plan(10, 'C00001', 8, 'Red de abastecimiento', 1), $plan(20, 'C00002', 7, 'Vino del depósito 3'),
            $plan(30, 'C00002', 8, 'Otra cosa'), $plan(40, 'C00002', 7, 'Mañana'),
        ]);
        $db->table('LABPYS')->insert(['PLO3DEL' => '', 'PLO3COD' => 10, 'SER3DEL' => '', 'SER3COD' => 'S1', 'PYSNPOS' => 1]);
        $fecha = fn (int $plo, string $cuando, array $mas = []) => $mas + ['PLO3DEL' => '', 'PLO3COD' => $plo, 'FEP1COD' => 1,
            'FEPTINI' => $cuando, 'FEPBCOM' => 'F', 'FEPCEST' => null, 'EMP2DEL' => null, 'EMP2COD' => null,
            'RCG2DEL' => null, 'RCG2SER' => null, 'RCG2COD' => null];
        $db->table('LABFEP')->insert([
            // En la recogida 5: el recolector es el de la recogida, aunque el de la planificación sea otro
            $fecha(10, '2026-12-09 08:00:00', ['EMP2DEL' => '', 'EMP2COD' => 7, 'RCG2DEL' => '', 'RCG2SER' => '', 'RCG2COD' => 5]),
            $fecha(20, '2026-12-09 12:30:00'),
            $fecha(30, '2026-12-09 09:00:00'),
            $fecha(40, '2026-12-10 09:00:00'),
        ]);
        $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => 3, 'OPECDES' => 'Fuente del patio',
            'OPENEST' => 0, 'OPEBANU' => 'F', 'CLI2DEL' => '', 'CLI2COD' => 'C00001', 'RCG2DEL' => '', 'RCG2SER' => '', 'RCG2COD' => 5]);
    }

    private function entrarTecnico()
    {
        return $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1']);
    }

    public function test_un_cliente_no_tiene_muestreo(): void
    {
        $this->entrar()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertForbidden();
    }

    public function test_un_usuario_otro_tiene_muestreo_como_el_personal(): void
    {
        DB::connection('dynamic')->table('ACCUSU')->where('USUNTIP', 0)->update(['USUNTIP' => 2]);
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertOk()->assertJsonPath('empleado.nombre', 'Marta');
    }

    public function test_sin_permiso_de_muestreo_no_entra(): void
    {
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'LAB_MUE')->update(['PYFNACC' => 0]);
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertForbidden();
    }

    public function test_inicio_con_el_tecnico_y_los_motivos(): void
    {
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertOk()
            ->assertJsonPath('empleado.nombre', 'Marta')
            ->assertJsonPath('organiza', false)
            ->assertJsonPath('escribe', true)
            ->assertJsonPath('geoposicion', false)
            ->assertJsonPath('motivos', ['Cerrado', 'Sin acceso'])
            ->assertJsonPath('recolectores', []);
    }

    public function test_la_ruta_del_dia(): void
    {
        $this->entrarTecnico()->assertOk();
        $ruta = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->assertOk()->json();

        $this->assertSame('Marta', $ruta['empleado']['nombre']);
        $this->assertCount(2, $ruta['visitas']);
        [$recogida, $suelta] = $ruta['visitas'];
        $this->assertSame('recogida', $recogida['tipo']);
        $this->assertSame('Aguas del Norte', $recogida['cliente']['nombre']);
        $this->assertSame('Rúa Nova 1, Lugo', $recogida['cliente']['direccion']);
        $this->assertSame(['total' => 2, 'tomadas' => 0, 'no_tomadas' => 0], $recogida['resumen']);
        $this->assertArrayNotHasKey('muestras', $recogida);
        $this->assertSame('cliente', $suelta['tipo']);
        $this->assertSame('Bodegas Sur', $suelta['cliente']['nombre']);
        $this->assertSame(1, $suelta['resumen']['total']);

        // Mañana, solo la planificación 40
        $manana = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-10')->assertOk()->json('visitas');
        $this->assertCount(1, $manana);
    }

    public function test_una_toma_suelta_sale_con_su_cliente_ese_dia(): void
    {
        // Una nueva toma de Marta (7) para Bodegas Sur, sin recogida ni planificación
        DB::connection('dynamic')->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => 8, 'OPECDES' => 'Depósito nuevo',
            'OPENEST' => 0, 'OPEBANU' => 'F', 'CLI2DEL' => '', 'CLI2COD' => 'C00002', 'EMP2DEL' => '', 'EMP2COD' => 7,
            'OPETREC' => '2026-12-09 10:15:00']);
        $this->entrarTecnico()->assertOk();

        $visitas = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->assertOk()->json('visitas');
        $this->assertCount(2, $visitas);
        $this->assertSame(['total' => 2, 'tomadas' => 1, 'no_tomadas' => 0], $visitas[1]['resumen']);
        $muestras = $this->web()->getJson('/api/web/muestreo/visitas/'.$visitas[1]['id'])->assertOk()->json('muestras');
        $this->assertSame(['Depósito nuevo', 'tomada'], [$muestras[1]['descripcion'], $muestras[1]['estado']]);

        // Otro día no sale
        $this->assertCount(1, $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-10')->json('visitas'));
    }

    public function test_la_semana(): void
    {
        $this->entrarTecnico()->assertOk();
        $semana = $this->web()->getJson('/api/web/muestreo/semana?fecha=2026-12-08')->assertOk()->json();

        $this->assertCount(7, $semana['dias']);
        $this->assertSame(['2026-12-08', '2026-12-09', '2026-12-10'], array_column(array_slice($semana['dias'], 0, 3), 'fecha'));
        $this->assertSame([0, 2, 1], array_map(fn ($d) => count($d['visitas']), array_slice($semana['dias'], 0, 3)));
        $this->assertArrayNotHasKey('muestras', $semana['dias'][1]['visitas'][0]);
    }

    public function test_la_semana_lee_todos_los_dias_a_la_vez_y_coincide_con_la_ruta_de_cada_dia(): void
    {
        $this->masRecogidas();
        $this->entrarTecnico()->assertOk();

        $conexion = DB::connection('dynamic');
        $conexion->flushQueryLog();
        $conexion->enableQueryLog();
        $semana = $this->web()->getJson('/api/web/muestreo/semana?fecha=2026-12-08')->assertOk()->json();
        $consultas = count($conexion->getQueryLog());
        $conexion->disableQueryLog();

        $resumenes = array_map(fn ($d) => array_map(fn ($v) => [$v['tipo'], $v['codigo'], $v['resumen']], $d['visitas']), $semana['dias']);
        $resumen = fn (int $total, int $tomadas, int $no) => ['total' => $total, 'tomadas' => $tomadas, 'no_tomadas' => $no];
        $this->assertSame([
            [],
            [['recogida', '5', $resumen(2, 0, 0)], ['recogida', 'A-6', $resumen(3, 0, 1)], ['cliente', null, $resumen(1, 0, 0)]],
            [['cliente', null, $resumen(1, 0, 0)]],
            [['recogida', '8', $resumen(1, 1, 0)], ['recogida', '7', $resumen(2, 1, 1)]],
            [['cliente', null, $resumen(2, 1, 0)]],
            [['cliente', null, $resumen(2, 1, 1)], ['cliente', null, $resumen(1, 1, 0)]],
            [['recogida', '11', $resumen(1, 0, 0)]],
        ], $resumenes);
        // Cada día, lo mismo que su ruta
        foreach ($semana['dias'] as $dia) {
            $this->assertSame($dia['visitas'], $this->web()->getJson('/api/web/muestreo/ruta?fecha='.$dia['fecha'])->json('visitas'));
        }
        // Las mismas consultas haya las recogidas que haya: no una tanda por recogida ni por día
        $this->assertLessThan(40, $consultas);   // día a día y recogida a recogida eran más de 80
    }

    /**
     * Más recogidas de Marta en la semana: con serie y sin orden (6), dos el 11 en orden inverso a
     * su hora (8 y 7), una anulada (9), una de Luis (10) y una al final del último día (11); con
     * fechas anuladas, operaciones tomadas, anuladas y generadas desde la planificación, y tomas
     * sueltas en otros días.
     */
    private function masRecogidas(): void
    {
        $db = DB::connection('dynamic');
        $rcg = fn (int $cod, string $ser, string $fec, ?int $ord, int $emp = 7, ?string $est = null, string $cli = 'C00002') => ['DEL3COD' => '',
            'RCG1SER' => $ser, 'RCG1COD' => $cod, 'RCGDFEC' => $fec, 'CLI2DEL' => '', 'CLI2COD' => $cli, 'EMP2DEL' => '', 'EMP2COD' => $emp,
            'RCGNORD' => $ord, 'RCGCEST' => $est];
        $db->table('LABRCG')->insert([
            $rcg(6, 'A', '2026-12-09 07:00:00', null), $rcg(7, '', '2026-12-11 10:00:00', 2),
            $rcg(8, '', '2026-12-11 09:00:00', 1, 7, null, 'C00001'), $rcg(9, '', '2026-12-12 09:00:00', 1, 7, 'A'),
            $rcg(10, '', '2026-12-09 09:00:00', 0, 8), $rcg(11, '', '2026-12-14 23:59:59', null),
        ]);
        $fep = fn (int $plo, int $fep, string $cuando, array $mas = []) => $mas + ['PLO3DEL' => '', 'PLO3COD' => $plo, 'FEP1COD' => $fep,
            'FEPTINI' => $cuando, 'FEPBCOM' => 'F', 'FEPCEST' => null, 'FEPCMOT' => null, 'FEPNORD' => null, 'EMP2DEL' => null,
            'EMP2COD' => null, 'RCG2DEL' => null, 'RCG2SER' => null, 'RCG2COD' => null];
        $db->table('LABFEP')->insert([
            $fep(20, 2, '2026-12-11 08:00:00', ['FEPCEST' => 'N', 'FEPCMOT' => 'Cerrado', 'RCG2DEL' => '', 'RCG2SER' => '', 'RCG2COD' => 7]),
            $fep(40, 2, '2026-12-09 11:00:00', ['RCG2DEL' => '', 'RCG2SER' => 'A', 'RCG2COD' => 6, 'FEPNORD' => 2]),
            $fep(40, 3, '2026-12-09 10:00:00', ['RCG2DEL' => '', 'RCG2SER' => 'A', 'RCG2COD' => 6, 'FEPNORD' => 1]),
            $fep(20, 3, '2026-12-12 09:00:00'),
            $fep(20, 4, '2026-12-12 08:00:00', ['FEPNORD' => 1]),
            $fep(10, 2, '2026-12-11 07:00:00', ['RCG2DEL' => '', 'RCG2COD' => 8]),
            $fep(10, 3, '2026-12-13 07:00:00', ['EMP2DEL' => '', 'EMP2COD' => 7, 'FEPCEST' => 'N']),
            $fep(30, 2, '2026-12-14 07:00:00', ['RCG2DEL' => '', 'RCG2SER' => '', 'RCG2COD' => 11]),
        ]);
        $op = fn (int $cod, array $mas) => $mas + ['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => $cod, 'OPECDES' => "Toma {$cod}",
            'OPENEST' => 0, 'OPEBANU' => 'F', 'CLI2DEL' => '', 'CLI2COD' => 'C00002', 'RCG2DEL' => null, 'RCG2SER' => null, 'RCG2COD' => null,
            'PLO2DEL' => null, 'PLO2COD' => null, 'FEP2COD' => null, 'EMP2DEL' => null, 'EMP2COD' => null, 'OPETREC' => null];
        $db->table('LABOPE')->insert([
            $op(20, ['RCG2DEL' => '', 'RCG2SER' => 'A', 'RCG2COD' => 6, 'OPEBANU' => 'T']),
            $op(21, ['RCG2DEL' => '', 'RCG2SER' => '', 'RCG2COD' => 7, 'OPENEST' => 1]),
            $op(22, ['PLO2DEL' => '', 'PLO2COD' => 10, 'FEP2COD' => 2, 'OPENEST' => 1, 'RCG2DEL' => '', 'RCG2COD' => 8]),
            $op(23, ['EMP2DEL' => '', 'EMP2COD' => 7, 'OPETREC' => '2026-12-13 10:00:00', 'CLI2COD' => 'C00001']),
            $op(24, ['EMP2DEL' => '', 'EMP2COD' => 7, 'OPETREC' => '2026-12-13 09:00:00']),
            $op(25, ['PLO2DEL' => '', 'PLO2COD' => 20, 'FEP2COD' => 3, 'OPETREC' => '2026-12-12 09:30:00']),
        ]);
        $db->table('LABOYS')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 21, 'SER3DEL' => '', 'SER3COD' => 'S1', 'OYSNPOS' => 1]);
    }

    public function test_una_visita_con_sus_muestras(): void
    {
        $this->entrarTecnico()->assertOk();
        $id = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.0.id');
        $visita = $this->web()->getJson('/api/web/muestreo/visitas/'.$id)->assertOk()->json();

        $this->assertCount(2, $visita['muestras']);
        [$prevista, $otra] = $visita['muestras'];
        $this->assertSame('prevista', $prevista['tipo']);
        $this->assertSame('Red de abastecimiento', $prevista['descripcion']);
        $this->assertSame('08:00', $prevista['hora']);
        $this->assertSame(['Control de grifo'], $prevista['servicios']);
        $this->assertSame(['nombre' => 'Depósito', 'ubicacion' => null, 'latitud' => 43.01, 'longitud' => -7.556], $prevista['punto']);
        $this->assertSame('pendiente', $prevista['estado']);
        $this->assertSame('no_programada', $otra['tipo']);
        $this->assertSame('Fuente del patio', $otra['descripcion']);
    }

    public function test_no_ve_la_visita_de_otro(): void
    {
        $this->entrarTecnico()->assertOk();
        $ajena = VeolabWebInformes::id(['C', '', 8, '', 'C00002', '2026-12-09']);
        $this->web()->getJson('/api/web/muestreo/visitas/'.$ajena)->assertNotFound();
        $this->web()->getJson('/api/web/muestreo/visitas/basura')->assertNotFound();
        // Ni la ruta de otro sin organizar
        $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09&empleado='.VeolabWebInformes::id(['', 8]))->assertNotFound();
    }

    public function test_quien_organiza_ve_la_ruta_de_otro(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert(['MOD1COD' => 'PLA', 'MODBACT' => 'T']);
        $db->table('ACCPYF')->insert(['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_PLA', 'PYFNACC' => 3]);
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertOk()->assertJsonPath('organiza', true)->assertJsonCount(2, 'recolectores');
        $ruta = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09&empleado='.VeolabWebInformes::id(['', 8]))->assertOk();
        $ruta->assertJsonPath('empleado.nombre', 'Luis')->assertJsonCount(1, 'visitas');
    }

    /**
     * Organizar: Marta (7) organiza. Sin asignar hoy: la recogida 12 de Bodegas Sur sin recolector y
     * la fecha 1 de la planificación 50 (Aguas del Norte, sin recolector ni en la fecha ni en la
     * planificación). Luis (8) tiene su muestra suelta de la planificación 30.
     */
    private function organiza(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert(['MOD1COD' => 'PLA', 'MODBACT' => 'T']);
        $db->table('ACCPYF')->insert(['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_PLA', 'PYFNACC' => 3]);
        $db->table('LABRCG')->insert(['DEL3COD' => '', 'RCG1SER' => '', 'RCG1COD' => 12, 'RCGDFEC' => '2026-12-09 00:00:00',
            'CLI2DEL' => '', 'CLI2COD' => 'C00002', 'EMP2DEL' => null, 'EMP2COD' => null]);
        $db->table('LABPLO')->insert(['DEL3COD' => '', 'PLO1COD' => 50, 'PLOCDES' => 'Sin nadie', 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
            'EMP2DEL' => null, 'EMP2COD' => null, 'PUM2COD' => 0]);
        $db->table('LABFEP')->insert(['PLO3DEL' => '', 'PLO3COD' => 50, 'FEP1COD' => 1, 'FEPTINI' => '2026-12-09 11:00:00', 'FEPBCOM' => 'F']);
    }

    private function columnas(string $fecha = '2026-12-09'): array
    {
        return array_map(fn ($c) => [$c['recolector']['nombre'] ?? null,
            array_map(fn ($v) => [$v['tipo'], $v['codigo'], $v['cliente']['codigo']], $c['visitas'])],
            $this->web()->getJson('/api/web/muestreo/organizar?fecha='.$fecha)->assertOk()->json('columnas'));
    }

    public function test_organizar_el_dia_con_lo_que_esta_sin_asignar(): void
    {
        $this->organiza();
        $this->entrarTecnico()->assertOk();

        $this->assertSame([
            [null, [['recogida', '12', 'C00002'], ['cliente', null, 'C00001']]],
            ['Luis', [['cliente', null, 'C00002']]],
            ['Marta', [['recogida', '5', 'C00001'], ['cliente', null, 'C00002']]],
        ], $this->columnas());
        // Para el mapa, la posición del primer punto de muestreo con coordenadas; sin ninguno, null
        $dia = $this->web()->getJson('/api/web/muestreo/organizar?fecha=2026-12-09');
        $dia->assertJsonPath('columnas.2.visitas.0.posicion', ['latitud' => 43.01, 'longitud' => -7.556])
            ->assertJsonPath('columnas.0.visitas.0.posicion', null);
        // Lo sin asignar se abre como cualquier visita
        $suelta = $this->web()->getJson('/api/web/muestreo/organizar?fecha=2026-12-09')->json('columnas.0.visitas.1.id');
        $this->web()->getJson('/api/web/muestreo/visitas/'.$suelta)->assertOk()->assertJsonPath('muestras.0.descripcion', 'Sin nadie');
        // Y sigue sin salir en la ruta de nadie
        $this->assertCount(2, $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas'));
    }

    public function test_sin_planificador_no_organiza(): void
    {
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo/organizar?fecha=2026-12-09')->assertForbidden();
        $id = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.0.id');
        $this->web()->postJson('/api/web/muestreo/organizar/mover', ['visita' => $id, 'fecha' => '2026-12-10',
            'recolector' => VeolabWebInformes::id(['', 8]), 'posicion' => 0])->assertNotFound();
    }

    public function test_una_visita_suelta_se_convierte_en_recogida_al_asignarla(): void
    {
        $this->organiza();
        $this->entrarTecnico()->assertOk();
        $suelta = $this->web()->getJson('/api/web/muestreo/organizar?fecha=2026-12-09')->json('columnas.0.visitas.1.id');

        // A Marta, la primera de su ruta
        $nueva = $this->web()->postJson('/api/web/muestreo/organizar/mover', ['visita' => $suelta, 'fecha' => '2026-12-09',
            'recolector' => VeolabWebInformes::id(['', 7]), 'posicion' => 0])->assertOk()->json('visita');
        $this->assertSame([
            [null, [['recogida', '12', 'C00002']]],
            ['Luis', [['cliente', null, 'C00002']]],
            ['Marta', [['recogida', '13', 'C00001'], ['recogida', '5', 'C00001'], ['cliente', null, 'C00002']]],
        ], $this->columnas());
        $this->assertSame(VeolabWebInformes::id(['R', '', '', 13]), $nueva);
        $db = DB::connection('dynamic');
        $this->assertSame([1, 2], $db->table('LABRCG')->whereIn('RCG1COD', [13, 5])->orderBy('RCGNORD')->pluck('RCGNORD')
            ->map(fn ($o) => (int) $o)->all());
        $fecha = $db->table('LABFEP')->where('PLO3COD', 50)->first();
        $this->assertSame([13, 7], [(int) $fecha->RCG2COD, (int) $fecha->EMP2COD]);

        // Bajarla al final de la ruta: detrás de las recogidas, aunque se pida más allá
        $this->web()->postJson('/api/web/muestreo/organizar/mover', ['visita' => $nueva, 'fecha' => '2026-12-09',
            'recolector' => VeolabWebInformes::id(['', 7]), 'posicion' => 9])->assertOk();
        $this->assertSame(['5', '13'], array_column(array_slice($this->columnas()[2][1], 0, 2), 1));
    }

    public function test_mover_exige_escribir_en_el_planificador_no_en_muestreo(): void
    {
        $this->organiza();
        $db = DB::connection('dynamic');
        $mover = fn () => $this->web()->postJson('/api/web/muestreo/organizar/mover', ['visita' => VeolabWebInformes::id(['R', '', '', 5]),
            'fecha' => '2026-12-09', 'recolector' => VeolabWebInformes::id(['', 7]), 'posicion' => 0]);

        // Planificador de solo lectura (1 = acceso): ve el tablero, pero no mueve
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_PLA')->update(['PYFNACC' => 1]);
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertJsonPath('organiza', true)->assertJsonPath('organiza_escribe', false);
        $this->web()->getJson('/api/web/muestreo/organizar?fecha=2026-12-09')->assertOk();
        $mover()->assertNotFound();

        // Escribe en el planificador y solo lee Muestreo: mueve
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_PLA')->update(['PYFNACC' => 3]);
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_MUE')->update(['PYFNACC' => 1]);
        $this->web()->getJson('/api/web/muestreo')->assertJsonPath('organiza_escribe', true)->assertJsonPath('escribe', false);
        $mover()->assertOk();
    }

    public function test_pasar_una_recogida_a_otro_dia_y_otro_muestreador(): void
    {
        $this->organiza();
        $this->entrarTecnico()->assertOk();
        $id = VeolabWebInformes::id(['R', '', '', 5]);

        $this->web()->postJson('/api/web/muestreo/organizar/mover', ['visita' => $id, 'fecha' => '2026-12-10',
            'recolector' => VeolabWebInformes::id(['', 8]), 'posicion' => 0])->assertOk()->assertJsonPath('visita', $id);
        $db = DB::connection('dynamic');
        $recogida = $db->table('LABRCG')->where('RCG1COD', 5)->first();
        $this->assertSame(['2026-12-10', 8, 1], [substr((string) $recogida->RCGDFEC, 0, 10), (int) $recogida->EMP2COD, (int) $recogida->RCGNORD]);
        // Su muestra prevista va con ella
        $this->assertSame(8, (int) $db->table('LABFEP')->where('PLO3COD', 10)->value('EMP2COD'));
        $this->assertSame([['Luis', [['recogida', '5', 'C00001']]]], array_slice($this->columnas('2026-12-10'), 1, 1));

        // A «Sin asignar»
        $this->web()->postJson('/api/web/muestreo/organizar/mover', ['visita' => $id, 'fecha' => '2026-12-10',
            'recolector' => null, 'posicion' => 0])->assertOk();
        $this->assertNull($db->table('LABRCG')->where('RCG1COD', 5)->value('EMP2COD'));

        // Empezada, solo cambia de orden
        $db->table('LABRCG')->where('RCG1COD', 5)->update(['RCGTLLE' => '2026-12-10 09:00:00']);
        $this->web()->postJson('/api/web/muestreo/organizar/mover', ['visita' => $id, 'fecha' => '2026-12-11',
            'recolector' => null, 'posicion' => 0])->assertStatus(422)->assertJsonPath('codigo', 'visita_empezada');
        $this->web()->postJson('/api/web/muestreo/organizar/mover', ['visita' => $id, 'fecha' => '2026-12-10',
            'recolector' => null, 'posicion' => 0])->assertOk();
        // Ni a un empleado que no existe
        $this->web()->postJson('/api/web/muestreo/organizar/mover', ['visita' => $id, 'fecha' => '2026-12-10',
            'recolector' => VeolabWebInformes::id(['', 99]), 'posicion' => 0])->assertNotFound();
    }

    public function test_no_se_pudo_tomar_y_deshacer(): void
    {
        $this->entrarTecnico()->assertOk();
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0.id');

        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/no-tomada", [])->assertUnprocessable();
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/no-tomada", ['motivo' => 'Cerrado', 'observaciones' => 'Nadie'])
            ->assertNoContent();
        $fila = DB::connection('dynamic')->table('LABFEP')->where('PLO3COD', 20)->first();
        $this->assertSame('N', $fila->FEPCEST);
        $this->assertSame('Cerrado', $fila->FEPCMOT);
        $this->assertSame('No tomada: Nadie', $fila->FEPCOBS);
        $this->assertNotNull($fila->FEPTREA);
        $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)
            ->assertJsonPath('muestras.0.estado', 'no_tomada')->assertJsonPath('muestras.0.motivo', 'Cerrado')
            ->assertJsonPath('resumen.no_tomadas', 1);
        // Dos veces no: ya no está pendiente
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/no-tomada", ['motivo' => 'Cerrado'])->assertNotFound();

        $this->web()->deleteJson("/api/web/muestreo/muestras/{$muestra}/no-tomada")->assertNoContent();
        $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->assertJsonPath('muestras.0.estado', 'pendiente');
        // Deshacer quita lo que añadió el técnico
        $this->assertNull(DB::connection('dynamic')->table('LABFEP')->where('PLO3COD', 20)->value('FEPCOBS'));
    }

    public function test_no_se_pudo_tomar_conserva_las_observaciones_del_laboratorio(): void
    {
        $this->entrarTecnico()->assertOk();
        $db = DB::connection('dynamic');
        $db->table('LABFEP')->where('PLO3COD', 20)->update(['FEPCOBS' => 'Llamar antes']);
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        // Las indicaciones del laboratorio se ven mientras la muestra está por tomar
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)
            ->assertJsonPath('muestras.0.observaciones', 'Llamar antes')->json('muestras.0.id');

        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/no-tomada", ['motivo' => 'Cerrado', 'observaciones' => 'Nadie'])
            ->assertNoContent();
        $this->assertSame('Llamar antes · No tomada: Nadie', $db->table('LABFEP')->where('PLO3COD', 20)->value('FEPCOBS'));

        $this->web()->deleteJson("/api/web/muestreo/muestras/{$muestra}/no-tomada")->assertNoContent();
        $this->assertSame('Llamar antes', $db->table('LABFEP')->where('PLO3COD', 20)->value('FEPCOBS'));

        // Sin observaciones del técnico, las del laboratorio no se tocan
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/no-tomada", ['motivo' => 'Cerrado'])->assertNoContent();
        $this->assertSame('Llamar antes', $db->table('LABFEP')->where('PLO3COD', 20)->value('FEPCOBS'));
        $this->web()->deleteJson("/api/web/muestreo/muestras/{$muestra}/no-tomada")->assertNoContent();
        $this->assertSame('Llamar antes', $db->table('LABFEP')->where('PLO3COD', 20)->value('FEPCOBS'));
    }

    public function test_observaciones_largas_se_recortan(): void
    {
        $obs = fn (string $previas, string $suyas) => \App\Support\VeolabWebMuestreo::obsConNoTomada($previas, $suyas);
        // Cabe todo lo del laboratorio: se recorta lo del técnico
        $previas = str_repeat('a', 150);
        $this->assertSame(255, mb_strlen($obs($previas, str_repeat('b', 200))));
        $this->assertSame($previas, \App\Support\VeolabWebMuestreo::obsSinNoTomada($obs($previas, str_repeat('b', 200))));
        // Sin sitio ni para lo del técnico, se recorta lo anterior
        $this->assertStringEndsWith(' · No tomada: Nadie', $obs(str_repeat('a', 250), 'Nadie'));
        $this->assertLessThanOrEqual(255, mb_strlen($obs(str_repeat('a', 250), 'Nadie')));
    }

    public function test_la_visita_trae_el_contacto_y_la_hora(): void
    {
        $this->entrarTecnico()->assertOk();
        $ruta = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->assertOk();
        $ruta->assertJsonPath('visitas.0.cliente.telefono', '982 000 000')->assertJsonPath('visitas.0.cliente.contacto', 'Ana')
            ->assertJsonPath('visitas.0.hora', '08:00')
            ->assertJsonPath('visitas.1.cliente.telefono', null)->assertJsonPath('visitas.1.hora', '12:30');
    }

    public function test_sin_escritura_no_marca_ni_toma(): void
    {
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'LAB_MUE')->update(['PYFNACC' => 1]);
        $this->entrarTecnico()->assertOk();
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0.id');
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/no-tomada", ['motivo' => 'Cerrado'])->assertNotFound();
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/tomar", [
            'uuid' => '3f2b8c1e-0000-4000-8000-000000000001', 'tomada' => '2026-12-09T10:00:00',
        ])->assertNotFound();
    }

    public function test_datos_de_la_visita(): void
    {
        DB::connection('dynamic')->table('ACCMOD')->insert(['MOD1COD' => 'GEO', 'MODBACT' => 'T']);
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertJsonPath('geoposicion', true);
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.0.id');
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, [
            'llegada' => '2026-12-09T09:05:00', 'firma' => 'Ana Pérez', 'latitud' => 43.0101, 'longitud' => -7.5561,
        ])->assertOk()->assertJsonPath('llegada', '2026-12-09T09:05:00')->assertJsonPath('firma', 'Ana Pérez');
        $fila = DB::connection('dynamic')->table('LABRCG')->where('RCG1COD', 5)->first();
        $this->assertSame('43.0101', $fila->RCGCLAT);
        $this->assertNull($fila->RCGTSAL);

        // Una visita deducida (sin recogida) no guarda datos
        $suelta = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $this->web()->putJson('/api/web/muestreo/visitas/'.$suelta, ['firma' => 'X'])->assertNotFound();
    }

    public function test_sin_geoposicion_no_guarda_la_posicion(): void
    {
        $this->entrarTecnico()->assertOk();
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.0.id');
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, [
            'llegada' => '2026-12-09T09:05:00', 'latitud' => 43.0101, 'longitud' => -7.5561,
        ])->assertOk()->assertJsonPath('llegada', '2026-12-09T09:05:00');
        $fila = DB::connection('dynamic')->table('LABRCG')->where('RCG1COD', 5)->first();
        $this->assertNull($fila->RCGCLAT);
        $this->assertNull($fila->RCGCLNG);
        $this->assertSame([], $this->web()->getJson('/api/web/muestreo/cerca?latitud=43.0&longitud=-7.55')->assertOk()->json('puntos'));
    }

    public function test_coordenadas_con_la_letra_del_hemisferio(): void
    {
        DB::connection('dynamic')->table('LABPUM')->update(['PUMCLAT' => '43.0100N', 'PUMCLON' => '7.5560W']);
        DB::connection('dynamic')->table('ACCMOD')->insert(['MOD1COD' => 'GEO', 'MODBACT' => 'T']);
        $this->entrarTecnico()->assertOk();
        $cerca = $this->web()->getJson('/api/web/muestreo/cerca?latitud=43.0&longitud=-7.55')->assertOk()->json('puntos');
        $this->assertCount(1, $cerca);
        $this->assertEqualsWithDelta(-7.556, $cerca[0]['longitud'], 0.0001);
    }

    public function test_puntos_cerca_y_clientes(): void
    {
        DB::connection('dynamic')->table('ACCMOD')->insert(['MOD1COD' => 'GEO', 'MODBACT' => 'T']);
        $this->entrarTecnico()->assertOk();
        $cerca = $this->web()->getJson('/api/web/muestreo/cerca?latitud=43.0&longitud=-7.55')->assertOk()->json('puntos');
        $this->assertCount(1, $cerca);
        $this->assertSame('Depósito', $cerca[0]['nombre']);
        $this->assertSame('Aguas del Norte', $cerca[0]['cliente']['nombre']);
        $this->assertGreaterThan(1000, $cerca[0]['metros']);
        $this->assertLessThan(1500, $cerca[0]['metros']);

        $clientes = $this->web()->getJson('/api/web/muestreo/clientes?q=bodegas')->assertOk()->json('clientes');
        $this->assertSame(['Bodegas Sur'], array_column($clientes, 'nombre'));

        // Con clientes asociados, solo esos
        DB::connection('dynamic')->table('GRHCLI')->insert(['EMP3DEL' => '', 'EMP3COD' => 7, 'CLI3DEL' => '', 'CLI3COD' => 'C00002']);
        $this->assertSame([], $this->web()->getJson('/api/web/muestreo/clientes?q=aguas')->json('clientes'));
        $this->assertSame([], $this->web()->getJson('/api/web/muestreo/cerca?latitud=43.0&longitud=-7.55')->json('puntos'));
        $this->web()->getJson('/api/web/muestreo/clientes/'.VeolabWebInformes::id(['', 'C00001']).'/puntos')->assertNotFound();
    }
    public function test_las_muestras_atrasadas(): void
    {
        $db = DB::connection('dynamic');
        $fep = fn (int $plo, int $cod, string $cuando, array $mas = []) => $mas + ['PLO3DEL' => '', 'PLO3COD' => $plo, 'FEP1COD' => $cod,
            'FEPTINI' => $cuando, 'FEPBCOM' => 'F', 'FEPCEST' => null, 'EMP2DEL' => null, 'EMP2COD' => null,
            'RCG2DEL' => null, 'RCG2SER' => null, 'RCG2COD' => null];
        $db->table('LABFEP')->insert([
            $fep(20, 5, '2026-12-05 09:00:00'),                       // por tomar: atrasada
            $fep(20, 6, '2026-12-06 09:00:00', ['FEPCEST' => 'N']),   // no se pudo tomar
            $fep(40, 7, '2026-11-01 09:00:00'),                       // más de 30 días
            $fep(30, 8, '2026-12-07 09:00:00'),                       // de Luis
            $fep(10, 9, '2026-12-08 09:00:00', ['RCG2DEL' => '', 'RCG2SER' => '', 'RCG2COD' => 12]),  // tomada
        ]);
        $db->table('LABRCG')->insert(['DEL3COD' => '', 'RCG1SER' => '', 'RCG1COD' => 12, 'RCGDFEC' => '2026-12-08 00:00:00',
            'CLI2DEL' => '', 'CLI2COD' => 'C00001', 'EMP2DEL' => '', 'EMP2COD' => 7, 'RCGNORD' => 1]);
        $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => 30, 'OPENEST' => 1, 'OPEBANU' => 'F',
            'CLI2DEL' => '', 'CLI2COD' => 'C00001', 'PLO2DEL' => '', 'PLO2COD' => 10, 'FEP2COD' => 9, 'RCG2DEL' => '', 'RCG2SER' => '', 'RCG2COD' => 12]);
        $this->entrarTecnico()->assertOk();

        $atrasadas = $this->web()->getJson('/api/web/muestreo/atrasadas?fecha=2026-12-09')->assertOk()->json();
        $this->assertSame(['2026-11-09', '2026-12-08'], [$atrasadas['desde'], $atrasadas['hasta']]);
        $this->assertCount(1, $atrasadas['visitas']);
        $this->assertSame(['cliente', '2026-12-05T00:00:00', 'Bodegas Sur'],
            [$atrasadas['visitas'][0]['tipo'], $atrasadas['visitas'][0]['fecha'], $atrasadas['visitas'][0]['cliente']['nombre']]);
        // Su visita se abre como cualquier otra
        $this->web()->getJson('/api/web/muestreo/visitas/'.$atrasadas['visitas'][0]['id'])->assertOk()
            ->assertJsonPath('muestras.0.estado', 'pendiente');

        // Marcada «no se pudo tomar», deja de estar atrasada
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$atrasadas['visitas'][0]['id'])->json('muestras.0.id');
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/no-tomada", ['motivo' => 'Cerrado'])->assertNoContent();
        $this->web()->getJson('/api/web/muestreo/atrasadas?fecha=2026-12-09')->assertJsonCount(0, 'visitas');
        // Sin permiso para ver la de otro
        $this->web()->getJson('/api/web/muestreo/atrasadas?fecha=2026-12-09&empleado='.VeolabWebInformes::id(['', 8]))->assertNotFound();
    }

    /**
     * Plazo mensual (3.1): la planificación 50 (Aguas del Norte) es de plazo mensual con una fecha de
     * diciembre y otra de noviembre aún sin día; la 60 (Bodegas Sur), también mensual, ya tiene día: hoy.
     */
    private function plazoMensual(): void
    {
        Schema::connection('dynamic')->table('LABPLO', fn (Blueprint $t) => $t->string('PLOCPLZ')->nullable());
        Schema::connection('dynamic')->table('LABFEP', fn (Blueprint $t) => $t->string('FEPBDIA')->nullable());
        VeolabEsquema::olvidar();
        $db = DB::connection('dynamic');
        $plan = fn (int $cod, string $cli, string $des) => ['DEL3COD' => '', 'PLO1COD' => $cod, 'PLOCDES' => $des, 'CLI2DEL' => '',
            'CLI2COD' => $cli, 'EMP2DEL' => '', 'EMP2COD' => 7, 'PUM2COD' => 0, 'PLOCPLZ' => 'M'];
        $db->table('LABPLO')->insert([$plan(50, 'C00001', 'Grifo del mes'), $plan(60, 'C00002', 'Barrica del mes')]);
        $fep = fn (int $plo, int $cod, string $cuando, ?string $dia = null) => ['PLO3DEL' => '', 'PLO3COD' => $plo, 'FEP1COD' => $cod,
            'FEPTINI' => $cuando, 'FEPBCOM' => 'F', 'FEPCEST' => null, 'FEPBDIA' => $dia, 'EMP2DEL' => null, 'EMP2COD' => null,
            'RCG2DEL' => null, 'RCG2SER' => null, 'RCG2COD' => null];
        $db->table('LABFEP')->insert([
            $fep(50, 1, '2026-12-01 09:00:00'),
            $fep(50, 2, '2026-11-01 09:00:00'),
            $fep(60, 1, '2026-12-09 11:00:00', 'T'),
        ]);
    }

    public function test_sin_el_plazo_mensual_no_hay_nada_del_mes(): void
    {
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertJsonPath('plazo_mensual', false);
        $this->web()->getJson('/api/web/muestreo/mes?mes=2026-12')->assertOk()
            ->assertJsonPath('visitas', [])->assertJsonPath('anteriores', [])
            ->assertJsonPath('resumen', ['total' => 0, 'tomadas' => 0, 'no_tomadas' => 0]);
    }

    public function test_lo_del_mes_no_sale_en_la_ruta_hasta_que_tiene_dia(): void
    {
        $this->plazoMensual();
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertJsonPath('plazo_mensual', true);

        // El día 1 no hay nada: la fecha solo dice el mes
        $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-01')->assertOk()->assertJsonCount(0, 'visitas');
        $this->web()->getJson('/api/web/muestreo/semana?fecha=2026-11-30')->assertOk()->assertJsonCount(0, 'dias.1.visitas');
        // La de día fijado va en su día, con lo demás de Bodegas Sur
        $hoy = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas');
        $this->assertSame(['Aguas del Norte', 'Bodegas Sur'], array_column(array_column($hoy, 'cliente'), 'nombre'));
        $this->assertSame(2, $hoy[1]['resumen']['total']);
        // Ni atrasadas mientras dura el mes
        $this->web()->getJson('/api/web/muestreo/atrasadas?fecha=2026-12-09')->assertJsonCount(0, 'visitas');

        $mes = $this->web()->getJson('/api/web/muestreo/mes?mes=2026-12')->assertOk()->json();
        $this->assertSame(['total' => 2, 'tomadas' => 0, 'no_tomadas' => 0], $mes['resumen']);
        $this->assertCount(1, $mes['visitas']);
        $this->assertSame(['mes', '2026-12', 'Aguas del Norte', ['Grifo del mes'], 1],
            [$mes['visitas'][0]['tipo'], $mes['visitas'][0]['mes'], $mes['visitas'][0]['cliente']['nombre'],
                $mes['visitas'][0]['descripciones'], $mes['visitas'][0]['resumen']['total']]);
        // La de noviembre se quedó sin hacer
        $this->assertSame(['2026-11', 'Aguas del Norte'], [$mes['anteriores'][0]['mes'], $mes['anteriores'][0]['cliente']['nombre']]);
    }

    public function test_hacer_hoy_una_visita_del_mes(): void
    {
        $this->plazoMensual();
        $this->entrarTecnico()->assertOk();
        $mes = $this->web()->getJson('/api/web/muestreo/mes?mes=2026-12')->json();

        // El día tiene que ser del mes de la toma, como en Veolab
        $this->web()->postJson('/api/web/muestreo/mes/fijar', ['visita' => $mes['visitas'][0]['id'], 'fecha' => '2027-01-03'])
            ->assertStatus(422)->assertJsonPath('codigo', 'dia_fuera_del_mes');
        $visita = $this->web()->postJson('/api/web/muestreo/mes/fijar', ['visita' => $mes['visitas'][0]['id'], 'fecha' => '2026-12-10'])
            ->assertOk()->assertJsonPath('deshacer', true)->json('visita');
        $fila = DB::connection('dynamic')->table('LABFEP')->where('PLO3COD', 50)->where('FEP1COD', 1)->first();
        $this->assertSame(['2026-12-10 09:00:00', 'T'], [substr((string) $fila->FEPTINI, 0, 19), $fila->FEPBDIA]);
        // Ya está en la ruta de ese día y se abre como cualquier otra visita
        $this->assertContains($visita, array_column($this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-10')->json('visitas'), 'id'));
        $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->assertOk()->assertJsonPath('muestras.0.descripcion', 'Grifo del mes');
        // Y deja de ser «del mes», aunque cuenta en el resumen del mes
        $despues = $this->web()->getJson('/api/web/muestreo/mes?mes=2026-12')->json();
        $this->assertSame([[], 2], [$despues['visitas'], $despues['resumen']['total']]);
        // Ya no queda nada por fijar
        $this->web()->postJson('/api/web/muestreo/mes/fijar', ['visita' => $mes['visitas'][0]['id'], 'fecha' => '2026-12-11'])->assertNotFound();

        // La del mes pasado ya no puede tener día en su mes: se hace una recogida hoy y la fecha sigue en noviembre
        $anterior = $mes['anteriores'][0]['id'];
        $this->web()->postJson('/api/web/muestreo/mes/fijar', ['visita' => $anterior, 'fecha' => '2026-10-31'])->assertStatus(422);
        $recogida = $this->web()->postJson('/api/web/muestreo/mes/fijar', ['visita' => $anterior, 'fecha' => '2026-12-09'])
            ->assertOk()->assertJsonPath('deshacer', false)->json('visita');
        $fila = DB::connection('dynamic')->table('LABFEP')->where('PLO3COD', 50)->where('FEP1COD', 2)->first();
        $this->assertSame('2026-11-01 09:00:00', substr((string) $fila->FEPTINI, 0, 19));
        $this->assertNotSame('T', $fila->FEPBDIA);
        $this->assertGreaterThan(0, (int) $fila->RCG2COD);
        $hoy = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas');
        $this->assertContains($recogida, array_column($hoy, 'id'));
        $this->assertCount(0, $this->web()->getJson('/api/web/muestreo/mes?mes=2026-12')->json('anteriores'));
    }

    public function test_deshacer_el_dia_fijado(): void
    {
        $this->plazoMensual();
        $this->entrarTecnico()->assertOk();
        $delMes = $this->web()->getJson('/api/web/muestreo/mes?mes=2026-12')->json('visitas.0.id');
        $visita = $this->web()->postJson('/api/web/muestreo/mes/fijar', ['visita' => $delMes, 'fecha' => '2026-12-10'])->json('visita');

        $this->web()->postJson('/api/web/muestreo/mes/soltar', ['visita' => $visita])->assertOk()->assertJsonPath('visita', $delMes);
        $fila = DB::connection('dynamic')->table('LABFEP')->where('PLO3COD', 50)->where('FEP1COD', 1)->first();
        $this->assertSame(['2026-12-01 09:00:00', null], [substr((string) $fila->FEPTINI, 0, 19), $fila->FEPBDIA]);
        $this->assertCount(1, $this->web()->getJson('/api/web/muestreo/mes?mes=2026-12')->json('visitas'));
        // Sin nada fijado que soltar (la de la planificación 40 no es de plazo mensual)
        $this->web()->postJson('/api/web/muestreo/mes/soltar', ['visita' => $visita])->assertNotFound();
        $manana = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-10')->json('visitas.0.id');
        $this->web()->postJson('/api/web/muestreo/mes/soltar', ['visita' => $manana])->assertNotFound();
    }

    public function test_al_regenerar_las_fechas_la_mensual_vale_por_su_mes(): void
    {
        $this->plazoMensual();
        $db = DB::connection('dynamic');
        $db->table('LABFEP')->where('PLO3COD', 50)->where('FEP1COD', 1)->update(['FEPTINI' => '2026-12-10 09:00:00', 'FEPBDIA' => 'T']);

        // El calendario pasa al día 5 a las 10:00 y llega a enero
        \App\Support\VeolabPlanningDates::regenerate('', 50, ['2026-11-05 10:00:00', '2026-12-05 10:00:00', '2027-01-05 10:00:00'], false);

        $fechas = $db->table('LABFEP')->where('PLO3COD', 50)->whereNotNull('FEPTINI')->orderBy('FEPTINI')->get()
            ->map(fn ($f) => [(int) $f->FEP1COD <= 2 ? (int) $f->FEP1COD : 'nueva', substr((string) $f->FEPTINI, 0, 19), $f->FEPBDIA])->all();
        $this->assertSame([
            [2, '2026-11-05 10:00:00', null],       // sin día fijado sigue el calendario nuevo
            [1, '2026-12-10 09:00:00', 'T'],        // la de día fijado se queda en su día, con su código
            ['nueva', '2027-01-05 10:00:00', null],
        ], $fechas);
    }

    public function test_no_fija_el_dia_de_lo_de_otro_ni_sin_escritura(): void
    {
        $this->plazoMensual();
        DB::connection('dynamic')->table('LABPLO')->where('PLO1COD', 50)->update(['EMP2COD' => 8]);
        $this->entrarTecnico()->assertOk();
        $deLuis = VeolabWebInformes::id(['M', '', 8, '', 'C00001', '2026-12']);
        $this->web()->postJson('/api/web/muestreo/mes/fijar', ['visita' => $deLuis, 'fecha' => '2026-12-10'])->assertNotFound();
        $this->web()->getJson('/api/web/muestreo/mes?mes=2026-12&empleado='.VeolabWebInformes::id(['', 8]))->assertNotFound();

        DB::connection('dynamic')->table('LABPLO')->where('PLO1COD', 50)->update(['EMP2COD' => 7]);
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'LAB_MUE')->update(['PYFNACC' => 1]);
        $propia = $this->web()->getJson('/api/web/muestreo/mes?mes=2026-12')->json('visitas.0.id');
        $this->web()->postJson('/api/web/muestreo/mes/fijar', ['visita' => $propia, 'fecha' => '2026-12-10'])->assertNotFound();
    }

    /** Tablas de los campos de la toma (sin configurar) y de sus nombres; con la marca «Se toma en campo». */
    private function tablasCampos(): void
    {
        // Los campos de la toma, sin configurar, y sus nombres
        $tablas = [
            'LABAUT' => [['DEL3COD', 'AUTCTIP', 'AUTCNOM', 'AUTCTDD', 'AUTCFOR', 'AUTBBAJ', 'AUTCPRE', 'AUTBCAT', 'AUTBCAM'], ['AUT1COD', 'AUTNORD']],
            'LABCON' => [['CONCCAO'], ['CON1COD']],
            'IDICAD' => [['CAD1COD', 'CADCDES'], ['IDI3COD']],
        ];
        foreach ($tablas as $tabla => [$textos, $numeros]) {
            if (Schema::connection('dynamic')->hasTable($tabla)) {
                continue;
            }
            Schema::connection('dynamic')->create($tabla, function (Blueprint $t) use ($textos, $numeros) {
                foreach ($textos as $c) {
                    $t->string($c)->nullable();
                }
                foreach ($numeros as $c) {
                    $t->integer($c)->nullable();
                }
            });
        }
        if (! Schema::connection('dynamic')->hasTable('LABAYS')) {
            Schema::connection('dynamic')->create('LABAYS', function (Blueprint $t) {
                $t->string('AUT3DEL')->nullable();
                $t->integer('AUT3COD')->nullable();
                $t->string('SER3DEL')->nullable();
                $t->string('SER3COD')->nullable();
            });
        }
    }

    /** Operaciones falsas: guardan lo que se les pide en lugar de crear la operación. */
    private function operacionesFalsas(): object
    {
        $falsas = new class
        {
            public array $peticiones = [];

            public ?\Closure $alGenerar = null;

            private function responder(string $metodo, $request)
            {
                $this->peticiones[] = [$metodo, $request->json()->all()];
                if ($metodo === 'generar' && $this->alGenerar) {
                    ($this->alGenerar)($request->json()->all());
                }

                return response()->json(['data' => ['delegacion' => '', 'serie' => '', 'codigo' => 99]], 201);
            }

            public function generateFromPlanning($request)
            {
                return $this->responder('generar', $request);
            }

            public function store($request)
            {
                return $this->responder('crear', $request);
            }

            public function update($request)
            {
                return $this->responder('modificar', $request);
            }
        };
        $this->app->instance(OperacionController::class, $falsas);

        return $falsas;
    }

    public function test_quien_organiza_toma_a_nombre_del_recolector_de_la_ruta(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert(['MOD1COD' => 'PLA', 'MODBACT' => 'T']);
        $db->table('ACCPYF')->insert(['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_PLA', 'PYFNACC' => 3]);
        $this->tablasCampos();
        $falsas = $this->operacionesFalsas();
        $this->entrarTecnico()->assertOk();

        // Marta (7) organiza y toma la muestra prevista de Luis (8): la planificación 30
        $luis = VeolabWebInformes::id(['', 8]);
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09&empleado='.$luis)->json('visitas.0.id');
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0.id');
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/tomar", [
            'uuid' => '3f2b8c1e-0000-4000-8000-000000000002', 'tomada' => '2026-12-09T10:00:00',
        ])->assertOk();
        [$metodo, $cuerpo] = $falsas->peticiones[0];
        $this->assertSame('generar', $metodo);
        $this->assertSame(8, $cuerpo['operacion']['empleado_recolector_codigo']);
        // El recolector externo (OPECREC) no se toca: con texto, el informe lleva su nota
        $this->assertArrayNotHasKey('recolector', $cuerpo['operacion']);

        // Una nueva toma en una visita de Luis, también a su nombre
        $this->web()->postJson('/api/web/muestreo/tomas', [
            'uuid' => '3f2b8c1e-0000-4000-8000-000000000003', 'tomada' => '2026-12-09T10:30:00',
            'cliente' => VeolabWebInformes::id(['', 'C00002']), 'visita' => $visita,
        ])->assertCreated();
        [$metodo, $cuerpo] = $falsas->peticiones[1];
        $this->assertSame(['crear', 8], [$metodo, $cuerpo['empleado_recolector_codigo']]);
        $this->assertArrayNotHasKey('recolector', $cuerpo);

        // Y en la suya, a nombre de Marta
        $this->web()->postJson('/api/web/muestreo/tomas', [
            'uuid' => '3f2b8c1e-0000-4000-8000-000000000004', 'tomada' => '2026-12-09T11:00:00',
            'cliente' => VeolabWebInformes::id(['', 'C00002']),
        ])->assertCreated();
        $this->assertSame(7, $falsas->peticiones[2][1]['empleado_recolector_codigo']);
    }
    public function test_los_campos_que_se_toman_en_campo(): void
    {
        $this->tablasCampos();
        $db = DB::connection('dynamic');
        $aut = fn (int $cod, string $nom, string $tipo, ?string $campo, string $form = '') => ['DEL3COD' => '', 'AUT1COD' => $cod, 'AUTCNOM' => $nom,
            'AUTCTIP' => 'O', 'AUTCTDD' => $tipo, 'AUTCFOR' => $form, 'AUTBBAJ' => 'F', 'AUTNORD' => $cod, 'AUTBCAM' => $campo];
        $db->table('LABAUT')->insert([
            $aut(1, 'Turbidez', 'N', null), $aut(2, 'Lote del proveedor', 'T', null), $aut(3, 'Olor', 'T', null),
            $aut(10, '', 'X', null, 'OPECPHS'), $aut(11, '', 'X', null, 'OPECPED'),
        ]);
        $db->table('LABAYS')->insert(['AUT3DEL' => '', 'AUT3COD' => 3, 'SER3DEL' => '', 'SER3COD' => 'S1']);
        $this->entrarTecnico()->assertOk();

        // Sin ninguno marcado, todos los activos
        $campos = collect($this->web()->getJson('/api/web/muestreo/campos')->assertOk()->json('campos'))->keyBy('id');
        $this->assertTrue($campos->has('A:Lote del proveedor'));
        $this->assertTrue($campos->has('F:OPECPED'));
        $this->assertTrue($campos['A:Turbidez']['medida']);
        $this->assertFalse($campos['A:Lote del proveedor']['medida']);
        $this->assertTrue($campos['F:OPECPHS']['medida']);
        $this->assertSame([VeolabWebInformes::id(['', 'S1'])], $campos['A:Olor']['servicios']);

        // Con alguno marcado, solo los marcados
        $db->table('LABAUT')->whereIn('AUT1COD', [1, 3, 10])->update(['AUTBCAM' => 'T']);
        $ids = array_column($this->web()->getJson('/api/web/muestreo/campos')->json('campos'), 'id');
        $this->assertEqualsCanonicalizing(['A:Turbidez', 'A:Olor', 'F:OPECPHS'], $ids);
    }

    /** Técnicas de la planificación 20: pH in situ (de campo, numérica) y Hierro (de laboratorio). */
    private function tecnicasInSitu(): void
    {
        $db = DB::connection('dynamic');
        $db->table('LABTEC')->insert([
            ['DEL3COD' => '', 'TEC1COD' => 'PH', 'TECCNOM' => 'pH in situ', 'TECCUNI' => 'ud. pH', 'TECBCAM' => 'T'],
            ['DEL3COD' => '', 'TEC1COD' => 'FE', 'TECCNOM' => 'Hierro', 'TECCUNI' => 'mg/l', 'TECBCAM' => null],
        ]);
        $db->table('LABPYT')->insert([
            ['PLO3DEL' => '', 'PLO3COD' => 20, 'TEC3DEL' => '', 'TEC3COD' => 'PH', 'PYTNORD' => 1],
            ['PLO3DEL' => '', 'PLO3COD' => 20, 'TEC3DEL' => '', 'TEC3COD' => 'FE', 'PYTNORD' => 2],
        ]);
        $col = fn (string $tec, int $n, string $tipo, string $edi = 'T', ?string $fom = null) => ['TEC3DEL' => '', 'TEC3COD' => $tec, 'COT1COD' => $n,
            'COTCTIP' => $tipo, 'COTCSEL' => null, 'COTCFOM' => $fom, 'COTBEDI' => $edi, 'COTBACT' => 'T'];
        $db->table('LABCOT')->insert([$col('PH', 1, 'N'), $col('PH', 2, 'N', 'T', 'A*2'), $col('FE', 1, 'N')]);
        $db->table('LABPYS')->insert(['PLO3DEL' => '', 'PLO3COD' => 20, 'SER3DEL' => '', 'SER3COD' => 'S1', 'PYSNPOS' => 1]);
    }

    public function test_las_medidas_en_campo_de_una_muestra_prevista(): void
    {
        $this->tecnicasInSitu();
        $this->entrarTecnico()->assertOk();
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->assertOk()->json('muestras.0');

        $this->assertSame([['id' => VeolabWebInformes::id(['', 'PH']), 'nombre' => 'pH in situ', 'unidad' => 'ud. pH', 'tipo' => 'numero', 'opciones' => []]],
            $muestra['medidas']);
        $this->assertSame([VeolabWebInformes::id(['', 'S1'])], $muestra['claves_servicios']);
    }

    public function test_al_tomar_las_medidas_se_graban_como_resultados(): void
    {
        $this->tecnicasInSitu();
        $this->tablasCampos();
        $db = DB::connection('dynamic');
        $falsas = $this->operacionesFalsas();
        // La operación generada, con sus técnicas, como la crearía la API
        $falsas->alGenerar = function (array $cuerpo) use ($db) {
            $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => 99, 'OPENEST' => 0, 'OPEBANU' => 'F',
                'CLI2DEL' => '', 'CLI2COD' => 'C00002', 'PLO2DEL' => '', 'PLO2COD' => 20, 'FEP2COD' => 1, 'EMP2DEL' => '', 'EMP2COD' => 7,
                'OPETREC' => $cuerpo['operacion']['fecha_recogida'], 'OPECUUI' => $cuerpo['operacion']['uuid']]);
            foreach ([['PH', 'pH in situ'], ['FE', 'Hierro']] as $n => [$tec, $nom]) {
                $db->table('LABRES')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 99, 'TEC3DEL' => '', 'TEC3COD' => $tec, 'RESCNOM' => $nom, 'RESNORD' => $n + 1]);
            }
        };
        $resultados = new class
        {
            public array $peticiones = [];

            public function update($request)
            {
                $this->peticiones[] = [$request->query(), $request->json()->all()];

                return response()->json(['message' => 'ok']);
            }
        };
        $this->app->instance(ResultadoController::class, $resultados);
        $this->entrarTecnico()->assertOk();

        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0.id');
        $toma = ['uuid' => '3f2b8c1e-0000-4000-8000-000000000010', 'tomada' => '2026-12-09T10:20:00',
            'medidas' => [VeolabWebInformes::id(['', 'PH']) => '7,4', VeolabWebInformes::id(['', 'FE']) => '0,2']];
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/tomar", $toma)->assertOk();

        $this->assertCount(1, $resultados->peticiones);
        [$claves, $cuerpo] = $resultados->peticiones[0];
        $this->assertSame('99', (string) $claves['operacion_codigo']);
        // Solo la técnica de campo (Hierro es de laboratorio), en su primera columna sin fórmula
        $this->assertSame([[
            'tecnica_delegacion' => '', 'tecnica_codigo' => 'PH', 'valores' => ['A' => '7,4'],
            'fecha_inicio' => '2026-12-09 10:20:00', 'fecha_fin' => '2026-12-09 10:20:00',
            'analista_delegacion' => '', 'analista_codigo' => 7,
        ]], $cuerpo['tecnicas']);

        // Un reintento: con el valor ya grabado no se vuelve a escribir
        $db->table('LABCOR')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 99, 'TEC3DEL' => '', 'TEC3COD' => 'PH', 'COR1COD' => 1, 'CORCVAL' => '7,4']);
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/tomar", $toma)->assertOk();
        $this->assertCount(1, $resultados->peticiones);
        // Para el acta: la visita trae de la muestra tomada cuándo se tomó y lo medido en campo
        $tomada = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0');
        $this->assertSame(['tomada', '2026-12-09T10:20:00', [['nombre' => 'pH in situ', 'unidad' => null, 'valor' => '7,4']]],
            [$tomada['estado'], $tomada['tomada'], $tomada['medido']]);

        // Y lo hecho en la toma se puede ver después
        $toma = $this->web()->getJson("/api/web/muestreo/muestras/{$muestra}/toma")->assertOk()->json();
        $this->assertSame(['2026-12-09T10:20:00', [['nombre' => 'pH in situ', 'unidad' => null, 'valor' => '7,4']], [], []],
            [$toma['tomada'], $toma['medido'], $toma['etiquetas'], $toma['fotos']]);
        $this->assertNotEmpty($toma['operacion']);

        // Mientras no se recibe en el laboratorio se puede corregir: fecha y hora, campos y medidas
        $ph = VeolabWebInformes::id(['', 'PH']);
        $this->assertTrue($toma['corregible']);
        $this->assertSame([[$ph, '7,4']], array_map(fn ($m) => [$m['id'], $m['valor']], $toma['medidas']));
        $this->web()->putJson("/api/web/muestreo/muestras/{$muestra}/toma",
            ['tomada' => '2026-12-09T10:25:00', 'campos' => [], 'medidas' => [$ph => '7,5']])->assertOk();
        // Solo la fecha de la toma: ni recolector, ni estado, ni uuid
        $this->assertSame(['modificar', ['fecha_recogida' => '2026-12-09 10:25:00']], end($falsas->peticiones));
        $this->assertSame([['tecnica_delegacion' => '', 'tecnica_codigo' => 'PH', 'valores' => ['A' => '7,5'],
            'fecha_inicio' => '2026-12-09 10:25:00', 'fecha_fin' => '2026-12-09 10:25:00', 'analista_delegacion' => '', 'analista_codigo' => 7]],
            end($resultados->peticiones)[1]['tecnicas']);
        // Recibida, ya no: la corrige el laboratorio
        $db->table('LABOPE')->where('OPE1COD', 99)->update(['OPENEST' => 1]);
        $this->web()->putJson("/api/web/muestreo/muestras/{$muestra}/toma", ['tomada' => '2026-12-09T10:25:00'])->assertStatus(409);
        $this->assertFalse($this->web()->getJson("/api/web/muestreo/muestras/{$muestra}/toma")->json('corregible'));
        // Una muestra por tomar no tiene toma que ver
        $otra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.1.id');
        if ($otra !== null) {
            $this->web()->getJson("/api/web/muestreo/muestras/{$otra}/toma")->assertNotFound();
        }
    }

    /** Etiquetas genéricas: 1-5 de la serie E emitidas; la 4, ya ligada a la operación 50. */
    private function etiquetas(): void
    {
        $schema = Schema::connection('dynamic');
        $schema->create('LABETI', function (Blueprint $t) {
            foreach (['DEL3COD', 'ETI1SER', 'ETICEXT', 'OPE2DEL', 'OPE2SER', 'ETICENV', 'USU2DEL', 'USU2COD', 'ETIBANU'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('ETI1COD');
            $t->integer('OPE2COD')->nullable();
            $t->dateTime('ETITASI')->nullable();
            $t->primary(['DEL3COD', 'ETI1SER', 'ETI1COD']);
        });
        if (! $schema->hasTable('ACCCLT')) {
            $schema->create('ACCCLT', function (Blueprint $t) {
                $t->string('DEL3COD');
                $t->string('CLTCTAB');
                $t->string('CLTCSER');
                $t->integer('CLTNVAL');
            });
        }
        if (! $schema->hasColumn('LABCON', 'CONCURQ')) {
            $schema->table('LABCON', fn (Blueprint $t) => $t->string('CONCURQ')->nullable());
        }
        $db = DB::connection('dynamic');
        // NOW() de MySQL, para la fecha en que se liga
        $db->getPdo()->sqliteCreateFunction('NOW', fn () => '2026-12-09 10:41:00', 0);
        $db->table('ACCCLT')->insert(['DEL3COD' => '', 'CLTCTAB' => 'LABETI', 'CLTCSER' => 'E', 'CLTNVAL' => 5]);
        $db->table('LABETI')->insert(['DEL3COD' => '', 'ETI1SER' => 'E', 'ETI1COD' => 4, 'OPE2DEL' => '', 'OPE2SER' => '', 'OPE2COD' => 50]);
    }

    public function test_al_tomar_se_ligan_las_etiquetas_leidas(): void
    {
        $this->tablasCampos();
        $this->etiquetas();
        $db = DB::connection('dynamic');
        $falsas = $this->operacionesFalsas();
        $falsas->alGenerar = function (array $cuerpo) use ($db) {
            $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => 99, 'OPENEST' => 0, 'OPEBANU' => 'F',
                'CLI2DEL' => '', 'CLI2COD' => 'C00002', 'PLO2DEL' => '', 'PLO2COD' => 20, 'FEP2COD' => 1, 'EMP2DEL' => '', 'EMP2COD' => 7,
                'OPETREC' => $cuerpo['operacion']['fecha_recogida'], 'OPECUUI' => $cuerpo['operacion']['uuid']]);
        };
        $this->entrarTecnico()->assertOk();

        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0');
        // Antes de tomarla, la muestra se encuentra por la etiqueta de su fecha prevista
        $this->assertSame(['19++20+1'], $muestra['codigos']);

        $toma = ['uuid' => '3f2b8c1e-0000-4000-8000-000000000020', 'tomada' => '2026-12-09T10:40:00',
            'etiquetas' => ['HTTPS://VEOLAB.ES/Q/27++E+3', '27++E+4', '27++E+9', '13++A+7']];
        $avisos = $this->web()->postJson("/api/web/muestreo/muestras/{$muestra['id']}/tomar", $toma)->assertOk()->json('avisos');

        $fila = $db->table('LABETI')->where('ETI1SER', 'E')->where('ETI1COD', 3)->first();
        $this->assertSame([99, 'tecnico1'], [(int) $fila->OPE2COD, $fila->USU2COD]);
        $this->assertCount(3, $avisos);
        $this->assertStringContainsString('ya está ligada', $avisos[0]);
        $this->assertStringContainsString('no se ha emitido', $avisos[1]);
        $this->assertStringContainsString('13++A+7', $avisos[2]);

        // Un reintento no da avisos por la etiqueta que ya es suya
        $avisos = $this->web()->postJson("/api/web/muestreo/muestras/{$muestra['id']}/tomar", ['etiquetas' => ['27++E+3']] + $toma)->assertOk()->json('avisos');
        $this->assertSame([], $avisos);

        // Ya tomada, la muestra lleva también el código de la operación y el de su etiqueta
        $codigos = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0.codigos');
        $this->assertSame(['19++20+1', '13+++99', '27++E+3'], $codigos);

        // Y se encuentra por cualquiera de ellos al llegar desde el QR, con la dirección web o sin ella
        foreach (['https://veolab.es/q/19++20+1', '*13+++99*', 'HTTPS://VEOLAB.ES/Q/27++E+3'] as $lectura) {
            $this->web()->getJson('/api/web/muestreo/lectura?codigo='.urlencode($lectura))->assertOk()
                ->assertJson(['visita' => $visita, 'muestra' => $muestra['id'], 'estado' => 'tomada']);
        }
        // La que no es de ninguna muestra, la genérica sin ligar y lo que no es de Veolab, no
        foreach (['19++20+77', '27++E+4', '8412345678905'] as $lectura) {
            $this->web()->getJson('/api/web/muestreo/lectura?codigo='.urlencode($lectura))->assertNotFound();
        }
    }

    /** Toma de la muestra prevista del punto 3 de C00002 (sin coordenadas), con la posición y «guardar en el punto» */
    private function tomarConPosicion(string $uuid): void
    {
        $this->tablasCampos();
        $db = DB::connection('dynamic');
        $db->table('LABPUM')->insert(['DEL3COD' => '', 'CLI3COD' => 'C00002', 'PUM1COD' => 3, 'PUMCDES' => 'Pozo',
            'PUMCLAT' => '', 'PUMCLON' => '', 'PUMBBAJ' => 'F']);
        $this->operacionesFalsas()->alGenerar = function (array $cuerpo) use ($db) {
            $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => 99, 'OPENEST' => 0, 'OPEBANU' => 'F',
                'CLI2DEL' => '', 'CLI2COD' => 'C00002', 'PUM2COD' => 3, 'PLO2DEL' => '', 'PLO2COD' => 20, 'FEP2COD' => 1,
                'EMP2DEL' => '', 'EMP2COD' => 7, 'OPETREC' => $cuerpo['operacion']['fecha_recogida'], 'OPECUUI' => $cuerpo['operacion']['uuid']]);
        };
        $this->entrarTecnico()->assertOk();
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0.id');
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/tomar", ['uuid' => $uuid, 'tomada' => '2026-12-09T10:40:00',
            'latitud' => 43.1234567, 'longitud' => -7.6543219, 'guardar_en_punto' => true])->assertOk();
    }

    private function coordenadasDelPunto3(): array
    {
        $p = DB::connection('dynamic')->table('LABPUM')->where('CLI3COD', 'C00002')->where('PUM1COD', 3)->first();

        return [$p->PUMCLAT, $p->PUMCLON];
    }

    public function test_guardar_la_posicion_en_el_punto_que_no_tiene_coordenadas(): void
    {
        DB::connection('dynamic')->table('ACCMOD')->insert(['MOD1COD' => 'GEO', 'MODBACT' => 'T']);
        $this->tomarConPosicion('3f2b8c1e-0000-4000-8000-000000000031');
        $this->assertSame(['43.123457', '-7.654322'], $this->coordenadasDelPunto3());

        // Las que ya tiene no se pisan (un reintento de la misma toma no las cambia)
        DB::connection('dynamic')->table('LABPUM')->where('CLI3COD', 'C00002')->where('PUM1COD', 3)
            ->update(['PUMCLAT' => '43.5', 'PUMCLON' => '-7.5']);
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id'))
            ->json('muestras.0.id');
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/tomar", ['uuid' => '3f2b8c1e-0000-4000-8000-000000000031',
            'tomada' => '2026-12-09T10:40:00', 'latitud' => 40.0, 'longitud' => -3.0, 'guardar_en_punto' => true])->assertOk();
        $this->assertSame(['43.5', '-7.5'], $this->coordenadasDelPunto3());
    }

    public function test_sin_geoposicion_no_guarda_la_posicion_en_el_punto(): void
    {
        $this->tomarConPosicion('3f2b8c1e-0000-4000-8000-000000000032');
        $this->assertSame(['', ''], $this->coordenadasDelPunto3());
    }

    /** Firma como imagen (Veolab 3.1): tabla LABRFI y hora de la firma en la recogida */
    private function firmaDibujada(): void
    {
        Schema::connection('dynamic')->create('LABRFI', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->string('RCG3SER');
            $t->integer('RCG3COD');
            $t->integer('RFI1COD');
            $t->integer('RFINTAM')->default(0);
            $t->binary('RFILIMA')->nullable();
        });
        Schema::connection('dynamic')->table('LABRCG', fn (Blueprint $t) => $t->dateTime('RCGTFIR')->nullable());
        VeolabEsquema::olvidar();
    }

    public function test_la_firma_dibujada_de_la_recogida(): void
    {
        $this->firmaDibujada();
        $this->entrarTecnico()->assertOk();
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.0.id');
        $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)
            ->assertJsonPath('firma_imagen', false)->assertJsonPath('firma_dibujada', true);

        // Más grande que un trozo, para que vaya en varios
        $png = "\x89PNG\r\n\x1A\n".random_bytes(130000);
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, [
            'firma' => 'Ana Pérez', 'firmada' => '2026-12-09T09:40:00', 'firma_imagen' => 'data:image/png;base64,'.base64_encode($png),
        ])->assertOk()->assertJsonPath('firma_imagen', true)->assertJsonPath('firmada', '2026-12-09T09:40:00');
        $this->assertSame(3, DB::connection('dynamic')->table('LABRFI')->where('RCG3COD', 5)->count());
        $respuesta = $this->web()->get('/api/web/muestreo/visitas/'.$visita.'/firma')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($png, $respuesta->getContent());

        // Sin `firmada`, la hora de la firma es la de grabar la imagen
        $firmada = $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, ['firma_imagen' => base64_encode($png)])
            ->assertOk()->json('firmada');
        $this->assertNotNull($firmada);
        $this->assertNotSame('2026-12-09T09:40:00', $firmada);

        // Lo que no es un PNG no se guarda; vacía, se borra (y la hora con ella)
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, ['firma_imagen' => base64_encode('GIF89a')])->assertStatus(422);
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, ['firma_imagen' => ''])->assertOk()->assertJsonPath('firma_imagen', false)
            ->assertJsonPath('firmada', null);
        $this->web()->get('/api/web/muestreo/visitas/'.$visita.'/firma')->assertNotFound();
    }

    public function test_sin_la_tabla_de_firmas_guarda_solo_el_nombre(): void
    {
        $this->entrarTecnico()->assertOk();
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.0.id');
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, [
            'firma' => 'Ana Pérez', 'firma_imagen' => base64_encode("\x89PNG\r\n\x1A\nxx"),
        ])->assertOk()->assertJsonPath('firma', 'Ana Pérez')->assertJsonPath('firma_dibujada', false);
    }

    public function test_las_fotos_van_a_los_documentos_de_la_operacion_o_de_la_recogida(): void
    {
        Schema::connection('dynamic')->create('DOCFAT', function (Blueprint $t) {
            foreach (['DEL3COD', 'FATCNOM', 'FATCTIP', 'OPE2SER', 'RCG2SER'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('OPE2COD')->nullable();
            $t->integer('RCG2COD')->nullable();
        });
        $db = DB::connection('dynamic');
        $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => 99, 'OPENEST' => 0, 'OPEBANU' => 'F',
            'CLI2DEL' => '', 'CLI2COD' => 'C00002', 'EMP2DEL' => '', 'EMP2COD' => 7, 'OPECUUI' => '3f2b8c1e-0000-4000-8000-000000000030']);
        // Documentos falsos: guardan la petición y crean la fila, como el de verdad
        $documentos = new class
        {
            public array $peticiones = [];

            public function store($request)
            {
                $datos = $request->all();
                $this->peticiones[] = $datos + ['contenido' => file_get_contents($request->file('fichero')->getRealPath())];
                DB::connection('dynamic')->table('DOCFAT')->insert(['DEL3COD' => $datos['delegacion'], 'FATCNOM' => $datos['nombre'], 'FATCTIP' => $datos['extension'],
                    'OPE2SER' => $datos['operacion_serie'] ?? null, 'OPE2COD' => $datos['operacion_codigo'] ?? null,
                    'RCG2SER' => $datos['recogida_serie'] ?? null, 'RCG2COD' => $datos['recogida_codigo'] ?? null]);

                return response()->json(['data' => []], 201);
            }
        };
        $this->app->instance(DocumentoController::class, $documentos);
        $this->entrarTecnico()->assertOk();

        $jpeg = "\xFF\xD8\xFF\xE0".random_bytes(2000);
        $foto = ['uuid' => '3f2b8c1e-0000-4000-8000-000000000031', 'toma' => '3f2b8c1e-0000-4000-8000-000000000030',
            'tomada' => '2026-12-09T10:40:05', 'contenido' => base64_encode($jpeg)];
        $this->web()->postJson('/api/web/muestreo/fotos', $foto)->assertCreated()->assertJsonPath('documento', 'Foto 2026-12-09 10.40.05');
        $this->assertCount(1, $documentos->peticiones);
        $this->assertSame(['', '', 99, 'Foto 2026-12-09 10.40.05', 'jpg', $jpeg], [$documentos->peticiones[0]['delegacion'],
            $documentos->peticiones[0]['operacion_serie'], $documentos->peticiones[0]['operacion_codigo'], $documentos->peticiones[0]['nombre'],
            $documentos->peticiones[0]['extension'], $documentos->peticiones[0]['contenido']]);

        // Un reintento no la duplica
        $this->web()->postJson('/api/web/muestreo/fotos', $foto)->assertCreated();
        $this->assertCount(1, $documentos->peticiones);

        // La de una visita va a su recogida
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.0.id');
        $this->web()->postJson('/api/web/muestreo/fotos', ['uuid' => '3f2b8c1e-0000-4000-8000-000000000032', 'visita' => $visita,
            'tomada' => '2026-12-09T09:10:00', 'contenido' => base64_encode($jpeg)])->assertCreated();
        $this->assertSame([5, null], [$documentos->peticiones[1]['recogida_codigo'], $documentos->peticiones[1]['operacion_codigo'] ?? null]);

        // De una toma que no ha llegado, o lo que no es una foto
        $this->web()->postJson('/api/web/muestreo/fotos', ['toma' => '3f2b8c1e-0000-4000-8000-0000000000ff'] + $foto)->assertNotFound();
        $this->web()->postJson('/api/web/muestreo/fotos', ['contenido' => base64_encode('GIF89a')] + $foto)->assertStatus(422);

        // El acta de la visita: un PDF en los documentos de la recogida
        $pdf = "%PDF-1.3\n".random_bytes(500);
        $acta = ['uuid' => '3f2b8c1e-0000-4000-8000-000000000033', 'tipo' => 'acta', 'visita' => $visita,
            'tomada' => '2026-12-09T11:00:00', 'contenido' => 'data:application/pdf;base64,'.base64_encode($pdf)];
        $this->web()->postJson('/api/web/muestreo/fotos', $acta)->assertCreated()->assertJsonPath('documento', 'Acta 2026-12-09 11.00.00');
        $this->assertSame([5, 'pdf', 'Acta de la visita', $pdf], [$documentos->peticiones[2]['recogida_codigo'],
            $documentos->peticiones[2]['extension'], $documentos->peticiones[2]['descripcion'], $documentos->peticiones[2]['contenido']]);
        // Solo de una visita y solo PDF
        $this->web()->postJson('/api/web/muestreo/fotos', ['uuid' => '3f2b8c1e-0000-4000-8000-000000000034', 'visita' => null,
            'toma' => '3f2b8c1e-0000-4000-8000-000000000030'] + $acta)->assertNotFound();
        $this->web()->postJson('/api/web/muestreo/fotos', ['uuid' => '3f2b8c1e-0000-4000-8000-000000000035',
            'contenido' => base64_encode($jpeg)] + $acta)->assertStatus(422);

        // La visita lista sus actas guardadas (no las fotos ni lo de otras recogidas)
        Schema::connection('dynamic')->table('DOCFAT', function (Blueprint $t) {
            $t->integer('FAT1COD')->nullable();
        });
        $db->table('DOCFAT')->where('FATCNOM', 'Acta 2026-12-09 11.00.00')->update(['FAT1COD' => 7]);
        $actas = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('actas');
        $this->assertSame([['id' => VeolabWebInformes::id(['', 7]), 'nombre' => 'Acta 2026-12-09 11.00.00']], $actas);
        // Un documento que no es un acta de esta visita no se entrega
        $this->web()->get('/api/web/muestreo/visitas/'.$visita.'/actas/'.VeolabWebInformes::id(['', 8]))->assertNotFound();

        // Las fotos guardadas de la visita; una foto que no es de una toma o visita suya no se entrega
        $db->table('DOCFAT')->where('FATCNOM', 'Foto 2026-12-09 09.10.00')->update(['FAT1COD' => 9]);
        $this->assertSame([['id' => VeolabWebInformes::id(['', 9]), 'nombre' => 'Foto 2026-12-09 09.10.00']],
            $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('fotos'));
        $this->web()->get('/api/web/muestreo/fotos/'.VeolabWebInformes::id(['', 7]))->assertNotFound();

        // Una foto más de una toma ya hecha, por su muestra (aquí, la operación 99 como no programada)
        $this->web()->postJson('/api/web/muestreo/fotos', ['uuid' => '3f2b8c1e-0000-4000-8000-000000000036',
            'muestra' => VeolabWebInformes::id(['O', '', '', 99]), 'tomada' => '2026-12-09T12:00:00', 'contenido' => base64_encode($jpeg)])
            ->assertCreated();
        $this->assertSame([99, 'Foto 2026-12-09 12.00.00'], [end($documentos->peticiones)['operacion_codigo'], end($documentos->peticiones)['nombre']]);
    }

    // --- Muestreo acreditado (Veolab 3.2) ------------------------------------------------------

    private const PNT = ['', 'MUE1'];

    /**
     * Estructura de Veolab 3.2 y un laboratorio que la usa: el procedimiento PNT-01 (acreditado) que
     * propone el servicio S1, el pHmetro A (vencido) y el B, y Marta autorizada.
     */
    private function muestreoAcreditado(array $casillas = [], bool $campo = true): void
    {
        $this->tecnicasInSitu();
        $this->tablasCampos();
        $schema = Schema::connection('dynamic');
        $columnas = [
            'LABTEC' => ['TECBMUE', 'TECCMET', 'TECBBAJ', 'TECDACR'], 'LABSER' => ['TEM2DEL', 'TEM2COD'],
            'LABOPE' => ['TEM2DEL', 'TEM2COD', 'OPECPMU', 'OPEDPMU'], 'LABRES' => ['EQM2DEL', 'EQM2COD', 'SEM2COD'],
            'LABCON' => ['CONCNAC', 'CONBMEQ', 'CONBMCO', 'CONBMBL', 'CONBMFI', 'CONCAUT', 'CONCVEN'], 'LABRCG' => ['RCGTFIR'],
        ];
        foreach ($columnas as $tabla => $nuevas) {
            $schema->table($tabla, function (Blueprint $t) use ($nuevas) {
                foreach ($nuevas as $c) {
                    $t->string($c)->nullable();
                }
            });
        }
        $tablas = [
            'LABRMU' => ['RMU1COD', 'RMUCTIP', 'RMUTSER', 'RMUTDIS', 'RMUBEDI', 'RMUCMOT', 'RMUCANT', 'RMUCNUE', 'RMUCHAS', 'OPE2DEL', 'OPE2SER',
                'OPE2COD', 'RCG2DEL', 'RCG2SER', 'RCG2COD', 'USU2DEL', 'USU2COD', 'RMUCUSU'],
            'LABTYQ' => ['TEC3DEL', 'TEC3COD', 'PRD3DEL', 'PRD3COD', 'TYQNGRU', 'TYQBPRE'],
            'ALMPRD' => ['DEL3COD', 'PRD1COD', 'PRDCDES', 'PRDBEQU'],
            'ALMSEL' => ['PRD3DEL', 'PRD3COD', 'SEL1COD', 'SELCESA', 'SELDCAL', 'SELDVER', 'SELDMAN', 'SELDCAD'],
            'ALMMOV' => ['DEL3COD', 'MOV1COD', 'MOVCTIP', 'MOVDFEC', 'MOVNCAN', 'PRD2DEL', 'PRD2COD', 'SEL2COD', 'OPE2DEL', 'OPE2SER', 'OPE2COD',
                'TEC2DEL', 'TEC2COD', 'USU2DEL', 'USU2COD'],
            'GRHAUT' => ['EMP3DEL', 'EMP3COD', 'TEC3DEL', 'TEC3COD', 'AUTCEST', 'AUTDCAD'],
        ];
        foreach ($tablas as $tabla => $campos) {
            $schema->create($tabla, function (Blueprint $t) use ($campos, $tabla) {
                foreach ($campos as $c) {
                    $t->string($c)->nullable();
                }
                if ($tabla === 'LABRMU') {
                    $t->unique('RMU1COD');
                }
            });
        }
        (new \ReflectionProperty(VeolabAuthorizations::class, 'available'))->setValue(null, []);
        VeolabEsquema::olvidar();
        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert(['MOD1COD' => 'ALM', 'MODBACT' => 'T']);
        $db->table('LABCON')->insert($casillas + ['CON1COD' => 1, 'CONCAUT' => 'A', 'CONCVEN' => 'A', 'CONCNAC' => '123/LE456']);
        $db->table('LABTEC')->insert(['DEL3COD' => '', 'TEC1COD' => 'MUE1', 'TECCNOM' => 'Muestreo de aguas', 'TECCMET' => 'PNT-01 rev. 3',
            'TECBMUE' => 'T', 'TECDACR' => '2025-01-10']);
        $db->table('LABSER')->where('SER1COD', 'S1')->update(['TEM2DEL' => '', 'TEM2COD' => 'MUE1']);
        if ($campo) {
            $db->table('LABAUT')->insert(['DEL3COD' => '', 'AUT1COD' => 50, 'AUTCTIP' => 'O', 'AUTCTDD' => 'X', 'AUTCFOR' => 'OPECPMU', 'AUTBBAJ' => 'F']);
        }
        foreach (['A' => '2026-12-01', 'B' => '2027-06-01'] as $serie => $calibracion) {
            $db->table('ALMPRD')->insert(['DEL3COD' => '', 'PRD1COD' => 'PH'.$serie, 'PRDCDES' => 'pHmetro', 'PRDBEQU' => 'T']);
            $db->table('ALMSEL')->insert(['PRD3DEL' => '', 'PRD3COD' => 'PH'.$serie, 'SEL1COD' => $serie, 'SELCESA' => 'U', 'SELDCAL' => $calibracion]);
            $db->table('LABTYQ')->insert(['TEC3DEL' => '', 'TEC3COD' => 'PH', 'PRD3DEL' => '', 'PRD3COD' => 'PH'.$serie, 'TYQNGRU' => 1,
                'TYQBPRE' => $serie === 'B' ? 'T' : null]);
        }
        $db->table('GRHAUT')->insert(['EMP3DEL' => '', 'EMP3COD' => 7, 'TEC3DEL' => '', 'TEC3COD' => 'MUE1', 'AUTCEST' => 'A']);
    }

    /** Operaciones y resultados falsos que guardan como los de verdad lo que aquí importa; $rechazar: el 422 de los resultados. */
    /** $soloCon: rechaza los resultados solo si entre ellos va esa técnica. */
    private function tomaSimulada(?string $rechazar = null, ?string $soloCon = null): object
    {
        $db = DB::connection('dynamic');
        $operaciones = new class($db)
        {
            public function __construct(private $db) {}

            public function generateFromPlanning($request)
            {
                $o = $request->json('operacion');
                $this->db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => 99, 'OPENEST' => 0, 'OPEBANU' => 'F',
                    'CLI2DEL' => '', 'CLI2COD' => 'C00002', 'PLO2DEL' => '', 'PLO2COD' => $request->json('codigo'), 'FEP2COD' => 1,
                    'EMP2DEL' => '', 'EMP2COD' => $o['empleado_recolector_codigo'], 'OPETREC' => $o['fecha_recogida'], 'OPECUUI' => $o['uuid']]);
                $this->db->table('LABRES')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 99, 'TEC3DEL' => '', 'TEC3COD' => 'PH', 'RESCNOM' => 'pH in situ', 'RESNORD' => 1]);
                $this->db->table('LABOYS')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 99, 'SER3DEL' => '', 'SER3COD' => 'S1', 'OYSNPOS' => 1]);
                $this->db->table('ALMMOV')->insert(['DEL3COD' => '', 'MOV1COD' => 1, 'MOVCTIP' => 'U', 'PRD2DEL' => '', 'PRD2COD' => 'PHB', 'SEL2COD' => 'B',
                    'OPE2DEL' => '', 'OPE2SER' => '', 'OPE2COD' => 99, 'TEC2DEL' => '', 'TEC2COD' => 'PH']);

                return response()->json(['data' => ['delegacion' => '', 'serie' => '', 'codigo' => 99]], 201);
            }

            public function update($request)
            {
                $o = $request->json()->all();
                $this->db->table('LABOPE')->where('OPE1COD', 99)->update(['OPETREC' => $o['fecha_recogida']]
                    + (isset($o['empleado_recolector_codigo']) ? ['EMP2COD' => $o['empleado_recolector_codigo']] : []));

                return response()->json(['data' => []]);
            }
        };
        $this->app->instance(OperacionController::class, $operaciones);
        $this->app->instance(ResultadoController::class, new class($db, $rechazar, $soloCon)
        {
            public function __construct(private $db, private ?string $rechazar, private ?string $soloCon) {}

            public function update($request)
            {
                if ($this->rechazar !== null && ($this->soloCon === null || in_array($this->soloCon, array_column($request->json('tecnicas'), 'tecnica_codigo'), true))) {
                    return response()->json(['message' => $this->rechazar], 422);
                }
                foreach ($request->json('tecnicas') as $t) {
                    $this->db->table('LABCOR')->where('OPE3COD', 99)->where('TEC3COD', $t['tecnica_codigo'])->delete();
                    $this->db->table('LABCOR')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 99, 'TEC3DEL' => '', 'TEC3COD' => $t['tecnica_codigo'],
                        'COR1COD' => 1, 'CORCVAL' => $t['valores']['A']]);
                }

                return response()->json(['message' => 'ok']);
            }
        });

        return $operaciones;
    }

    /** Toma la muestra de Bodegas Sur (planificación 20); devuelve [respuesta, id de la muestra]. */
    private function tomarAcreditada(array $datos = []): array
    {
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0.id');

        return [$this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/tomar", $datos + ['uuid' => '3f2b8c1e-0000-4000-8000-000000000070',
            'tomada' => '2026-12-09T10:20:00', 'registrada' => '2026-12-09T10:21:30']), $muestra];
    }

    private static function equipo(string $serie): string
    {
        return VeolabWebInformes::id(['', 'PH'.$serie, $serie]);
    }

    public function test_sin_activar_nada_no_hay_muestreo_acreditado(): void
    {
        $this->muestreoAcreditado([], false);
        $this->tomaSimulada();
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/muestreo')->assertOk()->assertJsonPath('acreditacion', null);
        [$r, $muestra] = $this->tomarAcreditada(['procedimiento' => VeolabWebInformes::id(self::PNT)]);
        $r->assertOk()->assertJsonPath('avisos', []);
        $db = DB::connection('dynamic');
        $this->assertNull($db->table('LABOPE')->where('OPE1COD', 99)->value('TEM2COD'));
        $this->assertSame(0, $db->table('LABRMU')->count());
        $toma = $this->web()->getJson("/api/web/muestreo/muestras/{$muestra}/toma")->assertOk()->json();
        $this->assertSame([[], false], [$toma['historial'], $toma['firmada']]);
        $this->assertArrayNotHasKey('procedimiento', $toma);
    }

    public function test_lo_que_recibe_la_web_del_muestreo_acreditado(): void
    {
        $this->muestreoAcreditado(['CONBMEQ' => 'T', 'CONBMCO' => 'T', 'CONCCAO' => 'OPECLUR;OPECPMU']);
        $this->entrarTecnico()->assertOk();
        $a = $this->web()->getJson('/api/web/muestreo')->assertOk()->json('acreditacion');
        $this->assertSame([true, 'avisar', true, 'avisar', true, false, false, '123/LE456'], [$a['procedimiento']['obligatorio'], $a['autorizaciones'],
            $a['equipos'], $a['vencidos'], $a['motivo'], $a['bloqueo'], $a['firma'], $a['numero']]);
        $this->assertSame([['id' => VeolabWebInformes::id(self::PNT), 'nombre' => 'Muestreo de aguas', 'metodo' => 'PNT-01 rev. 3', 'acreditado' => true,
            'documento' => null, 'personas' => [VeolabWebInformes::id(['', 7]) => ['autorizado' => true, 'caduca' => null]]]], $a['procedimiento']['lista']);

        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $muestra = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0');
        $this->assertSame(VeolabWebInformes::id(self::PNT), $muestra['procedimiento_propuesto']);
        $this->assertSame([[self::equipo('A'), 'pHmetro (A)', '2026-12-01', false], [self::equipo('B'), 'pHmetro (B)', '2027-06-01', true]],
            array_map(fn ($e) => [$e['id'], $e['nombre'], $e['vence'], $e['predeterminado']], $muestra['medidas'][0]['equipos']));

        // Dos servicios con procedimientos distintos: no se propone ninguno
        $db = DB::connection('dynamic');
        $db->table('LABTEC')->insert(['DEL3COD' => '', 'TEC1COD' => 'MUE2', 'TECCNOM' => 'Muestreo de vinos', 'TECBMUE' => 'T']);
        $db->table('LABSER')->insert(['DEL3COD' => '', 'SER1COD' => 'S2', 'SERCNOM' => 'Vinos', 'TEM2DEL' => '', 'TEM2COD' => 'MUE2']);
        $db->table('LABPYS')->insert(['PLO3DEL' => '', 'PLO3COD' => 20, 'SER3DEL' => '', 'SER3COD' => 'S2', 'PYSNPOS' => 2]);
        $this->assertNull($this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0.procedimiento_propuesto'));
    }

    public function test_la_toma_guarda_el_procedimiento_el_equipo_y_su_registro(): void
    {
        $this->muestreoAcreditado(['CONBMEQ' => 'T']);
        $this->tomaSimulada();
        $this->entrarTecnico()->assertOk();
        $ph = VeolabWebInformes::id(['', 'PH']);
        // Un dispositivo que no envía el procedimiento: se pone el del servicio
        $datos = ['medidas' => [$ph => '7,4'], 'equipos' => [$ph => self::equipo('B')], 'hora_editada' => true];
        [$r, $muestra] = $this->tomarAcreditada($datos);
        $r->assertOk()->assertJsonPath('avisos', []);
        $db = DB::connection('dynamic');
        $op = $db->table('LABOPE')->where('OPE1COD', 99)->first();
        $this->assertSame(['MUE1', 'PNT-01 rev. 3', '2025-01-10'], [$op->TEM2COD, $op->OPECPMU, $op->OPEDPMU]);
        $res = $db->table('LABRES')->where('OPE3COD', 99)->first();
        $this->assertSame(['PHB', 'B'], [$res->EQM2COD, $res->SEM2COD]);
        $fila = $db->table('LABRMU')->first();
        $this->assertSame(['T', '2026-12-09 10:00:00', '2026-12-09 10:21:30', 'T', '99', 'tecnico1'],
            [$fila->RMUCTIP, $fila->RMUTSER, $fila->RMUTDIS, $fila->RMUBEDI, (string) $fila->OPE2COD, $fila->USU2COD]);

        // Un reintento no lo repite
        $this->web()->postJson("/api/web/muestreo/muestras/{$muestra}/tomar", $datos + ['uuid' => '3f2b8c1e-0000-4000-8000-000000000070',
            'tomada' => '2026-12-09T10:20:00'])->assertOk();
        $this->assertSame(1, $db->table('LABRMU')->count());

        $toma = $this->web()->getJson("/api/web/muestreo/muestras/{$muestra}/toma")->json();
        $this->assertSame(['id' => VeolabWebInformes::id(self::PNT), 'nombre' => 'Muestreo de aguas', 'metodo' => 'PNT-01 rev. 3', 'acreditado' => true],
            $toma['procedimiento']);
        $this->assertSame('pHmetro (B)', $toma['medido'][0]['equipo']);
        $this->assertSame([self::equipo('B'), true], [$toma['medidas'][0]['equipo'], $toma['historial'][0]['hora_editada']]);

        // Si el PNT cambia después, la muestra conserva la edición con la que se tomó
        $db->table('LABTEC')->where('TEC1COD', 'MUE1')->update(['TECCMET' => 'PNT-01 rev. 4']);
        $this->assertSame('PNT-01 rev. 3', $this->web()->getJson("/api/web/muestreo/muestras/{$muestra}/toma")->json('procedimiento.metodo'));

        // Una acreditación posterior a la toma (la puede guardar el escritorio) no cuenta; la del mismo día, sí
        foreach (['2026-12-10 00:00:00' => false, '2026-12-09 00:00:00' => true] as $acreditacion => $esperado) {
            $db->table('LABOPE')->where('OPE1COD', 99)->update(['OPETREC' => '2026-12-09 10:20:00', 'OPEDPMU' => $acreditacion]);
            $this->assertSame($esperado, $this->web()->getJson("/api/web/muestreo/muestras/{$muestra}/toma")->json('procedimiento.acreditado'));
        }
    }

    public function test_sin_procedimiento_elegido_no_se_pone_el_propuesto(): void
    {
        $this->muestreoAcreditado();
        $this->tomaSimulada();
        $this->entrarTecnico()->assertOk();
        [$r] = $this->tomarAcreditada(['procedimiento' => '']);
        $r->assertOk();
        $this->assertNull(DB::connection('dynamic')->table('LABOPE')->where('OPE1COD', 99)->value('TEM2COD'));
    }

    public function test_lo_que_no_cumple_se_guarda_sin_la_marca_de_acreditado(): void
    {
        $this->muestreoAcreditado(['CONBMEQ' => 'T', 'CONCAUT' => 'B', 'CONCVEN' => '']);
        $db = DB::connection('dynamic');
        $db->table('GRHAUT')->update(['AUTDCAD' => '2026-12-01']);
        $this->tomaSimulada('Equipo vencido');
        $this->entrarTecnico()->assertOk();
        $ph = VeolabWebInformes::id(['', 'PH']);
        [$r, $muestra] = $this->tomarAcreditada(['medidas' => [$ph => '7,4'], 'equipos' => [$ph => self::equipo('A')]]);
        $avisos = implode(' | ', $r->assertOk()->json('avisos'));
        $this->assertStringContainsString('Marta no tiene autorización vigente', $avisos);
        $this->assertStringContainsString('pHmetro (A): próxima calibración 01/12/2026', $avisos);
        $op = $db->table('LABOPE')->where('OPE1COD', 99)->first();
        $this->assertSame(['MUE1', null], [$op->TEM2COD, $op->OPEDPMU]);
        // El uso de almacén es el del equipo elegido, no el predeterminado
        $this->assertSame([['PHA', 'A']], $db->table('ALMMOV')->get()->map(fn ($u) => [$u->PRD2COD, $u->SEL2COD])->all());
        // La medida rechazada no se pierde
        $this->assertSame([['nombre' => 'pH in situ', 'valor' => '7,4']],
            $this->web()->getJson("/api/web/muestreo/muestras/{$muestra}/toma")->json('historial.0.sin_grabar'));
    }

    public function test_una_medida_rechazada_no_deja_fuera_a_las_demas(): void
    {
        $this->muestreoAcreditado(['CONBMEQ' => 'T', 'CONCVEN' => '']);
        $db = DB::connection('dynamic');
        $db->table('LABTEC')->insert(['DEL3COD' => '', 'TEC1COD' => 'TUR', 'TECCNOM' => 'Turbidez', 'TECBCAM' => 'T']);
        $db->table('LABCOT')->insert(['TEC3COD' => 'TUR'] + (array) $db->table('LABCOT')->where('TEC3COD', 'PH')->where('COT1COD', 1)->first());
        $db->table('LABRES')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 99, 'TEC3DEL' => '', 'TEC3COD' => 'TUR', 'RESCNOM' => 'Turbidez', 'RESNORD' => 2]);
        $this->tomaSimulada('Equipo vencido', 'PH');
        $this->entrarTecnico()->assertOk();
        [$ph, $tur] = [VeolabWebInformes::id(['', 'PH']), VeolabWebInformes::id(['', 'TUR'])];
        [$r, $muestra] = $this->tomarAcreditada(['medidas' => [$ph => '7,4', $tur => '0,8']]);
        $this->assertCount(1, array_filter($r->assertOk()->json('avisos'), fn ($a) => str_contains($a, 'Equipo vencido')));
        $this->assertSame(['TUR' => '0,8'], $db->table('LABCOR')->where('OPE3COD', 99)->pluck('CORCVAL', 'TEC3COD')->all());
        $this->assertSame([['nombre' => 'pH in situ', 'valor' => '7,4']],
            $this->web()->getJson("/api/web/muestreo/muestras/{$muestra}/toma")->json('historial.0.sin_grabar'));
    }

    public function test_los_envases_admiten_decimales_con_coma(): void
    {
        $numero = new \ReflectionMethod(\App\Support\VeolabWebMuestreo::class, 'numeroEnvases');
        $this->assertSame([2.5, 2.5, 3.0], array_map(fn ($v) => $numero->invoke(null, $v), ['2,5', '2.5', '3']));
    }

    public function test_sin_autorizacion_registrada_solo_avisa(): void
    {
        $this->muestreoAcreditado(['CONCAUT' => 'B']);
        DB::connection('dynamic')->table('GRHAUT')->delete();
        $this->tomaSimulada();
        $this->entrarTecnico()->assertOk();
        [$r] = $this->tomarAcreditada();
        $r->assertOk()->assertJsonPath('avisos', ['Marta no tiene autorización registrada para Muestreo de aguas']);
        $this->assertNotNull(DB::connection('dynamic')->table('LABOPE')->where('OPE1COD', 99)->value('OPEDPMU'));
    }

    public function test_quien_organiza_puede_indicar_quien_la_tomo(): void
    {
        $this->muestreoAcreditado();
        $db = DB::connection('dynamic');
        $db->table('GRHAUT')->insert(['EMP3DEL' => '', 'EMP3COD' => 8, 'TEC3DEL' => '', 'TEC3COD' => 'MUE1', 'AUTCEST' => 'A']);
        $this->tomaSimulada();
        $this->entrarTecnico()->assertOk();
        // Sin organizar, siempre el de la ruta
        [$r] = $this->tomarAcreditada(['tomador' => VeolabWebInformes::id(['', 8])]);
        $r->assertOk();
        $this->assertSame(7, (int) $db->table('LABOPE')->where('OPE1COD', 99)->value('EMP2COD'));

        foreach (['LABOPE' => 'OPE1COD', 'LABRES' => 'OPE3COD', 'LABOYS' => 'OPE3COD', 'ALMMOV' => 'OPE2COD', 'LABRMU' => 'OPE2COD'] as $tabla => $c) {
            $db->table($tabla)->where($c, 99)->delete();
        }
        $db->table('ACCMOD')->insert(['MOD1COD' => 'PLA', 'MODBACT' => 'T']);
        $db->table('ACCPYF')->insert(['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_PLA', 'PYFNACC' => 3]);
        [$r] = $this->tomarAcreditada(['tomador' => VeolabWebInformes::id(['', 8])]);
        $r->assertOk();
        $this->assertSame(8, (int) $db->table('LABOPE')->where('OPE1COD', 99)->value('EMP2COD'));
    }

    public function test_corregir_pide_motivo_y_deja_historial(): void
    {
        $this->muestreoAcreditado(['CONBMEQ' => 'T', 'CONBMCO' => 'T']);
        $this->tomaSimulada();
        $this->entrarTecnico()->assertOk();
        $ph = VeolabWebInformes::id(['', 'PH']);
        [, $muestra] = $this->tomarAcreditada(['medidas' => [$ph => '7,4'], 'equipos' => [$ph => self::equipo('B')]]);
        $url = "/api/web/muestreo/muestras/{$muestra}/toma";
        $cambio = ['tomada' => '2026-12-09T10:25:00', 'medidas' => [$ph => '7,5']];
        $this->web()->putJson($url, $cambio)->assertStatus(422)->assertJsonPath('message', 'Indica el motivo de la corrección');
        $db = DB::connection('dynamic');
        $this->assertSame(['7,4', '2026-12-09 10:20:00'], [$db->table('LABCOR')->where('OPE3COD', 99)->value('CORCVAL'), $db->table('LABOPE')->where('OPE1COD', 99)->value('OPETREC')]);

        $toma = $this->web()->putJson($url, $cambio + ['motivo' => 'Lectura mal anotada'])->assertOk()->json();
        $ultima = $toma['historial'][1];
        $this->assertSame(['correccion', 'Lectura mal anotada'], [$ultima['tipo'], $ultima['motivo']]);
        $this->assertSame([['campo' => '@tomada', 'antes' => '2026-12-09T10:20:00', 'ahora' => '2026-12-09T10:25:00'],
            ['campo' => 'pH in situ', 'antes' => '7,4 · pHmetro (B)', 'ahora' => '7,5 · pHmetro (B)']], $ultima['cambios']);

        // Solo el equipo: el vencido quita la marca de acreditado
        $toma = $this->web()->putJson($url, ['tomada' => '2026-12-09T10:25:00', 'equipos' => [$ph => self::equipo('A')], 'motivo' => 'Era el otro'])->assertOk()->json();
        $this->assertSame([false, 'pHmetro (A)'], [$toma['procedimiento']['acreditado'], $toma['medido'][0]['equipo']]);
        $this->assertCount(1, $toma['avisos']);

        // Sin indicar el equipo tampoco es acreditada, y su uso de almacén se quita; con uno vigente, vuelve
        $usos = fn () => $db->table('ALMMOV')->where('MOVCTIP', 'U')->where('OPE2COD', 99)->pluck('SEL2COD')->all();
        $this->assertSame(['A'], $usos());
        $toma = $this->web()->putJson($url, ['tomada' => '2026-12-09T10:25:00', 'equipos' => [$ph => ''], 'motivo' => 'No se sabe'])->assertOk()->json();
        $this->assertFalse($toma['procedimiento']['acreditado']);
        $this->assertStringContainsString('falta indicar el equipo', $toma['avisos'][0]);
        $this->assertSame([], $usos());
        $toma = $this->web()->putJson($url, ['tomada' => '2026-12-09T10:25:00', 'equipos' => [$ph => self::equipo('B')], 'motivo' => 'Era el B'])->assertOk()->json();
        $this->assertTrue($toma['procedimiento']['acreditado']);
        $this->assertSame(['B'], $usos());
    }

    public function test_la_visita_firmada_se_bloquea_y_se_reabre_con_motivo(): void
    {
        $this->muestreoAcreditado(['CONBMBL' => 'T'], false);
        $this->tomaSimulada();
        $this->entrarTecnico()->assertOk();
        $db = DB::connection('dynamic');
        $db->table('LABOPE')->where('OPE1COD', 3)->update(['OPETREC' => '2026-12-09 09:00:00', 'EMP2DEL' => '', 'EMP2COD' => 7]);
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.0.id');
        $toma = '/api/web/muestreo/muestras/'.VeolabWebInformes::id(['O', '', '', 3]).'/toma';
        $this->web()->postJson("/api/web/muestreo/visitas/{$visita}/reabrir", ['motivo' => 'x'])->assertStatus(422);

        $firma = ['firma' => 'Ana', 'firmada' => '2026-12-09T09:30:00'];
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, $firma)->assertOk();
        // El reintento de la misma firma vale; otra, no; la salida, sí
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, $firma)->assertOk();
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, ['firma' => 'Otra', 'firmada' => '2026-12-09T09:40:00'])->assertStatus(422);
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, ['salida' => '2026-12-09T09:45:00'])->assertOk();
        $this->assertSame(['F'], $db->table('LABRMU')->pluck('RMUCTIP')->all());
        $this->assertTrue($this->web()->getJson($toma)->json('firmada'));
        $this->web()->putJson($toma, ['tomada' => '2026-12-09T09:05:00'])->assertStatus(422);

        $this->web()->postJson("/api/web/muestreo/visitas/{$visita}/reabrir", ['motivo' => 'Hora equivocada'])->assertOk()->assertJsonPath('firma', null);
        $fila = $db->table('LABRMU')->where('RMUCTIP', 'R')->first();
        $this->assertSame(['Hora equivocada', '{"firma":"Ana","firmada":"2026-12-09T09:30:00"}'], [$fila->RMUCMOT, $fila->RMUCANT]);
        $this->assertFalse($this->web()->getJson($toma)->json('firmada'));
        $this->web()->putJson('/api/web/muestreo/visitas/'.$visita, ['firma' => 'Ana', 'firmada' => '2026-12-09T09:50:00'])->assertOk();

        // La visita cuenta lo registrado: firma, reapertura (con la firma quitada) y firma de nuevo
        $historial = collect($this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->assertOk()->json('historial'));
        $this->assertEqualsCanonicalizing(['firma', 'reapertura', 'firma'], $historial->pluck('tipo')->all());
        $reapertura = $historial->firstWhere('tipo', 'reapertura');
        $this->assertSame(['Hora equivocada', 'Ana', '2026-12-09T09:30:00'], [$reapertura['motivo'], $reapertura['firma'], $reapertura['firmada']]);
    }

    public function test_lo_medido_en_campo_se_comprueba_con_la_fecha_de_la_toma(): void
    {
        $this->muestreoAcreditado();
        $uso = ['MOVCTIP' => 'U', 'PRD2DEL' => '', 'PRD2COD' => 'PHA', 'SEL2COD' => 'A', 'OPE2DEL' => '', 'OPE2SER' => '', 'OPE2COD' => 99, 'TEC2DEL' => ''];
        // El pHmetro A vence el 1-12-2026: lo usan una medida en campo y un parámetro del laboratorio
        DB::connection('dynamic')->table('ALMMOV')->insert([$uso + ['TEC2COD' => 'PH'], $uso + ['TEC2COD' => 'LAB']]);
        $vencidas = fn (...$args) => array_keys(VeolabStock::expiredEquipment('', '', 99, ...$args));
        $enCampo = ["\x1BPH" => true];
        $this->assertSame(["\x1BLAB", "\x1BPH"], $vencidas('2026-12-03'));
        $this->assertSame(["\x1BLAB"], $vencidas('2026-12-03', '2026-11-30', $enCampo));
        $this->assertSame(["\x1BPH"], $vencidas('2026-11-30', '2026-12-03', $enCampo));
        $this->assertSame(["\x1BLAB", "\x1BPH"], $vencidas('2026-12-03', null, $enCampo));
    }

    public function test_condiciones_ambientales_y_desviaciones_se_piden_solo_si_se_activan(): void
    {
        $this->muestreoAcreditado();
        Schema::connection('dynamic')->table('LABOPE', function (Blueprint $t) {
            $t->string('OPECAMB')->nullable();
            $t->string('OPECDSV')->nullable();
        });
        VeolabEsquema::olvidar();
        $this->tomaSimulada();
        $db = DB::connection('dynamic');
        $this->entrarTecnico()->assertOk();
        $campos = fn () => array_values(array_intersect(array_column($this->web()->getJson('/api/web/muestreo/campos')->json('campos'), 'id'), ['F:OPECAMB', 'F:OPECDSV']));
        $this->assertSame([], $campos());
        foreach (['OPECAMB' => 60, 'OPECDSV' => 61] as $columna => $codigo) {
            $db->table('LABAUT')->insert(['DEL3COD' => '', 'AUT1COD' => $codigo, 'AUTCTIP' => 'O', 'AUTCTDD' => 'X', 'AUTCFOR' => $columna, 'AUTBBAJ' => 'F']);
        }
        $this->assertSame(['F:OPECAMB', 'F:OPECDSV'], $campos());

        [, $muestra] = $this->tomarAcreditada();
        $db->table('LABOPE')->where('OPE1COD', 99)->update(['OPECAMB' => 'Lluvia, 8 ºC', 'OPECDSV' => 'Sin purgar']);
        $toma = $this->web()->getJson("/api/web/muestreo/muestras/{$muestra}/toma")->assertOk()->json();
        $this->assertSame(['Lluvia, 8 ºC', 'Sin purgar'], array_column($toma['campos'], 'valor'));
        // Y con la visita, para el acta
        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.1.id');
        $this->assertSame(['F:OPECAMB' => 'Lluvia, 8 ºC', 'F:OPECDSV' => 'Sin purgar'],
            $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('muestras.0.condiciones'));
    }

    public function test_la_firma_del_muestreador_solo_si_se_usa(): void
    {
        $this->muestreoAcreditado(['CONBMFI' => 'T'], false);
        $db = DB::connection('dynamic');
        if (! Schema::connection('dynamic')->hasTable('ACCFIR')) {
            Schema::connection('dynamic')->create('ACCFIR', function (Blueprint $t) {
                foreach (['DEL3COD', 'USU3COD'] as $c) {
                    $t->string($c)->nullable();
                }
                $t->integer('FIR1COD')->nullable();
                $t->integer('FIRNTAM')->nullable();
                $t->binary('FIRLIMA')->nullable();
            });
        }
        $this->entrarTecnico()->assertOk();
        $this->web()->get('/api/web/muestreo/mi-firma')->assertNotFound();
        $db->table('ACCFIR')->insert([['DEL3COD' => '', 'USU3COD' => 'tecnico1', 'FIR1COD' => 2, 'FIRNTAM' => 3, 'FIRLIMA' => 'def'],
            ['DEL3COD' => '', 'USU3COD' => 'tecnico1', 'FIR1COD' => 1, 'FIRNTAM' => 3, 'FIRLIMA' => 'BMc']]);
        $r = $this->web()->get('/api/web/muestreo/mi-firma')->assertOk();
        $this->assertSame(['BMcdef', 'image/bmp'], [$r->getContent(), $r->headers->get('Content-Type')]);
        $db->table('LABCON')->update(['CONBMFI' => 'F', 'CONBMCO' => 'T']);
        $this->web()->get('/api/web/muestreo/mi-firma')->assertNotFound();
    }

    public function test_el_acta_queda_en_el_registro_con_su_huella_y_el_documento_del_procedimiento_se_puede_ver(): void
    {
        $this->muestreoAcreditado();
        $schema = Schema::connection('dynamic');
        $schema->create('DOCFAT', function (Blueprint $t) {
            foreach (['DEL3COD', 'FATCNOM', 'FATCTIP', 'OPE2SER', 'RCG2SER', 'TEC2COD', 'FATBZIP', 'DIR2DEL'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['FAT1COD', 'OPE2COD', 'RCG2COD', 'DIR2COD', 'VER2COD'] as $c) {
                $t->integer($c)->nullable();
            }
        });
        $this->app->instance(DocumentoController::class, new class
        {
            public function store($request)
            {
                return response()->json(['data' => []], 201);
            }
        });
        $db = DB::connection('dynamic');
        $doc = ['DEL3COD' => '', 'FATCTIP' => 'pdf', 'TEC2COD' => 'MUE1', 'VER2COD' => 4];
        $db->table('DOCFAT')->insert([['FAT1COD' => 1, 'DIR2COD' => 2, 'FATCNOM' => 'PNT-01'] + $doc,
            ['FAT1COD' => 9, 'DIR2COD' => 0, 'FATCNOM' => 'En la papelera'] + $doc]);
        $this->entrarTecnico()->assertOk();
        $this->assertSame(['nombre' => 'PNT-01', 'edicion' => '1.4'],
            $this->web()->getJson('/api/web/muestreo')->json('acreditacion.procedimiento.lista.0.documento'));
        $this->web()->get('/api/web/muestreo/procedimientos/'.VeolabWebInformes::id(['', 'PH']))->assertNotFound();

        $visita = $this->web()->getJson('/api/web/muestreo/ruta?fecha=2026-12-09')->json('visitas.0.id');
        $this->assertSame(VeolabWebInformes::id(['', 7]), $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('recolector'));
        $pdf = "%PDF-1.3\nacta";
        $this->web()->postJson('/api/web/muestreo/fotos', ['uuid' => '3f2b8c1e-0000-4000-8000-000000000080', 'tipo' => 'acta', 'visita' => $visita,
            'tomada' => '2026-12-09T11:00:00', 'contenido' => base64_encode($pdf)])->assertCreated();
        $fila = $db->table('LABRMU')->first();
        $this->assertSame(['A', hash('sha256', $pdf), '5'], [$fila->RMUCTIP, $fila->RMUCHAS, (string) $fila->RCG2COD]);
        $acta = $this->web()->getJson('/api/web/muestreo/visitas/'.$visita)->json('historial.0');
        $this->assertSame(['acta', 'Acta 2026-12-09 11.00.00', hash('sha256', $pdf)], [$acta['tipo'], $acta['documento'], $acta['huella']]);
    }
}
