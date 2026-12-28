<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bonos de muestras prepagadas (LABBON): cuánto queda de cada uno y si se puede gastar.
 *
 * Un envío contra un bono es una solicitud más (LABSOL.BON2DEL y BON2COD) con las líneas a precio 0. Lo
 * consumido (BONNCON) no se suma ni se resta: se vuelve a contar con las muestras sin descartar de sus
 * solicitudes pendientes o aceptadas. Así, las de una solicitud rechazada, cancelada o borrada, y las
 * descartadas, vuelven solas al bono. Veolab cuenta igual (Tienda.bas, TIE_RecalcularBono).
 */
class VeolabBonos
{
    /** BONCEST: en vigor, gastado del todo (se pone al contar) y anulado por el laboratorio. */
    public const ACTIVO = 'A';
    public const GASTADO = 'G';
    public const ANULADO = 'N';

    /** ¿Tiene la base los bonos y su enlace con las solicitudes? */
    public static function disponibles(): bool
    {
        return VeolabEsquema::tieneTabla('LABBON') && VeolabEsquema::tieneColumna('LABSOL', 'BON2COD');
    }

    /**
     * ¿Se enseñan los bonos en la cuenta del cliente? Con LABTIE (desde la 3.2), solo con el módulo Tienda activo,
     * como en Veolab. Que la tienda esté cerrada no quita los bonos ya pagados.
     */
    public static function activos(): bool
    {
        $db = DB::connection('dynamic');

        return self::disponibles()
            && (! VeolabEsquema::tieneTabla('LABTIE') || VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'TIE'));
    }

    /** Bonos comprados en ese pedido de la tienda (su número, SOLCPED). */
    public static function delPedido(string $delegacion, string $pedido): array
    {
        return $pedido === '' || ! self::disponibles() ? [] : self::consultaPedido($delegacion, $pedido)->orderBy('BON1COD')->get()->all();
    }

    private static function consultaPedido(string $delegacion, string $pedido): Builder
    {
        return DB::connection('dynamic')->table('LABBON')->where('DEL3COD', $delegacion)->where('BONCORI', 'T')
            ->where('BONCPED', mb_substr($pedido, 0, 50));
    }

    /** Bonos de esos clientes ([delegación, código]), los más recientes primero. */
    public static function deClientes(array $clientes): array
    {
        if ($clientes === [] || ! self::activos()) {
            return [];
        }

        return DB::connection('dynamic')->table('LABBON')->where(function ($w) use ($clientes) {
            foreach ($clientes as [$del, $cod]) {
                $w->orWhere(fn ($o) => $o->where('CLI2DEL', $del)->where('CLI2COD', $cod));
            }
        })->orderByDesc('BONTFEC')->orderByDesc('BON1COD')->limit(500)->get()->all();
    }

    /** El bono [delegación, código]; con $bloquear, hasta el final de la transacción. */
    public static function leer(string $delegacion, int $codigo, bool $bloquear = false): ?object
    {
        if (! self::disponibles()) {
            return null;
        }
        $q = self::fila($delegacion, $codigo);

        return ($bloquear ? $q->lockForUpdate() : $q)->first();
    }

    private static function fila(string $delegacion, int $codigo): Builder
    {
        return DB::connection('dynamic')->table('LABBON')->where('DEL3COD', $delegacion)->where('BON1COD', $codigo);
    }

    /** Muestras que le quedan. */
    public static function quedan(object $bono): int
    {
        return max(0, (int) round((float) $bono->BONNCAN - (float) $bono->BONNCON));
    }

    /** Cómo está: anulado, sinPagar, agotado, caducado (el último día aún vale) o activo, el único que se gasta. */
    public static function estado(object $bono): string
    {
        return match (true) {
            ($bono->BONCEST ?? '') === self::ANULADO => 'anulado',
            ($bono->BONBPAG ?? '') !== 'T'           => 'sinPagar',
            self::quedan($bono) <= 0                 => 'agotado',
            $bono->BONDCAD !== null && substr((string) $bono->BONDCAD, 0, 10) < now()->format('Y-m-d') => 'caducado',
            default                                  => 'activo',
        };
    }

    /** Vuelve a contar lo consumido del bono, con su fila bloqueada. Dentro de la transacción de quien lo cambia. */
    public static function recalcular(string $delegacion, int $codigo): void
    {
        $bono = self::leer($delegacion, $codigo, true);
        if (! $bono) {
            return;
        }
        $consumidas = DB::connection('dynamic')->table('LABSOM as M')->join('LABSOL as S', function ($j) {
            $j->on('S.DEL3COD', '=', 'M.SOL3DEL')->on('S.SOL1SER', '=', 'M.SOL3SER')->on('S.SOL1COD', '=', 'M.SOL3COD');
        })
            ->where('S.BON2DEL', $delegacion)->where('S.BON2COD', $codigo)
            ->where(fn ($w) => $w->whereNull('S.SOLCEST')->orWhereIn('S.SOLCEST', ['P', 'A']))
            ->where(fn ($w) => $w->whereNull('M.SOMBDES')->orWhere('M.SOMBDES', '<>', 'T'))
            ->count();
        self::fila($delegacion, $codigo)->update(['BONNCON' => $consumidas] + (($bono->BONCEST ?? '') === self::ANULADO ? []
            : ['BONCEST' => $consumidas >= (int) round((float) $bono->BONNCAN) ? self::GASTADO : self::ACTIVO]));
    }

    /** ¿Se ha gastado algo de los bonos del pedido? Los deja bloqueados: dentro de la transacción que cancela el pedido. */
    public static function pedidoGastado(string $delegacion, string $pedido): bool
    {
        if ($pedido === '' || ! self::disponibles()) {
            return false;
        }

        return self::consultaPedido($delegacion, $pedido)->lockForUpdate()->get()->contains(fn ($b) => (float) $b->BONNCON > 0);
    }

    /** Anula los bonos de un pedido cancelado. */
    public static function anularPedido(string $delegacion, string $pedido): void
    {
        if ($pedido !== '' && self::disponibles()) {
            self::consultaPedido($delegacion, $pedido)->update(['BONCEST' => self::ANULADO]);
        }
    }

    /** Solicitudes hechas contra esos bonos, las últimas primero: clave del bono => filas (con MUESTRAS). */
    public static function envios(array $bonos): array
    {
        if ($bonos === []) {
            return [];
        }
        $filas = DB::connection('dynamic')->table('LABSOL as S')->where(function ($w) use ($bonos) {
            foreach ($bonos as $b) {
                $w->orWhere(fn ($o) => $o->where('S.BON2DEL', (string) $b->DEL3COD)->where('S.BON2COD', (int) $b->BON1COD));
            }
        })
            ->orderByDesc('S.SOLTFEC')->orderByDesc('S.SOL1COD')
            ->select(['S.DEL3COD', 'S.SOL1SER', 'S.SOL1COD', 'S.SOLTFEC', 'S.SOLCEST', 'S.SOLCORI', 'S.BON2DEL', 'S.BON2COD'])
            ->selectRaw("(SELECT COUNT(*) FROM LABSOM M WHERE M.SOL3DEL = S.DEL3COD AND M.SOL3SER = S.SOL1SER AND M.SOL3COD = S.SOL1COD"
                ." AND (M.SOMBDES IS NULL OR M.SOMBDES <> 'T')) AS MUESTRAS")->get();
        $salida = [];
        foreach ($filas as $f) {
            $salida[$f->BON2DEL."\x1B".(int) $f->BON2COD][] = $f;
        }

        return $salida;
    }
}
