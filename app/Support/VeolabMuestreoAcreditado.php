<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Muestreo acreditado (ENAC / ISO 17025) de Veolab Web, sobre la estructura de Veolab 3.2. Todo es
 * opcional y está apagado de inicio: sin las columnas nuevas, sin el campo «Procedimiento de
 * muestreo» a la vista y sin casillas marcadas en Configurar operaciones, no cambia nada.
 *
 *  - Procedimiento: un parámetro marcado como técnica de muestreo (LABTEC.TECBMUE). Lo propone el
 *    servicio (LABSER.TEM2*) y se guarda en la muestra (LABOPE.TEM2*) con una copia de su metodología
 *    (OPECPMU) y de su acreditación (OPEDPMU; nula = la toma no es acreditada). Se activa al mostrar
 *    su campo (OPECPMU) en «Campos».
 *  - Casillas (LABCON): CONBMEQ equipo de cada medida, CONBMCO motivo al corregir, CONBMBL bloquear
 *    la visita firmada y CONBMFI firma del muestreador en el acta. CONCNAC, n.º de acreditación.
 *  - Registro (LABRMU): solo se añaden filas. T toma, C corrección, F firma, A acta y R reapertura,
 *    con la hora del servidor y la del dispositivo.
 *
 * Una toma ya hecha nunca se rechaza por esto: si la autorización o un equipo no estaban vigentes, se
 * guarda sin la marca de acreditado y con un aviso. La web lo comprueba antes, en campo.
 */
class VeolabMuestreoAcreditado
{
    public const TOMA = 'T';

    public const CORRECCION = 'C';

    public const FIRMA = 'F';

    public const ACTA = 'A';

    public const REAPERTURA = 'R';

    // --- Qué está activado ----------------------------------------------------------------------

    private static function casilla(string $columna): bool
    {
        return VeolabEsquema::tieneColumna('LABCON', $columna)
            && DB::connection('dynamic')->table('LABCON')->where('CON1COD', 1)->value($columna) === 'T';
    }

    public static function conEquipos(): bool
    {
        return VeolabEsquema::tieneColumna('LABRES', 'EQM2COD') && VeolabEsquema::tieneColumna('LABRES', 'SEM2COD')
            && VeolabEsquema::tieneTabla('LABTYQ') && VeolabEsquema::tieneTabla('ALMSEL') && self::casilla('CONBMEQ');
    }

    public static function pideMotivo(): bool
    {
        return self::conRegistro() && self::casilla('CONBMCO');
    }

    public static function bloqueaFirmada(): bool
    {
        return self::conRegistro() && self::casilla('CONBMBL');
    }

    public static function firmaMuestreador(): bool
    {
        return self::casilla('CONBMFI');
    }

    /** ¿Tiene la base el registro de muestreo? */
    public static function conRegistro(): bool
    {
        return VeolabEsquema::tieneTabla('LABRMU');
    }

    /** ¿Está a la vista el campo «Procedimiento de muestreo»? Oculto mientras no se configure en «Campos». */
    public static function conProcedimiento(string $delegacion): bool
    {
        if (! VeolabEsquema::tieneColumna('LABTEC', 'TECBMUE') || ! VeolabEsquema::tieneColumna('LABOPE', 'OPECPMU')) {
            return false;
        }
        // La fila de la delegación manda sobre la común
        $fila = DB::connection('dynamic')->table('LABAUT')->where('AUTCTIP', 'O')->where('AUTCTDD', 'X')->where('AUTCFOR', 'OPECPMU')
            ->whereIn('DEL3COD', array_unique(['', $delegacion]))->orderByDesc('DEL3COD')->first(['AUTBBAJ']);

        return $fila !== null && $fila->AUTBBAJ !== 'T';
    }

    /** ¿Usa el laboratorio algo de esto? Entonces se anota lo que se hace en el registro. */
    public static function activo(string $delegacion): bool
    {
        return self::conProcedimiento($delegacion) || self::conEquipos() || self::pideMotivo()
            || self::bloqueaFirmada() || self::firmaMuestreador();
    }

    /** Lo que la web necesita para empezar, también sin conexión; null si no se usa nada de esto. */
    public static function opciones(array $ctx): ?array
    {
        $delegacion = $ctx['delegacion'];
        if (! self::activo($delegacion)) {
            return null;
        }
        $con = DB::connection('dynamic')->table('LABCON')->where('CON1COD', 1)->first();
        $obligatorios = array_map('trim', explode(';', (string) ($con->CONCCAO ?? '')));

        return [
            'procedimiento' => self::conProcedimiento($delegacion)
                ? ['obligatorio' => in_array('OPECPMU', $obligatorios, true), 'lista' => self::procedimientos($delegacion)] : null,
            'autorizaciones' => match (self::modoAutorizaciones()) {
                VeolabAuthorizations::BLOQUEAR => 'bloquear', VeolabAuthorizations::AVISAR => 'avisar', default => null
            },
            'equipos' => self::conEquipos(),
            'vencidos' => match (self::conEquipos() ? VeolabStock::expiredEquipmentMode() : null) {
                null => null, VeolabStock::VENCIDOS_BLOQUEAR => 'bloquear', default => 'avisar'
            },
            'motivo' => self::pideMotivo(),
            'bloqueo' => self::bloqueaFirmada(),
            'firma' => self::firmaMuestreador(),
            'usuario' => $ctx['nombre'],
            'numero' => trim((string) ($con->CONCNAC ?? '')) ?: null,
        ];
    }

