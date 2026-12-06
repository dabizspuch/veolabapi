<?php

namespace App\Support;

use App\Mail\WebAvisosMail;
use App\Models\WebAviso;
use App\Models\WebPush;
use App\Models\WebUsuario;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush as ClientePush;

/**
 * Avisos de Veolab Web: informes nuevos de los clientes, en la campana, por email y como
 * notificación push en los dispositivos que la hayan activado.
 *
 * La tarea programada (veolab:web-avisos, cada 15 minutos) busca los informes «nuevos» de cada
 * cuenta de cliente (los mismos que marca la web: visibles, sin abrir, de los últimos 60 días) y
 * guarda un aviso por informe en web_avisos. La primera vez que ve una cuenta solo toma la foto:
 * lo que ya tenía queda en la campana como leído y no se avisa. Después avisa de lo que aparezca.
 *
 * - Email: uno por cuenta y ronda con todos sus informes nuevos, solo con enlaces (nunca el PDF
 *   ni resultados). La persona elige en Mi cuenta: no, inmediato o un resumen cada mañana. El
 *   laboratorio puede desactivarlo para todas sus cuentas (users.web_avisos_email).
 * - Push: una notificación por ronda a cada dispositivo suscrito.
 *
 * Al abrir un informe, su aviso queda leído. Solo se escribe en las tablas de la API, nunca en las
 * de Veolab.
 */
class VeolabWebAvisos
{
    /** Ventana de la campana: los avisos de más días se dejan de mostrar (y se borran a los 90). */
    public const DIAS_CAMPANA = 60;

    /** Máximo de avisos en la campana. */
    public const EN_CAMPANA = 30;

    /** Un aviso sin enviar más antiguo que esto ya no se envía (p. ej. si se activan después). */
    public const HORAS_ENVIO = 72;

    /** Informes que se listan en un correo; del resto solo se dice cuántos son. */
    public const EN_CORREO = 20;

    /** Solo para los tests: sustituye el envío push real (recibe la suscripción y el contenido). */
    public static ?Closure $enviarPush = null;

    /**
     * Busca los informes nuevos de la cuenta y guarda los que aún no tenían aviso. La primera vez
     * solo toma la foto (avisos leídos y ya «enviados»). Devuelve cuántos avisos nuevos hay.
     * Requiere 'dynamic' conectada a la BD del laboratorio.
     *
     * Un informe con fecha de un día anterior al de la foto tampoco se avisa nunca (se compara por
     * día porque la fecha de envío de Veolab no lleva hora), aunque aparezca después
     * (por ejemplo, si quedaba fuera del máximo de la consulta y entra al abrir otros): se guarda
     * en silencio. Los guardados en silencio llevan la fecha del informe, para que la campana no
     * los presente como recién llegados.
     */
    public static function revisar(WebUsuario $cuenta, array $ctx): int
    {
        $avisables = VeolabWebInformes::avisables($ctx);
        $primera = $cuenta->avisos_iniciados === null;
        $ahora = now();
        $foto = $primera ? null : $cuenta->avisos_iniciados->copy()->setTimezone('Europe/Madrid')->format('Y-m-d');

        $existentes = $avisables === [] ? collect() : $cuenta->avisos()->where('tipo', 'informe')
            ->whereIn('clave', array_column($avisables, 'informe'))->pluck('clave')->flip();
        $filas = [];
        $nuevos = 0;
        foreach ($avisables as $a) {
            if (isset($existentes[$a['informe']])) {
                continue;
            }
            $silencioso = $primera || ($a['fecha'] !== null && substr($a['fecha'], 0, 10) < $foto);
            $fecha = $silencioso && $a['fecha'] !== null
                ? Carbon::parse($a['fecha'], 'Europe/Madrid')->setTimezone(config('app.timezone')) : $ahora;
            $nuevos += $silencioso ? 0 : 1;
            $filas[] = [
                'web_usuario_id' => $cuenta->id,
                'tipo'           => 'informe',
                'clave'          => $a['informe'],
                'operacion'      => $a['operacion'],
                'datos'          => json_encode(array_intersect_key($a, array_flip(['codigo', 'analisis', 'descripcion', 'fecha', 'pdf']))),
                'leido'          => $silencioso ? $ahora : null,
                'email_enviado'  => $silencioso ? $ahora : null,
                'push_enviado'   => $silencioso ? $ahora : null,
                'created_at'     => $fecha,
                'updated_at'     => $ahora,
            ];
        }
        foreach (array_chunk($filas, 200) as $lote) {
            WebAviso::insertOrIgnore($lote);
        }
        if ($primera) {
            $cuenta->forceFill(['avisos_iniciados' => $ahora])->save();
        }

        return $nuevos;
    }

