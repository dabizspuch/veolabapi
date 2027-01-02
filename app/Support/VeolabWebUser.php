<?php

namespace App\Support;

use App\Models\User;
use App\Models\WebEnlace;
use App\Models\WebUsuario;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Comprobaciones y datos de una cuenta de Veolab Web en su laboratorio.
 *
 * Una cuenta solo puede entrar si están activos la cuenta, el servicio
 * contratado por el laboratorio (VeolabServicioWeb, en la aplicación de
 * licencias de SPUCH) y el módulo WEB de Veolab (ACCMOD), y si su
 * usuario de Veolab existe y no está de baja. Se comprueba al entrar y en
 * cada petición, para que una baja en Veolab corte el acceso en el momento
 * (el módulo y el servicio se recuerdan un rato: moduloWeb, VeolabServicioWeb).
 *
 * Desde Veolab 3 el usuario tiene email (ACCUSU.USUCEMA): manda el de
 * Veolab. Una cuenta cuyo usuario tiene ahora otro email deja de valer, y la
 * cuenta se crea o se cambia sola al pedir un enlace con el email nuevo
 * (localizarPorEmail).
 */
class VeolabWebUser
{
    /** Segundos que se recuerda si el módulo WEB está activo en una base (ACCMOD). */
    private const SEGUNDOS_MODULO = 60;

    /** Minutos que se recuerda la versión del logotipo (ACCLGO lo cambia Veolab, no la API). */
    private const MINUTOS_LOGO = 10;

    /** Claves de caché usadas en este proceso (módulo y logotipo), para olvidarlas (tests). */
    private static array $claves = [];

    /**
     * Conecta 'dynamic' a la BD del laboratorio y devuelve la fila ACCUSU del
     * usuario si la cuenta puede usar la web; null si no.
     */
    public static function comprobar(WebUsuario $cuenta): ?object
    {
        $laboratorio = $cuenta->laboratorio;
        if (! $cuenta->activo || ! $laboratorio) {
            return null;
        }

        VeolabTenant::conectar($laboratorio->name);
        if (! self::moduloWeb() || ! VeolabServicioWeb::contratado($laboratorio->name)) {
            return null;
        }

        $columnas = ['DEL3COD', 'USU1COD', 'USUCNOM', 'USUNTIP', 'USUNIDI', 'USUBBAJ',
            'PER2DEL', 'PER2COD', 'EMP2DEL', 'EMP2COD', 'CLI2DEL', 'CLI2COD'];
        $conEmail = self::conEmail();
        if ($conEmail) {
            $columnas[] = 'USUCEMA';
        }
        $usuario = DB::connection('dynamic')->table('ACCUSU')
            ->where('DEL3COD', $cuenta->usuario_delegacion)
            ->where('USU1COD', $cuenta->usuario_codigo)
            ->first($columnas);
        if (! $usuario || $usuario->USUBBAJ === 'T') {
            return null;
        }
        // Si el laboratorio le ha puesto otro email en Veolab, el de esta cuenta ya no vale
        $email = $conEmail ? self::normalizar((string) $usuario->USUCEMA) : '';
        if ($email !== '' && $email !== $cuenta->email) {
            return null;
        }

        return $usuario;
    }

