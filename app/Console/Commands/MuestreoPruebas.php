<?php

namespace App\Console\Commands;

use App\Http\Controllers\OperacionController;
use App\Http\Controllers\PlanificacionController;
use App\Models\User;
use App\Support\VeolabAudit;
use App\Support\VeolabCollections;
use App\Support\VeolabEsquema;
use App\Support\VeolabTenant;
use App\Support\VeolabVersion;
use Illuminate\Console\Command;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Datos de prueba del muestreo de Veolab Web para el muestreador (la ficha de empleado) de un
 * usuario de Veolab: muestras previstas de hoy, de los dos días siguientes y atrasadas, unas en
 * recogidas y otras sueltas. Se crean con las mismas reglas que la API (planificaciones de fecha
 * única y recogidas) y llevan «Prueba de muestreo» en la referencia de la planificación y en las
 * observaciones de la recogida, para quitarlas con --borrar.
 */
class MuestreoPruebas extends Command
{
    protected $signature = 'veolab:muestreo-pruebas
        {bd : Nombre de la BD del laboratorio}
        {usuario : Usuario de Veolab del muestreador, «delegacion.codigo» o «codigo»}
        {--borrar : Quita los datos de prueba (y las tomas hechas en ellos) en lugar de crearlos}';

    protected $description = 'Crea o quita muestras previstas y recogidas de prueba para el muestreador de un usuario';

    private const MARCA = 'Prueba de muestreo';

    private const ACTOR = 'Veolab Web: datos de prueba';

    /**
     * Lo que se crea: días desde hoy, recogida (su orden en la ruta) o suelta, cliente (1.º, 2.º o
     * 3.º de los elegidos) y las muestras con su hora y descripción.
     */
    private const PLAN = [
        ['dia' => 0, 'orden' => 1, 'cliente' => 0, 'muestras' => [['09:00', 'Agua de consumo · grifo de la cocina'], ['09:30', 'Agua de consumo · depósito']]],
        ['dia' => 0, 'orden' => 2, 'cliente' => 1, 'muestras' => [['11:00', 'Agua de proceso · salida de la depuradora']]],
        ['dia' => 0, 'orden' => null, 'cliente' => 2, 'muestras' => [['13:00', 'Superficie · mesa de trabajo']]],
        ['dia' => 1, 'orden' => 1, 'cliente' => 0, 'muestras' => [['09:00', 'Agua de consumo · grifo del vestuario'], ['09:15', 'Hielo · máquina de la barra']]],
        ['dia' => 2, 'orden' => null, 'cliente' => 1, 'muestras' => [['10:00', 'Agua residual · arqueta final']]],
        ['dia' => -2, 'orden' => null, 'cliente' => 2, 'muestras' => [['12:00', 'Superficie · cámara frigorífica']]],
        ['dia' => -5, 'orden' => 1, 'cliente' => 1, 'muestras' => [['08:30', 'Agua de proceso · entrada'], ['08:45', 'Agua de proceso · salida']]],
    ];

    public function handle(): int
    {
        $bd = (string) $this->argument('bd');
        if (! User::where('name', $bd)->exists()) {
            $this->error("No existe el laboratorio {$bd}");

            return 1;
        }
        VeolabTenant::conectar($bd);
        VeolabVersion::forget();
        if (! VeolabVersion::isV3()) {
            $this->error('El muestreo de Veolab Web necesita Veolab 3');

            return 1;
        }

        $usuario = (string) $this->argument('usuario');
        [$delegacion, $codigo] = str_contains($usuario, '.') ? explode('.', $usuario, 2) : ['', $usuario];
        $fila = DB::connection('dynamic')->table('ACCUSU')->where('DEL3COD', $delegacion)->where('USU1COD', $codigo)
            ->first(['USUCNOM', 'EMP2DEL', 'EMP2COD']);
        if (! $fila) {
            $this->error("No existe el usuario de Veolab «{$usuario}» en {$bd}");

            return 1;
        }
        if ((int) $fila->EMP2COD <= 0) {
            $this->error("El usuario «{$usuario}» no tiene ficha de empleado: es la que hace de muestreador");

            return 1;
        }
        $empleado = [(string) $fila->EMP2DEL, (int) $fila->EMP2COD];
        $nombre = (string) DB::connection('dynamic')->table('GRHEMP')->where('DEL3COD', $empleado[0])->where('EMP1COD', $empleado[1])->value('EMPCNOM');

        VeolabAudit::actingAs(self::ACTOR);
        try {
            return $this->option('borrar') ? $this->borrar() : $this->crear($delegacion, $empleado, $nombre);
        } finally {
            VeolabAudit::actingAs(null);
        }
    }