    /**
     * Envía por email los avisos pendientes de la cuenta si su preferencia es la de esta ronda
     * («inmediato» cada 15 minutos, «diario» en el resumen de la mañana). Devuelve si se envió.
     */
    public static function enviarEmail(WebUsuario $cuenta, string $modo): bool
    {
        if ($cuenta->avisos_email !== $modo || ! $cuenta->laboratorio?->web_avisos_email) {
            return false;
        }
        $pendientes = self::pendientes($cuenta, 'email_enviado');
        if ($pendientes->isEmpty()) {
            return false;
        }
        Mail::to($cuenta->email)->send(new WebAvisosMail($pendientes->map(fn ($a) => self::paraCorreo($a))->all()));
        WebAviso::whereIn('id', $pendientes->pluck('id'))->update(['email_enviado' => now()]);

        return true;
    }

    /** Envía una notificación push con los avisos pendientes a cada dispositivo suscrito. Devuelve a cuántos. */
    public static function enviarPush(WebUsuario $cuenta): int
    {
        $pendientes = self::pendientes($cuenta, 'push_enviado');
        if ($pendientes->isEmpty()) {
            return 0;
        }
        $suscripciones = $cuenta->suscripcionesPush()->get();
        $enviadas = 0;
        if ($suscripciones->isNotEmpty() && self::pushConfigurado()) {
            $contenido = self::contenidoPush($pendientes);
            $enviadas = self::$enviarPush
                ? $suscripciones->each(fn ($s) => (self::$enviarPush)($s, $contenido))->count()
                : self::enviarPushReal($suscripciones, $contenido);
        }
        // Sin dispositivos también quedan enviados: si activa push mañana, no le llegan los de hoy
        WebAviso::whereIn('id', $pendientes->pluck('id'))->update(['push_enviado' => now()]);

        return $enviadas;
    }

    /** Avisos de la campana (los más recientes) y cuántos hay sin leer. */
    public static function campana(WebUsuario $cuenta): array
    {
        $desde = now()->subDays(self::DIAS_CAMPANA);
        $avisos = $cuenta->avisos()->where('created_at', '>=', $desde)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::EN_CAMPANA)->get();

