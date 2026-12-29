<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Verificación de informes por QR (página pública /v/{laboratorio}/{código}): enseña lo que el
 * laboratorio emitió de verdad, para compararlo con el papel. Sin sesión: nunca da el nombre del
 * cliente, su dirección ni el PDF.
 *
 *  - Se activa y se configura en Veolab (Configurar informes): LABCON.CONBVEI, CONBVRE (enseñar los
 *    resultados) y LABAUT.AUTBVEI (campos propios que se enseñan).
 *  - El código del informe está en LABINF.INFCVEI; el de una sola muestra, en LABVEI, con el del informe
 *    del que cuelga. Los crea Veolab, al azar, al exportar una plantilla que los lleva. LABVEI es una tabla
 *    aparte porque las filas de LABIYO se borran y se vuelven a crear al modificar el informe.
 *  - No se comprueba si el servicio sigue contratado: los QR ya impresos valen mientras la base esté en la nube.
 */
class VeolabVerificacion
{
    /** Sin 0, O, 1, I ni L, que se confunden: los mismos que usa Veolab (Verificacion.bas). */
    private const LETRAS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const LARGO_CODIGO = 12;

    private const LARGO_LABORATORIO = 4;

    /** Muestras de un informe que se enseñan, como mucho. */
    private const MAXIMO_MUESTRAS = 500;

    public const VIGENTE = 'vigente';                 // Validado
    public const SIN_VALIDAR = 'sin_validar';         // Muchos laboratorios no validan en Veolab
    public const RESERVADO = 'reservado';             // No visible para clientes: solo número y fecha
    public const NO_VALIDO = 'no_valido';             // Rechazado
    public const SUSTITUIDO = 'sustituido';
    public const ANULADA = 'anulada';                 // Muestra anulada
    public const DESACTIVADO = 'desactivado';         // El laboratorio ha quitado la comprobación

    // --- Alta desde Veolab ----------------------------------------------------------------------

    /**
     * Dirección que llevan los QR del laboratorio, que se crea la primera vez y ya no cambia.
     * Devuelve «OK dirección» o «ERROR código» (noAutorizado, sinConexion, sinServicio).
     */
    public static function registrar(array $datos): string
    {
        $laboratorio = VeolabTiendaRegistro::identificar($datos, ['LABCON', 'CON1COD', 'CONCCDV', 'CONTCDV']);
        if (is_string($laboratorio)) {
            return 'ERROR '.$laboratorio;
        }
        if ((string) $laboratorio->verificacion === '') {
            if (! VeolabServicioWeb::contratado($laboratorio->name)) {
                return 'ERROR sinServicio';
            }
            self::crearIdentificador($laboratorio);
        }

        return 'OK '.rtrim((string) config('veolab.web.url'), '/').'/v/'.$laboratorio->verificacion.'/';
    }

    private static function crearIdentificador(User $laboratorio): void
    {
        for ($intento = 1; ; $intento++) {
            $identificador = '';
            for ($i = 0; $i < self::LARGO_LABORATORIO; $i++) {
                $identificador .= self::LETRAS[random_int(0, strlen(self::LETRAS) - 1)];
            }
            try {
                // Solo si sigue vacío: dos altas a la vez no deben dar dos direcciones
                User::whereKey($laboratorio->id)->whereNull('verificacion')->update(['verificacion' => strtolower($identificador)]);
                $laboratorio->refresh();

                return;
            } catch (UniqueConstraintViolationException $e) {
                if ($intento >= 20) {
                    throw $e;
                }
            }
        }
    }

    // --- Consulta pública -----------------------------------------------------------------------

    /** El código como se guarda: en mayúsculas y sin guiones ni espacios; '' si no puede ser uno. */
    public static function normalizar(string $codigo): string
    {
        $codigo = strtoupper(preg_replace('/[\s\-]+/', '', $codigo) ?? '');

        return preg_match('/^['.self::LETRAS.']{'.self::LARGO_CODIGO.'}$/', $codigo) ? $codigo : '';
    }

