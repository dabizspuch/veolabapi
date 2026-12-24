<?php

namespace App\Http\Controllers;

use App\Http\Middleware\WebSesion;
use App\Mail\WebContrasenaMail;
use App\Mail\WebEnlaceMail;
use App\Models\WebPush;
use App\Models\WebEnlace;
use App\Models\WebUsuario;
use App\Support\ServerError;
use App\Support\VeolabWebRegistro;
use App\Support\VeolabWebUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Acceso a Veolab Web: sesión por cookie (Sanctum, mismo origen) para cada
 * persona, nunca el token del laboratorio en el navegador.
 *
 * Para no revelar qué emails tienen cuenta, el login falla siempre con el
 * mismo 401 y la petición de enlace responde siempre 202.
 */
class WebAuthController extends Controller
{
    private const CREDENCIALES = 'Credenciales no válidas';

    /** Hash bcrypt de una cadena aleatoria desechada: solo para gastar el mismo tiempo. */
    private const HASH_RELLENO = '$2y$12$SA8wmKeUbK0Cl.n8MdS5SegOvnOS9MdkklboeNnX5yLMGYGdLOjwq';

    /**
     * Clave de sesión con el momento hasta el que, por haber entrado con un enlace, se puede
     * poner otra contraseña sin indicar la actual (quien la ha olvidado entra así).
     */
    private const ENLACE_HASTA = 'web_enlace_hasta';

    /** Minutos que, tras entrar con un enlace, se puede cambiar la contraseña sin la actual */
    private const ENLACE_MINUTOS_CONTRASENA = 60;

