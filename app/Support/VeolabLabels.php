<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Etiquetas genéricas preimpresas y de envase (LABETI, desde Veolab 3):
 * réplica de LAB_EstadoEtiqueta, LAB_LigarEtiqueta y LAB_EtiquetaAOperacion
 * (Laboratorio.bas) y de la lectura de códigos de barras y QR de
 * Parametros.bas (PAR_FormatoBarras, PAR_FormatoQR, LecturaSinEnvoltorio y
 * PAR_DescomponerCodigoBarras).
 *
 *  - Las etiquetas se numeran con el contador de ACCCLT de LABETI, que es
 *    propio de cada delegación y serie. Emitir un lote es reservar N números
 *    seguidos del contador; la fila de LABETI no se crea entonces, sino al
 *    ligar la etiqueta a una operación (o al anularla).
 *  - Estado: 0 no emitida (número por encima del contador y sin fila),
 *    1 libre (emitida sin fila, o con fila sin operación), 2 ligada a una
 *    operación y 3 anulada (ETIBANU = 'T'). La fila manda sobre el contador.
 *  - Código de barras: *27+DELEGACIÓN+SERIE+NÚMERO*. El QR lleva lo mismo sin
 *    asteriscos y, delante, la dirección web de LABCON.CONCURQ (puede estar
 *    vacía), para que el lector del laboratorio y la cámara del móvil lean
 *    lo mismo.
 *
 * La usan el recurso /etiquetas de la API v2 y las rutas de Veolab Web: el
 * usuario que actúa llega como parámetro (no hay sesión de Veolab). Cada
 * método de escritura es atómico (abre su transacción, que se anida en la
 * de quien llama si la hay) y deja su suceso en ACCAUD.
 */
class VeolabLabels
{
    public const TABLE = 'LABETI';

    /** Tipo de código de barras de las etiquetas (PAR_CODBAR_ETIQUETAS) y de las operaciones (PAR_CODBAR_OPERACIONES). */
    public const BARCODE_TYPE = 27;
    public const OPERATION_BARCODE_TYPE = 13;

    /** Separador del código de barras interno (PAR_SEPARADOR_BARRAS). */
    public const SEPARATOR = '+';

    /** Etiquetas como máximo por lote emitido. */
    public const MAX_BATCH = 500;

    public const NOT_ISSUED = 0;
    public const FREE = 1;
    public const LINKED = 2;
    public const CANCELLED = 3;

    /** Nombre de cada estado en las respuestas. */
    public const STATE_NAMES = [
        self::NOT_ISSUED => 'no_emitida',
        self::FREE       => 'libre',
        self::LINKED     => 'ligada',
        self::CANCELLED  => 'anulada',
    ];

    /** Dirección web de los QR por base de datos (LABCON.CONCURQ). */
    private static array $qrUrls = [];

    // ------------------------------------------------------------------
    // Códigos de barras y QR
    // ------------------------------------------------------------------

    /** Dirección web que llevan delante los QR (PAR_strUrlQR: Trim de LABCON.CONCURQ; '' = solo el código). */
    public static function qrUrl(): string
    {
        $db = DB::connection('dynamic')->getDatabaseName();

        return self::$qrUrls[$db] ??= trim((string) DB::connection('dynamic')->table('LABCON')
            ->where('CON1COD', 1)->value('CONCURQ'));
    }

    /** Código de barras de la etiqueta (PAR_FormatoBarras con LABETI): *27+DEL+SER+NÚMERO*. */
    public static function barcode(string $delegation, string $series, int $code): string
    {
        return '*'.self::internalCode($delegation, $series, $code).'*';
    }

    /** Texto del QR (PAR_FormatoQR): la dirección web configurada y el código de barras sin asteriscos. */
    public static function qrText(string $delegation, string $series, int $code): string
    {
        return self::qrUrl().self::internalCode($delegation, $series, $code);
    }

