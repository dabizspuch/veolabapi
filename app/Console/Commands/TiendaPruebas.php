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
 * Datos de prueba de la tienda de Veolab Web en la base de un laboratorio de pruebas: un análisis
 * del catálogo pasa a tener tres opciones (Estándar, Premium y Exprés, cada una un servicio) con
 * sus bonos, y los bonos caducan a los 24 meses.
 *
 * Mientras Veolab no traiga esos campos, --estructura los crea en la base (LABSER.SERCOPT,
 * LABCON.CONNBCA y la tabla LABSYB): solo para bases de pruebas. --borrar quita los datos de
 * prueba (no la estructura).
 */
class TiendaPruebas extends Command
{
    protected $signature = 'veolab:tienda-pruebas
        {bd : Nombre de la BD del laboratorio (de pruebas)}
        {--servicio= : Código del análisis que se convierte en variantes; sin indicar, el primero cuyo nombre contenga «sexado»}
        {--estructura : Crea en la base los campos que falten (LABSER.SERCOPT, LABCON.CONNBCA, tabla LABSYB)}
        {--borrar : Quita los datos de prueba en lugar de crearlos}';

    protected $description = 'Crea o quita variantes y bonos de prueba en la tienda de un laboratorio de pruebas';

    /** Opciones que se añaden al análisis elegido: sufijo del código, nombre, precio (× el suyo) y plazo. */
    private const VARIANTES = [
        ['-WP', 'Premium', 1.5, 'Resultados en 3 días laborables.'],
        ['-WX', 'Exprés', 2.0, 'Resultados en 24 horas.'],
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
        $base = $db->table('LABSER')->where('SERBWEB', 'T')->where(fn ($w) => $w->whereNull('SERBBAJ')->orWhere('SERBBAJ', '<>', 'T'))
            ->when($delegacion !== '', fn ($q) => $q->whereIn('DEL3COD', ['', $delegacion]))
            ->when($this->option('servicio') !== null, fn ($q) => $q->where('SER1COD', (string) $this->option('servicio')),
                fn ($q) => $q->where(fn ($w) => $w->where('SERCNOM', 'like', '%sexado%')->orWhere('SERCNOI', 'like', '%sexado%')))
            ->where('SER1COD', 'not like', '%-WP')->where('SER1COD', 'not like', '%-WX')
            ->orderBy('SER1COD')->first();
        if (! $base) {
            $this->error('No encuentro el análisis del catálogo de la web que convertir en variantes: indícalo con --servicio=<código>');

            return 1;
        }
        $del = (string) $base->DEL3COD;
        $codigos = array_map(fn ($v) => mb_substr((string) $base->SER1COD, 0, 17).$v[0], self::VARIANTES);

        // Siempre se parte de cero: se puede repetir sin duplicar nada
        $db->transaction(function () use ($db, $base, $del, $codigos) {
            $db->table('LABSYB')->where('SER3DEL', $del)->whereIn('SER3COD', [(string) $base->SER1COD, ...$codigos])->delete();
            $db->table('LABSER')->where('DEL3COD', $del)->whereIn('SER1COD', $codigos)->whereIn('SERCOPT', array_column(self::VARIANTES, 1))->delete();
            $db->table('LABSER')->where('DEL3COD', $del)->where('SER1COD', (string) $base->SER1COD)->update(['SERCOPT' => null]);
        });
        if ($this->option('borrar')) {
            $this->info("Quitados las variantes y los bonos de prueba de «{$base->SERCNOM}» en {$bd}");

            return 0;
        }

        $nombre = trim((string) ($base->SERCNOI ?? '')) ?: (string) $base->SERCNOM;
        $precio = (float) $base->SERNPRE;
        $db->transaction(function () use ($db, $base, $del, $codigos, $nombre, $precio) {
            $db->table('LABSER')->where('DEL3COD', $del)->where('SER1COD', (string) $base->SER1COD)
                ->update(['SERCNOI' => mb_substr($nombre, 0, 100), 'SERCOPT' => 'Estándar']);
            foreach (self::VARIANTES as $i => [, $opcion, $factor, $plazo]) {
                $db->table('LABSER')->insert(array_merge((array) $base, [
                    'SER1COD' => $codigos[$i],
                    'SERCNOM' => mb_substr((string) $base->SERCNOM, 0, 100 - mb_strlen($opcion) - 3).' ('.$opcion.')',
                    'SERCNOI' => mb_substr($nombre, 0, 100),
                    'SERCOPT' => $opcion,
                    'SERNPRE' => round($precio * $factor, 2),
                    'SERCDEW' => trim(((string) ($base->SERCDEW ?? '')).' '.$plazo),
                ]));
            }
            foreach ([(string) $base->SER1COD, ...$codigos] as $codigo) {
                foreach (self::BONOS as [$muestras, $descuento]) {
                    $db->table('LABSYB')->insert(['SER3DEL' => $del, 'SER3COD' => $codigo, 'SYB1CAN' => $muestras, 'SYBCDTO' => $descuento]);
                }
            }
            $db->table('LABCON')->where('CON1COD', 1)->update(['CONNBCA' => self::MESES]);
        });

        $this->info("«{$nombre}» tiene ahora tres opciones (Estándar, Premium, Exprés) con bonos de 10, 25, 50 y 100 muestras, válidos ".self::MESES.' meses');
        $this->line('Míralo en /tienda/'.$laboratorio->tienda.'. Para quitarlo: la misma orden con --borrar');

        return 0;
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
