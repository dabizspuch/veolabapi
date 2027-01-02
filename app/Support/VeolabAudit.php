<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Auditoría de Veolab (ACCAUD), replicando SES_SucesoAuditoria:
 *  - Nivel en ACCPAR.PARNAUN: 0 desactivado, 1 accesos, 2 registro, 3 campo.
 *  - I (alta) y B (borrado) con nivel >= 2; F (modificación de fila) solo con
 *    nivel 2; C (modificación de campo, con valor nuevo/anterior) solo con 3.
 *  - V (facturación / Verifactu): con ACCPAR.PARBAUF o licencia Verifactu,
 *    sea cual sea el nivel. Van encadenados por hash (ACCHAS 'AUD').
 *  - Cada token de la API es una sesión de Veolab (ACCSES) con observaciones
 *    "API REST v2 (token N)", así que en Veolab se ve el origen del cambio;
 *    la cabecera X-Veolab-Sesion añade quién lo hace (ver session()).
 * Debe llamarse dentro de la transacción del cambio auditado.
 */
class VeolabAudit
{
    public const INSERCION = 'I';
    public const BORRADO = 'B';
    public const MODIFICACION_FILA = 'F';
    public const MODIFICACION_CAMPO = 'C';
    public const MODIFICACION = 'M'; // de fila y de campo a la vez
    public const VERIFACTU = 'V';
    public const LECTURA = 'L'; // solo Veolab Web (VeolabWebRegistro)

    private static array $levels = [];
    private static array $billing = [];
    private static array $reads = [];
    private static array $sessions = [];
    private static array $valueLengths = [];

    /** Nivel de auditoría del laboratorio (ACCPAR.PARNAUN). */
    public static function level(): int
    {
        $db = DB::connection('dynamic')->getDatabaseName();

        return self::$levels[$db] ??= (int) DB::connection('dynamic')->table('ACCPAR')->value('PARNAUN');
    }

    /** ProcedeRegistroAuditoria. */
    public static function enabled(string $type): bool
    {
        return match ($type) {
            self::MODIFICACION_FILA  => self::level() === 2,
            self::MODIFICACION_CAMPO => self::level() === 3,
            self::VERIFACTU          => self::billingAudited(),
            self::LECTURA            => self::readsAudited(),
            default                  => self::level() >= 2,
        };
    }

    /** ¿Audita lecturas el laboratorio? (ACCPAR.PARBAUL, «Auditar lecturas» en Veolab). */
    private static function readsAudited(): bool
    {
        $db = DB::connection('dynamic')->getDatabaseName();

        return self::$reads[$db] ??= DB::connection('dynamic')->table('ACCPAR')->value('PARBAUL') === 'T';
    }

    /** Olvida la configuración leída de cada BD (tests). */
    public static function reset(): void
    {
        self::$levels = self::$billing = self::$reads = self::$sessions = self::$valueLengths = [];
    }

    /**
     * Largo de AUDCVAM y AUDCVAA (SES_ObtenLongitudValorAuditoria): 255 si la auditoría vigente y la
     * archivada están ampliadas; si no, 50. Al archivar se copian filas completas de una a otra.
     */
    public static function valueLength(): int
    {
        $db = DB::connection('dynamic');

        return self::$valueLengths[$db->getDatabaseName()] ??= (function () use ($db) {
            try {
                $lengths = [];
                foreach (['ACCAUD', 'ACAAUD'] as $table) {
                    foreach ($db->getSchemaBuilder()->getColumns($table) as $column) {
                        if (in_array(strtoupper($column['name']), ['AUDCVAM', 'AUDCVAA'], true)) {
                            $lengths[] = preg_match('/\((\d+)\)/', (string) $column['type'], $m) ? (int) $m[1] : 0;
                        }
                    }
                }

                return count($lengths) === 4 && min($lengths) >= 255 ? 255 : 50;
            } catch (\Exception) {
                return 50;
            }
        })();
    }

    /** Registra un suceso si el nivel configurado lo requiere. */
    public static function record(string $type, string $table, string $row, string $field = '', ?string $new = '', ?string $old = ''): void
    {
        if (! self::enabled($type)) {
            return;
        }

        $values = [
            'AUDCTIP' => $type,
            'AUDCTAB' => mb_substr($table, 0, 6),
            'AUDCFIL' => mb_substr($row, 0, 50),
            'AUDCCAM' => mb_substr($field, 0, 13),
            'AUDCVAM' => mb_substr((string) $new, 0, self::valueLength()),
            'AUDCVAA' => mb_substr((string) $old, 0, self::valueLength()),
        ];

        DB::connection('dynamic')->table('ACCAUD')->insert($values + [
            'AUDTFEC' => DB::raw('NOW()'),
            'AUDCHAS' => $type === self::VERIFACTU ? self::chainHash($values) : '',
            'SES2COD' => self::session(),
            'DEL2COD' => '',
        ]);
    }

    /**
     * Suceso de facturación (SES_SUCESO_VERIFACTU): $message es la clave del
     * texto de Veolab ("$ESPVER003" = nuevo presupuesto...).
     */
    public static function verifactu(string $table, string $row, string $message, string $detail = '', string $previous = ''): void
    {
        self::record(self::VERIFACTU, $table, $row, $message, $detail, $previous);
    }

