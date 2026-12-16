<?php

namespace Tests\Feature;

use App\Http\Controllers\ResultadoController;
use App\Support\VeolabAudit;
use App\Support\VeolabResults;
use App\Support\VeolabVersion;
use App\Support\VeolabWebInformes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Resultados de Veolab Web (/api/web/resultados).
 *
 * tecnico1 es el empleado 7 (Marta). Operación 1 (Aguas del Norte, recibida): pH (A editable con
 * rangos, B con fórmula, C oculta en resultados) sin valores, de Marta y de la sección 1
 * (Fisicoquímica); Hierro ya hecho, de Luis (8). Operación 2 (Bodegas Sur, recibida): pH de Luis,
 * sin valores, y Olor (casilla). Operación 3: validada, pH sin valores (no está pendiente).
 * El motor (ResultadoController::aplicar) se sustituye por uno falso: aquí se prueban los
 * permisos, la hoja, la forma de las filas y lo que se le pide; el cálculo es el de la API v2.
 */
class WebResultadosTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararLaboratorioWeb();
        $this->crearTablas();
    }

    protected function tearDown(): void
    {
        VeolabVersion::forget();
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function crearTablas(): void
    {
        $tablas = [
            'LABOPE' => ['s' => ['DEL3COD', 'OPE1SER', 'OPECDES', 'OPECREF', 'OPEBANU', 'CLI2DEL', 'CLI2COD'], 'i' => ['OPE1COD', 'OPENEST'], 'd' => ['OPETREP']],
            'LABRES' => ['s' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'RESCNOM', 'RESCUNI', 'RESCOBS', 'EMP2DEL', 'SEC2DEL'],
                'i' => ['OPE3COD', 'RESNORD', 'EMP2COD', 'SEC2COD'], 'd' => ['RESTINI', 'RESTFIN']],
            'LABCOR' => ['s' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'CORCVAL', 'CORCTIT', 'CORCTI2', 'CORCTI3', 'CORBACT', 'CORBEDI', 'CORBRES', 'MAR2DEL'],
                'i' => ['OPE3COD', 'COR1COD', 'MAR2COD']],
            'LABCOT' => ['s' => ['TEC3DEL', 'TEC3COD', 'COTCTIP', 'COTCSEL', 'COTCPRE', 'COTCFOM'], 'i' => ['COT1COD']],
            'LABSEC' => ['s' => ['DEL3COD', 'SECCDES', 'DEP2DEL'], 'i' => ['SEC1COD', 'DEP2COD']],
            'LABMAR' => ['s' => ['DEL3COD', 'MARCDES', 'MARCESF'], 'i' => ['MAR1COD', 'MARNCOF', 'MARNCOB']],
            'SINCLI' => ['s' => ['DEL3COD', 'CLI1COD', 'CLICNOM'], 'i' => []],
            'GRHEMP' => ['s' => ['DEL3COD', 'EMPCNOM'], 'i' => ['EMP1COD']],
            'GRHEYC' => ['s' => ['EMP3DEL', 'CAR3DEL'], 'i' => ['EMP3COD', 'CAR3COD']],
            'GRHCAR' => ['s' => ['DEL3COD', 'DEP2DEL'], 'i' => ['CAR1COD', 'DEP2COD']],
            'LABIYO' => ['s' => ['OPE3DEL', 'OPE3SER', 'INF3DEL', 'INF3SER', 'IYOBHIS'], 'i' => ['OPE3COD', 'INF3COD']],
            'LABINF' => ['s' => ['DEL3COD', 'INF1SER', 'INFCVAL', 'INFBSUS'], 'i' => ['INF1COD']],
            'LABFIR' => ['s' => ['INF3DEL', 'INF3SER', 'FIRBVAL', 'DEP3DEL'], 'i' => ['INF3COD', 'DEP3COD'], 'd' => ['FIRDFEC']],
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
            });
        }

        $db = DB::connection('dynamic');
        $db->table('ACCUSU')->where('USU1COD', 'tecnico1')->update(['EMP2DEL' => '', 'EMP2COD' => 7]);
        // Resultados con escritura y especial 1 (todas las operaciones)
        $db->table('ACCPYF')->insert(['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'LAB_RES', 'PYFNACC' => 3 | 4]);
        $db->table('GRHEMP')->insert([['DEL3COD' => '', 'EMP1COD' => 7, 'EMPCNOM' => 'Marta'], ['DEL3COD' => '', 'EMP1COD' => 8, 'EMPCNOM' => 'Luis']]);
        $db->table('SINCLI')->insert([['DEL3COD' => '', 'CLI1COD' => 'C00001', 'CLICNOM' => 'Aguas del Norte'], ['DEL3COD' => '', 'CLI1COD' => 'C00002', 'CLICNOM' => 'Bodegas Sur']]);
        $db->table('LABSEC')->insert([['DEL3COD' => '', 'SEC1COD' => 1, 'SECCDES' => 'Fisicoquímica', 'DEP2DEL' => '', 'DEP2COD' => 3],
            ['DEL3COD' => '', 'SEC1COD' => 2, 'SECCDES' => 'Microbiología', 'DEP2DEL' => '', 'DEP2COD' => 4]]);
        $db->table('LABMAR')->insert(['DEL3COD' => '', 'MAR1COD' => 1, 'MARCDES' => 'Fuera de rango', 'MARNCOF' => 255, 'MARNCOB' => -1, 'MARCESF' => 'G']);

        $op = fn (int $cod, string $cli, int $estado) => ['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => $cod, 'OPECDES' => "Muestra {$cod}",
            'OPECREF' => null, 'OPEBANU' => 'F', 'CLI2DEL' => '', 'CLI2COD' => $cli, 'OPENEST' => $estado, 'OPETREP' => '2026-12-15 09:00:00'];
        $db->table('LABOPE')->insert([$op(1, 'C00001', 1), $op(2, 'C00002', 1), $op(3, 'C00001', 5)]);

        $res = fn (int $op, string $tec, string $nom, int $orden, int $emp, int $sec) => ['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => $op,
            'TEC3DEL' => '', 'TEC3COD' => $tec, 'RESCNOM' => $nom, 'RESCUNI' => $tec === 'PH' ? 'ud. pH' : null, 'RESNORD' => $orden,
            'EMP2DEL' => '', 'EMP2COD' => $emp, 'SEC2DEL' => '', 'SEC2COD' => $sec];
        $db->table('LABRES')->insert([
            $res(1, 'PH', 'pH', 1, 7, 1), $res(1, 'FE', 'Hierro', 2, 8, 1),
            $res(2, 'PH', 'pH', 1, 8, 1), $res(2, 'OL', 'Olor', 2, 0, 2),
            $res(3, 'PH', 'pH', 1, 7, 1),
        ]);
        $db->table('LABCOT')->insert([
            ['TEC3DEL' => '', 'TEC3COD' => 'PH', 'COT1COD' => 1, 'COTCTIP' => 'N', 'COTCSEL' => null, 'COTCPRE' => null, 'COTCFOM' => null],
            ['TEC3DEL' => '', 'TEC3COD' => 'PH', 'COT1COD' => 2, 'COTCTIP' => 'N', 'COTCSEL' => null, 'COTCPRE' => null, 'COTCFOM' => 'A*2'],
            ['TEC3DEL' => '', 'TEC3COD' => 'PH', 'COT1COD' => 3, 'COTCTIP' => 'T', 'COTCSEL' => null, 'COTCPRE' => null, 'COTCFOM' => null],
            ['TEC3DEL' => '', 'TEC3COD' => 'FE', 'COT1COD' => 1, 'COTCTIP' => 'N', 'COTCSEL' => null, 'COTCPRE' => null, 'COTCFOM' => null],
            ['TEC3DEL' => '', 'TEC3COD' => 'OL', 'COT1COD' => 1, 'COTCTIP' => 'T', 'COTCSEL' => 'Normal; Anómalo', 'COTCPRE' => 'Normal', 'COTCFOM' => null],
        ]);
        $cor = fn (int $op, string $tec, int $col, ?string $valor, string $titulo, string $edi = 'T', string $res = 'T') => ['OPE3DEL' => '', 'OPE3SER' => '',
            'OPE3COD' => $op, 'TEC3DEL' => '', 'TEC3COD' => $tec, 'COR1COD' => $col, 'CORCVAL' => $valor, 'CORCTIT' => $titulo, 'CORCTI2' => null,
            'CORCTI3' => null, 'CORBACT' => 'T', 'CORBEDI' => $edi, 'CORBRES' => $res, 'MAR2DEL' => '', 'MAR2COD' => 0];
        $db->table('LABCOR')->insert([
            $cor(1, 'PH', 1, null, 'Valor'), $cor(1, 'PH', 2, null, 'Doble', 'F'), $cor(1, 'PH', 3, null, 'Interna', 'T', 'F'),
            $cor(1, 'FE', 1, '0,2', 'Valor'),
            $cor(2, 'PH', 1, null, 'Valor'), $cor(2, 'PH', 2, null, 'Doble', 'F'), $cor(2, 'PH', 3, null, 'Interna', 'T', 'F'),
            $cor(2, 'OL', 1, null, 'Olor'),
            $cor(3, 'PH', 1, null, 'Valor'), $cor(3, 'PH', 2, null, 'Doble', 'F'), $cor(3, 'PH', 3, null, 'Interna', 'T', 'F'),
        ]);
    }

    private function entrarTecnico()
    {
        return $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1']);
    }

    private function idOperacion(int $cod): string
    {
        return VeolabWebInformes::id(['', '', $cod]);
    }

    private function idTecnica(string $tec): string
    {
        return VeolabWebInformes::id(['', $tec]);
    }

    /** Motor falso: guarda lo que se le pide y devuelve la rejilla que se le dé. */
    private function motor(?callable $respuesta = null): object
    {
        $motor = new class
        {
            public array $peticiones = [];

            public array $actores = [];

            public $respuesta;

            public function aplicar(array $op, array $cuerpo, bool $grabar = true): ?array
            {
                $this->peticiones[] = [$op, $cuerpo, $grabar];
                $this->actores[] = (new \ReflectionProperty(VeolabAudit::class, 'actor'))->getValue();

                return ($this->respuesta)($op, $cuerpo, $grabar);
            }
        };
        $motor->respuesta = $respuesta ?? fn () => ['estado' => 1, 'avisos' => [], 'rejilla' => ['tecnicas' => [], 'celdas' => [], 'cambios' => []]];
        $this->app->instance(ResultadoController::class, $motor);

        return $motor;
    }

    public function test_sin_lab_res_o_siendo_cliente_no_hay_resultados(): void
    {
        $this->entrar()->assertOk();
        $this->web()->getJson('/api/web/resultados/filtros')->assertForbidden();
        $this->web()->postJson('/api/web/logout')->assertNoContent();

        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'LAB_RES')->update(['PYFNACC' => 0]);
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/resultados/hoja')->assertForbidden();
    }

    public function test_filtros_con_lo_pendiente(): void
    {
        $this->entrarTecnico()->assertOk();
        $filtros = $this->web()->getJson('/api/web/resultados/filtros')->assertOk()->json();

        // pH de las operaciones 1 y 2 y Olor de la 2; el Hierro ya está y la operación 3 está validada
        $this->assertSame([true, 'todas', 3, 1], [$filtros['escribe'], $filtros['alcance'], $filtros['pendientes'], $filtros['mias']]);
        $this->assertSame([['id' => $this->idTecnica('OL'), 'nombre' => 'Olor', 'pendientes' => 1],
            ['id' => $this->idTecnica('PH'), 'nombre' => 'pH', 'pendientes' => 2]], $filtros['parametros']);
        $this->assertSame(['Fisicoquímica', 'Microbiología'], array_column($filtros['secciones'], 'nombre'));
    }

    public function test_la_hoja_de_pendientes_y_la_de_una_operacion(): void
    {
        $this->entrarTecnico()->assertOk();
        $hoja = $this->web()->getJson('/api/web/resultados/hoja')->assertOk()->json();
        $this->assertFalse($hoja['hay_mas']);
        $this->assertSame([['Muestra 1', 'pH'], ['Muestra 2', 'pH'], ['Muestra 2', 'Olor']],
            array_map(fn ($f) => [$f['operacion']['descripcion'], $f['parametro']['nombre']], $hoja['filas']));

        $ph = $hoja['filas'][0];
        $this->assertSame(['Aguas del Norte', 'ud. pH', 'Fisicoquímica', 'Marta', true, null],
            [$ph['operacion']['cliente'], $ph['parametro']['unidad'], $ph['seccion'], $ph['analista'], $ph['editable'], $ph['bloqueo']]);
        // La columna oculta en resultados (CORBRES) no sale; la de fórmula, sí, sin poder editarla
        $this->assertSame([['A', 'Valor', 'numero', true, false], ['B', 'Doble', 'numero', false, true]],
            array_map(fn ($c) => [$c['letra'], $c['titulo'], $c['tipo'], $c['editable'], $c['formula']], $ph['celdas']));
        $olor = $hoja['filas'][2]['celdas'][0];
        $this->assertSame([['Normal', 'Anómalo'], 'Normal'], [$olor['opciones'], $olor['predeterminado']]);

        // Por parámetro y solo las mías
        $this->assertCount(2, $this->web()->getJson('/api/web/resultados/hoja?parametro='.$this->idTecnica('PH'))->json('filas'));
        $this->assertSame(['Muestra 1'], array_column(array_column($this->web()->getJson('/api/web/resultados/hoja?mias=1')->json('filas'), 'operacion'), 'descripcion'));

        // Una operación: todas sus técnicas, también las hechas, con su marca
        DB::connection('dynamic')->table('LABCOR')->where('OPE3COD', 1)->where('TEC3COD', 'FE')->update(['MAR2COD' => 1]);
        $filas = $this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(1))->assertOk()->json('filas');
        $this->assertSame(['pH', 'Hierro'], array_column(array_column($filas, 'parametro'), 'nombre'));
        $this->assertSame(['0,2', ['nombre' => 'Fuera de rango', 'color' => '#ff0000', 'fondo' => null, 'estilo' => 'negrita']],
            [$filas[1]['celdas'][0]['valor'], $filas[1]['celdas'][0]['marca']]);
    }

    public function test_vinculadas_y_departamento(): void
    {
        $db = DB::connection('dynamic');
        // Especial 2: solo sus técnicas
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_RES')->update(['PYFNACC' => 3 | (4 << 1)]);
        $this->entrarTecnico()->assertOk();
        $this->assertSame(['vinculadas', 1], [$this->web()->getJson('/api/web/resultados/filtros')->json('alcance'),
            $this->web()->getJson('/api/web/resultados/filtros')->json('pendientes')]);
        $this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(2))->assertOk()->assertJsonCount(0, 'filas');

        // Especial 5: las secciones de sus departamentos (cargo 1, departamento 4: Microbiología)
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_RES')->update(['PYFNACC' => 3 | (4 << 4)]);
        $db->table('GRHCAR')->insert(['DEL3COD' => '', 'CAR1COD' => 1, 'DEP2DEL' => '', 'DEP2COD' => 4]);
        $db->table('GRHEYC')->insert(['EMP3DEL' => '', 'EMP3COD' => 7, 'CAR3DEL' => '', 'CAR3COD' => 1]);
        $filas = $this->web()->getJson('/api/web/resultados/hoja')->json('filas');
        $this->assertSame(['Olor'], array_column(array_column($filas, 'parametro'), 'nombre'));
    }

    public function test_calcular_devuelve_como_quedarian_las_filas(): void
    {
        $motor = $this->motor(function (array $op, array $cuerpo, bool $grabar) {
            $tec = VeolabResults::key('', 'PH');
            $celdas = [$tec => [1 => ['value' => '9,5', 'mark' => ['', 1]], 2 => ['value' => '19', 'mark' => ['', 0]]]];

            return ['estado' => 3, 'avisos' => [['tecnica_delegacion' => '', 'tecnica_codigo' => 'PH', 'columna' => 'A', 'aviso' => 'Revisar']],
                'rejilla' => ['tecnicas' => [], 'celdas' => $celdas, 'cambios' => [$tec => ['RESTINI' => '2026-12-16 10:00:00']]]];
        });
        $this->entrarTecnico()->assertOk();

        $respuesta = $this->web()->postJson('/api/web/resultados/calcular', ['operaciones' => [[
            'id' => $this->idOperacion(1), 'tecnicas' => [['tecnica' => $this->idTecnica('PH'), 'valores' => ['A' => '9.5']]],
        ]]])->assertOk()->json('operaciones.0');

        [$op, $cuerpo, $grabar] = $motor->peticiones[0];
        $this->assertSame([['', '', 1], false], [$op, $grabar]);
        $this->assertSame(['tecnicas' => [['tecnica_delegacion' => '', 'tecnica_codigo' => 'PH', 'valores' => ['A' => '9.5']]],
            'usuario_delegacion' => '', 'usuario_codigo' => 'tecnico1'], $cuerpo);
        $this->assertSame(['Veolab Web: Tecnico1'], $motor->actores);

        $this->assertFalse($respuesta['guardada']);
        $ph = $respuesta['filas'][0];
        $this->assertSame(['9,5', 'Fuera de rango', '19', '2026-12-16T10:00:00'],
            [$ph['celdas'][0]['valor'], $ph['celdas'][0]['marca']['nombre'], $ph['celdas'][1]['valor'], $ph['inicio']]);
        // Lo grabado sigue siendo lo de la base: con ello se avisa si otro lo cambia
        $this->assertSame('', $ph['celdas'][0]['grabado']);
        $this->assertSame([['fila' => $ph['id'], 'letra' => 'A', 'texto' => 'Revisar']], $respuesta['avisos']);

        // Un parámetro que no es de la operación no llega al motor
        $this->web()->postJson('/api/web/resultados/calcular', ['operaciones' => [[
            'id' => $this->idOperacion(1), 'tecnicas' => [['tecnica' => $this->idTecnica('OL'), 'valores' => ['A' => 'Normal']]],
        ]]])->assertOk()->assertJsonPath('operaciones.0.error', 'Hay un parámetro que no está en la operación o que no puedes ver');
        $this->assertCount(1, $motor->peticiones);
    }

    public function test_un_error_del_motor_se_devuelve_con_la_operacion(): void
    {
        $this->motor(fn () => throw new \App\Exceptions\BusinessRuleException('El valor de la columna A de la técnica PH debe ser numérico'));
        $this->entrarTecnico()->assertOk();
        $respuesta = $this->web()->postJson('/api/web/resultados/calcular', ['operaciones' => [[
            'id' => $this->idOperacion(1), 'tecnicas' => [['tecnica' => $this->idTecnica('PH'), 'valores' => ['A' => 'siete']]],
        ]]])->assertOk()->json('operaciones.0');
        $this->assertSame('El valor de la columna A de la técnica PH debe ser numérico', $respuesta['error']);
        // Con las filas como están, para que la web no se quede sin nada
        $this->assertSame('pH', $respuesta['filas'][0]['parametro']['nombre']);
    }

    public function test_guardar_con_permisos_bloqueos_y_conflictos(): void
    {
        $motor = $this->motor();
        $db = DB::connection('dynamic');
        $guardar = fn (int $op, array $originales = ['A' => '']) => $this->web()->postJson('/api/web/resultados/guardar', ['operaciones' => [[
            'id' => $this->idOperacion($op), 'tecnicas' => [['tecnica' => $this->idTecnica('PH'), 'valores' => ['A' => '7,2'], 'originales' => $originales]],
        ]]]);

        // Solo lectura: no se guarda
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_RES')->update(['PYFNACC' => 1 | 4]);
        $this->entrarTecnico()->assertOk();
        $guardar(1)->assertForbidden();
        $this->assertSame([], $motor->peticiones);
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_RES')->update(['PYFNACC' => 3 | 4]);

        $guardar(1)->assertOk()->assertJsonPath('operaciones.0.guardada', true);
        $this->assertSame(true, $motor->peticiones[0][2]);

        // Otro ha puesto un valor desde que se leyó: no se graba y se dice cuál
        $db->table('LABCOR')->where('OPE3COD', 2)->where('TEC3COD', 'PH')->where('COR1COD', 1)->update(['CORCVAL' => '6,9']);
        $conflicto = $guardar(2)->assertOk()->json('operaciones.0');
        $this->assertFalse($conflicto['guardada']);
        $this->assertSame([['fila' => VeolabWebInformes::id(['', '', 2, '', 'PH']), 'letra' => 'A', 'valor' => '6,9']], $conflicto['conflictos']);
        $this->assertCount(1, $motor->peticiones);
        // Con lo que hay ahora como original, sí
        $guardar(2, ['A' => '6,9'])->assertOk()->assertJsonPath('operaciones.0.guardada', true);

        // En un informe validado: la hoja lo dice y no se graba
        $db->table('LABINF')->insert(['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 1, 'INFCVAL' => 'V', 'INFBSUS' => 'F']);
        $db->table('LABIYO')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 1, 'INF3DEL' => '', 'INF3SER' => '', 'INF3COD' => 1, 'IYOBHIS' => 'F']);
        $fila = $this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(1))->json('filas.0');
        $this->assertSame([false, 'La operación está en un informe validado y sus resultados no pueden modificarse'], [$fila['editable'], $fila['bloqueo']]);
        $guardar(1)->assertOk()->assertJsonPath('operaciones.0.error', 'La operación está en un informe validado y sus resultados no pueden modificarse');
        $this->assertCount(2, $motor->peticiones);
    }

    public function test_lectura_de_una_etiqueta_o_un_numero(): void
    {
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/resultados/lectura?codigo=2')->assertOk()->assertJsonPath('operacion', $this->idOperacion(2));
        $this->web()->getJson('/api/web/resultados/lectura?codigo=99')->assertNotFound();
        $this->web()->getJson('/api/web/resultados/lectura?codigo=hola')->assertNotFound();
    }
}