    /**
     * Descompone una lectura de código de barras o QR (PAR_DescomponerCodigoBarras):
     * quita los caracteres no imprimibles, la dirección web hasta «/q/» y los
     * asteriscos, y la parte en tipo, delegación, serie y código. Null si la
     * lectura no tiene separador (código de barras externo).
     *
     * @return array{tipo:int, delegacion:string, serie:string, codigo:string}|null
     */
    public static function parseReading(string $reading): ?array
    {
        $reading = self::unwrap(preg_replace('/[\x00-\x1F]/u', '', $reading) ?? '');

        if (str_contains($reading, self::SEPARATOR)) {
            $separator = self::SEPARATOR;
        } elseif (self::isSymbol(mb_substr($reading, 1, 1))) {
            // Sin el separador estándar (lector con otra distribución de teclado): el símbolo tras el tipo
            $separator = mb_substr($reading, 1, 1);
        } elseif (self::isSymbol(mb_substr($reading, 2, 1))) {
            $separator = mb_substr($reading, 2, 1);
        } else {
            $separator = '';
        }
        if ($separator === '') {
            return null;
        }

        // CAD_DescomponerCuaterna: tres cortes por el primer separador; el código se queda con el resto
        [$type, $rest] = self::splitPair($reading, $separator);
        [$delegation, $rest] = self::splitPair($rest, $separator);
        [$series, $code] = self::splitPair($rest, $separator);

        return [
            'tipo'       => (int) $type,
            'delegacion' => $delegation,
            'serie'      => $series,
            'codigo'     => $code,
        ];
    }

    // ------------------------------------------------------------------
    // Estado y lectura
    // ------------------------------------------------------------------

    /**
     * Estado de una etiqueta (LAB_EstadoEtiqueta) con sus datos: estado (0-3)
     * y estado_nombre, operación ligada (o null), los demás campos de la fila
     * si la hay, código de barras y texto del QR.
     */
    public static function status(string $delegation, string $series, int $code): array
    {
        self::assertAvailable();

        return self::describe($delegation, $series, $code, self::row($delegation, $series, $code));
    }

    /**
     * Etiqueta leída (con o sin la dirección web delante): su estado como
     * status(), o null si la lectura no es de una etiqueta (tipo 27).
     */
    public static function resolveReading(string $reading): ?array
    {
        $parts = self::parseReading($reading);
        if ($parts === null || $parts['tipo'] !== self::BARCODE_TYPE || ! self::validNumber($parts['codigo'])) {
            return null;
        }

        return self::status($parts['delegacion'], $parts['serie'], (int) $parts['codigo']);
    }

    /**
     * Operación que corresponde a una lectura (LAB_EtiquetaAOperacion): la de
     * la etiqueta si está ligada, o la propia operación si se ha leído su
     * código (tipo 13). Null en cualquier otro caso.
     *
     * @return array{delegacion:string, serie:string, codigo:int}|null
     */
    public static function operationFromReading(string $reading): ?array
    {
        $parts = self::parseReading($reading);
        if ($parts === null || ! self::validNumber($parts['codigo'])) {
            return null;
        }

        if ($parts['tipo'] === self::OPERATION_BARCODE_TYPE) {
            return ['delegacion' => $parts['delegacion'], 'serie' => $parts['serie'], 'codigo' => (int) $parts['codigo']];
        }
        if ($parts['tipo'] !== self::BARCODE_TYPE) {
            return null;
        }

        $status = self::status($parts['delegacion'], $parts['serie'], (int) $parts['codigo']);
        if ($status['estado'] !== self::LINKED) {
            return null;
        }

        return [
            'delegacion' => (string) $status['operacion_delegacion'],
            'serie'      => (string) $status['operacion_serie'],
            'codigo'     => (int) $status['operacion_codigo'],
        ];
    }

    // ------------------------------------------------------------------
    // Escritura
    // ------------------------------------------------------------------

    /**
     * Emite un lote: reserva $count números seguidos del contador de LABETI
     * para la delegación y la serie (antes lo recoloca sobre el mayor número
     * con fila, por si se ha quedado atrás) y devuelve el rango con el código
     * de barras y el texto del QR de cada etiqueta. No crea filas en LABETI.
     *
     * @return array{delegacion:string, serie:string, desde:int, hasta:int, cantidad:int, etiquetas:array}
     */
    public static function issue(string $delegation, string $series, int $count): array
    {
        self::assertAvailable();
        self::assertCodePart($delegation, 'delegación', 10);
        self::assertCodePart($series, 'serie', 15);
        if ($count < 1 || $count > self::MAX_BATCH) {
            throw new BusinessRuleException('La cantidad debe estar entre 1 y '.self::MAX_BATCH);
        }
        if ($delegation !== '' && ! DB::connection('dynamic')->table('ACCDEL')->where('DEL1COD', $delegation)->exists()) {
            throw new BusinessRuleException('La delegación no existe');
        }

        [$first, $last] = DB::connection('dynamic')->transaction(function () use ($delegation, $series, $count) {
            $maximum = (int) DB::connection('dynamic')->table(self::TABLE)
                ->where('DEL3COD', $delegation)->where('ETI1SER', $series)->max('ETI1COD');
            if ($maximum > 0) {
                VeolabCodes::realign(self::TABLE, $series, $delegation, $maximum);
            }

            $last = VeolabCodes::reserve(self::TABLE, $series, $delegation, $count);
            $first = $last - $count + 1;

            // No hay fila que auditar: un suceso de alta con el rango emitido
            VeolabAudit::record(VeolabAudit::INSERCION, self::TABLE,
                VeolabCodes::format(self::TABLE, $first === $last ? (string) $first : "{$first} a {$last}", $delegation, $series));

            return [$first, $last];
        });

        $labels = [];
        for ($code = $first; $code <= $last; $code++) {
            $labels[] = [
                'codigo'        => $code,
                'codigo_barras' => self::barcode($delegation, $series, $code),
                'qr'            => self::qrText($delegation, $series, $code),
            ];
        }

        return [
            'delegacion' => $delegation,
            'serie'      => $series,
            'desde'      => $first,
            'hasta'      => $last,
            'cantidad'   => $count,
            'etiquetas'  => $labels,
        ];
    }

