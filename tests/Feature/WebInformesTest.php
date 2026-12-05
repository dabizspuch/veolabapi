<?php

namespace Tests\Feature;

use App\Support\VeolabWebInformes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Informes de Veolab Web (/api/web/informes): qué operaciones, campos,
 * resultados e informes ve cada usuario según su perfil, y el PDF.
 *
 * Cliente C00001 (cliente1, perfil 5, estados 4 a 7):
 *   1 Enviada con informe visible y PDF, resultados con marca
 *   2 Finalizada con informe no visible
 *   3 Anulada; 4 Registrada (fuera del rango); 5 de otro cliente
 */
class WebInformesTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\nprueba de informe\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        // Los informes de prueba son de noviembre de 2026: «nuevo» depende de la fecha de hoy
        $this->travelTo(new \DateTimeImmutable('2026-11-20 12:00:00', new \DateTimeZone('Europe/Madrid')));
        $this->prepararLaboratorioWeb();
        $this->crearTablasInformes();
        $this->entrar()->assertOk();
    }

    protected function tearDown(): void
    {
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function crearTablasInformes(): void
    {
        $tablas = [
            'ACCPER' => ['s' => ['DEL3COD', 'PERCCAO', 'PERCCAR'], 'i' => ['PER1COD', 'PERNESD', 'PERNESH']],
            'ACCCFC' => ['s' => ['CFCCNOM'], 'i' => []],
            'LABOPE' => [
                's' => ['DEL3COD', 'OPE1SER', 'OPECINF', 'OPEBANU', 'CLI2DEL', 'CLI2COD', 'OPECREF', 'OPECDES', 'PUM2COD',
                    'OPECLUR', 'OPECREC', 'OPECTEM', 'OPECOBS', 'MAT2DEL', 'MAT2COD', 'TIO2DEL', 'TIO2COD'],
                'i' => ['OPE1COD', 'OPENEST'],
                'd' => ['OPETREC', 'OPETREP', 'OPEDENV', 'OPEDREG', 'OPEDFIN', 'OPEDVAL', 'OPEDINF'],
            ],
            'LABPUM' => ['s' => ['DEL3COD', 'CLI3COD', 'PUM1COD', 'PUMCDES'], 'i' => []],
            'LABMAT' => ['s' => ['DEL3COD', 'MAT1COD', 'MATCDES'], 'i' => []],
            'LABTIO' => ['s' => ['DEL3COD', 'TIO1COD', 'TIOCNOM'], 'i' => []],
            'LABSER' => ['s' => ['DEL3COD', 'SER1COD', 'SERCNOM', 'SERCNOI'], 'i' => []],
            'LABOYS' => ['s' => ['OPE3DEL', 'OPE3SER', 'SER3DEL', 'SER3COD'], 'i' => ['OPE3COD']],
            'LABOYE' => ['s' => ['OPE3DEL', 'OPE3SER', 'EMP3DEL'], 'i' => ['OPE3COD', 'EMP3COD']],
            'LABOYD' => ['s' => ['OPE3DEL', 'OPE3SER', 'DEP3DEL'], 'i' => ['OPE3COD', 'DEP3COD']],
            'GRHEYC' => ['s' => ['EMP3DEL', 'CAR3DEL'], 'i' => ['EMP3COD', 'CAR3COD']],
            'GRHCAR' => ['s' => ['DEL3COD', 'DEP2DEL'], 'i' => ['CAR1COD', 'DEP2COD']],
            'LABIYO' => ['s' => ['OPE3DEL', 'OPE3SER', 'INF3DEL', 'INF3SER', 'IYOBHIS'], 'i' => ['OPE3COD', 'INF3COD']],
            'LABINF' => [
                's' => ['DEL3COD', 'INF1SER', 'INFCVAL', 'INFBVIS', 'INFBSUS', 'INFBVIC'], 'i' => ['INF1COD'],
                'd' => ['INFDCRE', 'INFDENV'],
            ],
            'DOCFAT' => [
                's' => ['DEL3COD', 'DIR2DEL', 'INF2SER', 'FATCNOM', 'FATCNOC', 'FATCTIP', 'FATBZIP'],
                'i' => ['FAT1COD', 'DIR2COD', 'INF2COD', 'VER2COD'],
            ],
            'DOCBLO' => ['s' => ['DEL3COD', 'BLOLCON'], 'i' => ['BLO1COD', 'FAT3COD', 'VER3COD', 'BLONTAM']],
            'LABRES' => [
                's' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'RESCNOM', 'RESCNOI', 'RESCPAR', 'RESCCAS', 'RESCUNI',
                    'RESCMEA', 'RESCMET', 'RESCNOR', 'RESCLIM', 'RESCINC', 'RESCOBS'],
                'i' => ['OPE3COD', 'RESNORD'], 'd' => ['RESDACR'],
            ],
            'LABCOR' => [
                's' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'CORCVAL', 'CORCTIT', 'CORBINF', 'CORBACT', 'MAR2DEL', 'MAR2COD'],
                'i' => ['OPE3COD', 'COR1COD'],
            ],
            'LABMAR' => ['s' => ['DEL3COD', 'MAR1COD', 'MARCDES', 'MARCSUS', 'MARCESF'], 'i' => ['MARNCOF', 'MARNCOB']],
            'ACCUYV' => ['s' => ['DEL3COD', 'USU3COD', 'VEN1COD', 'UYVCCAM', 'UYVCBUS'], 'i' => ['UYVNVIS', 'UYVNALV', 'UYVNANV', 'UYVNESV']],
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

        $db = DB::connection('dynamic');
        $db->table('ACCPER')->insert([
            'DEL3COD' => '', 'PER1COD' => 5, 'PERNESD' => 4, 'PERNESH' => 7,
            'PERCCAO' => 'LABOPE.OPE1COD;LABOPE.OPECDES#200;LABOPE.OPETREP;LABOPE.OPEDENV;',
            'PERCCAR' => 'RESCNOM;RESCUNI',
        ]);

        $operacion = fn (int $cod, int $estado, array $mas = []) => $mas + [
            'DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => $cod, 'OPENEST' => $estado, 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
            'OPECDES' => "Agua de red $cod", 'OPECREF' => "REF-$cod", 'OPECOBS' => 'interna', 'OPETREP' => '2026-11-0'.$cod.' 10:00:00',
        ];
        foreach ([
            $operacion(1, 6, ['OPEDENV' => '2026-11-10 00:00:00']),
            $operacion(2, 4),
            $operacion(3, 6, ['OPEBANU' => 'T']),
            $operacion(4, 0),
            $operacion(5, 6, ['CLI2COD' => 'C00002']),
        ] as $fila) {
            $db->table('LABOPE')->insert($fila);
        }

        $db->table('LABINF')->insert([
            ['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 11, 'INFCVAL' => 'V', 'INFBVIS' => 'T', 'INFBSUS' => 'F', 'INFBVIC' => 'F',
                'INFDCRE' => '2026-11-09 00:00:00', 'INFDENV' => '2026-11-10 00:00:00'],
            ['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 12, 'INFCVAL' => 'N', 'INFBVIS' => 'F', 'INFBSUS' => 'F', 'INFBVIC' => 'F',
                'INFDCRE' => '2026-11-09 00:00:00', 'INFDENV' => null],
            ['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 15, 'INFCVAL' => 'V', 'INFBVIS' => 'T', 'INFBSUS' => 'F', 'INFBVIC' => 'F',
                'INFDCRE' => '2026-11-09 00:00:00', 'INFDENV' => null],
            // Sustituido por el 11
            ['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 10, 'INFCVAL' => 'V', 'INFBVIS' => 'T', 'INFBSUS' => 'T', 'INFBVIC' => 'F',
                'INFDCRE' => '2026-11-08 00:00:00', 'INFDENV' => null],
        ]);
        $iyo = fn (int $ope, int $inf) => [
            'OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => $ope, 'INF3DEL' => '', 'INF3SER' => '', 'INF3COD' => $inf, 'IYOBHIS' => 'F',
        ];
        $db->table('LABIYO')->insert([$iyo(1, 11), $iyo(1, 10), $iyo(2, 12), $iyo(5, 15)]);

        // PDF del informe 11 (versión antigua 1 y vigente 2) y del 15 (de otro cliente)
        foreach ([[1, 11], [2, 11], [3, 15]] as [$fat, $inf]) {
            $db->table('DOCFAT')->insert([
                'DEL3COD' => '', 'FAT1COD' => $fat, 'DIR2DEL' => '', 'DIR2COD' => 10, 'INF2SER' => '', 'INF2COD' => $inf,
                'FATCNOM' => "Informe $inf", 'FATCTIP' => 'pdf', 'FATBZIP' => 'F', 'VER2COD' => 1,
            ]);
            $db->table('DOCBLO')->insert([
                'DEL3COD' => '', 'BLO1COD' => $fat, 'FAT3COD' => $fat, 'VER3COD' => 1,
                'BLOLCON' => $fat === 2 ? self::PDF : 'otro', 'BLONTAM' => $fat === 2 ? strlen(self::PDF) : 4,
            ]);
        }

        $db->table('LABRES')->insert([
            ['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 1, 'TEC3DEL' => '', 'TEC3COD' => 'T2', 'RESNORD' => 2,
                'RESCNOM' => 'pH', 'RESCNOI' => null, 'RESCPAR' => 'pH', 'RESCUNI' => 'ud. pH', 'RESCLIM' => '6,5 - 9,5', 'RESDACR' => null],
            ['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 1, 'TEC3DEL' => '', 'TEC3COD' => 'T1', 'RESNORD' => 1,
                'RESCNOM' => 'E. coli', 'RESCNOI' => 'Escherichia coli', 'RESCPAR' => 'Escherichia coli', 'RESCUNI' => 'UFC/100 ml', 'RESCLIM' => '0',
                'RESDACR' => '2020-01-01 00:00:00'],
        ]);
        $db->table('LABMAR')->insert([
            'DEL3COD' => '', 'MAR1COD' => 'X', 'MARCDES' => 'Fuera de límite', 'MARCSUS' => '', 'MARNCOF' => 255, 'MARNCOB' => -1, 'MARCESF' => 'G',
        ]);
        $cor = fn (string $tec, int $cod, string $titulo, string $valor, array $mas = []) => $mas + [
            'OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 1, 'TEC3DEL' => '', 'TEC3COD' => $tec, 'COR1COD' => $cod,
            'CORCTIT' => $titulo, 'CORCVAL' => $valor, 'CORBINF' => 'T', 'CORBACT' => 'T', 'MAR2DEL' => null, 'MAR2COD' => null,
        ];
        foreach ([
            $cor('T1', 1, 'Resultado', '12', ['MAR2DEL' => '', 'MAR2COD' => 'X']),
            $cor('T1', 2, 'Interna', '99', ['CORBINF' => 'F']),
            $cor('T2', 1, 'Resultado', '7,4'),
        ] as $fila) {
            $db->table('LABCOR')->insert($fila);
        }
    }

    private function informes(array $consulta = [])
    {
        return $this->web()->getJson('/api/web/informes?'.http_build_query($consulta));
    }

    public function test_el_cliente_ve_sus_operaciones_del_rango_de_estados_y_solo_los_campos_del_perfil(): void
    {
        $respuesta = $this->informes()->assertOk();
        $this->assertSame(['A-2', 'A-1'], array_column($respuesta->json('data'), 'codigo'));

        $op = $respuesta->json('data.1');
        $this->assertSame([
            'id', 'codigo', 'descripcion', 'fecha_recepcion', 'fecha_envio', 'informes', 'nuevo',
        ], array_keys($op));
        $this->assertSame('Agua de red 1', $op['descripcion']);
        $this->assertSame('2026-11-10T00:00:00', $op['fecha_envio']);

        // Solo el informe vigente y visible, sin el sustituido; nuevo hasta que lo abra
        $this->assertCount(1, $op['informes']);
        $this->assertSame(['codigo' => '11', 'nuevo' => true, 'pdf' => true],
            array_intersect_key($op['informes'][0], array_flip(['codigo', 'nuevo', 'pdf'])));
        $this->assertArrayNotHasKey('validado', $op['informes'][0]);   // LABINF.INFCVAL no está en el perfil
        $this->assertTrue($op['nuevo']);

        // La operación 2 no tiene informes visibles para el cliente, pero se ve igual
        $this->assertSame([], $respuesta->json('data.0.informes'));
        $this->assertSame(['pagina' => 1, 'hay_mas' => false], $respuesta->json('meta'));
    }

    public function test_filtros_solo_sobre_campos_visibles(): void
    {
        $this->assertSame(['A-1'], array_column($this->informes(['q' => 'red 1'])->json('data'), 'codigo'));
        $this->assertSame(['A-1'], array_column($this->informes(['q' => '1'])->json('data'), 'codigo'));
        // La referencia no se ve: no se puede buscar por ella
        $this->assertSame([], $this->informes(['q' => 'REF-1'])->json('data'));
        $this->assertSame(['A-2'], array_column($this->informes(['desde' => '2026-11-02'])->json('data'), 'codigo'));
        // El estado no se ve: el filtro no se aplica
        $this->assertCount(2, $this->informes(['estado' => 6])->json('data'));
        $this->informes(['desde' => '02/11/2026'])->assertStatus(422);

        $this->web()->getJson('/api/web/informes/filtros')->assertOk()->assertExactJson([
            'servicios' => [], 'puntos' => [], 'matrices' => [], 'estados' => [],
            'disponibles' => ['informe', 'parametro', 'recepcion', 'envio', 'nuevos', 'con_pdf'],
            'ordenes'     => ['codigo', 'descripcion', 'fecha_recepcion', 'fecha_envio'],
            'campos'      => [
                'operacion' => ['descripcion', 'fecha_recepcion', 'fecha_envio'],
                'resultado' => ['unidades'],
            ],
        ]);
    }

    public function test_filtros_de_informes_y_parametros(): void
    {
        $codigos = fn (array $consulta) => array_column($this->informes($consulta)->json('data'), 'codigo');

        $this->assertSame(['A-1'], $codigos(['informe' => '11']));
        $this->assertSame([], $codigos(['informe' => '10']));       // sustituido
        $this->assertSame([], $codigos(['informe' => '12']));       // no visible para el cliente
        $this->assertSame(['A-1'], $codigos(['nuevos' => 1]));
        $this->assertSame(['A-1'], $codigos(['con_pdf' => 1]));
        $this->assertSame(['A-1'], $codigos(['parametro' => 'coli']));
        $this->assertSame(['A-1'], $codigos(['envio_desde' => '2026-11-10', 'envio_hasta' => '2026-11-10']));
        // Sin la acreditación en el perfil, el filtro no se aplica
        $this->assertSame(['A-2', 'A-1'], $codigos(['acreditados' => 1]));
        DB::connection('dynamic')->table('ACCPER')->update(['PERCCAR' => 'RESCNOM;RESCUNI;RESDACR']);
        $this->assertSame(['A-1'], $codigos(['acreditados' => 1]));

        // Abierto el informe, ya no es nuevo
        $this->web()->get('/api/web/informes/'.VeolabWebInformes::id(['', '', 11]).'/pdf')->assertOk();
        $this->assertSame([], $codigos(['nuevos' => 1]));
        $this->informes(['estado' => '4,x'])->assertStatus(422);
    }

    public function test_nombres_de_parametros_y_validacion_segun_el_perfil(): void
    {
        $db = DB::connection('dynamic');
        $id = VeolabWebInformes::id(['', 'A', 1]);
        $ficha = fn () => $this->web()->getJson("/api/web/informes/operaciones/$id")->assertOk()->json('data');
        $codigos = fn (array $consulta) => array_column($this->informes($consulta)->json('data'), 'codigo');

        // Solo «Parámetros» (RESCNOM): el nombre interno, y no se busca por el del informe
        $this->assertSame(['E. coli', 'pH'], array_column($ficha()['resultados'], 'nombre'));
        $this->assertSame([], $codigos(['parametro' => 'Escherichia']));

        // «Parámetros (informe)» (RESCNOI): el del informe o, si no tiene, el interno, como en el PDF
        $db->table('ACCPER')->update(['PERCCAR' => 'RESCNOI;RESCUNI', 'PERCCAO' => 'LABOPE.OPECDES;LABINF.INFCVAL']);
        $this->assertSame(['Escherichia coli', 'pH'], array_column($ficha()['resultados'], 'nombre'));
        $this->assertSame(['A-1'], $codigos(['parametro' => 'Escherichia']));
        $this->assertSame(['A-1'], $codigos(['parametro' => 'pH']));
        $this->assertSame([], $codigos(['parametro' => 'E. coli']));
        $this->assertTrue($ficha()['informes'][0]['validado']);

        // Sin ningún nombre: ni resultados ni filtro por parámetro
        $db->table('ACCPER')->update(['PERCCAR' => 'RESCUNI']);
        $this->assertSame([], $ficha()['resultados']);
        $this->assertNotContains('parametro', $this->web()->getJson('/api/web/informes/filtros')->json('disponibles'));
        $this->assertSame(['A-2', 'A-1'], $codigos(['parametro' => 'pH']));   // el filtro no se aplica
    }

    public function test_el_inicio_resume_lo_que_ve_el_usuario(): void
    {
        $inicio = fn () => $this->web()->getJson('/api/web/inicio')->assertOk()->json('informes');

        // Sin el estado en el perfil: ni en curso ni por estado; recibidas por mes, de diciembre a noviembre
        $r = $inicio();
        $this->assertSame(1, $r['nuevos']);
        $this->assertNull($r['en_curso']);
        $this->assertNull($r['por_estado']);
        $this->assertSame(2, $r['recibidos_mes']);
        $this->assertSame(1, $r['enviados_mes']);
        $this->assertCount(12, $r['por_mes']);
        $this->assertSame(['mes' => '2025-12', 'total' => 0], $r['por_mes'][0]);
        $this->assertSame(['mes' => '2026-11', 'total' => 2], $r['por_mes'][11]);
        $this->assertSame(['A-1'], array_column($r['ultimos'], 'codigo'));   // los que tienen PDF

        // Abierto el informe, deja de ser nuevo al momento (no se guarda con las cifras)
        $this->web()->get('/api/web/informes/'.VeolabWebInformes::id(['', '', 11]).'/pdf')->assertOk();
        $this->assertSame(0, $inicio()['nuevos']);

        // Con el estado: su reparto, dentro del rango del perfil, y las que siguen en curso
        DB::connection('dynamic')->table('ACCPER')->update(['PERCCAO' => 'LABOPE.OPENEST;LABOPE.OPECDES']);
        $r = $inicio();
        // Enviadas y archivadas, aparte: el histórico aplastaría la gráfica del trabajo por estado
        $this->assertSame([['estado' => 4, 'total' => 1], ['estado' => 5, 'total' => 0]], $r['por_estado']);
        $this->assertSame([['estado' => 6, 'total' => 1], ['estado' => 7, 'total' => 0]], $r['terminadas']);
        $this->assertSame(1, $r['en_curso']);
        $this->assertNull($r['recibidos_mes']);
        $this->assertNull($r['por_mes']);
        $this->assertNull($r['enviados_mes']);

        // Sin Informes en el perfil, el inicio no lo trae
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'LAB_INF')->update(['PYFNACC' => 0]);
        $this->assertNull($inicio());
    }

    public function test_un_informe_sin_abrir_de_hace_mas_de_60_dias_ya_no_es_nuevo(): void
    {
        $this->assertTrue($this->informes()->json('data.1.informes.0.nuevo'));

        $this->travelTo(new \DateTimeImmutable('2027-01-10 12:00:00', new \DateTimeZone('Europe/Madrid')));   // 61 días tras el envío
        $this->assertFalse($this->informes()->json('data.1.informes.0.nuevo'));
        $this->assertFalse($this->informes()->json('data.1.nuevo'));
        $this->assertSame([], $this->informes(['nuevos' => 1])->json('data'));
        $this->assertSame(0, $this->web()->getJson('/api/web/inicio')->json('informes.nuevos'));
    }

    public function test_ordena_solo_por_columnas_visibles(): void
    {
        $codigos = fn (array $consulta) => array_column($this->informes($consulta)->json('data'), 'codigo');
        DB::connection('dynamic')->table('LABOPE')->where('OPE1COD', 1)->update(['OPECDES' => 'Zona de baño']);

        $this->assertSame(['A-1', 'A-2'], $codigos(['orden' => 'codigo', 'sentido' => 'asc']));
        $this->assertSame(['A-2', 'A-1'], $codigos(['orden' => 'descripcion', 'sentido' => 'asc']));
        $this->assertSame(['A-1', 'A-2'], $codigos(['orden' => 'descripcion', 'sentido' => 'desc']));
        // La referencia no se ve: se ignora y queda el orden por defecto
        $this->assertSame(['A-2', 'A-1'], $codigos(['orden' => 'referencia', 'sentido' => 'asc']));
    }

    public function test_la_vista_se_guarda_en_accuyv_solo_con_lo_que_el_perfil_deja_ver(): void
    {
        $this->web()->getJson('/api/web/informes/vista')->assertOk()->assertExactJson(['data' => [
            'columnas' => null, 'filtros' => null, 'panel_abierto' => null, 'orden' => null,
        ]]);

        $this->web()->putJson('/api/web/informes/vista', [
            'columnas'      => ['fecha_envio', 'referencia', 'descripcion'],
            'filtros'       => ['nuevos', 'estado', 'recepcion'],
            'panel_abierto' => true,
            'orden'         => ['campo' => 'fecha_envio', 'sentido' => 'asc'],
        ])->assertOk()->assertJsonPath('data.columnas', ['fecha_envio', 'descripcion']);

        $this->web()->getJson('/api/web/informes/vista')->assertExactJson(['data' => [
            'columnas'      => ['fecha_envio', 'descripcion'],
            'filtros'       => ['nuevos', 'recepcion'],
            'panel_abierto' => true,
            'orden'         => ['campo' => 'fecha_envio', 'sentido' => 'asc'],
        ]]);
        $filas = DB::connection('dynamic')->table('ACCUYV')->orderBy('VEN1COD')->get(['USU3COD', 'VEN1COD', 'UYVCCAM', 'UYVCBUS']);
        $this->assertEquals([
            (object) ['USU3COD' => 'cliente1', 'VEN1COD' => 'WEB_Informes', 'UYVCCAM' => 'fecha_envio;descripcion', 'UYVCBUS' => 'T'],
            (object) ['USU3COD' => 'cliente1', 'VEN1COD' => 'WEB_Informes_FILTROS', 'UYVCCAM' => 'nuevos;recepcion', 'UYVCBUS' => 'fecha_envio:asc'],
        ], $filas->all());

        $this->web()->deleteJson('/api/web/informes/vista')->assertNoContent();
        $this->assertSame(0, DB::connection('dynamic')->table('ACCUYV')->count());
        $this->web()->putJson('/api/web/informes/vista', ['columnas' => 'x', 'panel_abierto' => true])->assertStatus(422);
    }

    public function test_con_el_estado_en_el_perfil_se_ve_y_se_filtra(): void
    {
        DB::connection('dynamic')->table('ACCPER')->update(['PERCCAO' => 'LABOPE.OPENEST;LABOPE.OPECDES']);

        $this->assertSame(6, $this->informes()->json('data.1.estado'));
        $this->assertSame(['A-2'], array_column($this->informes(['estado' => 4])->json('data'), 'codigo'));
        $this->web()->getJson('/api/web/informes/filtros')->assertJsonPath('estados', [4, 5, 6, 7]);
    }

    public function test_especial_6_solo_desde_enviada(): void
    {
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'LAB_INF')->update(['PYFNACC' => 1 | (4 << 5)]);

        $this->assertSame(['A-1'], array_column($this->informes()->json('data'), 'codigo'));
    }

    public function test_sin_limites_de_estado_en_el_perfil_ve_todos_menos_las_anuladas(): void
    {
        DB::connection('dynamic')->table('ACCPER')->update(['PERNESD' => 0, 'PERNESH' => -1]);

        $this->assertSame(['A-4', 'A-2', 'A-1'], array_column($this->informes()->json('data'), 'codigo'));
    }

    public function test_la_ficha_trae_los_resultados_del_informe_y_marca_el_informe_como_visto(): void
    {
        $id = VeolabWebInformes::id(['', 'A', 1]);
        $ficha = $this->web()->getJson("/api/web/informes/operaciones/$id")->assertOk()->json('data');

        $this->assertArrayNotHasKey('observaciones', $ficha);
        $this->assertSame([
            [
                'nombre'   => 'E. coli', 'unidades' => 'UFC/100 ml',
                'valores'  => [[
                    'titulo' => 'Resultado', 'valor' => '12',
                    'marca'  => ['nombre' => 'Fuera de límite', 'color' => '#ff0000', 'fondo' => null, 'estilo' => 'negrita'],
                ]],
            ],
            [
                'nombre'  => 'pH', 'unidades' => 'ud. pH',
                'valores' => [['titulo' => 'Resultado', 'valor' => '7,4', 'marca' => null]],
            ],
        ], $ficha['resultados']);

        $this->assertSame('T', DB::connection('dynamic')->table('LABINF')->where('INF1COD', 11)->value('INFBVIC'));
        $this->assertFalse($this->informes()->json('data.1.nuevo'));
    }

    public function test_no_ve_la_ficha_de_otro_cliente_ni_de_fuera_del_rango(): void
    {
        foreach ([['', 'A', 5], ['', 'A', 4], ['', 'A', 3], ['', 'A', 99]] as $clave) {
            $this->web()->getJson('/api/web/informes/operaciones/'.VeolabWebInformes::id($clave))->assertNotFound();
        }
        $this->web()->getJson('/api/web/informes/operaciones/inventado')->assertNotFound();
    }

    public function test_descarga_el_pdf_vigente_de_su_informe(): void
    {
        $id = VeolabWebInformes::id(['', '', 11]);

        $respuesta = $this->web()->get("/api/web/informes/$id/pdf")->assertOk();
        $this->assertSame(self::PDF, $respuesta->streamedContent());
        $this->assertSame('application/pdf', $respuesta->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', $respuesta->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));

        $descarga = $this->web()->get("/api/web/informes/$id/pdf?descargar=1")->assertOk();
        $this->assertStringStartsWith('attachment', $descarga->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Informe 11.pdf', $descarga->headers->get('Content-Disposition'));
    }

    public function test_no_descarga_informes_de_otro_cliente_no_visibles_ni_sustituidos(): void
    {
        foreach ([15, 12, 10, 99] as $informe) {
            $this->web()->get('/api/web/informes/'.VeolabWebInformes::id(['', '', $informe]).'/pdf')->assertNotFound();
        }
    }

    public function test_el_usuario_interno_ve_todos_los_clientes_y_los_informes_no_visibles(): void
    {
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();

        $datos = $this->informes()->json('data');
        $this->assertSame(['A-5', 'A-2', 'A-1'], array_column($datos, 'codigo'));
        $this->assertSame(['12'], array_column($datos[1]['informes'], 'codigo'));

        // El técnico no marca los informes como vistos por el cliente
        $this->web()->getJson('/api/web/informes/operaciones/'.VeolabWebInformes::id(['', 'A', 1]))->assertOk();
        $this->assertSame('F', DB::connection('dynamic')->table('LABINF')->where('INF1COD', 11)->value('INFBVIC'));
    }

    public function test_sin_informes_en_el_perfil_o_sin_sesion_no_hay_acceso(): void
    {
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'LAB_INF')->update(['PYFNACC' => 0]);
        $this->informes()->assertForbidden();

        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->informes()->assertUnauthorized();
    }
}