    /**
     * Alta automática: busca el email en ACCUSU.USUCEMA de los laboratorios
     * con el módulo WEB y Veolab Web contratado. Si corresponde a un único usuario de Veolab sin
     * baja, crea su cuenta web (sin contraseña: entrará con el enlace) o, si
     * ese usuario ya tenía una con otro email, se lo cambia. Null si no hay
     * ninguno o hay varios (email repetido: lo resuelve el laboratorio).
     */
    public static function localizarPorEmail(string $email): ?WebUsuario
    {
        $email = self::normalizar($email);
        if ($email === '') {
            return null;
        }

        $encontrados = [];
        foreach (User::orderBy('id')->get() as $laboratorio) {
            try {
                VeolabTenant::conectar($laboratorio->name);
                if (! self::conEmail() || ! self::moduloWeb()) {
                    continue;
                }
                $filas = DB::connection('dynamic')->table('ACCUSU')
                    // Por igualdad, que usa el índice de USUCEMA (la intercalación no distingue mayúsculas ni
                    // espacios finales); la función sobre la columna solo para los guardados con espacios delante
                    ->where(fn ($q) => $q->where('USUCEMA', $email)
                        ->orWhere(fn ($s) => $s->where('USUCEMA', 'like', ' %')->whereRaw('LOWER(TRIM(USUCEMA)) = ?', [$email])))
                    ->where(fn ($q) => $q->whereNull('USUBBAJ')->orWhere('USUBBAJ', '<>', 'T'))
                    ->get(['DEL3COD', 'USU1COD']);
                // El servicio se consulta solo donde está el email: es una petición a spuch.com
                if ($filas->isNotEmpty() && ! VeolabServicioWeb::contratado($laboratorio->name)) {
                    continue;
                }
            } catch (\Throwable $e) {
                ServerError::log('web alta por email '.$laboratorio->name, $e);

                continue;
            }
            foreach ($filas as $fila) {
                $encontrados[] = [$laboratorio, (string) $fila->DEL3COD, (string) $fila->USU1COD];
            }
        }

        if (count($encontrados) !== 1) {
            if (count($encontrados) > 1) {
                ServerError::log('web alta por email', new \RuntimeException(
                    'El email está en '.count($encontrados).' usuarios de Veolab: no se crea la cuenta'));
            }

            return null;
        }

        [$laboratorio, $delegacion, $codigo] = $encontrados[0];
        $cuenta = WebUsuario::where('laboratorio_id', $laboratorio->id)
            ->where('usuario_delegacion', $delegacion)->where('usuario_codigo', $codigo)->first()
            ?? new WebUsuario([
                'laboratorio_id'     => $laboratorio->id,
                'usuario_delegacion' => $delegacion,
                'usuario_codigo'     => $codigo,
                'activo'             => true,
            ]);
        // El laboratorio ha cambiado el email del usuario de Veolab: puede ser otra persona (un
        // usuario reutilizado), así que la contraseña, el «recordar» y los enlaces pendientes de la
        // anterior dejan de valer (y con la huella de la contraseña, también sus sesiones abiertas).
        // Y sus dispositivos: seguirían recibiendo las notificaciones del nuevo
        if ($cuenta->exists && $cuenta->email !== $email) {
            $cuenta->password = null;
            $cuenta->setRememberToken(Str::random(60));
            WebEnlace::anularPendientes($cuenta);
            $cuenta->suscripcionesPush()->delete();
        }
        $cuenta->email = $email;
        $cuenta->save();

        return $cuenta;
    }

    /** Respuesta de GET /api/web/me (y del login): lo que necesita la web. */
    /** Identificador estable del laboratorio de la cuenta que no revela su usuario de la API. */
    public static function idLaboratorio(WebUsuario $cuenta): string
    {
        return substr(hash_hmac('sha256', 'laboratorio|'.$cuenta->laboratorio->id, (string) config('app.key')), 0, 20);
    }

    public static function datos(WebUsuario $cuenta, object $usuario): array
    {
        $db = DB::connection('dynamic');

        $delegacion = self::filaDelegacion((string) $usuario->DEL3COD);

        // Las funcionalidades de un módulo desactivado o sin licencia no cuentan: cada módulo de la
        // API también lo comprueba, y la web no debe ofrecer en el menú lo que luego le niega
        $permisos = [];
        if ($usuario->PER2COD !== null) {
            $sinModulo = array_flip(VeolabPermissions::withoutActiveModule());
            foreach (VeolabPermissions::values((string) $usuario->PER2DEL, (int) $usuario->PER2COD) as $funcion => $valor) {
                $acceso = VeolabPermissions::access($valor);
                if ($acceso !== null && ! isset($sinModulo[$funcion])) {
                    $permisos[$funcion] = $acceso;
                }
            }
        }

        return [
            'email'             => $cuenta->email,
            'nombre'            => (string) ($usuario->USUCNOM ?: $usuario->USU1COD),
            // Identificador opaco del laboratorio (la web lo usa como clave de lo que guarda en el
            // dispositivo); nunca users.name, que es el usuario con el que se entra con su token
            'laboratorio'       => self::idLaboratorio($cuenta),
            // nombre: el interno de la delegación; razon_social: la suya (vacía si no la tiene);
            // laboratorio: cómo la web nombra al laboratorio (nombreLaboratorio); logo: versión del
            // logotipo (para la caché de la web) o null si no tiene
            'delegacion'        => [
                'codigo'       => (string) $usuario->DEL3COD,
                'nombre'       => trim((string) ($delegacion['DELCNOM'] ?? '')),
                'razon_social' => trim((string) ($delegacion['DELCRAS'] ?? '')),
                'laboratorio'  => self::nombreLaboratorio($delegacion),
                'logo'   => self::versionLogo($usuario),
            ],
            'tipo'              => match ((int) $usuario->USUNTIP) {
                1       => 'cliente',
                2       => 'otro',
                default => 'empleado',
            },
            'permisos'          => (object) $permisos,
            'tiene_contrasena'  => $cuenta->password !== null,
            // Condiciones de uso: versión vigente y si esta cuenta ya la ha aceptado
            'condiciones'       => [
                'version'   => (string) config('veolab.web.condiciones_version'),
                'aceptadas' => self::condicionesAceptadas($cuenta),
            ],
            // El laboratorio, responsable del tratamiento de los datos (información de privacidad)
            'responsable'       => self::responsable($cuenta, (string) $usuario->DEL3COD),
            // Avisos de informes nuevos: solo para clientes (push null si el servidor no lo tiene)
            'avisos'            => (int) $usuario->USUNTIP === 1 ? [
                'email'             => $cuenta->avisos_email,
                'email_laboratorio' => (bool) $cuenta->laboratorio->web_avisos_email,
                'push'              => VeolabWebAvisos::clavePublica(),
            ] : null,
            // Fichas del inicio que ha elegido ({fichas, conocidas}) o null, las de por defecto
            'inicio'            => $cuenta->inicio,
        ];
    }

