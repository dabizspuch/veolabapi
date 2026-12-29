<?php

namespace App\Support;

use App\Mail\TiendaPedidoMail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Correo al comprador de un pedido de la tienda: resumen, cómo pagarlo y el enlace para volver a él.
 * Si se paga por transferencia (o lo indica el laboratorio), uno al hacerlo y otro cuando el laboratorio
 * lo marca como pagado en Veolab y acepta avisar; con tarjeta, uno al confirmarse el cobro.
 *
 * Requiere 'dynamic' en la BD del laboratorio (VeolabTienda::abrir).
 */
class VeolabTiendaCorreo
{
    /** Idiomas de la web, con sus textos en lang/<idioma>/tienda.php. */
    private const IDIOMAS = ['es', 'ca', 'en', 'fr', 'gl'];

    /** Correos de pedido a una misma dirección por día. */
    private const MAXIMO_DIA = 10;

    /** Idioma en que compra: el de la web (Accept-Language), o español. */
    public static function idioma(Request $request): string
    {
        foreach (explode(',', (string) $request->header('Accept-Language', '')) as $etiqueta) {
            $idioma = strtolower(substr(trim($etiqueta), 0, 2));
            if (in_array($idioma, self::IDIOMAS, true)) {
                return $idioma;
            }
        }

        return 'es';
    }

    /**
     * Prepara el correo y lo envía después de responder. Un fallo se registra, pero nunca impide el
     * pedido ni el cobro. $solicitud: [delegación, serie, código]. $tarjeta: pagado por Redsys; $pruebas: en su
     * entorno de pruebas. Devuelve si queda por enviar.
     */
    public static function enviar(User $laboratorio, array $solicitud, bool $pagado, bool $tarjeta = false, bool $pruebas = false): bool
    {
        try {
            $s = (array) DB::connection('dynamic')->table('LABSOL')->where('DEL3COD', $solicitud[0])
                ->where('SOL1SER', $solicitud[1])->where('SOL1COD', $solicitud[2])->first();
            $guardado = json_decode((string) ($s['SOLCJSO'] ?? ''), true) ?: [];
            $email = (string) ($guardado['comprador']['email'] ?? '');
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }
            $idioma = in_array($guardado['idioma'] ?? '', self::IDIOMAS, true) ? $guardado['idioma'] : 'es';
            $correo = new TiendaPedidoMail(self::datos($laboratorio, $solicitud, $s, $guardado, $idioma, $pagado, $tarjeta && $pruebas), $idioma);
        } catch (Throwable $e) {
            ServerError::log('tienda correo', $e);

            return false;
        }
        defer(function () use ($email, $correo) {
            try {
                Mail::to($email)->send($correo);
            } catch (Throwable $e) {
                ServerError::log('tienda correo', $e);
            }
        });

