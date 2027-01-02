<?php

namespace App\Support;

use App\Models\WebUsuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

/**
 * Registro de cambios de Veolab (Auditoría del sistema) desde Veolab Web, como
 * Veolab 3 (SES_AbrirSesion, SES_CerrarSesion y SES_SucesoAuditoria):
 *  - Entradas: si el laboratorio audita accesos (ACCPAR.PARNAUN > 0), cada
 *    sesión de la web es una sesión de Veolab (ACCSES) del usuario de Veolab de
 *    la persona, con observaciones «Veolab Web · navegador · IP»; al salir se
 *    anota el fin. Una contraseña incorrecta de una cuenta que existe se anota
 *    como acceso fallido (SESBERR).
 *  - Lecturas: si audita lecturas (ACCPAR.PARBAUL), sucesos «L» de esa sesión al
 *    abrir la ficha de un análisis (LABOPE), ver o descargar el PDF de un
 *    informe (LABINF) y exportar el listado. Cada análisis o informe se anota
 *    una vez por sesión, como Veolab con los documentos.
 * El registro nunca impide usar la web: si falla, se anota en el log y sigue.
 */
class VeolabWebRegistro
{
    private const CLAVE = 'web_registro';

    /** Lecturas que se recuerdan por sesión para no repetirlas. */
    private const MAXIMO_LEIDOS = 2000;

    /**
     * Abre el registro de la sesión si falta: al entrar o al volver con «Mantener la sesión
     * iniciada». La BD del laboratorio ya está conectada; $conexion es su fila de ACCCNX.
     */
    public static function abrir(Request $request, WebUsuario $cuenta, object $usuario, ?int $conexion): void
    {
        $bd = $cuenta->laboratorio->name;
        $guardado = $request->session()->get(self::CLAVE);
        if (is_array($guardado) && ($guardado['bd'] ?? null) === $bd) {
            return;
        }

        try {
            $sesion = VeolabAudit::level() > 0 || VeolabAudit::enabled(VeolabAudit::LECTURA)
                ? self::nuevaSesion($usuario, self::observaciones($request))
                : null;
            if ($sesion !== null && $conexion !== null && VeolabAudit::level() > 0 && VeolabConnections::disponible($bd)) {
                // LIC_VincularSesion: la conexión de Gestión de licencias apunta a su sesión
                DB::connection('dynamic')->table('ACCCNX')->where('CNX1COD', $conexion)->update(['SES2COD' => $sesion]);
            }
        } catch (\Exception $e) {
            ServerError::log('web registro de sesión '.$bd, $e);
            $sesion = null;
        }

        $request->session()->put(self::CLAVE, [
            'bd' => $bd, 'del' => (string) $usuario->DEL3COD, 'ses' => $sesion, 'leidos' => [],
        ]);
    }

    /**
     * Cierra el registro de esta sesión, si lo hay (al salir o al cambiar de sesión): anota el
     * fin en ACCSES. Solo si es del laboratorio al que está conectada la BD ($bd).
     */
    public static function cerrar(Request $request, string $bd): void
    {
        $guardado = $request->hasSession() ? $request->session()->pull(self::CLAVE) : null;
        if (! is_array($guardado) || ($guardado['bd'] ?? null) !== $bd || ($guardado['ses'] ?? null) === null) {
            return;
        }

        try {
            if (VeolabAudit::level() > 0) {
                DB::connection('dynamic')->table('ACCSES')
                    ->where('DEL3COD', (string) $guardado['del'])->where('SES1COD', (int) $guardado['ses'])
                    ->update(['SESTFIN' => DB::raw('CURRENT_TIMESTAMP')]);
            }
        } catch (\Exception $e) {
            ServerError::log('web registro cerrar sesión '.$bd, $e);
        }
    }

    /**
     * Contraseña incorrecta de una cuenta que existe: acceso fallido de su usuario de Veolab.
     * Se anota después de responder, para que el tiempo de respuesta no delate la cuenta.
     */
    public static function accesoFallido(Request $request, WebUsuario $cuenta): void
    {
        $observaciones = self::observaciones($request);
        defer(function () use ($cuenta, $observaciones) {
            try {
                $usuario = VeolabWebUser::comprobar($cuenta);
                if ($usuario && VeolabAudit::level() > 0) {
                    self::nuevaSesion($usuario, $observaciones, true);
                }
            } catch (\Exception $e) {
                ServerError::log('web registro acceso fallido '.$cuenta->laboratorio?->name, $e);
            }
        })->always(); // Sin always, Laravel no lo ejecuta en respuestas de error (el 401)
    }

    /**
     * Suceso «Lectura» de la sesión ($fila: el código formateado, como en Veolab). Con $unaVez,
     * solo la primera vez en la sesión. Necesita la petición ya pasada por WebSesion.
     */
    public static function lectura(Request $request, string $tabla, string $fila, bool $unaVez = true): void
    {
        $cuenta = $request->attributes->get('web_cuenta');
        $usuario = $request->attributes->get('web_usuario');
        try {
            if (! $cuenta || ! $usuario || ! VeolabAudit::enabled(VeolabAudit::LECTURA)) {
                return;
            }
            self::abrir($request, $cuenta, $usuario, null);
            $registro = $request->session()->get(self::CLAVE);

            $clave = $tabla.'|'.$fila;
            if ($unaVez && isset($registro['leidos'][$clave])) {
                return;
            }
            // Si al entrar no se auditaba nada, la sesión aún no tiene número
            $registro['ses'] ??= self::nuevaSesion($usuario, self::observaciones($request));

            DB::connection('dynamic')->table('ACCAUD')->insert([
                'AUDTFEC' => DB::raw('CURRENT_TIMESTAMP'),
                'AUDCTIP' => VeolabAudit::LECTURA,
                'AUDCTAB' => mb_substr($tabla, 0, 6),
                'AUDCFIL' => mb_substr($fila, 0, 50),
                'AUDCCAM' => '',
                'AUDCVAM' => '',
                'AUDCVAA' => '',
                'AUDCHAS' => '',
                'SES2COD' => $registro['ses'],
                'DEL2COD' => $registro['del'],
            ]);

            if ($unaVez) {
                if (count($registro['leidos']) >= self::MAXIMO_LEIDOS) {
                    $registro['leidos'] = [];
                }
                $registro['leidos'][$clave] = true;
            }
            $request->session()->put(self::CLAVE, $registro);
        } catch (\Exception $e) {
            ServerError::log('web registro de lectura '.$cuenta?->laboratorio?->name, $e);
        }
    }