    private function crear(string $delegacion, array $empleado, string $nombre): int
    {
        if ($this->planificacionesDePrueba()->isNotEmpty()) {
            $this->error('Ya hay datos de prueba de muestreo en este laboratorio: quítalos antes con --borrar');

            return 1;
        }
        $clientes = $this->clientes($empleado);
        if ($clientes === []) {
            $this->error('No hay clientes para las visitas');

            return 1;
        }
        $servicio = $this->servicio($delegacion);
        $hoy = new \DateTimeImmutable('today');

        $muestras = 0;
        $recogidas = 0;
        foreach (self::PLAN as $visita) {
            $cliente = $clientes[$visita['cliente'] % count($clientes)];
            $dia = $hoy->modify(($visita['dia'] >= 0 ? '+' : '').$visita['dia'].' days')->format('Y-m-d');
            $fechas = [];
            foreach ($visita['muestras'] as [$hora, $descripcion]) {
                $plo = $this->planificacion($delegacion, $empleado, $cliente, $servicio, "{$dia} {$hora}:00", $descripcion);
                $fep = (int) DB::connection('dynamic')->table('LABFEP')->where('PLO3DEL', $delegacion)->where('PLO3COD', $plo)->value('FEP1COD');
                $fechas[] = [$delegacion, $plo, $fep];
                $muestras++;
            }
            if ($visita['orden'] !== null) {
                VeolabCollections::create([
                    'delegacion' => $delegacion, 'fecha' => $dia, 'orden' => $visita['orden'], 'observaciones' => self::MARCA,
                    'empleado_recolector_delegacion' => $empleado[0], 'empleado_recolector_codigo' => $empleado[1],
                ], $fechas, [], self::ACTOR);
                $recogidas++;
            }
            $this->line(sprintf('  %s  %-9s %s (%d)', $dia, $visita['orden'] !== null ? 'recogida' : 'suelta', $cliente['nombre'], count($fechas)));
        }

        $this->info("Creadas {$muestras} muestras previstas, {$recogidas} en recogidas, para {$nombre}.");
        $this->line('Atrasadas: las de hace 2 y 5 días. Para quitarlo todo: --borrar');

        return 0;
    }

    private function borrar(): int
    {
        $db = DB::connection('dynamic');
        $planificaciones = $this->planificacionesDePrueba();
        $recogidas = $db->table('LABRCG')->where('RCGCOBS', self::MARCA)->get(['DEL3COD', 'RCG1SER', 'RCG1COD']);

        // Las tomas hechas en ellas: las operaciones generadas y las nuevas tomas de sus recogidas
        $operaciones = $db->table('LABOPE')
            ->where(function ($q) use ($planificaciones, $recogidas) {
                foreach ($planificaciones as $p) {
                    $q->orWhere(fn ($w) => $w->where('PLO2DEL', $p->DEL3COD)->where('PLO2COD', $p->PLO1COD));
                }
                foreach ($recogidas as $r) {
                    $q->orWhere(fn ($w) => $w->where('RCG2DEL', $r->DEL3COD)->where('RCG2SER', $r->RCG1SER)->where('RCG2COD', $r->RCG1COD));
                }
            })
            ->when($planificaciones->isEmpty() && $recogidas->isEmpty(), fn ($q) => $q->whereRaw('1 = 0'))
            ->get(['DEL3COD', 'OPE1SER', 'OPE1COD']);

        $fallos = 0;
        foreach ($operaciones as $o) {
            $fallos += $this->quitar(OperacionController::class, ['delegacion' => $o->DEL3COD, 'serie' => $o->OPE1SER, 'codigo' => $o->OPE1COD],
                "operación {$o->OPE1SER}/{$o->OPE1COD}");
        }
        foreach ($planificaciones as $p) {
            $fallos += $this->quitar(PlanificacionController::class, ['delegacion' => $p->DEL3COD, 'codigo' => $p->PLO1COD], "planificación {$p->PLO1COD}");
        }
        // Las recogidas sin muestras ya se han ido con sus planificaciones
        foreach ($db->table('LABRCG')->where('RCGCOBS', self::MARCA)->get(['DEL3COD', 'RCG1SER', 'RCG1COD']) as $r) {
            VeolabCollections::deleteIfEmpty((string) $r->DEL3COD, (string) $r->RCG1SER, (int) $r->RCG1COD, self::ACTOR);
        }

        $this->info(sprintf('Quitadas %d planificaciones, %d recogidas y %d operaciones de prueba.',
            $planificaciones->count(), $recogidas->count(), $operaciones->count()));
        if ($fallos > 0) {
            $this->warn("{$fallos} no se han podido quitar: bórralas en Veolab");
        }

        return $fallos > 0 ? 1 : 0;
    }

    private function planificacionesDePrueba()
    {
        return DB::connection('dynamic')->table('LABPLO')->where('PLOCREF', self::MARCA)->get(['DEL3COD', 'PLO1COD']);
    }

