<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Códigos de Veolab: contador de claves técnicas (ACCCLT) y formato de código
 * configurado por tabla (ACCCFC), replicando DBS_Autoincremento y
 * PAR_FormatoCodigo. Trabaja siempre sobre la conexión 'dynamic'.
 */
class VeolabCodes
{
    /** Configuración de ACCCFC por BD y tabla (false = la tabla no tiene). */
    private static array $config = [];

    /** Numeraciones (BD.tabla, con o sin serie) cuya tabla no permite comprobar si un código existe. */
    private static array $unchecked = [];

    /** Códigos ocupados seguidos antes de recolocar el contador tras el mayor (como el escritorio). */
    private const REALIGN_ATTEMPTS = 25;

    /**
     * Tablas cuya clave no sigue la convención DEL3COD + xxx1SER + xxx1COD:
     * [columna de la delegación del contador, columna de su serie, columna del
     * código, ¿se comprueba cada código?]. null = el contador no usa esa parte.
     * LABFEP no se comprueba código a código: no tiene índice por el código y
     * las fechas se crean por cientos; solo se mira su máximo al crear el contador.
     */
    private const KEYS = [
        'ACCCNX' => [null, null, 'CNX1COD', true],
        'ACCFIR' => [null, null, 'FIR1COD', true],
        'AGEAGE' => ['USU3DEL', 'USU3COD', 'AGE1COD', true],
        'AGEFEC' => ['USU3DEL', 'USU3COD', 'FEC1COD', true],
        'CLISEG' => ['CLI3DEL', null, 'SEG1COD', true],
        'SINEVA' => ['PRO3DEL', null, 'EVA1COD', true],
        'LABFEP' => ['PLO3DEL', null, 'FEP1COD', false],
    ];

    /**
     * Siguiente valor del contador (DBS_Autoincremento, rama ACCCLT).
     * DEBE llamarse dentro de una transacción: bloquea la fila con FOR UPDATE.
     * Con múltiplo > 1 el código salta de múltiplo en múltiplo conservando el
     * resto (reparto de rangos entre instalaciones).
     */
    public static function next(string $table, string $series, string $delegation, int $multiple = 1): int
    {
        // Fuera de una transacción el FOR UPDATE no retiene la fila: si un puesto suma entre la
        // lectura y la escritura, el contador quedaría por detrás y daría un código ya usado
        if (DB::connection('dynamic')->transactionLevel() === 0) {
            return DB::connection('dynamic')->transaction(fn () => self::next($table, $series, $delegation, $multiple));
        }

        $table = substr($table, 0, 6);
        $series = substr($series, 0, 15);
        $delegation = substr($delegation, 0, 10);

        $where = ['DEL3COD' => $delegation, 'CLTCTAB' => $table, 'CLTCSER' => $series];
        [$row, $created] = self::lockRow($where);

        if ($created) {
            // Serie nueva: si la tabla ya tiene registros se sigue tras el mayor código grabado, no desde 1
            $last = self::lastRecorded($table, $series, $delegation, $multiple);
            if ($last > 0) {
                $value = $multiple > 1 ? (intdiv($last, $multiple) + 1) * $multiple + 1 : $last + 1;
            } else {
                $value = $multiple > 1 ? $multiple + 1 : 1;
            }
            DB::connection('dynamic')->table('ACCCLT')->where($where)->update(['CLTNVAL' => $value]);

            return $value;
        }

        $current = (int) $row->CLTNVAL;
        $value = $multiple > 1
            ? (intdiv($current, $multiple) + 1) * $multiple + ($current % $multiple)
            : $current + 1;

        // El siguiente código ya existe (se introdujo a mano o el contador se ha quedado por detrás):
        // se avanza de uno en uno y, si no aparece uno libre, se salta de una vez tras el mayor
        // grabado conservando el resto del múltiplo, como el escritorio (INTENTOS_RECOLOCAR). Protege
        // a las altas que piden el código y lo insertan sin comprobarlo (avisos, notificaciones,
        // sesiones, solicitudes...)
        $step = max($multiple, 1);
        for ($attempt = 0; self::taken($table, $series, $delegation, $value, $value); $attempt++) {
            if ($attempt >= self::REALIGN_ATTEMPTS) {
                $last = self::lastRecorded($table, $series, $delegation, 1);
                $free = $multiple > 1
                    ? (intdiv($last, $multiple) + 1) * $multiple + ($current % $multiple)
                    : $last + 1;
                $value = max($value + $step, $free);
                break;
            }
            $value += $step;
        }

        DB::connection('dynamic')->table('ACCCLT')->where($where)->update(['CLTNVAL' => $value]);

        return $value;
    }