    /**
     * Suceso de auditoría de un cambio hecho desde la web (alta, modificación de fila o de campo),
     * en la sesión de Veolab de esta sesión de la web, como SES_SucesoAuditoria: solo si el nivel
     * de auditoría del laboratorio lo pide. Dentro de la transacción del cambio.
     */
    public static function suceso(Request $request, string $tipo, string $tabla, string $fila,
        string $campo = '', ?string $nuevo = '', ?string $anterior = ''): void
    {
        $cuenta = $request->attributes->get('web_cuenta');
        $usuario = $request->attributes->get('web_usuario');
        if (! $cuenta || ! $usuario || ! VeolabAudit::enabled($tipo)) {
            return;
        }
        self::abrir($request, $cuenta, $usuario, null);
        $registro = $request->session()->get(self::CLAVE);
        if (($registro['ses'] ?? null) === null) {
            $registro['ses'] = self::nuevaSesion($usuario, self::observaciones($request));
            $request->session()->put(self::CLAVE, $registro);
        }

        DB::connection('dynamic')->table('ACCAUD')->insert([
            'AUDTFEC' => DB::raw('CURRENT_TIMESTAMP'),
            'AUDCTIP' => $tipo,
            'AUDCTAB' => mb_substr($tabla, 0, 6),
            'AUDCFIL' => mb_substr($fila, 0, 50),
            'AUDCCAM' => mb_substr($campo, 0, 13),
            'AUDCVAM' => mb_substr((string) $nuevo, 0, VeolabAudit::valueLength()),
            'AUDCVAA' => mb_substr((string) $anterior, 0, VeolabAudit::valueLength()),
            'AUDCHAS' => '',
            'SES2COD' => $registro['ses'],
            'DEL2COD' => $registro['del'],
        ]);
    }

    /**
     * Número de sesión de Veolab (DBS_Autoincremento de ACCSES en la delegación del usuario).
     * Si se auditan accesos, también su fila en ACCSES; un acceso fallido queda ya cerrado.
     */
    private static function nuevaSesion(object $usuario, string $observaciones, bool $fallido = false): int
    {
        $delegacion = (string) $usuario->DEL3COD;

        return DB::connection('dynamic')->transaction(function () use ($usuario, $delegacion, $observaciones, $fallido) {
            $sesion = VeolabCodes::next('ACCSES', '', $delegacion);
            if (VeolabAudit::level() > 0) {
                DB::connection('dynamic')->table('ACCSES')->insert([
                    'DEL3COD' => $delegacion,
                    'SES1COD' => $sesion,
                    'SESTINI' => DB::raw('CURRENT_TIMESTAMP'),
                    'SESTFIN' => $fallido ? DB::raw('CURRENT_TIMESTAMP') : null,
                    'SESBERR' => $fallido ? 'T' : 'F',
                    'SESBWIN' => 'F',
                    'SESBCON' => 'F',
                    'SESCOBS' => $observaciones,
                    'USU2COD' => (string) $usuario->USU1COD,
                ]);
            }

            return $sesion;
        });
    }

    /** «Veolab Web · Chrome en Windows · 1.2.3.4» (SESCOBS es de 100 caracteres). */
    private static function observaciones(Request $request): string
    {
        $partes = array_filter(['Veolab Web', self::navegador((string) $request->userAgent()), (string) $request->ip()]);

        return mb_substr(implode(' · ', $partes), 0, 100);
    }

    /** Navegador y sistema a partir del User-Agent («Safari en iPhone»), o '' si no se reconoce. */
    public static function navegador(string $agente): string
    {
        $navegador = match (true) {
            str_contains($agente, 'Edg/') || str_contains($agente, 'EdgA/') || str_contains($agente, 'EdgiOS/') => 'Edge',
            str_contains($agente, 'OPR/') || str_contains($agente, 'Opera') => 'Opera',
            str_contains($agente, 'SamsungBrowser/') => 'Samsung Internet',
            str_contains($agente, 'Firefox/') || str_contains($agente, 'FxiOS/') => 'Firefox',
            str_contains($agente, 'Chrome/') || str_contains($agente, 'CriOS/') => 'Chrome',
            str_contains($agente, 'Safari/') => 'Safari',
            default => '',
        };
        $sistema = match (true) {
            str_contains($agente, 'iPhone') => 'iPhone',
            str_contains($agente, 'iPad') => 'iPad',
            str_contains($agente, 'Android') => 'Android',
            str_contains($agente, 'Windows') => 'Windows',
            str_contains($agente, 'Mac OS X') || str_contains($agente, 'Macintosh') => 'Mac',
            str_contains($agente, 'CrOS') => 'ChromeOS',
            str_contains($agente, 'Linux') => 'Linux',
            default => '',
        };

        return trim($navegador.($navegador !== '' && $sistema !== '' ? ' en ' : '').$sistema);
    }
}
