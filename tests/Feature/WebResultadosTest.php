<?php

namespace Tests\Feature;

use App\Http\Controllers\ResultadoController;
use App\Support\VeolabAudit;
use App\Support\VeolabAuthorizations;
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
        VeolabAuthorizations::forget();
        (new \ReflectionProperty(VeolabAuthorizations::class, 'available'))->setValue(null, []);
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function crearTablas(): void
    {
        $tablas = [
            'LABOPE' => ['s' => ['DEL3COD', 'OPE1SER', 'OPECDES', 'OPECREF', 'OPEBANU', 'CLI2DEL', 'CLI2COD', 'DIC2DEL', 'OPEBURG'], 'i' => ['OPE1COD', 'OPENEST', 'DIC2COD'],
                'd' => ['OPETREC', 'OPETREP', 'OPEDINI', 'OPEDFIN']],
            'LABDIC' => ['s' => ['DEL3COD', 'DICCDES', 'DICBBAJ'], 'i' => ['DIC1COD']],
            'LABRES' => ['s' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'RESCNOM', 'RESCUNI', 'RESCOBS', 'EMP2DEL', 'SEC2DEL', 'RESCNOR'],
                'i' => ['OPE3COD', 'RESNORD', 'EMP2COD', 'SEC2COD', 'RESNTIE'], 'd' => ['RESTINI', 'RESTFIN', 'RESDACR']],
            'LABCOR' => ['s' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'CORCVAL', 'CORCTIT', 'CORCTI2', 'CORCTI3', 'CORBACT', 'CORBEDI', 'CORBRES', 'MAR2DEL'],
                'i' => ['OPE3COD', 'COR1COD', 'MAR2COD']],
            'LABCOT' => ['s' => ['TEC3DEL', 'TEC3COD', 'COTCTIP', 'COTCSEL', 'COTCPRE', 'COTCFOM'], 'i' => ['COT1COD']],
            'LABSEC' => ['s' => ['DEL3COD', 'SECCDES', 'DEP2DEL'], 'i' => ['SEC1COD', 'DEP2COD', 'SECNICO', 'SECNORD']],
            'LABMAR' => ['s' => ['DEL3COD', 'MARCDES', 'MARCESF', 'MARCSUS', 'MARBBAJ'], 'i' => ['MAR1COD', 'MARNCOF', 'MARNCOB']],
            'SINCLI' => ['s' => ['DEL3COD', 'CLI1COD', 'CLICNOM'], 'i' => []],
            'GRHEMP' => ['s' => ['DEL3COD', 'EMPCNOM', 'EMPBANA', 'EMPBBAJ'], 'i' => ['EMP1COD']],
            'GRHEYC' => ['s' => ['EMP3DEL', 'CAR3DEL'], 'i' => ['EMP3COD', 'CAR3COD']],
            'GRHCAR' => ['s' => ['DEL3COD', 'DEP2DEL'], 'i' => ['CAR1COD', 'DEP2COD']],
            'GRHCLI' => ['s' => ['EMP3DEL', 'CLI3DEL', 'CLI3COD'], 'i' => ['EMP3COD']],
            'LABIYO' => ['s' => ['OPE3DEL', 'OPE3SER', 'INF3DEL', 'INF3SER', 'IYOBHIS'], 'i' => ['OPE3COD', 'INF3COD']],
            'LABINF' => ['s' => ['DEL3COD', 'INF1SER', 'INFCVAL', 'INFBSUS'], 'i' => ['INF1COD']],
            'LABFIR' => ['s' => ['INF3DEL', 'INF3SER', 'FIRBVAL', 'DEP3DEL'], 'i' => ['INF3COD', 'DEP3COD'], 'd' => ['FIRDFEC']],
            'ACCCFC' => ['s' => ['CFCCNOM'], 'i' => []],
            'ACCPER' => ['s' => ['DEL3COD'], 'i' => ['PER1COD', 'PERNESD', 'PERNESH']],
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
        $db->table('GRHEMP')->insert([['DEL3COD' => '', 'EMP1COD' => 7, 'EMPCNOM' => 'Marta', 'EMPBANA' => 'T', 'EMPBBAJ' => 'F'],
            ['DEL3COD' => '', 'EMP1COD' => 8, 'EMPCNOM' => 'Luis', 'EMPBANA' => 'T', 'EMPBBAJ' => null],
            ['DEL3COD' => '', 'EMP1COD' => 9, 'EMPCNOM' => 'Ana (recepción)', 'EMPBANA' => 'F', 'EMPBBAJ' => 'F'],
            ['DEL3COD' => '', 'EMP1COD' => 10, 'EMPCNOM' => 'Pedro (de baja)', 'EMPBANA' => 'T', 'EMPBBAJ' => 'T']]);
        $db->table('SINCLI')->insert([['DEL3COD' => '', 'CLI1COD' => 'C00001', 'CLICNOM' => 'Aguas del Norte'], ['DEL3COD' => '', 'CLI1COD' => 'C00002', 'CLICNOM' => 'Bodegas Sur']]);
        $db->table('LABSEC')->insert([['DEL3COD' => '', 'SEC1COD' => 1, 'SECCDES' => 'Fisicoquímica', 'DEP2DEL' => '', 'DEP2COD' => 3, 'SECNICO' => 13],
            ['DEL3COD' => '', 'SEC1COD' => 2, 'SECCDES' => 'Microbiología', 'DEP2DEL' => '', 'DEP2COD' => 4, 'SECNICO' => 6]]);
        $db->table('LABMAR')->insert([['DEL3COD' => '', 'MAR1COD' => 1, 'MARCDES' => 'Fuera de rango', 'MARNCOF' => 255, 'MARNCOB' => -1, 'MARCESF' => 'G', 'MARCSUS' => null, 'MARBBAJ' => 'F'],
            ['DEL3COD' => '', 'MAR1COD' => 2, 'MARCDES' => 'No detectado', 'MARNCOF' => -1, 'MARNCOB' => -1, 'MARCESF' => '', 'MARCSUS' => 'N.D.', 'MARBBAJ' => null],
            ['DEL3COD' => '', 'MAR1COD' => 3, 'MARCDES' => 'Antigua', 'MARNCOF' => -1, 'MARNCOB' => -1, 'MARCESF' => '', 'MARCSUS' => null, 'MARBBAJ' => 'T']]);

        $op = fn (int $cod, string $cli, int $estado) => ['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => $cod, 'OPECDES' => "Muestra {$cod}",
            'OPECREF' => null, 'OPEBANU' => 'F', 'CLI2DEL' => '', 'CLI2COD' => $cli, 'OPENEST' => $estado, 'OPETREP' => '2026-12-15 09:00:00'];
        $db->table('LABOPE')->insert([$op(1, 'C00001', 2), $op(2, 'C00002', 2), $op(3, 'C00001', 5)]);

        $res = fn (int $op, string $tec, string $nom, int $orden, int $emp, int $sec) => ['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => $op,
            'TEC3DEL' => '', 'TEC3COD' => $tec, 'RESCNOM' => $nom, 'RESCUNI' => $tec === 'PH' ? 'ud. pH' : null, 'RESNORD' => $orden,
            'EMP2DEL' => '', 'EMP2COD' => $emp, 'SEC2DEL' => '', 'SEC2COD' => $sec, 'RESDACR' => $tec === 'PH' ? '2020-01-01 00:00:00' : null];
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

            /** Departamentos cuyas firmas bloquean en cada petición (null: cualquiera) */
            public array $firmas = [];

            public $respuesta;

            public function aplicar(array $op, array $cuerpo, bool $grabar = true, ?array $departamentosFirma = null): ?array
            {
                $this->peticiones[] = [$op, $cuerpo, $grabar];
                $this->firmas[] = $departamentosFirma;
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
        $this->assertSame([true, 'todas', 3, null], [$filtros['escribe'], $filtros['alcance'], $filtros['pendientes'], $filtros['estados']]);
        // Sin elegir estados, los de Resultados de Veolab: Preparada, Iniciada y Finalizada
        $this->assertSame([range(0, 7), [2, 3, 4], [2, 3, 4]],
            [$filtros['estados_permitidos'], $filtros['estados_predeterminados'], $filtros['estados_elegidos']]);
        // Todos los que ve, también los hechos, con sus pendientes
        $this->assertSame([[$this->idTecnica('FE'), 'Hierro', 0], [$this->idTecnica('OL'), 'Olor', 1], [$this->idTecnica('PH'), 'pH', 2]],
            array_map(fn ($p) => [$p['id'], $p['nombre'], $p['pendientes']], $filtros['parametros']));
        // Con la bola de su sección (el color de Veolab) y la medalla si está acreditado
        $this->assertSame(['Hierro' => [13, false], 'Olor' => [6, false], 'pH' => [13, true]],
            array_combine(array_column($filtros['parametros'], 'nombre'), array_map(fn ($p) => [$p['icono'], $p['acreditado']], $filtros['parametros'])));
        $this->assertSame([13, 6], array_column($filtros['secciones'], 'icono'));
        $this->assertSame(['Fisicoquímica', 'Microbiología'], array_column($filtros['secciones'], 'nombre'));
        // Unidad, sección y la recepción de la pendiente más antigua (sin pendientes, null)
        DB::connection('dynamic')->table('LABOPE')->where('OPE1COD', 2)->update(['OPETREP' => '2026-12-17 10:00:00']);
        $parametros = collect($this->web()->getJson('/api/web/resultados/filtros')->json('parametros'))->keyBy('nombre');
        $this->assertSame(['ud. pH', 'Fisicoquímica', '2026-12-15T09:00:00'], [$parametros['pH']['unidad'], $parametros['pH']['seccion'], $parametros['pH']['antigua']]);
        $this->assertSame('2026-12-17T10:00:00', $parametros['Olor']['antigua']);
        $this->assertNull($parametros['Hierro']['antigua']);
    }

    public function test_lista_de_trabajo_busqueda_y_lote(): void
    {
        $this->entrarTecnico()->assertOk();
        DB::connection('dynamic')->table('LABOPE')->where('OPE1COD', 2)->update(['OPETREP' => now()->format('Y-m-d H:i:s'), 'OPECREF' => 'Depósito 4']);

        // Recibidas hoy: solo la operación 2 (pH y Olor)
        $hoy = $this->web()->getJson('/api/web/resultados/filtros?recepcion=hoy')->assertOk()->json();
        $this->assertSame([2, ['Olor' => 1, 'pH' => 1]], [$hoy['pendientes'], array_column($hoy['parametros'], 'pendientes', 'nombre')]);
        $this->web()->getJson('/api/web/resultados/filtros?recepcion=ayer')->assertStatus(422);
        $this->assertCount(2, $this->web()->getJson('/api/web/resultados/hoja?recepcion=hoy')->json('filas'));

        // Búsqueda por cliente, referencia o número
        $porCliente = $this->web()->getJson('/api/web/resultados/buscar?texto=bodegas')->assertOk()->json('muestras');
        $this->assertSame([[$this->idOperacion(2), 'Bodegas Sur', 'Muestra 2', 'Depósito 4']],
            array_map(fn ($m) => [$m['id'], $m['cliente'], $m['descripcion'], $m['referencia']], $porCliente));
        $this->assertSame([$this->idOperacion(2)], array_column($this->web()->getJson('/api/web/resultados/buscar?texto=depósito')->json('muestras'), 'id'));
        $this->assertSame([$this->idOperacion(1)], array_column($this->web()->getJson('/api/web/resultados/buscar?texto=1')->json('muestras'), 'id'));
        $this->assertSame([], $this->web()->getJson('/api/web/resultados/buscar?texto=zz')->json('muestras'));

        // La lista para elegir: con pendientes, de la recepción más antigua a la más reciente
        $lista = $this->web()->getJson('/api/web/resultados/muestras')->assertOk()->json();
        $this->assertSame([[$this->idOperacion(1), 1], [$this->idOperacion(2), 2]],
            array_map(fn ($m) => [$m['id'], $m['pendientes']], $lista['muestras']));
        $this->assertNull($lista['siguiente']);
        $this->assertSame([$this->idOperacion(2)], array_column($this->web()->getJson('/api/web/resultados/muestras?recepcion=hoy')->json('muestras'), 'id'));
        // Con las completas y también las validadas (la 3): de la más reciente a la más antigua, con lo que les falta, fechas y estado
        DB::connection('dynamic')->table('LABOPE')->where('OPE1COD', 1)->update(['OPEDINI' => '2026-12-15 10:00:00']);
        $this->assertCount(2, $this->web()->getJson('/api/web/resultados/muestras?todas=1')->json('muestras'));
        $todas = $this->web()->getJson('/api/web/resultados/muestras?todas=1&estados=2,3,4,5')->assertOk()->json('muestras');
        $this->assertSame([[$this->idOperacion(2), 2, 2], [$this->idOperacion(3), 1, 5], [$this->idOperacion(1), 1, 2]],
            array_map(fn ($m) => [$m['id'], $m['pendientes'], $m['estado']], $todas));
        $this->assertSame(['2026-12-15T10:00:00', null], [$todas[2]['inicio'], $todas[2]['fin']]);

        // Un lote: lo pendiente de sus muestras, en el orden en que se eligieron (la gradilla leída)
        $lote = $this->idOperacion(2).','.$this->idOperacion(1);
        $hoja = $this->web()->getJson('/api/web/resultados/hoja?lote='.$lote)->assertOk()->json();
        $this->assertSame([['Muestra 2', 'pH'], ['Muestra 2', 'Olor'], ['Muestra 1', 'pH']],
            array_map(fn ($f) => [$f['operacion']['descripcion'], $f['parametro']['nombre']], $hoja['filas']));
        $this->assertSame([false, null, ['Muestra 2', 'Muestra 1']], [$hoja['hay_mas'], $hoja['siguiente'], array_column($hoja['lote'], 'descripcion')]);
        // Con los ya hechos, también el Hierro de la 1
        $this->assertCount(4, $this->web()->getJson('/api/web/resultados/hoja?todas=1&lote='.$lote)->json('filas'));
        $this->web()->getJson('/api/web/resultados/hoja?lote=no-vale')->assertNotFound();
    }

    public function test_estados_elegidos_dentro_de_los_del_perfil(): void
    {
        $this->entrarTecnico()->assertOk();
        $db = DB::connection('dynamic');
        $db->table('LABOPE')->where('OPE1COD', 2)->update(['OPENEST' => 1]);

        // Solo Recibida: el Olor y el pH de la 2
        $recibidas = $this->web()->getJson('/api/web/resultados/filtros?estados=1')->assertOk()->json();
        $this->assertSame([2, [1]], [$recibidas['pendientes'], $recibidas['estados_elegidos']]);
        $this->assertSame(['Muestra 2', 'Muestra 2'],
            array_column(array_column($this->web()->getJson('/api/web/resultados/hoja?estados=1')->json('filas'), 'operacion'), 'descripcion'));
        $this->assertSame([$this->idOperacion(2)], array_column($this->web()->getJson('/api/web/resultados/muestras?estados=1')->json('muestras'), 'id'));
        // Validada: el pH de la 3 también está por introducir
        $this->assertSame(1, $this->web()->getJson('/api/web/resultados/filtros?estados=5')->json('pendientes'));
        $this->assertSame(4, $this->web()->getJson('/api/web/resultados/filtros?estados=1,2,5')->json('pendientes'));
        $this->web()->getJson('/api/web/resultados/filtros?estados=8')->assertStatus(422);
        // Las muestras elegidas salen en cualquier estado
        $this->assertCount(1, $this->web()->getJson('/api/web/resultados/hoja?estados=1&lote='.$this->idOperacion(3))->json('filas'));

        // El perfil limita lo que se puede elegir: Recibida a Preparada; sin elegir, las preparadas
        $db->table('ACCPER')->insert(['DEL3COD' => '', 'PER1COD' => 5, 'PERNESD' => 1, 'PERNESH' => 2]);
        $filtros = $this->web()->getJson('/api/web/resultados/filtros')->json();
        $this->assertSame([[1, 2], [2], [2], 1], [$filtros['estados_permitidos'], $filtros['estados_predeterminados'], $filtros['estados_elegidos'], $filtros['pendientes']]);
        // Elegidos fuera del perfil (otra cuenta en el mismo dispositivo): los de sin elegir
        $this->assertSame([2], $this->web()->getJson('/api/web/resultados/filtros?estados=5')->json('estados_elegidos'));
        $this->assertSame([1], $this->web()->getJson('/api/web/resultados/filtros?estados=1,5')->json('estados_elegidos'));
        // Un perfil que no llega a Preparada: sin elegir, todos los suyos
        $db->table('ACCPER')->update(['PERNESH' => 1]);
        $this->assertSame([1], $this->web()->getJson('/api/web/resultados/filtros')->json('estados_elegidos'));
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

        // Las secciones sin departamento no son de quien tiene departamentos (FichaResultados)...
        $db->table('LABSEC')->insert(['DEL3COD' => '', 'SEC1COD' => 3, 'SECCDES' => 'General', 'DEP2DEL' => '', 'DEP2COD' => 0, 'SECNICO' => 0]);
        $db->table('LABRES')->where('TEC3COD', 'FE')->update(['SEC2COD' => 3]);
        $filas = $this->web()->getJson('/api/web/resultados/hoja?todas=1')->json('filas');
        $this->assertSame(['Olor'], array_column(array_column($filas, 'parametro'), 'nombre'));
        // ...sino de quien no tiene ninguno, que solo ve esas
        $db->table('GRHEYC')->delete();
        $filas = $this->web()->getJson('/api/web/resultados/hoja?todas=1')->json('filas');
        $this->assertSame(['Hierro'], array_column(array_column($filas, 'parametro'), 'nombre'));
    }

    public function test_con_clientes_asociados_solo_ve_y_graba_las_de_sus_clientes(): void
    {
        $motor = $this->motor();
        $db = DB::connection('dynamic');
        $guardar = fn (int $op) => $this->web()->postJson('/api/web/resultados/guardar', ['operaciones' => [[
            'id' => $this->idOperacion($op), 'tecnicas' => [['tecnica' => $this->idTecnica('PH'), 'valores' => ['A' => '7,2'], 'originales' => ['A' => '']]],
        ]]]);

        // Sin clientes asociados ve todos
        $this->entrarTecnico()->assertOk();
        $this->assertSame(['Muestra 1', 'Muestra 2', 'Muestra 2'],
            array_column(array_column($this->web()->getJson('/api/web/resultados/hoja')->json('filas'), 'operacion'), 'descripcion'));

        // Asociado solo a C00002 (Resultados.frm, SES_ClienteAsociado): las de C00001 no se ven ni se graban
        $db->table('GRHCLI')->insert(['EMP3DEL' => '', 'EMP3COD' => 7, 'CLI3DEL' => '', 'CLI3COD' => 'C00002']);
        $this->assertSame(['Muestra 2', 'Muestra 2'],
            array_column(array_column($this->web()->getJson('/api/web/resultados/hoja')->json('filas'), 'operacion'), 'descripcion'));
        $this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(1))->assertOk()->assertJsonCount(0, 'filas');
        $guardar(1)->assertOk()->assertJsonPath('operaciones.0.error', 'Muestra no encontrada');
        $this->web()->postJson('/api/web/resultados/calcular', ['operaciones' => [[
            'id' => $this->idOperacion(1), 'tecnicas' => [['tecnica' => $this->idTecnica('PH'), 'valores' => ['A' => '7,2']]],
        ]]])->assertOk()->assertJsonPath('operaciones.0.error', 'Muestra no encontrada');
        $this->assertSame([], $motor->peticiones);
        $guardar(2)->assertOk()->assertJsonPath('operaciones.0.guardada', true);

        // Las operaciones sin cliente sí se ven, como en el escritorio
        $db->table('LABOPE')->where('OPE1COD', 1)->update(['CLI2COD' => '']);
        $this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(1))->assertOk()->assertJsonCount(2, 'filas');
    }

    public function test_las_firmas_de_un_departamento_tambien_bloquean(): void
    {
        $motor = $this->motor();
        $db = DB::connection('dynamic');
        // Informe pendiente de la operación 2 con la firma de Fisicoquímica (departamento 3) aplicada
        $db->table('LABINF')->insert(['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 1, 'INFCVAL' => 'P', 'INFBSUS' => 'F']);
        $db->table('LABIYO')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 2, 'INF3DEL' => '', 'INF3SER' => '', 'INF3COD' => 1, 'IYOBHIS' => 'F']);
        $db->table('LABFIR')->insert(['INF3DEL' => '', 'INF3SER' => '', 'INF3COD' => 1, 'FIRBVAL' => 'T', 'DEP3DEL' => '', 'DEP3COD' => 3,
            'FIRDFEC' => '2026-12-18 10:00:00']);
        $hoja = fn () => $this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(2))->json('filas');
        $guardar = fn () => $this->web()->postJson('/api/web/resultados/guardar', ['operaciones' => [[
            'id' => $this->idOperacion(2), 'tecnicas' => [['tecnica' => $this->idTecnica('OL'), 'valores' => ['A' => 'Normal'], 'originales' => ['A' => '']]],
        ]]]);

        // Con acceso a todas: cualquier firma aplicada bloquea
        $this->entrarTecnico()->assertOk();
        $this->assertSame([false, 'La muestra está en un informe firmado y sus resultados no pueden modificarse'],
            [$hoja()[0]['editable'], $hoja()[0]['bloqueo']]);
        $guardar()->assertOk()->assertJsonPath('operaciones.0.error', 'La muestra está en un informe firmado y sus resultados no pueden modificarse');
        $this->assertSame([], $motor->peticiones);

        // Por departamento (Microbiología, el 4): la firma de otro departamento no bloquea, y el motor lo sabe
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_RES')->update(['PYFNACC' => 3 | (4 << 4)]);
        $db->table('GRHCAR')->insert(['DEL3COD' => '', 'CAR1COD' => 1, 'DEP2DEL' => '', 'DEP2COD' => 4]);
        $db->table('GRHEYC')->insert(['EMP3DEL' => '', 'EMP3COD' => 7, 'CAR3DEL' => '', 'CAR3COD' => 1]);
        $this->assertSame([true, null], [$hoja()[0]['editable'], $hoja()[0]['bloqueo']]);
        $guardar()->assertOk()->assertJsonPath('operaciones.0.guardada', true);
        $this->assertSame([[['', 4]]], $motor->firmas);

        // La de su departamento sí
        $db->table('LABFIR')->update(['DEP3COD' => 4]);
        $this->assertFalse($hoja()[0]['editable']);
    }

    public function test_analista_sin_autorizacion_vigente_bloquea_el_parametro(): void
    {
        $this->motor();
        $db = DB::connection('dynamic');
        Schema::connection('dynamic')->create('LABCON', function (Blueprint $t) {
            $t->integer('CON1COD')->nullable();
            $t->string('CONCAUT')->nullable();
        });
        Schema::connection('dynamic')->create('LABTEC', function (Blueprint $t) {
            $t->string('DEL3COD')->nullable();
            $t->string('TEC1COD')->nullable();
            $t->dateTime('TECDACR')->nullable();
        });
        Schema::connection('dynamic')->create('GRHAUT', function (Blueprint $t) {
            $t->string('EMP3DEL')->nullable();
            $t->integer('EMP3COD')->nullable();
            $t->string('TEC3DEL')->nullable();
            $t->string('TEC3COD')->nullable();
            $t->string('AUTCEST')->nullable();
            $t->dateTime('AUTDCAD')->nullable();
        });
        // Las autorizaciones son de Veolab 3
        Schema::connection('dynamic')->table('ACCPAR', fn (Blueprint $t) => $t->string('PARCVBD')->nullable());
        $db->table('ACCPAR')->update(['PARCVBD' => '3.0']);
        VeolabVersion::forget();
        VeolabAuthorizations::forget();
        // Si hay tablas de autorizaciones se recuerda por base de datos (la de otros tests no tenía)
        (new \ReflectionProperty(VeolabAuthorizations::class, 'available'))->setValue(null, []);
        $db->table('LABCON')->insert(['CON1COD' => 1, 'CONCAUT' => 'B']);
        $db->table('LABTEC')->insert(['DEL3COD' => '', 'TEC1COD' => 'PH', 'TECDACR' => '2020-01-01 00:00:00']);
        // Marta (7) tenía autorización para el pH, caducada antes del inicio del análisis
        $db->table('GRHAUT')->insert(['EMP3DEL' => '', 'EMP3COD' => 7, 'TEC3DEL' => '', 'TEC3COD' => 'PH', 'AUTCEST' => 'A', 'AUTDCAD' => '2026-12-01 00:00:00']);
        $db->table('LABOPE')->update(['OPEDINI' => '2026-12-10 00:00:00']);

        $this->entrarTecnico()->assertOk();
        $filas = collect($this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(1))->json('filas'))->keyBy('parametro.nombre');
        $this->assertSame([false, null, 'El analista no tiene autorización vigente para este parámetro en la fecha del análisis'],
            [$filas['pH']['editable'], $filas['pH']['bloqueo'], $filas['pH']['bloqueo_parametro']]);
        // Hierro no es acreditado y lo analiza Luis: se puede editar
        $this->assertSame([true, null], [$filas['Hierro']['editable'], $filas['Hierro']['bloqueo_parametro']]);

        // Con «Avisar», no bloquea (el motor avisa al grabar)
        $db->table('LABCON')->update(['CONCAUT' => 'A']);
        $this->assertTrue($this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(1))->json('filas.0.editable'));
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
        ]]])->assertOk()->assertJsonPath('operaciones.0.error', 'Hay un parámetro que no está en la muestra o que no puedes ver');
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
        $this->assertSame([false, 'La muestra está en un informe validado y sus resultados no pueden modificarse'], [$fila['editable'], $fila['bloqueo']]);
        $guardar(1)->assertOk()->assertJsonPath('operaciones.0.error', 'La muestra está en un informe validado y sus resultados no pueden modificarse');
        $this->assertCount(2, $motor->peticiones);
    }

    public function test_lectura_de_una_etiqueta_o_un_numero(): void
    {
        $this->entrarTecnico()->assertOk();
        $this->web()->getJson('/api/web/resultados/lectura?codigo=2')->assertOk()->assertJsonPath('operacion', $this->idOperacion(2));
        $this->web()->getJson('/api/web/resultados/lectura?codigo=99')->assertNotFound();
        $this->web()->getJson('/api/web/resultados/lectura?codigo=hola')->assertNotFound();
        $this->assertArrayNotHasKey('inicio', $this->web()->getJson('/api/web/resultados/lectura?codigo=1')->json());
    }

    public function test_al_leer_la_etiqueta_se_propone_la_fecha_de_inicio(): void
    {
        $db = DB::connection('dynamic');
        Schema::connection('dynamic')->create('LABCON', function (Blueprint $t) {
            $t->integer('CON1COD')->nullable();
            $t->string('CONBFIB')->nullable();
        });
        $db->table('LABCON')->insert(['CON1COD' => 1, 'CONBFIB' => 'T']);
        $db->table('LABRES')->where('OPE3COD', 1)->where('TEC3COD', 'FE')->update(['RESTINI' => '2026-12-18 08:00:00']);

        $this->entrarTecnico()->assertOk();
        $leida = $this->web()->getJson('/api/web/resultados/lectura?codigo=1')->assertOk()->json();
        // Solo el pH, que no tiene inicio; la hora, la del servidor
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $leida['inicio']);
        $this->assertSame([['id' => VeolabWebInformes::id(['', '', 1, '', 'PH']), 'operacion' => $this->idOperacion(1), 'tecnica' => $this->idTecnica('PH')]],
            $leida['filas']);

        // Sin escritura, nada
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_RES')->update(['PYFNACC' => 1 | 4]);
        $this->assertArrayNotHasKey('inicio', $this->web()->getJson('/api/web/resultados/lectura?codigo=1')->json());
    }

    public function test_casilla_marcada_por_defecto(): void
    {
        $db = DB::connection('dynamic');
        if (! Schema::connection('dynamic')->hasTable('IDICAD')) {
            Schema::connection('dynamic')->create('IDICAD', function (Blueprint $t) {
                $t->integer('IDI3COD')->nullable();
                $t->string('CAD1COD')->nullable();
                $t->string('CADCDES')->nullable();
            });
        }
        $db->table('LABRES')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 1, 'TEC3DEL' => '', 'TEC3COD' => 'CL', 'RESCNOM' => 'Cloro',
            'RESNORD' => 3, 'EMP2DEL' => '', 'EMP2COD' => 7, 'SEC2DEL' => '', 'SEC2COD' => 1]);
        $db->table('LABCOT')->insert([['TEC3DEL' => '', 'TEC3COD' => 'CL', 'COT1COD' => 1, 'COTCTIP' => 'C', 'COTCPRE' => 'Sí'],
            ['TEC3DEL' => '', 'TEC3COD' => 'CL', 'COT1COD' => 2, 'COTCTIP' => 'C', 'COTCPRE' => 'No']]);
        foreach ([1, 2] as $col) {
            $db->table('LABCOR')->insert(['OPE3DEL' => '', 'OPE3SER' => '', 'OPE3COD' => 1, 'TEC3DEL' => '', 'TEC3COD' => 'CL', 'COR1COD' => $col,
                'CORCVAL' => 'No', 'CORBACT' => 'T', 'CORBEDI' => 'T', 'CORBRES' => 'T', 'MAR2DEL' => '', 'MAR2COD' => 0]);
        }

        $this->entrarTecnico()->assertOk();
        $filas = collect($this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(1))->json('filas'))->keyBy('parametro.nombre');
        $this->assertSame(['T', null], array_column($filas['Cloro']['celdas'], 'predeterminado'));
    }

    public function test_opciones_del_detalle_de_la_fila(): void
    {
        $this->entrarTecnico()->assertOk();
        $opciones = $this->web()->getJson('/api/web/resultados/opciones')->assertOk()->json();

        // Marcas sin dar de baja, con su valor de sustitución; analistas en activo
        $this->assertSame([['Fuera de rango', null], ['No detectado', 'N.D.']],
            array_map(fn ($m) => [$m['nombre'], $m['sustituye']], $opciones['marcas']));
        $this->assertSame(VeolabWebInformes::id(['', 2]), $opciones['marcas'][1]['id']);
        $this->assertSame(['Luis', 'Marta'], array_column($opciones['analistas'], 'nombre'));
        $this->assertSame(VeolabWebInformes::id(['', 8]), $opciones['analistas'][0]['id']);
        // Sin ACC_AUD no hay historial
        $this->assertFalse($opciones['historial']);
        $this->web()->getJson('/api/web/resultados/historial?fila='.VeolabWebInformes::id(['', '', 1, '', 'PH']))->assertNotFound();
    }

    public function test_el_detalle_llega_al_motor(): void
    {
        $motor = $this->motor();
        $this->entrarTecnico()->assertOk();
        $calcular = fn (array $tecnica) => $this->web()->postJson('/api/web/resultados/calcular', ['operaciones' => [[
            'id' => $this->idOperacion(1), 'tecnicas' => [['tecnica' => $this->idTecnica('PH'), 'valores' => []] + $tecnica],
        ]]])->assertOk()->json('operaciones.0');

        $calcular(['marcas' => ['A' => VeolabWebInformes::id(['', 2]), 'B' => null], 'inicio' => '2026-12-16T09:30', 'fin' => '2026-12-16T11:00',
            'analista' => VeolabWebInformes::id(['', 8]), 'observaciones' => ' Repetida ']);
        $this->assertSame(['tecnica_delegacion' => '', 'tecnica_codigo' => 'PH', 'valores' => [],
            'marcas' => ['A' => ['delegacion' => '', 'codigo' => 2], 'B' => null],
            'fecha_inicio' => '2026-12-16 09:30:00', 'fecha_fin' => '2026-12-16 11:00:00',
            'analista_delegacion' => '', 'analista_codigo' => 8, 'observaciones' => 'Repetida'], $motor->peticiones[0][1]['tecnicas'][0]);

        // Vaciar: fechas y analista a null; lo que no viene no se toca
        $calcular(['fin' => null, 'analista' => null]);
        $this->assertSame(['tecnica_delegacion' => '', 'tecnica_codigo' => 'PH', 'valores' => [], 'fecha_fin' => null,
            'analista_delegacion' => '', 'analista_codigo' => 0], $motor->peticiones[1][1]['tecnicas'][0]);

        // Fin antes que el inicio: no llega al motor
        $this->assertSame('La fecha de fin no puede ser anterior a la de inicio',
            $calcular(['inicio' => '2026-12-16T12:00', 'fin' => '2026-12-16T11:00'])['error']);
        $this->assertCount(2, $motor->peticiones);
    }

    public function test_fechas_y_dictamen_de_la_muestra(): void
    {
        $db = DB::connection('dynamic');
        $db->table('LABDIC')->insert([['DEL3COD' => '', 'DIC1COD' => 1, 'DICCDES' => 'Apta', 'DICBBAJ' => 'F'],
            ['DEL3COD' => '', 'DIC1COD' => 2, 'DICCDES' => 'No apta', 'DICBBAJ' => null],
            ['DEL3COD' => '', 'DIC1COD' => 3, 'DICCDES' => 'Antiguo', 'DICBBAJ' => 'T']]);
        $db->table('LABOPE')->where('OPE1COD', 1)->update(['OPEDINI' => '2026-12-16 09:30:00', 'OPEDFIN' => '2026-12-16 11:00:00', 'DIC2DEL' => '', 'DIC2COD' => 2]);
        // El motor devuelve las fechas y el dictamen como quedan
        $motor = $this->motor(fn () => ['estado' => 4, 'avisos' => [], 'fecha_inicio' => '2026-12-16 09:30:00', 'fecha_fin' => '2026-12-17 10:00:00',
            'dictamen_delegacion' => '', 'dictamen_codigo' => 1, 'rejilla' => ['tecnicas' => [], 'celdas' => [], 'cambios' => []]]);
        $this->entrarTecnico()->assertOk();

        // En la hoja, con cada fila
        $op = $this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(1))->json('filas.0.operacion');
        $this->assertSame(['2026-12-16T09:30:00', '2026-12-16T11:00:00', ['id' => VeolabWebInformes::id(['', 2]), 'nombre' => 'No apta']],
            [$op['inicio'], $op['fin'], $op['dictamen']]);
        $this->assertNull($this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(2))->json('filas.0.operacion.dictamen'));
        // Los dictámenes que se pueden elegir: sin los de baja
        $this->assertSame(['Apta', 'No apta'], array_column($this->web()->getJson('/api/web/resultados/opciones')->json('dictamenes'), 'nombre'));

        // Solo la muestra, sin técnicas: llega al motor y vuelve como queda
        $guardar = fn (array $muestra) => $this->web()->postJson('/api/web/resultados/guardar', ['operaciones' => [[
            'id' => $this->idOperacion(1), 'tecnicas' => [], 'muestra' => $muestra]]])->assertOk()->json('operaciones.0');
        $hecho = $guardar(['fin' => '2026-12-17T10:00', 'dictamen' => VeolabWebInformes::id(['', 1])]);
        $this->assertTrue($hecho['guardada']);
        $this->assertSame(['tecnicas' => [], 'usuario_delegacion' => '', 'usuario_codigo' => 'tecnico1', 'fecha_fin' => '2026-12-17 10:00:00',
            'dictamen_delegacion' => '', 'dictamen_codigo' => 1], $motor->peticiones[0][1]);
        $this->assertSame(['inicio' => '2026-12-16T09:30:00', 'fin' => '2026-12-17T10:00:00', 'dictamen' => ['id' => VeolabWebInformes::id(['', 1]), 'nombre' => 'Apta']],
            $hecho['muestra']);

        // Quitar el dictamen y vaciar el inicio
        $guardar(['inicio' => null, 'dictamen' => null]);
        $this->assertSame(['fecha_inicio' => null, 'dictamen_delegacion' => '', 'dictamen_codigo' => 0],
            array_intersect_key($motor->peticiones[1][1], array_flip(['fecha_inicio', 'dictamen_delegacion', 'dictamen_codigo'])));

        // Errores que no llegan al motor
        $this->assertSame('La fecha de fin no puede ser anterior a la de inicio', $guardar(['inicio' => '2026-12-17T10:00', 'fin' => '2026-12-16T10:00'])['error']);
        $this->assertSame('El dictamen no existe', $guardar(['dictamen' => 'nada'])['error']);
        $this->assertSame('No hay nada que cambiar', $guardar([])['error']);
        $this->assertCount(2, $motor->peticiones);
    }

    public function test_normativa_orden_urgentes_desvio_y_equipos(): void
    {
        $db = DB::connection('dynamic');
        $db->table('LABRES')->where('OPE3COD', 1)->where('TEC3COD', 'PH')->update(['RESCNOR' => '6,5 - 9,5', 'RESNTIE' => 2,
            'RESTINI' => '2026-12-14 09:00:00', 'RESTFIN' => '2026-12-21 10:00:00']);
        $db->table('LABSEC')->where('SEC1COD', 2)->update(['SECNORD' => 1]);
        $db->table('LABSEC')->where('SEC1COD', 1)->update(['SECNORD' => 2]);
        $db->table('LABOPE')->where('OPE1COD', 2)->update(['OPEBURG' => 'T', 'OPETREP' => '2026-12-16 09:00:00']);
        Schema::connection('dynamic')->create('ALMMOV', function (Blueprint $t) {
            foreach (['OPE2DEL', 'OPE2SER', 'TEC2DEL', 'TEC2COD', 'PRD2DEL', 'PRD2COD', 'SEL2COD', 'MOVCTIP'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('OPE2COD')->nullable();
        });
        Schema::connection('dynamic')->create('ALMPRD', function (Blueprint $t) {
            foreach (['DEL3COD', 'PRD1COD', 'PRDCDES', 'PRDBEQU'] as $c) {
                $t->string($c)->nullable();
            }
        });
        $db->table('ALMPRD')->insert([['DEL3COD' => '', 'PRD1COD' => 'PH1', 'PRDCDES' => 'pH-metro', 'PRDBEQU' => 'T'],
            ['DEL3COD' => '', 'PRD1COD' => 'TAMP', 'PRDCDES' => 'Tampón', 'PRDBEQU' => 'F']]);
        $uso = fn (string $prd, string $serie, string $tipo = 'U') => ['OPE2DEL' => '', 'OPE2SER' => '', 'OPE2COD' => 1, 'TEC2DEL' => '', 'TEC2COD' => 'PH',
            'PRD2DEL' => '', 'PRD2COD' => $prd, 'SEL2COD' => $serie, 'MOVCTIP' => $tipo];
        $db->table('ALMMOV')->insert([$uso('PH1', 'S-7'), $uso('TAMP', 'L1'), $uso('PH1', 'S-8', 'C')]);
        $this->entrarTecnico()->assertOk();

        // Sin lote, las urgentes primero; con sus urgentes en la lista de trabajo
        $filas = $this->web()->getJson('/api/web/resultados/hoja?parametro='.$this->idTecnica('PH'))->assertOk()->json('filas');
        $this->assertSame([['Muestra 2', true], ['Muestra 1', false]],
            array_map(fn ($f) => [$f['operacion']['descripcion'], $f['operacion']['urgente']], $filas));
        $filtros = $this->web()->getJson('/api/web/resultados/filtros')->json();
        $this->assertSame([2, ['Hierro' => 0, 'Olor' => 1, 'pH' => 1]], [$filtros['urgentes'], array_column($filtros['parametros'], 'urgentes', 'nombre')]);
        $this->assertSame([[$this->idOperacion(2), true], [$this->idOperacion(1), false]],
            array_map(fn ($m) => [$m['id'], $m['urgente']], $this->web()->getJson('/api/web/resultados/muestras')->json('muestras')));

        // Normativa, orden, desvío (5 días laborables del lunes 14 al lunes 21, menos 2 de la técnica) y equipos usados
        $ph = $filas[1];
        $this->assertSame(['6,5 - 9,5', 1, 2, 3, ['pH-metro (S-7)']],
            [$ph['normativa'], $ph['orden'], $ph['seccion_orden'], $ph['desvio'], $ph['equipos']]);
        $this->assertSame([null, null, []], [$filas[0]['normativa'], $filas[0]['desvio'], $filas[0]['equipos']]);
    }

    public function test_desvio_en_dias_laborables(): void
    {
        $desvio = fn (?string $ini, ?string $fin, int $tiempo, array $festivos = []) => \App\Support\VeolabWebResultados::desvio($ini, $fin, $tiempo, $festivos);
        // Del viernes 18 al lunes 21: un día laborable (el fin de semana no cuenta)
        $this->assertNull($desvio('2026-12-18T09:00:00', '2026-12-21T09:00:00', 1));
        $this->assertSame(1, $desvio('2026-12-18T09:00:00', '2026-12-21T09:00:00', 0));
        // Con un festivo en medio, uno menos
        $this->assertSame(3, $desvio('2026-12-14T09:00:00', '2026-12-21T09:00:00', 1, ['2026-12-16' => true]));
        $this->assertNull($desvio(null, null, 0));
    }

    public function test_numeros_como_los_acepta_la_ficha_de_resultados(): void
    {
        config(['veolab.decimal_separator' => ',']);
        $casos = ['7,2' => '7,2', '7.2' => '7,2', ',5' => '0,5', '-.5' => '-0,5', '5,' => '5', ' 12 ' => '12', '1E+05' => '1E+05',
            '1,5e-3' => '1,5E-3', '2E5' => '2E5', 'abc' => null, ',' => null, '' => null, '1.000,5' => null, '<5' => null, 'E5' => null];
        foreach ($casos as $texto => $esperado) {
            $this->assertSame($esperado, VeolabResults::numberText((string) $texto), "«{$texto}»");
        }
    }

    public function test_historial_de_una_fila_con_acc_aud(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCPYF')->insert(['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'ACC_AUD', 'PYFNACC' => 1]);
        $db->table('ACCUSU')->insert(['DEL3COD' => '', 'USU1COD' => 'jefa', 'USUCNOM' => 'Jefa de laboratorio', 'USUNTIP' => 0]);
        $db->table('ACCSES')->insert([['DEL3COD' => '', 'SES1COD' => 1, 'USU2COD' => 'jefa', 'SESCOBS' => null],
            ['DEL3COD' => '', 'SES1COD' => 2, 'USU2COD' => null, 'SESCOBS' => 'API REST v2 (token -) - Veolab Web: Tecnico1']]);
        $fila = \App\Support\VeolabCodes::format('LABOPE', '1', '', '').' '.\App\Support\VeolabCodes::format('LABTEC', 'PH', '');
        $otra = \App\Support\VeolabCodes::format('LABOPE', '2', '', '').' '.\App\Support\VeolabCodes::format('LABTEC', 'PH', '');
        $aud = fn (string $filaAud, string $campo, ?string $nuevo, ?string $viejo, int $ses, string $cuando) => ['AUDTFEC' => $cuando, 'AUDCTIP' => 'C',
            'AUDCTAB' => 'LABRES', 'AUDCFIL' => $filaAud, 'AUDCCAM' => $campo, 'AUDCVAM' => $nuevo, 'AUDCVAA' => $viejo, 'SES2COD' => $ses, 'DEL2COD' => ''];
        $db->table('ACCAUD')->insert([
            $aud($fila.' 1', 'Valor', '7,1', null, 1, '2026-12-15 10:00:00'),
            $aud($fila, 'LABRESEMP2COD', ' 8', ' 7', 1, '2026-12-15 10:00:01'),
            $aud($otra.' 1', 'Valor', '9', null, 1, '2026-12-15 10:00:02'),
            $aud($fila.' 1', 'Valor', '7,2', '7,1', 2, '2026-12-16 08:00:00'),
        ]);

        $this->entrarTecnico()->assertOk();
        $this->assertTrue($this->web()->getJson('/api/web/resultados/opciones')->json('historial'));
        $cambios = $this->web()->getJson('/api/web/resultados/historial?fila='.VeolabWebInformes::id(['', '', 1, '', 'PH']))->assertOk()->json('cambios');

        // Solo los de la fila, el más reciente primero, con quién lo hizo
        $this->assertSame([
            ['2026-12-16T08:00:00', 'Tecnico1', 'resultado', 'A', 'Valor', '7,2', '7,1'],
            ['2026-12-15T10:00:01', 'Jefa de laboratorio', 'analista', null, null, 'Luis', 'Marta'],
            ['2026-12-15T10:00:00', 'Jefa de laboratorio', 'resultado', 'A', 'Valor', '7,1', null],
        ], array_map(fn ($c) => [$c['fecha'], $c['quien'], $c['campo'], $c['letra'], $c['titulo'], $c['valor'], $c['anterior']], $cambios));
    }

    public function test_con_delegacion_solo_escribe_en_las_de_su_delegacion(): void
    {
        $motor = $this->motor();
        $db = DB::connection('dynamic');
        $db->table('ACCUSU')->where('USU1COD', 'tecnico1')->update(['DEL3COD' => 'DA']);
        \App\Models\WebUsuario::where('usuario_codigo', 'tecnico1')->update(['usuario_delegacion' => 'DA']);
        $this->entrarTecnico()->assertOk();

        // Ve las comunes, pero como en FichaResultados solo puede cambiar las de su delegación
        $fila = $this->web()->getJson('/api/web/resultados/hoja?operacion='.$this->idOperacion(1))->assertOk()->json('filas.0');
        $this->assertSame([false, 'La muestra no es de tu delegación: sus resultados solo se pueden consultar'], [$fila['editable'], $fila['bloqueo']]);
        $this->web()->postJson('/api/web/resultados/guardar', ['operaciones' => [[
            'id' => $this->idOperacion(1), 'tecnicas' => [['tecnica' => $this->idTecnica('PH'), 'valores' => ['A' => '7,2']]],
        ]]])->assertOk()->assertJsonPath('operaciones.0.error', 'La muestra no es de tu delegación: sus resultados solo se pueden consultar');
        $this->assertSame([], $motor->peticiones);
    }
}
