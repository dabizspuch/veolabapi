<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Laboratorio de prueba de Solicitudes (WebSolicitudesTest) y de la tienda (TiendaTest).
 */
trait TablasSolicitudes
{
    /** Tablas de Solicitudes del laboratorio de prueba, con su catálogo, clientes y solicitudes (ver WebSolicitudesTest). */
    protected function crearTablasSolicitudes(): void
    {
        $tablas = [
            'LABSOL' => [
                's' => ['DEL3COD', 'SOL1SER', 'SOLCORI', 'SOLCEST', 'SOLCREF', 'SOLCDES', 'SOLCOBS', 'SOLCNOI', 'SOLCTOM', 'SOLBPRE',
                    'SOLBURG', 'SOLCHOR', 'SOLCLUR', 'SOLCDIR', 'SOLCCON', 'SOLCEMA', 'SOLCTEL', 'SOLCMOT', 'SOLCDST', 'CLI2DEL',
                    'CLI2COD', 'TAR2DEL', 'USU2DEL', 'USU2COD', 'USR2DEL', 'USR2COD', 'PLO2DEL', 'PRE2DEL', 'PRE2SER'],
                'i' => ['SOL1COD', 'PUM2COD', 'TAR2COD', 'PLO2COD', 'PRE2COD'], 'd' => ['SOLTFEC', 'SOLDDES', 'SOLTDEC'], 'f' => ['SOLNIMP'],
            ],
            'LABLSO' => [
                's' => ['SOL3DEL', 'SOL3SER', 'LSOCTIP', 'SER2DEL', 'SER2COD', 'LSOCDES', 'LSOCDTO'],
                'i' => ['SOL3COD', 'LSO1COD'], 'f' => ['LSONCAN', 'LSONPRE'],
            ],
            'FACPRE' => ['s' => ['DEL3COD', 'PRE1SER', 'PRECEST', 'PREBARC', 'CLI2DEL', 'CLI2COD'], 'i' => ['PRE1COD']],
            'LABSOM' => [
                's' => ['SOL3DEL', 'SOL3SER', 'SOMCIDE', 'SOMCDES', 'SOMCTIM', 'SOMBDES', 'OPE2DEL', 'OPE2SER'],
                'i' => ['SOL3COD', 'SOM1COD', 'LSO2COD', 'PUM2COD', 'OPE2COD'], 'd' => ['SOMTTOM'],
            ],
            'LABSMA' => ['s' => ['SOL3DEL', 'SOL3SER', 'AUT3DEL', 'SMACVAL'], 'i' => ['SOL3COD', 'SOM3COD', 'AUT3COD']],
            'LABSER' => [
                's' => ['DEL3COD', 'SER1COD', 'SERCNOM', 'SERCNOI', 'SERCDEW', 'SERBWEB', 'SERBTOM', 'SERBBAJ', 'SERCDTO', 'CLI2DEL', 'CLI2COD',
                    'MAT2DEL', 'MAT2COD'],
                'i' => [], 'f' => ['SERNPRE'],
            ],
            'LABSYC' => ['s' => ['SER3DEL', 'SER3COD', 'CLI3DEL', 'CLI3COD', 'SYCCDTO'], 'i' => [], 'f' => ['SYCNPRE']],
            'LABSYF' => ['s' => ['SER3DEL', 'SER3COD', 'TAR3DEL', 'SYFCDTO'], 'i' => ['TAR3COD'], 'f' => ['SYFNPRE']],
            'SINCLI' => [
                's' => ['DEL3COD', 'CLI1COD', 'CLICNOM', 'CLI2DEL', 'CLI2COD', 'TAR2DEL', 'CLICPEC', 'CLICEMA', 'CLICTEL',
                    'CLICDI1', 'CLICCO1', 'CLICPO1', 'CLICPR1', 'CLIBDF1', 'CLICDI2', 'CLICCO2', 'CLICPO2', 'CLICPR2', 'CLIBDF2',
                    'CLICDI3', 'CLICCO3', 'CLICPO3', 'CLICPR3', 'CLIBDF3'],
                'i' => ['TAR2COD'],
            ],
            'LABPUM' => ['s' => ['DEL3COD', 'CLI3COD', 'PUMCDES', 'PUMBBAJ'], 'i' => ['PUM1COD']],
            'LABAUT' => [
                's' => ['DEL3COD', 'AUTCNOM', 'AUTCTIP', 'AUTCTDD', 'AUTCFOR', 'AUTBWEB', 'AUTBOBL', 'AUTBBAJ', 'AUTBCAT', 'AUTCPRE', 'AUTBVAL'],
                'i' => ['AUT1COD', 'AUTNORD'],
            ],
            'LABAYS' => ['s' => ['AUT3DEL', 'SER3DEL', 'SER3COD'], 'i' => ['AUT3COD']],
            'LABCON' => ['s' => ['CONBTAR', 'CONCSOW', 'CONBSOL'], 'i' => ['CON1COD']],
            'ACCPER' => ['s' => ['DEL3COD', 'PERBPRE'], 'i' => ['PER1COD']],
            'LABOPE' => ['s' => ['DEL3COD', 'OPE1SER', 'OPEBANU', 'CLI2DEL', 'CLI2COD', 'OPECINF', 'OPECDES'], 'i' => ['OPE1COD', 'OPENEST']],
            'LABOYS' => ['s' => ['OPE3DEL', 'OPE3SER', 'SER3DEL', 'SER3COD'], 'i' => ['OPE3COD']],
            'LABMAT' => ['s' => ['DEL3COD', 'MAT1COD', 'MATCDES'], 'i' => []],
            'LABTEM' => ['s' => ['TEMCVAL'], 'i' => []],
            'IDICAD' => ['s' => ['CAD1COD', 'CADCDES'], 'i' => ['IDI3COD']],
            'ACCCFC' => ['s' => ['CFCCNOM'], 'i' => []],
            'GRHCLI' => ['s' => ['EMP3DEL', 'CLI3DEL', 'CLI3COD'], 'i' => ['EMP3COD']],
            'ACCNOT' => [
                's' => ['DEL3COD', 'NOTCTIP', 'NOTCAVI', 'USU2DEL', 'USU2COD', 'SOL2DEL', 'SOL2SER'], 'i' => ['NOT1COD', 'SOL2COD'],
                'd' => ['NOTTFEC'],
            ],
            'ACCAVI' => ['s' => ['DEL3COD', 'AVICTIP', 'USU2DEL', 'USU2COD', 'NOT2DEL'], 'i' => ['AVI1COD', 'NOT2COD'], 'd' => ['AVITFEC']],
            'LABFEP' => ['s' => ['PLO3DEL', 'FEPBCOM', 'FEPCEST'], 'i' => ['PLO3COD', 'FEP1COD'], 'd' => ['FEPTINI']],
            // Informes, vacías: la tarea de avisos también busca los informes nuevos
            'LABIYO' => ['s' => ['OPE3DEL', 'OPE3SER', 'INF3DEL', 'INF3SER', 'IYOBHIS'], 'i' => ['OPE3COD', 'INF3COD']],
            'LABINF' => ['s' => ['DEL3COD', 'INF1SER', 'INFBSUS', 'INFBVIS', 'INFBVIC'], 'i' => ['INF1COD'], 'd' => ['INFDENV', 'INFDCRE']],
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
                foreach ($tipos['f'] ?? [] as $c) {
                    $t->decimal($c, 18, 5)->nullable();
                }
            });
        }
        Schema::connection('dynamic')->table('ACCCLT', fn (Blueprint $t) => $t->string('CLTBPRE')->nullable());

        $db = DB::connection('dynamic');
        $db->table('ACCMOD')->insert([['MOD1COD' => 'SOL', 'MODBACT' => 'T'], ['MOD1COD' => 'COM', 'MODBACT' => 'T']]);
        $db->table('ACCPER')->insert(['DEL3COD' => '', 'PER1COD' => 5, 'PERBPRE' => 'F']);
        $db->table('LABCON')->insert(['CON1COD' => 1, 'CONBTAR' => 'F', 'CONCSOW' => 'W', 'CONBSOL' => 'T']);
        $db->table('SINCLI')->insert([
            ['DEL3COD' => '', 'CLI1COD' => 'C00001', 'CLICNOM' => 'Aguas del Norte', 'CLI2DEL' => null, 'CLI2COD' => '',
                'CLICPEC' => 'Ana Pérez', 'CLICEMA' => 'ana@aguas.es;otra@aguas.es', 'CLICTEL' => '600 000 001',
                'CLICDI1' => 'Calle Mayor 1', 'CLICCO1' => '30001', 'CLICPO1' => 'Murcia', 'CLICPR1' => 'Murcia', 'CLIBDF1' => 'F'],
            ['DEL3COD' => '', 'CLI1COD' => 'C00002', 'CLICNOM' => 'Bodegas Sur', 'CLI2DEL' => null, 'CLI2COD' => '',
                'CLICPEC' => null, 'CLICEMA' => null, 'CLICTEL' => null, 'CLICDI1' => null, 'CLICCO1' => null, 'CLICPO1' => null,
                'CLICPR1' => null, 'CLIBDF1' => null],
        ]);
        $servicio = fn (string $cod, string $nombre, array $mas = []) => $mas + [
            'DEL3COD' => '', 'SER1COD' => $cod, 'SERCNOM' => $nombre, 'SERCNOI' => null, 'SERCDEW' => null, 'SERBWEB' => 'T',
            'SERBTOM' => null, 'SERBBAJ' => 'F', 'SERCDTO' => null, 'CLI2DEL' => null, 'CLI2COD' => null, 'SERNPRE' => 100,
            'MAT2DEL' => '', 'MAT2COD' => 'AG',
        ];
        $db->table('LABSER')->insert([
            $servicio('S1', 'AGUA-CONS', ['SERCNOI' => 'Agua de consumo', 'SERCDEW' => 'Control analítico completo']),
            $servicio('S2', 'Legionella', ['SERBTOM' => 'F', 'SERNPRE' => 50]),
            $servicio('S3', 'Interno', ['SERBWEB' => 'F']),
            $servicio('S4', 'De otro', ['CLI2DEL' => '', 'CLI2COD' => 'C00009']),
            $servicio('S5', 'Exclusivo', ['CLI2DEL' => '', 'CLI2COD' => 'C00001', 'SERNPRE' => 30, 'MAT2COD' => null]),
            $servicio('S6', 'Antiguo', ['SERBBAJ' => 'T']),
        ]);
        $db->table('LABMAT')->insert(['DEL3COD' => '', 'MAT1COD' => 'AG', 'MATCDES' => 'AGUAS DE CONSUMO']);
        $db->table('LABSYC')->insert(['SER3DEL' => '', 'SER3COD' => 'S1', 'CLI3DEL' => '', 'CLI3COD' => 'C00001', 'SYCNPRE' => 80, 'SYCCDTO' => '10%']);
        $db->table('LABPUM')->insert([
            ['DEL3COD' => '', 'CLI3COD' => 'C00001', 'PUM1COD' => 1, 'PUMCDES' => 'Pozo 1', 'PUMBBAJ' => 'F'],
            ['DEL3COD' => '', 'CLI3COD' => 'C00001', 'PUM1COD' => 2, 'PUMCDES' => 'Grifo viejo', 'PUMBBAJ' => 'T'],
        ]);
        $campo = fn (int $cod, string $nombre, string $tdd, array $mas = []) => $mas + [
            'DEL3COD' => '', 'AUT1COD' => $cod, 'AUTCNOM' => $nombre, 'AUTCTIP' => 'O', 'AUTCTDD' => $tdd, 'AUTCFOR' => null,
            'AUTBWEB' => 'T', 'AUTBOBL' => 'F', 'AUTBBAJ' => 'F', 'AUTBCAT' => 'F', 'AUTCPRE' => null, 'AUTNORD' => $cod,
        ];
        $db->table('LABAUT')->insert([
            $campo(1, '', 'X', ['AUTCFOR' => 'OPECTEM']),
            $campo(2, 'Origen del agua', 'S', ['AUTCFOR' => 'Red;Pozo', 'AUTBOBL' => 'T']),
            $campo(3, 'Nota interna', 'T', ['AUTBWEB' => 'F']),
            $campo(4, '', 'X', ['AUTCFOR' => 'OPEDELA']),
            $campo(5, 'Volumen', 'N', ['AUTCPRE' => '=1+1']),
        ]);
        $db->table('LABAYS')->insert(['AUT3DEL' => '', 'AUT3COD' => 2, 'SER3DEL' => '', 'SER3COD' => 'S1']);
        $db->table('LABTEM')->insert([['TEMCVAL' => 'Refrigerada'], ['TEMCVAL' => 'Ambiente']]);
        $db->table('IDICAD')->insert([
            ['CAD1COD' => 'CAM_LABOPEOPECTEM', 'IDI3COD' => 1, 'CADCDES' => 'Temperatura'],
            ['CAD1COD' => 'CAM_LABOPEOPEDELA', 'IDI3COD' => 1, 'CADCDES' => 'Fecha de elaboración'],
        ]);

        // Solicitudes existentes (serie vacía)
        $solicitud = fn (int $cod, string $estado, string $cli, array $mas = []) => $mas + [
            'DEL3COD' => '', 'SOL1SER' => '', 'SOL1COD' => $cod, 'SOLTFEC' => "2026-11-0{$cod} 10:00:00", 'SOLCORI' => 'W',
            'SOLCEST' => $estado, 'SOLCDES' => "Solicitud {$cod}", 'SOLCREF' => null, 'SOLCMOT' => null, 'SOLCDST' => null,
            'SOLCNOI' => 'Nota del laboratorio', 'CLI2DEL' => '', 'CLI2COD' => $cli, 'USU2DEL' => '', 'USU2COD' => 'cliente1',
        ];
        $db->table('LABSOL')->insert([
            $solicitud(1, 'P', 'C00001', ['SOLCREF' => 'REF-1']),
            $solicitud(2, 'A', 'C00001', ['SOLCDST' => 'O']),
            $solicitud(3, 'R', 'C00001', ['SOLCMOT' => 'No hacemos ese análisis']),
            $solicitud(4, 'P', 'C00002'),
        ]);
        foreach ([1, 2, 4] as $cod) {
            $db->table('LABLSO')->insert(['SOL3DEL' => '', 'SOL3SER' => '', 'SOL3COD' => $cod, 'LSO1COD' => 1, 'LSOCTIP' => 'S',
                'SER2DEL' => '', 'SER2COD' => 'S1', 'LSOCDES' => 'Agua de consumo', 'LSONCAN' => 1, 'LSONPRE' => 80, 'LSOCDTO' => '10%']);
            $db->table('LABSOM')->insert(['SOL3DEL' => '', 'SOL3SER' => '', 'SOL3COD' => $cod, 'SOM1COD' => 1, 'LSO2COD' => 1,
                'SOMCIDE' => "Muestra {$cod}", 'SOMBDES' => 'F', 'PUM2COD' => 1,
                'OPE2DEL' => $cod === 2 ? '' : null, 'OPE2SER' => $cod === 2 ? 'A' : null, 'OPE2COD' => $cod === 2 ? 7 : null]);
        }
        $db->table('LABSMA')->insert(['SOL3DEL' => '', 'SOL3SER' => '', 'SOL3COD' => 1, 'SOM3COD' => 1, 'AUT3DEL' => '', 'AUT3COD' => 2, 'SMACVAL' => 'Pozo']);
        $db->table('LABOPE')->insert(['DEL3COD' => '', 'OPE1SER' => 'A', 'OPE1COD' => 7, 'OPENEST' => 6, 'OPEBANU' => 'F']);
    }
}