    /** LABCON.CONCAUT: A avisar, B bloquear o null si no se comprueban las autorizaciones. */
    private static function modoAutorizaciones(): ?string
    {
        if (! VeolabAuthorizations::available() || ! VeolabEsquema::tieneColumna('LABCON', 'CONCAUT')) {
            return null;
        }
        $modo = (string) DB::connection('dynamic')->table('LABCON')->where('CON1COD', 1)->value('CONCAUT');

        return in_array($modo, [VeolabAuthorizations::AVISAR, VeolabAuthorizations::BLOQUEAR], true) ? $modo : null;
    }

    // --- Procedimiento --------------------------------------------------------------------------

    /** Técnicas de muestreo en vigor, con quién está autorizado y su documento para verlo en campo. */
    private static function procedimientos(string $delegacion): array
    {
        $db = DB::connection('dynamic');
        $personas = [];
        if (self::modoAutorizaciones() !== null) {
            foreach ($db->table('GRHAUT as a')->join('LABTEC as t', fn ($j) => $j->on('t.DEL3COD', '=', 'a.TEC3DEL')->on('t.TEC1COD', '=', 'a.TEC3COD'))
                ->where('t.TECBMUE', 'T')->get(['a.TEC3DEL', 'a.TEC3COD', 'a.EMP3DEL', 'a.EMP3COD', 'a.AUTCEST', 'a.AUTDCAD']) as $a) {
                $personas[$a->TEC3DEL."\x1B".$a->TEC3COD][VeolabWebInformes::id([(string) $a->EMP3DEL, (int) $a->EMP3COD])] = [
                    'autorizado' => $a->AUTCEST === VeolabAuthorizations::AUTORIZADO,
                    'caduca' => $a->AUTDCAD === null || $a->AUTDCAD === '' ? null : substr((string) $a->AUTDCAD, 0, 10),
                ];
            }
        }

        return $db->table('LABTEC')->where('TECBMUE', 'T')->whereIn('DEL3COD', array_unique(['', $delegacion]))
            ->where(fn ($w) => $w->whereNull('TECBBAJ')->orWhere('TECBBAJ', '<>', 'T'))
            ->orderBy('TECCNOM')->limit(200)->get(['DEL3COD', 'TEC1COD', 'TECCNOM', 'TECCMET', 'TECDACR'])
            ->map(function ($t) use ($personas) {
                $documento = self::documento((string) $t->DEL3COD, (string) $t->TEC1COD);

                return [
                    'id' => VeolabWebInformes::id([(string) $t->DEL3COD, (string) $t->TEC1COD]),
                    'nombre' => trim((string) $t->TECCNOM) ?: (string) $t->TEC1COD,
                    'metodo' => trim((string) $t->TECCMET) ?: null,
                    'acreditado' => $t->TECDACR !== null,
                    // Cambia con cada edición: la web sabe si su copia sirve
                    'documento' => $documento === null ? null
                        : ['nombre' => trim((string) $documento[0]->FATCNOM), 'edicion' => (int) $documento[0]->FAT1COD.'.'.$documento[1]],
                    'personas' => (object) ($personas[$t->DEL3COD."\x1B".$t->TEC1COD] ?? []),
                ];
            })->all();
    }

    /**
     * El PDF del procedimiento: el documento ligado a esa técnica (DOCFAT.TEC2COD), en su edición
     * aprobada si es un documento controlado. Ni borradores ni obsoletos, ni los de la papelera.
     * Devuelve [documento, versión] o null.
     */
    public static function documento(string $del, string $cod): ?array
    {
        if (! VeolabEsquema::tieneTabla('DOCFAT') || ! VeolabEsquema::tieneColumna('DOCFAT', 'TEC2COD')) {
            return null;
        }
        $consulta = DB::connection('dynamic')->table('DOCFAT')->where('DEL3COD', $del)->where('TEC2COD', $cod)
            ->where('FATCTIP', 'pdf')->where('DIR2COD', '<>', 0);
        VeolabDocuments::whereNotShortcut($consulta);
        $libre = null;
        foreach ($consulta->orderByDesc('FAT1COD')->limit(50)->get() as $d) {
            if (! VeolabDocumentControl::isControlled($d)) {
                $libre ??= [$d, (int) $d->VER2COD];
            } elseif (in_array(VeolabDocumentControl::state($d), ['V', 'P'], true)) {
                return [$d, (int) $d->VER2APR];
            }
        }

        return $libre;
    }

    /** El documento de un procedimiento por su identificador, si está en vigor y es de su delegación. */
    public static function documentoDe(array $ctx, string $id): ?array
    {
        $t = self::conProcedimiento($ctx['delegacion']) ? self::tecnica($ctx['delegacion'], $id) : null;

        return $t === null ? null : self::documento((string) $t->DEL3COD, (string) $t->TEC1COD);
    }

