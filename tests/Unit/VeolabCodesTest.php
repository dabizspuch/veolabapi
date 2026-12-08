<?php

namespace Tests\Unit;

use App\Support\VeolabCodes;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Contador de claves técnicas (ACCCLT), sobre todo al estrenar una serie. */
class VeolabCodesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.dynamic' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('dynamic');
        // Como en Veolab: clave primaria por delegación, tabla y serie
        Schema::connection('dynamic')->create('ACCCLT', function (Blueprint $t) {
            $t->string('DEL3COD');
            $t->string('CLTCTAB');
            $t->string('CLTCSER');
            $t->integer('CLTNVAL')->nullable();
            $t->primary(['DEL3COD', 'CLTCTAB', 'CLTCSER']);
        });
    }

    public function test_una_serie_nueva_empieza_en_uno_y_sigue(): void
    {
        $this->assertSame(1, VeolabCodes::next('LABSOL', 'W', ''));
        $this->assertSame(2, VeolabCodes::next('LABSOL', 'W', ''));
        $this->assertSame(101, VeolabCodes::next('LABOPE', '', '', 100));
        $this->assertSame(201, VeolabCodes::next('LABOPE', '', '', 100));
        $this->assertSame(5, VeolabCodes::reserve('LABSOM', '', '', 5));
        $this->assertSame(8, VeolabCodes::reserve('LABSOM', '', '', 3));
    }

    public function test_si_otro_proceso_estrena_la_serie_a_la_vez_no_se_repite_el_codigo(): void
    {
        // El otro proceso inserta la fila justo después de que esta lectura no la encuentre
        $this->otroProcesoCrea('LABSOL', 'W', 1);
        $this->assertSame(2, VeolabCodes::next('LABSOL', 'W', ''));

        $this->otroProcesoCrea('LABSOM', '', 4);
        $this->assertSame(7, VeolabCodes::reserve('LABSOM', '', '', 3));

        $this->assertSame(2, DB::connection('dynamic')->table('ACCCLT')->count());
    }

    private function otroProcesoCrea(string $tabla, string $serie, int $valor): void
    {
        $hecho = false;
        DB::connection('dynamic')->listen(function (QueryExecuted $q) use (&$hecho, $tabla, $serie, $valor) {
            if (! $hecho && str_starts_with(strtolower($q->sql), 'select') && str_contains($q->sql, 'ACCCLT')
                && in_array($tabla, $q->bindings, true)) {
                $hecho = true;
                $q->connection->table('ACCCLT')->insert(['DEL3COD' => '', 'CLTCTAB' => $tabla, 'CLTCSER' => $serie, 'CLTNVAL' => $valor]);
            }
        });
    }
}