    /**
     * Reserva $count valores seguidos del contador y devuelve el ÚLTIMO, como
     * DBS_Autoincremento con incremento (sin múltiplo): los reservados son
     * [último - $count + 1, último]. Bloquea la fila hasta el commit.
     */
    public static function reserve(string $table, string $series, string $delegation, int $count): int
    {
        // Como en next(): sin transacción abierta se abre una para que el bloqueo sirva
        if (DB::connection('dynamic')->transactionLevel() === 0) {
            return DB::connection('dynamic')->transaction(fn () => self::reserve($table, $series, $delegation, $count));
        }

        $table = substr($table, 0, 6);
        $series = substr($series, 0, 15);
        $delegation = substr($delegation, 0, 10);
        $count = max($count, 1);

        $where = ['DEL3COD' => $delegation, 'CLTCTAB' => $table, 'CLTCSER' => $series];
        [$row, $created] = self::lockRow($where);

        if ($created) {
            // Serie nueva: como en next(), tras el mayor código grabado
            $value = self::lastRecorded($table, $series, $delegation, 1) + $count;
            DB::connection('dynamic')->table('ACCCLT')->where($where)->update(['CLTNVAL' => $value]);

            return $value;
        }

        $value = (int) $row->CLTNVAL + $count;

        // Si alguno de los códigos reservados ya existe, el bloque se toma tras el mayor grabado
        if (self::taken($table, $series, $delegation, $value - $count + 1, $value)) {
            $value = max($value, self::lastRecorded($table, $series, $delegation, 1) + $count);
        }

        DB::connection('dynamic')->table('ACCCLT')->where($where)->update(['CLTNVAL' => $value]);

        return $value;
    }

    /**
     * ¿Existe ya en la tabla algún código entre $from y $to para la delegación
     * y la serie? Las columnas salen de scope(), como en lastRecorded(). Si la
     * tabla no se puede consultar así (contador sin tabla propia) devuelve
     * false y no se vuelve a preguntar en la petición: esas numeraciones quedan
     * como estaban.
     */
    private static function taken(string $table, string $series, string $delegation, int $from, int $to): bool
    {
        $key = DB::connection('dynamic')->getDatabaseName().'.'.$table.($series !== '' ? '.S' : '');
        if (isset(self::$unchecked[$key])) {
            return false;
        }

        if (! (self::KEYS[$table][3] ?? true)) {
            return false;
        }

        try {
            [$query, $column] = self::scope($table, $series, $delegation);
            if ($from === $to) {
                $query->where($column, $from);
            } else {
                $query->whereBetween($column, [$from, $to]);
            }

            return $query->exists();
        } catch (\Throwable $e) {
            self::$unchecked[$key] = true;

            return false;
        }
    }

    /**
     * Consulta sobre los registros de la tabla que numera el contador
     * (delegación y serie) y la columna del código: por la convención de
     * nombres (LABOPE -> DEL3COD, OPE1SER, OPE1COD) o por KEYS.
     *
     * @return array{0: \Illuminate\Database\Query\Builder, 1: string}
     */
    private static function scope(string $table, string $series, string $delegation): array
    {
        $prefix = substr($table, 3, 3);
        [$delegationColumn, $seriesColumn, $codeColumn] = self::KEYS[$table]
            ?? ['DEL3COD', $prefix.'1SER', $prefix.'1COD'];

        $query = DB::connection('dynamic')->table($table);
        if ($delegationColumn !== null) {
            $query->where($delegationColumn, $delegation);
        }
        if ($series !== '' && $seriesColumn !== null) {
            $query->where($seriesColumn, $series);
        }

        return [$query, $codeColumn];
    }

    /**
     * Mayor código grabado en la tabla para la delegación y la serie, con la
     * forma que guarda el contador (con múltiplo, el primero de su bloque),
     * como UltimoCodigoGrabado del escritorio: un contador que se crea no
     * empieza en 1 con la tabla llena. La columna sale de la convención de
     * nombres (LABOPE -> OPE1COD, OPE1SER). Devuelve 0 si no hay registros o
     * si no se puede saber (contador sin tabla propia, código de texto).
     */
    private static function lastRecorded(string $table, string $series, string $delegation, int $multiple): int
    {
        try {
            [$query, $column] = self::scope($table, $series, $delegation);
            $maximum = $query->max($column);
        } catch (\Throwable $e) {
            return 0;
        }

        if (! is_numeric($maximum) || $maximum <= 0 || $maximum > 2000000000) {
            return 0;
        }
        $maximum = (int) $maximum;

        return $multiple > 1 ? intdiv($maximum, $multiple) * $multiple + 1 : $maximum;
    }

    /**
     * Recoloca el contador sobre el máximo real (DBS_RegistrarClaveTecnica),
     * para cuando se ha quedado retrasado. Solo lo adelanta, nunca lo atrasa.
     */
    public static function realign(string $table, string $series, string $delegation, int $maximum): void
    {
        $where = ['DEL3COD' => substr($delegation, 0, 10), 'CLTCTAB' => substr($table, 0, 6), 'CLTCSER' => substr($series, 0, 15)];
        [$row] = self::lockRow($where);

        if ((int) $row->CLTNVAL < $maximum) {
            DB::connection('dynamic')->table('ACCCLT')->where($where)->update(['CLTNVAL' => $maximum]);
        }
    }

