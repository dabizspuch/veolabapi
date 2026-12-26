<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\VeolabEsquema;
use App\Support\VeolabTenant;
use App\Support\VeolabTienda;
use App\Support\VeolabVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Datos de prueba de la tienda de Veolab Web en la base de un laboratorio de pruebas: varios
 * análisis del catálogo pasan a tener tres opciones (Estándar, Prioritario…, cada una un
 * servicio), bonos o las dos cosas, y los bonos caducan a los 24 meses.
 *
 * Mientras Veolab no traiga esos campos, --estructura los crea en la base (LABSER.SERCOPT,
 * LABCON.CONNBCA y la tabla LABSYB): solo para bases de pruebas. --borrar quita los datos de
 * prueba (no la estructura).
 */
class TiendaPruebas extends Command
{
    protected $signature = 'veolab:tienda-pruebas
        {bd : Nombre de la BD del laboratorio (de pruebas)}
        {--servicio= : Código de un análisis concreto que preparar; sin indicar, varios del catálogo (aguas, piscinas, alimentos, superficies y aves)}
        {--estructura : Crea en la base los campos que falten (LABSER.SERCOPT, LABCON.CONNBCA, tabla LABSYB)}
        {--borrar : Quita los datos de prueba en lugar de crearlos}';

    protected $description = 'Crea o quita variantes y bonos de prueba en la tienda de un laboratorio de pruebas';

    /** Opciones que se añaden al análisis elegido: sufijo del código, nombre, precio (× el suyo) y plazo. */
    private const VARIANTES = [
        ['-WP', 'Premium', 1.5, 'Resultados en 3 días laborables.'],
        ['-WX', 'Exprés', 2.0, 'Resultados en 24 horas.'],
    ];

    /** Las de aguas, alimentos y superficies: un cultivo no se puede acortar, así que no prometen plazo. */
    private const VARIANTES_CULTIVO = [
        ['-WP', 'Prioritario', 1.25, 'El análisis empieza el mismo día en que llega la muestra.'],
        ['-WX', 'Con interpretación', 1.5, 'Incluye la interpretación de los resultados y las medidas recomendadas.'],
    ];

    /**
     * Análisis que se preparan (el primero del catálogo cuyo nombre contenga el texto), para que se
     * vean los tres casos: con opciones y bonos, solo con bonos y solo con opciones.
     */
    private const PLAN = [
        ['legionella en agua caliente', true, true, self::VARIANTES_CULTIVO],
        ['agua de consumo: análisis de control', true, true, self::VARIANTES_CULTIVO],
        ['comidas preparadas', true, true, self::VARIANTES_CULTIVO],
        ['criterios microbiológicos', true, false, self::VARIANTES_CULTIVO],
        ['control periódico del vaso', false, true],
        ['control de higiene', false, true],
        ['sexado', true, true],
        ['psitacosis', true, true],
        ['circovirus', true, true],
        ['poliomavirus', true, true],
        ['panel completo', false, true],
        ['perfil de cr', false, true],
        ['paternidad', true, false],
    ];

    /** Bonos de cada opción: muestras y descuento. */
    private const BONOS = [[10, '10%'], [25, '15%'], [50, '20%'], [100, '25%']];

    private const MESES = 24;