    public function login(Request $request)
    {
        if ($error = $this->sinSesion($request)) {
            return $error;
        }
        $validator = Validator::make($request->all(), [
            'email'    => 'required|string|max:255',
            'password' => 'required|string|max:255',
            'remember' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        $email = mb_strtolower(trim($request->input('email')));
        $cuenta = WebUsuario::where('email', $email)->first();
        // La BD da por iguales «josé@…» y «jose@…», pero el límite de intentos los cuenta aparte:
        // solo vale el email tal cual
        if ($cuenta && mb_strtolower(trim((string) $cuenta->email)) !== $email) {
            $cuenta = null;
        }
        $password = (string) $request->input('password');
        // Sin cuenta o sin contraseña se comprueba igualmente un hash, para que el
        // tiempo de respuesta no delate qué emails existen.
        $valida = Hash::check($password, $cuenta?->password ?? self::HASH_RELLENO);
        if (! $cuenta || $cuenta->password === null || ! $valida) {
            if ($cuenta && $cuenta->password !== null) {
                VeolabWebRegistro::accesoFallido($request, $cuenta);
            }

            return response()->json(['message' => self::CREDENCIALES], 401);
        }

        return $this->abrirSesion($request, $cuenta, $request->boolean('remember'), self::CREDENCIALES, false);
    }

    public function logout(Request $request)
    {
        $bd = $request->attributes->get('web_cuenta')->laboratorio->name;
        VeolabWebRegistro::cerrar($request, $bd);
        WebSesion::cerrarConexion($request, $bd);
        Auth::guard('web_usuario')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return response()->json($this->datos($request, $request->attributes->get('web_cuenta'), $request->attributes->get('web_usuario')));
    }

    /**
     * GET /web/delegacion/logo: logotipo de la delegación del usuario, para el
     * menú de la web. La web lo pide con ?v=<versión de /me>, así que se puede
     * guardar en caché mucho tiempo: si cambia, cambia la dirección.
     */
    public function logo(Request $request)
    {
        $logo = VeolabWebUser::logoDe($request->attributes->get('web_usuario'));
        abort_if($logo === null, 404, 'La delegación no tiene logotipo');

        return response($logo['contenido'], 200, [
            'Content-Type'           => $logo['tipo'],
            'Content-Length'         => strlen($logo['contenido']),
            'Cache-Control'          => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** POST /web/enlace: envía un enlace de acceso. Responde 202 exista o no la cuenta. */
    public function enlace(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email'    => 'required|email|max:255',
            'remember' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }

        $email = mb_strtolower(trim($request->input('email')));
        $recordar = $request->boolean('remember');
        // Después de responder: el tiempo de respuesta no delata si la cuenta existe (buscarla en
        // cada laboratorio y enviar el correo tarda) y un email desconocido no retiene la petición
        defer(function () use ($email, $recordar) {
            try {
                // Sin cuenta todavía: se crea sola si el email es el de un único usuario de Veolab
                $cuenta = WebUsuario::where('email', $email)->first();
                // Una variante con acentos del email de una cuenta (la BD las da por iguales) tendría
                // su propio límite de enlaces: no se le envía nada
                if ($cuenta && mb_strtolower(trim((string) $cuenta->email)) !== $email) {
                    return;
                }
                $cuenta ??= VeolabWebUser::localizarPorEmail($email);
                if ($cuenta && VeolabWebUser::comprobar($cuenta)) {
                    $token = WebEnlace::crear($cuenta, $recordar, (int) config('veolab.web.enlace_minutos'));
                    Mail::to($cuenta->email)->send(new WebEnlaceMail($token));
                }
            } catch (\Throwable $e) {
                // El error se registra, pero la respuesta no cambia: no debe delatar la cuenta
                ServerError::log('web enlace', $e);
            }
        });

        return response()->json(['message' => 'Si el email tiene acceso, recibirá un enlace para entrar'], 202);
    }

    /** POST /web/enlace/verificar: abre la sesión con un enlace válido (un solo uso). */
    public function verificarEnlace(Request $request)
    {
        if ($error = $this->sinSesion($request)) {
            return $error;
        }
        $token = $request->input('token');
        $enlace = is_string($token) && $token !== '' && strlen($token) <= 255 ? WebEnlace::gastar($token) : null;
        if (! $enlace) {
            return response()->json(['message' => 'El enlace no es válido o ha caducado'], 401);
        }

        return $this->abrirSesion($request, $enlace->usuario, $enlace->recordar, 'El enlace no es válido o ha caducado', true);
    }

    /**
     * PUT /web/contrasena: fija o cambia la contraseña de la web. Si la cuenta
     * ya tiene una, hay que indicar la actual, salvo en la primera hora tras
     * entrar con un enlace (quien la ha olvidado entra así y pone otra; al
     * entrar con un enlace por primera vez todavía no hay ninguna).
     */
    public function contrasena(Request $request)
    {
        /** @var WebUsuario $cuenta */
        $cuenta = $request->attributes->get('web_cuenta');
        $pideActual = $cuenta->password !== null && ! self::entroConEnlace($request);
        $validator = Validator::make($request->all(), [
            'actual' => $pideActual ? 'required|string' : 'nullable|string',
            // bcrypt solo tiene en cuenta los primeros 72 bytes: más largas darían una falsa seguridad
            'nueva'  => ['required', 'string', 'max:72', Password::min(10)->letters()->numbers()],
            // Suscripción a avisos de este dispositivo, que se conserva (las de los demás se borran)
            'push'   => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => $validator->errors()], 422);
        }
        if ($pideActual && ! Hash::check((string) $request->input('actual'), $cuenta->password)) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => ['actual' => ['La contraseña actual no es correcta']]], 422);
        }

        $primera = $cuenta->password === null;
        $cuenta->password = $request->input('nueva');
        // Invalida las sesiones recordadas («Mantener la sesión iniciada») de otros dispositivos
        $cuenta->setRememberToken(Str::random(60));
        $cuenta->save();
        // Y los enlaces de acceso pendientes: quien pidió uno antes del cambio ya no entra con él
        WebEnlace::anularPendientes($cuenta);
        // El enlace sirve para un solo cambio: el siguiente ya pide la contraseña nueva
        $request->session()->forget(self::ENLACE_HASTA);
        $request->session()->regenerate();
        // Las demás sesiones abiertas de la cuenta se cierran en su siguiente petición (WebSesion)
        WebSesion::guardarHuella($request, $cuenta);
        // Y sus avisos: quien tuvo la sesión un rato y activó las notificaciones en su navegador
        // dejaría de entrar, pero seguiría recibiéndolas
        WebPush::where('web_usuario_id', $cuenta->id)
            ->when(is_string($request->input('push')) && $request->input('push') !== '',
                fn ($q) => $q->where('endpoint_hash', '!=', WebPush::hash((string) $request->input('push'))))
            ->delete();
        // Aviso a la persona, por si no ha sido ella
        $email = $cuenta->email;
        defer(function () use ($email, $primera) {
            try {
                Mail::to($email)->send(new WebContrasenaMail($primera));
            } catch (\Throwable $e) {
                ServerError::log('web aviso contraseña', $e);
            }
        });

        return response()->noContent();
    }

