<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Conexiones de Veolab Web en ACCCNX, como Licencias.bas de Veolab 3: cada
 * usuario que no es cliente con alguna conexión activa (escritorio, web o
 * aplicación de campo) consume una licencia; la misma persona cuenta una vez.
 * Una conexión sin latido en LIC_MINUTOS_CADUCIDAD deja de contar.
 *
 * Trabaja sobre la conexión 'dynamic' (BD del laboratorio). En bases
 * anteriores a la 3.0 no hay ACCCNX y no se registra nada.
 */
class VeolabConnections
{
    public const ORIGEN_WEB = 'W';

    /** LIC_MINUTOS_CADUCIDAD: sin latido en estos minutos, la conexión deja de consumir licencia. */
    public const MINUTOS_CADUCIDAD = 10;

    /** Cada cuánto se anota el latido como mucho (no en cada petición). */
    public const SEGUNDOS_LATIDO = 60;

    /** Solo para los tests: número de licencias del laboratorio (recibe el nombre de la BD). */
    public static ?\Closure $licencias = null;

    /** ¿Tiene la BD la tabla ACCCNX? Caché por BD durante la petición. */
    private static array $tabla = [];

    /** Olvida la caché de tablas (tests). */
    public static function reiniciar(): void
    {
        self::$tabla = [];
    }

    public static function disponible(string $database): bool
    {
        return self::$tabla[$database] ??= Schema::connection('dynamic')->hasTable('ACCCNX');
    }

    /**
     * LIC_AbrirConexion para la web: registra la conexión del usuario y devuelve
     * su CNX1COD; null si no quedan licencias. 0 si la BD no tiene ACCCNX.
     * Si el usuario ya tiene otra conexión activa (escritorio, web o campo) no
     * consume otra licencia. Los clientes no consumen. Con licencia ilegible
     * no se limita (no se puede saber cuántas hay), pero se registra.
     */
    public static function abrir(string $database, object $usuario, string $equipo, string $token): ?int
    {
        if (! self::disponible($database)) {
            return 0;
        }
        $db = DB::connection('dynamic');

        return $db->transaction(function () use ($db, $database, $usuario, $equipo, $token) {
            $ahora = self::ahora();
            // Bloquea la fila de parámetros, como BloquearRecuento: dos entradas a la vez no pasan de la última licencia libre
            $db->table('ACCPAR')->where('PAR1COD', 1)->lockForUpdate()->value('PAR1COD');

            if ((int) $usuario->USUNTIP !== 1) {
                $propias = $db->table('ACCCNX')
                    ->where('USU2DEL', $usuario->DEL3COD)->where('USU2COD', $usuario->USU1COD)
                    ->where('CNXTACT', '>=', self::limite($ahora))->count();
                $limite = self::$licencias ? (self::$licencias)($database) : VeolabLicense::users('dynamic', $database);
                if ($propias === 0 && $limite !== null && self::enUso($ahora) >= $limite) {
                    return null;
                }
            }

            $id = self::insertar($usuario, $equipo, $token, $ahora);
            // Las que quedaron abiertas tras un cierre anómalo se conservan un día, como en el escritorio
            $db->table('ACCCNX')->where('CNXTACT', '<', now()->subDay()->format('Y-m-d H:i:s'))->delete();

            return $id;
        });
    }

    /**
     * LIC_LatidoConexion: marca la actividad. Si la fila ya no está y el último
     * latido es de hace más de MINUTOS_CADUCIDAD (sesión dormida), se registra de
     * nuevo sin comprobar el límite (las licencias solo se limitan al entrar) y
     * devuelve el código nuevo. Si no está y el latido era reciente, un
     * administrador la ha liberado: devuelve null y hay que cerrar la sesión.
     */
    public static function latido(string $database, int $id, string $ultimoLatido, object $usuario, string $equipo, string $token): ?int
    {
        if (! self::disponible($database) || $id === 0) {
            return $id;
        }
        $db = DB::connection('dynamic');
        $ahora = self::ahora();

        // Se mira si existe, no cuántas filas cambia el UPDATE: MySQL solo cuenta las que cambian,
        // y dos peticiones en el mismo segundo anotan la misma hora. La segunda «no cambiaba nada»,
        // parecía liberada por un administrador y cerraba la sesión.
        $conexion = $db->table('ACCCNX')->where('CNX1COD', $id);
        if ($conexion->exists()) {
            $conexion->update(['CNXTACT' => $ahora]);

            return $id;
        }
        if ($ultimoLatido >= self::limite($ahora)) {
            return null;
        }

        return $db->transaction(fn () => self::insertar($usuario, $equipo, $token, $ahora));
    }

    /** LIC_CerrarConexion. */
    public static function cerrar(string $database, int $id): void
    {
        if ($id > 0 && self::disponible($database)) {
            DB::connection('dynamic')->table('ACCCNX')->where('CNX1COD', $id)->delete();
        }
    }

    /** LIC_LicenciasEnUso: usuarios distintos, que no son clientes, con alguna conexión activa. */
    public static function enUso(string $ahora): int
    {
        $db = DB::connection('dynamic');
        $usuarios = $db->table('ACCCNX')
            ->join('ACCUSU', function ($j) {
                $j->on('ACCCNX.USU2DEL', '=', 'ACCUSU.DEL3COD')->on('ACCCNX.USU2COD', '=', 'ACCUSU.USU1COD');
            })
            ->where('ACCCNX.CNXTACT', '>=', self::limite($ahora))
            ->where(fn ($q) => $q->whereNull('ACCUSU.USUNTIP')->orWhere('ACCUSU.USUNTIP', '<>', 1))
            ->select('ACCCNX.USU2DEL', 'ACCCNX.USU2COD')->distinct();

        return $db->query()->fromSub($usuarios, 'CNX')->count();
    }

    /** Hora local del servidor, como DBS_ObtenFechaServidor (UTC + zona horaria del equipo). */
    public static function ahora(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    private static function limite(string $ahora): string
    {
        return \Illuminate\Support\Carbon::parse($ahora)->subMinutes(self::MINUTOS_CADUCIDAD)->format('Y-m-d H:i:s');
    }

    private static function insertar(object $usuario, string $equipo, string $token, string $ahora): int
    {
        $id = VeolabCodes::next('ACCCNX', '', '');
        DB::connection('dynamic')->table('ACCCNX')->insert([
            'CNX1COD' => $id,
            'USU2DEL' => $usuario->DEL3COD,
            'USU2COD' => $usuario->USU1COD,
            'CNXCORI' => self::ORIGEN_WEB,
            'CNXCEQU' => mb_substr($equipo, 0, 255),
            'CNXTINI' => $ahora,
            'CNXTACT' => $ahora,
            'CNXCTOK' => mb_substr($token, 0, 100),
        ]);

        return $id;
    }
}
