<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Mensajería de Veolab 3 (MENMEN, módulo MEN) para lo que no pasa por /api/v2/mensajes: un usuario
 * cliente escribe al buzón del laboratorio (destino vacío, tipo C) y se avisa (ACCAVI tipo M) a los
 * empleados que atienden mensajes de clientes, como Mensajeria.Enviar. Antes de Veolab 3 no existe
 * el buzón de clientes y no se envía nada.
 */
class VeolabMessages
{
    /** Bits de PYFNACC de MEN_MEN: privilegio especial 1 (todos) y 2 (propios y de clientes). */
    public const ACCESO_CLIENTES = 4 | 8;

    /** ¿Se pueden enviar mensajes de clientes al laboratorio? */
    public static function customerDeskAvailable(): bool
    {
        $db = DB::connection('dynamic');

        return VeolabVersion::isV3() && VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'MEN');
    }

    /**
     * Mensaje del usuario cliente al laboratorio, con su aviso; nada si la mensajería no está disponible.
     * $reference: columnas de la operación, solicitud o factura sobre la que trata (OPE2*, SOL2* o FAC2*,
     * Veolab 3.1). Devuelve el código del mensaje, o null si no se envió.
     */
    public static function fromCustomer(string $delegation, string $user, string $text, array $reference = []): ?int
    {
        if (! self::customerDeskAvailable() || trim($text) === '') {
            return null;
        }
        $db = DB::connection('dynamic');
        $date = (string) $db->selectOne('SELECT CURRENT_TIMESTAMP AS n')->n;
        $code = VeolabCodes::next('MENMEN', '', $delegation);
        $db->table('MENMEN')->insert([
            'DEL3COD' => $delegation,
            'MEN1COD' => $code,
            'MENCDES' => $text,
            'MENTENV' => $date,
            'USO2DEL' => $delegation,
            'USO2COD' => $user,
            'USD2DEL' => '',
            'USD2COD' => '',
            'MENCTIP' => 'C',
        ] + $reference);
        self::notifyCustomerDesk($delegation, $date, $delegation, $code);

        return $code;
    }

    /** Aviso a los empleados que atienden a clientes: los de la delegación del cliente y los comunes. */
    public static function notifyCustomerDesk(string $originDelegation, string $date, string $messageDelegation, int $messageCode): void
    {
        $query = DB::connection('dynamic')->table('ACCUSU')
            ->join('ACCPYF', function ($j) {
                $j->on('ACCPYF.PER3COD', '=', 'ACCUSU.PER2COD')->on('ACCPYF.DEL3COD', '=', 'ACCUSU.PER2DEL');
            })
            ->where('ACCPYF.FUN3COD', 'MEN_MEN')
            ->whereRaw('(ACCPYF.PYFNACC & ?) <> 0', [self::ACCESO_CLIENTES])
            ->where(fn ($q) => $q->where('ACCUSU.USUBBAJ', '<>', 'T')->orWhereNull('ACCUSU.USUBBAJ'))
            ->where(fn ($q) => $q->where('ACCUSU.USUNTIP', '<>', 1)->orWhereNull('ACCUSU.USUNTIP'));
        // Un cliente común lo ven todos
        if ($originDelegation !== '') {
            $query->where(fn ($q) => $q->where('ACCUSU.DEL3COD', $originDelegation)->orWhere('ACCUSU.DEL3COD', ''));
        }
        foreach ($query->get(['ACCUSU.DEL3COD', 'ACCUSU.USU1COD']) as $employee) {
            self::notice((string) $employee->DEL3COD, (string) $employee->USU1COD, $date, $messageDelegation, $messageCode);
        }
    }

    /** Aviso de mensaje (ACCAVI tipo M) a un usuario. */
    public static function notice(string $delegation, string $user, string $date, string $messageDelegation, int $messageCode): void
    {
        DB::connection('dynamic')->table('ACCAVI')->insert([
            'DEL3COD' => $delegation,
            'AVI1COD' => VeolabCodes::next('ACCAVI', '', $delegation),
            'AVITFEC' => $date,
            'AVICTIP' => 'M',
            'USU2DEL' => $delegation,
            'USU2COD' => $user,
            'MEN2DEL' => $messageDelegation,
            'MEN2COD' => $messageCode,
        ]);
    }
}