        return [
            // La fecha es la del aviso (cuándo llegó), no la del informe
            'data'       => $avisos->map(fn ($a) => [
                ...($a->datos ?? []),
                'id'        => (string) $a->id,
                'tipo'      => $a->tipo,
                'operacion' => $a->operacion,
                'fecha'     => $a->created_at->toIso8601String(),
                'leido'     => $a->leido !== null,
            ])->all(),
            'pendientes' => $cuenta->avisos()->where('created_at', '>=', $desde)->whereNull('leido')->count(),
        ];
    }

    /** Marca como leídos los avisos de la cuenta (todos o los indicados). */
    public static function marcarLeidos(WebUsuario $cuenta, ?array $ids = null): void
    {
        $cuenta->avisos()->whereNull('leido')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->update(['leido' => now()]);
    }

    /**
     * Los informes abiertos dejan leído su aviso en todas las cuentas del laboratorio: el informe
     * ya está visto para todo el cliente.
     */
    public static function informesLeidos(int $laboratorioId, array $informes): void
    {
        if ($informes === []) {
            return;
        }
        WebAviso::where('tipo', 'informe')->whereIn('clave', $informes)->whereNull('leido')
            ->whereIn('web_usuario_id', WebUsuario::where('laboratorio_id', $laboratorioId)->select('id'))
            ->update(['leido' => now()]);
    }

    /** Clave pública VAPID para suscribirse, o null si el servidor no tiene push configurado. */
    public static function clavePublica(): ?string
    {
        return self::pushConfigurado() ? (string) config('veolab.web.push.publica') : null;
    }

    // --- Interno ----------------------------------------------------------------------------------

    private static function pendientes(WebUsuario $cuenta, string $columna): Collection
    {
        return $cuenta->avisos()->whereNull($columna)->whereNull('leido')
            ->where('created_at', '>=', now()->subHours(self::HORAS_ENVIO))
            ->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    private static function paraCorreo(WebAviso $a): array
    {
        $d = $a->datos ?? [];

        return [
            'informe'     => (string) ($d['codigo'] ?? ''),
            'analisis'    => (string) ($d['analisis'] ?? ''),
            'descripcion' => $d['descripcion'] ?? null,
            'url'         => self::url('/informes/'.$a->operacion),
        ];
    }

    /** Título, texto y ruta de la notificación: el informe si es uno, cuántos si son varios. */
    private static function contenidoPush(Collection $avisos): array
    {
        if ($avisos->count() === 1) {
            $d = $avisos->first()->datos ?? [];

            return [
                'titulo'   => 'Nuevo informe disponible',
                'texto'    => implode(' · ', array_filter(['Informe '.($d['codigo'] ?? ''), $d['descripcion'] ?? null])),
                'ruta'     => '/informes/'.$avisos->first()->operacion,
                'etiqueta' => 'veolab-informes',
            ];
        }

        return [
            'titulo'   => $avisos->count().' informes nuevos',
            'texto'    => 'Análisis '.$avisos->take(3)->map(fn ($a) => $a->datos['analisis'] ?? '')->filter()->join(', ')
                .($avisos->count() > 3 ? '…' : ''),
            'ruta'     => '/informes?nuevos=1',
            'etiqueta' => 'veolab-informes',
        ];
    }

    private static function enviarPushReal(Collection $suscripciones, array $contenido): int
    {
        $cliente = new ClientePush(['VAPID' => [
            'subject'    => (string) config('veolab.web.push.asunto'),
            'publicKey'  => (string) config('veolab.web.push.publica'),
            'privateKey' => (string) config('veolab.web.push.privada'),
        ]], ['TTL' => 86400, 'urgency' => 'normal', 'topic' => 'informes']);

        foreach ($suscripciones as $s) {
            $cliente->queueNotification(
                Subscription::create(['endpoint' => $s->endpoint, 'keys' => ['p256dh' => $s->p256dh, 'auth' => $s->auth]]),
                json_encode($contenido),
            );
        }
        $enviadas = 0;
        foreach ($cliente->flush() as $informe) {
            if ($informe->isSuccess()) {
                $enviadas++;
            } elseif ($informe->isSubscriptionExpired()) {
                // El navegador ya no la tiene (permiso retirado, datos borrados…)
                WebPush::where('endpoint_hash', WebPush::hash($informe->getEndpoint()))->delete();
            } else {
                ServerError::log('web push', new \RuntimeException($informe->getReason()));
            }
        }

        return $enviadas;
    }

    private static function pushConfigurado(): bool
    {
        return (string) config('veolab.web.push.publica') !== '' && (string) config('veolab.web.push.privada') !== '';
    }

    private static function url(string $ruta): string
    {
        return rtrim((string) config('veolab.web.url'), '/').$ruta;
    }
}