    private static function tecnica(string $delegacion, string $id): ?object
    {
        $clave = VeolabWebInformes::claveDe($id, 2);

        return $clave === null || ! in_array((string) $clave[0], ['', $delegacion], true) ? null
            : DB::connection('dynamic')->table('LABTEC')->where('DEL3COD', (string) $clave[0])->where('TEC1COD', (string) $clave[1])
                ->where('TECBMUE', 'T')->first(['DEL3COD', 'TEC1COD', 'TECCNOM', 'TECCMET', 'TECDACR']);
    }

    /**
     * Procedimiento que proponen unos servicios ([[del, cod], ...]): el de todos ellos si solo hay uno
     * distinto y no está de baja; con varios distintos, ninguno (como en la ficha de operación).
     */
    public static function propuesto(array $servicios): ?string
    {
        if ($servicios === [] || ! VeolabEsquema::tieneColumna('LABSER', 'TEM2COD')) {
            return null;
        }
        $filas = DB::connection('dynamic')->table('LABSER as s')
            ->join('LABTEC as t', fn ($j) => $j->on('t.DEL3COD', '=', 's.TEM2DEL')->on('t.TEC1COD', '=', 's.TEM2COD'))
            ->where('t.TECBMUE', 'T')->where(fn ($w) => $w->whereNull('t.TECBBAJ')->orWhere('t.TECBBAJ', '<>', 'T'))
            ->where(function ($w) use ($servicios) {
                foreach ($servicios as [$del, $cod]) {
                    $w->orWhere(fn ($x) => $x->where('s.DEL3COD', $del)->where('s.SER1COD', $cod));
                }
            })->distinct()->get(['s.TEM2DEL', 's.TEM2COD']);

        return count($filas) === 1 ? VeolabWebInformes::id([(string) $filas[0]->TEM2DEL, (string) $filas[0]->TEM2COD]) : null;
    }

    /** Procedimiento guardado en una operación ([del, ser, cod]), o null. */
    public static function deOperacion(array $op): ?array
    {
        if (! VeolabEsquema::tieneColumna('LABOPE', 'OPECPMU') || ! VeolabEsquema::tieneColumna('LABOPE', 'TEM2COD')) {
            return null;
        }
        $db = DB::connection('dynamic');
        $f = $db->table('LABOPE')->where('DEL3COD', $op[0])->where('OPE1SER', $op[1])->where('OPE1COD', $op[2])
            ->first(['TEM2DEL', 'TEM2COD', 'OPECPMU', 'OPEDPMU', 'OPETREC']);
        if ($f === null || trim((string) $f->TEM2COD) === '') {
            return null;
        }
        $nombre = trim((string) $db->table('LABTEC')->where('DEL3COD', $f->TEM2DEL)->where('TEC1COD', $f->TEM2COD)->value('TECCNOM'));
        $metodo = trim((string) $f->OPECPMU);

        return [
            'id' => VeolabWebInformes::id([(string) $f->TEM2DEL, (string) $f->TEM2COD]),
            'nombre' => $nombre ?: $metodo,
            // Sin metodología, la copia es el propio nombre
            'metodo' => $metodo === '' || $metodo === $nombre ? null : $metodo,
            // Una acreditación posterior a la toma no cuenta (el escritorio guarda la fecha sin compararla)
            'acreditado' => $f->OPEDPMU !== null && ($f->OPETREC === null || substr((string) $f->OPEDPMU, 0, 10) <= substr((string) $f->OPETREC, 0, 10)),
        ];
    }

    /**
     * Anota el procedimiento de una toma y decide si es acreditada. $id: el elegido ('' = ninguno) o
     * null para no cambiarlo (o, si aún no hay, poner el propuesto). Devuelve los avisos.
     */
    public static function anotarProcedimiento(string $delegacion, object $op, ?string $id, array $servicios): array
    {
        if (! self::conProcedimiento($delegacion)) {
            return [];
        }
        $db = DB::connection('dynamic');
        $fila = fn () => $db->table('LABOPE')->where('DEL3COD', $op->DEL3COD)->where('OPE1SER', $op->OPE1SER)->where('OPE1COD', $op->OPE1COD);
        $actual = $fila()->first(['TEM2DEL', 'TEM2COD', 'OPECPMU', 'OPEDPMU', 'EMP2DEL', 'EMP2COD', 'OPETREC']);
        $guardado = trim((string) $actual->TEM2COD) === '' ? null
            : VeolabWebInformes::id([(string) $actual->TEM2DEL, (string) $actual->TEM2COD]);
        $id ??= $guardado ?? self::propuesto($servicios) ?? '';
        if ($id === '') {
            $fila()->update(['TEM2DEL' => null, 'TEM2COD' => null, 'OPECPMU' => null, 'OPEDPMU' => null]);

            return [];
        }
        $t = self::tecnica($delegacion, $id);
        if ($t === null) {
            return $id === $guardado ? [] : ['El procedimiento de muestreo elegido ya no existe: la muestra '
                .($guardado === null ? 'se ha quedado sin él' : 'conserva el que tenía')];
        }
        $dia = substr((string) ($actual->OPETREC ?? now()), 0, 10);
        // Una acreditación posterior a la toma no cuenta
        $vigente = $t->TECDACR !== null && substr((string) $t->TECDACR, 0, 10) <= $dia ? $t->TECDACR : null;
        if ($id === $guardado) {
            // El mismo: conserva la metodología y la acreditación de entonces
            $acreditado = $actual->OPEDPMU ?? $vigente;
            $metodo = (string) $actual->OPECPMU;
        } else {
            $acreditado = $vigente;
            $metodo = mb_substr(trim((string) $t->TECCMET) ?: trim((string) $t->TECCNOM), 0, 255);
        }

        $avisos = [];
        if ($acreditado !== null) {
            [$motivos, $avisos] = self::incumplimientos($op, $t, (string) $actual->EMP2DEL, (int) $actual->EMP2COD, $dia);
            if ($motivos !== []) {
                $acreditado = null;
                $avisos[] = 'La toma se ha guardado sin la marca de acreditada: '.implode('; ', $motivos);
            }
        }
        $fila()->update(['TEM2DEL' => $t->DEL3COD, 'TEM2COD' => $t->TEC1COD, 'OPECPMU' => $metodo, 'OPEDPMU' => $acreditado]);

        return $avisos;
    }