    /**
     * Liga una etiqueta libre a una operación (LAB_LigarEtiqueta): comprueba
     * que la operación existe y que la etiqueta está emitida, no anulada y sin
     * otra operación; si ya estaba ligada a esa misma operación no hace nada
     * y no es un error. Ocupa la fila si existe o la crea, con la fecha y hora
     * del servidor y el usuario que liga ('' = sin usuario).
     *
     * @return array status() de la etiqueta tras ligarla, con 'ya_ligada' (bool)
     */
    public static function link(string $delegation, string $series, int $code, string $opDelegation, string $opSeries, int $opCode,
        string $userDelegation = '', string $userCode = ''): array
    {
        self::assertAvailable();
        if ($code <= 0 || $opCode <= 0) {
            throw new BusinessRuleException('Faltan el número de la etiqueta o el código de la operación');
        }

        $db = DB::connection('dynamic');
        if (! $db->table('LABOPE')->where('DEL3COD', $opDelegation)->where('OPE1SER', $opSeries)->where('OPE1COD', $opCode)->exists()) {
            throw new BusinessRuleException('La operación no existe');
        }
        if ($userCode !== '' && ! $db->table('ACCUSU')->where('DEL3COD', $userDelegation)->where('USU1COD', $userCode)->exists()) {
            throw new BusinessRuleException('El usuario no existe');
        }

        $already = $db->transaction(function () use ($db, $delegation, $series, $code, $opDelegation, $opSeries, $opCode, $userDelegation, $userCode) {
            $row = self::row($delegation, $series, $code, true);
            $current = self::describe($delegation, $series, $code, $row);

            switch ($current['estado']) {
                case self::LINKED:
                    if ((string) $current['operacion_delegacion'] === $opDelegation && (string) $current['operacion_serie'] === $opSeries
                        && (int) $current['operacion_codigo'] === $opCode) {
                        return true;
                    }
                    throw new BusinessRuleException('La etiqueta '.self::name($series, $code).' ya está ligada a la operación '
                        .VeolabCodes::format('LABOPE', (string) $current['operacion_codigo'], (string) $current['operacion_delegacion'], (string) $current['operacion_serie']));
                case self::CANCELLED:
                    throw new BusinessRuleException('La etiqueta '.self::name($series, $code).' está anulada');
                case self::NOT_ISSUED:
                    throw new BusinessRuleException('La etiqueta '.self::name($series, $code).' no se ha emitido');
            }

            $values = [
                'OPE2DEL' => $opDelegation,
                'OPE2SER' => $opSeries,
                'OPE2COD' => $opCode,
                'ETITASI' => self::now(),
                'USU2DEL' => $userCode !== '' ? $userDelegation : '',
                'USU2COD' => $userCode,
            ];
            self::save($delegation, $series, $code, $row, $values);

            return false;
        });

        return self::status($delegation, $series, $code) + ['ya_ligada' => $already];
    }

    /**
     * Anula una etiqueta libre (ETIBANU = 'T'; si no tiene fila, la crea ya
     * anulada). Una etiqueta ligada no se anula: hay que ligar antes otra o
     * corregir la operación. Anular una ya anulada no hace nada.
     *
     * @return array status() de la etiqueta tras anularla, con 'ya_anulada' (bool)
     */
    public static function cancel(string $delegation, string $series, int $code): array
    {
        self::assertAvailable();
        if ($code <= 0) {
            throw new BusinessRuleException('Falta el número de la etiqueta');
        }

        $already = DB::connection('dynamic')->transaction(function () use ($delegation, $series, $code) {
            $row = self::row($delegation, $series, $code, true);
            $current = self::describe($delegation, $series, $code, $row);

            switch ($current['estado']) {
                case self::CANCELLED:
                    return true;
                case self::LINKED:
                    throw new BusinessRuleException('La etiqueta '.self::name($series, $code).' está ligada a la operación '
                        .VeolabCodes::format('LABOPE', (string) $current['operacion_codigo'], (string) $current['operacion_delegacion'], (string) $current['operacion_serie'])
                        .' y no se puede anular');
                case self::NOT_ISSUED:
                    throw new BusinessRuleException('La etiqueta '.self::name($series, $code).' no se ha emitido');
            }

            self::save($delegation, $series, $code, $row, ['ETIBANU' => 'T']);

            return false;
        });

        return self::status($delegation, $series, $code) + ['ya_anulada' => $already];
    }

