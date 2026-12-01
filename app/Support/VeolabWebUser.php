<?php

namespace App\Support;

use App\Models\WebUsuario;
use Illuminate\Support\Facades\DB;

/**
 * Comprobaciones y datos de una cuenta de Veolab Web en su laboratorio.
 *
 * Una cuenta solo puede entrar si están activos la cuenta, el servicio del
 * laboratorio (users.web_activa) y el módulo WEB de Veolab (ACCMOD), y si su
 * usuario de Veolab existe y no está de baja. Se comprueba al entrar y en
 * cada petición, para que una baja en Veolab corte el acceso en el momento.
 */
class VeolabWebUser
{
    /**
     * Conecta 'dynamic' a la BD del laboratorio y devuelve la fila ACCUSU del
     * usuario si la cuenta puede usar la web; null si no.
     */
    public static function comprobar(WebUsuario $cuenta): ?object
    {
        $laboratorio = $cuenta->laboratorio;
        if (! $cuenta->activo || ! $laboratorio || ! $laboratorio->web_activa) {
            return null;
        }

        VeolabTenant::conectar($laboratorio->name);
        $db = DB::connection('dynamic');

        $moduloWeb = $db->table('ACCMOD')->where('MOD1COD', 'WEB')->where('MODBACT', 'T')->exists();
        if (! $moduloWeb) {
            return null;
        }

        $usuario = $db->table('ACCUSU')
            ->where('DEL3COD', $cuenta->usuario_delegacion)
            ->where('USU1COD', $cuenta->usuario_codigo)
            ->first(['DEL3COD', 'USU1COD', 'USUCNOM', 'USUNTIP', 'USUNIDI', 'USUBBAJ',
                'PER2DEL', 'PER2COD', 'EMP2DEL', 'EMP2COD', 'CLI2DEL', 'CLI2COD']);
        if (! $usuario || $usuario->USUBBAJ === 'T') {
            return null;
        }

        return $usuario;
    }

    /** Respuesta de GET /api/web/me (y del login): lo que necesita la web. */
    public static function datos(WebUsuario $cuenta, object $usuario): array
    {
        $db = DB::connection('dynamic');

        $delegacion = $db->table('ACCDEL')->where('DEL1COD', $usuario->DEL3COD)->value('DELCNOM');

        $permisos = [];
        if ($usuario->PER2COD !== null) {
            foreach (VeolabPermissions::values((string) $usuario->PER2DEL, (int) $usuario->PER2COD) as $funcion => $valor) {
                $acceso = VeolabPermissions::access($valor);
                if ($acceso !== null) {
                    $permisos[$funcion] = $acceso;
                }
            }
        }

        return [
            'email'       => $cuenta->email,
            'nombre'      => (string) ($usuario->USUCNOM ?: $usuario->USU1COD),
            'laboratorio' => $cuenta->laboratorio->name,
            'delegacion'  => ['codigo' => (string) $usuario->DEL3COD, 'nombre' => (string) ($delegacion ?? '')],
            'tipo'        => match ((int) $usuario->USUNTIP) {
                1       => 'cliente',
                2       => 'otro',
                default => 'empleado',
            },
            'permisos'    => (object) $permisos,
        ];
    }
}