    /** Lo que impide que una toma sea acreditada y lo que solo merece un aviso: [motivos, avisos]. */
    private static function incumplimientos(object $op, object $t, string $empDel, int $empCod, string $dia): array
    {
        $db = DB::connection('dynamic');
        $motivos = [];
        $avisos = [];
        if ($empCod > 0 && self::modoAutorizaciones() !== null) {
            $a = $db->table('GRHAUT')->where('EMP3DEL', $empDel)->where('EMP3COD', $empCod)
                ->where('TEC3DEL', $t->DEL3COD)->where('TEC3COD', $t->TEC1COD)->first(['AUTCEST', 'AUTDCAD']);
            $nombre = trim((string) $db->table('GRHEMP')->where('DEL3COD', $empDel)->where('EMP1COD', $empCod)->value('EMPCNOM')) ?: (string) $empCod;
            if ($a === null) {
                $avisos[] = "{$nombre} no tiene autorización registrada para {$t->TECCNOM}";
            } elseif (! VeolabAuthorizations::isValid($a->AUTCEST, $a->AUTDCAD, $dia)) {
                $motivos[] = "{$nombre} no tiene autorización vigente para {$t->TECCNOM} ("
                    .VeolabAuthorizations::situationText($a->AUTCEST, $a->AUTDCAD, $dia).')';
            }
        }
        if (self::conEquipos() && VeolabStock::expiredEquipmentMode() !== null) {
            foreach (self::equiposUsados([(string) $op->DEL3COD, (string) $op->OPE1SER, (int) $op->OPE1COD]) as $e) {
                $motivo = VeolabStock::expiredReason($e->SELCESA, $e->SELDCAL, $e->SELDVER, $e->SELDMAN, $e->SELDCAD, $dia);
                if ($motivo !== '') {
                    $motivos[] = self::textoEquipo((string) $e->PRDCDES, (string) $e->SEM2COD).': '.$motivo;
                }
            }
        }
        if (self::conEquipos()) {
            foreach (self::medidasSinEquipo([(string) $op->DEL3COD, (string) $op->OPE1SER, (int) $op->OPE1COD]) as $medida) {
                $motivos[] = "{$medida}: falta indicar el equipo";
            }
        }

        return [array_values(array_unique($motivos)), $avisos];
    }

    /**
     * Nombres de lo medido en campo sin decir con qué equipo, si el parámetro tiene equipos entre los que
     * elegir: sin él la toma no es acreditada (decidido el 26-12-2026).
     */
    private static function medidasSinEquipo(array $op): array
    {
        if (! VeolabEsquema::tieneColumna('LABTEC', 'TECBCAM')) {
            return [];
        }
        $db = DB::connection('dynamic');
        $sinEquipo = [];
        foreach ($db->table('LABRES as r')
            ->join('LABTEC as t', fn ($j) => $j->on('t.DEL3COD', '=', 'r.TEC3DEL')->on('t.TEC1COD', '=', 'r.TEC3COD'))
            ->where('r.OPE3DEL', $op[0])->where('r.OPE3SER', $op[1])->where('r.OPE3COD', $op[2])->where('t.TECBCAM', 'T')
            ->where(fn ($w) => $w->whereNull('r.EQM2COD')->orWhere('r.EQM2COD', ''))
            ->get(['r.TEC3DEL', 'r.TEC3COD', 't.TECCNOM']) as $t) {
            $columna = VeolabWebMuestreo::columnaMedida((string) $t->TEC3DEL, (string) $t->TEC3COD);
            $valor = $columna === null ? '' : trim((string) $db->table('LABCOR')
                ->where('OPE3DEL', $op[0])->where('OPE3SER', $op[1])->where('OPE3COD', $op[2])
                ->where('TEC3DEL', $t->TEC3DEL)->where('TEC3COD', $t->TEC3COD)->where('COR1COD', $columna->COT1COD)->value('CORCVAL'));
            if ($valor !== '' && self::equipos((string) $t->TEC3DEL, (string) $t->TEC3COD) !== []) {
                $sinEquipo[] = trim((string) $t->TECCNOM);
            }
        }

        return $sinEquipo;
    }