    /** ¿Ha aceptado la cuenta la versión vigente de las condiciones de uso? */
    public static function condicionesAceptadas(WebUsuario $cuenta): bool
    {
        return $cuenta->condiciones_aceptadas !== null
            && $cuenta->condiciones_version === (string) config('veolab.web.condiciones_version');
    }

    /**
     * Datos del laboratorio como responsable del tratamiento: los de la
     * delegación del usuario (ACCDEL, la razón social si la tiene) y la
     * dirección de su política de privacidad: la de la delegación (DELCPRI,
     * Veolab 3.1) o, si no la tiene, la del laboratorio (users.web_privacidad_url).
     */
    public static function responsable(WebUsuario $cuenta, string $delegacion): array
    {
        $fila = self::filaDelegacion($delegacion);
        $dato = fn (string $columna) => trim((string) ($fila[$columna] ?? ''));

        return [
            'nombre'         => self::nombreLaboratorio($fila),
            'nif'            => $dato('DELCNIF'),
            'direccion'      => self::direccionDelegacion($fila),
            'email'          => $dato('DELCEMA'),
            'telefono'       => $dato('DELCTEL'),
            'privacidad_url' => str_starts_with(strtolower($dato('DELCPRI')), 'https://')
                ? $dato('DELCPRI')
                : User::whereKey($cuenta->laboratorio_id)->value('web_privacidad_url'),
        ];
    }

    /** Dirección postal de una fila de ACCDEL en una línea: calle, código postal y población, provincia. */
    public static function direccionDelegacion(array $fila): string
    {
        $dato = fn (string $columna) => trim((string) ($fila[$columna] ?? ''));

        return implode(', ', array_filter([
            $dato('DELCDIR'),
            trim($dato('DELCCOP').' '.$dato('DELCPOB')),
            $dato('DELCPRO'),
        ]));
    }

    /**
     * Fila ACCDEL con los datos del laboratorio para un usuario de esa delegación. Los usuarios
     * de la delegación común (vacía, que no está en ACCDEL) usan los de la primera delegación (la
     * central), como la tienda; vacía si el laboratorio no tiene ninguna.
     */
    public static function filaDelegacion(string $codigo): array
    {
        $db = DB::connection('dynamic');
        $fila = $db->table('ACCDEL')->where('DEL1COD', $codigo)->first()
            ?? ($codigo === '' ? $db->table('ACCDEL')->orderBy('DEL1COD')->first() : null);

        return (array) ($fila ?? []);
    }

    /**
     * Cómo se nombra al laboratorio ante el usuario: la razón social de la delegación; si no la
     * tiene, su nombre, salvo que falte o sea el de serie («Central»); y si no, la empresa con la
     * que está registrado Veolab (ACCPAR.PARCEMP). Vacío si tampoco hay esta.
     */
    public static function nombreLaboratorio(array $delegacion): string
    {
        $razonSocial = trim((string) ($delegacion['DELCRAS'] ?? ''));
        if ($razonSocial !== '') {
            return $razonSocial;
        }
        $nombre = trim((string) ($delegacion['DELCNOM'] ?? ''));
        // Los de serie («Central» y el «Delegación Central» de predef.sql) no lo nombran
        if ($nombre !== '' && ! in_array(mb_strtolower($nombre), ['central', 'delegación central'], true)) {
            return $nombre;
        }
        try {
            return trim((string) DB::connection('dynamic')->table('ACCPAR')->value('PARCEMP'));
        } catch (\Throwable) {
            return ''; // base sin datos de registro
        }
    }

