<?php

namespace App\Support;

use App\Mail\WebAvisosMail;
use App\Models\WebAviso;
use App\Models\WebPush;
use App\Models\WebUsuario;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush as ClientePush;

/**
 * Avisos de Veolab Web: informes nuevos de los clientes, en la campana, por email y como
 * notificación push en los dispositivos que la hayan activado. También las notificaciones a
 * clientes que crea Veolab (muestra recibida y valores marcados, ver
 * VeolabWebInformes::notificacionesCliente), en la campana y por push; por email ya las manda
 * Veolab si el laboratorio lo tiene configurado así. Y los presupuestos por responder y las
 * facturas nuevas, en la campana y por push (nunca por email, como las decisiones sobre solicitudes).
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
    public static function revisar(WebUsuario $cuenta, ?array $ctx, ?object $usuario = null): int
    {
        self::reiniciarSiRecargada($cuenta);
        // Sin Informes ($ctx null) solo se revisan las solicitudes
        $avisables = $ctx === null ? [] : VeolabWebInformes::avisables($ctx);
        $primera = $cuenta->avisos_iniciados === null;
        $ahora = now();
        $foto = $primera ? null : $cuenta->avisos_iniciados->copy()->setTimezone('Europe/Madrid')->format('Y-m-d');
        $nuevos = $ctx === null ? 0 : self::revisarVeolab($cuenta, $ctx, $foto, $ahora);
        $ctxSolicitudes = $usuario ? VeolabWebSolicitudes::contexto($usuario) : null;
        if ($ctxSolicitudes !== null) {
            $nuevos += self::revisarSolicitudes($cuenta, $ctxSolicitudes, $foto, $ahora);
        }
        $ctxMensajes = $usuario ? VeolabWebMensajes::contexto($usuario) : null;
        if ($ctxMensajes !== null) {
            $nuevos += self::revisarMensajes($cuenta, $ctxMensajes, $foto, $ahora);
        }
        $ctxPresupuestos = $usuario ? VeolabWebPresupuestos::contexto($usuario) : null;
        if ($ctxPresupuestos !== null) {
            $nuevos += self::revisarDocumentos($cuenta, 'presupuesto',
                VeolabWebPresupuestos::paraAvisar($ctxPresupuestos, self::DIAS_CAMPANA), $foto, $ahora);
        }
        $ctxFacturas = $usuario ? VeolabWebFacturas::contexto($usuario) : null;
        if ($ctxFacturas !== null) {
            $nuevos += self::revisarDocumentos($cuenta, 'factura', VeolabWebFacturas::paraAvisar($ctxFacturas, self::DIAS_CAMPANA),
                $foto, $ahora);
        }

        $existentes = $avisables === [] ? collect() : $cuenta->avisos()->where('tipo', 'informe')
            ->whereIn('clave', array_column($avisables, 'informe'))->pluck('clave')->flip();
        $filas = [];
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
        // Solo los informes: las notificaciones de Veolab ya las envía Veolab por email si se configura así
        $pendientes = self::pendientes($cuenta, 'email_enviado')->where('tipo', 'informe')->values();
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

    /** Al abrir la ficha de una operación, sus notificaciones de Veolab quedan leídas para quien la abre. */
    public static function operacionLeida(WebUsuario $cuenta, string $operacion): void
    {
        $cuenta->avisos()->whereIn('tipo', VeolabWebInformes::NOTIFICACIONES_CLIENTE)
            ->where('operacion', $operacion)->whereNull('leido')->update(['leido' => now()]);
    }

    /** Al abrir la ficha de un presupuesto o una factura, su aviso queda leído para quien la abre. */
    public static function documentoLeido(WebUsuario $cuenta, string $tipo, string $id): void
    {
        $cuenta->avisos()->where('tipo', $tipo)->where('clave', $id)->whereNull('leido')->update(['leido' => now()]);
    }

    /** Al abrir la ficha de una solicitud, su aviso de decisión queda leído para quien la abre. */
    public static function solicitudLeida(WebUsuario $cuenta, string $solicitud): void
    {
        $cuenta->avisos()->where('tipo', 'solicitud')->where('clave', $solicitud)->whereNull('leido')->update(['leido' => now()]);
    }

    /** Clave pública VAPID para suscribirse, o null si el servidor no tiene push configurado. */
    public static function clavePublica(): ?string
    {
        return self::pushConfigurado() ? (string) config('veolab.web.push.publica') : null;
    }

    // --- Interno ----------------------------------------------------------------------------------

    /**
     * Datos de prueba recargados: Veolab 3.1 anota en ACCPAR.PARTPRU la hora de cada carga (hora de
     * España, del puesto) y la base es entera nueva, así que los avisos guardados de la cuenta ya no
     * valen. Se borran y la foto pasa a 30 días antes de la carga, para que esta misma ronda avise de
     * lo reciente de la demostración. Tras reiniciar, foto = carga - 30 días: no se repite hasta la
     * carga siguiente. Las cuentas sin foto (aún no han hecho la primera ronda) siguen la regla normal.
     * Bases anteriores a la 3.1 no tienen la columna. Requiere 'dynamic' conectada.
     */
    private static function reiniciarSiRecargada(WebUsuario $cuenta): void
    {
        if ($cuenta->avisos_iniciados === null) {
            return;
        }
        // Se mira antes si la columna existe (solo Veolab 3.1 la tiene): no basta con el error de la
        // consulta, porque SQLite devuelve el nombre de una columna inexistente como texto
        if (! VeolabEsquema::tieneColumna('ACCPAR', 'PARTPRU')) {
            return;
        }
        $carga = DB::connection('dynamic')->table('ACCPAR')->where('PAR1COD', 1)->value('PARTPRU');
        if ($carga === null || $carga === '') {
            return;
        }
        try {
            $foto = Carbon::parse($carga, 'Europe/Madrid')->setTimezone(config('app.timezone'))->subDays(30);
        } catch (InvalidFormatException) {
            return;
        }
        if ($foto->lessThanOrEqualTo($cuenta->avisos_iniciados)) {
            return;
        }
        $cuenta->avisos()->delete();
        $cuenta->forceFill(['avisos_iniciados' => $foto])->save();
    }

    /**
     * Notificaciones de Veolab para la cuenta (una por operación y tipo). Si Veolab la vuelve a
     * crear (al notificar otra vez, borra la anterior y crea otra con fecha nueva), el aviso vuelve a
     * estar sin leer y se avisa de nuevo. La primera vez, y las de días anteriores a la foto, en
     * silencio, como los informes. Devuelve cuántas se avisan.
     */
    private static function revisarVeolab(WebUsuario $cuenta, array $ctx, ?string $foto, Carbon $ahora): int
    {
        $notificaciones = VeolabWebInformes::notificacionesCliente($ctx, (string) $cuenta->usuario_delegacion,
            (string) $cuenta->usuario_codigo, self::DIAS_CAMPANA);
        if ($notificaciones === []) {
            return 0;
        }
        $existentes = $cuenta->avisos()->whereIn('tipo', VeolabWebInformes::NOTIFICACIONES_CLIENTE)
            ->whereIn('clave', array_unique(array_column($notificaciones, 'operacion')))->get()
            ->keyBy(fn ($a) => $a->tipo."\x1B".$a->clave);

        $nuevos = 0;
        $vistas = [];
        foreach ($notificaciones as $n) {
            $id = $n['tipo']."\x1B".$n['operacion'];
            // De cada operación y tipo solo cuenta la más reciente (vienen ordenadas)
            if (isset($vistas[$id])) {
                continue;
            }
            $vistas[$id] = true;
            $existente = $existentes[$id] ?? null;
            if ($existente && ($existente->datos['notificada'] ?? null) === $n['fecha']) {
                continue;
            }
            $silencioso = $foto === null || substr($n['fecha'], 0, 10) < $foto;
            $nuevos += $silencioso ? 0 : 1;
            $valores = [
                'datos'         => array_intersect_key($n, array_flip(['analisis', 'descripcion', 'aviso'])) + ['notificada' => $n['fecha']],
                'leido'         => $silencioso ? $ahora : null,
                // Por email no se envían (ver enviarEmail)
                'email_enviado' => $ahora,
                'push_enviado'  => $silencioso ? $ahora : null,
                'created_at'    => $silencioso
                    ? Carbon::parse($n['fecha'], 'Europe/Madrid')->setTimezone(config('app.timezone')) : $ahora,
            ];
            if ($existente) {
                $existente->forceFill($valores)->save();
            } else {
                (new WebAviso)->forceFill($valores + [
                    'web_usuario_id' => $cuenta->id,
                    'tipo'           => $n['tipo'],
                    'clave'          => $n['operacion'],
                    'operacion'      => $n['operacion'],
                ])->save();
            }
        }

        return $nuevos;
    }

    /**
     * Decisiones del laboratorio sobre sus solicitudes (aceptada, rechazada o cancelada; ACCNOT tipo D,
     * ver VeolabWebSolicitudes::decisiones): una por solicitud, como las de Veolab de las operaciones.
     */
    private static function revisarSolicitudes(WebUsuario $cuenta, array $ctx, ?string $foto, Carbon $ahora): int
    {
        $decisiones = VeolabWebSolicitudes::decisiones($ctx, (string) $cuenta->usuario_delegacion, (string) $cuenta->usuario_codigo,
            self::DIAS_CAMPANA);
        if ($decisiones === []) {
            return 0;
        }
        $existentes = $cuenta->avisos()->where('tipo', 'solicitud')
            ->whereIn('clave', array_unique(array_column($decisiones, 'solicitud')))->get()->keyBy('clave');

        $nuevos = 0;
        $vistas = [];
        foreach ($decisiones as $d) {
            if (isset($vistas[$d['solicitud']])) {
                continue;
            }
            $vistas[$d['solicitud']] = true;
            $existente = $existentes[$d['solicitud']] ?? null;
            if ($existente && ($existente->datos['notificada'] ?? null) === $d['fecha']) {
                continue;
            }
            $silencioso = $foto === null || substr($d['fecha'], 0, 10) < $foto;
            $nuevos += $silencioso ? 0 : 1;
            $valores = [
                'datos'         => array_intersect_key($d, array_flip(['solicitud', 'codigo', 'estado', 'fase', 'descripcion']))
                    + ['notificada' => $d['fecha']],
                'leido'         => $silencioso ? $ahora : null,
                // Por email no se envían, como las demás notificaciones de Veolab
                'email_enviado' => $ahora,
                'push_enviado'  => $silencioso ? $ahora : null,
                'created_at'    => $silencioso
                    ? Carbon::parse($d['fecha'], 'Europe/Madrid')->setTimezone(config('app.timezone')) : $ahora,
            ];
            if ($existente) {
                $existente->forceFill($valores)->save();
            } else {
                (new WebAviso)->forceFill($valores + [
                    'web_usuario_id' => $cuenta->id,
                    'tipo'           => 'solicitud',
                    'clave'          => $d['solicitud'],
                    'operacion'      => null,
                ])->save();
            }
        }

        return $nuevos;
    }

    /**
     * Mensajes del laboratorio sin leer (VeolabWebMensajes): un aviso por mensaje, en la campana y por
     * push, nunca por email (es una conversación). Al abrir los mensajes quedan leídos.
     */
    private static function revisarMensajes(WebUsuario $cuenta, array $ctx, ?string $foto, Carbon $ahora): int
    {
        $mensajes = VeolabWebMensajes::paraAvisar($ctx, self::DIAS_CAMPANA);
        if ($mensajes === []) {
            return 0;
        }
        $existentes = $cuenta->avisos()->where('tipo', 'mensaje')->whereIn('clave', array_column($mensajes, 'mensaje'))
            ->pluck('clave')->flip();
        $nuevos = 0;
        $filas = [];
        foreach ($mensajes as $m) {
            if (isset($existentes[$m['mensaje']])) {
                continue;
            }
            $silencioso = $foto === null || substr($m['fecha'], 0, 10) < $foto;
            $nuevos += $silencioso ? 0 : 1;
            $filas[] = [
                'web_usuario_id' => $cuenta->id,
                'tipo'           => 'mensaje',
                'clave'          => $m['mensaje'],
                'operacion'      => null,
                'datos'          => json_encode(array_intersect_key($m, array_flip(['mensaje', 'autor', 'referencia']))),
                'leido'          => $silencioso ? $ahora : null,
                'email_enviado'  => $ahora,
                'push_enviado'   => $silencioso ? $ahora : null,
                'created_at'     => $silencioso
                    ? Carbon::parse($m['fecha'], 'Europe/Madrid')->setTimezone(config('app.timezone')) : $ahora,
                'updated_at'     => $ahora,
            ];
        }
        WebAviso::insertOrIgnore($filas);

        return $nuevos;
    }

    /**
     * Presupuestos por responder o facturas nuevas (VeolabWebPresupuestos/VeolabWebFacturas::paraAvisar):
     * un aviso por documento, en la campana y por push, nunca por email. Lo de antes de la foto se
     * guarda en silencio. Al abrir su ficha queda leído.
     */
    private static function revisarDocumentos(WebUsuario $cuenta, string $tipo, array $lista, ?string $foto, Carbon $ahora): int
    {
        if ($lista === []) {
            return 0;
        }
        $existentes = $cuenta->avisos()->where('tipo', $tipo)->whereIn('clave', array_column($lista, $tipo))
            ->pluck('clave')->flip();
        $nuevos = 0;
        $filas = [];
        foreach ($lista as $d) {
            if (isset($existentes[$d[$tipo]])) {
                continue;
            }
            $silencioso = $foto === null || substr($d['fecha'], 0, 10) < $foto;
            $nuevos += $silencioso ? 0 : 1;
            $filas[] = [
                'web_usuario_id' => $cuenta->id,
                'tipo'           => $tipo,
                'clave'          => $d[$tipo],
                'operacion'      => null,
                'datos'          => json_encode(array_intersect_key($d, array_flip([$tipo, 'codigo', 'descripcion']))),
                'leido'          => $silencioso ? $ahora : null,
                'email_enviado'  => $ahora,
                'push_enviado'   => $silencioso ? $ahora : null,
                'created_at'     => $silencioso
                    ? Carbon::parse($d['fecha'], 'Europe/Madrid')->setTimezone(config('app.timezone')) : $ahora,
                'updated_at'     => $ahora,
            ];
        }
        WebAviso::insertOrIgnore($filas);

        return $nuevos;
    }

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

    /**
     * Título, texto y ruta de la notificación: el aviso si es uno, cuántos si son varios. Nunca
     * lleva resultados ni el texto de las marcas: solo códigos y la descripción.
     */
    private static function contenidoPush(Collection $avisos): array
    {
        if ($avisos->count() === 1) {
            $a = $avisos->first();
            $d = $a->datos ?? [];
            [$titulo, $codigo] = match ($a->tipo) {
                'recibida'  => ['Muestra recibida en el laboratorio', 'Muestra '.($d['analisis'] ?? '')],
                'marcas'    => ['Resultados con avisos', 'Muestra '.($d['analisis'] ?? '')],
                'solicitud' => [match ($d['estado'] ?? '') {
                    'R'     => 'Solicitud rechazada',
                    'C'     => 'Solicitud cancelada',
                    default => 'Solicitud aceptada',
                }, 'Solicitud '.($d['codigo'] ?? '')],
                // Nunca el texto del mensaje: solo quién escribe y sobre qué
                'mensaje'   => ['Mensaje nuevo del laboratorio', implode(' · ', array_filter([$d['autor'] ?? null,
                    self::textoReferencia($d['referencia'] ?? null)]))],
                'presupuesto' => ['Presupuesto nuevo por responder', 'Presupuesto '.($d['codigo'] ?? '')],
                'factura'   => ['Factura nueva', 'Factura '.($d['codigo'] ?? '')],
                default     => ['Nuevo informe disponible', 'Informe '.($d['codigo'] ?? '')],
            };

            return [
                'titulo'   => $titulo,
                'texto'    => implode(' · ', array_filter([$codigo, $d['descripcion'] ?? null])),
                'ruta'     => match ($a->tipo) {
                    'solicitud' => '/solicitudes/'.($d['solicitud'] ?? ''),
                    'mensaje'   => '/mensajes',
                    'presupuesto' => '/presupuestos/'.($d['presupuesto'] ?? ''),
                    'factura'   => '/facturas/'.($d['factura'] ?? ''),
                    default     => '/informes/'.$a->operacion,
                },
                'etiqueta' => match ($a->tipo) {
                    'solicitud' => 'veolab-solicitudes',
                    'mensaje'   => 'veolab-mensajes',
                    'presupuesto' => 'veolab-presupuestos',
                    'factura'   => 'veolab-facturas',
                    default     => 'veolab-informes',
                },
            ];
        }
        if ($avisos->every(fn ($a) => $a->tipo === 'mensaje')) {
            return [
                'titulo'   => $avisos->count().' mensajes nuevos del laboratorio',
                'texto'    => $avisos->map(fn ($a) => $a->datos['autor'] ?? null)->filter()->unique()->take(3)->join(', '),
                'ruta'     => '/mensajes',
                'etiqueta' => 'veolab-mensajes',
            ];
        }
        if (! $avisos->every(fn ($a) => $a->tipo === 'informe')) {
            // Un análisis puede tener varios avisos (recibida, marcas, informe): cada uno, una vez
            $analisis = $avisos->map(fn ($a) => $a->datos['analisis'] ?? '')->filter()->unique()->values();
            $solicitudes = $avisos->where('tipo', 'solicitud')->map(fn ($a) => $a->datos['codigo'] ?? '')->filter()->values();
            $mensajes = $avisos->where('tipo', 'mensaje')->count();
            $codigos = fn (string $tipo, string $nombre) => ($lista = $avisos->where('tipo', $tipo)
                ->map(fn ($a) => $a->datos['codigo'] ?? '')->filter()->values())->isEmpty()
                ? null : $nombre.' '.$lista->take(3)->join(', ').($lista->count() > 3 ? '…' : '');
            $texto = array_filter([
                $analisis->isNotEmpty() ? 'Muestra '.$analisis->take(3)->join(', ').($analisis->count() > 3 ? '…' : '') : null,
                $solicitudes->isNotEmpty() ? 'Solicitud '.$solicitudes->take(3)->join(', ').($solicitudes->count() > 3 ? '…' : '') : null,
                $codigos('presupuesto', 'Presupuesto'),
                $codigos('factura', 'Factura'),
                $mensajes > 0 ? ($mensajes === 1 ? '1 mensaje' : "{$mensajes} mensajes") : null,
            ]);
            // Lleva a lo que haya: análisis, solicitudes, presupuestos, facturas o mensajes
            $primero = $avisos->first(fn ($a) => $a->tipo !== 'informe' && $a->operacion === null);

            return [
                'titulo'   => $avisos->count().' avisos nuevos',
                'texto'    => implode(' · ', $texto),
                'ruta'     => $analisis->isNotEmpty() ? '/informes' : match ($primero?->tipo) {
                    'presupuesto' => '/presupuestos',
                    'factura'     => '/facturas',
                    'mensaje'     => '/mensajes',
                    default       => '/solicitudes',
                },
                'etiqueta' => 'veolab-informes',
            ];
        }

        return [
            'titulo'   => $avisos->count().' informes nuevos',
            'texto'    => 'Muestra '.$avisos->take(3)->map(fn ($a) => $a->datos['analisis'] ?? '')->filter()->join(', ')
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

    /** «Muestra 2026/1234» para la referencia de un mensaje ({tipo, codigo}), o null. */
    private static function textoReferencia(?array $referencia): ?string
    {
        if ($referencia === null) {
            return null;
        }

        return match ($referencia['tipo'] ?? '') {
            'informe'   => 'Muestra ',
            'solicitud' => 'Solicitud ',
            'factura'   => 'Factura ',
            default     => '',
        }.($referencia['codigo'] ?? '');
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