        return true;
    }

    /**
     * ¿Se puede mandar otro correo de pedido a esa dirección hoy? Cualquiera puede escribir la de otro: que no la
     * inunden. No cuenta para los de pago recibido.
     */
    public static function cabe(string $email): bool
    {
        return RateLimiter::attempt('tienda-correo|'.sha1(mb_strtolower($email)), self::MAXIMO_DIA, fn () => true, 86400) !== false;
    }

    /** Aviso al laboratorio (a su email de contacto) de algo que tiene que resolver. Un fallo solo se registra. */
    public static function avisarLaboratorio(User $laboratorio, string $asunto, string $texto): void
    {
        $emails = self::emails(VeolabTienda::datos($laboratorio)['email']);
        if ($emails === []) {
            return;
        }
        defer(function () use ($emails, $asunto, $texto) {
            try {
                Mail::raw($texto, fn ($m) => $m->to($emails[0])->subject($asunto));
            } catch (Throwable $e) {
                ServerError::log('tienda aviso al laboratorio', $e);
            }
        });
    }

    /** @return string[] */
    private static function emails(string $texto): array
    {
        return array_values(array_filter(preg_split('/[;,\s]+/', $texto), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
    }

    /** Lo que necesita la vista emails.tienda-pedido. */
    private static function datos(User $laboratorio, array $solicitud, array $s, array $guardado, string $idioma, bool $pagado, bool $pruebas): array
    {
        $lab = VeolabTienda::datos($laboratorio);
        $pedido = trim((string) ($s['SOLCPED'] ?? ''));
        $moneda = fn (float $valor) => self::moneda($valor, $idioma);
        $lineas = $guardado['lineas'] ?? [];
        $base = (float) ($s['SOLNIMP'] ?? 0);
        $total = isset($s['SOLNTOT']) ? (float) $s['SOLNTOT'] : null;
        $impuestos = $guardado['impuestos'] ?? null;
        $revisar = ($impuestos['tratamiento'] ?? '') === VeolabTiendaImpuestos::REVISAR;
        $instrucciones = VeolabTienda::opciones($laboratorio)['instrucciones'];

        $importes = [];
        if ($total !== null && ($impuestos['porcentaje'] ?? 0) > 0) {
            $importes[] = __('tienda.base', [], $idioma).': '.$moneda($base);
            $importes[] = $impuestos['nombre'].' '.rtrim(rtrim(self::numero((float) $impuestos['porcentaje'], $idioma), '0'), ',.').' %: '.$moneda($total - $base);
        }
        $importes[] = __('tienda.total', [], $idioma).': '.$moneda($total ?? $base);

        // Solo bonos: no hay muestras que indicar todavía, se envían después con cargo al bono
        $soloBonos = $lineas !== [] && array_filter($lineas, fn ($l) => ! ($l['bono'] ?? 0)) === [];
        // Sin importe no hay pago que esperar: los datos de las muestras se pueden dar ya
        $listo = $pagado || $base <= 0;
        $web = rtrim((string) config('veolab.web.url'), '/');

        return [
            'laboratorio'       => $lab['nombre'],
            'email_laboratorio' => self::emails($lab['email'])[0] ?? null,
            'pedido'            => $pedido,
            'pagado'            => $pagado,
            // En el entorno de pruebas de Redsys no se cobra
            'pruebas'           => $pagado && $pruebas,
            'lineas'            => array_map(fn ($l) => $l['cantidad'].' × '.(($l['bono'] ?? 0)
                ? trans_choice('tienda.bono', (int) $l['bono'], ['analisis' => $l['nombre']], $idioma) : $l['nombre']).': '.$moneda((float) $l['importe']), $lineas),
            'importes'          => $importes,
            'nota_impuestos'    => match (true) {
                ($impuestos['tratamiento'] ?? '') === VeolabTiendaImpuestos::INTRACOMUNITARIA => 'inversion',
                // Si ya lo ha dado por pagado, los impuestos están revisados
                $revisar        => $pagado ? null : 'por_revisar',
                $total === null => 'sin_impuestos',
                default         => null,
            },
            'pago'              => match (true) {
                $pagado               => null,
                $revisar              => 'pago_revisar',
                $base > 0 && $instrucciones !== '' => 'transferencia',
                default               => 'pago_laboratorio',
            },
            'instrucciones'     => $instrucciones,
            'siguiente'         => ($soloBonos ? 'bono' : 'muestras').($listo ? '_ya' : '_tras'),
            'url'               => $web.'/tienda/'.rawurlencode($lab['identificador']).'/muestras/'.VeolabTiendaPedido::acceso($laboratorio, $pedido, $solicitud),
            'contacto'          => array_values(array_filter([$lab['nombre'], $lab['direccion'], $lab['telefono'], $lab['email']])),
        ];
    }

    private static function numero(float $valor, string $idioma): string
    {
        return match ($idioma) {
            'en'    => number_format($valor, 2, '.', ','),
            'fr'    => number_format($valor, 2, ',', ' '),
            default => number_format($valor, 2, ',', '.'),
        };
    }

    private static function moneda(float $valor, string $idioma): string
    {
        return $idioma === 'en' ? '€'.self::numero($valor, $idioma) : self::numero($valor, $idioma).' €';
    }
}