    /** Fila auditada (AUDCFIL) de una etiqueta: como PAR_FormatoCodigo sin formato configurable (del-ser-número). */
    public static function auditRow(string $delegation, string $series, int $code): string
    {
        return VeolabCodes::format(self::TABLE, (string) $code, $delegation, $series);
    }

    /**
     * Estado (0-3) de una fila ya leída de LABETI, sin consultar el contador:
     * para los listados, donde toda fila es de una etiqueta emitida.
     */
    public static function rowState(array $row): int
    {
        if (($row['ETIBANU'] ?? null) === 'T') {
            return self::CANCELLED;
        }

        return (int) ($row['OPE2COD'] ?? 0) > 0 ? self::LINKED : self::FREE;
    }

    // ------------------------------------------------------------------
    // Internos
    // ------------------------------------------------------------------

    /** Las etiquetas solo existen en bases de datos de Veolab 3. */
    private static function assertAvailable(): void
    {
        VeolabVersion::require(VeolabVersion::V3, 'Las etiquetas');
    }

    /** Código interno sin asteriscos: tipo + delegación + serie + número. */
    private static function internalCode(string $delegation, string $series, int $code): string
    {
        return self::BARCODE_TYPE.self::SEPARATOR.$delegation.self::SEPARATOR.$series.self::SEPARATOR.$code;
    }