    /** Lo que ve quien lee el QR, o null si no consta. */
    public static function consultar(string $identificador, string $codigo): ?array
    {
        $identificador = strtolower(trim($identificador));
        $codigo = self::normalizar($codigo);
        if ($codigo === '' || ! preg_match('/^[a-z0-9]{'.self::LARGO_LABORATORIO.',12}$/', $identificador)) {
            return null;
        }
        $laboratorio = User::where('verificacion', $identificador)->first();
        if (! $laboratorio) {
            return null;
        }
        VeolabTenant::conectar($laboratorio->name);
        if (! VeolabEsquema::tieneColumna('LABINF', 'INFCVEI') || ! VeolabEsquema::tieneTabla('LABVEI')) {
            return null;
        }
        $db = DB::connection('dynamic');
        $config = $db->table('LABCON')->where('CON1COD', 1)->first(['CONBVEI', 'CONBVRE']);
        if (($config->CONBVEI ?? '') !== 'T') {
            return ['estado' => self::DESACTIVADO, 'laboratorio' => self::laboratorio('')];
        }

        $muestra = null;
        $informe = $db->table('LABINF')->where('INFCVEI', $codigo)->first();
        if (! $informe) {
            $muestra = $db->table('LABVEI')->where('VEI1COD', $codigo)->first();
            $informe = $muestra ? $db->table('LABINF')->where('INFCVEI', $muestra->INFCVEI)->first() : null;
        }
        if (! $informe) {
            return null;
        }
        $clave = [(string) $informe->DEL3COD, (string) $informe->INF1SER, (int) $informe->INF1COD];
        $operaciones = self::operaciones($clave, $muestra);
        if ($muestra && $operaciones->isEmpty()) {
            return null;        // Ya no está en ese informe
        }

        $estado = self::estado($informe);
        $visible = ($informe->INFBVIS ?? '') === 'T';
        if ($muestra && $estado !== self::SUSTITUIDO && $estado !== self::NO_VALIDO && ($operaciones[0]->OPEBANU ?? '') === 'T') {
            $estado = self::ANULADA;
        }
        $salida = [
            'estado'      => $estado,
            'laboratorio' => self::laboratorio($clave[0]),
            'informe'     => VeolabCodes::format('LABINF', (string) $clave[2], $clave[0], $clave[1]),
            // De validación si la tiene; si no, la de creación
            'fecha'       => self::fecha($informe->INFDVAL ?? $informe->INFDCRE ?? null),
            'sustituto'   => $estado === self::SUSTITUIDO && $visible ? self::sustituto($clave) : null,
            'una_muestra' => $muestra !== null,
            'resultados'  => false,
            'muestras'    => [],
        ];
        // Nunca publicado: aunque se haya sustituido o rechazado, no enseña sus muestras
        if (! $visible) {
            return $salida;
        }
        $detalle = in_array($estado, [self::VIGENTE, self::SIN_VALIDAR], true);
        $salida['resultados'] = $detalle && ($config->CONBVRE ?? '') === 'T';
        // En un informe entero, sin las anuladas; si no es válido, solo la identificación
        $visibles = $muestra ? $operaciones : $operaciones->filter(fn ($o) => ($o->OPEBANU ?? '') !== 'T')->values();
        $salida['muestras'] = self::muestras($visibles, $detalle, $salida['resultados']);

        return $salida;
    }

    private static function estado(object $informe): string
    {
        return match (true) {
            ($informe->INFBSUS ?? '') === 'T' => self::SUSTITUIDO,
            ($informe->INFCVAL ?? '') === 'R' => self::NO_VALIDO,
            ($informe->INFBVIS ?? '') !== 'T' => self::RESERVADO,
            ($informe->INFCVAL ?? '') === 'V' => self::VIGENTE,
            default                           => self::SIN_VALIDAR,
        };
    }

    /** Nombre y contacto del laboratorio: los de la delegación del informe o, si es la común, los de la primera. */
    private static function laboratorio(string $delegacion): array
    {
        $db = DB::connection('dynamic');
        $fila = $delegacion !== '' ? $db->table('ACCDEL')->where('DEL1COD', $delegacion)->first() : null;
        $fila = (array) ($fila ?? $db->table('ACCDEL')->orderBy('DEL1COD')->first() ?? []);

        return [
            'nombre'   => VeolabWebUser::nombreLaboratorio($fila),
            'telefono' => trim((string) ($fila['DELCTEL'] ?? '')),
            'email'    => trim((string) ($fila['DELCEMA'] ?? '')),
        ];
    }