    /**
     * POST /web/condiciones {version}: la persona acepta las condiciones de
     * uso. Se guardan la versión, el momento y la IP como prueba. Solo vale
     * la versión vigente: si la web muestra una anterior, tiene que recargar.
     */
    public function aceptarCondiciones(Request $request)
    {
        $vigente = (string) config('veolab.web.condiciones_version');
        if ($request->input('version') !== $vigente) {
            return response()->json(['message' => 'Datos no válidos', 'errors' => ['version' => ['No es la versión vigente de las condiciones']]], 422);
        }

        /** @var WebUsuario $cuenta */
        $cuenta = $request->attributes->get('web_cuenta');
        $cuenta->forceFill([
            'condiciones_version'   => $vigente,
            'condiciones_aceptadas' => now(),
            'condiciones_ip'        => $request->ip(),
        ])->save();

        return response()->json($this->datos($request, $cuenta, $request->attributes->get('web_usuario')));
    }

    /**
     * Datos del usuario para la web, con `contrasena_sin_actual`: si puede poner otra contraseña
     * sin indicar la actual (sin contraseña todavía, o recién entrado con un enlace).
     */
    private function datos(Request $request, WebUsuario $cuenta, object $usuario): array
    {
        return VeolabWebUser::datos($cuenta, $usuario) + [
            'contrasena_sin_actual' => $cuenta->password === null || self::entroConEnlace($request),
        ];
    }

    /** ¿Se abrió esta sesión con un enlace hace menos de una hora? */
    private static function entroConEnlace(Request $request): bool
    {
        $hasta = $request->hasSession() ? $request->session()->get(self::ENLACE_HASTA) : null;

        return is_int($hasta) && $hasta > now()->getTimestamp();
    }

    private function abrirSesion(Request $request, WebUsuario $cuenta, bool $recordar, string $mensaje, bool $porEnlace)
    {
        try {
            $usuario = VeolabWebUser::comprobar($cuenta);
        } catch (\Exception $e) {
            return ServerError::response('web conexión BD '.$cuenta->laboratorio?->name, $e, 'No se ha podido conectar con la base de datos del laboratorio');
        }
        if (! $usuario) {
            return response()->json(['message' => $mensaje], 401);
        }

        // Licencias: la conexión se registra antes de abrir la sesión, para no dejar
        // una sesión abierta sin licencia. Si había otra conexión en esta sesión, se cierra.
        VeolabWebRegistro::cerrar($request, $cuenta->laboratorio->name);
        WebSesion::cerrarConexion($request, $cuenta->laboratorio->name);
        try {
            $conexion = WebSesion::abrirConexion($request, $cuenta, $usuario);
        } catch (\Exception $e) {
            return ServerError::response('web conexión ACCCNX '.$cuenta->laboratorio?->name, $e, 'No se ha podido registrar la conexión');
        }
        if ($conexion === null) {
            return response()->json(['message' => WebSesion::SIN_LICENCIAS, 'codigo' => 'sin_licencias'], 403);
        }

        Auth::guard('web_usuario')->login($cuenta, $recordar);
        $request->session()->regenerate();
        if ($porEnlace) {
            $request->session()->put(self::ENLACE_HASTA, now()->getTimestamp() + self::ENLACE_MINUTOS_CONTRASENA * 60);
        } else {
            $request->session()->forget(self::ENLACE_HASTA);
        }
        WebSesion::guardarHuella($request, $cuenta);
        WebSesion::guardarConexion($request, $cuenta, $conexion);
        VeolabWebRegistro::abrir($request, $cuenta, $usuario, $conexion);
        $cuenta->forceFill(['ultimo_acceso' => now()])->save();

        return response()->json($this->datos($request, $cuenta, $usuario));
    }

    /**
     * La sesión solo existe en las peticiones de Veolab Web (dominios de
     * SANCTUM_STATEFUL_DOMAINS); desde otro origen no se puede abrir.
     */
    private function sinSesion(Request $request)
    {
        return $request->hasSession()
            ? null
            : response()->json(['message' => 'El acceso por sesión solo está disponible desde Veolab Web'], 400);
    }
}
