<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Idioma de los textos de Veolab (IDICAD.IDI3COD): 1 español, 2 inglés,
 * 3 catalán, 4 gallego. La API no tiene usuario de Veolab, así que el idioma
 * lo pide el cliente con `?idioma=` (número o es/en/ca/gl) o, si no, con la
 * cabecera Accept-Language. Sin ninguno, o con uno desconocido, español.
 * Los textos que falten en el idioma pedido salen en español.
 */
class VeolabLanguage
{
    public const SPANISH = 1;

    private const CODES = ['es' => 1, 'en' => 2, 'ca' => 3, 'gl' => 4];

    public static function fromRequest(?Request $request = null): int
    {
        $request ??= request();

        $asked = trim(strtolower((string) $request->query('idioma', '')));
        if ($asked !== '') {
            if (ctype_digit($asked) && in_array((int) $asked, self::CODES, true)) {
                return (int) $asked;
            }

            return self::CODES[substr($asked, 0, 2)] ?? self::SPANISH;
        }

        foreach (explode(',', (string) $request->header('Accept-Language', '')) as $tag) {
            $code = strtolower(substr(trim($tag), 0, 2));
            if (isset(self::CODES[$code])) {
                return self::CODES[$code];
            }
        }

        return self::SPANISH;
    }

    /** Textos de IDICAD de las claves en el idioma, con el español de respaldo: clave => texto. */
    public static function texts(array $keys, int $language = self::SPANISH): array
    {
        $keys = array_values(array_unique(array_filter(array_map('strval', $keys), fn ($k) => $k !== '')));
        if (! $keys) {
            return [];
        }

        $rows = DB::connection('dynamic')->table('IDICAD')
            ->whereIn('IDI3COD', array_unique([self::SPANISH, $language]))
            ->whereIn('CAD1COD', $keys)
            ->get(['CAD1COD', 'IDI3COD', 'CADCDES']);

        return self::merge($rows, $language);
    }

    /** Como texts(), para las claves que empiezan por el prefijo (LIKE 'prefijo%'). */
    public static function textsLike(string $prefix, int $language = self::SPANISH): array
    {
        $rows = DB::connection('dynamic')->table('IDICAD')
            ->whereIn('IDI3COD', array_unique([self::SPANISH, $language]))
            ->where('CAD1COD', 'like', addcslashes($prefix, '\\%_').'%')
            ->get(['CAD1COD', 'IDI3COD', 'CADCDES']);

        return self::merge($rows, $language);
    }

    private static function merge($rows, int $language): array
    {
        $spanish = [];
        $asked = [];
        foreach ($rows as $row) {
            $text = (string) $row->CADCDES;
            if ((int) $row->IDI3COD === $language && trim($text) !== '') {
                $asked[(string) $row->CAD1COD] = $text;
            }
            if ((int) $row->IDI3COD === self::SPANISH) {
                $spanish[(string) $row->CAD1COD] = $text;
            }
        }

        return $asked + $spanish;   // + y no array_merge: conserva las claves numéricas
    }
}
