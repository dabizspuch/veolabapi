<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vista de un listado de Veolab Web personalizada por el usuario, guardada en
 * ACCUYV como las de las ventanas de Veolab, pero con su propio nombre de
 * ventana (WEB_<listado>) porque los campos y los anchos no coinciden con los
 * del escritorio. Veolab solo reescribe al cerrar sesión las ventanas que ha
 * abierto, así que estas filas no le afectan.
 *
 *  - WEB_<listado>:          UYVCCAM = columnas («a;b;c»), UYVCBUS = panel de
 *                            filtros abierto ('T') o cerrado ('F')
 *  - WEB_<listado>_FILTROS:  UYVCCAM = filtros que muestra, UYVCBUS = orden
 *                            («campo:asc»), como el sufijo _FILTROS de Veolab
 *
 * Sin la tabla (bases muy antiguas) se usa la vista por defecto y no se guarda.
 * Requiere la conexión 'dynamic' apuntando a la BD del laboratorio.
 */
class VeolabWebVista
{
    private const SUFIJO_FILTROS = '_FILTROS';

    /** Vista guardada del usuario: cada parte es null si no la ha personalizado. */
    public static function leer(object $usuario, string $listado): array
    {
        $vista = ['columnas' => null, 'filtros' => null, 'panel_abierto' => null, 'orden' => null];
        if (! self::hayTabla()) {
            return $vista;
        }

        $filas = self::consulta($usuario, $listado)->get(['VEN1COD', 'UYVCCAM', 'UYVCBUS'])->keyBy('VEN1COD');
        if ($principal = $filas->get(self::ventana($listado))) {
            $vista['columnas'] = self::lista($principal->UYVCCAM);
            $vista['panel_abierto'] = in_array($principal->UYVCBUS, ['T', 'F'], true) ? $principal->UYVCBUS === 'T' : null;
        }
        if ($filtros = $filas->get(self::ventana($listado).self::SUFIJO_FILTROS)) {
            $vista['filtros'] = self::lista($filtros->UYVCCAM);
            if (preg_match('/^([a-z_]+):(asc|desc)$/', (string) $filtros->UYVCBUS, $m)) {
                $vista['orden'] = ['campo' => $m[1], 'sentido' => $m[2]];
            }
        }

        return $vista;
    }

    /** Guarda la vista (ya validada) del usuario. */
    public static function guardar(object $usuario, string $listado, array $vista): void
    {
        if (! self::hayTabla()) {
            return;
        }
        $orden = $vista['orden'] ?? null;
        self::escribir($usuario, self::ventana($listado), implode(';', $vista['columnas'] ?? []),
            ($vista['panel_abierto'] ?? false) ? 'T' : 'F');
        self::escribir($usuario, self::ventana($listado).self::SUFIJO_FILTROS, implode(';', $vista['filtros'] ?? []),
            $orden ? $orden['campo'].':'.$orden['sentido'] : '');
    }

    /** Vuelve a la vista por defecto. */
    public static function restablecer(object $usuario, string $listado): void
    {
        if (self::hayTabla()) {
            self::consulta($usuario, $listado)->delete();
        }
    }

    private static function escribir(object $usuario, string $ventana, string $campos, string $buscar): void
    {
        $clave = ['DEL3COD' => (string) $usuario->DEL3COD, 'USU3COD' => (string) $usuario->USU1COD, 'VEN1COD' => $ventana];
        $valores = ['UYVCCAM' => $campos, 'UYVCBUS' => $buscar];
        $tabla = DB::connection('dynamic')->table('ACCUYV');
        if ($tabla->clone()->where($clave)->exists()) {
            $tabla->where($clave)->update($valores);
        } else {
            $tabla->insert($clave + $valores + ['UYVNVIS' => 0, 'UYVNALV' => 0, 'UYVNANV' => 0, 'UYVNESV' => 0]);
        }
    }

    private static function consulta(object $usuario, string $listado)
    {
        $ventana = self::ventana($listado);

        return DB::connection('dynamic')->table('ACCUYV')
            ->where('DEL3COD', (string) $usuario->DEL3COD)->where('USU3COD', (string) $usuario->USU1COD)
            ->whereIn('VEN1COD', [$ventana, $ventana.self::SUFIJO_FILTROS]);
    }

    private static function ventana(string $listado): string
    {
        return 'WEB_'.$listado;
    }

    private static function lista(?string $valor): array
    {
        return array_values(array_filter(array_map('trim', explode(';', (string) $valor)), fn ($v) => $v !== ''));
    }

    private static function hayTabla(): bool
    {
        static $cache = [];
        $bd = (string) DB::connection('dynamic')->getDatabaseName();

        return $cache[$bd] ??= Schema::connection('dynamic')->hasTable('ACCUYV');
    }
}
