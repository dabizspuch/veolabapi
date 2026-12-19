<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Firmas que impiden cambiar los resultados de un informe pendiente (FichaResultados.InformesSinValidar):
 * cualquier firma aplicada (LABFIR con fecha y FIRBVAL = 'T') para quien ve todas las operaciones o
 * las vinculadas; con acceso por departamento, la de uno de sus departamentos o la total (la que no
 * es de ningún departamento).
 */
class VeolabFirmas
{
    /**
     * ¿Bloquean las firmas del informe? $departamentos null: cualquiera; [[del, cod]...]: esas y la total.
     */
    public static function bloquean(string $delegacion, string $serie, int $codigo, ?array $departamentos = null): bool
    {
        if (! VeolabEsquema::tieneTabla('LABFIR')) {
            return false;
        }
        $q = DB::connection('dynamic')->table('LABFIR')
            ->where('INF3DEL', $delegacion)->where('INF3SER', $serie)->where('INF3COD', $codigo)
            ->whereNotNull('FIRDFEC')->where('FIRBVAL', 'T');
        if ($departamentos !== null) {
            $q->where(function ($w) use ($departamentos) {
                $w->where(fn ($t) => $t->where(fn ($d) => $d->whereNull('DEP3DEL')->orWhere('DEP3DEL', ''))
                    ->where(fn ($c) => $c->whereNull('DEP3COD')->orWhere('DEP3COD', 0)));
                foreach ($departamentos as [$del, $cod]) {
                    $w->orWhere(fn ($o) => $o->where('DEP3DEL', $del)->where('DEP3COD', $cod));
                }
            });
        }

        return $q->exists();
    }
}