    /** El informe que lo sustituyó: el último, si a ese también lo sustituyeron. */
    private static function sustituto(array $clave): ?array
    {
        $ultimo = null;
        for ($i = 0; $i < 20; $i++) {
            $fila = DB::connection('dynamic')->table('LABINF')->where('INF2DEL', $clave[0])->where('INF2SER', $clave[1])->where('INF2COD', $clave[2])
                ->orderByDesc('INFDCRE')->orderByDesc('INF1COD')->first();
            if (! $fila) {
                break;
            }
            // Uno sin publicar o rechazado no se cita, pero puede que a él también lo sustituyeran
            if (($fila->INFBVIS ?? '') === 'T' && ($fila->INFCVAL ?? '') !== 'R') {
                $ultimo = $fila;
            }
            $clave = [(string) $fila->DEL3COD, (string) $fila->INF1SER, (int) $fila->INF1COD];
        }

        return $ultimo === null ? null : [
            'informe' => VeolabCodes::format('LABINF', (string) (int) $ultimo->INF1COD, (string) $ultimo->DEL3COD, (string) $ultimo->INF1SER),
            'fecha'   => self::fecha($ultimo->INFDVAL ?? $ultimo->INFDCRE ?? null),
        ];
    }

    /** Operaciones del informe (sin las históricas); con $muestra, solo la suya. */
    private static function operaciones(array $informe, ?object $muestra): Collection
    {
        return DB::connection('dynamic')->table('LABIYO as IYO')
            ->join('LABOPE as OPE', function ($j) {
                $j->on('OPE.DEL3COD', '=', 'IYO.OPE3DEL')->on('OPE.OPE1SER', '=', 'IYO.OPE3SER')->on('OPE.OPE1COD', '=', 'IYO.OPE3COD');
            })
            ->where('IYO.INF3DEL', $informe[0])->where('IYO.INF3SER', $informe[1])->where('IYO.INF3COD', $informe[2])
            ->where(fn ($w) => $w->whereNull('IYO.IYOBHIS')->orWhere('IYO.IYOBHIS', '<>', 'T'))
            ->when($muestra, fn ($q) => $q->where('OPE.DEL3COD', $muestra->OPE2DEL)->where('OPE.OPE1SER', $muestra->OPE2SER)
                ->where('OPE.OPE1COD', $muestra->OPE2COD))
            ->orderBy('OPE.DEL3COD')->orderBy('OPE.OPE1SER')->orderBy('OPE.OPE1COD')->limit(self::MAXIMO_MUESTRAS)
            ->get(['OPE.DEL3COD', 'OPE.OPE1SER', 'OPE.OPE1COD', 'OPE.OPECINF', 'OPE.OPECREF', 'OPE.OPEBANU']);
    }

