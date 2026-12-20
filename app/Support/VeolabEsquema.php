<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ¿Tiene la base del laboratorio tal tabla, columna o índice? Las versiones de Veolab (2.x, 3.0,
 * 3.1) se distinguen por su estructura, y comprobarla en cada petición cuesta una consulta al
 * esquema cada vez (con PHP-FPM una caché `static` solo dura la petición).
 *
 * Se guarda en la caché de la aplicación por base de datos y versión (ACCPAR.PARCVBD): lo que existe,
 * un día; lo que no, una hora. Al convertir la base a otra versión (o restaurar una copia anterior)
 * cambia la clave y se vuelve a mirar en el acto; las horas solo cubren cambios de estructura sin
 * cambio de versión (bases de desarrollo, scripts a mano). Dentro de
 * la petición se recuerda en memoria (Cache::memo), sin volver a la caché.
 */
class VeolabEsquema
{
    private const SEGUNDOS_SI = 86400;

    private const SEGUNDOS_NO = 3600;

    /** Claves usadas en este proceso, para olvidarlas (tests). */
    private static array $claves = [];

    public static function tieneTabla(string $tabla, string $conexion = 'dynamic'): bool
    {
        return self::recordar($conexion, "t.{$tabla}", fn () => Schema::connection($conexion)->hasTable($tabla));
    }

    public static function tieneColumna(string $tabla, string $columna, string $conexion = 'dynamic'): bool
    {
        return self::recordar($conexion, "c.{$tabla}.{$columna}", fn () => Schema::connection($conexion)->hasColumn($tabla, $columna));
    }

    public static function tieneIndice(string $tabla, string $indice, string $conexion = 'dynamic'): bool
    {
        return self::recordar($conexion, "i.{$tabla}.{$indice}", fn () => Schema::connection($conexion)->hasIndex($tabla, $indice));
    }

    /** Olvida lo recordado (tests que cambian la estructura de la base). */
    public static function olvidar(): void
    {
        foreach (array_keys(self::$claves) as $clave) {
            Cache::memo()->forget($clave);
        }
        self::$claves = [];
    }

    private static function recordar(string $conexion, string $que, \Closure $comprobar): bool
    {
        // Con la versión de la base (ACCPAR.PARCVBD) en la clave: al convertirla a otra versión, o al
        // restaurar una copia anterior, lo recordado deja de valer en el acto. VeolabVersion no usa
        // VeolabEsquema (no hay recursión) y ya lee la versión una vez por petición.
        $clave = 'veolab.esquema.'.DB::connection($conexion)->getDatabaseName().'.v'.VeolabVersion::current($conexion).'.'.$que;
        self::$claves[$clave] = true;
        $cache = Cache::memo();
        $valor = $cache->get($clave);
        if ($valor === null) {
            $valor = $comprobar() ? 1 : 0;
            $cache->put($clave, $valor, $valor === 1 ? self::SEGUNDOS_SI : self::SEGUNDOS_NO);
        }

        return (int) $valor === 1;
    }
}