    // --- Equipo de cada medida ------------------------------------------------------------------

    /** Equipos con los que se puede hacer una medida: los de su técnica (LABTYQ), con sus series. */
    public static function equipos(string $tecDel, string $tecCod): array
    {
        $filas = DB::connection('dynamic')->table('LABTYQ as q')
            ->join('ALMPRD as p', fn ($j) => $j->on('p.DEL3COD', '=', 'q.PRD3DEL')->on('p.PRD1COD', '=', 'q.PRD3COD'))
            ->join('ALMSEL as s', fn ($j) => $j->on('s.PRD3DEL', '=', 'q.PRD3DEL')->on('s.PRD3COD', '=', 'q.PRD3COD'))
            ->where('q.TEC3DEL', $tecDel)->where('q.TEC3COD', $tecCod)->where('p.PRDBEQU', 'T')
            ->where(fn ($w) => $w->whereNull('s.SELCESA')->orWhere('s.SELCESA', '<>', 'B'))
            ->orderBy('p.PRDCDES')->orderBy('s.SEL1COD')
            ->get(['q.PRD3DEL', 'q.PRD3COD', 'q.TYQBPRE', 'p.PRDCDES', 's.SEL1COD', 's.SELCESA', 's.SELDCAL', 's.SELDVER', 's.SELDMAN', 's.SELDCAD']);
        // Se da por elegido solo si no hay duda: el único o el único aparato del predeterminado
        $preferidos = $filas->where('TYQBPRE', 'T');
        $preferidos = $preferidos->isEmpty() ? $filas : $preferidos;

        return $filas->map(function ($f) use ($preferidos) {
            $fechas = array_filter(array_map(fn ($v) => substr((string) $v, 0, 10), [$f->SELDCAL, $f->SELDVER, $f->SELDMAN, $f->SELDCAD]),
                fn ($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && $v !== '0000-00-00');

            return [
                'id' => VeolabWebInformes::id([(string) $f->PRD3DEL, (string) $f->PRD3COD, (string) $f->SEL1COD]),
                'nombre' => self::textoEquipo((string) $f->PRDCDES, (string) $f->SEL1COD),
                'fuera' => $f->SELCESA === 'F',
                // Primer día en que ya no se puede usar (calibración, verificación, mantenimiento o caducidad)
                'vence' => $fechas === [] ? null : min($fechas),
                'predeterminado' => count($preferidos) === 1 && $preferidos->first() === $f,
            ];
        })->all();
    }

    private static function textoEquipo(string $descripcion, string $serie): string
    {
        return trim($descripcion).($serie === '' || $serie === VeolabStock::SERIE_UNICA ? '' : " ({$serie})");
    }

    /** Los equipos anotados en las medidas en campo de una operación. */
    private static function equiposUsados(array $op): iterable
    {
        return DB::connection('dynamic')->table('LABRES as r')
            ->join('ALMPRD as p', fn ($j) => $j->on('p.DEL3COD', '=', 'r.EQM2DEL')->on('p.PRD1COD', '=', 'r.EQM2COD'))
            ->leftJoin('ALMSEL as s', fn ($j) => $j->on('s.PRD3DEL', '=', 'r.EQM2DEL')->on('s.PRD3COD', '=', 'r.EQM2COD')->on('s.SEL1COD', '=', 'r.SEM2COD'))
            ->where('r.OPE3DEL', $op[0])->where('r.OPE3SER', $op[1])->where('r.OPE3COD', $op[2])
            ->get(['r.TEC3DEL', 'r.TEC3COD', 'r.EQM2DEL', 'r.EQM2COD', 'r.SEM2COD', 'p.PRDCDES', 's.SELCESA', 's.SELDCAL', 's.SELDVER', 's.SELDMAN', 's.SELDCAD']);
    }

    /** Equipo de cada medida de una operación: id de técnica => [id, nombre]. */
    public static function equiposDeOperacion(array $op): array
    {
        if (! VeolabEsquema::tieneColumna('LABRES', 'EQM2COD') || ! VeolabEsquema::tieneColumna('LABRES', 'SEM2COD')
            || ! VeolabEsquema::tieneTabla('ALMPRD') || ! VeolabEsquema::tieneTabla('ALMSEL')) {
            return [];
        }
        $equipos = [];
        foreach (self::equiposUsados($op) as $e) {
            $equipos[VeolabWebInformes::id([(string) $e->TEC3DEL, (string) $e->TEC3COD])] = [
                'id' => VeolabWebInformes::id([(string) $e->EQM2DEL, (string) $e->EQM2COD, (string) $e->SEM2COD]),
                'nombre' => self::textoEquipo((string) $e->PRDCDES, (string) $e->SEM2COD),
            ];
        }

        return $equipos;
    }

    /**
     * Anota el equipo elegido en cada medida ($equipos: id de técnica => id de equipo, '' = ninguno),
     * antes de grabar los valores: el uso de almacén de esa técnica pasa a ser el del equipo elegido, y
     * la comprobación de vencidos de los resultados mira el que se usó de verdad.
     */
    public static function anotarEquipos(object $op, array $tecnicas, array $equipos): void
    {
        if (! self::conEquipos()) {
            return;
        }
        $db = DB::connection('dynamic');
        foreach ($tecnicas as $id => $t) {
            if (! array_key_exists($id, $equipos)) {
                continue;
            }
            $elegido = (string) $equipos[$id];
            $clave = $elegido === '' ? null : VeolabWebInformes::claveDe($elegido, 3);
            if ($elegido !== '' && ($clave === null
                || ! in_array($elegido, array_column(self::equipos((string) $t->TEC3DEL, (string) $t->TEC3COD), 'id'), true))) {
                continue;   // dado de baja o quitado de la técnica después de descargar la visita
            }
            $resultado = fn () => $db->table('LABRES')->where('OPE3DEL', $op->DEL3COD)->where('OPE3SER', $op->OPE1SER)
                ->where('OPE3COD', $op->OPE1COD)->where('TEC3DEL', $t->TEC3DEL)->where('TEC3COD', $t->TEC3COD);
            $anterior = $resultado()->first(['EQM2DEL', 'EQM2COD', 'SEM2COD']);
            $resultado()->update(['EQM2DEL' => $clave[0] ?? null, 'EQM2COD' => $clave[1] ?? null, 'SEM2COD' => $clave[2] ?? null]);
            if ($clave !== null) {
                self::usoDeEquipo($op, $t, array_map('strval', $clave));
            } elseif ($anterior !== null && trim((string) $anterior->EQM2COD) !== '') {
                self::quitarUsoDeEquipo($op, $t, $anterior);
            }
        }
    }

    /** Se ha dejado sin indicar el equipo: su uso en esta técnica se quita, para que no cuente como usado. */
    private static function quitarUsoDeEquipo(object $op, object $t, object $equipo): void
    {
        $db = DB::connection('dynamic');
        if (! VeolabEsquema::tieneTabla('ALMMOV') || ! VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'ALM')) {
            return;
        }
        $db->table('ALMMOV')->where('MOVCTIP', VeolabStock::MOV_USO)
            ->where('OPE2DEL', $op->DEL3COD)->where('OPE2SER', $op->OPE1SER)->where('OPE2COD', $op->OPE1COD)
            ->where('TEC2DEL', $t->TEC3DEL)->where('TEC2COD', $t->TEC3COD)
            ->where('PRD2DEL', $equipo->EQM2DEL)->where('PRD2COD', $equipo->EQM2COD)->where('SEL2COD', $equipo->SEM2COD)
            ->delete();
    }

