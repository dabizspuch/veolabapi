<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Registro de la tienda desde Veolab (Configurar tienda). El usuario de MySQL del laboratorio solo ve
 * su base, así que lo común a todos lo guarda la API en la suya: el identificador de la dirección, que
 * no se puede repetir, y los datos de Redsys, con la clave cifrada.
 *
 * Quién llama se demuestra sin contraseñas nuevas: Veolab escribe antes un código al azar en
 * LABTIE.TIECCDG, con la hora del servidor en TIETCDG, y lo envía. Solo puede hacerlo quien ya escribe
 * en la base de ese laboratorio. Vale dos minutos y una vez.
 */
class VeolabTiendaRegistro
{
    private const SEGUNDOS = 120;

    /**
     * Comprueba y guarda. Devuelve '' o el código del error: noAutorizado, sinConexion, sinServicio, sinTienda,
     * identificadorNoValido, identificadorOcupado, comercioNoValido, claveNecesaria, claveNoValida.
     */
    public static function registrar(array $datos): string
    {
        $laboratorio = self::identificar($datos);
        if (is_string($laboratorio)) {
            return $laboratorio;
        }

        $identificador = mb_strtolower(trim((string) $datos['identificador']));
        if (! VeolabTienda::identificadorValido($identificador)) {
            return 'identificadorNoValido';
        }
        // Ocupado también si lo tuvo antes otro laboratorio: sus enlaces siguen funcionando
        if (User::where('tienda', $identificador)->where('id', '<>', $laboratorio->id)->exists()
            || DB::table('tienda_identificadores')->where('identificador', $identificador)->where('user_id', '<>', $laboratorio->id)->exists()) {
            return 'identificadorOcupado';
        }
        if (! empty($datos['comprobar'])) {
            return '';
        }
        if (! VeolabServicioWeb::contratado($laboratorio->name)) {
            return 'sinServicio';
        }
        if (! VeolabServicioWeb::contratado($laboratorio->name, VeolabServicioWeb::TIENDA)) {
            return 'sinTienda';
        }
        $redsys = self::redsys($laboratorio, $datos);
        if (is_string($redsys)) {
            return $redsys;
        }
        $anterior = (string) $laboratorio->tienda;
        try {
            if (($redsys['tienda_redsys_real'] ?? false) && ! $laboratorio->tienda_redsys_real) {
                VeolabTiendaPago::anularPruebas($laboratorio);
            }
        } catch (\Throwable $e) {
            ServerError::log('tienda anular pruebas '.$laboratorio->name, $e);

            return 'sinConexion';
        }
        try {
            // Abierta aquí: si acepta visitas lo decide el laboratorio en LABTIE.TIEBACT
            $laboratorio->forceFill(['tienda' => $identificador, 'tienda_activa' => true] + $redsys)->save();
        } catch (UniqueConstraintViolationException) {
            return 'identificadorOcupado';      // Otro laboratorio lo ha registrado a la vez
        }
        if ($anterior !== '' && $anterior !== $identificador) {
            DB::table('tienda_identificadores')->insertOrIgnore(['identificador' => $anterior, 'user_id' => $laboratorio->id, 'created_at' => now()]);
        }

        return '';
    }

    /**
     * El laboratorio que dice ser (`bd`), con su base conectada y su `codigo` comprobado; si no, el código del error.
     * $donde: tabla, clave y columnas en las que Veolab deja el código (la verificación de informes usa LABCON).
     */
    public static function identificar(array $datos, array $donde = ['LABTIE', 'TIE1COD', 'TIECCDG', 'TIETCDG']): User|string
    {
        $laboratorio = User::where('name', $datos['bd'])->first();
        if (! $laboratorio) {
            return 'noAutorizado';
        }
        try {
            VeolabTenant::conectar($laboratorio->name);

            return self::autorizado((string) $datos['codigo'], $donde) ? $laboratorio : 'noAutorizado';
        } catch (\Throwable $e) {
            ServerError::log('tienda configuracion '.$laboratorio->name, $e);

            return 'sinConexion';
        }
    }

    /** El código es el de la base del laboratorio y es reciente. Al usarlo se borra. */
    private static function autorizado(string $codigo, array $donde): bool
    {
        $db = DB::connection('dynamic');
        [$tabla, $clave, $columna, $hora] = $donde;
        if (strlen($codigo) < 32 || ! VeolabEsquema::tieneColumna($tabla, $columna)) {
            return false;
        }
        // Las dos horas son del servidor de la base: no influyen el reloj del PC ni la zona de la API
        $fila = $db->table($tabla)->where($clave, 1)->selectRaw("{$columna} AS CODIGO, {$hora} AS HORA, CURRENT_TIMESTAMP AS AHORA")->first();
        if (! $fila || ! hash_equals((string) $fila->CODIGO, $codigo) || (string) $fila->HORA === '') {
            return false;
        }
        $edad = strtotime((string) $fila->AHORA) - strtotime((string) $fila->HORA);
        $borrado = $db->table($tabla)->where($clave, 1)->where($columna, $codigo)->update([$columna => null, $hora => null]);

        return $borrado === 1 && $edad >= -5 && $edad <= self::SEGUNDOS;
    }

    /** Columnas de Redsys que guardar, o el código del error. Sin comercio, la tienda no cobra con tarjeta. */
    private static function redsys(User $laboratorio, array $datos): array|string
    {
        $comercio = trim((string) ($datos['comercio'] ?? ''));
        if ($comercio === '') {
            return ['tienda_redsys_comercio' => null, 'tienda_redsys_terminal' => null, 'tienda_redsys_clave' => null, 'tienda_redsys_real' => false];
        }
        $terminal = trim((string) ($datos['terminal'] ?? '')) ?: '1';
        if (! preg_match('/^\d{1,15}$/', $comercio) || ! preg_match('/^\d{1,3}$/', $terminal)) {
            return 'comercioNoValido';
        }
        $real = (bool) ($datos['real'] ?? false);
        $clave = trim((string) ($datos['clave'] ?? ''));
        if ($clave === '') {
            // La clave es de ese comercio, terminal y entorno: si cambia alguno, hay que darla otra vez
            $misma = (string) $laboratorio->tienda_redsys_clave !== '' && $comercio === (string) $laboratorio->tienda_redsys_comercio
                && $terminal === (string) $laboratorio->tienda_redsys_terminal && $real === (bool) $laboratorio->tienda_redsys_real;

            if ($misma) {
                return [];
            }
            // El comercio de los datos de prueba de Veolab funciona sin escribir su clave, solo en el entorno de pruebas
            if ($comercio !== Redsys::COMERCIO_PRUEBAS || $real) {
                return 'claveNecesaria';
            }
            $clave = Redsys::CLAVE_PRUEBAS;
        }
        if (! Redsys::claveValida($clave)) {
            return 'claveNoValida';
        }

        return ['tienda_redsys_comercio' => $comercio, 'tienda_redsys_terminal' => $terminal, 'tienda_redsys_clave' => $clave, 'tienda_redsys_real' => $real];
    }
}