    /** Tres clientes en activo: los asociados al empleado si los tiene, mejor con punto de muestreo. */
    private function clientes(array $empleado): array
    {
        $db = DB::connection('dynamic');
        $consulta = $db->table('SINCLI as c')
            ->select('c.DEL3COD', 'c.CLI1COD', 'c.CLICNOM')
            ->selectRaw('(SELECT MIN(p.PUM1COD) FROM LABPUM p WHERE p.DEL3COD = c.DEL3COD AND p.CLI3COD = c.CLI1COD AND (p.PUMBBAJ IS NULL OR p.PUMBBAJ <> \'T\')) AS PUNTO');
        if (VeolabEsquema::tieneColumna('SINCLI', 'CLIBBAJ')) {
            $consulta->where(fn ($w) => $w->whereNull('c.CLIBBAJ')->orWhere('c.CLIBBAJ', '<>', 'T'));
        }
        $asociados = $db->table('GRHCLI')->where('EMP3DEL', $empleado[0])->where('EMP3COD', $empleado[1])->get(['CLI3DEL', 'CLI3COD']);
        if ($asociados->isNotEmpty()) {
            $consulta->where(function ($q) use ($asociados) {
                foreach ($asociados as $a) {
                    $q->orWhere(fn ($w) => $w->where('c.DEL3COD', $a->CLI3DEL)->where('c.CLI1COD', $a->CLI3COD));
                }
            });
        }
        $filas = $consulta->orderByRaw('CASE WHEN (SELECT COUNT(*) FROM LABPUM p WHERE p.DEL3COD = c.DEL3COD AND p.CLI3COD = c.CLI1COD) > 0 THEN 0 ELSE 1 END')
            ->orderBy('c.CLI1COD')->limit(3)->get();

        return $filas->map(fn ($c) => ['delegacion' => (string) $c->DEL3COD, 'codigo' => (string) $c->CLI1COD,
            'nombre' => trim((string) $c->CLICNOM), 'punto' => $c->PUNTO !== null ? (int) $c->PUNTO : null])->all();
    }

    /** Un servicio en activo para que la muestra diga qué se analiza (si no hay, sin servicio). */
    private function servicio(string $delegacion): ?array
    {
        $consulta = DB::connection('dynamic')->table('LABSER')->whereIn('DEL3COD', array_unique(['', $delegacion]));
        if (VeolabEsquema::tieneColumna('LABSER', 'SERBBAJ')) {
            $consulta->where(fn ($w) => $w->whereNull('SERBBAJ')->orWhere('SERBBAJ', '<>', 'T'));
        }
        $fila = $consulta->orderBy('SER1COD')->first(['DEL3COD', 'SER1COD']);

        return $fila ? ['delegacion' => (string) $fila->DEL3COD, 'codigo' => (string) $fila->SER1COD] : null;
    }

    /** Planificación de fecha única, como la crea la API; devuelve su código. */
    private function planificacion(string $delegacion, array $empleado, array $cliente, ?array $servicio, string $cuando, string $descripcion): int
    {
        $cuerpo = [
            'delegacion' => $delegacion,
            'descripcion' => $descripcion,
            'referencia' => self::MARCA,
            'fecha_inicio' => $cuando,
            'tipo' => 'E',
            'cliente_delegacion' => $cliente['delegacion'],
            'cliente_codigo' => $cliente['codigo'],
            'empleado_recolector_delegacion' => $empleado[0],
            'empleado_recolector_codigo' => $empleado[1],
        ];
        if ($cliente['punto'] !== null) {
            $cuerpo['punto_muestreo_codigo'] = $cliente['punto'];
        }
        if ($servicio !== null) {
            $cuerpo['servicios'] = [$servicio];
        }
        $respuesta = app(PlanificacionController::class)->store(
            Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($cuerpo)));
        $json = $respuesta->getData(true);
        if ($respuesta->getStatusCode() >= 300) {
            $errores = isset($json['errors']) ? ': '.implode(' ', array_merge(...array_values($json['errors']))) : '';
            throw new \RuntimeException(($json['message'] ?? 'No se pudo crear la planificación').$errores);
        }

        return (int) $json['data']['codigo'];
    }

    /** Borra con las reglas de la API; 1 si no se pudo. */
    private function quitar(string $controlador, array $claves, string $que): int
    {
        /** @var JsonResponse $respuesta */
        $respuesta = app($controlador)->destroy(Request::create('/?'.http_build_query($claves), 'DELETE'));
        if ($respuesta->getStatusCode() < 300 || $respuesta->getStatusCode() === 404) {
            return 0;
        }
        $this->warn("No se ha podido quitar la {$que}: ".($respuesta->getData(true)['message'] ?? $respuesta->getStatusCode()));

        return 1;
    }
}
