<?php

namespace App\Support;

/**
 * Líneas de presupuestos (FACLIP) y facturas (FACLIF) para Veolab Web, como las saca la plantilla
 * de exportación del escritorio (ObtenValorCamposLineasPresupuestos y el informe de Presupuestos.frm):
 *
 *  - Las de detalle cuelgan del grupo anterior (Facturacion.bas, FAC_EsLineaGrupo).
 *  - Las de un grupo agrupado (BAGR = 'T', plegado en la ficha) no salen: solo el grupo con su importe.
 *  - Cantidad, precio y descuento solo con BVER (y sin precio ni descuento en un grupo a precio cero);
 *    el importe con BVER o en los grupos. Precios e importes solo si $precios.
 *  - tipo: el de la línea (CTIP) para su icono; una línea de grupo con gasto es un gasto en línea propia.
 */
class VeolabWebLineas
{
    /** Tipos de línea que son grupo (Facturacion.bas, FAC_EsLineaGrupo). */
    public const GRUPOS = ['S', 'O', 'L', 'E', 'A', 'U'];

    /**
     * @param  iterable<object>  $filas  ordenadas por número de línea
     * @param  string  $p  prefijo de las columnas: LIP (presupuestos) o LIF (facturas)
     * @param  (callable(object): array)|null  $extra  campos de más para cada línea visible
     */
    public static function lineas(iterable $filas, string $p, bool $precios, ?callable $extra = null): array
    {
        $visibles = [];
        $plegado = false;
        foreach ($filas as $l) {
            $tipo = (string) ($l->{"{$p}CTIP"} ?: 'D');
            if (in_array($tipo, self::GRUPOS, true)) {
                $plegado = ($l->{"{$p}BAGR"} ?? '') === 'T';
            } elseif ($plegado) {
                continue;
            }
            $visibles[] = [$tipo, $l];
        }

        $lineas = [];
        $enGrupo = false;
        foreach ($visibles as $i => [$tipo, $l]) {
            $esGrupo = in_array($tipo, self::GRUPOS, true);
            $siguiente = $visibles[$i + 1][0] ?? null;
            if ($esGrupo) {
                $enGrupo = true;
            }
            $ver = ($l->{"{$p}BVER"} ?? '') === 'T';
            $precio = (float) $l->{"{$p}NPRE"};

            $linea = [
                'nivel'       => ! $esGrupo && $enGrupo ? 1 : 0,
                'grupo'       => $esGrupo && $siguiente !== null && ! in_array($siguiente, self::GRUPOS, true),
                'tipo'        => $tipo === 'L' && (int) ($l->ESC2COD ?? 0) !== 0 ? 'G' : $tipo,
                'referencia'  => (string) ($l->{"{$p}CREF"} ?? ''),
                'descripcion' => (string) ($l->{"{$p}CDES"} ?? ''),
                'destacada'   => ($l->{"{$p}BDES"} ?? '') === 'T',
            ];
            if ($ver) {
                $linea['cantidad'] = (float) $l->{"{$p}NCAN"};
            }
            if ($precios) {
                if ($ver && ! ($esGrupo && $precio == 0.0)) {
                    $linea['precio'] = round($precio, 5);
                    $descuento = trim((string) ($l->{"{$p}CDTO"} ?? ''));
                    if ($descuento !== '') {
                        $linea['descuento'] = $descuento;
                    }
                }
                if ($ver || $esGrupo) {
                    $linea['importe'] = round((float) $l->{"{$p}NTOT"}, 2);
                }
            }
            $lineas[] = $extra ? $linea + $extra($l) : $linea;
        }

        return $lineas;
    }

    /**
     * Lo que se analiza, para un listado: los servicios y operaciones, las líneas de grupo libres
     * que no son un gasto y las técnicas sueltas (las que no van dentro de un servicio u operación).
     * Sin gastos ni suplidos; sin repetir y como mucho $maximo por documento.
     *
     * @param  iterable<object>  $filas  de varios documentos, ordenadas por documento y línea
     * @param  callable(object): string  $documento  clave del documento de cada fila
     * @return array<string, list<string>>
     */
    public static function servicios(iterable $filas, string $p, callable $documento, int $maximo): array
    {
        $servicios = [];
        $enServicio = [];
        foreach ($filas as $l) {
            $id = $documento($l);
            $tipo = (string) ($l->{"{$p}CTIP"} ?: 'D');
            if (in_array($tipo, self::GRUPOS, true)) {
                $enServicio[$id] = $tipo === 'S' || $tipo === 'O';
            }
            $cuenta = match ($tipo) {
                'S', 'O' => true,
                'L'      => (int) ($l->ESC2COD ?? 0) === 0,
                'T'      => ! ($enServicio[$id] ?? false),
                default  => false,
            };
            $texto = trim((string) ($l->{"{$p}CDES"} ?? ''));
            if ($cuenta && $texto !== '' && count($servicios[$id] ?? []) < $maximo
                && ! in_array($texto, $servicios[$id] ?? [], true)) {
                $servicios[$id][] = $texto;
            }
        }

        return $servicios;
    }

    /** Totales de un presupuesto o factura (PRE o FAC): el impuesto 2 es una retención y resta. */
    public static function totales(object $d, string $p): array
    {
        $impuestos = [];
        foreach ([1 => 1, 2 => -1] as $n => $signo) {
            $nombre = trim((string) ($d->{"{$p}CTI{$n}"} ?? ''));
            $valor = trim((string) ($d->{"{$p}CII{$n}"} ?? ''));
            $importe = round((float) ($d->{"{$p}NVI{$n}"} ?? 0), 2);
            if ($nombre !== '' || $valor !== '' || $importe != 0.0) {
                $impuestos[] = ['nombre' => $nombre, 'valor' => $valor, 'importe' => $signo * $importe];
            }
        }

        return [
            'subtotal'  => round((float) $d->{"{$p}NSUB"}, 2),
            'descuento' => trim((string) ($d->{"{$p}CDTO"} ?? '')),
            'base'      => round((float) $d->{"{$p}NBAS"}, 2),
            'impuestos' => $impuestos,
            'suplidos'  => round((float) $d->{"{$p}NSUP"}, 2),
            'total'     => round((float) $d->{"{$p}NTOT"}, 2),
        ];
    }
}