    /**
     * Bloquea la fila del contador hasta el commit, creándola antes (con valor 0) si no existe.
     * Devuelve [fila, creada aquí]. No se empieza por el FOR UPDATE: sobre una fila que no existe
     * no bloquea ninguna fila, solo el hueco, y ese bloqueo es compatible con el de otra petición;
     * las dos insertaban y una acababa en interbloqueo (1213) al estrenar una serie. Con la fila
     * creada primero, la segunda espera en la inserción y sigue con la fila de la primera.
     */
    private static function lockRow(array $where): array
    {
        $accclt = fn () => DB::connection('dynamic')->table('ACCCLT')->where($where);
        $created = false;
        if (! $accclt()->exists()) {
            $created = DB::connection('dynamic')->table('ACCCLT')->insertOrIgnore($where + ['CLTNVAL' => 0]) > 0;
        }

        return [$accclt()->lockForUpdate()->sole(), $created];
    }

    /** Múltiplo configurado para la tabla (CFCNMUL), 1 si no hay. */
    public static function multiple(string $table): int
    {
        $config = self::config($table);

        return $config ? max((int) $config->CFCNMUL, 1) : 1;
    }

    /** ¿El código se genera con el contador ACCCLT? (CFCBAUT; sin config, sí). */
    public static function autonumeric(string $table): bool
    {
        $config = self::config($table);

        return ! $config || $config->CFCBAUT === 'T';
    }

    /** ¿El código está bloqueado y no se puede indicar a mano? (CFCBBLO). */
    public static function locked(string $table): bool
    {
        $config = self::config($table);

        return $config && $config->CFCBBLO === 'T';
    }

    /** ¿La serie es por defecto el código del cliente? (CFCBCLI). */
    public static function seriesPerClient(string $table): bool
    {
        $config = self::config($table);

        return $config && $config->CFCBCLI === 'T';
    }

    /**
     * Código formateado para mostrar/auditar (PAR_FormatoCodigo). Sin
     * configuración para la tabla usa el formato de reserva de VB: del-ser-cod.
     * $info = ':SINFORMATO' (OPECINF de la operación) deja el código sin formato.
     * $description solo se usa en el formato de reserva (tablas sin formato
     * configurable): "del-ser-cod-descripción", como el ControlError de VB.
     */
    public static function format(string $table, string $code, string $delegation = '', string $series = '', string $info = '', string $description = ''): string
    {
        $config = $table === '' ? false : self::config($table);

        if (! $config) {
            $parts = array_filter([$delegation, $series], fn ($p) => $p !== '');
            $parts[] = $code;
            if ($description !== '') {
                $parts[] = $description;
            }

            return implode('-', $parts);
        }

        $separator = (string) $config->CFCCSEP;
        $out = $info === ':SINFORMATO' ? $code : self::vbFormat($code, (string) $config->CFCCFCO);

        if ($config->CFCBTOD === 'T' && $config->CFCBMSE === 'T' && $series !== '') {
            $out = $config->CFCCPSE === 'D' ? $out.$separator.$series : $series.$separator.$out;
        }

        if ($config->CFCBMDE === 'T' && $delegation !== '') {
            $del = self::vbFormat($delegation, (string) $config->CFCCFDE);
            $out = $config->CFCCPDE === 'D' ? $out.$separator.$del : $del.$separator.$out;
        }

        return $out;
    }

    private static function config(string $table)
    {
        $key = DB::connection('dynamic')->getDatabaseName().'.'.$table;

        if (! array_key_exists($key, self::$config)) {
            self::$config[$key] = DB::connection('dynamic')->table('ACCCFC')
                ->where('CFCCNOM', $table)->first() ?? false;
        }

        return self::$config[$key];
    }

    /**
     * Subconjunto de Format() de VB con los formatos que usa Veolab para
     * códigos: numéricos con 0/# (relleno con ceros) y de texto con @/& y
     * </> (minúsculas/mayúsculas). Cualquier otro formato devuelve el valor
     * sin tocar, igual que FormatoUsuario ante un error.
     */
    private static function vbFormat(string $value, string $format): string
    {
        if ($format === '') {
            return $value;
        }

        if (preg_match('/^[0#]+$/', $format)) {
            if (! preg_match('/^\d+$/', $value)) {
                return $value;
            }

            return str_pad(ltrim($value, '0') ?: '0', substr_count($format, '0'), '0', STR_PAD_LEFT);
        }

        if (preg_match('/^[<>]?[@&]+$/', $format)) {
            if ($format[0] === '>') {
                $value = mb_strtoupper($value);
            } elseif ($format[0] === '<') {
                $value = mb_strtolower($value);
            }

            return str_pad($value, substr_count($format, '@'), ' ', STR_PAD_LEFT);
        }

        return $value;
    }
}
