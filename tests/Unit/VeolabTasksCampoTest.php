<?php

namespace Tests\Unit;

use App\Support\VeolabTasks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tareas pendientes del muestreo de campo (Veolab 3.1): muestras no tomadas
 * (MN) y muestras de campo sin recibir (MR), con las reglas de Tareas.bas.
 * Hoy es el 9-dic-2026.
 */
class VeolabTasksCampoTest extends TestCase
{
    private const HOY = '2026-12-09';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.dynamic' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('dynamic');
        $s = Schema::connection('dynamic');
        $s->create('SINCLI', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->string('CLI1COD');
            $t->string('CLICNOM')->nullable();
        });
        $s->create('LABPLO', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->integer('PLO1COD');
            $t->string('CLI2DEL')->nullable();
            $t->string('CLI2COD')->nullable();
            $t->string('PLOCLUR')->nullable();
        });
        $s->create('LABFEP', function (Blueprint $t) {
            $t->string('PLO3DEL');
            $t->integer('PLO3COD');
            $t->integer('FEP1COD');
            $t->dateTime('FEPTINI')->nullable();
            $t->string('FEPBCOM')->nullable();
            $t->string('FEPCEST')->nullable();
            $t->string('FEPCMOT')->nullable();
            $t->dateTime('FEPTREA')->nullable();
        });
        $s->create('LABOPE', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->string('OPE1SER');
            $t->integer('OPE1COD');
            $t->string('CLI2DEL')->nullable();
            $t->string('CLI2COD')->nullable();
            $t->integer('OPENEST')->default(0);
            $t->string('OPEBANU')->nullable();
            $t->string('OPECUUI')->nullable();
            $t->dateTime('OPETREC')->nullable();
            $t->dateTime('OPEDREG')->nullable();
            $t->string('OPECREF')->nullable();
            $t->string('OPECLUR')->nullable();
        });
        DB::connection('dynamic')->table('SINCLI')->insert([
            ['DEL3COD' => '', 'CLI1COD' => 'C1', 'CLICNOM' => 'Hotel Sol'],
            ['DEL3COD' => 'NORTE', 'CLI1COD' => 'C2', 'CLICNOM' => 'Piscina Norte'],
        ]);
    }

    /** Calculador sin pasar por forUser (sin ACCUSU, licencia ni perfil), con la delegación del usuario y hoy fijo. */
    private function calculador(string $delegacion = ''): VeolabTasks
    {
        $clase = new \ReflectionClass(VeolabTasks::class);
        $calc = $clase->newInstanceWithoutConstructor();
        foreach (['userDel' => $delegacion, 'userCod' => 'tecnico', 'employee' => null, 'access' => [],
            'database' => ':memory:', 'today' => self::HOY] as $propiedad => $valor) {
            $clase->getProperty($propiedad)->setValue($calc, $valor);
        }

        return $calc;
    }

    /** Ejecuta la lectura privada y devuelve las tareas que ha añadido. */
    private function leer(VeolabTasks $calc, string $metodo): array
    {
        $clase = new \ReflectionClass(VeolabTasks::class);
        $clase->getMethod($metodo)->invoke($calc);

        return $clase->getProperty('tasks')->getValue($calc);
    }

    private function fecha(int $plan, int $fecha, ?string $inicio, array $mas = []): void
    {
        DB::connection('dynamic')->table('LABFEP')->insert(array_merge(
            ['PLO3DEL' => '', 'PLO3COD' => $plan, 'FEP1COD' => $fecha, 'FEPTINI' => $inicio], $mas));
    }

    private function operacion(int $codigo, array $datos): void
    {
        DB::connection('dynamic')->table('LABOPE')->insert(array_merge(
            ['DEL3COD' => '', 'OPE1SER' => '', 'OPE1COD' => $codigo, 'CLI2DEL' => '', 'CLI2COD' => 'C1', 'OPENEST' => 0], $datos));
    }

    public function test_tipos_nuevos_en_el_grupo_de_operaciones(): void
    {
        $this->assertSame('Muestras no tomadas', VeolabTasks::TYPES['MN']);
        $this->assertSame('Muestras de campo sin recibir', VeolabTasks::TYPES['MR']);
        $this->assertSame('O', VeolabTasks::groupOf('MN'));
        $this->assertSame('O', VeolabTasks::groupOf('MR'));
        // Al final, como en TAR_TIPOS: no mueven el orden de los demás
        $this->assertSame(['MN', 'MR', 'TM'], array_slice(array_keys(VeolabTasks::TYPES), -3));   // TM: tareas manuales (3.1)
    }

    public function test_muestras_no_tomadas_sin_volver_a_programar(): void
    {
        $db = DB::connection('dynamic');
        $db->table('LABPLO')->insert([
            ['DEL3COD' => '', 'PLO1COD' => 1, 'CLI2DEL' => '', 'CLI2COD' => 'C1', 'PLOCLUR' => 'Torre 1'],
            ['DEL3COD' => '', 'PLO1COD' => 2, 'CLI2DEL' => '', 'CLI2COD' => 'C1', 'PLOCLUR' => null],
            ['DEL3COD' => '', 'PLO1COD' => 3, 'CLI2DEL' => '', 'CLI2COD' => 'C1', 'PLOCLUR' => null],
            ['DEL3COD' => '', 'PLO1COD' => 4, 'CLI2DEL' => '', 'CLI2COD' => 'C1', 'PLOCLUR' => null],
            ['DEL3COD' => '', 'PLO1COD' => 5, 'CLI2DEL' => '', 'CLI2COD' => 'C1', 'PLOCLUR' => null],
            ['DEL3COD' => '', 'PLO1COD' => 6, 'CLI2DEL' => '', 'CLI2COD' => 'C1', 'PLOCLUR' => null],
        ]);
        $no = ['FEPCEST' => 'N'];
        // 1: no realizada hace 4 días; la fecha siguiente sigue pendiente (no cuenta como reprogramada) -> tarea
        $this->fecha(1, 1, '2026-12-05 00:00:00', $no + ['FEPCMOT' => 'Cerrado', 'FEPTREA' => '2026-12-05 10:30:00']);
        $this->fecha(1, 2, '2027-01-05 00:00:00');
        // 2: ya se tomó una muestra posterior de la planificación -> no
        $this->fecha(2, 1, '2026-11-20 00:00:00', $no + ['FEPTREA' => '2026-11-20 09:00:00']);
        $this->fecha(2, 2, '2026-12-01 00:00:00', ['FEPBCOM' => 'T']);
        // 3: el intento tiene más de 30 días -> no
        $this->fecha(3, 1, '2026-10-01 00:00:00', $no + ['FEPTREA' => '2026-10-01 09:00:00']);
        // 4: marcada generada (la marca N ya no vale) -> no
        $this->fecha(4, 1, '2026-12-02 00:00:00', $no + ['FEPBCOM' => 'T']);
        // 5: sin hora del intento: cuenta la fecha prevista -> tarea
        $this->fecha(5, 1, '2026-12-01 00:00:00', $no);
        // 6: reprogramada (sin la marca) -> no
        $this->fecha(6, 1, '2026-12-03 00:00:00', ['FEPCMOT' => 'Cerrado']);

        $tareas = $this->leer($this->calculador(), 'readNotTaken');

        $this->assertSame([[5, 1], [1, 1]], array_map(fn ($t) => [$t['codigo'], $t['serie']], $tareas));
        $primera = $tareas[1];
        $this->assertSame('MN', $primera['tipo']);
        $this->assertSame('LABFEP', $primera['tabla']);
        $this->assertSame('Hotel Sol - Torre 1 - Cerrado', $primera['descripcion']);
        $this->assertSame('2026-12-05', $primera['fecha']);
        $this->assertFalse($primera['vence']);
        $this->assertFalse($primera['vencida']);
        $this->assertSame(-4, $primera['dias']);
        $this->assertSame('cargo', $primera['asignada']);
        $this->assertSame('2026-12-01', $tareas[0]['fecha']);
    }

    public function test_muestras_de_campo_sin_recibir(): void
    {
        $uuid = ['OPECUUI' => '9b2f0c1e-0000-4000-8000-000000000001'];
        $this->operacion(10, $uuid + ['OPETREC' => '2026-12-07 09:00:00', 'OPECLUR' => 'Grifo cocina', 'OPECREF' => 'R-7']);
        $this->operacion(11, $uuid + ['OPETREC' => '2026-12-08 18:00:00']);              // tomada ayer: aún en plazo
        $this->operacion(12, $uuid + ['OPETREC' => '2026-12-01 09:00:00', 'OPENEST' => 1]);   // ya recibida
        $this->operacion(13, ['OPECUUI' => '', 'OPETREC' => '2026-12-01 09:00:00']);   // no es de la web
        $this->operacion(14, ['OPETREC' => '2026-12-01 09:00:00']);
        $this->operacion(15, $uuid + ['OPETREC' => '2026-12-01 09:00:00', 'OPEBANU' => 'T']);   // anulada
        $this->operacion(16, $uuid + ['OPEDREG' => '2026-12-01 12:00:00']);              // sin fecha de toma: la del registro

        $tareas = $this->leer($this->calculador(), 'readNotReceived');

        $this->assertSame([16, 10], array_column($tareas, 'codigo'));
        $t = $tareas[1];
        $this->assertSame('MR', $t['tipo']);
        $this->assertSame('LABOPE', $t['tabla']);
        $this->assertSame('Hotel Sol - Grifo cocina - R-7', $t['descripcion']);
        $this->assertSame('2026-12-08', $t['fecha']);     // vence al día siguiente de tomarla
        $this->assertTrue($t['vence']);
        $this->assertTrue($t['vencida']);
        $this->assertSame(-1, $t['dias']);
        $this->assertSame('cargo', $t['asignada']);
        $this->assertSame('2026-12-02', $tareas[0]['fecha']);
    }

    public function test_con_delegacion_solo_la_suya_y_las_comunes(): void
    {
        $uuid = ['OPECUUI' => '9b2f0c1e-0000-4000-8000-000000000002', 'OPETREC' => '2026-12-01 09:00:00'];
        $this->operacion(20, $uuid);
        $this->operacion(21, $uuid + ['DEL3COD' => 'NORTE', 'CLI2DEL' => 'NORTE', 'CLI2COD' => 'C2']);
        $this->operacion(22, $uuid + ['DEL3COD' => 'SUR']);

        $tareas = $this->leer($this->calculador('NORTE'), 'readNotReceived');

        $this->assertEqualsCanonicalizing([20, 21], array_column($tareas, 'codigo'));
    }
}
