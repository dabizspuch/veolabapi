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

    /**
     * Pagado un pedido que ya tiene factura (o anulado su pago), esta queda cobrada o pendiente, como TIE_PagoFactura en
     * Veolab. Lo que ya esté así no se toca. $solicitud: delegación, serie y código. Dentro de la transacción.
     */
    public static function pago(array $solicitud, bool $pagado): void
    {
        if (! VeolabEsquema::tieneColumna('LABSOL', 'FAC2COD')) {
            return;
        }
        $db = DB::connection('dynamic');
        $s = $db->table('LABSOL')->where('DEL3COD', $solicitud[0])->where('SOL1SER', $solicitud[1])->where('SOL1COD', $solicitud[2])
            ->first(['FAC2DEL', 'FAC2SER', 'FAC2COD']);
        if ($s === null || (int) $s->FAC2COD === 0) {
            return;
        }
        $clave = [(string) $s->FAC2DEL, (string) $s->FAC2SER, (int) $s->FAC2COD];
        $factura = fn () => $db->table('FACFAC')->where('DEL3COD', $clave[0])->where('FAC1SER', $clave[1])->where('FAC1COD', $clave[2]);
        $f = $factura()->first(['FACBCOB', 'FACDPAG', 'FACNTOT']);
        if ($f === null || (($f->FACBCOB ?? '') === 'T') === $pagado) {
            return;
        }
        if ($pagado) {
            $factura()->update(['FACBCOB' => 'T', 'FACNPEN' => 0, 'FACDPAG' => $f->FACDPAG ?? now()->format('Y-m-d 00:00:00')]);
            self::auditarPago('FACFAC', $clave, 'FACFACFACBCOB', true);
            // Configurar operaciones: archivar al cobrar la factura. Solo las validadas y las enviadas
            if ($db->table('LABCON')->where('CON1COD', 1)->value('CONCARC') === 'C') {
                $db->table('LABOPE')->where('FAC2DEL', $clave[0])->where('FAC2SER', $clave[1])->where('FAC2COD', $clave[2])
                    ->whereIn('OPENEST', [5, 6])->update(['OPENEST' => 7, 'OPEDARC' => now()->format('Y-m-d 00:00:00')]);
            }

            return;
        }
        // Una factura rectificada no vuelve a tener importe pendiente
        $rectificada = $db->table('FACFAC')->where('FAC2DEL', $clave[0])->where('FAC2SER', $clave[1])->where('FAC2COD', $clave[2])
            ->where('FACBREC', 'T')->where(fn ($q) => $q->whereNull('FACBBOR')->orWhere('FACBBOR', '<>', 'T'))->exists();
        $factura()->update(['FACBCOB' => 'F', 'FACDPAG' => null] + ($rectificada ? [] : ['FACNPEN' => $f->FACNTOT]));
        self::auditarPago('FACFAC', $clave, 'FACFACFACBCOB', false);
    }

    /** Suceso de auditoría de un cobro de la tienda, o de su anulación: lo hace el banco, no un usuario. Dentro de la transacción. */
    public static function auditarPago(string $tabla, array $clave, string $campo, bool $pagado): void
    {
        if (! VeolabAudit::enabled(VeolabAudit::MODIFICACION)) {
            return;
        }
        [$si, $no] = VeolabResults::yesNo();
        VeolabAudit::recordAs('Tienda online', VeolabAudit::MODIFICACION, $tabla,
            VeolabCodes::format($tabla, (string) $clave[2], $clave[0], $clave[1]), $campo, $pagado ? $si : $no, $pagado ? $no : $si);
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