    /**
     * ProcedeRegistroAuditoria, sucesos V: "auditar facturación" (PARBAUF) o
     * licencia Verifactu; sin licencia legible también (ver VeolabLicense).
     */
    private static function billingAudited(): bool
    {
        $db = DB::connection('dynamic')->getDatabaseName();

        return self::$billing[$db] ??= DB::connection('dynamic')->table('ACCPAR')->value('PARBAUF') === 'T'
            || VeolabLicense::isVerifactu('dynamic', $db);
    }

    /**
     * SES_GenerarHashAuditoria: SHA-256 (UTF-8, hexadecimal en minúsculas) de
     * "tipo|tabla|fila|campo|nuevo|anterior|hash anterior" con los valores ya
     * recortados; el último hash se guarda en ACCHAS 'AUD', que se bloquea
     * hasta el commit para que la cadena siga el orden de los registros.
     */
    private static function chainHash(array $values): string
    {
        $db = DB::connection('dynamic');
        $last = $db->table('ACCHAS')->where('HAS1COD', 'AUD')->lockForUpdate()->first();

        $hash = hash('sha256', implode('|', $values).'|'.mb_substr((string) ($last->HASCULT ?? ''), 0, 64));

        if ($last) {
            $db->table('ACCHAS')->where('HAS1COD', 'AUD')->update(['HASCULT' => $hash]);
        } else {
            $db->table('ACCHAS')->insert(['HAS1COD' => 'AUD', 'HASCULT' => $hash]);
        }

        return $hash;
    }

    /**
     * Valor auditado como lo escribe Veolab: las fechas de la BD (ISO) pasan a
     * formato de CStr(Date) de VB en español: "25/09/2026 9:00:00", o solo
     * "25/09/2026" si la hora es 00:00:00.
     */
    public static function value($value): string
    {
        $value = (string) ($value ?? '');

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2}))?$/', $value, $m)) {
            $date = "{$m[3]}/{$m[2]}/{$m[1]}";
            if (isset($m[4]) && "{$m[4]}{$m[5]}{$m[6]}" !== '000000') {
                $date .= ' '.((int) $m[4]).":{$m[5]}:{$m[6]}";
            }

            return $date;
        }

        return $value;
    }

    /** Cabecera con la que el cliente anota quién hace el cambio (SESCOBS). */
    public const SESSION_HEADER = 'X-Veolab-Sesion';

    /** Quién actúa, puesto por código (rutas web): sustituye a la cabecera X-Veolab-Sesion. */
    private static ?string $actor = null;

    /**
     * Anota quién hace los cambios siguientes (p. ej. el usuario de Veolab de
     * Veolab Web), como la cabecera X-Veolab-Sesion; null vuelve a la cabecera.
     * Lo usan las clases de apoyo que reciben el usuario como parámetro.
     */
    public static function actingAs(?string $actor): void
    {
        self::$actor = ($actor === null || trim($actor) === '') ? null : $actor;
    }

    /** record() anotando quién actúa ($actor null = el de siempre: la cabecera o actingAs). */
    public static function recordAs(?string $actor, string $type, string $table, string $row, string $field = '', ?string $new = '', ?string $old = ''): void
    {
        if ($actor === null || trim($actor) === '') {
            self::record($type, $table, $row, $field, $new, $old);

            return;
        }
        $previous = self::$actor;
        self::$actor = $actor;
        try {
            self::record($type, $table, $row, $field, $new, $old);
        } finally {
            self::$actor = $previous;
        }
    }

    /**
     * Sesión de Veolab del token actual; se crea en ACCSES la primera vez.
     * Con la cabecera X-Veolab-Sesion el texto se añade a las observaciones
     * ("API REST v2 (token N) - texto"), y cada texto distinto es otra sesión:
     * así se distinguen usuarios externos sin reescribir sesiones ya auditadas.
     */
    private static function session(): int
    {
        $token = request()->user()?->currentAccessToken()?->id;
        $observations = 'API REST v2 (token '.($token ?? '-').')';

        $label = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) (self::$actor ?? request()->header(self::SESSION_HEADER, ''))));
        if ($label !== '') {
            $observations = mb_substr($observations.' - '.$label, 0, 100); // SESCOBS varchar(100)
        }

        $key = DB::connection('dynamic')->getDatabaseName().'.'.$observations;

        if (isset(self::$sessions[$key])) {
            return self::$sessions[$key];
        }

        $existing = DB::connection('dynamic')->table('ACCSES')
            ->where('DEL3COD', '')->where('SESCOBS', $observations)->value('SES1COD');

        if ($existing === null) {
            $existing = VeolabCodes::next('ACCSES', '', '');
            DB::connection('dynamic')->table('ACCSES')->insert([
                'DEL3COD' => '',
                'SES1COD' => $existing,
                'SESTINI' => DB::raw('NOW()'),
                'SESBERR' => 'F',
                'SESBWIN' => 'F',
                'SESBCON' => 'F',
                'SESCOBS' => $observations,
                'USU2COD' => '',
            ]);
        }

        return self::$sessions[$key] = (int) $existing;
    }
}
