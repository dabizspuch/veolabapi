<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Conexión 'dynamic' a la base de datos de un laboratorio (el nombre de la
 * BD es users.name). La usan el token del laboratorio (SetClientDatabase) y
 * las sesiones de Veolab Web (WebSesion).
 */
class VeolabTenant
{
    /** Solo para los tests: sustituye la conexión real (recibe el nombre de la BD). */
    public static ?Closure $conector = null;

    /**
     * Apunta 'dynamic' a la BD del laboratorio a partir de la conexión 'mysql'
     * base, cambiando solo el nombre de la BD. Usa config() y no env() para
     * que funcione con la configuración cacheada. Lanza la excepción de PDO
     * si no puede conectar.
     */
    public static function conectar(string $database): void
    {
        if (static::$conector) {
            (static::$conector)($database);

            return;
        }

        // Si 'dynamic' ya apunta a esa base y responde, se aprovecha: las tareas que recorren las
        // cuentas de un laboratorio (veolab:web-avisos) abrían una conexión nueva por cada cuenta.
        // Con una transacción abierta se reconecta, para no heredarla
        if (config('database.connections.dynamic.database') === $database) {
            try {
                if (DB::connection('dynamic')->transactionLevel() === 0) {
                    DB::connection('dynamic')->select('SELECT 1');

                    return;
                }
            } catch (\Throwable $e) {
                // Conexión caída o sin abrir: se abre de nuevo
            }
        }

        config([
            'database.connections.dynamic' => array_merge(
                config('database.connections.mysql'),
                ['database' => $database]
            ),
        ]);
        DB::purge('dynamic');
        DB::reconnect('dynamic');
        DB::connection('dynamic')->getPdo();
    }
}