    public function handle(): int
    {
        $bd = (string) $this->argument('bd');
        $laboratorio = User::where('name', $bd)->first();
        if (! $laboratorio || (string) $laboratorio->tienda === '') {
            $this->error("No existe el laboratorio {$bd} o no tiene tienda (veolab:web-tienda)");

            return 1;
        }
        VeolabTenant::conectar($bd);
        $db = DB::connection('dynamic');

        if (! $this->estructura()) {
            return 1;
        }

        $delegacion = VeolabTienda::delegacion($laboratorio);
        $plan = $this->option('servicio') !== null ? [[null, true, true]] : self::PLAN;
        $hechos = [];
        foreach ($plan as $previsto) {
            [$patron, $variantes, $bonos] = $previsto;
            $opciones = $previsto[3] ?? self::VARIANTES;
            $base = $db->table('LABSER')->where('SERBWEB', 'T')->where(fn ($w) => $w->whereNull('SERBBAJ')->orWhere('SERBBAJ', '<>', 'T'))
                ->when($delegacion !== '', fn ($q) => $q->whereIn('DEL3COD', ['', $delegacion]))
                ->when($patron === null, fn ($q) => $q->where('SER1COD', (string) $this->option('servicio')),
                    fn ($q) => $q->where(fn ($w) => $w->where('SERCNOM', 'like', "%{$patron}%")->orWhere('SERCNOI', 'like', "%{$patron}%")))
                ->where(fn ($w) => $w->whereNull('CLI2COD')->orWhere('CLI2COD', ''))     // Los exclusivos de un cliente no salen en la tienda
                ->where('SER1COD', 'not like', '%-WP')->where('SER1COD', 'not like', '%-WX')
                ->orderBy('SER1COD')->get()
                // «Perfil de cría: sexado, psitacosis…» también contiene el texto: antes, el que empieza por él
                ->sortBy(fn ($f) => $patron !== null && mb_stripos((string) $f->SERCNOM, $patron) === 0 ? 0 : 1)->first();
            if (! $base || isset($hechos[$base->DEL3COD.'|'.$base->SER1COD])) {
                continue;
            }
            $del = (string) $base->DEL3COD;
            $codigos = array_map(fn ($v) => mb_substr((string) $base->SER1COD, 0, 17).$v[0], $opciones);
            $nombre = trim((string) ($base->SERCNOI ?? '')) ?: (string) $base->SERCNOM;
            $precio = (float) $base->SERNPRE;

            // Siempre se parte de cero: se puede repetir sin duplicar nada
            $db->transaction(function () use ($db, $base, $del, $codigos, $nombre, $precio, $variantes, $bonos, $opciones) {
                $db->table('LABSYB')->where('SER3DEL', $del)->whereIn('SER3COD', [(string) $base->SER1COD, ...$codigos])->delete();
                $db->table('LABSER')->where('DEL3COD', $del)->whereIn('SER1COD', $codigos)
                    ->whereIn('SERCOPT', array_merge(array_column(self::VARIANTES, 1), array_column(self::VARIANTES_CULTIVO, 1)))->delete();
                $this->copiar($db, $del, null, $codigos);
                $db->table('LABSER')->where('DEL3COD', $del)->where('SER1COD', (string) $base->SER1COD)->update(['SERCOPT' => null]);
                if ($this->option('borrar')) {
                    return;
                }
                if ($variantes) {
                    $db->table('LABSER')->where('DEL3COD', $del)->where('SER1COD', (string) $base->SER1COD)
                        ->update(['SERCNOI' => mb_substr($nombre, 0, 100), 'SERCOPT' => 'Estándar']);
                    foreach ($opciones as $i => [, $opcion, $factor, $plazo]) {
                        $db->table('LABSER')->insert(array_merge((array) $base, [
                            'SER1COD' => $codigos[$i],
                            'SERCNOM' => mb_substr((string) $base->SERCNOM, 0, 100 - mb_strlen($opcion) - 3).' ('.$opcion.')',
                            'SERCNOI' => mb_substr($nombre, 0, 100),
                            'SERCOPT' => $opcion,
                            'SERNPRE' => round($precio * $factor, 2),
                            'SERCDEW' => trim(((string) ($base->SERCDEW ?? '')).' '.$plazo),
                        ]));
                    }
                    $this->copiar($db, $del, (string) $base->SER1COD, $codigos);
                }
                if ($bonos) {
                    foreach ($variantes ? [(string) $base->SER1COD, ...$codigos] : [(string) $base->SER1COD] as $codigo) {
                        foreach (self::BONOS as [$muestras, $descuento]) {
                            $db->table('LABSYB')->insert(['SER3DEL' => $del, 'SER3COD' => $codigo, 'SYB1CAN' => $muestras, 'SYBCDTO' => $descuento]);
                        }
                    }
                }
            });
            $hechos[$base->DEL3COD.'|'.$base->SER1COD] = '«'.$nombre.'»: '.implode(' y ', array_filter([$variantes ? 'opciones' : '', $bonos ? 'bonos' : '']));
        }
        if ($hechos === []) {
            $this->error('No encuentro en el catálogo de la web ningún análisis que preparar: indícalo con --servicio=<código>');

            return 1;
        }
        if ($this->option('borrar')) {
            $this->info('Quitados las opciones y los bonos de prueba de '.count($hechos)." análisis en {$bd}");

            return 0;
        }
        $db->table('LABCON')->where('CON1COD', 1)->update(['CONNBCA' => self::MESES]);

        $this->info('Opciones y bonos (10, 25, 50 y 100 muestras, válidos '.self::MESES.' meses) de prueba:');
        array_map(fn ($linea) => $this->line('  '.$linea), array_values($hechos));
        $this->line('Míralo en /tienda/'.$laboratorio->tienda.'. Para quitarlo: la misma orden con --borrar');

        return 0;
    }

