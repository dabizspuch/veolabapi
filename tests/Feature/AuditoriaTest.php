<?php

namespace Tests\Feature;

use App\Http\Controllers\BaseController;
use App\Support\VeolabAudit;
use App\Support\VeolabFacturaPedido;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Registro de cambios (ACCAUD) según el nivel de auditoría: 2, registros; 3, campos. */
class AuditoriaTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararLaboratorioWeb();
    }

    protected function tearDown(): void
    {
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    /** Sucesos anotados desde la última llamada: tipo|campo|nuevo|anterior. */
    private function sucesos(): array
    {
        $filas = DB::connection('dynamic')->table('ACCAUD')->orderBy('AUD1COD')->get();
        DB::connection('dynamic')->table('ACCAUD')->delete();

        return $filas->map(fn ($a) => "{$a->AUDCTIP}|{$a->AUDCCAM}|{$a->AUDCVAM}|{$a->AUDCVAA}")->all();
    }

    private function controlador(): object
    {
        return new class extends BaseController
        {
            protected string $table = 'FACPRE';
            protected array $keys = ['codigo' => 'PRE1COD'];
            protected array $mapping = ['codigo' => 'PRE1COD', 'total' => 'PRENTOT', 'referencia' => 'PRECREF'];

            public function cambiar(array $antes, array $despues): void
            {
                $this->auditUpdated($antes, $despues, ['codigo' => 7]);
            }

            public function listas(array $data): void
            {
                $this->auditOnlyLists($data, ['codigo' => 7]);
            }
        };
    }

    public function test_un_numero_igual_con_otros_decimales_no_es_un_cambio(): void
    {
        $this->conAuditoria(3);
        $this->controlador()->cambiar(['PRENTOT' => '5.0000', 'PRECREF' => '05'], ['PRENTOT' => 5, 'PRECREF' => '5']);
        // El texto «05» sí es distinto de «5»
        $this->assertSame(['C|FACPREPRECREF|5|05'], $this->sucesos());
    }

    public function test_cambiar_solo_las_listas_se_anota_con_nivel_de_registro(): void
    {
        $this->conAuditoria(2);
        $this->controlador()->listas(['_lineas' => [[1]]]);
        $this->assertSame(['F|||'], $this->sucesos());
        // Con campos propios ya lo anota auditUpdated
        $this->controlador()->listas(['_lineas' => [[1]], 'referencia' => 'X']);
        $this->assertSame([], $this->sucesos());

        $this->conAuditoria(3);
        $this->controlador()->listas(['_lineas' => [[1]]]);
        $this->assertSame([], $this->sucesos());
    }

    public function test_los_valores_llegan_a_255_solo_con_las_dos_tablas_ampliadas(): void
    {
        $this->conAuditoria(3);
        $this->assertSame(50, VeolabAudit::valueLength());
        $esquema = Schema::connection('dynamic');
        $crear = fn (string $tabla, int $largo) => DB::connection('dynamic')->statement(
            "CREATE TABLE {$tabla} (AUD1COD integer primary key autoincrement, AUDTFEC datetime, AUDCTIP varchar(1), AUDCTAB varchar(6), "
            ."AUDCFIL varchar(50), AUDCCAM varchar(13), AUDCVAM varchar({$largo}), AUDCVAA varchar({$largo}), AUDCHAS varchar(64), DEL2COD varchar(5), SES2COD integer)");
        $esquema->drop('ACCAUD');
        $crear('ACCAUD', 255);
        $crear('ACAAUD', 50);
        VeolabAudit::reset();
        $this->assertSame(50, VeolabAudit::valueLength());

        $esquema->drop('ACAAUD');
        $crear('ACAAUD', 255);
        VeolabAudit::reset();
        VeolabAudit::record(VeolabAudit::MODIFICACION_CAMPO, 'FACPRE', '7', 'FACPREPRECREF', str_repeat('ñ', 300), 'a');
        $this->assertSame(['C|FACPREPRECREF|'.str_repeat('ñ', 255).'|a'], $this->sucesos());
    }

    public function test_el_cobro_de_la_tienda_se_anota_en_cualquier_nivel_con_cambios(): void
    {
        foreach ([1 => [], 2 => ['M|LABSOLSOLBPAG|Sí|No'], 3 => ['M|LABSOLSOLBPAG|Sí|No']] as $nivel => $esperado) {
            $this->conAuditoria($nivel);
            VeolabFacturaPedido::auditarPago('LABSOL', ['', 'W', 3], 'LABSOLSOLBPAG', true);
            $this->assertSame($esperado, $this->sucesos(), "nivel {$nivel}");
        }
    }
}
