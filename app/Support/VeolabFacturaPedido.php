<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Factura de un pedido de la tienda (LABSOL.FAC2* y LABBON.FAC2*, desde la 3.2). La crea Veolab desde la solicitud; aquí
 * solo se mantiene el enlace cuando esa factura se emite, se borra o cambia de operaciones. Igual que Tienda.bas.
 */
class VeolabFacturaPedido
{
    /** Tablas con enlace a la factura en esta base. */
    private static function tablas(): array
    {
        return array_values(array_filter(['LABSOL', 'LABBON'],
            fn ($t) => VeolabEsquema::tieneTabla($t) && VeolabEsquema::tieneColumna($t, 'FAC2COD')));
    }

    private static function de(string $tabla, array $factura): Builder
    {
        return DB::connection('dynamic')->table($tabla)->where($tabla.'.FAC2DEL', $factura[0])
            ->where($tabla.'.FAC2SER', $factura[1])->where($tabla.'.FAC2COD', $factura[2]);
    }

    /** Al emitir el borrador cambian su serie y su código. Dentro de la transacción. */
    public static function emitida(array $factura, string $serie, int $codigo): void
    {
        foreach (self::tablas() as $tabla) {
            self::de($tabla, $factura)->update(['FAC2SER' => $serie, 'FAC2COD' => $codigo]);
        }
    }

    /**
     * Las operaciones que se sueltan de la factura de un pedido ya se cobraron en la tienda: quedan prefacturadas y sin
     * factura, no facturables. Justo después de soltarlas, dentro de la transacción.
     */
    public static function retenerOperaciones(array $factura): void
    {
        $tablas = self::tablas();
        $claves = in_array('LABSOL', $tablas, true)
            ? self::de('LABSOL', $factura)->get(['DEL3COD', 'SOL1SER', 'SOL1COD'])->all() : [];
        if (in_array('LABBON', $tablas, true) && VeolabEsquema::tieneColumna('LABSOL', 'BON2COD')) {
            $claves = array_merge($claves, self::de('LABBON', $factura)
                ->join('LABSOL', fn ($j) => $j->on('LABSOL.BON2DEL', '=', 'LABBON.DEL3COD')->on('LABSOL.BON2COD', '=', 'LABBON.BON1COD'))
                ->get(['LABSOL.DEL3COD', 'LABSOL.SOL1SER', 'LABSOL.SOL1COD'])->all());
        }
        foreach ($claves as $c) {
            DB::connection('dynamic')->table('LABOPE')
                ->where('SOL2DEL', (string) $c->DEL3COD)->where('SOL2SER', (string) $c->SOL1SER)->where('SOL2COD', (int) $c->SOL1COD)
                ->where(fn ($q) => $q->whereNull('FAC2COD')->orWhere('FAC2COD', 0))
                ->where(fn ($q) => $q->whereNull('OPEBFAC')->orWhere('OPEBFAC', '<>', 'T'))
                ->update(['OPEBPRE' => 'T']);
        }
    }

    /** Borrada la factura, el pedido se puede volver a facturar. Dentro de la transacción. */
    public static function borrada(array $factura): void
    {
        self::retenerOperaciones($factura);
        foreach (self::tablas() as $tabla) {
            self::de($tabla, $factura)->update(['FAC2DEL' => null, 'FAC2SER' => null, 'FAC2COD' => null]);
        }
    }
}
