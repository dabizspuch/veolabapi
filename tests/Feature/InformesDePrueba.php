<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas de Informes de Veolab mínimas y datos de prueba (cliente C00001):
 *   1 Enviada con informe 11 visible y PDF, resultados con marca
 *   2 Finalizada con informe 12 no visible
 *   3 Anulada; 4 Registrada (fuera del rango); 5 de otro cliente (informe 15)
 */
trait InformesDePrueba
{
    private const PDF = "%PDF-1.4
prueba de informe
%%EOF";

    protected function crearTablasInformes(): void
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
            'SINCLI' => ['s' => ['DEL3COD', 'CLI1COD', 'CLICNOM', 'CLI2DEL', 'CLI2COD'], 'i' => []],
            'LABMAT' => ['s' => ['DEL3COD', 'MAT1COD', 'MATCDES'], 'i' => []],
            'LABTIO' => ['s' => ['DEL3COD', 'TIO1COD', 'TIOCNOM'], 'i' => []],
            'LABSER' => ['s' => ['DEL3COD', 'SER1COD', 'SERCNOM', 'SERCNOI'], 'i' => []],
            'LABOYS' => ['s' => ['OPE3DEL', 'OPE3SER', 'SER3DEL', 'SER3COD'], 'i' => ['OPE3COD']],
            'LABOYE' => ['s' => ['OPE3DEL', 'OPE3SER', 'EMP3DEL'], 'i' => ['OPE3COD', 'EMP3COD']],
            'LABOYD' => ['s' => ['OPE3DEL', 'OPE3SER', 'DEP3DEL'], 'i' => ['OPE3COD', 'DEP3COD']],
            'GRHEYC' => ['s' => ['EMP3DEL', 'CAR3DEL'], 'i' => ['EMP3COD', 'CAR3COD']],
            'GRHCAR' => ['s' => ['DEL3COD', 'DEP2DEL'], 'i' => ['CAR1COD', 'DEP2COD']],
            'GRHCLI' => ['s' => ['EMP3DEL', 'CLI3DEL', 'CLI3COD'], 'i' => ['EMP3COD']],
            'LABIYO' => ['s' => ['OPE3DEL', 'OPE3SER', 'INF3DEL', 'INF3SER', 'IYOBHIS'], 'i' => ['OPE3COD', 'INF3COD']],
            'LABINF' => [
                's' => ['DEL3COD', 'INF1SER', 'INFCVAL', 'INFBVIS', 'INFBSUS', 'INFBVIC', 'INFBACR'], 'i' => ['INF1COD'],
                'd' => ['INFDCRE', 'INFDENV'],
            ],
            'DOCFAT' => [
                's' => ['DEL3COD', 'DIR2DEL', 'INF2SER', 'FATCNOM', 'FATCNOC', 'FATCTIP', 'FATBZIP'],
                'i' => ['FAT1COD', 'DIR2COD', 'INF2COD', 'VER2COD'],
            ],
            'DOCBLO' => ['s' => ['DEL3COD', 'BLOLCON'], 'i' => ['BLO1COD', 'FAT3COD', 'VER3COD', 'BLONTAM']],
            'LABRES' => [
                's' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'RESCNOM', 'RESCNOI', 'RESCPAR', 'RESCCAS', 'RESCUNI',
                    'RESCMEA', 'RESCMET', 'RESCNOR', 'RESCLIM', 'RESCINC', 'RESCOBS', 'SEC2DEL', 'SEC2COD'],
                'i' => ['OPE3COD', 'RESNORD'], 'd' => ['RESDACR'],
            ],
            'LABSEC' => ['s' => ['DEL3COD', 'SEC1COD', 'SECCDES'], 'i' => ['SECNORD']],
            'LABCON' => ['s' => ['CONBDSE'], 'i' => ['CON1COD']],
            'LABCOR' => [
                's' => ['OPE3DEL', 'OPE3SER', 'TEC3DEL', 'TEC3COD', 'CORCVAL', 'CORCTIT', 'CORCTI2', 'CORCTI3', 'CORBINF', 'CORBACT',
                    'MAR2DEL', 'MAR2COD'],
                'i' => ['OPE3COD', 'COR1COD'],
            ],
            'LABMAR' => ['s' => ['DEL3COD', 'MAR1COD', 'MARCDES', 'MARCSUS', 'MARCESF'], 'i' => ['MARNTAF', 'MARNCOF', 'MARNCOB']],
            'ACCNOT' => [
                's' => ['DEL3COD', 'NOTCTIP', 'NOTCAVI', 'USU2DEL', 'USU2COD', 'OPE2DEL', 'OPE2SER'], 'i' => ['NOT1COD', 'OPE2COD'],
                'd' => ['NOTTFEC'],
            ],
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
        // Sin cliente principal; los tests de subclientes hacen a C00002 subcliente de C00001
        $db->table('SINCLI')->insert([
            ['DEL3COD' => '', 'CLI1COD' => 'C00001', 'CLICNOM' => 'Aguas del Norte', 'CLI2DEL' => '', 'CLI2COD' => ''],
            ['DEL3COD' => '', 'CLI1COD' => 'C00002', 'CLICNOM' => 'Bodegas Sur', 'CLI2DEL' => '', 'CLI2COD' => ''],
        ]);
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
            ['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 11, 'INFCVAL' => 'V', 'INFBVIS' => 'T', 'INFBSUS' => 'F', 'INFBVIC' => 'F', 'INFBACR' => 'T',
                'INFDCRE' => '2026-11-09 00:00:00', 'INFDENV' => '2026-11-10 00:00:00'],
            ['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 12, 'INFCVAL' => 'N', 'INFBVIS' => 'F', 'INFBSUS' => 'F', 'INFBVIC' => 'F', 'INFBACR' => 'T',
                'INFDCRE' => '2026-11-09 00:00:00', 'INFDENV' => null],
            ['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 15, 'INFCVAL' => 'V', 'INFBVIS' => 'T', 'INFBSUS' => 'F', 'INFBVIC' => 'F', 'INFBACR' => 'F',
                'INFDCRE' => '2026-11-09 00:00:00', 'INFDENV' => null],
            // Sustituido por el 11
            ['DEL3COD' => '', 'INF1SER' => '', 'INF1COD' => 10, 'INFCVAL' => 'V', 'INFBVIS' => 'T', 'INFBSUS' => 'T', 'INFBVIC' => 'F', 'INFBACR' => 'T',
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
            'DEL3COD' => '', 'MAR1COD' => 'X', 'MARCDES' => 'Fuera de límite', 'MARCSUS' => '', 'MARNTAF' => 10, 'MARNCOF' => 255, 'MARNCOB' => -1, 'MARCESF' => 'R',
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
}