    /** Fila de LABETI (bloqueada hasta el commit con $lock), o null. */
    private static function row(string $delegation, string $series, int $code, bool $lock = false): ?object
    {
        $query = DB::connection('dynamic')->table(self::TABLE)
            ->where('DEL3COD', $delegation)->where('ETI1SER', $series)->where('ETI1COD', $code);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /** LAB_EstadoEtiqueta sobre la fila ya leída: sin fila, emitida si su número no pasa del contador. */
    private static function describe(string $delegation, string $series, int $code, ?object $row): array
    {
        if ($code <= 0) {
            $state = self::NOT_ISSUED;
        } elseif ($row) {
            $state = self::rowState((array) $row);
        } else {
            // DBS_AutoincrementoEstimado = contador + 1: emitida si número < estimado
            $counter = (int) DB::connection('dynamic')->table('ACCCLT')
                ->where('DEL3COD', mb_substr($delegation, 0, 10))->where('CLTCTAB', self::TABLE)
                ->where('CLTCSER', mb_substr($series, 0, 15))->value('CLTNVAL');
            $state = $code <= $counter ? self::FREE : self::NOT_ISSUED;
        }

        $linked = $state === self::LINKED;

        return [
            'delegacion'           => $delegation,
            'serie'                => $series,
            'codigo'               => $code,
            'estado'               => $state,
            'estado_nombre'        => self::STATE_NAMES[$state],
            'operacion_delegacion' => $linked ? (string) $row->OPE2DEL : null,
            'operacion_serie'      => $linked ? (string) $row->OPE2SER : null,
            'operacion_codigo'     => $linked ? (int) $row->OPE2COD : null,
            'codigo_externo'       => $row->ETICEXT ?? null,
            'envase'               => $row->ETICENV ?? null,
            'fecha_ligado'         => $row->ETITASI ?? null,
            'usuario_delegacion'   => $row && (string) ($row->USU2COD ?? '') !== '' ? (string) $row->USU2DEL : null,
            'usuario_codigo'       => $row && (string) ($row->USU2COD ?? '') !== '' ? (string) $row->USU2COD : null,
            'codigo_barras'        => self::barcode($delegation, $series, $code),
            'qr'                   => self::qrText($delegation, $series, $code),
        ];
    }

    /**
     * Escribe los valores en la fila de la etiqueta: la actualiza si existe
     * (auditoría de fila o de campos, como BaseController) o la crea
     * (suceso de alta). La clave primaria impide que dos puestos creen a la
     * vez la misma etiqueta: el segundo recibe un error de negocio.
     */
    private static function save(string $delegation, string $series, int $code, ?object $row, array $values): void
    {
        $db = DB::connection('dynamic');
        $key = ['DEL3COD' => $delegation, 'ETI1SER' => $series, 'ETI1COD' => $code];
        $auditRow = self::auditRow($delegation, $series, $code);

        if ($row) {
            $db->table(self::TABLE)->where($key)->update($values);

            VeolabAudit::record(VeolabAudit::MODIFICACION_FILA, self::TABLE, $auditRow);
            if (VeolabAudit::enabled(VeolabAudit::MODIFICACION_CAMPO)) {
                foreach ($values as $column => $new) {
                    $new = VeolabAudit::value($new);
                    $old = VeolabAudit::value($row->{$column} ?? null);
                    if ($old !== $new) {
                        VeolabAudit::record(VeolabAudit::MODIFICACION_CAMPO, self::TABLE, $auditRow, self::TABLE.$column, $new, $old);
                    }
                }
            }

            return;
        }

        try {
            $db->table(self::TABLE)->insert($key + $values);
        } catch (QueryException $e) {
            // 23000 clave duplicada; 40001 interbloqueo entre dos puestos que esperaban la misma etiqueta sin fila
            if (in_array($e->errorInfo[0] ?? '', ['23000', '40001'], true)) {
                throw new BusinessRuleException('La etiqueta '.self::name($series, $code).' acaba de cambiar desde otro puesto; vuelva a leerla');
            }
            throw $e;
        }
        VeolabAudit::record(VeolabAudit::INSERCION, self::TABLE, $auditRow);
    }

    /** Fecha y hora del servidor de base de datos (DBS_ObtenFechaServidor). */
    private static function now(): string
    {
        return (string) DB::connection('dynamic')->selectOne('SELECT NOW() AS ahora')->ahora;
    }

    /** Nombre de la etiqueta en los mensajes, como el escritorio: «serie número». */
    private static function name(string $series, int $code): string
    {
        return trim($series.' '.$code);
    }

    /** La delegación y la serie van dentro del código de barras: sin separador ni asteriscos. */
    private static function assertCodePart(string $value, string $label, int $max): void
    {
        if (mb_strlen($value) > $max) {
            throw new BusinessRuleException("La {$label} admite como máximo {$max} caracteres");
        }
        if (str_contains($value, self::SEPARATOR) || str_contains($value, '*')) {
            throw new BusinessRuleException("La {$label} no puede llevar «+» ni «*», que se usan en el código de barras");
        }
    }

    /** Número de etiqueta u operación válido en una lectura. */
    private static function validNumber(string $value): bool
    {
        return preg_match('/^\d{1,10}$/', $value) === 1 && (int) $value > 0;
    }

    /**
     * LecturaSinEnvoltorio: quita la dirección web de los QR hasta la primera
     * «/q/» y los asteriscos de inicio y fin. Con un lector en modo teclado y
     * otra distribución la barra llega cambiada («://» como «Ñ--»): se toma de
     * la propia lectura, el símbolo repetido tras «http» o «https».
     */
    private static function unwrap(string $reading): string
    {
        $reading = trim($reading);

        if (mb_strtolower(mb_substr($reading, 0, 4)) === 'http') {
            // Posiciones 6 y 7 de VB (base 1) = 5 y 6 aquí
            foreach ([5, 6] as $i) {
                $char = mb_substr($reading, $i, 1);
                if ($char !== '' && $char === mb_substr($reading, $i + 1, 1) && self::isSymbol($char)) {
                    $pos = mb_strpos(mb_strtolower($reading), $char.'q'.$char, $i + 2);
                    if ($pos !== false) {
                        $reading = mb_substr($reading, $pos + 3);
                    }
                    break;
                }
            }
        }

        if (mb_strlen($reading) > 2 && str_starts_with($reading, '*') && str_ends_with($reading, '*')) {
            $reading = mb_substr($reading, 1, mb_strlen($reading) - 2);
        }

        return $reading;
    }

    /** CAD_EsSimbolo: ni dígito ni letra ASCII (la cadena vacía también cuenta). */
    private static function isSymbol(string $char): bool
    {
        return $char === '' || preg_match('/^[0-9A-Za-z]$/', $char) !== 1;
    }

    /** CAD_DescomponerPar: corta por el primer separador; sin él, todo va a la segunda parte. */
    private static function splitPair(string $value, string $separator): array
    {
        $pos = mb_strpos($value, $separator);
        if ($pos === false) {
            return ['', $value];
        }

        return [mb_substr($value, 0, $pos), mb_substr($value, $pos + mb_strlen($separator))];
    }
}
