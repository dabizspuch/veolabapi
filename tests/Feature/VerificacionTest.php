<?php

namespace Tests\Feature;

use App\Support\VeolabEsquema;
use App\Support\VeolabVerificacion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** QR de verificación de los informes (/api/verificar), sobre los informes de InformesDePrueba. */
class VerificacionTest extends TestCase
{
    use InformesDePrueba;
    use LaboratorioWeb;
    use RefreshDatabase;

    private const INFORME = 'ABCDEFGH2345';
    private const MUESTRA = 'MNPQRSTU6789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->prepararLaboratorioWeb();
        $this->crearTablasInformes();
        $esquema = Schema::connection('dynamic');
        $esquema->table('LABINF', function (Blueprint $t) {
            foreach (['INFCVEI', 'INF2DEL', 'INF2SER'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('INF2COD')->nullable();
            $t->dateTime('INFDVAL')->nullable();
        });
        $esquema->table('LABCON', function (Blueprint $t) {
            foreach (['CONBVEI', 'CONBVRE', 'CONCCDV'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('CONTCDV')->nullable();
        });
        $esquema->table('LABRES', fn (Blueprint $t) => $t->string('RESBEXP')->nullable());
        $esquema->create('LABVEI', function (Blueprint $t) {
            foreach (['VEI1COD', 'INFCVEI', 'OPE2DEL', 'OPE2SER'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('OPE2COD')->nullable();
        });
        foreach (['LABAUT' => [['DEL3COD', 'AUTCNOM', 'AUTCTDD', 'AUTCTIP', 'AUTBBAJ', 'AUTBVEI'], ['AUT1COD', 'AUTNORD']],
            'LABOYA' => [['OPE3DEL', 'OPE3SER', 'AUT3DEL', 'OYACVAL'], ['OPE3COD', 'AUT3COD']]] as $tabla => [$textos, $enteros]) {
            $esquema->dropIfExists($tabla);
            $esquema->create($tabla, function (Blueprint $t) use ($textos, $enteros) {
                foreach ($textos as $c) {
                    $t->string($c)->nullable();
                }
                foreach ($enteros as $c) {
                    $t->integer($c)->nullable();
                }
            });
        }
        VeolabEsquema::olvidar();

        $db = DB::connection('dynamic');
        $db->table('LABCON')->delete();
        $db->table('LABCON')->insert(['CON1COD' => 1, 'CONBVEI' => 'T', 'CONBVRE' => 'T']);
        $db->table('LABINF')->where('INF1COD', 11)->update(['INFCVEI' => self::INFORME, 'INFDVAL' => '2026-11-10 09:00:00']);
        // El informe 11 lleva además la operación 4
        $db->table('LABIYO')->insert(['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 4, 'INF3DEL' => '', 'INF3SER' => '', 'INF3COD' => 11, 'IYOBHIS' => 'F']);
        $db->table('LABVEI')->insert(['VEI1COD' => self::MUESTRA, 'INFCVEI' => self::INFORME, 'OPE2DEL' => '', 'OPE2SER' => 'A', 'OPE2COD' => 1]);
        $db->table('LABRES')->delete();
        $db->table('LABCOR')->delete();
        foreach ([['T1', 'Sexado <i>genético</i>', 'T'], ['T2', 'Control interno', 'F']] as $n => [$tec, $nombre, $sale]) {
            $clave = ['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 1, 'TEC3DEL' => '', 'TEC3COD' => $tec];
            $db->table('LABRES')->insert($clave + ['RESCNOI' => $nombre, 'RESCNOM' => 'Interno', 'RESCUNI' => '', 'RESNORD' => $n, 'RESBEXP' => $sale]);
            $db->table('LABCOR')->insert($clave + ['COR1COD' => 1, 'CORCVAL' => 'Hembra', 'CORCTIT' => 'Resultado', 'CORBINF' => 'T']);
            $db->table('LABCOR')->insert($clave + ['COR1COD' => 2, 'CORCVAL' => 'Dato interno', 'CORCTIT' => 'B', 'CORBINF' => 'F']);
        }
        foreach ([[1, 'Especie', 'S', 'T', 'Agapornis'], [2, 'Notas internas', 'T', 'F', 'Secreto'], [3, 'Granja', 'F', 'T', 'Cliente Uno']] as [$cod, $nombre, $tipo, $ver, $valor]) {
            $db->table('LABAUT')->insert(['DEL3COD' => '', 'AUT1COD' => $cod, 'AUTNORD' => $cod, 'AUTCNOM' => $nombre, 'AUTCTDD' => $tipo, 'AUTCTIP' => 'O', 'AUTBVEI' => $ver]);
            $db->table('LABOYA')->insert(['OPE3DEL' => '', 'OPE3SER' => 'A', 'OPE3COD' => 1, 'AUT3DEL' => '', 'AUT3COD' => $cod, 'OYACVAL' => $valor]);
        }
        $this->laboratorio->forceFill(['verificacion' => 'k7m2'])->save();
    }

    protected function tearDown(): void
    {
        VeolabEsquema::olvidar();
        $this->cerrarLaboratorioWeb();
        parent::tearDown();
    }

    private function informe(array $cambios): void
    {
        DB::connection('dynamic')->table('LABINF')->where('INF1COD', 11)->update($cambios);
    }

    public function test_el_qr_de_una_muestra_ensena_solo_esa_muestra_con_sus_resultados(): void
    {
        $r = $this->getJson('/api/verificar/k7m2/'.self::MUESTRA)->assertOk()->assertHeader('X-Robots-Tag', 'noindex')
            ->assertJsonPath('estado', 'vigente')->assertJsonPath('informe', '11')->assertJsonPath('fecha', '2026-11-10')
            ->assertJsonPath('una_muestra', true)->assertJsonCount(1, 'muestras')
            ->assertJsonPath('muestras.0.referencia', 'REF-1')
            ->assertJsonPath('muestras.0.campos', [['nombre' => 'Especie', 'valor' => 'Agapornis']])
            ->assertJsonPath('muestras.0.resultados', [['nombre' => 'Sexado genético', 'unidad' => '', 'valores' => [['titulo' => 'Resultado', 'valor' => 'Hembra']]]]);
        // Ni el cliente, ni lo interno, ni lo que no sale en el informe
        foreach (['Aguas del Norte', 'C00001', 'interna', 'Secreto', 'Cliente Uno', 'Dato interno', 'Control interno'] as $privado) {
            $this->assertStringNotContainsString($privado, $r->getContent());
        }
    }

    public function test_el_qr_del_informe_ensena_todas_y_admite_guiones_y_minusculas(): void
    {
        $this->getJson('/api/verificar/K7M2/abcd-efgh-2345')->assertOk()->assertJsonPath('una_muestra', false)
            ->assertJsonPath('muestras.*.referencia', ['REF-1', 'REF-4']);
        // Una anulada no está en el informe; con su propio QR, se dice
        DB::connection('dynamic')->table('LABOPE')->where('OPE1COD', 1)->update(['OPEBANU' => 'T']);
        $this->getJson('/api/verificar/k7m2/'.self::INFORME)->assertJsonPath('estado', 'vigente')->assertJsonPath('muestras.*.referencia', ['REF-4']);
        $this->getJson('/api/verificar/k7m2/'.self::MUESTRA)->assertJsonPath('estado', 'anulada')->assertJsonPath('resultados', false)
            ->assertJsonPath('muestras.0.resultados', [])->assertJsonPath('muestras.0.campos', []);
    }

    public function test_cada_situacion_del_informe(): void
    {
        $ver = fn () => $this->getJson('/api/verificar/k7m2/'.self::MUESTRA)->assertOk();
        DB::connection('dynamic')->table('LABCON')->update(['CONBVRE' => 'F']);
        $ver()->assertJsonPath('estado', 'vigente')->assertJsonPath('muestras.0.resultados', [])->assertJsonPath('muestras.0.campos.0.nombre', 'Especie');
        DB::connection('dynamic')->table('LABCON')->update(['CONBVRE' => 'T']);

        $this->informe(['INFCVAL' => 'P', 'INFDVAL' => null]);
        $ver()->assertJsonPath('estado', 'sin_validar')->assertJsonPath('fecha', '2026-11-09')->assertJsonPath('muestras.0.resultados.0.valores.0.valor', 'Hembra');
        $this->informe(['INFBVIS' => 'F']);
        $ver()->assertJsonPath('estado', 'reservado')->assertJsonPath('informe', '11')->assertJsonPath('muestras', []);
        // Sin publicar no enseña sus muestras aunque se rechace, se sustituya o se anule la muestra
        DB::connection('dynamic')->table('LABOPE')->where('OPE1COD', 1)->update(['OPEBANU' => 'T']);
        $ver()->assertJsonPath('muestras', []);
        DB::connection('dynamic')->table('LABOPE')->where('OPE1COD', 1)->update(['OPEBANU' => 'F']);
        $this->informe(['INFCVAL' => 'R']);
        $ver()->assertJsonPath('estado', 'no_valido')->assertJsonPath('muestras', []);
        $this->informe(['INFBSUS' => 'T']);
        $ver()->assertJsonPath('estado', 'sustituido')->assertJsonPath('muestras', [])->assertJsonPath('sustituto', null);
        $this->informe(['INFBSUS' => 'F', 'INFBVIS' => 'T']);
        $ver()->assertJsonPath('estado', 'no_valido')->assertJsonPath('muestras.0.resultados', [])->assertJsonPath('muestras.0.campos', []);

        // Sustituido dos veces: se da el último
        $this->informe(['INFBSUS' => 'T']);
        DB::connection('dynamic')->table('LABINF')->where('INF1COD', 12)->update(['INF2DEL' => '', 'INF2SER' => '', 'INF2COD' => 11, 'INFBSUS' => 'T', 'INFBVIS' => 'T']);
        DB::connection('dynamic')->table('LABINF')->where('INF1COD', 15)->update(['INF2DEL' => '', 'INF2SER' => '', 'INF2COD' => 12, 'INFDVAL' => '2026-12-18 00:00:00', 'INFBVIS' => 'F']);
        // El último aún no se ha publicado: no se cita
        $ver()->assertJsonPath('sustituto.informe', '12');
        DB::connection('dynamic')->table('LABINF')->where('INF1COD', 15)->update(['INFBVIS' => 'T', 'INFCVAL' => 'V']);
        $ver()->assertJsonPath('estado', 'sustituido')->assertJsonPath('sustituto', ['informe' => '15', 'fecha' => '2026-12-18'])->assertJsonPath('muestras.0.resultados', []);
    }

    public function test_lo_que_no_consta(): void
    {
        $db = DB::connection('dynamic');
        // La página solo dice «no consta» con este código, no con cualquier 404
        $this->getJson('/api/verificar/k7m2/ABCDEFGH2346')->assertNotFound()->assertJsonPath('codigo', 'noConsta');
        foreach (['k7m2/ABCDEFGH2346', 'zzzz/'.self::INFORME, 'k7m2/corto', 'k7m2/ABCDEFGH234%27', 'k7m2/ABCDEFGHO345'] as $ruta) {
            $this->getJson('/api/verificar/'.$ruta)->assertNotFound();
        }
        // La muestra se ha quitado del informe; al volver a crear sus filas, el código sigue valiendo
        $fila = (array) $db->table('LABIYO')->where('OPE3COD', 1)->where('INF3COD', 11)->first();
        $db->table('LABIYO')->where('OPE3COD', 1)->delete();
        $this->getJson('/api/verificar/k7m2/'.self::MUESTRA)->assertNotFound();
        $db->table('LABIYO')->insert($fila);
        $this->getJson('/api/verificar/k7m2/'.self::MUESTRA)->assertOk();
        // Informe borrado: su código se va con él, y con él el de sus muestras
        $db->table('LABINF')->where('INF1COD', 11)->delete();
        $this->getJson('/api/verificar/k7m2/'.self::MUESTRA)->assertNotFound();
    }

    public function test_sin_el_servicio_los_qr_siguen_valiendo_y_desactivado_no_dice_que_sea_falso(): void
    {
        $this->contratado = false;
        $this->getJson('/api/verificar/k7m2/'.self::INFORME)->assertOk()->assertJsonPath('estado', 'vigente');
        DB::connection('dynamic')->table('LABCON')->update(['CONBVEI' => 'F']);
        $this->getJson('/api/verificar/k7m2/'.self::INFORME)->assertOk()->assertJsonPath('estado', 'desactivado')->assertJsonMissingPath('informe');
        // Base sin convertir a la 3.2
        Schema::connection('dynamic')->drop('LABVEI');
        VeolabEsquema::olvidar();
        $this->getJson('/api/verificar/k7m2/'.self::INFORME)->assertNotFound();
    }

    public function test_veolab_pide_la_direccion_de_sus_qr_y_ya_no_cambia(): void
    {
        config(['veolab.web.url' => 'https://veolab.es']);
        $this->laboratorio->forceFill(['verificacion' => null])->save();
        $db = DB::connection('dynamic');
        $codigo = str_repeat('b2', 20);
        $pedir = function () use ($db, $codigo) {
            $db->table('LABCON')->update(['CONCCDV' => $codigo, 'CONTCDV' => $db->selectOne('SELECT CURRENT_TIMESTAMP AS A')->A]);

            return $this->post('/api/verificacion-configuracion', ['bd' => 'pruebas', 'codigo' => $codigo])->assertOk()->getContent();
        };
        $this->contratado = false;
        $this->assertSame('ERROR sinServicio', $pedir());
        $this->contratado = true;
        $direccion = $pedir();
        $this->assertMatchesRegularExpression('~^OK https://veolab\.es/v/[2-9a-hjkmnp-z]{4}/$~', $direccion);
        // El código vale una vez, y la dirección es para siempre
        $this->assertSame('ERROR noAutorizado', $this->post('/api/verificacion-configuracion', ['bd' => 'pruebas', 'codigo' => $codigo])->getContent());
        $this->assertSame($direccion, $pedir());
        $this->assertNull($db->table('LABCON')->value('CONCCDV'));
        $this->assertSame('', VeolabVerificacion::normalizar('ABCDEFGH234'));
    }
}
