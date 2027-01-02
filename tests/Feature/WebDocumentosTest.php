<?php

namespace Tests\Feature;

use App\Support\VeolabAudit;
use App\Support\VeolabDocumentControl;
use App\Support\VeolabDocuments;
use App\Support\VeolabLicense;
use App\Support\VeolabVersion;
use App\Support\VeolabWebDocumentos;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Documentos de Veolab Web (/api/web/documentos).
 *
 * Carpetas: 101 «Acreditación» (empleados y clientes) con 102 «Anexos técnicos» dentro, 103
 * «Procedimientos internos» (empleados) con 106 «Para todos» (todos) dentro, 104 «Tarifas» (perfil
 * 5), 105 «Otro perfil» (perfil 9), 107 la especial de clientes (el perfil no tiene FIC_CLI), 10 la
 * de informes sin modo (el perfil tiene LAB_INF), 108 de otra delegación (los usuarios no tienen
 * delegación) y 109 común sin modo (solo empleados).
 */
class WebDocumentosTest extends TestCase
{
    use LaboratorioWeb;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\nCertificado";

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararLaboratorioWeb();
        VeolabLicense::fijar(DB::connection('dynamic')->getDatabaseName(), VeolabLicense::EMPRESARIAL, 5);
        $this->olvidar();
        $this->crearTablasDocumentos();
        $this->entrar()->assertOk();
    }

    protected function tearDown(): void
    {
        $this->olvidar();
        VeolabLicense::fijar(null);
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function olvidar(): void
    {
        VeolabVersion::forget();
        VeolabDocumentControl::reset();
        VeolabDocuments::reset();
    }

    private function crearTablasDocumentos(): void
    {
        $tablas = [
            'ACCPER' => ['s' => ['DEL3COD'], 'i' => ['PER1COD', 'PERNESD', 'PERNESH']],
            'DOCDIR' => ['s' => ['DEL3COD', 'DIRCNOM', 'DIRCDES', 'DIRCTAB', 'DIRCCOM', 'DIR2DEL', 'DIRBCON'], 'i' => ['DIR1COD', 'DIR2COD']],
            'DOCDYP' => ['s' => ['DIR3DEL', 'PER3DEL'], 'i' => ['DIR3COD', 'PER3COD']],
            'DOCFAT' => [
                's' => ['DEL3COD', 'FATCNOM', 'FATCNOC', 'FATCTIP', 'FATCDES', 'FATBZIP', 'FATCCTL', 'FATCEST', 'DIR2DEL', 'FAT2DEL',
                    'CLI2COD', 'OPE2SER', 'INF2SER', 'FAC2SER', 'CON2SER', 'PRE2SER'],
                'i' => ['FAT1COD', 'FATNTAM', 'VER2COD', 'VER2APR', 'DIR2COD', 'FAT2COD', 'OPE2COD', 'INF2COD', 'FAC2COD', 'CON2COD', 'PRE2COD'],
                'd' => ['FATTCRE', 'FATTMOD'],
            ],
            'DOCVER' => ['s' => ['DEL3COD', 'VERCEDI', 'VERBZIP'], 'i' => ['FAT3COD', 'VER1COD', 'VERNTAM'], 'd' => ['VERTEMI', 'VERDEDI', 'VERDAPR']],
            'DOCBLO' => ['s' => ['DEL3COD', 'BLOLCON'], 'i' => ['BLO1COD', 'FAT3COD', 'VER3COD', 'BLONTAM']],
            'DOCLEC' => ['s' => ['DEL3COD'], 'i' => ['FAT3COD']],
            'LABOPE' => ['s' => ['DEL3COD', 'OPE1SER', 'CLI2DEL', 'CLI2COD', 'OPEBANU'], 'i' => ['OPE1COD', 'OPENEST']],
            'LABINF' => ['s' => ['DEL3COD', 'INF1SER', 'INFBVIS', 'INFBSUS'], 'i' => ['INF1COD']],
            'LABIYO' => ['s' => ['INF3DEL', 'INF3SER', 'OPE3DEL', 'OPE3SER', 'IYOBHIS'], 'i' => ['INF3COD', 'OPE3COD']],
            'FACFAC' => ['s' => ['DEL3COD', 'FAC1SER', 'CLI2DEL', 'CLI2COD', 'FACBBOR'], 'i' => ['FAC1COD']],
            'FACCON' => ['s' => ['DEL3COD', 'CON1SER', 'CLI2DEL', 'CLI2COD'], 'i' => ['CON1COD']],
            'FACPRE' => ['s' => ['DEL3COD', 'PRE1SER', 'CLI2DEL', 'CLI2COD', 'PRECEST', 'PREBARC'], 'i' => ['PRE1COD']],
            'SINCLI' => ['s' => ['DEL3COD', 'CLI1COD', 'CLICNOM', 'CLI2DEL', 'CLI2COD'], 'i' => []],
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
        $db->table('ACCMOD')->insert([['MOD1COD' => 'DOC', 'MODBACT' => 'T'], ['MOD1COD' => 'CAL', 'MODBACT' => 'T']]);
        $db->table('ACCPYF')->insert(['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'DOC_EXP', 'PYFNACC' => 1 | 4]);
        $db->table('SINCLI')->insert([
            ['DEL3COD' => '', 'CLI1COD' => 'C00001', 'CLICNOM' => 'Aguas del Norte', 'CLI2DEL' => null, 'CLI2COD' => ''],
            ['DEL3COD' => '', 'CLI1COD' => 'C00002', 'CLICNOM' => 'Bodegas Sur', 'CLI2DEL' => null, 'CLI2COD' => ''],
        ]);

        $carpeta = fn (int $cod, string $nombre, ?string $com, int $padre = 0, string $tab = 'ZZZDIR', string $del = '') => [
            'DEL3COD' => $del, 'DIR1COD' => $cod, 'DIRCNOM' => $nombre, 'DIRCDES' => '', 'DIRCTAB' => $tab, 'DIRCCOM' => $com,
            'DIR2DEL' => '', 'DIR2COD' => $padre, 'DIRBCON' => 'F',
        ];
        $db->table('DOCDIR')->insert([
            $carpeta(101, 'Acreditación', 'C'),
            $carpeta(102, 'Anexos técnicos', 'C', 101),
            $carpeta(103, 'Procedimientos internos', 'E'),
            $carpeta(104, 'Tarifas', 'P'),
            $carpeta(105, 'Otro perfil', 'P'),
            $carpeta(106, 'Para todos', 'U', 103),
            $carpeta(107, 'Clientes', 'C', 0, 'SINCLI'),
            $carpeta(10, 'Informes', null, 0, 'LABINF'),
            $carpeta(108, 'Delegación 2', 'C', 0, 'ZZZDIR', 'D2'),
            $carpeta(109, 'Sin compartir', null),
        ]);
        $db->table('ACCPER')->insert(['DEL3COD' => '', 'PER1COD' => 5]);
        $db->table('DOCDYP')->insert([
            ['DIR3DEL' => '', 'DIR3COD' => 104, 'PER3DEL' => '', 'PER3COD' => 5],
            ['DIR3DEL' => '', 'DIR3COD' => 105, 'PER3DEL' => '', 'PER3COD' => 9],
        ]);

        $doc = fn (int $cod, int $dir, string $nombre, string $tipo = 'pdf', array $mas = []) => $mas + [
            'DEL3COD' => '', 'FAT1COD' => $cod, 'FATCNOM' => $nombre, 'FATCTIP' => $tipo, 'FATCDES' => '', 'FATBZIP' => 'F',
            'FATNTAM' => 1000 + $cod, 'VER2COD' => 1, 'DIR2DEL' => '', 'DIR2COD' => $dir, 'FATTMOD' => '2026-10-14 09:00:00',
            'FATCCTL' => null, 'FATCEST' => null, 'VER2APR' => null, 'FAT2DEL' => null, 'FAT2COD' => null,
        ];
        foreach ([
            $doc(1, 101, 'Certificado ENAC', 'pdf', ['FATCDES' => 'Nº 1234/LE2345']),
            $doc(2, 101, 'Alcance', 'pdf', ['FATCCTL' => 'T', 'FATCEST' => 'V', 'VER2COD' => 3, 'VER2APR' => 2]),
            $doc(3, 101, 'Borrador sin aprobar', 'pdf', ['FATCCTL' => 'T', 'FATCEST' => 'B', 'VER2APR' => 0]),
            $doc(4, 101, 'Obsoleto', 'pdf', ['FATCCTL' => 'T', 'FATCEST' => 'O', 'VER2APR' => 1]),
            $doc(5, 101, 'Contrato de Bodegas', 'pdf', ['CLI2COD' => 'C00002']),
            $doc(6, 101, 'Hoja de campo A-1', 'pdf', ['OPE2SER' => 'A', 'OPE2COD' => 1]),
            $doc(7, 101, 'Hoja de campo A-2', 'pdf', ['OPE2SER' => 'A', 'OPE2COD' => 2]),
            $doc(8, 101, 'Factura de Bodegas', 'pdf', ['FAC2SER' => 'F', 'FAC2COD' => 1]),
            $doc(9, 102, 'Guía', 'html'),
            $doc(10, 104, 'Tarifas 2026', 'xlsx'),
            $doc(11, 101, 'Procedimiento de toma', 'pdf', ['FAT2DEL' => '', 'FAT2COD' => 12]),
            $doc(12, 103, 'Procedimiento de toma', 'pdf'),
            $doc(13, 0, 'En la papelera', 'pdf'),
            $doc(14, 101, 'En la papelera', 'pdf', ['FAT2DEL' => '', 'FAT2COD' => 13]),
            $doc(15, 109, 'Tarifas antiguas', 'pdf'),
            $doc(16, 102, 'Guía de muestreo', 'pdf'),
            $doc(17, 101, 'Guía de muestreo', 'pdf', ['FAT2DEL' => '', 'FAT2COD' => 16]),
        ] as $fila) {
            $db->table('DOCFAT')->insert($fila);
        }
        $db->table('DOCVER')->insert([
            ['DEL3COD' => '', 'FAT3COD' => 2, 'VER1COD' => 2, 'VERCEDI' => 'Rev. 11', 'VERNTAM' => 512, 'VERBZIP' => 'F',
                'VERDEDI' => '2026-09-02 00:00:00'],
            ['DEL3COD' => '', 'FAT3COD' => 2, 'VER1COD' => 3, 'VERCEDI' => 'Rev. 12', 'VERNTAM' => 640, 'VERBZIP' => 'F', 'VERDEDI' => null],
        ]);
        $db->table('DOCBLO')->insert([
            ['DEL3COD' => '', 'BLO1COD' => 1, 'FAT3COD' => 1, 'VER3COD' => 1, 'BLOLCON' => self::PDF, 'BLONTAM' => strlen(self::PDF)],
            ['DEL3COD' => '', 'BLO1COD' => 2, 'FAT3COD' => 2, 'VER3COD' => 2, 'BLOLCON' => 'aprobada', 'BLONTAM' => 8],
            ['DEL3COD' => '', 'BLO1COD' => 3, 'FAT3COD' => 2, 'VER3COD' => 3, 'BLOLCON' => 'en curso', 'BLONTAM' => 8],
            ['DEL3COD' => '', 'BLO1COD' => 4, 'FAT3COD' => 9, 'VER3COD' => 1, 'BLOLCON' => '<script>', 'BLONTAM' => 8],
            ['DEL3COD' => '', 'BLO1COD' => 5, 'FAT3COD' => 12, 'VER3COD' => 1, 'BLOLCON' => 'destino', 'BLONTAM' => 7],
            ['DEL3COD' => '', 'BLO1COD' => 6, 'FAT3COD' => 16, 'VER3COD' => 1, 'BLOLCON' => 'destino visible', 'BLONTAM' => 15],
        ]);
        $db->table('LABOPE')->insert([
            ['DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => 1, 'CLI2DEL' => '', 'CLI2COD' => 'C00001'],
            ['DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => 2, 'CLI2DEL' => '', 'CLI2COD' => 'C00002'],
        ]);
        $db->table('FACFAC')->insert(['DEL3COD' => '', 'FAC1SER' => 'F', 'FAC1COD' => 1, 'CLI2DEL' => '', 'CLI2COD' => 'C00002']);
    }

    private function id(string $del, int $cod): string
    {
        return rtrim(strtr(base64_encode(json_encode([$del, $cod])), '+/', '-_'), '=');
    }

    private function nombres(string $consulta): array
    {
        return array_column($this->web()->getJson('/api/web/documentos'.$consulta)->assertOk()->json('data'), 'nombre');
    }

    private function entrarComoTecnico(): void
    {
        $this->web()->postJson('/api/web/logout')->assertNoContent();
        $this->web()->postJson('/api/web/login', ['email' => 'tecnico@ejemplo.com', 'password' => 'clave-correcta-1'])->assertOk();
    }

    public function test_el_cliente_ve_las_carpetas_compartidas_con_clientes_y_su_perfil(): void
    {
        $carpetas = $this->web()->getJson('/api/web/documentos/carpetas')->assertOk()->json('data');
        // No «Para todos»: está dentro de una que no ve, y Veolab 3 no la saca a la raíz
        $this->assertSame(['Acreditación', 'Anexos técnicos', 'Delegación 2', 'Informes', 'Tarifas'], array_column($carpetas, 'nombre'));
        $this->assertSame([null, $this->id('', 101), null, null, null], array_column($carpetas, 'padre'));
        $this->assertSame($this->id('', 101), $carpetas[0]['id']);
    }

    public function test_el_personal_ve_tambien_las_de_clientes_y_las_comunes_sin_modo(): void
    {
        $this->entrarComoTecnico();
        $carpetas = $this->web()->getJson('/api/web/documentos/carpetas')->assertOk()->json('data');
        $this->assertSame(['Acreditación', 'Anexos técnicos', 'Delegación 2', 'Informes', 'Para todos', 'Procedimientos internos',
            'Sin compartir', 'Tarifas'], array_column($carpetas, 'nombre'));
        $this->assertSame($this->id('', 103), $carpetas[4]['padre']);
    }

    public function test_las_especiales_dependen_del_privilegio_del_apartado(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCPYF')->where('FUN3COD', 'LAB_INF')->delete();
        $db->table('ACCPYF')->insert(['DEL3COD' => '', 'PER3COD' => 5, 'FUN3COD' => 'FIC_CLI', 'PYFNACC' => 1]);
        $carpetas = $this->web()->getJson('/api/web/documentos/carpetas')->assertOk()->json('data');
        $this->assertSame(['Acreditación', 'Anexos técnicos', 'Clientes', 'Delegación 2', 'Tarifas'], array_column($carpetas, 'nombre'));
    }

    public function test_el_especial_3_ve_todas_las_carpetas_y_la_version_principal(): void
    {
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'DOC_EXP')->update(['PYFNACC' => 1 | 4 | 16]);
        $carpetas = $this->web()->getJson('/api/web/documentos/carpetas')->assertOk()->json('data');
        $this->assertContains('Otro perfil', array_column($carpetas, 'nombre'));
        $this->assertContains('Sin compartir', array_column($carpetas, 'nombre'));

        $data = $this->web()->getJson('/api/web/documentos?carpeta='.$this->id('', 101))->assertOk()->json('data');
        $this->assertSame('Rev. 12', $data[0]['edicion']);
        $this->assertSame('en curso', $this->web()->get('/api/web/documentos/'.$this->id('', 2).'/contenido')->assertOk()->streamedContent());
    }

    public function test_el_cliente_no_ve_documentos_de_otros_clientes_ni_ediciones_sin_aprobar(): void
    {
        $data = $this->web()->getJson('/api/web/documentos?carpeta='.$this->id('', 101))->assertOk()->json('data');
        // El borrador (nunca aprobado) sí, como en Veolab 3; el obsoleto no. Los accesos directos,
        // solo si su destino está en una carpeta que ve (el de «Procedimiento de toma» no)
        $this->assertSame(['Alcance.pdf', 'Borrador sin aprobar.pdf', 'Certificado ENAC.pdf', 'Guía de muestreo.pdf', 'Hoja de campo A-1.pdf'],
            array_column($data, 'nombre'));

        // Controlado con otra edición en curso: quien solo consulta ve la aprobada
        $this->assertSame(['Rev. 11', 512, '2026-09-02'], [$data[0]['edicion'], $data[0]['tamano'], $data[0]['modificado']]);
        $this->assertSame(['pdf', 'Nº 1234/LE2345', 1001, '2026-10-14', null, true],
            [$data[2]['tipo'], $data[2]['descripcion'], $data[2]['tamano'], $data[2]['modificado'], $data[2]['edicion'], $data[2]['ver']]);
        $this->assertArrayNotHasKey('carpeta', $data[0]);

        $this->assertSame('aprobada', $this->web()->get('/api/web/documentos/'.$this->id('', 2).'/contenido')->assertOk()->streamedContent());
        // Aunque FATCEST diga borrador: con edición aprobada, Veolab 3 abre la aprobada (DCT_VersionAAbrir)
        DB::connection('dynamic')->table('DOCFAT')->where('FAT1COD', 2)->update(['FATCEST' => 'B']);
        $this->assertSame('aprobada', $this->web()->get('/api/web/documentos/'.$this->id('', 2).'/contenido')->assertOk()->streamedContent());
    }

    public function test_el_cliente_no_ve_documentos_de_lo_que_no_ve_en_su_apartado(): void
    {
        $db = DB::connection('dynamic');
        $doc = fn (int $cod, string $nombre, array $enlace) => $enlace + ['DEL3COD' => '', 'FAT1COD' => $cod, 'FATCNOM' => $nombre,
            'FATCTIP' => 'pdf', 'FATCDES' => '', 'FATBZIP' => 'F', 'FATNTAM' => 1, 'VER2COD' => 1, 'DIR2DEL' => '', 'DIR2COD' => 102];

        // Operaciones del cliente: 11 y 12 finalizadas, 13 anulada, 14 iniciada
        foreach ([11 => [null, 5], 12 => [null, 5], 13 => ['T', 5], 14 => [null, 3]] as $ope => [$anulada, $estado]) {
            $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => $ope, 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
                'OPEBANU' => $anulada, 'OPENEST' => $estado]);
        }
        // [informe, operación, visible, sustituido]
        foreach ([[21, 11, 'T', null], [22, 11, 'F', null], [23, 11, null, null], [24, 12, 'T', 'T'], [25, 13, 'T', null], [26, 14, 'T', null]] as [$inf, $ope, $vis, $sus]) {
            $db->table('LABINF')->insert(['DEL3COD' => '', 'INF1SER' => 'I', 'INF1COD' => $inf, 'INFBVIS' => $vis, 'INFBSUS' => $sus]);
            $db->table('LABIYO')->insert(['INF3DEL' => '', 'INF3SER' => 'I', 'INF3COD' => $inf, 'OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => $ope]);
            $db->table('DOCFAT')->insert($doc(200 + $inf, "Informe $inf", ['INF2SER' => 'I', 'INF2COD' => $inf]));
        }
        foreach ([[31, 'E', null], [32, 'P', null], [33, 'A', 'T']] as [$pre, $estado, $archivado]) {
            $db->table('FACPRE')->insert(['DEL3COD' => '', 'PRE1SER' => 'P', 'PRE1COD' => $pre, 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
                'PRECEST' => $estado, 'PREBARC' => $archivado]);
            $db->table('DOCFAT')->insert($doc(200 + $pre, "Presupuesto $pre", ['PRE2SER' => 'P', 'PRE2COD' => $pre]));
        }
        foreach ([41 => null, 42 => 'T'] as $fac => $borrador) {
            $db->table('FACFAC')->insert(['DEL3COD' => '', 'FAC1SER' => 'F', 'FAC1COD' => $fac, 'CLI2DEL' => '', 'CLI2COD' => 'C00001',
                'FACBBOR' => $borrador]);
            $db->table('DOCFAT')->insert($doc(200 + $fac, "Factura $fac", ['FAC2SER' => 'F', 'FAC2COD' => $fac]));
        }

        $carpeta = '?carpeta='.$this->id('', 102);
        $fijos = ['Guía de muestreo.pdf', 'Guía.html'];
        $esperados = fn (array $mas) => collect([...$fijos, ...$mas])->sort()->values()->all();
        $ven = fn () => collect($this->nombres($carpeta))->sort()->values()->all();

        $this->assertSame($esperados(['Factura 41.pdf', 'Informe 21.pdf', 'Informe 26.pdf', 'Presupuesto 31.pdf']), $ven());
        // Tampoco por su dirección
        foreach ([222, 224, 225, 232, 233, 242] as $oculto) {
            $this->web()->get('/api/web/documentos/'.$this->id('', $oculto).'/contenido')->assertNotFound();
        }

        // Estados del perfil: la operación iniciada queda fuera
        $db->table('ACCPER')->where('PER1COD', 5)->update(['PERNESD' => 4]);
        $this->assertSame($esperados(['Factura 41.pdf', 'Informe 21.pdf', 'Presupuesto 31.pdf']), $ven());

        // El personal los ve todos
        $this->entrarComoTecnico();
        $this->assertCount(2 + 6 + 3 + 2, $this->nombres($carpeta));
    }

    public function test_el_cliente_no_ve_documentos_de_solicitudes_ni_recogidas_de_otros_clientes(): void
    {
        // Bases con los enlaces a solicitudes y recogidas (DOCFAT.SOL2*, RCG2*)
        $esquema = Schema::connection('dynamic');
        $esquema->table('DOCFAT', function (Blueprint $t) {
            $t->string('SOL2SER')->nullable();
            $t->integer('SOL2COD')->nullable();
            $t->string('RCG2SER')->nullable();
            $t->integer('RCG2COD')->nullable();
        });
        foreach (['LABSOL' => 'SOL', 'LABRCG' => 'RCG'] as $tabla => $p) {
            $esquema->create($tabla, function (Blueprint $t) use ($p) {
                foreach (['DEL3COD', "{$p}1SER", 'CLI2DEL', 'CLI2COD'] as $c) {
                    $t->string($c)->nullable();
                }
                $t->integer("{$p}1COD");
            });
        }
        $db = DB::connection('dynamic');
        $db->table('LABSOL')->insert([
            ['DEL3COD' => '', 'SOL1SER' => '', 'SOL1COD' => 1, 'CLI2DEL' => '', 'CLI2COD' => 'C00001'],
            ['DEL3COD' => '', 'SOL1SER' => '', 'SOL1COD' => 2, 'CLI2DEL' => '', 'CLI2COD' => 'C00002'],
        ]);
        $db->table('LABRCG')->insert(['DEL3COD' => '', 'RCG1SER' => '', 'RCG1COD' => 1, 'CLI2DEL' => '', 'CLI2COD' => 'C00002']);
        $doc = fn (int $cod, string $nombre, array $enlace) => $enlace + [
            'DEL3COD' => '', 'FAT1COD' => $cod, 'FATCNOM' => $nombre, 'FATCTIP' => 'pdf', 'FATCDES' => '', 'FATBZIP' => 'F',
            'FATNTAM' => 100, 'VER2COD' => 1, 'DIR2DEL' => '', 'DIR2COD' => 101, 'FATTMOD' => '2026-10-14 09:00:00',
        ];
        foreach ([
            $doc(20, 'Pliego de mi solicitud', ['SOL2SER' => '', 'SOL2COD' => 1]),
            $doc(21, 'Pliego de Bodegas', ['SOL2SER' => '', 'SOL2COD' => 2]),
            $doc(22, 'Albarán de recogida de Bodegas', ['RCG2SER' => '', 'RCG2COD' => 1]),
        ] as $fila) {
            $db->table('DOCFAT')->insert($fila);
        }

        $nombres = $this->nombres('?q=pliego');
        $this->assertSame(['Pliego de mi solicitud.pdf'], $nombres);
        $this->assertSame([], $this->nombres('?q=albar'));
        $this->web()->get('/api/web/documentos/'.$this->id('', 21).'/contenido')->assertNotFound();

        $this->entrarComoTecnico();
        $this->assertSame(['Pliego de Bodegas.pdf', 'Pliego de mi solicitud.pdf'], $this->nombres('?q=pliego'));
    }

    public function test_el_personal_ve_todos_los_de_la_carpeta(): void
    {
        $this->entrarComoTecnico();
        $this->assertSame(['Alcance.pdf', 'Borrador sin aprobar.pdf', 'Certificado ENAC.pdf', 'Contrato de Bodegas.pdf', 'Factura de Bodegas.pdf',
            'Guía de muestreo.pdf', 'Hoja de campo A-1.pdf', 'Hoja de campo A-2.pdf', 'Procedimiento de toma.pdf'], $this->nombres('?carpeta='.$this->id('', 101)));
        $this->assertSame(['Procedimiento de toma.pdf'], $this->nombres('?carpeta='.$this->id('', 103)));
        $this->assertSame(['Tarifas 2026.xlsx', 'Tarifas antiguas.pdf'], $this->nombres('?q=tarifas'));
    }

    public function test_quien_elabora_un_controlado_ve_la_edicion_en_curso(): void
    {
        $db = DB::connection('dynamic');
        $db->table('ACCUSU')->where('USU1COD', 'tecnico1')->update(['EMP2DEL' => '', 'EMP2COD' => 7]);
        Schema::connection('dynamic')->table('DOCFAT', function (Blueprint $t) {
            $t->string('EME2DEL')->nullable();
            $t->integer('EME2COD')->nullable();
        });
        $db->table('DOCFAT')->where('FAT1COD', 2)->update(['EME2DEL' => '', 'EME2COD' => 7]);
        $this->entrarComoTecnico();
        $this->assertSame('en curso', $this->web()->get('/api/web/documentos/'.$this->id('', 2).'/contenido')->assertOk()->streamedContent());
    }

    public function test_la_busqueda_recorre_todas_sus_carpetas(): void
    {
        $data = $this->web()->getJson('/api/web/documentos?q=tarifas')->assertOk()->json('data');
        // No la de la carpeta sin compartir
        $this->assertSame(['Tarifas 2026.xlsx'], array_column($data, 'nombre'));
        $this->assertSame(['id' => $this->id('', 104), 'nombre' => 'Tarifas'], $data[0]['carpeta']);
        $this->assertFalse($data[0]['ver']);
        $this->assertSame(['Certificado ENAC.pdf'], $this->nombres('?q=1234'));
        $this->web()->getJson('/api/web/documentos')->assertUnprocessable();
    }

    public function test_el_contenido_se_abre_en_el_navegador_solo_si_es_pdf_o_imagen(): void
    {
        $r = $this->web()->get('/api/web/documentos/'.$this->id('', 1).'/contenido')->assertOk();
        $this->assertSame(self::PDF, $r->streamedContent());
        $this->assertStringStartsWith('inline', $r->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment',
            $this->web()->get('/api/web/documentos/'.$this->id('', 1).'/contenido?descargar=1')->headers->get('Content-Disposition'));

        // Un HTML se descarga siempre: abierto en veolab.es podría ejecutar código
        $html = $this->web()->get('/api/web/documentos/'.$this->id('', 9).'/contenido')->assertOk();
        $this->assertStringStartsWith('attachment', $html->headers->get('Content-Disposition'));

        // El acceso directo entrega su destino
        $this->assertSame('destino visible', $this->web()->get('/api/web/documentos/'.$this->id('', 17).'/contenido')->assertOk()->streamedContent());
    }

    public function test_un_acceso_directo_no_se_salta_la_carpeta_de_su_destino(): void
    {
        // DestinoAcceso (Documentos.bas): el acceso de una carpeta compartida con clientes a un
        // documento de una carpeta solo de empleados no lo entrega al cliente
        $this->web()->get('/api/web/documentos/'.$this->id('', 11).'/contenido')->assertNotFound();
        $this->assertNotContains('Procedimiento de toma.pdf', $this->nombres('?q=procedimiento'));

        // Al personal, que ve las dos carpetas, sí
        $this->entrarComoTecnico();
        $this->assertSame('destino', $this->web()->get('/api/web/documentos/'.$this->id('', 11).'/contenido')->assertOk()->streamedContent());
    }

    public function test_lo_que_no_ve_no_se_descarga(): void
    {
        // Otro cliente, obsoleto, carpeta no compartida, papelera, acceso a la papelera
        foreach ([5, 7, 8, 4, 12, 15, 13, 14] as $cod) {
            $this->web()->get('/api/web/documentos/'.$this->id('', $cod).'/contenido')->assertNotFound();
        }
        $this->web()->get('/api/web/documentos/no-es-un-id/contenido')->assertNotFound();
        foreach ([103, 106, 105, 107, 109] as $cod) {
            $this->web()->getJson('/api/web/documentos?carpeta='.$this->id('', $cod))->assertNotFound();
        }
    }

    public function test_con_auditoria_de_lecturas_la_descarga_queda_en_el_registro(): void
    {
        DB::connection('dynamic')->table('ACCPAR')->update(['PARBAUL' => 'T']);
        VeolabAudit::reset();

        $this->web()->get('/api/web/documentos/'.$this->id('', 1).'/contenido')->assertOk();
        $this->assertSame('Certificado ENAC.pdf',
            DB::connection('dynamic')->table('ACCAUD')->where('AUDCTAB', 'DOCFAT')->where('AUDCTIP', 'L')->value('AUDCFIL'));
    }

    public function test_una_carpeta_grande_se_prepara_por_lotes_y_tiene_tope(): void
    {
        // 60 accesos directos al controlado con otra edición en curso: el destino, si el cliente lo
        // ve y su versión aprobada se leen una vez por lote, no por cada documento
        $db = DB::connection('dynamic');
        $base = (array) $db->table('DOCFAT')->where('FAT1COD', 17)->first();
        $filas = [];
        for ($i = 1; $i <= 60; $i++) {
            $filas[] = ['FAT1COD' => 1000 + $i, 'FATCNOM' => sprintf('Acceso %02d', $i), 'FAT2COD' => 2] + $base;
        }
        $db->table('DOCFAT')->insert($filas);
        $conexion = DB::connection('dynamic');
        $conexion->flushQueryLog();
        $conexion->enableQueryLog();
        $data = $this->web()->getJson('/api/web/documentos?carpeta='.$this->id('', 101))->assertOk()->json('data');
        $consultas = count($conexion->getQueryLog());
        $conexion->disableQueryLog();
        $accesos = array_values(array_filter($data, fn ($d) => str_starts_with($d['nombre'], 'Acceso')));
        $this->assertCount(60, $accesos);
        // Como el acceso que lleva a él: la edición aprobada
        $this->assertSame(['Rev. 11', 512, '2026-09-02'], [$accesos[0]['edicion'], $accesos[0]['tamano'], $accesos[0]['modificado']]);
        $this->assertLessThan(30, $consultas);

        // Más de MAX_CARPETA documentos: los primeros, con el aviso de que hay más
        $filas = [];
        for ($i = 1; $i <= VeolabWebDocumentos::MAX_CARPETA; $i++) {
            $filas[] = ['FAT1COD' => 5000 + $i, 'FATCNOM' => sprintf('Muchos %04d', $i), 'FAT2COD' => null] + $base;
        }
        foreach (array_chunk($filas, 50) as $lote) {
            $db->table('DOCFAT')->insert($lote);
        }
        $r = $this->web()->getJson('/api/web/documentos?carpeta='.$this->id('', 101))->assertOk()->json();
        $this->assertCount(VeolabWebDocumentos::MAX_CARPETA, $r['data']);
        $this->assertTrue($r['truncado']);
    }

    public function test_sin_el_modulo_de_documentos_o_sin_permiso_no_hay_acceso(): void
    {
        DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'DOC')->update(['MODBACT' => 'F']);
        $this->web()->getJson('/api/web/documentos/carpetas')->assertForbidden();

        DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'DOC')->update(['MODBACT' => 'T']);
        DB::connection('dynamic')->table('ACCPYF')->where('FUN3COD', 'DOC_EXP')->delete();
        $this->web()->getJson('/api/web/documentos/carpetas')->assertForbidden();
        $this->web()->get('/api/web/documentos/'.$this->id('', 1).'/contenido')->assertForbidden();
    }
}