    private static function muestras(Collection $operaciones, bool $detalle, bool $resultados): array
    {
        $claves = $operaciones->map(fn ($o) => [(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD])->all();
        $campos = $detalle ? self::campos($claves) : [];
        $valores = $resultados ? self::resultados($claves) : [];

        return $operaciones->map(function ($o) use ($campos, $valores) {
            $clave = self::clave($o->DEL3COD, $o->OPE1SER, $o->OPE1COD);

            return [
                'referencia' => trim((string) ($o->OPECREF ?? '')),
                'codigo'     => VeolabCodes::format('LABOPE', (string) $o->OPE1COD, (string) $o->DEL3COD, (string) $o->OPE1SER, (string) ($o->OPECINF ?? '')),
                'campos'     => $campos[$clave] ?? [],
                'resultados' => $valores[$clave] ?? [],
            ];
        })->all();
    }

    /**
     * Campos propios elegidos en Configurar informes, con valor, por muestra. Nunca los de fichero (F): pueden
     * llevar el nombre de un cliente o de un empleado.
     */
    private static function campos(array $claves): array
    {
        if ($claves === [] || ! VeolabEsquema::tieneColumna('LABAUT', 'AUTBVEI')) {
            return [];
        }
        $campos = DB::connection('dynamic')->table('LABAUT')->where('AUTBVEI', 'T')
            ->where('AUTCTIP', 'O')->where(fn ($w) => $w->whereNull('AUTCTDD')->orWhereNotIn('AUTCTDD', ['F', 'X']))
            ->where(fn ($w) => $w->whereNull('AUTBBAJ')->orWhere('AUTBBAJ', '<>', 'T'))->orderBy('AUTNORD')->orderBy('AUT1COD')->get();
        $salida = [];
        foreach ($campos as $campo) {
            $filas = DB::connection('dynamic')->table('LABOYA')->where('AUT3DEL', $campo->DEL3COD)->where('AUT3COD', $campo->AUT1COD)
                ->where(fn ($w) => self::deOperaciones($w, $claves, ''))->orderBy('OPE3COD')->get();
            foreach ($filas as $f) {
                $valor = trim((string) ($f->OYACVAL ?? ''));
                if ($valor !== '') {
                    $salida[self::clave($f->OPE3DEL, $f->OPE3SER, $f->OPE3COD)][] = ['nombre' => (string) $campo->AUTCNOM, 'valor' => $valor];
                }
            }
        }

        return $salida;
    }

    /** Parámetros con las columnas que salen en el informe, por muestra. */
    private static function resultados(array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $db = DB::connection('dynamic');
        $conExportar = VeolabEsquema::tieneColumna('LABRES', 'RESBEXP');
        $tecnicas = $db->table('LABRES')->where(fn ($w) => self::deOperaciones($w, $claves, ''))
            ->when($conExportar, fn ($q) => $q->where('RESBEXP', 'T'))->orderBy('RESNORD')
            ->get(['OPE3DEL', 'OPE3SER', 'OPE3COD', 'TEC3DEL', 'TEC3COD', 'RESCNOI', 'RESCNOM', 'RESCUNI']);
        $columnas = $db->table('LABCOR as COR')
            ->leftJoin('LABMAR as MAR', function ($j) {
                $j->on('MAR.DEL3COD', '=', 'COR.MAR2DEL')->on('MAR.MAR1COD', '=', 'COR.MAR2COD');
            })
            ->where(fn ($w) => self::deOperaciones($w, $claves, 'COR.'))->where('COR.CORBINF', 'T')->orderBy('COR.COR1COD')
            ->get(['COR.OPE3DEL', 'COR.OPE3SER', 'COR.OPE3COD', 'COR.TEC3DEL', 'COR.TEC3COD', 'COR.CORCVAL', 'COR.CORCTIT', 'MAR.MARCSUS'])
            ->groupBy(fn ($c) => self::clave($c->OPE3DEL, $c->OPE3SER, $c->OPE3COD)."\x1B".$c->TEC3DEL."\x1B".$c->TEC3COD);

        $salida = [];
        foreach ($tecnicas as $t) {
            $clave = self::clave($t->OPE3DEL, $t->OPE3SER, $t->OPE3COD);
            $valores = [];
            foreach ($columnas[$clave."\x1B".$t->TEC3DEL."\x1B".$t->TEC3COD] ?? [] as $c) {
                // La marca puede sustituir al valor en el informe («No detectado»)
                $valor = trim((string) ($c->MARCSUS ?? '')) !== '' ? trim((string) $c->MARCSUS) : trim((string) ($c->CORCVAL ?? ''));
                if ($valor !== '') {
                    $valores[] = ['titulo' => trim((string) ($c->CORCTIT ?? '')), 'valor' => $valor];
                }
            }
            $nombre = trim(VeolabWebInformes::sinCursiva((string) ($t->RESCNOI ?? '')));
            $salida[$clave][] = [
                'nombre'  => $nombre !== '' ? $nombre : trim(VeolabWebInformes::sinCursiva((string) ($t->RESCNOM ?? ''))),
                'unidad'  => trim((string) ($t->RESCUNI ?? '')),
                'valores' => $valores,
            ];
        }

        return $salida;
    }

    /** Condición «una de estas operaciones», agrupada por delegación y serie. */
    private static function deOperaciones(Builder $q, array $claves, string $alias): void
    {
        $grupos = [];
        foreach ($claves as $c) {
            $grupos[$c[0]."\x1B".$c[1]][] = $c[2];
        }
        foreach ($grupos as $grupo => $codigos) {
            [$del, $ser] = explode("\x1B", (string) $grupo);
            $q->orWhere(fn ($w) => $w->where($alias.'OPE3DEL', $del)->where($alias.'OPE3SER', $ser)->whereIn($alias.'OPE3COD', $codigos));
        }
    }

    private static function clave($del, $ser, $cod): string
    {
        return $del."\x1B".$ser."\x1B".(int) $cod;
    }

    /** Fecha AAAA-MM-DD, o null si no lo es. */
    private static function fecha(?string $valor): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $valor, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "$m[1]-$m[2]-$m[3]";
        }

        return null;
    }
}