    /** El uso (ALMMOV tipo U) que se registró al crear la operación pasa a ser el del equipo elegido. */
    private static function usoDeEquipo(object $op, object $t, array $equipo): void
    {
        $db = DB::connection('dynamic');
        if (! VeolabEsquema::tieneTabla('ALMMOV') || ! VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'ALM')) {
            return;
        }
        $usos = $db->table('ALMMOV')->where('MOVCTIP', VeolabStock::MOV_USO)
            ->where('OPE2DEL', $op->DEL3COD)->where('OPE2SER', $op->OPE1SER)->where('OPE2COD', $op->OPE1COD)
            ->where('TEC2DEL', $t->TEC3DEL)->where('TEC2COD', $t->TEC3COD)->get(['DEL3COD', 'MOV1COD', 'PRD2DEL', 'PRD2COD']);
        $grupos = [];
        foreach ($db->table('LABTYQ')->where('TEC3DEL', $t->TEC3DEL)->where('TEC3COD', $t->TEC3COD)->get(['PRD3DEL', 'PRD3COD', 'TYQNGRU']) as $q) {
            $grupos[$q->PRD3DEL."\x1B".$q->PRD3COD] = (int) $q->TYQNGRU;
        }
        $suyo = $equipo[0]."\x1B".$equipo[1];
        // El del mismo aparato o, si no, el de otro alternativo de su grupo
        $uso = $usos->first(fn ($u) => $u->PRD2DEL."\x1B".$u->PRD2COD === $suyo)
            ?? (($grupos[$suyo] ?? 0) === 0 ? null : $usos->first(fn ($u) => ($grupos[$u->PRD2DEL."\x1B".$u->PRD2COD] ?? 0) === $grupos[$suyo]));
        $datos = ['PRD2DEL' => $equipo[0], 'PRD2COD' => $equipo[1], 'SEL2COD' => $equipo[2]];
        if ($uso !== null) {
            $db->table('ALMMOV')->where('DEL3COD', $uso->DEL3COD)->where('MOV1COD', $uso->MOV1COD)->update($datos);

            return;
        }
        do {
            $codigo = VeolabCodes::next('ALMMOV', '', (string) $op->DEL3COD);
        } while ($db->table('ALMMOV')->where('DEL3COD', $op->DEL3COD)->where('MOV1COD', $codigo)->exists());
        $db->table('ALMMOV')->insert($datos + ['DEL3COD' => $op->DEL3COD, 'MOV1COD' => $codigo, 'MOVCTIP' => VeolabStock::MOV_USO,
            'MOVDFEC' => $op->OPETREC ?? now()->format('Y-m-d H:i:s'), 'MOVNCAN' => 1, 'OPE2DEL' => $op->DEL3COD, 'OPE2SER' => $op->OPE1SER,
            'OPE2COD' => $op->OPE1COD, 'TEC2DEL' => $t->TEC3DEL, 'TEC2COD' => $t->TEC3COD, 'USU2DEL' => '', 'USU2COD' => '']);
    }

    // --- Registro -------------------------------------------------------------------------------

    /** ¿Está ya anotado lo que se envió con ese uuid? (un reintento) */
    public static function registrado(string $uuid): bool
    {
        return self::conRegistro() && DB::connection('dynamic')->table('LABRMU')->where('RMU1COD', $uuid)->exists();
    }

    /**
     * Añade una fila al registro de muestreo. $op y $recogida: [del, serie, código]. $datos: uuid,
     * registrada (hora del dispositivo), hora_editada, motivo, antes, ahora (listas), huella.
     */
    public static function registrar(array $ctx, string $tipo, ?array $op, ?array $recogida, array $datos = []): void
    {
        if (! self::conRegistro()) {
            return;
        }
        // LABRMU es latin1 (Windows-1252): MySQL rechaza la fila entera por un carácter que no exista en él
        // (≥, un emoji). En el JSON va escapado (\uXXXX), sin pérdida; en el motivo, como «?»
        $cabe = fn (string $v) => mb_convert_encoding(mb_convert_encoding($v, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252');
        $json = function ($v) use ($cabe) {
            $texto = empty($v) ? null : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $texto === null || $cabe($texto) === $texto ? $texto : json_encode($v, JSON_UNESCAPED_SLASHES);
        };
        DB::connection('dynamic')->table('LABRMU')->insertOrIgnore([
            'RMU1COD' => $datos['uuid'] ?? (string) Str::uuid(),
            'RMUCTIP' => $tipo,
            'RMUTSER' => now()->format('Y-m-d H:i:s'),
            'RMUTDIS' => empty($datos['registrada']) ? null : (new \DateTimeImmutable((string) $datos['registrada']))->format('Y-m-d H:i:s'),
            'RMUBEDI' => empty($datos['hora_editada']) ? null : 'T',
            'RMUCMOT' => isset($datos['motivo']) ? mb_substr($cabe(trim((string) $datos['motivo'])), 0, 255) : null,
            'RMUCANT' => $json($datos['antes'] ?? null),
            'RMUCNUE' => $json($datos['ahora'] ?? null),
            'RMUCHAS' => $datos['huella'] ?? null,
            'OPE2DEL' => $op[0] ?? null, 'OPE2SER' => $op[1] ?? null, 'OPE2COD' => $op[2] ?? null,
            'RCG2DEL' => $recogida[0] ?? null, 'RCG2SER' => $recogida[1] ?? null, 'RCG2COD' => $recogida[2] ?? null,
            'USU2DEL' => $ctx['usuario'][0], 'USU2COD' => $ctx['usuario'][1], 'RMUCUSU' => mb_substr($ctx['nombre'], 0, 100),
        ]);
    }

    /**
     * Lo registrado de una muestra, de lo primero a lo último: la toma (con sus avisos y las medidas
     * que no se pudieron grabar) y cada corrección con lo que cambió.
     */
    public static function historial(array $op): array
    {
        if (! self::conRegistro()) {
            return [];
        }

        return DB::connection('dynamic')->table('LABRMU')->where('OPE2DEL', $op[0])->where('OPE2SER', $op[1])->where('OPE2COD', $op[2])
            ->whereIn('RMUCTIP', [self::TOMA, self::CORRECCION])->orderBy('RMUTSER')->limit(100)->get()
            ->map(function ($r) {
                $antes = json_decode((string) $r->RMUCANT, true) ?: [];
                $ahora = json_decode((string) $r->RMUCNUE, true) ?: [];
                $cambios = [];
                if ($r->RMUCTIP === self::CORRECCION) {
                    foreach (array_unique(array_merge(array_keys($antes), array_keys($ahora))) as $campo) {
                        $cambios[] = ['campo' => (string) $campo, 'antes' => $antes[$campo] ?? null, 'ahora' => $ahora[$campo] ?? null];
                    }
                }

                return [
                    'tipo' => $r->RMUCTIP === self::TOMA ? 'toma' : 'correccion',
                    'cuando' => self::hora($r->RMUTSER),
                    'dispositivo' => self::hora($r->RMUTDIS),
                    'hora_editada' => $r->RMUBEDI === 'T',
                    'usuario' => trim((string) $r->RMUCUSU),
                    'motivo' => trim((string) $r->RMUCMOT) ?: null,
                    'cambios' => $cambios,
                    'avisos' => $r->RMUCTIP === self::TOMA ? array_values($ahora['avisos'] ?? []) : [],
                    'sin_grabar' => $r->RMUCTIP === self::TOMA ? array_map(fn ($n, $v) => ['nombre' => (string) $n, 'valor' => (string) $v],
                        array_keys($ahora['sin_grabar'] ?? []), array_values($ahora['sin_grabar'] ?? [])) : [],
                ];
            })->all();
    }

    /**
     * Lo registrado de una visita (recogida), de lo primero a lo último: cada firma, cada acta guardada
     * (con su huella) y cada reapertura, con su motivo y la firma que se quitó. Las tomas y correcciones
     * van en el historial de cada muestra.
     */
    public static function historialRecogida(array $recogida): array
    {
        if (! self::conRegistro()) {
            return [];
        }

        return DB::connection('dynamic')->table('LABRMU')->where('RCG2DEL', $recogida[0])->where('RCG2SER', $recogida[1])->where('RCG2COD', $recogida[2])
            ->whereIn('RMUCTIP', [self::FIRMA, self::ACTA, self::REAPERTURA])->orderBy('RMUTSER')->limit(100)->get()
            ->map(function ($r) {
                // La reapertura guarda en RMUCANT la firma quitada; la firma y el acta, lo suyo en RMUCNUE
                $datos = json_decode((string) ($r->RMUCTIP === self::REAPERTURA ? $r->RMUCANT : $r->RMUCNUE), true) ?: [];

                return [
                    'tipo' => match ($r->RMUCTIP) {
                        self::FIRMA => 'firma', self::ACTA => 'acta', default => 'reapertura'
                    },
                    'cuando' => self::hora($r->RMUTSER),
                    'dispositivo' => self::hora($r->RMUTDIS),
                    'usuario' => trim((string) $r->RMUCUSU),
                    'motivo' => trim((string) $r->RMUCMOT) ?: null,
                    'firma' => trim((string) ($datos['firma'] ?? '')) ?: null,
                    'dibujada' => ($datos['dibujada'] ?? false) === true,
                    'firmada' => $datos['firmada'] ?? null,
                    'documento' => $datos['documento'] ?? null,
                    'huella' => trim((string) $r->RMUCHAS) ?: null,
                ];
            })->all();
    }

    private static function hora($valor): ?string
    {
        return $valor === null || $valor === '' ? null : str_replace(' ', 'T', substr((string) $valor, 0, 19));
    }

    // --- Firmas ---------------------------------------------------------------------------------

    /** ¿Ha firmado el cliente la visita? (el nombre, la hora o la firma dibujada) */
    public static function firmada(object $recogida): bool
    {
        return trim((string) ($recogida->RCGCFIR ?? '')) !== '' || ! empty($recogida->RCGTFIR)
            || VeolabCollections::hasSignature((string) $recogida->DEL3COD, (string) $recogida->RCG1SER, (int) $recogida->RCG1COD);
    }

    /** Recogida de una operación (la suya o la de su fecha prevista), o null. */
    public static function recogidaDe(array $op): ?object
    {
        $db = DB::connection('dynamic');
        $o = $db->table('LABOPE')->where('DEL3COD', $op[0])->where('OPE1SER', $op[1])->where('OPE1COD', $op[2])
            ->first(['RCG2DEL', 'RCG2SER', 'RCG2COD', 'PLO2DEL', 'PLO2COD', 'FEP2COD']);
        if ($o !== null && (int) $o->RCG2COD <= 0 && (int) $o->PLO2COD > 0) {
            $o = $db->table('LABFEP')->where('PLO3DEL', (string) $o->PLO2DEL)->where('PLO3COD', $o->PLO2COD)->where('FEP1COD', $o->FEP2COD)
                ->first(['RCG2DEL', 'RCG2SER', 'RCG2COD']);
        }

        return $o === null || (int) $o->RCG2COD <= 0 ? null
            : VeolabCollections::find((string) $o->RCG2DEL, (string) $o->RCG2SER, (int) $o->RCG2COD);
    }

    /**
     * Firma del usuario (ACCFIR, la que Veolab pone en los informes) para el acta: [contenido, tipo], o
     * null si no la tiene o el laboratorio no usa la firma del muestreador.
     */
    public static function firmaUsuario(array $ctx): ?array
    {
        if (! self::firmaMuestreador() || ! VeolabEsquema::tieneTabla('ACCFIR')) {
            return null;
        }
        $imagen = '';
        foreach (DB::connection('dynamic')->table('ACCFIR')->where('DEL3COD', $ctx['usuario'][0])->where('USU3COD', $ctx['usuario'][1])
            ->orderBy('FIR1COD')->get(['FIRNTAM', 'FIRLIMA']) as $trozo) {
            $imagen .= substr((string) $trozo->FIRLIMA, 0, (int) $trozo->FIRNTAM ?: null);
        }
        $tipo = match (true) {
            str_starts_with($imagen, 'BM') => 'image/bmp',
            str_starts_with($imagen, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($imagen, 'GIF8') => 'image/gif',
            default => null,
        };

        return $tipo === null ? null : [$imagen, $tipo];
    }
}
