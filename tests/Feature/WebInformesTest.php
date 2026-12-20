<?php

namespace Tests\Feature;

use App\Support\VeolabAudit;
use App\Support\VeolabEsquema;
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
    use InformesDePrueba;
    use LaboratorioWeb;
    use RefreshDatabase;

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
            'id', 'codigo', 'descripcion', 'fecha_recepcion', 'fecha_envio', 'informes', 'nuevo', 'marcas',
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
        // Por el código tal como se muestra, con su serie
        $this->assertSame(['A-1'], array_column($this->informes(['q' => 'a-1'])->json('data'), 'codigo'));
        $this->assertSame(['A-2'], array_column($this->informes(['q' => ' A-2 '])->json('data'), 'codigo'));
        $this->assertSame([], $this->informes(['q' => 'B-1'])->json('data'));
        $this->assertSame(['A-2'], array_column($this->informes(['desde' => '2026-11-02'])->json('data'), 'codigo'));
        // El estado no se ve: el filtro no se aplica
        $this->assertCount(2, $this->informes(['estado' => 6])->json('data'));
        $this->informes(['desde' => '02/11/2026'])->assertStatus(422);

        $this->web()->getJson('/api/web/informes/filtros')->assertOk()->assertExactJson([
            // Sin subclientes no hay filtro de cliente: solo ve el suyo
            'clientes'  => [], 'servicios' => [], 'puntos' => [], 'matrices' => [], 'estados' => [],
            // Las de sus resultados
            'marcas'    => [['id' => VeolabWebInformes::id(['', 'X']), 'nombre' => 'Fuera de límite', 'color' => '#ff0000',
                'fondo' => null, 'estilo' => 'negrita_cursiva']],
            'disponibles' => ['informe', 'parametro', 'recepcion', 'envio', 'acreditados', 'nuevos', 'con_pdf', 'marca'],
            'ordenes'     => ['codigo', 'descripcion', 'fecha_recepcion', 'fecha_envio'],
            'campos'      => [
                'operacion' => ['descripcion', 'fecha_recepcion', 'fecha_envio', 'marcas'],
                'resultado' => ['unidades'],
            ],
        ]);
    }

    public function test_marcas_de_los_resultados_en_el_listado_y_su_filtro(): void
    {
        $datos = $this->informes()->json('data');
        $this->assertSame(['A-2', 'A-1'], array_column($datos, 'codigo'));
        $this->assertSame([], $datos[0]['marcas']);
        $this->assertSame([['nombre' => 'Fuera de límite', 'color' => '#ff0000', 'fondo' => null, 'estilo' => 'negrita_cursiva']],
            $datos[1]['marcas']);

        $codigos = fn (string $marca) => array_column($this->informes(['marca' => $marca])->json('data'), 'codigo');
        $this->assertSame(['A-1'], $codigos('cualquiera'));
        $this->assertSame(['A-1'], $codigos(VeolabWebInformes::id(['', 'X'])));
        $this->assertSame([], $codigos(VeolabWebInformes::id(['', 'Y'])));
        $this->assertSame([], $codigos('no-es-una-marca'));

        // Una marca en una columna que no sale en el informe no cuenta (tampoco se ve en la ficha)
        DB::connection('dynamic')->table('LABCOR')->where('COR1COD', 1)->where('TEC3COD', 'T1')->update(['MAR2COD' => null]);
        DB::connection('dynamic')->table('LABCOR')->where('COR1COD', 2)->where('TEC3COD', 'T1')->update(['MAR2DEL' => '', 'MAR2COD' => 'X']);
        $this->assertSame([], $codigos('cualquiera'));
        $this->assertSame([], $this->informes()->json('data.1.marcas'));
    }

    public function test_filtros_de_informes_y_parametros(): void
    {
        $codigos = fn (array $consulta) => array_column($this->informes($consulta)->json('data'), 'codigo');

        $this->assertSame(['A-1'], $codigos(['informe' => '11']));
        $this->assertSame([], $codigos(['informe' => '10']));       // sustituido
        $this->assertSame([], $codigos(['informe' => '12']));       // no visible para el cliente
        $this->assertSame([], $codigos(['informe' => 'X-11']));     // otro código con el mismo número
        // Un texto largo no hace fallar el listado: solo no encuentra nada
        $this->assertSame([], $codigos(['informe' => str_repeat('9', 25)]));
        $this->assertSame(['A-1'], $codigos(['nuevos' => 1]));
        $this->assertSame(['A-1'], $codigos(['con_pdf' => 1]));
        $this->assertSame(['A-1'], $codigos(['parametro' => 'coli']));
        $this->assertSame(['A-1'], $codigos(['envio_desde' => '2026-11-10', 'envio_hasta' => '2026-11-10']));
        // Informes marcados como acreditados (LABINF.INFBACR, como Veolab 3); el 12 lo está, pero
        // el cliente no lo ve, y el 10 está sustituido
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

        // Cursiva parcial del informe (<i>Escherichia</i> coli): fuera de la ficha y de la búsqueda,
        // como EXP_QuitarCursiva de Veolab
        $db->table('LABRES')->where('RESCNOM', 'E. coli')->update(['RESCNOI' => '<i>Escherichia</i> coli']);
        $this->assertSame(['Escherichia coli', 'pH'], array_column($ficha()['resultados'], 'nombre'));
        $this->assertSame(['A-1'], $codigos(['parametro' => 'Escherichia coli']));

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

    public function test_abrir_un_informe_actualiza_el_inicio_de_todos_los_usuarios(): void
    {
        $inicio = fn () => $this->web()->getJson('/api/web/inicio')->assertOk()->json('informes.nuevos');
        $perfil = DB::connection('dynamic')->table('ACCPER')->value('PERCCAO');
        $this->assertSame(1, $inicio());   // queda en la caché de este perfil

        // Otro usuario (con otro perfil, otra entrada de la caché) abre el informe
        DB::connection('dynamic')->table('ACCPER')->update(['PERCCAO' => 'LABOPE.OPENEST;LABOPE.OPECDES']);
        $this->web()->get('/api/web/informes/'.VeolabWebInformes::id(['', '', 11]).'/pdf')->assertOk();

        DB::connection('dynamic')->table('ACCPER')->update(['PERCCAO' => $perfil]);
        $this->assertSame(0, $inicio());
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

    public function test_exporta_las_operaciones_del_filtro_con_sus_resultados_sin_marcarlas_vistas(): void
    {
        $exportar = fn (array $consulta = []) => $this->web()->getJson('/api/web/informes/exportar?'.http_build_query($consulta))->assertOk();

        $r = $exportar()->json();
        $this->assertSame(['truncado' => false, 'maximo' => VeolabWebInformes::MAXIMO_EXPORTAR], $r['meta']);
        $this->assertSame(['A-2', 'A-1'], array_column($r['data'], 'codigo'));
        // Los campos del perfil, sin informes ni observaciones internas
        $this->assertSame(['id', 'codigo', 'descripcion', 'fecha_recepcion', 'fecha_envio', 'resultados'], array_keys($r['data'][1]));
        $this->assertSame([], $r['data'][0]['resultados']);
        $this->assertSame(['E. coli', 'pH'], array_column($r['data'][1]['resultados'], 'nombre'));
        $this->assertSame('7,4', $r['data'][1]['resultados'][1]['valores'][0]['valor']);

        // Con los filtros y el orden del listado
        $this->assertSame(['A-1'], array_column($exportar(['q' => 'red 1'])->json('data'), 'codigo'));
        $this->assertSame(['A-1', 'A-2'], array_column($exportar(['orden' => 'codigo', 'sentido' => 'asc'])->json('data'), 'codigo'));

        // Exportar no es abrir el informe
        $this->assertSame('F', DB::connection('dynamic')->table('LABINF')->where('INF1COD', 11)->value('INFBVIC'));
    }

    public function test_con_auditoria_de_lecturas_anota_ficha_pdf_y_exportacion_una_vez_por_sesion(): void
    {
        $ficha = '/api/web/informes/operaciones/'.VeolabWebInformes::id(['', 'A', 1]);
        $informe = VeolabWebInformes::id(['', '', 11]);
        $lecturas = fn () => DB::connection('dynamic')->table('ACCAUD')->orderBy('AUD1COD')->get();

        // Sin «Auditar lecturas», nada
        $this->web()->getJson($ficha)->assertOk();
        $this->assertCount(0, $lecturas());

        DB::connection('dynamic')->table('ACCPAR')->update(['PARBAUL' => 'T']);
        VeolabAudit::reset();
        $this->web()->getJson($ficha)->assertOk();
        $this->web()->getJson($ficha)->assertOk();
        $this->web()->get("/api/web/informes/$informe/pdf")->assertOk();
        $this->web()->get("/api/web/informes/$informe/pdf?descargar=1")->assertOk();
        $this->web()->get('/api/web/informes/pdfs')->assertOk();
        $this->web()->getJson('/api/web/informes/exportar')->assertOk();
        $this->web()->getJson('/api/web/informes/exportar')->assertOk();

        $this->assertSame([
            ['L', 'LABOPE', 'A-1'],
            ['L', 'LABINF', VeolabWebInformes::codigoInforme($informe)],
            ['L', 'LABOPE', 'Exportación: 2 análisis'],
            ['L', 'LABOPE', 'Exportación: 2 análisis'],
        ], $lecturas()->map(fn ($l) => [$l->AUDCTIP, $l->AUDCTAB, $l->AUDCFIL])->all());
        // Todas de la misma sesión del usuario (sin auditar accesos no hay fila en ACCSES)
        $this->assertSame([[1, '']], $lecturas()->map(fn ($l) => [(int) $l->SES2COD, $l->DEL2COD])->unique()->values()->all());
        $this->assertSame(0, DB::connection('dynamic')->table('ACCSES')->count());
    }

    public function test_la_ficha_trae_los_resultados_del_informe_y_marca_el_informe_como_visto(): void
    {
        $id = VeolabWebInformes::id(['', 'A', 1]);
        $ficha = $this->web()->getJson("/api/web/informes/operaciones/$id")->assertOk()->json('data');

        $this->assertArrayNotHasKey('observaciones', $ficha);
        $this->assertSame([
            [
                'nombre'   => 'E. coli', 'tecnica' => VeolabWebInformes::id(['', 'T1']), 'unidades' => 'UFC/100 ml',
                'valores'  => [[
                    'columna' => 1, 'titulo' => 'Resultado', 'valor' => '12',
                    'marca'  => ['nombre' => 'Fuera de límite', 'color' => '#ff0000', 'fondo' => null, 'estilo' => 'negrita_cursiva', 'tamano' => 10],
                ]],
            ],
            [
                'nombre'  => 'pH', 'tecnica' => VeolabWebInformes::id(['', 'T2']), 'unidades' => 'ud. pH',
                'valores' => [['columna' => 1, 'titulo' => 'Resultado', 'valor' => '7,4', 'marca' => null]],
            ],
        ], $ficha['resultados']);
        // Su perfil no ve el punto de muestreo: no hay evolución
        $this->assertFalse($ficha['evolucion']);

        $this->assertSame('T', DB::connection('dynamic')->table('LABINF')->where('INF1COD', 11)->value('INFBVIC'));
        $this->assertFalse($this->informes()->json('data.1.nuevo'));
    }

    public function test_con_agrupar_por_seccion_los_parametros_van_en_el_orden_de_su_seccion(): void
    {
        // Como la ficha del informe de Veolab 3: SECNORD y después RESNORD, solo si LABCON.CONBDSE
        $db = DB::connection('dynamic');
        $db->table('LABSEC')->insert([
            ['DEL3COD' => '', 'SEC1COD' => 'MIC', 'SECCDES' => 'Microbiología', 'SECNORD' => 2],
            ['DEL3COD' => '', 'SEC1COD' => 'FQ', 'SECCDES' => 'Fisicoquímica', 'SECNORD' => 1],
        ]);
        $db->table('LABRES')->where('TEC3COD', 'T1')->update(['SEC2DEL' => '', 'SEC2COD' => 'MIC']);
        $db->table('LABRES')->where('TEC3COD', 'T2')->update(['SEC2DEL' => '', 'SEC2COD' => 'FQ']);
        $ficha = fn () => array_column($this->web()->getJson('/api/web/informes/operaciones/'.VeolabWebInformes::id(['', 'A', 1]))
            ->assertOk()->json('data.resultados'), 'nombre');

        $this->assertSame(['E. coli', 'pH'], $ficha());
        $db->table('LABCON')->insert(['CON1COD' => 1, 'CONBDSE' => 'T']);
        $this->assertSame(['pH', 'E. coli'], $ficha());
    }

    public function test_cada_valor_lleva_el_numero_de_su_columna_y_el_titulo_con_sus_tres_filas(): void
    {
        // Dos columnas con el mismo título no se confunden: Veolab 3 las coloca por COR1COD. La 3 está
        // inactiva (no se edita en la ficha de resultados), pero sale en el informe, como en el PDF;
        // la 4 no sale en el informe
        DB::connection('dynamic')->table('LABCOR')->insert([
            ['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 1, 'TEC3DEL' => '', 'TEC3COD' => 'T2', 'COR1COD' => 3,
                'CORCTIT' => 'Resultado', 'CORCTI2' => '', 'CORCTI3' => 'Réplica', 'CORCVAL' => '7,5', 'CORBINF' => 'T', 'CORBACT' => 'F'],
            ['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 1, 'TEC3DEL' => '', 'TEC3COD' => 'T2', 'COR1COD' => 4,
                'CORCTIT' => 'Interno', 'CORCTI2' => '', 'CORCTI3' => '', 'CORCVAL' => '9', 'CORBINF' => 'F', 'CORBACT' => 'T'],
        ]);
        $ph = collect($this->web()->getJson('/api/web/informes/operaciones/'.VeolabWebInformes::id(['', 'A', 1]))
            ->assertOk()->json('data.resultados'))->firstWhere('nombre', 'pH');
        $this->assertSame([[1, 'Resultado', '7,4'], [3, 'Resultado Réplica', '7,5']],
            array_map(fn ($v) => [$v['columna'], $v['titulo'], $v['valor']], $ph['valores']));
    }

    public function test_evolucion_de_un_parametro_en_el_punto_de_muestreo(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCPER')->where('PER1COD', 5)->update([
            'PERCCAO' => 'LABOPE.OPE1COD;LABOPE.OPECDES#200;LABOPE.OPETREC;LABOPE.OPETREP;LABPUM.PUMCDES;',
            'PERCCAR' => 'RESCNOM;RESCUNI;RESCLIM;RESCNOR',
        ]);
        $db->table('LABPUM')->insert([
            ['DEL3COD' => '', 'CLI3COD' => 'C00001', 'PUM1COD' => 'P1', 'PUMCDES' => 'Grifo cocina'],
            ['DEL3COD' => '', 'CLI3COD' => 'C00001', 'PUM1COD' => 'P2', 'PUMCDES' => 'Depósito'],
        ]);
        // 1 y 2 en P1 (la 1 recogida antes; la 2 sin fecha de recogida, por la de recepción),
        // 3 anulada y 5 de otro cliente en P1, 6 en P2
        $db->table('LABOPE')->whereIn('OPE1COD', [1, 2, 3, 5])->update(['PUM2COD' => 'P1']);
        $db->table('LABOPE')->where('OPE1COD', 1)->update(['OPETREC' => '2026-10-15 09:30:00']);
        $db->table('LABRES')->where('OPE3COD', 1)->where('TEC3COD', 'T2')->update(['RESCNOR' => '6,5 - 9,5', 'RESCLIM' => '0,1']);
        $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => 6, 'OPENEST' => 6, 'CLI2DEL' => '',
            'CLI2COD' => 'C00001', 'PUM2COD' => 'P2', 'OPETREP' => '2026-11-06 10:00:00']);
        // La 7, en P1 pero sin resultado todavía
        $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => 7, 'OPENEST' => 4, 'CLI2DEL' => '',
            'CLI2COD' => 'C00001', 'PUM2COD' => 'P1', 'OPETREP' => '2026-11-07 10:00:00']);
        foreach ([2 => '7,1', 3 => '5', 5 => '6', 6 => '8', 7 => ''] as $ope => $valor) {
            $db->table('LABRES')->insert(['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => $ope, 'TEC3DEL' => '', 'TEC3COD' => 'T2',
                'RESNORD' => 1, 'RESCNOM' => 'pH', 'RESCUNI' => 'ud. pH', 'RESCLIM' => '0,1', 'RESCNOR' => '6,5 - 9,5']);
            $db->table('LABCOR')->insert(['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => $ope, 'TEC3DEL' => '', 'TEC3COD' => 'T2',
                'COR1COD' => 1, 'CORCTIT' => 'Resultado', 'CORCVAL' => $valor, 'CORBINF' => 'T', 'CORBACT' => 'T']);
        }

        $id = VeolabWebInformes::id(['', 'A', 1]);
        $this->assertTrue($this->web()->getJson("/api/web/informes/operaciones/$id")->json('data.evolucion'));

        $r = $this->web()->getJson("/api/web/informes/operaciones/$id/evolucion/".VeolabWebInformes::id(['', 'T2']))->assertOk()->json();
        $this->assertSame('pH', $r['data']['parametro']);
        $this->assertSame('Grifo cocina', $r['data']['punto']);
        $this->assertSame(['A-1', 'A-2'], array_column($r['data']['resultados'], 'codigo'));
        $this->assertSame(['7,4', '7,1'], array_column($r['data']['resultados'], 'valor'));
        $this->assertSame(['2026-10-15T09:30:00', '2026-11-02T10:00:00'], array_column($r['data']['resultados'], 'fecha'));
        // El valor de la normativa, no el límite de cuantificación (RESCLIM)
        $this->assertSame(['6,5 - 9,5', '6,5 - 9,5'], array_column($r['data']['resultados'], 'referencia'));
        // Sin la normativa en la base (LABTYN), sin límites: no se sacan del texto
        $this->assertSame([null, null], array_column($r['data']['resultados'], 'limites'));
        $this->assertFalse($r['meta']['truncado']);

        // Los límites, del intervalo de la técnica en la normativa (LABTYN.TYNCRAN): la del resultado
        // o, si no tiene, la de su servicio
        $esquema = Schema::connection('dynamic');
        $esquema->table('LABRES', function (Blueprint $t) {
            foreach (['SER2DEL', 'SER2COD', 'NOR2DEL', 'NOR2COD'] as $c) {
                $t->string($c)->nullable();
            }
        });
        foreach (['DEL3COD', 'SER1COD', 'NOR2DEL', 'NOR2COD'] as $c) {
            if (! $esquema->hasColumn('LABSER', $c)) {
                $esquema->table('LABSER', fn (Blueprint $t) => $t->string($c)->nullable());
            }
        }
        $esquema->create('LABTYN', function (Blueprint $t) {
            foreach (['TEC3DEL', 'TEC3COD', 'NOR3DEL', 'NOR3COD', 'TYNCVAL', 'TYNCRAN'] as $c) {
                $t->string($c)->nullable();
            }
        });
        // La estructura de la base se recuerda: tras cambiarla, se olvida
        VeolabEsquema::olvidar();
        $db->table('LABSER')->insert(['DEL3COD' => '', 'SER1COD' => 'S1', 'NOR2DEL' => '', 'NOR2COD' => 'RD']);
        $db->table('LABTYN')->insert(['TEC3DEL' => '', 'TEC3COD' => 'T2', 'NOR3DEL' => '', 'NOR3COD' => 'RD', 'TYNCRAN' => '[6,5;9,5]']);
        $db->table('LABTYN')->insert(['TEC3DEL' => '', 'TEC3COD' => 'T2', 'NOR3DEL' => '', 'NOR3COD' => 'OTRA', 'TYNCRAN' => '(&;8]']);
        $db->table('LABRES')->where('TEC3COD', 'T2')->whereIn('OPE3COD', [1, 2])->update(['SER2DEL' => '', 'SER2COD' => 'S1']);
        $db->table('LABRES')->where('TEC3COD', 'T2')->where('OPE3COD', 2)->update(['NOR2DEL' => '', 'NOR2COD' => 'OTRA']);
        $r = $this->web()->getJson("/api/web/informes/operaciones/$id/evolucion/".VeolabWebInformes::id(['', 'T2']))->assertOk()->json();
        $this->assertSame([['minimo' => 6.5, 'maximo' => 9.5], ['minimo' => null, 'maximo' => 8]],
            array_column($r['data']['resultados'], 'limites'));

        // Sin ver el valor de referencia, tampoco sus límites
        $db->table('ACCPER')->where('PER1COD', 5)->update(['PERCCAR' => 'RESCNOM;RESCUNI']);
        $r = $this->web()->getJson("/api/web/informes/operaciones/$id/evolucion/".VeolabWebInformes::id(['', 'T2']))->assertOk()->json();
        $this->assertSame([null, null], array_column($r['data']['resultados'], 'limites'));

        // Sin ver el punto de muestreo, no hay evolución
        $db->table('ACCPER')->where('PER1COD', 5)->update(['PERCCAO' => 'LABOPE.OPE1COD;LABOPE.OPETREP;']);
        $this->web()->getJson("/api/web/informes/operaciones/$id/evolucion/".VeolabWebInformes::id(['', 'T2']))->assertNotFound();
        // Ni de una operación que no puede ver
        $otra = VeolabWebInformes::id(['', 'A', 5]);
        $this->web()->getJson("/api/web/informes/operaciones/$otra/evolucion/".VeolabWebInformes::id(['', 'T2']))->assertNotFound();
    }

    public function test_limites_de_un_intervalo_como_veolab(): void
    {
        $l = fn (string $i) => VeolabWebInformes::limitesDeIntervalo($i);
        $this->assertSame(['minimo' => 6.5, 'maximo' => 9.5], $l('[6,5;9,5]'));
        $this->assertSame(['minimo' => null, 'maximo' => 250.0], $l('(&;250]'));
        $this->assertSame(['minimo' => null, 'maximo' => 50.0], $l('(-&;50]'));
        $this->assertSame(['minimo' => 0.1, 'maximo' => null], $l('(0,1;&)'));
        $this->assertSame(['minimo' => 1000.0, 'maximo' => 2000.0], $l('[1.000;2.000]'));
        $this->assertSame(['minimo' => 4.0, 'maximo' => 10.0], $l('(4,10)'));          // sin «;», la coma separa
        $this->assertSame(['minimo' => 0.0, 'maximo' => 5.0], $l('[0;5) (7;10]'));     // el primer intervalo
        $this->assertSame(['minimo' => 6.5, 'maximo' => null], $l('*[6,5;LS*1,1]'));  // con cálculos, ese extremo no
        $this->assertNull($l('6,5-9,5'));                                               // texto, no un intervalo
        $this->assertNull($l('{"Ausencia" "No detectado"}'));
        $this->assertNull($l('[6]'));                                                   // falta el separador
        $this->assertNull($l(''));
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

    public function test_descarga_en_un_zip_los_pdf_de_los_informes_del_filtro(): void
    {
        // El análisis A-2 solo tiene el informe 12, que no es visible
        $this->web()->getJson('/api/web/informes/pdfs?q='.urlencode('red 2'))->assertNotFound();
        $this->assertSame('F', DB::connection('dynamic')->table('LABINF')->where('INF1COD', 11)->value('INFBVIC'));

        $respuesta = $this->web()->get('/api/web/informes/pdfs')->assertOk();
        $this->assertSame('application/zip', $respuesta->headers->get('Content-Type'));
        $this->assertStringContainsString('informes.zip', $respuesta->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
        // Solo el 11: el 12 no es visible, el 10 está sustituido y el 15 es de otro cliente
        $this->assertSame('1', $respuesta->headers->get('X-Veolab-Informes'));
        $this->assertSame('0', $respuesta->headers->get('X-Veolab-Truncado'));
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($respuesta->baseResponse->getFile()->getPathname()));
        $this->assertSame(1, $zip->numFiles);
        $this->assertStringEndsWith('11.pdf', $zip->getNameIndex(0));
        $this->assertSame(self::PDF, $zip->getFromIndex(0));
        $zip->close();

        // Descargarlo es abrirlo
        $this->assertSame('T', DB::connection('dynamic')->table('LABINF')->where('INF1COD', 11)->value('INFBVIC'));
    }

    public function test_no_descarga_informes_de_otro_cliente_no_visibles_ni_sustituidos(): void
    {
        foreach ([15, 12, 10, 99] as $informe) {
            $this->web()->get('/api/web/informes/'.VeolabWebInformes::id(['', '', $informe]).'/pdf')->assertNotFound();
        }
    }

    public function test_el_limite_de_descargas_es_por_cuenta_y_no_por_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->web()->get('/api/web/informes/pdfs')->assertOk();
        }
        $this->web()->get('/api/web/informes/pdfs')->assertStatus(429);

        // Otra persona desde la misma IP (la misma oficina) sigue pudiendo
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();
        $this->web()->get('/api/web/informes/pdfs')->assertOk();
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

    public function test_el_personal_con_clientes_asociados_solo_ve_los_suyos(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCUSU')->where('USU1COD', 'tecnico1')->update(['EMP2DEL' => '', 'EMP2COD' => 7]);
        $db->table('GRHCLI')->insert(['EMP3DEL' => '', 'EMP3COD' => 7, 'CLI3DEL' => '', 'CLI3COD' => 'C00002']);
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();

        $this->assertSame(['A-5'], array_column($this->informes()->json('data'), 'codigo'));
        $this->web()->getJson('/api/web/informes/operaciones/'.VeolabWebInformes::id(['', 'A', 1]))->assertNotFound();
    }

    public function test_quien_sustituye_a_un_ausente_ve_tambien_sus_clientes_mientras_dura_la_ausencia(): void
    {
        $db = DB::connection('dynamic');
        Schema::connection('dynamic')->create('GRHAUS', function (Blueprint $t) {
            $t->string('EMP3DEL', 10);
            $t->integer('EMP3COD');
            $t->integer('AUS1COD');
            $t->dateTime('AUSDINI')->nullable();
            $t->dateTime('AUSDFIN')->nullable();
            $t->string('EMP2DEL', 10)->nullable();
            $t->integer('EMP2COD')->nullable();
        });
        $db->table('ACCUSU')->where('USU1COD', 'tecnico1')->update(['EMP2DEL' => '', 'EMP2COD' => 7]);
        // El técnico (7) lleva Bodegas Sur; el ausente (9), Aguas del Norte
        $db->table('GRHCLI')->insert([
            ['EMP3DEL' => '', 'EMP3COD' => 7, 'CLI3DEL' => '', 'CLI3COD' => 'C00002'],
            ['EMP3DEL' => '', 'EMP3COD' => 9, 'CLI3DEL' => '', 'CLI3COD' => 'C00001'],
        ]);
        $db->table('GRHAUS')->insert(['EMP3DEL' => '', 'EMP3COD' => 9, 'AUS1COD' => 1, 'AUSDINI' => now()->subDays(2)->startOfDay(),
            'AUSDFIN' => now()->startOfDay(), 'EMP2DEL' => '', 'EMP2COD' => 7]);
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();

        // Hoy es el último día de la ausencia: ve también los del ausente
        $this->assertSame(['A-5', 'A-2', 'A-1'], array_column($this->informes()->json('data'), 'codigo'));

        // Terminada ayer: solo los suyos
        $db->table('GRHAUS')->update(['AUSDFIN' => now()->subDay()->startOfDay()]);
        $this->assertSame(['A-5'], array_column($this->informes()->json('data'), 'codigo'));
    }

    public function test_solo_sirve_como_pdf_del_informe_un_documento_pdf(): void
    {
        $id = VeolabWebInformes::id(['', '', 11]);
        DB::connection('dynamic')->table('DOCFAT')->where('INF2COD', 11)->update(['FATCTIP' => 'html']);

        $this->web()->get("/api/web/informes/$id/pdf")->assertNotFound();
    }

    public function test_el_personal_ve_de_que_cliente_es_cada_analisis_y_filtra_por_cliente_y_punto(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCPER')->update(['PERCCAO' => 'LABOPE.OPE1COD;LABOPE.OPECDES#200;LABOPE.OPETREP;LABOPE.OPEDENV;LABPUM.PUMCDES']);
        $db->table('LABPUM')->insert([
            ['DEL3COD' => '', 'CLI3COD' => 'C00001', 'PUM1COD' => 'P1', 'PUMCDES' => 'Pozo 1'],
            ['DEL3COD' => '', 'CLI3COD' => 'C00002', 'PUM1COD' => 'P1', 'PUMCDES' => 'Depósito'],
        ]);
        $db->table('LABOPE')->whereIn('OPE1COD', [1, 5])->update(['PUM2COD' => 'P1']);
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();

        $datos = $this->informes()->json('data');
        $this->assertSame(['Bodegas Sur', 'Aguas del Norte', 'Aguas del Norte'], array_column($datos, 'cliente'));
        // «Nuevo» es para el cliente: lo que el personal abre no lo marca como visto
        $this->assertSame([false, false, false], array_column($datos, 'nuevo'));
        $this->assertSame([false], array_column($datos[2]['informes'], 'nuevo'));
        $this->assertSame('Aguas del Norte', $this->web()->getJson('/api/web/informes/operaciones/'.VeolabWebInformes::id(['', 'A', 1]))
            ->json('data.cliente'));

        $filtros = $this->web()->getJson('/api/web/informes/filtros')->assertOk()->json();
        $norte = VeolabWebInformes::id(['', 'C00001']);
        $sur = VeolabWebInformes::id(['', 'C00002']);
        $this->assertSame([['id' => $norte, 'nombre' => 'Aguas del Norte'], ['id' => $sur, 'nombre' => 'Bodegas Sur']], $filtros['clientes']);
        $this->assertSame('cliente', $filtros['disponibles'][0]);
        $this->assertNotContains('nuevos', $filtros['disponibles']);
        $this->assertContains('punto', $filtros['disponibles']);
        $this->assertContains('cliente', $filtros['ordenes']);
        $this->assertSame('cliente', $filtros['campos']['operacion'][0]);
        // Los puntos, solo los del cliente elegido (todos los del laboratorio serían demasiados)
        $this->assertSame([], $filtros['puntos']);
        $deposito = VeolabWebInformes::id(['', 'C00002', 'P1']);
        $this->assertSame([['id' => $deposito, 'nombre' => 'Depósito']],
            $this->web()->getJson('/api/web/informes/filtros?cliente='.$sur)->json('puntos'));

        $this->assertSame(['A-5'], array_column($this->informes(['cliente' => $sur])->json('data'), 'codigo'));
        $this->assertSame(['A-2', 'A-1'], array_column($this->informes(['cliente' => $norte])->json('data'), 'codigo'));
        $this->assertSame([], $this->informes(['cliente' => 'inventado'])->json('data'));
        // El punto P1 es de los dos clientes: el filtro distingue de cuál
        $this->assertSame(['A-5'], array_column($this->informes(['punto' => $deposito])->json('data'), 'codigo'));
        $this->assertSame(['A-2', 'A-1', 'A-5'],
            array_column($this->informes(['orden' => 'cliente', 'sentido' => 'asc'])->json('data'), 'codigo'));
        $this->assertSame('Bodegas Sur', $this->web()->getJson('/api/web/informes/exportar?cliente='.$sur)->json('data.0.cliente'));
    }

    public function test_el_personal_no_ve_los_puntos_de_clientes_de_otra_delegacion(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCPER')->update(['PERCCAO' => 'LABOPE.OPE1COD;LABOPE.OPECDES#200;LABPUM.PUMCDES']);
        $db->table('SINCLI')->insert([
            ['DEL3COD' => '02', 'CLI1COD' => 'C00050', 'CLICNOM' => 'De otra', 'CLI2DEL' => '', 'CLI2COD' => ''],
            ['DEL3COD' => '01', 'CLI1COD' => 'C00051', 'CLICNOM' => 'De la suya', 'CLI2DEL' => '', 'CLI2COD' => ''],
        ]);
        $db->table('LABPUM')->insert([
            ['DEL3COD' => '02', 'CLI3COD' => 'C00050', 'PUM1COD' => 'P1', 'PUMCDES' => 'Pozo ajeno'],
            ['DEL3COD' => '01', 'CLI3COD' => 'C00051', 'PUM1COD' => 'P1', 'PUMCDES' => 'Pozo propio'],
        ]);
        // El técnico pasa a la delegación 01
        $db->table('ACCUSU')->where('USU1COD', 'tecnico1')->update(['DEL3COD' => '01']);
        \App\Models\WebUsuario::where('usuario_codigo', 'tecnico1')->update(['usuario_delegacion' => '01']);
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();

        $this->assertSame([], $this->web()->getJson('/api/web/informes/filtros?cliente='.VeolabWebInformes::id(['02', 'C00050']))
            ->assertOk()->json('puntos'));
        $this->assertSame(['Pozo propio'], array_column($this->web()
            ->getJson('/api/web/informes/filtros?cliente='.VeolabWebInformes::id(['01', 'C00051']))->json('puntos'), 'nombre'));
    }

    public function test_un_cliente_ve_tambien_los_analisis_e_informes_de_sus_subclientes(): void
    {
        $db = DB::connection('dynamic');
        $id5 = VeolabWebInformes::id(['', 'A', 5]);
        $informe15 = VeolabWebInformes::id(['', '', 15]);
        $this->web()->getJson("/api/web/informes/operaciones/$id5")->assertNotFound();

        // Bodegas Sur pasa a ser subcliente de Aguas del Norte
        $db->table('SINCLI')->where('CLI1COD', 'C00002')->update(['CLI2COD' => 'C00001']);

        $datos = $this->informes()->json('data');
        $this->assertSame(['A-5', 'A-2', 'A-1'], array_column($datos, 'codigo'));
        $this->assertSame(['Bodegas Sur', 'Aguas del Norte', 'Aguas del Norte'], array_column($datos, 'cliente'));
        $this->web()->getJson("/api/web/informes/operaciones/$id5")->assertOk();
        $this->web()->get("/api/web/informes/$informe15/pdf")->assertOk();

        $filtros = $this->web()->getJson('/api/web/informes/filtros')->json();
        $this->assertSame(['Aguas del Norte', 'Bodegas Sur'], array_column($filtros['clientes'], 'nombre'));
        $this->assertSame(['A-5'], array_column($this->informes(['cliente' => VeolabWebInformes::id(['', 'C00002'])])->json('data'), 'codigo'));
        // Un cliente que no es suyo no le da nada
        $db->table('SINCLI')->insert(['DEL3COD' => '', 'CLI1COD' => 'C00009', 'CLICNOM' => 'Ajeno', 'CLI2DEL' => '', 'CLI2COD' => '']);
        $this->assertSame([], $this->informes(['cliente' => VeolabWebInformes::id(['', 'C00009'])])->json('data'));
    }

    public function test_sin_informes_en_el_perfil_o_sin_sesion_no_hay_acceso(): void
    {
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'LAB_INF')->update(['PYFNACC' => 0]);
        $this->informes()->assertForbidden();

        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->informes()->assertUnauthorized();
    }
}