    /**
     * Los parámetros (LABSYT) y los campos que se piden (LABAYS) de las opciones: los del análisis
     * de partida. Sin $origen solo se quitan los que tuvieran.
     */
    private function copiar($db, string $del, ?string $origen, array $codigos): void
    {
        foreach (['LABSYT' => 'DEL3SER', 'LABAYS' => 'SER3DEL'] as $tabla => $delegacion) {
            if (! Schema::connection('dynamic')->hasTable($tabla)) {
                continue;
            }
            $db->table($tabla)->where($delegacion, $del)->whereIn('SER3COD', $codigos)->delete();
            $filas = $origen === null ? [] : $db->table($tabla)->where($delegacion, $del)->where('SER3COD', $origen)->get();
            foreach ($filas as $fila) {
                foreach ($codigos as $codigo) {
                    $db->table($tabla)->insert(array_merge((array) $fila, ['SER3COD' => $codigo]));
                }
            }
        }
    }

    /** Comprueba que la base tiene los campos de variantes y bonos; con --estructura, los crea. */
    private function estructura(): bool
    {
        $esquema = Schema::connection('dynamic');
        $falta = array_keys(array_filter([
            'ALTER TABLE LABSER ADD SERCOPT varchar(50) DEFAULT NULL' => ! $esquema->hasColumn('LABSER', 'SERCOPT'),
            'ALTER TABLE LABCON ADD CONNBCA int DEFAULT NULL' => ! $esquema->hasColumn('LABCON', 'CONNBCA'),
            'CREATE TABLE LABSYB (SER3DEL varchar(10) NOT NULL, SER3COD varchar(20) NOT NULL, SYB1CAN int NOT NULL, '
                .'SYBCDTO varchar(15) DEFAULT NULL, PRIMARY KEY (SER3DEL, SER3COD, SYB1CAN))' => ! $esquema->hasTable('LABSYB'),
        ]));
        if (! $esquema->hasTable('LABBON')) {
            $this->error('La base no tiene la tabla de bonos (LABBON): necesita Veolab 3 con Solicitudes');

            return false;
        }
        if ($falta !== [] && ! $this->option('estructura')) {
            $this->error('A la base le faltan los campos de variantes y bonos. En una base de pruebas, repite la orden con --estructura para crearlos:');
            array_map(fn ($sql) => $this->line('  '.$sql), $falta);

            return false;
        }
        foreach ($falta as $sql) {
            try {
                DB::connection('dynamic')->statement($sql);
                $this->line('Creado: '.$sql);
            } catch (\Throwable $e) {
                $this->error('No se ha podido ejecutar (¿permisos del usuario de la API?): '.$sql);
                $this->line($e->getMessage());

                return false;
            }
        }
        // Lo que la API recordaba de la estructura de esta base ya no vale
        $prefijo = 'veolab.esquema.'.DB::connection('dynamic')->getDatabaseName().'.v'.VeolabVersion::current('dynamic').'.';
        foreach (['c.LABSER.SERCOPT', 'c.LABCON.CONNBCA', 't.LABSYB', 't.LABBON'] as $que) {
            Cache::forget($prefijo.$que);
        }
        VeolabEsquema::olvidar();

        return true;
    }
}
