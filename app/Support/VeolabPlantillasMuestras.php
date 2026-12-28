<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hojas para enviar las muestras de un pedido de la tienda. El laboratorio sube sus PDF con campos de
 * formulario en Configurar tienda (LABPTM; el fichero, en DOCFAT) y elige el de cada servicio
 * (LABSER.PTM2COD). Aquí solo se dice cuál lleva cada análisis y se entrega el PDF: lo rellena el navegador.
 * Los análisis sin plantilla, y las bases sin LABPTM, van con etiquetas.
 */
class VeolabPlantillasMuestras
{
    /** Minutos que vale el enlace de «Ver ejemplo». */
    private const MINUTOS_EJEMPLO = 30;

    public static function disponibles(): bool
    {
        return VeolabEsquema::tieneTabla('LABPTM');
    }

    /**
     * Lo que necesita la web para montar las hojas del pedido $s: cliente, si van juntas las muestras con la
     * misma identificación, el código de cada campo propio ({id: código}, para «campo_12») y la plantilla de
     * cada línea ({número: {codigo, version}}; sin ella, etiquetas). Null si no hay nada que enviar: el pedido
     * está cancelado o rechazado, o las muestras las toma el laboratorio.
     */
    public static function hojas(object $s, array $lineas, array $campos): ?array
    {
        if (! self::conHojas($s)) {
            return null;
        }
        $comprador = json_decode((string) ($s->SOLCJSO ?? ''), true)['comprador'] ?? [];
        $plantillas = self::porLinea($lineas);

        return [
            'cliente'                => trim((string) (($comprador['empresa'] ?? '') ?: ($comprador['nombre'] ?? '') ?: ($s->SOLCCON ?? ''))),
            'una_por_identificacion' => self::unaPorIdentificacion(),
            'campos'                 => (object) array_map(fn ($c) => (int) $c['def']->AUT1COD, $campos),
            'plantillas'             => (object) array_map(fn ($p) => ['codigo' => (int) $p->PTM1COD, 'version' => (int) $p->FAT2COD], $plantillas),
        ];
    }

    public static function conHojas(object $s): bool
    {
        return in_array((string) ($s->SOLCEST ?? 'P'), ['', 'P', 'A'], true) && (string) ($s->SOLCTOM ?? '') !== 'L';
    }

    /** PDF de la plantilla, si la usa alguna de las líneas del pedido; si no, null. */
    public static function descargar(array $lineas, int $codigo): ?StreamedResponse
    {
        foreach (self::porLinea($lineas) as $plantilla) {
            if ((int) $plantilla->PTM1COD === $codigo) {
                return self::pdf($plantilla);
            }
        }

        return null;
    }

    /** Plantilla de cada línea, por su número. En PTM2COD, null es la predeterminada y 0, ninguna. */
    private static function porLinea(array $lineas): array
    {
        if ($lineas === [] || ! self::disponibles()) {
            return [];
        }
        $db = DB::connection('dynamic');
        $plantillas = $db->table('LABPTM')->where('FAT2COD', '>', 0)->orderBy('PTM1COD')->get()->keyBy(fn ($p) => (int) $p->PTM1COD);
        if ($plantillas->isEmpty()) {
            return [];
        }
        $predeterminada = $plantillas->first(fn ($p) => ($p->PTMBPRE ?? '') === 'T');
        $elegidas = [];
        if (VeolabEsquema::tieneColumna('LABSER', 'PTM2COD')) {
            $filas = $db->table('LABSER')->where(function ($w) use ($lineas) {
                foreach ($lineas as $l) {
                    $w->orWhere(fn ($o) => $o->where('DEL3COD', $l['servicio']->DEL3COD)->where('SER1COD', $l['servicio']->SER1COD));
                }
            })->get(['DEL3COD', 'SER1COD', 'PTM2COD']);
            foreach ($filas as $f) {
                $elegidas[$f->DEL3COD."\x1B".$f->SER1COD] = $f->PTM2COD;
            }
        }
        $salida = [];
        foreach ($lineas as $l) {
            $elegida = $elegidas[$l['servicio']->DEL3COD."\x1B".$l['servicio']->SER1COD] ?? null;
            // Una que ya no existe cuenta como sin elegir
            $plantilla = $elegida === null ? $predeterminada : ((int) $elegida === 0 ? null : ($plantillas[(int) $elegida] ?? $predeterminada));
            if ($plantilla !== null) {
                $salida[(int) $l['numero']] = $plantilla;
            }
        }

        return $salida;
    }

    private static function unaPorIdentificacion(): bool
    {
        return VeolabEsquema::tieneColumna('LABTIE', 'TIEBUNA')
            && DB::connection('dynamic')->table('LABTIE')->where('TIE1COD', 1)->value('TIEBUNA') === 'T';
    }

    private static function pdf(object $plantilla): ?StreamedResponse
    {
        $documento = DB::connection('dynamic')->table('DOCFAT')->where('DEL3COD', (string) ($plantilla->FAT2DEL ?? ''))
            ->where('FAT1COD', (int) $plantilla->FAT2COD)->first();
        if (! $documento || strtolower(trim((string) $documento->FATCTIP)) !== 'pdf') {
            return null;
        }
        $respuesta = VeolabDocuments::download($documento, (int) $documento->VER2COD, ($documento->FATBZIP ?? '') === 'T', true);
        // La web la pide con ?v=versión, que cambia al cambiar el fichero
        $respuesta->headers->set('Cache-Control', 'private, max-age=86400');

        return $respuesta;
    }

    // ------------------------------------------------------------------
    // «Ver ejemplo» de Configurar tienda. Funciona también con la tienda cerrada: Veolab se identifica
    // con un código de un solo uso (VeolabTiendaRegistro) y recibe un enlace que caduca.

    /** Enlace (token) para ver la plantilla en la web, o null si no existe. Con la base del laboratorio conectada. */
    public static function enlaceEjemplo(string $bd, int $codigo): ?string
    {
        if (! self::disponibles() || ! DB::connection('dynamic')->table('LABPTM')->where('PTM1COD', $codigo)->exists()) {
            return null;
        }
        $token = Str::random(48);
        Cache::put('tienda.ejemplo.'.$token, ['bd' => $bd, 'codigo' => $codigo], now()->addMinutes(self::MINUTOS_EJEMPLO));

        return $token;
    }

    public static function ejemplo(string $token): ?StreamedResponse
    {
        $datos = preg_match('/^[A-Za-z0-9]{48}$/', $token) ? Cache::get('tienda.ejemplo.'.$token) : null;
        if (! is_array($datos)) {
            return null;
        }
        VeolabTenant::conectar($datos['bd']);
        $plantilla = self::disponibles() ? DB::connection('dynamic')->table('LABPTM')->where('PTM1COD', $datos['codigo'])->first() : null;

        return $plantilla ? self::pdf($plantilla) : null;
    }
}