    /** Tipos de imagen del logotipo, por sus primeros bytes. */
    private const TIPOS_LOGO = [
        "\x89PNG"      => 'image/png',
        "\xFF\xD8\xFF" => 'image/jpeg',
        'GIF8'         => 'image/gif',
        'BM'           => 'image/bmp',
    ];

    /**
     * Logotipo de la delegación para la web (ACCLGO, Veolab 3.1): el fichero
     * tal cual, en trozos de LGONTAM bytes numerados desde 1, y su tipo. null
     * si no tiene, si no es una imagen conocida o si la BD aún no tiene la tabla.
     *
     * @return array{contenido: string, tipo: string}|null
     */
    public static function logo(string $delegacion): ?array
    {
        try {
            $trozos = DB::connection('dynamic')->table('ACCLGO')->where('DEL3COD', $delegacion)
                ->where('LGO1COD', '>', 0)->orderBy('LGO1COD')->get(['LGONTAM', 'LGOLIMA']);
        } catch (QueryException) {
            return null;
        }

        $contenido = '';
        foreach ($trozos as $trozo) {
            $contenido .= substr((string) $trozo->LGOLIMA, 0, (int) $trozo->LGONTAM ?: null);
        }
        foreach (self::TIPOS_LOGO as $firma => $tipo) {
            if (str_starts_with($contenido, $firma)) {
                return ['contenido' => $contenido, 'tipo' => $tipo];
            }
        }

        return null;
    }

    /**
     * Logotipo que ve el usuario (fila de ACCUSU): el de su delegación. Un usuario sin delegación
     * (DEL3COD vacío: ve todas, como los clientes) toma el de la delegación de su cliente y, si no
     * hay, el de la primera delegación que tenga logotipo.
     *
     * @return array{contenido: string, tipo: string}|null
     */
    public static function logoDe(object $usuario): ?array
    {
        $delegacion = (string) $usuario->DEL3COD;
        if ($delegacion !== '') {
            return self::logo($delegacion);
        }
        foreach (array_unique(['', (string) ($usuario->CLI2DEL ?? '')]) as $candidata) {
            if ($logo = self::logo($candidata)) {
                return $logo;
            }
        }
        try {
            $primera = DB::connection('dynamic')->table('ACCLGO')->where('DEL3COD', '<>', '')
                ->where('LGO1COD', '>', 0)->orderBy('DEL3COD')->value('DEL3COD');
        } catch (QueryException) {
            return null;
        }

        return $primera === null ? null : self::logo((string) $primera);
    }

    /**
     * Versión del logotipo que ve el usuario (para la caché de la web) o null si no tiene: se
     * recuerda unos minutos por base y delegación, para no leer la imagen entera en cada /me.
     */
    public static function versionLogo(object $usuario): ?string
    {
        $delegacion = (string) $usuario->DEL3COD;
        // Sin delegación, el logotipo depende también de la delegación de su cliente (logoDe)
        $de = $delegacion !== '' ? 'D'.$delegacion : 'C'.(string) ($usuario->CLI2DEL ?? '');
        $clave = 'veolab.web.logo.'.DB::connection('dynamic')->getDatabaseName().'.'.md5($de);
        self::$claves[$clave] = true;
        $version = Cache::memo()->remember($clave, now()->addMinutes(self::MINUTOS_LOGO),
            fn () => ($logo = self::logoDe($usuario)) ? substr(md5($logo['contenido']), 0, 12) : '');

        return $version === '' ? null : $version;
    }

    /** Olvida las cachés por BD (tests). */
    public static function reiniciar(): void
    {
        foreach (array_keys(self::$claves) as $clave) {
            Cache::memo()->forget($clave);
        }
        self::$claves = [];
        VeolabEsquema::olvidar();
    }

    /**
     * ¿Está activo el módulo WEB en la base conectada? Se recuerda un minuto: desactivarlo en
     * Veolab corta el acceso como mucho un minuto después.
     */
    public static function moduloWeb(): bool
    {
        $clave = 'veolab.web.modulo.'.DB::connection('dynamic')->getDatabaseName();
        self::$claves[$clave] = true;

        return (int) Cache::memo()->remember($clave, self::SEGUNDOS_MODULO,
            fn () => DB::connection('dynamic')->table('ACCMOD')->where('MOD1COD', 'WEB')->where('MODBACT', 'T')->exists() ? 1 : 0) === 1;
    }

    private static function conEmail(): bool
    {
        return VeolabEsquema::tieneColumna('ACCUSU', 'USUCEMA');
    }

    private static function normalizar(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
