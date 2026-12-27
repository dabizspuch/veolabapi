<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\DocumentoController;
use App\Http\Controllers\OperacionController;
use App\Http\Controllers\ResultadoController;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Muestreo de Veolab Web (/api/web/muestreo): el trabajo de campo de un técnico, con las piezas
 * de Veolab 3.1 y el vocabulario del trabajo, no el de las tablas.
 *
 *  - Visita: una recogida (LABRCG) del técnico ese día o, para las muestras previstas sueltas
 *    (fechas de planificación sin recogida), el cliente de ese día, que se deduce.
 *  - Muestra: una fecha de planificación (LABFEP) o una operación no programada de la recogida.
 *    Pendiente: sin operación, o con la operación generada de antemano (estado 0) y sin fecha de
 *    recogida. Tomada: con operación tomada (fecha de recogida o ya recibida). No tomada: la fecha
 *    anulada (FEPCEST = 'N', con motivo) o la operación anulada.
 *  - Ruta del día: las recogidas del técnico con esa fecha (RCGDFEC), en su orden (RCGNORD), y sus
 *    muestras sueltas de ese día, en las que el recolector es el de la fecha o, si no tiene, el de
 *    su planificación (VeolabPlanningDates::listBetween). Las plantillas no son muestras previstas.
 *
 * Posición: solo con el módulo de geoposicionamiento (GEO) activo, como la pestaña de la operación
 * en Veolab. Sin él no se guarda la posición de la llegada ni de las tomas y no hay puntos cercanos:
 * el laboratorio decide si localiza a sus técnicos.
 *
 * Quién: personal o un usuario «otro» con acceso a Muestreo (LAB_MUE) y su ficha de empleado (ACCUSU.EMP2*) ve lo
 * suyo. Con acceso al planificador (LAB_PLA, módulo PLA) organiza: ve la ruta de cualquier
 * recolector y puede actuar en ella. Tomar exige escritura en Muestreo; mover visitas entre días,
 * muestreadores o de orden (Organizar), escritura en el planificador, como «Organizar recogidas…».
 * Necesita la estructura de Veolab Web de la base (recogidas y estado de las fechas).
 */
class VeolabWebMuestreo
{
    public const PENDIENTE = 'pendiente';

    public const TOMADA = 'tomada';

    public const NO_TOMADA = 'no_tomada';

    /** Máximo de muestras previstas de un día que se leen (protección). */
    private const MAXIMO_DIA = 500;

    /** Días hacia atrás en los que se buscan muestras atrasadas: más atrás son planificaciones que nadie cerró. */
    public const DIAS_ATRASADAS = 30;

    /** «Sin asignar»: lo que no tiene recolector, como si fuera uno más en Organizar. */
    private const SIN_RECOLECTOR = ['', 0];

    /**
     * Contexto del usuario, o null si no puede usar el muestreo: empleado (o null si su usuario no
     * tiene ficha de empleado), si organiza, si escribe, si se guarda la posición (módulo GEO) y la
     * etiqueta para la auditoría.
     */
    public static function contexto(object $usuario): ?array
    {
        // Personal y usuarios «otro» (externos que trabajan como personal); nunca un cliente
        if ((int) ($usuario->USUNTIP ?? 1) === 1 || ! self::estructura()) {
            return null;
        }
        $db = DB::connection('dynamic');
        $permiso = fn (string $funcion) => (int) ($db->table('ACCPYF')->where('DEL3COD', (string) ($usuario->PER2DEL ?? ''))
            ->where('PER3COD', (int) ($usuario->PER2COD ?? 0))->where('FUN3COD', $funcion)->value('PYFNACC') ?? 0);
        $muestreo = VeolabPermissions::access($permiso('LAB_MUE'));
        if ($muestreo === null) {
            return null;
        }
        $planificador = VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'PLA')
            ? VeolabPermissions::access($permiso('LAB_PLA')) : null;
        $empleado = (int) ($usuario->EMP2COD ?? 0) > 0 ? [(string) $usuario->EMP2DEL, (int) $usuario->EMP2COD] : null;

        return [
            'empleado' => $empleado,
            'organiza' => $planificador !== null,
            // Mover visitas (Organizar) cambia el planificador: hace falta escribir en él
            'organiza_escribe' => $planificador === 'E',
            'escribe' => $muestreo === 'E',
            'geoposicion' => VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'GEO'),
            'delegacion' => (string) $usuario->DEL3COD,
            'usuario' => [(string) $usuario->DEL3COD, (string) $usuario->USU1COD],
            'nombre' => trim((string) ($usuario->USUCNOM ?? '')) ?: (string) $usuario->USU1COD,
            'actor' => 'Veolab Web: '.(trim((string) ($usuario->USUCNOM ?? '')) ?: (string) $usuario->USU1COD),
        ];
    }

    /** ¿Tiene la base la estructura del muestreo (Veolab 3, recogidas)? */
    public static function estructura(): bool
    {
        return VeolabVersion::isV3() && VeolabEsquema::tieneTabla('LABRCG') && VeolabEsquema::tieneColumna('LABFEP', 'FEPCEST');
    }

    /**
     * Datos para empezar: el técnico, si organiza, si escribe, si se usa la posición (la web no la pide
     * sin el módulo GEO), los motivos y, para quien organiza, los recolectores.
     */
    public static function inicio(array $ctx): array
    {
        $db = DB::connection('dynamic');
        $empleado = $ctx['empleado'] === null ? null : self::empleado($ctx['empleado']);

        return [
            'empleado' => $empleado,
            'organiza' => $ctx['organiza'],
            'organiza_escribe' => $ctx['organiza_escribe'],
            'escribe' => $ctx['escribe'],
            'geoposicion' => $ctx['geoposicion'],
            // ¿Hay planificaciones con plazo mensual? Sin ellas la web no enseña «Este mes»
            'plazo_mensual' => VeolabPlanningDates::conPlazoMensual()
                && $db->table('LABPLO')->where('PLOCPLZ', 'M')->exists(),
            'motivos' => VeolabEsquema::tieneTabla('LABMOT')
                ? $db->table('LABMOT')->whereIn('DEL3COD', ['', $ctx['delegacion']])->orderBy('MOTCVAL')->pluck('MOTCVAL')
                    ->map(fn ($m) => trim((string) $m))->filter()->unique()->values()->all()
                : [],
            'recolectores' => $ctx['organiza'] ? self::recolectores($ctx) : [],
            // Muestreo acreditado (Veolab 3.2): lo que use el laboratorio, o null
            'acreditacion' => VeolabMuestreoAcreditado::opciones($ctx),
        ];
    }

    /**
     * Ruta de un día (Y-m-d): las visitas del recolector, en orden. Quien organiza puede pedir la de
     * otro ($empleadoId); si no, la suya. null si no hay de quién (usuario sin ficha de empleado).
     */
    public static function ruta(array $ctx, string $fecha, ?string $empleadoId): ?array
    {
        $empleado = self::recolectorPedido($ctx, $empleadoId);
        if ($empleado === null) {
            return null;
        }

        return [
            'fecha' => $fecha,
            'empleado' => self::empleado($empleado),
            'visitas' => self::visitasDias($empleado, [$fecha])[$fecha],
        ];
    }

    /**
     * Lo atrasado antes de $hoy (Y-m-d, el día del dispositivo): las visitas de los últimos
     * DIAS_ATRASADAS días con alguna muestra aún por tomar (ni tomada ni «no se pudo tomar»), de la
     * más antigua a la más reciente, sin las muestras. Null si no hay recolector.
     */
    public static function atrasadas(array $ctx, string $hoy, ?string $empleadoId): ?array
    {
        $empleado = self::recolectorPedido($ctx, $empleadoId);
        if ($empleado === null) {
            return null;
        }
        $dia = new \DateTimeImmutable($hoy);
        $fechas = [];
        for ($i = self::DIAS_ATRASADAS; $i >= 1; $i--) {
            $fechas[] = $dia->modify("-{$i} days")->format('Y-m-d');
        }
        $visitas = [];
        foreach (self::visitasDias($empleado, $fechas) as $delDia) {
            foreach ($delDia as $v) {
                if ($v['resumen']['total'] - $v['resumen']['tomadas'] - $v['resumen']['no_tomadas'] > 0) {
                    $visitas[] = $v;
                }
            }
        }

        return ['desde' => reset($fechas), 'hasta' => end($fechas), 'empleado' => self::empleado($empleado), 'visitas' => $visitas];
    }

    /**
     * Los siete días desde $fecha, cada uno con sus visitas (sin las muestras), para ver la semana de
     * un vistazo. Null si no hay recolector.
     */
    public static function semana(array $ctx, string $fecha, ?string $empleadoId): ?array
    {
        $empleado = self::recolectorPedido($ctx, $empleadoId);
        if ($empleado === null) {
            return null;
        }
        $dia = new \DateTimeImmutable($fecha);
        $fechas = [];
        for ($i = 0; $i < 7; $i++) {
            $fechas[] = $dia->modify("+{$i} days")->format('Y-m-d');
        }
        $dias = [];
        foreach (self::visitasDias($empleado, $fechas) as $f => $visitas) {
            $dias[] = ['fecha' => $f, 'visitas' => $visitas];
        }

        return ['desde' => $fecha, 'empleado' => self::empleado($empleado), 'dias' => $dias];
    }

    /**
     * El mes (Y-m) del recolector con plazo mensual: las visitas «del mes» (por cliente, con las
     * fechas de plazo mensual aún sin día y sueltas, las que no están en una recogida), las del mes
     * anterior que se quedaron sin día y por tomar, y el resumen de todas las de plazo mensual del
     * mes, con día fijado o sin él. Sin las muestras. Null si no hay recolector.
     */
    public static function mes(array $ctx, string $mes, ?string $empleadoId): ?array
    {
        $empleado = self::recolectorPedido($ctx, $empleadoId);
        if ($empleado === null) {
            return null;
        }
        $inicio = new \DateTimeImmutable($mes.'-01');
        $todas = self::fechasMensuales($empleado, $inicio);
        $anteriores = array_filter(self::fechasMensuales($empleado, $inicio->modify('-1 month')),
            fn ($m) => ! $m['_fijado'] && $m['estado'] === self::PENDIENTE);

        return [
            'mes' => $mes,
            'empleado' => self::empleado($empleado),
            'resumen' => self::resumen($todas),
            'visitas' => self::agruparMes($empleado, $inicio->format('Y-m'), array_filter($todas, fn ($m) => ! $m['_fijado'])),
            'anteriores' => self::agruparMes($empleado, $inicio->modify('-1 month')->format('Y-m'), $anteriores),
        ];
    }

    /**
     * Da un día ($fecha, Y-m-d) a las muestras aún por tomar de una visita «del mes». Dentro de su
     * mes se fija el día de cada fecha (como «Fijar el día» de Veolab) y pasan a la ruta de ese día.
     * Con el mes ya acabado no se puede fijar (la fecha se reconoce por su mes): se hace una recogida
     * ese día con ellas, como «Organizar recogidas…», y la fecha planificada sigue en su mes. Las
     * suyas, con escritura en Muestreo; las de otro, quien organiza con escritura en el planificador.
     * Devuelve [id de la visita de ese día, si se puede deshacer] o null si no existe, no puede o no
     * queda nada; BusinessRuleException dia_fuera_del_mes si el día no es del mes y este no ha acabado.
     */
    public static function fijarDia(array $ctx, string $id, string $fecha): ?array
    {
        $c = self::claveMes($ctx, $id);
        if ($c === null) {
            return null;
        }
        [, $empDel, $empCod, $cliDel, $cliCod, $mes] = $c;
        $inicio = new \DateTimeImmutable($mes.'-01');
        $fin = $inicio->modify('last day of this month')->format('Y-m-d');
        $fechas = array_values(array_filter(VeolabPlanningDates::listBetween([
            'desde' => $inicio->format('Y-m-d'), 'hasta' => $fin,
            'recolector_delegacion' => $empDel, 'recolector_codigo' => $empCod, 'sin_recolector' => $empCod === 0,
            'recogida' => 'F', 'plazo' => 'mes', 'estado' => VeolabPlanningDates::PENDIENTE,
        ], self::MAXIMO_DIA), fn ($f) => (string) $f['cliente_delegacion'] === $cliDel && (string) $f['cliente_codigo'] === $cliCod));
        if ($fechas === []) {
            return null;
        }
        $claves = array_map(fn ($f) => [(string) $f['planificacion_delegacion'], (int) $f['planificacion_codigo'], (int) $f['codigo']], $fechas);
        $delMes = substr($fecha, 0, 7) === $mes;
        if (! $delMes && ($fecha < $inicio->format('Y-m-d') || now()->format('Y-m-d') <= $fin)) {
            throw new BusinessRuleException('El día tiene que ser del mes de la toma', 'dia_fuera_del_mes');
        }

        return DB::connection('dynamic')->transaction(function () use ($ctx, $claves, $fecha, $delMes, $c) {
            [, $empDel, $empCod, $cliDel, $cliCod] = $c;
            if ($delMes) {
                foreach ($claves as [$del, $plo, $fep]) {
                    VeolabPlanningDates::fixDay($del, $plo, $fep, $fecha, $ctx['actor']);
                }

                return [self::id(['C', $empDel, $empCod, $cliDel, $cliCod, $fecha]), true];
            }
            $recogida = VeolabCollections::create([
                'delegacion' => $claves[0][0], 'serie' => '', 'fecha' => $fecha,
                'cliente_delegacion' => $cliDel, 'cliente_codigo' => $cliCod,
                'empleado_recolector_delegacion' => $empDel, 'empleado_recolector_codigo' => $empCod,
            ], $claves, [], $ctx['actor']);

            return [self::id(['R', $recogida[0], $recogida[1], $recogida[2]]), false];
        });
    }

    /**
     * Deshace fijarDia: las muestras de plazo mensual con día fijado de una visita suelta (un cliente
     * ese día) que siguen por tomar vuelven a su mes. Devuelve el id de la visita del mes, o null si
     * no existe, no puede o no hay ninguna.
     */
    public static function soltarDia(array $ctx, string $id): ?string
    {
        $c = self::claveVisita($id);
        if ($c === null || $c[0] !== 'C' || ! self::puedeFijar($ctx, [$c[1], $c[2]], $c[3])) {
            return null;
        }
        [, $empDel, $empCod, $cliDel, $cliCod, $dia] = $c;
        $fechas = array_filter(VeolabPlanningDates::listBetween([
            'desde' => $dia, 'hasta' => $dia,
            'recolector_delegacion' => $empDel, 'recolector_codigo' => $empCod, 'sin_recolector' => $empCod === 0,
            'recogida' => 'F', 'plazo' => 'mensual', 'estado' => VeolabPlanningDates::PENDIENTE,
        ], self::MAXIMO_DIA), fn ($f) => ($f['dia_fijado'] ?? 'F') === 'T'
            && (string) $f['cliente_delegacion'] === $cliDel && (string) $f['cliente_codigo'] === $cliCod);
        if ($fechas === []) {
            return null;
        }
        DB::connection('dynamic')->transaction(function () use ($ctx, $fechas) {
            foreach ($fechas as $f) {
                VeolabPlanningDates::fixDay($f['planificacion_delegacion'], $f['planificacion_codigo'], $f['codigo'], null, $ctx['actor']);
            }
        });

        return self::id(['M', $empDel, $empCod, $cliDel, $cliCod, substr($dia, 0, 7)]);
    }

    /** [M, recolector del, recolector cod, cliente del, cliente cod, Y-m] de una visita del mes que el usuario puede fijar, o null. */
    private static function claveMes(array $ctx, string $id): ?array
    {
        $c = self::decodificar($id);
        if (! is_array($c) || count($c) !== 6 || ($c[0] ?? null) !== 'M' || ! is_string($c[1]) || ! is_int($c[2])
            || ! is_string($c[3]) || ! is_string($c[4]) || ! is_string($c[5]) || ! preg_match('/^\d{4}-\d{2}$/', $c[5])) {
            return null;
        }

        return self::puedeFijar($ctx, [$c[1], $c[2]], $c[3]) ? $c : null;
    }

    /** Dar o quitar el día: lo suyo, con escritura en Muestreo o en el planificador; lo de otro, con la del planificador. */
    private static function puedeFijar(array $ctx, array $recolector, string $cliDel): bool
    {
        return $ctx['empleado'] !== null && $ctx['empleado'] === $recolector
            ? ($ctx['escribe'] || $ctx['organiza_escribe'])
            : ($ctx['organiza_escribe'] && self::deSuDelegacion($ctx, $recolector[0]) && self::deSuDelegacion($ctx, $cliDel));
    }

    /** Las fechas de plazo mensual del recolector en el mes de $inicio como muestras, con _fijado (día fijado o en una recogida). */
    private static function fechasMensuales(array $empleado, \DateTimeImmutable $inicio): array
    {
        $fechas = VeolabPlanningDates::listBetween([
            'desde' => $inicio->format('Y-m-d'), 'hasta' => $inicio->modify('last day of this month')->format('Y-m-d'),
            'recolector_delegacion' => $empleado[0], 'recolector_codigo' => $empleado[1], 'sin_recolector' => $empleado[1] === 0,
            'plazo' => 'mensual',
        ], 2000);
        $fijadas = [];
        foreach ($fechas as $f) {
            if (($f['dia_fijado'] ?? 'F') === 'T' || $f['recogida'] !== null) {
                $fijadas[self::id(['F', (string) $f['planificacion_delegacion'], (int) $f['planificacion_codigo'], (int) $f['codigo']])] = true;
            }
        }

        return array_map(fn ($m) => $m + ['_fijado' => isset($fijadas[$m['id']])],
            self::filasFechas(array_map(fn ($f) => [$f['planificacion_delegacion'], $f['planificacion_codigo'], $f['codigo']], $fechas)));
    }

    /** Muestras de plazo mensual agrupadas por cliente como visitas «del mes» ($mes, Y-m), sin las muestras. */
    private static function agruparMes(array $empleado, string $mes, array $filas): array
    {
        $porCliente = [];
        foreach ($filas as $m) {
            $porCliente[$m['_cliente'][0]."\x1B".$m['_cliente'][1]][] = $m;
        }
        $out = [];
        foreach ($porCliente as $muestras) {
            [$cliDel, $cliCod] = $muestras[0]['_cliente'];
            $out[] = [
                'id' => self::id(['M', $empleado[0], $empleado[1], $cliDel, $cliCod, $mes]),
                'tipo' => 'mes',
                'mes' => $mes,
                'cliente' => self::cliente($cliDel, $cliCod),
                'resumen' => self::resumen($muestras),
                'posicion' => self::posicion($muestras),
                'descripciones' => array_values(array_unique(array_filter(array_column($muestras, 'descripcion')))),
            ];
        }
        usort($out, fn ($a, $b) => strcoll((string) ($a['cliente']['nombre'] ?? ''), (string) ($b['cliente']['nombre'] ?? '')));

        return $out;
    }

    /**
     * Organizar un día (solo quien organiza): «Sin asignar» (recogidas sin recolector y muestras
     * previstas sueltas sin recolector, de su delegación) y una columna por muestreador con trabajo
     * ese día, por nombre, cada una con sus visitas en el orden de su ruta. Null si no organiza.
     */
    public static function organizar(array $ctx, string $fecha): ?array
    {
        if (! $ctx['organiza']) {
            return null;
        }
        $db = DB::connection('dynamic');
        $desde = $fecha.' 00:00:00';
        $hasta = $fecha.' 23:59:59';
        $claves = [];
        $recogidas = $db->table('LABRCG')->where('RCGDFEC', '>=', $desde)->where('RCGDFEC', '<=', $hasta)
            ->where(fn ($q) => $q->whereNull('RCGCEST')->orWhere('RCGCEST', '<>', 'A'))
            ->where('EMP2COD', '>', 0)->distinct()->get(['EMP2DEL', 'EMP2COD']);
        foreach ($recogidas as $r) {
            $claves[] = [(string) $r->EMP2DEL, (int) $r->EMP2COD];
        }
        foreach (VeolabPlanningDates::listBetween(['desde' => $fecha, 'hasta' => $fecha, 'recogida' => 'F', 'plazo' => 'dia'], 2000) as $f) {
            if ((int) $f['recolector_codigo'] > 0) {
                $claves[] = [(string) $f['recolector_delegacion'], (int) $f['recolector_codigo']];
            }
        }
        $tomas = VeolabCollections::whereUnplanned($db->table('LABOPE'))->where('EMP2COD', '>', 0)
            ->where('OPETREC', '>=', $desde)->where('OPETREC', '<=', $hasta)
            ->where(fn ($q) => $q->whereNull('RCG2COD')->orWhere('RCG2COD', 0))
            ->where(fn ($q) => $q->whereNull('OPEBANU')->orWhere('OPEBANU', '<>', 'T'))
            ->distinct()->get(['EMP2DEL', 'EMP2COD']);
        foreach ($tomas as $o) {
            $claves[] = [(string) $o->EMP2DEL, (int) $o->EMP2COD];
        }

        $columnas = [];
        foreach (array_unique(array_map(fn ($c) => json_encode($c), $claves)) as $json) {
            $empleado = json_decode($json, true);
            if (self::deSuDelegacion($ctx, $empleado[0])) {
                $columnas[] = ['recolector' => self::empleado($empleado), 'visitas' => self::visitasDias($empleado, [$fecha])[$fecha]];
            }
        }
        usort($columnas, fn ($a, $b) => strcoll($a['recolector']['nombre'], $b['recolector']['nombre']));
        // Lo que no es de nadie: solo lo de su delegación (o lo común)
        $sinAsignar = array_values(array_filter(self::visitasDias(self::SIN_RECOLECTOR, [$fecha])[$fecha],
            fn ($v) => self::deSuDelegacion($ctx, self::delegacionVisita($v['id']))));

        return ['fecha' => $fecha, 'columnas' => array_merge([['recolector' => null, 'visitas' => $sinAsignar]], $columnas)];
    }

    /**
     * Pasa una visita a un día y a un muestreador ($recolectorId; vacío, a «Sin asignar») y la pone
     * en la posición $posicion de esa ruta (desde 0; detrás de las recogidas si no hay tantas). Una
     * visita suelta se convierte antes en recogida, como «Organizar recogidas…» del escritorio. Una
     * visita empezada (con llegada o con muestras tomadas o no tomadas) solo cambia de orden.
     * Exige escritura en el planificador, no en Muestreo. Devuelve el id de la visita, ya recogida, o null si no existe o no puede organizarla.
     */
    public static function mover(array $ctx, string $id, string $fecha, ?string $recolectorId, int $posicion): ?string
    {
        $clave = self::claveVisita($id);
        if (! $ctx['organiza_escribe'] || $clave === null) {
            return null;
        }
        $destino = self::SIN_RECOLECTOR;
        if ($recolectorId !== null && $recolectorId !== '') {
            $c = self::decodificar($recolectorId);
            if (! is_array($c) || count($c) !== 2 || ! is_string($c[0]) || ! is_int($c[1]) || $c[1] <= 0
                || ! self::deSuDelegacion($ctx, $c[0])
                || ! DB::connection('dynamic')->table('GRHEMP')->where('DEL3COD', $c[0])->where('EMP1COD', $c[1])->exists()) {
                return null;
            }
            $destino = $c;
        }
        $visita = self::visitaSinMedidas($ctx, $id);
        if ($visita === null || ! self::deSuDelegacion($ctx, self::delegacionVisita($id))) {
            return null;
        }

        return DB::connection('dynamic')->transaction(function () use ($ctx, $clave, $visita, $fecha, $destino, $posicion) {
            [$del, $ser, $cod] = $clave[0] === 'R' ? [$clave[1], $clave[2], $clave[3]] : self::recogidaDeSuelta($ctx, $clave, $visita);
            $recogida = VeolabCollections::require($del, $ser, $cod);
            $actual = (int) $recogida->EMP2COD > 0 ? [(string) $recogida->EMP2DEL, (int) $recogida->EMP2COD] : self::SIN_RECOLECTOR;
            $otroDia = substr((string) $recogida->RCGDFEC, 0, 10) !== $fecha;
            if ($otroDia || $actual !== $destino) {
                $resumen = $visita['resumen'];
                if ($visita['llegada'] !== null || $resumen['tomadas'] > 0 || $resumen['no_tomadas'] > 0) {
                    throw new BusinessRuleException('La visita ya ha empezado: solo se puede cambiar su orden en la ruta', 'visita_empezada');
                }
                if ($otroDia) {
                    VeolabCollections::update($del, $ser, $cod, ['fecha' => $fecha], $ctx['actor']);
                }
                if ($actual !== $destino) {
                    VeolabCollections::setCollector($del, $ser, $cod, $destino[0], $destino[1], $ctx['actor']);
                }
            }
            self::ordenarRuta($ctx, $destino, $fecha, [$del, $ser, $cod], $posicion);

            return self::id(['R', $del, $ser, $cod]);
        });
    }

    /**
     * La recogida de una visita suelta (un cliente ese día), como «Organizar recogidas…» del
     * escritorio: con sus fechas sin operación y sus tomas sueltas, la fecha del día y su recolector,
     * ligada a la recogida periódica si todas sus planificaciones son de la misma. Las fechas
     * generadas de antemano no entran (tampoco en el escritorio) y siguen sueltas.
     */
    private static function recogidaDeSuelta(array $ctx, array $clave, array $visita): array
    {
        [, $empDel, $empCod, $cliDel, $cliCod, $dia] = $clave;
        $db = DB::connection('dynamic');
        $fechas = [];
        $tomas = [];
        foreach ($visita['muestras'] ?? [] as $m) {
            $k = self::claveMuestra((string) $m['id']);
            if ($k !== null && $k[0] === 'F') {
                $generada = $db->table('LABFEP')->where('PLO3DEL', $k[1])->where('PLO3COD', $k[2])->where('FEP1COD', $k[3])->value('FEPBCOM');
                if ($generada !== 'T') {
                    $fechas[] = [$k[1], $k[2], $k[3]];
                }
            } elseif ($k !== null) {
                $tomas[] = [$k[1], $k[2], $k[3]];
            }
        }
        if (! $fechas && ! $tomas) {
            throw new BusinessRuleException('Las muestras de esta visita ya están registradas en el laboratorio y no se pueden mover desde aquí', 'muestras_con_operacion');
        }
        $clave = VeolabCollections::create([
            'delegacion' => $fechas ? $fechas[0][0] : $tomas[0][0], 'serie' => '', 'fecha' => $dia,
            'cliente_delegacion' => $cliDel, 'cliente_codigo' => $cliCod,
            'empleado_recolector_delegacion' => $empDel, 'empleado_recolector_codigo' => $empCod,
        ], $fechas, $tomas, $ctx['actor']);

        if ($fechas && VeolabEsquema::tieneColumna('LABPLO', 'PGM2COD') && VeolabEsquema::tieneColumna('LABRCG', 'PGM2COD')) {
            $periodicas = $db->table('LABPLO')->where(function ($q) use ($fechas) {
                foreach ($fechas as [$del, $plo]) {
                    $q->orWhere(fn ($w) => $w->where('DEL3COD', $del)->where('PLO1COD', $plo));
                }
            })->get(['PGM2DEL', 'PGM2COD'])->map(fn ($p) => [(string) $p->PGM2DEL, (int) $p->PGM2COD])->unique()->values();
            if ($periodicas->count() === 1 && $periodicas[0][1] > 0) {
                $db->table('LABRCG')->where('DEL3COD', $clave[0])->where('RCG1SER', $clave[1])->where('RCG1COD', $clave[2])
                    ->update(['PGM2DEL' => $periodicas[0][0], 'PGM2COD' => $periodicas[0][1]]);
            }
        }

        return $clave;
    }

    /** Numera de nuevo las recogidas de la ruta (RCGNORD desde 1) con $movida en la posición pedida. */
    private static function ordenarRuta(array $ctx, array $empleado, string $fecha, array $movida, int $posicion): void
    {
        $filas = self::deRecolector(DB::connection('dynamic')->table('LABRCG'), $empleado)
            ->where('RCGDFEC', '>=', $fecha.' 00:00:00')->where('RCGDFEC', '<=', $fecha.' 23:59:59')
            ->where(fn ($q) => $q->whereNull('RCGCEST')->orWhere('RCGCEST', '<>', 'A'))
            ->orderByRaw('CASE WHEN RCGNORD IS NULL THEN 1 ELSE 0 END')->orderBy('RCGNORD')->orderBy('RCGDFEC')->orderBy('RCG1COD')
            ->get(['DEL3COD', 'RCG1SER', 'RCG1COD', 'RCGNORD']);
        $clave = fn ($f) => [(string) $f->DEL3COD, (string) ($f->RCG1SER ?? ''), (int) $f->RCG1COD];
        $resto = $filas->filter(fn ($f) => $clave($f) !== $movida)->values()->all();
        $esta = $filas->first(fn ($f) => $clave($f) === $movida);
        if ($esta === null) {
            return;
        }
        array_splice($resto, max(0, min($posicion, count($resto))), 0, [$esta]);
        foreach ($resto as $i => $f) {
            if ($f->RCGNORD === null || (int) $f->RCGNORD !== $i + 1) {
                [$del, $ser, $cod] = $clave($f);
                VeolabCollections::update($del, $ser, $cod, ['orden' => $i + 1], $ctx['actor']);
            }
        }
    }

    /** Delegación de una visita: la de su recogida o, si es suelta, la de su cliente. */
    private static function delegacionVisita(string $id): string
    {
        $clave = self::claveVisita($id);

        return $clave === null ? '' : (string) ($clave[0] === 'R' ? $clave[1] : $clave[3]);
    }

    /** Una visita con sus muestras, o null si no existe o no es del usuario. */
    public static function visita(array $ctx, string $id): ?array
    {
        $visita = self::visitaSinMedidas($ctx, $id);
        if ($visita !== null) {
            $visita['muestras'] = self::conCodigos(self::conMedidas($ctx, $visita['muestras'] ?? []));
            if (VeolabMuestreoAcreditado::conProcedimiento($ctx['delegacion'])) {
                // De quién es la visita: quien toma las muestras si no se dice otra cosa
                $clave = self::claveVisita($id);
                $r = $clave[0] === 'R' ? VeolabCollections::find($clave[1], $clave[2], $clave[3]) : (object) ['EMP2DEL' => $clave[1], 'EMP2COD' => $clave[2]];
                $visita['recolector'] = (int) ($r->EMP2COD ?? 0) > 0 ? self::id([(string) $r->EMP2DEL, (int) $r->EMP2COD]) : null;
            }
        }

        return $visita;
    }

    /**
     * La muestra de una etiqueta leída (código de barras o QR, con la dirección web o sin ella): la
     * de su fecha prevista (tipo 19), la de su operación (13) o una genérica ya ligada (27). Para
     * quien llega desde el QR sin tener la ruta en el dispositivo (/q/ de Veolab Web). Devuelve
     * {visita, muestra, estado} o null si la lectura no es de Veolab, no es de ninguna muestra o la
     * visita no es de las que puede ver.
     */
    public static function lectura(array $ctx, string $lectura): ?array
    {
        $p = VeolabLabels::parseReading($lectura);
        if ($p === null || ! preg_match('/^\d{1,10}$/', $p['codigo']) || (int) $p['codigo'] <= 0) {
            return null;
        }
        $db = DB::connection('dynamic');
        $fecha = null;
        $o = null;
        if ($p['tipo'] === 19) {
            if (! preg_match('/^\d{1,10}$/', $p['serie'])) {
                return null;
            }
            $fecha = [$p['delegacion'], (int) $p['serie'], (int) $p['codigo']];
        } else {
            if ($p['tipo'] === VeolabLabels::BARCODE_TYPE && ! VeolabEsquema::tieneTabla(VeolabLabels::TABLE)) {
                return null;
            }
            $op = VeolabLabels::operationFromReading($lectura);
            $o = $op === null ? null : $db->table('LABOPE')->where('DEL3COD', $op['delegacion'])->where('OPE1SER', $op['serie'])
                ->where('OPE1COD', $op['codigo'])->first();
            if ($o === null) {
                return null;
            }
            if ((int) ($o->FEP2COD ?? 0) > 0) {
                $fecha = [(string) $o->PLO2DEL, (int) $o->PLO2COD, (int) $o->FEP2COD];
            }
        }

        // La visita en la que está: su recogida o, suelta, la de su cliente ese día
        if ($fecha !== null) {
            $f = $db->table('LABFEP as f')->join('LABPLO as p', fn ($j) => $j->on('p.DEL3COD', '=', 'f.PLO3DEL')->on('p.PLO1COD', '=', 'f.PLO3COD'))
                ->where('f.PLO3DEL', $fecha[0])->where('f.PLO3COD', $fecha[1])->where('f.FEP1COD', $fecha[2])->whereNotNull('f.FEPTINI')
                ->first(['f.FEPTINI', 'f.EMP2DEL', 'f.EMP2COD', 'f.RCG2DEL', 'f.RCG2SER', 'f.RCG2COD',
                    'p.EMP2DEL as PLOEMPDEL', 'p.EMP2COD as PLOEMPCOD', 'p.CLI2DEL', 'p.CLI2COD']);
            if ($f === null) {
                return null;
            }
            $recolector = self::recolectorDeFecha($f);
            $visita = (int) ($f->RCG2COD ?? 0) > 0
                ? ['R', (string) $f->RCG2DEL, (string) $f->RCG2SER, (int) $f->RCG2COD]
                : ['C', $recolector[0], $recolector[1], (string) $f->CLI2DEL, (string) $f->CLI2COD, substr((string) $f->FEPTINI, 0, 10)];
        } else {
            $visita = (int) ($o->RCG2COD ?? 0) > 0
                ? ['R', (string) $o->RCG2DEL, (string) $o->RCG2SER, (int) $o->RCG2COD]
                : ['C', (string) $o->EMP2DEL, (int) $o->EMP2COD, (string) $o->CLI2DEL, (string) $o->CLI2COD, substr((string) $o->OPETREC, 0, 10)];
        }
        $id = self::id($visita);
        $datos = self::visita($ctx, $id);       // con sus permisos: lo suyo o, si organiza, lo de su delegación
        if ($datos === null) {
            return null;
        }
        $clave = mb_strtoupper(implode(VeolabLabels::SEPARATOR, [$p['tipo'], $p['delegacion'], $p['serie'], (int) $p['codigo']]));
        foreach ($datos['muestras'] ?? [] as $m) {
            foreach ($m['codigos'] ?? [] as $codigo) {
                if (mb_strtoupper((string) $codigo) === $clave) {
                    return ['visita' => $datos['id'], 'muestra' => $m['id'], 'estado' => $m['estado'] ?? null];
                }
            }
        }

        return null;
    }

    private static function visitaSinMedidas(array $ctx, string $id): ?array
    {
        $clave = self::claveVisita($id);
        if ($clave === null) {
            return null;
        }
        if ($clave[0] === 'R') {
            $recogida = VeolabCollections::find($clave[1], $clave[2], $clave[3]);
            if ($recogida === null || ! self::puedeVer($ctx, [(string) $recogida->EMP2DEL, (int) $recogida->EMP2COD])) {
                return null;
            }

            return self::visitaRecogida($recogida, true);
        }
        // Cliente de un día: [C, recolector del, recolector cod, cliente del, cliente cod, fecha]
        [, $empDel, $empCod, $cliDel, $cliCod, $fecha] = $clave;
        if (! self::puedeVer($ctx, [$empDel, $empCod])) {
            return null;
        }
        foreach (self::visitasSueltas([$empDel, $empCod], $fecha, true) as $v) {
            if ($v['cliente']['delegacion'] === $cliDel && $v['cliente']['codigo'] === $cliCod) {
                return $v;
            }
        }

        return null;
    }

    /**
     * «No se pudo tomar»: la fecha de planificación queda no realizada con su motivo (y, si las hay,
     * las observaciones del técnico) y la hora del intento. Solo muestras previstas sin operación.
     * Las observaciones del técnico van detrás de las que ya tenía la fecha (las del laboratorio),
     * tras NO_TOMADA_OBS, para que «Deshacer» pueda quitarlas sin tocar lo anterior.
     */
    public static function noTomada(array $ctx, string $id, string $motivo, ?string $observaciones, ?string $cuando = null): bool
    {
        $fecha = self::fechaDeMuestra($ctx, $id);
        if ($fecha === null) {
            return false;
        }
        // La hora del intento: la del dispositivo (pudo marcarlo sin conexión) o ahora
        $cuando = (new \DateTimeImmutable($cuando ?? now()->format('Y-m-d H:i:s')))->format('Y-m-d H:i:s');
        DB::connection('dynamic')->transaction(function () use ($ctx, $fecha, $motivo, $observaciones, $cuando) {
            VeolabPlanningDates::annul((string) $fecha->PLO3DEL, (int) $fecha->PLO3COD, (int) $fecha->FEP1COD, $motivo, $cuando, $ctx['actor']);
            if ($observaciones !== null && trim($observaciones) !== '') {
                VeolabPlanningDates::updateDetails((string) $fecha->PLO3DEL, (int) $fecha->PLO3COD, (int) $fecha->FEP1COD,
                    ['observaciones' => self::obsConNoTomada((string) ($fecha->FEPCOBS ?? ''), $observaciones)], $ctx['actor']);
            }
        });

        return true;
    }

    /** Marca de las observaciones que añade «No se pudo tomar» detrás de las de la fecha */
    private const NO_TOMADA_OBS = 'No tomada: ';

    /** Las observaciones de la fecha con las del técnico detrás («<previas> · No tomada: <texto>»), en 255 caracteres. */
    public static function obsConNoTomada(string $previas, string $observaciones): string
    {
        $previas = trim($previas);
        $nuevas = self::NO_TOMADA_OBS.trim($observaciones);
        if ($previas === '') {
            return mb_substr($nuevas, 0, 255);
        }
        // Sin sitio, se recorta lo del técnico; solo si no caben ni 40 caracteres suyos, lo anterior
        $minimo = min(mb_strlen($nuevas), mb_strlen(self::NO_TOMADA_OBS) + 40);
        if (mb_strlen($previas) + 3 + $minimo > 255) {
            $previas = rtrim(mb_substr($previas, 0, 255 - 3 - $minimo - 1)).'…';
        }

        return mb_substr($previas.' · '.$nuevas, 0, 255);
    }

    /** Las observaciones de la fecha sin lo que añadió «No se pudo tomar» (null si no queda nada). */
    public static function obsSinNoTomada(?string $obs): ?string
    {
        $obs = trim((string) $obs);
        if (str_starts_with($obs, self::NO_TOMADA_OBS)) {
            return null;
        }
        $marca = mb_strrpos($obs, ' · '.self::NO_TOMADA_OBS);
        if ($marca !== false) {
            $obs = trim(mb_substr($obs, 0, $marca));
        }

        return $obs === '' ? null : $obs;
    }

    /** Deshace «No se pudo tomar»: la muestra vuelve a estar pendiente, con las observaciones que tenía. */
    public static function deshacerNoTomada(array $ctx, string $id): bool
    {
        $fecha = self::fechaDeMuestra($ctx, $id, true);
        if ($fecha === null) {
            return false;
        }
        DB::connection('dynamic')->transaction(function () use ($ctx, $fecha) {
            VeolabPlanningDates::markGenerated((string) $fecha->PLO3DEL, (int) $fecha->PLO3COD, (int) $fecha->FEP1COD, false, $ctx['actor']);
            $previas = trim((string) ($fecha->FEPCOBS ?? ''));
            $sin = self::obsSinNoTomada($previas);
            if ($previas !== '' && $sin !== $previas) {
                VeolabPlanningDates::updateDetails((string) $fecha->PLO3DEL, (int) $fecha->PLO3COD, (int) $fecha->FEP1COD,
                    ['observaciones' => $sin], $ctx['actor']);
            }
        });

        return true;
    }

    /**
     * Datos de la visita en su recogida: llegada, salida (fecha y hora), quién firma por el cliente
     * y la posición al llegar. Solo las visitas que son recogidas.
     */
    public static function actualizarVisita(array $ctx, string $id, array $datos): bool
    {
        $clave = self::claveVisita($id);
        if ($clave === null || $clave[0] !== 'R' || ! $ctx['escribe']) {
            return false;
        }
        $recogida = VeolabCollections::find($clave[1], $clave[2], $clave[3]);
        if ($recogida === null || ! self::puedeVer($ctx, [(string) $recogida->EMP2DEL, (int) $recogida->EMP2COD])) {
            return false;
        }
        $campos = array_intersect_key($datos, array_flip($ctx['geoposicion']
            ? ['llegada', 'salida', 'firma', 'firmada', 'latitud', 'longitud'] : ['llegada', 'salida', 'firma', 'firmada']));
        if (isset($campos['firma'])) {
            $campos['firma'] = mb_substr(trim((string) $campos['firma']), 0, 100);
        }
        foreach (['latitud', 'longitud'] as $c) {
            if (isset($campos[$c])) {
                $campos[$c] = mb_substr((string) $campos[$c], 0, 20);
            }
        }
        $firma = array_intersect_key($datos, ['firma' => 1, 'firmada' => 1, 'firma_imagen' => 1]) !== [];
        // Un reintento de la misma firma (el envío llegó y se perdió la respuesta) no es un cambio
        $yaEsta = $firma && isset($campos['firma']) && trim((string) $recogida->RCGCFIR) === $campos['firma']
            && (isset($campos['firmada'])
                ? self::fecha($recogida->RCGTFIR ?? null) === self::fecha((new \DateTimeImmutable((string) $campos['firmada']))->format('Y-m-d H:i:s'))
                : ! array_key_exists('firma_imagen', $datos));
        if ($firma && ! $yaEsta && VeolabMuestreoAcreditado::bloqueaFirmada() && VeolabMuestreoAcreditado::firmada($recogida)) {
            throw new BusinessRuleException('La visita ya está firmada. Para volver a firmarla, reábrela indicando el motivo.');
        }
        DB::connection('dynamic')->transaction(fn () => VeolabCollections::update($clave[1], $clave[2], $clave[3], $campos, $ctx['actor']));

        // La firma dibujada: PNG en base64 (también como data URL); vacía, la borra
        if (array_key_exists('firma_imagen', $datos) && VeolabCollections::signatureAvailable()) {
            $png = self::png((string) ($datos['firma_imagen'] ?? ''));
            // Con `firmada` en la petición se respeta esa hora; si no, la de ahora
            VeolabCollections::setSignature($clave[1], $clave[2], $clave[3], $png, $ctx['actor'], isset($campos['firmada']));
        }
        if ($firma && ! $yaEsta && VeolabMuestreoAcreditado::activo($ctx['delegacion'])) {
            VeolabMuestreoAcreditado::registrar($ctx, VeolabMuestreoAcreditado::FIRMA, null, [$clave[1], $clave[2], $clave[3]], [
                'registrada' => $campos['firmada'] ?? null, 'ahora' => ['firma' => $campos['firma'] ?? '', 'dibujada' => ! empty($datos['firma_imagen'])],
            ]);
        }

        return true;
    }

    /**
     * Reabre una visita firmada, con motivo, para corregir sus tomas o volver a firmarla: se quita la
     * firma (la anterior queda en el acta ya guardada y en el registro). Solo si el laboratorio bloquea
     * las visitas firmadas. Null si no existe o no la ve.
     *
     * @throws BusinessRuleException
     */
    public static function reabrirVisita(array $ctx, string $id, string $motivo): ?bool
    {
        $clave = self::claveVisita($id);
        if ($clave === null || $clave[0] !== 'R' || ! $ctx['escribe']) {
            return null;
        }
        $recogida = VeolabCollections::find($clave[1], $clave[2], $clave[3]);
        if ($recogida === null || ! self::puedeVer($ctx, [(string) $recogida->EMP2DEL, (int) $recogida->EMP2COD])) {
            return null;
        }
        if (! VeolabMuestreoAcreditado::bloqueaFirmada() || ! VeolabMuestreoAcreditado::firmada($recogida)) {
            throw new BusinessRuleException('La visita no está firmada: no hace falta reabrirla');
        }
        DB::connection('dynamic')->transaction(function () use ($ctx, $clave, $recogida, $motivo) {
            VeolabCollections::update($clave[1], $clave[2], $clave[3], ['firma' => null, 'firmada' => null], $ctx['actor']);
            if (VeolabCollections::signatureAvailable()) {
                VeolabCollections::setSignature($clave[1], $clave[2], $clave[3], null, $ctx['actor']);
            }
            VeolabMuestreoAcreditado::registrar($ctx, VeolabMuestreoAcreditado::REAPERTURA, null, [$clave[1], $clave[2], $clave[3]], [
                'motivo' => $motivo,
                'antes' => ['firma' => trim((string) $recogida->RCGCFIR), 'firmada' => self::fecha($recogida->RCGTFIR ?? null)],
            ]);
        });

        return true;
    }

    /** PNG de una firma enviada en base64 (con o sin «data:image/png;base64,»); null si viene vacía. */
    private static function png(string $base64): ?string
    {
        $base64 = trim(preg_replace('/^data:image\/png;base64,/', '', trim($base64)) ?? '');
        if ($base64 === '') {
            return null;
        }
        $png = base64_decode($base64, true);
        if ($png === false || ! str_starts_with($png, "\x89PNG")) {
            throw new BusinessRuleException('La firma tiene que ser una imagen PNG');
        }

        return $png;
    }

    /** Firma del cliente de una visita que es una recogida (PNG), si la tiene y se puede ver. */
    public static function firmaVisita(array $ctx, string $id): ?string
    {
        $clave = self::claveVisita($id);
        if ($clave === null || $clave[0] !== 'R') {
            return null;
        }
        $recogida = VeolabCollections::find($clave[1], $clave[2], $clave[3]);
        if ($recogida === null || ! self::puedeVer($ctx, [(string) $recogida->EMP2DEL, (int) $recogida->EMP2COD])) {
            return null;
        }

        return VeolabCollections::signature($clave[1], $clave[2], $clave[3]);
    }

    /**
     * Actas de la visita ya guardadas en los documentos de la recogida (PDF «Acta …», sin accesos
     * directos), de la más reciente a la más antigua.
     */
    private static function actasRecogida(string $del, string $ser, int $cod): array
    {
        if (! VeolabEsquema::tieneTabla('DOCFAT')) {
            return [];
        }
        $consulta = DB::connection('dynamic')->table('DOCFAT')->where('DEL3COD', $del)->where('RCG2SER', $ser)->where('RCG2COD', $cod)
            ->where('FATCTIP', 'pdf')->where('FATCNOM', 'like', 'Acta %');
        VeolabDocuments::whereNotShortcut($consulta);

        return $consulta->orderByDesc('FATCNOM')->limit(20)->get(['DEL3COD', 'FAT1COD', 'FATCNOM'])
            ->map(fn ($d) => ['id' => self::id([(string) $d->DEL3COD, (int) $d->FAT1COD]), 'nombre' => trim((string) $d->FATCNOM)])
            ->all();
    }

    /** Fotos guardadas en los documentos de una operación o de una recogida («Foto …», JPEG). */
    private static function fotosGuardadas(string $del, array $filtro): array
    {
        if (! VeolabEsquema::tieneTabla('DOCFAT')) {
            return [];
        }
        $consulta = DB::connection('dynamic')->table('DOCFAT')->where('DEL3COD', $del)->where($filtro)
            ->where('FATCTIP', 'jpg')->where('FATCNOM', 'like', 'Foto %');
        VeolabDocuments::whereNotShortcut($consulta);

        return $consulta->orderBy('FATCNOM')->limit(50)->get(['DEL3COD', 'FAT1COD', 'FATCNOM'])
            ->map(fn ($d) => ['id' => self::id([(string) $d->DEL3COD, (int) $d->FAT1COD]), 'nombre' => trim((string) $d->FATCNOM)])
            ->all();
    }

    /**
     * Una foto guardada (su fila de DOCFAT), si es una foto de una operación o de una recogida que
     * el usuario ve en el muestreo.
     */
    public static function fotoGuardada(array $ctx, string $id): ?object
    {
        $clave = VeolabWebInformes::claveDe($id, 2);
        if ($clave === null || ! is_int($clave[1]) || ! VeolabEsquema::tieneTabla('DOCFAT')) {
            return null;
        }
        $db = DB::connection('dynamic');
        $doc = $db->table('DOCFAT')->where('DEL3COD', (string) $clave[0])->where('FAT1COD', $clave[1])->first();
        if ($doc === null || VeolabDocuments::isShortcut($doc) || strtolower((string) $doc->FATCTIP) !== 'jpg'
            || ! str_starts_with((string) $doc->FATCNOM, 'Foto ')) {
            return null;
        }
        if ((int) ($doc->OPE2COD ?? 0) > 0) {
            $op = $db->table('LABOPE')->where('DEL3COD', (string) $doc->DEL3COD)->where('OPE1SER', (string) $doc->OPE2SER)
                ->where('OPE1COD', (int) $doc->OPE2COD)->first(['EMP2DEL', 'EMP2COD']);
            $recolector = $op === null ? null : [(string) $op->EMP2DEL, (int) $op->EMP2COD];
        } elseif ((int) ($doc->RCG2COD ?? 0) > 0) {
            $recogida = VeolabCollections::find((string) $doc->DEL3COD, (string) $doc->RCG2SER, (int) $doc->RCG2COD);
            $recolector = $recogida === null ? null : [(string) $recogida->EMP2DEL, (int) $recogida->EMP2COD];
        } else {
            $recolector = null;
        }

        return $recolector !== null && self::puedeVer($ctx, $recolector) ? $doc : null;
    }

    /**
     * Lo que se hizo al tomar una muestra, para verlo después: cuándo, la operación, los campos de
     * la toma con valor, lo medido en campo, las etiquetas ligadas y las fotos. Null si no está
     * tomada o el usuario no la ve.
     */
    public static function tomaDeMuestra(array $ctx, string $id, int $idioma): ?array
    {
        $clave = self::claveMuestra($id);
        $op = $clave === null ? null : self::operacionDeMuestra($clave);
        if ($op === null) {
            return null;
        }
        $db = DB::connection('dynamic');
        $columnas = array_values(array_filter(array_merge(array_keys(self::CAMPOS_FIJOS), ['OPECREC', 'OPECINF']),
            fn ($c) => VeolabEsquema::tieneColumna('LABOPE', $c)));
        $fila = $db->table('LABOPE')->where('DEL3COD', $op[0])->where('OPE1SER', $op[1])->where('OPE1COD', $op[2])
            ->first(array_merge(['DEL3COD', 'OPE1SER', 'OPE1COD', 'OPENEST', 'OPETREC', 'OPEBANU', 'EMP2DEL', 'EMP2COD'], $columnas));
        if ($fila === null || $fila->OPEBANU === 'T' || ((int) $fila->OPENEST < 1 && $fila->OPETREC === null)
            || ! self::puedeVer($ctx, [(string) $fila->EMP2DEL, (int) $fila->EMP2COD])) {
            return null;
        }

        // Los campos de la toma con valor, en el orden en que se piden (fijos y autodefinibles); para
        // corregirlos, todos los valores como los pide el formulario (fechas AAAA-MM-DD)
        $valores = [];
        $autodefinibles = [];
        foreach (VeolabEsquema::tieneTabla('LABOYA') ? VeolabCustomFields::stored('LABOPE', $op, $op[0]) : [] as $valor) {
            $autodefinibles[mb_strtolower(trim((string) $valor['def']->AUTCNOM))] = $valor['value'];
        }
        $campos = [];
        foreach (self::campos($ctx, $idioma, false) as $c) {
            $valor = str_starts_with($c['id'], 'F:')
                ? (string) ($fila->{substr($c['id'], 2)} ?? '')
                : (string) ($autodefinibles[mb_strtolower(substr($c['id'], 2))] ?? '');
            if ($c['id'] === 'F:OPENENV' && is_numeric($valor)) {
                $valor = (string) (float) $valor;   // la columna guarda cinco decimales
            }
            if (trim($valor) !== '') {
                $campos[] = ['nombre' => $c['nombre'], 'valor' => trim($valor)];
                $valores[$c['id']] = $c['tipo'] === 'fecha' ? self::fechaFormulario(trim($valor)) : trim($valor);
            }
        }
        $corregible = $ctx['escribe'] && (int) $fila->OPENEST === 0 && $fila->OPETREC !== null;

        $etiquetas = [];
        if (VeolabEsquema::tieneTabla(VeolabLabels::TABLE)) {
            foreach ($db->table(VeolabLabels::TABLE)->where('OPE2DEL', $op[0])->where('OPE2SER', $op[1])->where('OPE2COD', $op[2])
                ->where(fn ($w) => $w->whereNull('ETIBANU')->orWhere('ETIBANU', '<>', 'T'))->orderBy('ETI1COD')
                ->get(['ETI1SER', 'ETI1COD']) as $e) {
                $etiquetas[] = trim((string) $e->ETI1SER) !== '' ? trim((string) $e->ETI1SER).'-'.(int) $e->ETI1COD : (string) (int) $e->ETI1COD;
            }
        }

        return [
            'operacion' => VeolabCodes::format('LABOPE', (string) $op[2], $op[0], $op[1], (string) ($fila->OPECINF ?? '')),
            // Quien la tomó: el empleado o, sin él, el recolector externo
            'recolector' => (int) $fila->EMP2COD > 0 ? self::empleado([(string) $fila->EMP2DEL, (int) $fila->EMP2COD])['nombre']
                : (trim((string) ($fila->OPECREC ?? '')) ?: null),
            'campos' => $campos,
            'etiquetas' => $etiquetas,
            'fotos' => self::fotosGuardadas($op[0], ['OPE2SER' => $op[1], 'OPE2COD' => $op[2]]),
            // Se corrige mientras la muestra no se ha recibido en el laboratorio (registrada)
            'corregible' => $corregible,
            'valores' => $corregible ? (object) $valores : (object) [],
            'medidas' => $corregible ? self::medidasParaCorregir($op) : [],
            // Sus servicios, para pedir también los campos ligados a ellos que aún están vacíos
            'claves_servicios' => $corregible ? array_map(fn ($s) => self::id($s), self::tecnicasOperacion($op)[1]) : [],
            'tomador' => (int) $fila->EMP2COD > 0 ? self::id([(string) $fila->EMP2DEL, (int) $fila->EMP2COD]) : null,
            // Firmada por el cliente, si el laboratorio bloquea las visitas firmadas: hay que reabrirla
            'firmada' => VeolabMuestreoAcreditado::bloqueaFirmada() && ($r = VeolabMuestreoAcreditado::recogidaDe($op)) !== null
                && VeolabMuestreoAcreditado::firmada($r),
            'historial' => VeolabMuestreoAcreditado::historial($op),
        ] + self::datosDeLaToma($op, VeolabEsquema::tieneColumna('LABTEC', 'TECBCAM'));
    }

    /** «11/12/2026» o «2026-12-11 00:00:00» → «2026-12-11»; otro texto, tal cual. */
    private static function fechaFormulario(string $valor): string
    {
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $valor, $m)) {
            return "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $valor) ? substr($valor, 0, 10) : $valor;
    }

    /** Los parámetros in situ de la operación con lo medido, como los pide el formulario. */
    private static function medidasParaCorregir(array $op): array
    {
        if (! VeolabEsquema::tieneColumna('LABTEC', 'TECBCAM')) {
            return [];
        }
        $db = DB::connection('dynamic');
        [$tecnicas] = self::tecnicasOperacion($op);
        $medidas = self::medidas(array_filter($tecnicas, fn ($t) => $t->TECBCAM === 'T'));
        $equipos = VeolabMuestreoAcreditado::conEquipos() ? VeolabMuestreoAcreditado::equiposDeOperacion($op) : [];
        foreach ($medidas as &$m) {
            if (isset($equipos[$m['id']])) {
                $m['equipo'] = $equipos[$m['id']]['id'];
            }
            [$del, $cod] = VeolabWebInformes::claveDe($m['id'], 2) ?? ['', ''];
            $col = self::columnaMedida((string) $del, (string) $cod);
            $valor = $col === null ? '' : trim((string) $db->table('LABCOR')->where('OPE3DEL', $op[0])->where('OPE3SER', $op[1])
                ->where('OPE3COD', $op[2])->where('TEC3DEL', $del)->where('TEC3COD', $cod)->where('COR1COD', $col->COT1COD)->value('CORCVAL'));
            $m['valor'] = match ($m['tipo']) {
                'fecha' => self::fechaFormulario($valor),
                'casilla' => $valor === 'T' ? 'T' : '',
                default => $valor,
            };
        }

        return $medidas;
    }

    /**
     * Corrige lo anotado al tomar una muestra (fecha y hora, campos de la toma y medidas en campo)
     * mientras no se ha recibido en el laboratorio: la operación sigue registrada. Con las reglas de
     * la API de operaciones y su auditoría, a nombre del usuario de la web. Null si no está tomada o
     * no la ve; false si ya no se puede corregir.
     *
     * @throws BusinessRuleException
     */
    public static function corregirToma(array $ctx, string $id, array $datos, int $idioma): ?bool
    {
        $clave = self::claveMuestra($id);
        $op = $clave === null ? null : self::operacionDeMuestra($clave);
        if ($op === null) {
            return null;
        }
        $fila = DB::connection('dynamic')->table('LABOPE')->where('DEL3COD', $op[0])->where('OPE1SER', $op[1])->where('OPE1COD', $op[2])
            ->first(['DEL3COD', 'OPE1SER', 'OPE1COD', 'OPENEST', 'OPETREC', 'OPEBANU', 'EMP2DEL', 'EMP2COD']);
        if ($fila === null || $fila->OPEBANU === 'T' || ! self::puedeVer($ctx, [(string) $fila->EMP2DEL, (int) $fila->EMP2COD])) {
            return null;
        }
        if (! $ctx['escribe'] || (int) $fila->OPENEST !== 0 || $fila->OPETREC === null) {
            return false;
        }
        if (VeolabMuestreoAcreditado::pideMotivo() && trim((string) ($datos['motivo'] ?? '')) === '') {
            throw new BusinessRuleException('Indica el motivo de la corrección');
        }
        if (VeolabMuestreoAcreditado::bloqueaFirmada() && ($recogida = VeolabMuestreoAcreditado::recogidaDe($op)) !== null
            && VeolabMuestreoAcreditado::firmada($recogida)) {
            throw new BusinessRuleException('La visita ya está firmada. Para corregir la toma, reábrela indicando el motivo.');
        }
        // Todo o nada: ni un cambio sin su línea en el registro ni un equipo cambiado en una medida rechazada
        DB::connection('dynamic')->transaction(fn () => self::aplicarCorreccion($ctx, $id, $op, $fila, $datos, $idioma));

        return true;
    }

    private static function aplicarCorreccion(array $ctx, string $id, array $op, object $fila, array $datos, int $idioma): void
    {
        $registra = VeolabMuestreoAcreditado::activo($ctx['delegacion']);
        $antes = $registra ? self::resumenToma($ctx, $id, $idioma) : [];
        // Solo la fecha y hora y los campos de la toma: ni posición, ni estado; quién la tomó, si se cambia
        $completa = self::datosOperacion($ctx, ['uuid' => ''] + $datos, $idioma, [(string) $fila->EMP2DEL, (int) $fila->EMP2COD]);
        $tomador = self::tomador($ctx, $datos);
        $operacion = array_intersect_key($completa, array_flip(array_merge(['fecha_recogida', 'autodefinibles'], array_values(self::CAMPOS_FIJOS),
            $tomador === null ? [] : ['empleado_recolector_delegacion', 'empleado_recolector_codigo'])));
        self::conOperaciones($ctx, fn ($c) => $c->update(self::peticion('PUT',
            ['delegacion' => $op[0], 'serie' => $op[1], 'codigo' => $op[2]], $operacion)), $op);
        self::$avisos = [];
        try {
            if (array_key_exists('medidas', $datos) || ! empty($datos['equipos'])) {
                $fila->OPETREC = $operacion['fecha_recogida'];
                [$fila->EMP2DEL, $fila->EMP2COD] = $tomador ?? [$fila->EMP2DEL, $fila->EMP2COD];
                self::guardarMedidas($ctx, '', $datos, false, $fila);
            }
        } finally {
            // También si las medidas se rechazan: lo demás ya está cambiado
            self::$avisos = VeolabMuestreoAcreditado::anotarProcedimiento($ctx['delegacion'], $fila,
                array_key_exists('procedimiento', $datos) ? (string) $datos['procedimiento'] : null, []);
            if ($registra) {
                $ahora = self::resumenToma($ctx, $id, $idioma);
                $cambian = array_filter(array_unique(array_merge(array_keys($antes), array_keys($ahora))),
                    fn ($k) => ($antes[$k] ?? null) !== ($ahora[$k] ?? null));
                if ($cambian !== []) {
                    VeolabMuestreoAcreditado::registrar($ctx, VeolabMuestreoAcreditado::CORRECCION, $op, null, [
                        'registrada' => $datos['registrada'] ?? null, 'motivo' => $datos['motivo'] ?? null,
                        'antes' => array_intersect_key($antes, array_flip($cambian)), 'ahora' => array_intersect_key($ahora, array_flip($cambian)),
                    ]);
                }
            }
        }
    }

    /**
     * Lo anotado en una toma, para guardar qué cambia al corregirla: nombre => valor. Lo que no es un
     * campo del laboratorio va con @ y la web le pone su nombre.
     */
    private static function resumenToma(array $ctx, string $id, int $idioma): array
    {
        $toma = self::tomaDeMuestra($ctx, $id, $idioma);
        if ($toma === null) {
            return [];
        }
        $p = $toma['procedimiento'] ?? null;
        $resumen = array_filter([
            '@tomada' => $toma['tomada'], '@tomador' => $toma['recolector'],
            '@procedimiento' => $p === null ? null : implode(' · ', array_filter([$p['nombre'], $p['metodo']])),
            '@acreditada' => $p === null ? null : ($p['acreditado'] ? 'T' : 'F'),
        ], fn ($v) => $v !== null);
        foreach ($toma['campos'] as $c) {
            $resumen[$c['nombre']] = $c['valor'];
        }
        $nombres = array_column(self::campos($ctx, $idioma, false), 'nombre');
        foreach ($toma['medido'] as $m) {
            // Un campo de la toma puede llamarse igual que la medida («Temperatura»): van los dos. Se mira si el
            // campo existe, no si tiene valor, para que el nombre sea el mismo antes y después de corregir
            $clave = in_array($m['nombre'], $nombres, true) ? $m['nombre'].' (medida en campo)' : $m['nombre'];
            $resumen[$clave] = trim($m['valor'].' '.$m['unidad']).(isset($m['equipo']) ? ' · '.$m['equipo'] : '');
        }

        return $resumen;
    }

    /** Quién tomó la muestra (`tomador`), si lo indica quien organiza y es un empleado que puede ver; si no, null. */
    private static function tomador(array $ctx, array $datos): ?array
    {
        $clave = $ctx['organiza'] && ! empty($datos['tomador']) ? self::decodificar((string) $datos['tomador']) : null;

        return is_array($clave) && count($clave) === 2 && is_string($clave[0]) && is_int($clave[1]) && self::deSuDelegacion($ctx, $clave[0])
            && DB::connection('dynamic')->table('GRHEMP')->where('DEL3COD', $clave[0])->where('EMP1COD', $clave[1])->exists() ? $clave : null;
    }

    /** Un acta guardada de la visita (su fila de DOCFAT), si el usuario ve la visita. */
    public static function actaVisita(array $ctx, string $visita, string $acta): ?object
    {
        $clave = self::claveVisita($visita);
        if ($clave === null || $clave[0] !== 'R') {
            return null;
        }
        $recogida = VeolabCollections::find($clave[1], $clave[2], $clave[3]);
        if ($recogida === null || ! self::puedeVer($ctx, [(string) $recogida->EMP2DEL, (int) $recogida->EMP2COD])) {
            return null;
        }
        $ids = array_column(self::actasRecogida($clave[1], $clave[2], $clave[3]), 'id');
        $doc = VeolabWebInformes::claveDe($acta, 2);
        if (! in_array($acta, $ids, true) || $doc === null) {
            return null;
        }

        return DB::connection('dynamic')->table('DOCFAT')->where('DEL3COD', (string) $doc[0])->where('FAT1COD', (int) $doc[1])->first();
    }

    /**
     * Foto hecha en campo, como documento de Veolab: la de una toma va a los documentos de su
     * operación (la de esa muestra) y la de una visita, a los de su recogida. Se crea con las reglas
     * de POST /documentos (carpeta raíz de la tabla, compresión, auditoría). Un reintento no la
     * duplica: el nombre lleva la hora de la foto con segundos. Devuelve el nombre del documento o
     * null si la toma o la visita no existen (o no se pueden ver).
     */
    public static function guardarFoto(array $ctx, array $datos): ?string
    {
        if (! $ctx['escribe']) {
            return null;
        }
        $db = DB::connection('dynamic');
        if (! empty($datos['toma']) || ! empty($datos['muestra'])) {
            // La toma por el uuid con el que se envió o, si ya se hizo antes, por la muestra
            $op = null;
            if (! empty($datos['toma'])) {
                $op = $db->table('LABOPE')->where('OPECUUI', (string) $datos['toma'])->first(['DEL3COD', 'OPE1SER', 'OPE1COD', 'EMP2DEL', 'EMP2COD']);
            } elseif (($clave = self::claveMuestra((string) $datos['muestra'])) !== null && ($o = self::operacionDeMuestra($clave)) !== null) {
                $op = $db->table('LABOPE')->where('DEL3COD', $o[0])->where('OPE1SER', $o[1])->where('OPE1COD', $o[2])
                    ->first(['DEL3COD', 'OPE1SER', 'OPE1COD', 'EMP2DEL', 'EMP2COD']);
            }
            if ($op === null || ! self::puedeVer($ctx, [(string) $op->EMP2DEL, (int) $op->EMP2COD])) {
                return null;
            }
            $vinculo = ['delegacion' => (string) $op->DEL3COD, 'operacion_serie' => (string) $op->OPE1SER, 'operacion_codigo' => (int) $op->OPE1COD];
            $filtro = ['OPE2SER' => (string) $op->OPE1SER, 'OPE2COD' => (int) $op->OPE1COD];
        } else {
            $clave = self::claveVisita((string) ($datos['visita'] ?? ''));
            if ($clave === null || $clave[0] !== 'R') {
                return null;
            }
            $recogida = VeolabCollections::find($clave[1], $clave[2], $clave[3]);
            if ($recogida === null || ! self::puedeVer($ctx, [(string) $recogida->EMP2DEL, (int) $recogida->EMP2COD])) {
                return null;
            }
            $vinculo = ['delegacion' => $clave[1], 'recogida_serie' => $clave[2], 'recogida_codigo' => $clave[3]];
            $filtro = ['RCG2SER' => $clave[2], 'RCG2COD' => $clave[3]];
        }

        // Una foto (JPEG) o el acta de la visita (PDF, solo de una recogida)
        $acta = ($datos['tipo'] ?? 'foto') === 'acta';
        if ($acta && empty($datos['visita'])) {
            return null;
        }
        [$extension, $mime, $cabecera, $prefijo] = $acta
            ? ['pdf', 'application/pdf', '%PDF-', 'Acta']
            : ['jpg', 'image/jpeg', "\xFF\xD8\xFF", 'Foto'];
        $binario = base64_decode(preg_replace('/^data:[a-z\/]+;base64,/', '', trim((string) $datos['contenido'])) ?? '', true);
        if ($binario === false || ! str_starts_with($binario, $cabecera)) {
            throw new BusinessRuleException($acta ? 'El acta tiene que ser un PDF' : 'La foto tiene que ser una imagen JPEG');
        }
        $nombre = $prefijo.' '.(new \DateTimeImmutable((string) $datos['tomada']))->format('Y-m-d H.i.s');
        $porDefecto = $acta ? 'Acta de la visita' : 'Foto de la toma en campo';

        return self::conUuid('foto.'.$datos['uuid'], function () use ($db, $ctx, $vinculo, $filtro, $nombre, $binario, $datos, $extension, $mime, $porDefecto) {
            $hecha = $db->table('DOCFAT')->where('DEL3COD', $vinculo['delegacion'])->where($filtro)
                ->where('FATCNOM', $nombre)->where('FATCTIP', $extension)->exists();
            if ($hecha) {
                return $nombre;
            }
            $temporal = tempnam(sys_get_temp_dir(), 'foto');
            file_put_contents($temporal, $binario);
            VeolabAudit::actingAs($ctx['actor']);
            try {
                $fichero = new UploadedFile($temporal, $nombre.'.'.$extension, $mime, null, true);
                $peticion = Request::create('/api/documentos', 'POST', $vinculo + array_filter([
                    'nombre' => $nombre,
                    'extension' => $extension,
                    'descripcion' => mb_substr(trim((string) ($datos['descripcion'] ?? '')), 0, 255) ?: $porDefecto,
                ]), [], ['fichero' => $fichero]);
                $respuesta = app(DocumentoController::class)->store($peticion);
            } finally {
                VeolabAudit::actingAs(null);
                @unlink($temporal);
            }
            if ($respuesta->getStatusCode() >= 300) {
                throw new BusinessRuleException($nombre.': '.(json_decode((string) $respuesta->getContent(), true)['message'] ?? 'no se ha podido guardar'));
            }
            if ($extension === 'pdf' && VeolabMuestreoAcreditado::activo($ctx['delegacion'])) {
                VeolabMuestreoAcreditado::registrar($ctx, VeolabMuestreoAcreditado::ACTA, null,
                    [$vinculo['delegacion'], $vinculo['recogida_serie'], $vinculo['recogida_codigo']],
                    ['uuid' => $datos['uuid'], 'registrada' => $datos['tomada'], 'ahora' => ['documento' => $nombre], 'huella' => hash('sha256', $binario)]);
            }

            return $nombre;
        });
    }

    /**
     * Campos de la toma: los de la pestaña Recolección (campos fijos, como los configura el
     * laboratorio en «Campos») y los autodefinibles de operación, en su orden. Obligatorio = lo
     * exige Veolab para recibir la muestra (LABCON.CONCCAO): se avisa, no se impide.
     */
    public static function campos(array $ctx, int $idioma, bool $soloDeCampo = true): array
    {
        $db = DB::connection('dynamic');
        $delegaciones = array_unique(['', $ctx['delegacion']]);
        $conMarca = VeolabEsquema::tieneColumna('LABAUT', 'AUTBCAM');
        $filas = $db->table('LABAUT')->where('AUTCTIP', 'O')->whereIn('DEL3COD', $delegaciones)
            ->where(fn ($w) => $w->whereNull('AUTBCAT')->orWhere('AUTBCAT', '<>', 'T'))
            ->orderBy('DEL3COD')->orderBy('AUTNORD')->orderBy('AUT1COD')
            ->get(array_merge(['DEL3COD', 'AUT1COD', 'AUTCNOM', 'AUTCTDD', 'AUTCFOR', 'AUTBBAJ', 'AUTCPRE', 'AUTNORD'], $conMarca ? ['AUTBCAM'] : []));
        // «Se toma en campo» (LABAUT.AUTBCAM, en los autodefinibles y en la configuración de los campos
        // fijos): con alguno marcado, la toma pide solo los marcados; sin ninguno, todos los activos
        $deCampo = fn (?object $f) => $f !== null && ($f->AUTBCAM ?? null) === 'T';
        // Campos fijos sin fila de configuración (ni de la delegación ni común): las medidas in situ
        // cuentan como marcadas, como las muestra «Campos» (AUT_CampoFijoEnCampoInicial)
        $fijoDeCampo = fn (string $columna, ?object $f) => $f === null
            ? in_array($columna, ['OPECCLO', 'OPECPHS', 'OPECCDT'], true) : $deCampo($f);
        $ligados = [];
        if (VeolabEsquema::tieneTabla('LABAYS')) {
            foreach ($db->table('LABAYS')->whereIn('AUT3DEL', $delegaciones)->get(['AUT3DEL', 'AUT3COD', 'SER3DEL', 'SER3COD']) as $l) {
                $ligados[$l->AUT3DEL."\x1B".(int) $l->AUT3COD][] = self::id([(string) $l->SER3DEL, (string) $l->SER3COD]);
            }
        }
        $obligatorios = array_flip(array_filter(array_map('trim', explode(';',
            (string) $db->table('LABCON')->where('CON1COD', 1)->value('CONCCAO')))));

        // Campos fijos: la fila de la delegación manda sobre la común; sin fila, como Veolab (los
        // nuevos de la 3.0 ocultos mientras no se configuren)
        $config = [];
        foreach ($filas as $f) {
            if ($f->AUTCTDD === 'X') {
                $config[strtoupper(trim((string) $f->AUTCFOR))] = $f;
            }
        }
        // Autodefinibles en vigor (los de la delegación prevalecen por nombre), salvo ficheros
        $porNombre = [];
        foreach ($filas as $f) {
            if ($f->AUTCTDD === 'X' || $f->AUTCTDD === 'F') {
                continue;
            }
            $porNombre[mb_strtolower(trim((string) $f->AUTCNOM))] = $f;
        }
        $porNombre = array_filter($porNombre, fn ($f) => $f->AUTBBAJ !== 'T');
        // Solo se filtra si la marca está en algún campo que de verdad se vería: contando también las filas
        // tapadas por la de la delegación, de baja o de campos que ya no existen, la toma quedaba sin campos
        $filtrar = false;
        if ($soloDeCampo && $conMarca) {
            foreach (array_keys(self::CAMPOS_FIJOS) as $columna) {
                $f = $config[$columna] ?? null;
                $visible = $f ? $f->AUTBBAJ !== 'T' : ! in_array($columna, VeolabCustomFields::RECOLLECTION_FIELDS, true);
                $filtrar = $filtrar || ($fijoDeCampo($columna, $f) && $visible);
            }
            foreach ($porNombre as $f) {
                $filtrar = $filtrar || $deCampo($f);
            }
        }
        $nombres = VeolabLanguage::texts(array_map(fn ($c) => 'CAM_LABOPE'.$c, array_keys(self::CAMPOS_FIJOS)), $idioma);
        $campos = [];
        $posicion = 0;
        foreach (self::CAMPOS_FIJOS as $columna => $parametro) {
            $posicion++;
            $f = $config[$columna] ?? null;
            $oculto = $f ? $f->AUTBBAJ === 'T' : in_array($columna, VeolabCustomFields::RECOLLECTION_FIELDS, true);
            if ($oculto || ($filtrar && ! $fijoDeCampo($columna, $f))) {
                continue;
            }
            $predeterminado = trim((string) ($f->AUTCPRE ?? ''));
            $campos[] = [
                'id' => 'F:'.$columna,
                'nombre' => $nombres['CAM_LABOPE'.$columna] ?? $columna,
                'tipo' => match (substr($columna, 3, 1)) {
                    'D' => 'fecha', 'N' => 'numero', default => 'texto'
                },
                'opciones' => self::sugerencias($columna),
                'libre' => true,
                'medida' => in_array($columna, self::MEDIDAS_FIJAS, true),
                'servicios' => [],
                'obligatorio' => isset($obligatorios[$columna]),
                'predeterminado' => str_starts_with($predeterminado, '=') ? '' : $predeterminado,
                '_orden' => [$f && $f->AUTNORD !== null ? (int) $f->AUTNORD : 100000 + $posicion, 0],
            ];
        }
        foreach ($porNombre as $f) {
            if ($filtrar && ! $deCampo($f)) {
                continue;
            }
            $predeterminado = trim((string) ($f->AUTCPRE ?? ''));
            $opciones = [];
            if ($f->AUTCTDD === 'S') {
                $lista = (string) $f->AUTCFOR;
                $opciones = array_values(array_filter(array_map('trim', explode(str_contains($lista, ';') ? ';' : ',', $lista)), fn ($v) => $v !== ''));
            }
            $campos[] = [
                'id' => 'A:'.trim((string) $f->AUTCNOM),
                'nombre' => trim((string) $f->AUTCNOM),
                'tipo' => match ((string) $f->AUTCTDD) {
                    'N' => 'numero', 'D', 'V' => 'fecha', 'S' => 'lista', 'E' => 'extenso', default => 'texto'
                },
                'opciones' => $opciones,
                'libre' => true, // el seleccionable de Veolab admite texto libre
                'medida' => $f->AUTCTDD === 'N',
                // Ligado a servicios (LABAYS): solo en las muestras que llevan alguno, como en las solicitudes
                'servicios' => $ligados[$f->DEL3COD."\x1B".(int) $f->AUT1COD] ?? [],
                'obligatorio' => isset($obligatorios['AU_'.$f->DEL3COD.'_'.(int) $f->AUT1COD.'.OYACVAL']),
                'predeterminado' => str_starts_with($predeterminado, '=') ? '' : $predeterminado,
                '_orden' => [$f->AUTNORD !== null ? (int) $f->AUTNORD : 200000, 1],
            ];
        }
        usort($campos, fn ($a, $b) => $a['_orden'] <=> $b['_orden']);

        return array_map(fn ($c) => array_diff_key($c, ['_orden' => 1]), $campos);
    }

    /**
     * Toma una muestra: genera su operación desde la fecha prevista o completa la que ya existe
     * (generada de antemano o no programada), siempre en estado registrada, con la fecha y hora
     * de la toma, el recolector, la posición, los campos de la toma y el uuid del dispositivo.
     * Repetir la misma toma (mismo uuid) no hace nada más. Devuelve el código de la operación o
     * null si la muestra no existe, no es del usuario o ya está tomada.
     *
     * @throws BusinessRuleException
     */
    public static function tomar(array $ctx, string $id, array $datos, int $idioma): ?string
    {
        self::$avisos = [];
        self::$sinGrabar = [];
        $codigo = self::conUuid((string) $datos['uuid'], fn () => self::tomarSinBloqueo($ctx, $id, $datos, $idioma));
        if ($codigo !== null) {
            self::ligarEtiquetas($ctx, (string) $datos['uuid'], $datos);
            self::posicionAlPunto($ctx, (string) $datos['uuid'], $datos);
            self::registrarToma($ctx, (string) $datos['uuid'], $datos);
        }

        return $codigo;
    }

    /** Avisos de la última toma (etiquetas que no se han podido ligar): la toma se guarda igual. */
    private static array $avisos = [];

    /** Medidas de la última toma que no se pudieron grabar (nombre => valor): se conservan en el registro. */
    private static array $sinGrabar = [];

    public static function avisos(): array
    {
        return self::$avisos;
    }

    /**
     * Muestreo acreditado: el procedimiento de la toma (el elegido o, si el dispositivo no lo envía, el
     * que propone su servicio) y su fila en el registro. Una vez por toma: los reintentos no lo repiten.
     */
    private static function registrarToma(array $ctx, string $uuid, array $datos): void
    {
        $activo = VeolabMuestreoAcreditado::activo($ctx['delegacion']);
        if ((! $activo && self::$sinGrabar === []) || VeolabMuestreoAcreditado::registrado($uuid)) {
            return;
        }
        $op = DB::connection('dynamic')->table('LABOPE')->where('OPECUUI', $uuid)->first(['DEL3COD', 'OPE1SER', 'OPE1COD', 'OPETREC']);
        if ($op === null) {
            return;
        }
        $clave = [(string) $op->DEL3COD, (string) $op->OPE1SER, (int) $op->OPE1COD];
        array_push(self::$avisos, ...VeolabMuestreoAcreditado::anotarProcedimiento($ctx['delegacion'], $op,
            array_key_exists('procedimiento', $datos) ? (string) $datos['procedimiento'] : null, self::tecnicasOperacion($clave)[1]));
        VeolabMuestreoAcreditado::registrar($ctx, VeolabMuestreoAcreditado::TOMA, $clave, null, [
            'uuid' => $uuid, 'registrada' => $datos['registrada'] ?? null, 'hora_editada' => $datos['hora_editada'] ?? false,
            'ahora' => array_filter(['tomada' => self::fecha($op->OPETREC), 'avisos' => self::$avisos, 'sin_grabar' => self::$sinGrabar]),
        ]);
    }

    /**
     * Una toma cada vez por uuid: dos envíos casi a la vez (un reintento con mala cobertura, dos
     * pestañas) esperan uno al otro, y el segundo encuentra la operación del primero (OPECUUI).
     */
    private static function conUuid(string $uuid, \Closure $hacer): ?string
    {
        $clave = 'web.toma.'.DB::connection('dynamic')->getDatabaseName().'.'.$uuid;

        return Cache::lock($clave, 60)->block(20, $hacer);
    }

    private static function tomarSinBloqueo(array $ctx, string $id, array $datos, int $idioma): ?string
    {
        if (! $ctx['escribe']) {
            return null;
        }
        $hecha = self::operacionDeUuid($ctx, (string) $datos['uuid']);
        if ($hecha === false) {
            return null;
        }
        if ($hecha !== null) {
            // Un reintento: las medidas que no llegaron a grabarse (solo en celdas vacías)
            self::medidasDeToma($ctx, (string) $datos['uuid'], $datos, true);

            return $hecha;
        }
        $clave = self::claveMuestra($id);
        if ($clave === null) {
            return null;
        }

        // La operación queda a nombre del recolector de la muestra (el dueño de la ruta), aunque la
        // tome quien organiza: quién la tomó de verdad queda en la auditoría
        if ($clave[0] === 'F') {
            [, $del, $plo, $fep] = $clave;
            $fecha = self::fechaDeMuestra($ctx, $id, false, true);
            if ($fecha === null) {
                return null;
            }
            $operacion = self::datosOperacion($ctx, $datos, $idioma, self::recolectorDeFecha($fecha));
            if ($fecha->FEPBCOM !== 'T') {
                $codigo = self::conOperaciones($ctx, fn ($c) => $c->generateFromPlanning(self::peticion('POST', [],
                    ['delegacion' => $del, 'codigo' => $plo, 'fecha' => $fep, 'operacion' => $operacion])));
                self::medidasDeToma($ctx, (string) $datos['uuid'], $datos);

                return $codigo;
            }
            $op = DB::connection('dynamic')->table('LABOPE')->where('PLO2DEL', $del)->where('PLO2COD', $plo)->where('FEP2COD', $fep)
                ->first(['DEL3COD', 'OPE1SER', 'OPE1COD', 'OPENEST', 'OPETREC', 'OPEBANU', 'OPECUUI']);
        } else {
            [, $del, $ser, $cod] = $clave;
            $op = DB::connection('dynamic')->table('LABOPE')->where('DEL3COD', $del)->where('OPE1SER', $ser)->where('OPE1COD', $cod)
                ->first(['DEL3COD', 'OPE1SER', 'OPE1COD', 'OPENEST', 'OPETREC', 'OPEBANU', 'OPECUUI', 'EMP2DEL', 'EMP2COD', 'RCG2DEL', 'RCG2SER', 'RCG2COD']);
            if ($op !== null && ! self::puedeVer($ctx, self::recolectorDeOperacion($op))) {
                return null;
            }
            $operacion = self::datosOperacion($ctx, $datos, $idioma, $op === null ? null : self::recolectorDeOperacion($op));
        }
        if ($op === null || $op->OPEBANU === 'T' || (int) $op->OPENEST >= 1 || $op->OPETREC !== null
            || trim((string) ($op->OPECUUI ?? '')) !== '') {
            return null;
        }
        $uuid = $operacion['uuid'];
        unset($operacion['uuid']);
        $codigo = self::conOperaciones($ctx, fn ($c) => $c->update(self::peticion('PUT',
            ['delegacion' => (string) $op->DEL3COD, 'serie' => (string) $op->OPE1SER, 'codigo' => (int) $op->OPE1COD], $operacion)),
            [(string) $op->DEL3COD, (string) $op->OPE1SER, (int) $op->OPE1COD]);
        // El uuid de una operación ya creada no se cambia por la API general: se anota aparte
        DB::connection('dynamic')->table('LABOPE')->where('DEL3COD', $op->DEL3COD)->where('OPE1SER', $op->OPE1SER)
            ->where('OPE1COD', $op->OPE1COD)->where(fn ($q) => $q->whereNull('OPECUUI')->orWhere('OPECUUI', ''))->update(['OPECUUI' => $uuid]);
        self::medidasDeToma($ctx, $uuid, $datos);

        return $codigo;
    }

    /**
     * Nueva toma, sin programar: operación registrada del cliente (y punto) con los datos de la
     * toma; en una visita que es una recogida, entra en ella como muestra no programada.
     *
     * @throws BusinessRuleException
     */
    public static function nuevaToma(array $ctx, array $datos, int $idioma): ?string
    {
        self::$avisos = [];
        self::$sinGrabar = [];
        $codigo = self::conUuid((string) $datos['uuid'], fn () => self::nuevaTomaSinBloqueo($ctx, $datos, $idioma));
        if ($codigo !== null) {
            self::ligarEtiquetas($ctx, (string) $datos['uuid'], $datos);
            self::posicionAlPunto($ctx, (string) $datos['uuid'], $datos);
            self::registrarToma($ctx, (string) $datos['uuid'], $datos);
        }

        return $codigo;
    }

    /**
     * Liga a la operación de la toma las etiquetas genéricas leídas (tipo 27, LABETI), con las
     * reglas de VeolabLabels: una ya ligada a esta operación no hace nada (reintentos), una de
     * otra, anulada o sin emitir no se liga y queda como aviso. Otros códigos se ignoran.
     */
    private static function ligarEtiquetas(array $ctx, string $uuid, array $datos): void
    {
        $lecturas = array_values(array_unique(array_filter(array_map('trim', (array) ($datos['etiquetas'] ?? [])))));
        if ($lecturas === []) {
            return;
        }
        if (! VeolabVersion::isV3() || ! VeolabEsquema::tieneTabla(VeolabLabels::TABLE)) {
            self::$avisos[] = 'Las etiquetas no se han ligado: la base del laboratorio no tiene etiquetas genéricas';

            return;
        }
        $op = DB::connection('dynamic')->table('LABOPE')->where('OPECUUI', $uuid)->first(['DEL3COD', 'OPE1SER', 'OPE1COD']);
        if ($op === null) {
            return;
        }
        VeolabAudit::actingAs($ctx['actor']);
        try {
            foreach ($lecturas as $lectura) {
                $partes = VeolabLabels::parseReading($lectura);
                if ($partes === null || $partes['tipo'] !== VeolabLabels::BARCODE_TYPE || ! preg_match('/^\d{1,10}$/', $partes['codigo'])) {
                    self::$avisos[] = "La etiqueta {$lectura} no es una etiqueta genérica del laboratorio";
                    continue;
                }
                try {
                    VeolabLabels::link($partes['delegacion'], $partes['serie'], (int) $partes['codigo'],
                        (string) $op->DEL3COD, (string) $op->OPE1SER, (int) $op->OPE1COD, $ctx['usuario'][0] ?? '', $ctx['usuario'][1] ?? '');
                } catch (BusinessRuleException $e) {
                    self::$avisos[] = $e->getMessage();
                }
            }
        } finally {
            VeolabAudit::actingAs(null);
        }
    }

    /**
     * «Guardar esta posición en el punto» (`guardar_en_punto`): con el módulo GEO, la posición de la
     * toma pasa al punto de muestreo de su operación, solo si el punto aún no tiene coordenadas
     * (nunca pisa las que puso el laboratorio). Basta con poder tomar muestras (decisión de David,
     * 13-12-2026). Se audita como un cambio en los puntos de la ficha del cliente, igual que la API
     * general. Los reintentos no hacen nada: el punto ya las tiene.
     */
    private static function posicionAlPunto(array $ctx, string $uuid, array $datos): void
    {
        if (empty($datos['guardar_en_punto']) || ! $ctx['geoposicion'] || ! $ctx['escribe']
            || ! isset($datos['latitud'], $datos['longitud'])) {
            return;
        }
        $db = DB::connection('dynamic');
        $op = $db->table('LABOPE')->where('OPECUUI', $uuid)->first(['CLI2DEL', 'CLI2COD', 'PUM2COD']);
        if ($op === null || (int) $op->PUM2COD <= 0 || trim((string) $op->CLI2COD) === '') {
            return;
        }
        $db->transaction(function () use ($db, $op, $ctx, $datos) {
            $punto = $db->table('LABPUM')->where('DEL3COD', (string) $op->CLI2DEL)->where('CLI3COD', (string) $op->CLI2COD)
                ->where('PUM1COD', (int) $op->PUM2COD)->lockForUpdate()->first(['PUMCLAT', 'PUMCLON']);
            if ($punto === null || (self::coordenada($punto->PUMCLAT) !== null && self::coordenada($punto->PUMCLON) !== null)) {
                return;
            }
            $db->table('LABPUM')->where('DEL3COD', (string) $op->CLI2DEL)->where('CLI3COD', (string) $op->CLI2COD)
                ->where('PUM1COD', (int) $op->PUM2COD)->update([
                    'PUMCLAT' => number_format((float) $datos['latitud'], 6, '.', ''),
                    'PUMCLON' => number_format((float) $datos['longitud'], 6, '.', ''),
                ]);
            $fila = VeolabCodes::format('SINCLI', (string) $op->CLI2COD, (string) $op->CLI2DEL);
            VeolabAudit::recordAs($ctx['actor'], VeolabAudit::MODIFICACION_FILA, 'SINCLI', $fila);
            VeolabAudit::recordAs($ctx['actor'], VeolabAudit::MODIFICACION_CAMPO, 'SINCLI', $fila, 'LABPUM');
        });
    }

    private static function nuevaTomaSinBloqueo(array $ctx, array $datos, int $idioma): ?string
    {
        if (! $ctx['escribe'] || $ctx['empleado'] === null) {
            return null;
        }
        $hecha = self::operacionDeUuid($ctx, (string) $datos['uuid']);
        if ($hecha === false) {
            return null;
        }
        if ($hecha !== null) {
            return $hecha;
        }
        $cliente = self::decodificar((string) $datos['cliente']);
        if (! is_array($cliente) || count($cliente) !== 2 || ! is_string($cliente[0]) || ! is_string($cliente[1])
            || ! self::clientePermitido($ctx, $cliente)) {
            return null;
        }
        // En una visita de otro (quien organiza cubre su ruta), la toma es de esa ruta: a nombre de su recolector
        $recogida = null;
        $recolector = $ctx['empleado'];
        if (! empty($datos['visita'])) {
            $visita = self::claveVisita((string) $datos['visita']);
            if ($visita !== null && $visita[0] === 'R') {
                $fila = VeolabCollections::find($visita[1], $visita[2], $visita[3]);
                if ($fila === null || ! self::puedeVer($ctx, [(string) $fila->EMP2DEL, (int) $fila->EMP2COD])) {
                    return null;
                }
                $recogida = $visita;
                $recolector = [(string) $fila->EMP2DEL, (int) $fila->EMP2COD];
            } elseif ($visita !== null && $visita[0] === 'C') {
                if (! self::puedeVer($ctx, [$visita[1], $visita[2]])) {
                    return null;
                }
                $recolector = [$visita[1], $visita[2]];
            }
        }
        $operacion = self::datosOperacion($ctx, $datos, $idioma, (int) $recolector[1] > 0 ? $recolector : null) + [
            'delegacion' => $ctx['delegacion'],
            'tipo' => 'E',
            'cliente_delegacion' => $cliente[0],
            'cliente_codigo' => $cliente[1],
        ];
        if (! empty($datos['punto'])) {
            $punto = (int) $datos['punto'];
            if (! DB::connection('dynamic')->table('LABPUM')->where('DEL3COD', $cliente[0])->where('CLI3COD', $cliente[1])->where('PUM1COD', $punto)->exists()) {
                return null;
            }
            $operacion['punto_muestreo_codigo'] = $punto;
        }
        if (! empty($datos['descripcion'])) {
            $operacion['descripcion'] = mb_substr(trim((string) $datos['descripcion']), 0, 255);
        }
        if ($recogida !== null) {
            $operacion += ['recogida_delegacion' => $recogida[1], 'recogida_serie' => $recogida[2], 'recogida_codigo' => $recogida[3]];
        }

        return self::conOperaciones($ctx, fn ($c) => $c->store(self::peticion('POST', [], $operacion)));
    }

    /** Clientes para una nueva toma: por nombre o código, los asociados al empleado si los tiene. */
    public static function clientes(array $ctx, string $q): array
    {
        $db = DB::connection('dynamic');
        $consulta = $db->table('SINCLI');
        if ($ctx['delegacion'] !== '') {
            $consulta->whereIn('DEL3COD', ['', $ctx['delegacion']]);
        }
        if (VeolabEsquema::tieneColumna('SINCLI', 'CLIBBAJ')) {
            $consulta->where(fn ($w) => $w->whereNull('CLIBBAJ')->orWhere('CLIBBAJ', '<>', 'T'));
        }
        $asociados = self::asociados($ctx);
        if ($asociados !== null) {
            $consulta->where(function ($w) use ($asociados) {
                foreach ($asociados as [$del, $cod]) {
                    $w->orWhere(fn ($x) => $x->where('DEL3COD', $del)->where('CLI1COD', $cod));
                }
            });
        }
        $q = trim($q);
        if ($q !== '') {
            $like = '%'.addcslashes($q, '\\%_').'%';
            $consulta->where(fn ($w) => $w->where('CLICNOM', 'like', $like)->orWhere('CLI1COD', 'like', $like));
        }

        return $consulta->orderBy('CLICNOM')->limit(30)->get(['DEL3COD', 'CLI1COD'])
            ->map(fn ($c) => self::cliente((string) $c->DEL3COD, (string) $c->CLI1COD))
            ->all();
    }

    /** Puntos de muestreo en vigor de un cliente, o null si el cliente no está permitido. */
    public static function puntosCliente(array $ctx, string $clienteId): ?array
    {
        $cliente = self::decodificar($clienteId);
        if (! is_array($cliente) || count($cliente) !== 2 || ! is_string($cliente[0]) || ! is_string($cliente[1])
            || ! self::clientePermitido($ctx, $cliente)) {
            return null;
        }
        $filas = DB::connection('dynamic')->table('LABPUM')->where('DEL3COD', $cliente[0])->where('CLI3COD', $cliente[1])
            ->where(fn ($w) => $w->whereNull('PUMBBAJ')->orWhere('PUMBBAJ', '<>', 'T'))
            ->where(fn ($w) => $w->whereNull('PUMBCAT')->orWhere('PUMBCAT', '<>', 'T'))
            ->orderBy('PUMCDES')->limit(500)->get(['PUM1COD', 'PUMCDES', 'PUMCUBI', 'PUMCLAT', 'PUMCLON']);

        return $filas->map(fn ($p) => [
            'codigo' => (int) $p->PUM1COD,
            'nombre' => trim((string) $p->PUMCDES) ?: (string) $p->PUM1COD,
            'ubicacion' => trim((string) $p->PUMCUBI) ?: null,
            'latitud' => self::coordenada($p->PUMCLAT),
            'longitud' => self::coordenada($p->PUMCLON),
        ])->all();
    }

    /** Puntos de muestreo con posición más cercanos (en metros) a donde está el técnico. */
    public static function puntosCerca(array $ctx, float $lat, float $lng): array
    {
        if (! $ctx['geoposicion']) {
            return [];
        }
        $db = DB::connection('dynamic');
        $consulta = $db->table('LABPUM as p')
            ->join('SINCLI as c', fn ($j) => $j->on('c.DEL3COD', '=', 'p.DEL3COD')->on('c.CLI1COD', '=', 'p.CLI3COD'))
            ->whereNotNull('p.PUMCLAT')->where('p.PUMCLAT', '<>', '')->whereNotNull('p.PUMCLON')->where('p.PUMCLON', '<>', '')
            ->where(fn ($w) => $w->whereNull('p.PUMBBAJ')->orWhere('p.PUMBBAJ', '<>', 'T'));
        if ($ctx['delegacion'] !== '') {
            $consulta->whereIn('p.DEL3COD', ['', $ctx['delegacion']]);
        }
        $asociados = self::asociados($ctx);
        if ($asociados !== null) {
            $consulta->where(function ($w) use ($asociados) {
                foreach ($asociados as [$del, $cod]) {
                    $w->orWhere(fn ($x) => $x->where('p.DEL3COD', $del)->where('p.CLI3COD', $cod));
                }
            });
        }
        $cerca = [];
        foreach ($consulta->limit(20000)->get(['p.DEL3COD', 'p.CLI3COD', 'p.PUM1COD', 'p.PUMCDES', 'p.PUMCUBI', 'p.PUMCLAT', 'p.PUMCLON']) as $p) {
            $plat = self::coordenada($p->PUMCLAT);
            $plng = self::coordenada($p->PUMCLON);
            if ($plat === null || $plng === null || abs($plat) > 90 || abs($plng) > 180) {
                continue;
            }
            $metros = self::distancia($lat, $lng, $plat, $plng);
            if ($metros <= 50000) {
                $cerca[] = [$metros, $p, $plat, $plng];
            }
        }
        usort($cerca, fn ($a, $b) => $a[0] <=> $b[0]);

        return array_map(fn ($c) => [
            'cliente' => self::cliente((string) $c[1]->DEL3COD, (string) $c[1]->CLI3COD),
            'codigo' => (int) $c[1]->PUM1COD,
            'nombre' => trim((string) $c[1]->PUMCDES) ?: (string) $c[1]->PUM1COD,
            'ubicacion' => trim((string) $c[1]->PUMCUBI) ?: null,
            'latitud' => $c[2],
            'longitud' => $c[3],
            'metros' => (int) round($c[0]),
        ], array_slice($cerca, 0, 20));
    }

    // ---------------------------------------------------------------------------------------------

    /** Columna de la pestaña Recolección => parámetro de la operación, en el orden de Veolab (AUT_CAMPOS_FIJOS). */
    private const CAMPOS_FIJOS = [
        'OPECLUR' => 'lugar_recogida', 'OPECAMB' => 'condiciones_ambientales', 'OPECLOT' => 'lote_muestra', 'OPECMAR' => 'marca', 'OPEDELA' => 'fecha_elaboracion',
        'OPEDCAD' => 'fecha_caducidad', 'OPENENV' => 'numero_envases', 'OPECTEM' => 'temperatura', 'OPECCLO' => 'cloro_libre',
        'OPECPHS' => 'ph', 'OPECCDT' => 'conductividad', 'OPECCAN' => 'cantidad', 'OPECUNI' => 'unidad',
        'OPECOBS' => 'observaciones', 'OPECDSV' => 'desviaciones_muestreo', 'OPECENV' => 'envase', 'OPECCNS' => 'conservacion', 'OPECTRA' => 'transporte',
        'OPECCRE' => 'condiciones_recepcion', 'OPECPED' => 'pedido', 'OPECIAC' => 'informacion_cliente',
    ];

    /** Campos fijos que son medidas en campo (temperatura, cloro libre, pH y conductividad). */
    private const MEDIDAS_FIJAS = ['OPECTEM', 'OPECCLO', 'OPECPHS', 'OPECCDT'];

    /** Sugerencias de lugar, envase y temperatura (texto libre permitido). */
    private const SUGERENCIAS = ['OPECLUR' => ['LABLUG', 'LUGCVAL'], 'OPECENV' => ['LABENV', 'ENVCVAL'], 'OPECTEM' => ['LABTEM', 'TEMCVAL']];

    private static function sugerencias(string $columna): array
    {
        if (! isset(self::SUGERENCIAS[$columna]) || ! VeolabEsquema::tieneTabla(self::SUGERENCIAS[$columna][0])) {
            return [];
        }
        [$tabla, $col] = self::SUGERENCIAS[$columna];

        return DB::connection('dynamic')->table($tabla)->whereNotNull($col)->where($col, '<>', '')
            ->orderBy($col)->distinct()->limit(200)->pluck($col)->map(fn ($v) => (string) $v)->all();
    }

    /**
     * Datos de la operación de una toma: fecha y hora, recolector (la ficha de empleado y su nombre:
     * el de la muestra o, si no tiene, quien la toma), posición, uuid y los campos de la toma (solo
     * los que se pueden rellenar).
     */
    private static function datosOperacion(array $ctx, array $datos, int $idioma, ?array $recolector = null): array
    {
        $validos = [];
        foreach (self::campos($ctx, $idioma, false) as $c) {
            $validos[$c['id']] = $c;
        }
        $operacion = [
            'uuid' => (string) $datos['uuid'],
            'estado' => 0,
            'fecha_recogida' => (new \DateTimeImmutable((string) $datos['tomada']))->format('Y-m-d H:i:s'),
        ];
        // Solo el empleado: `recolector` (OPECREC) es para quien no es del laboratorio (transporte,
        // cliente...) y con texto el informe lleva la nota de recolectores externos (CONCNRE)
        $recolector = self::tomador($ctx, $datos) ?? ($recolector !== null && (int) $recolector[1] > 0 ? $recolector : $ctx['empleado']);
        if ($recolector !== null) {
            $operacion['empleado_recolector_delegacion'] = $recolector[0];
            $operacion['empleado_recolector_codigo'] = $recolector[1];
        }
        if ($ctx['geoposicion'] && isset($datos['latitud'], $datos['longitud'])) {
            $operacion['latitud'] = mb_substr(number_format((float) $datos['latitud'], 6, '.', ''), 0, 20);
            $operacion['longitud'] = mb_substr(number_format((float) $datos['longitud'], 6, '.', ''), 0, 20);
        }
        $autodefinibles = [];
        foreach ((array) ($datos['campos'] ?? []) as $id => $valor) {
            if (! isset($validos[$id]) || is_array($valor)) {
                // Lo normal: el laboratorio ha cambiado los datos que se piden en la toma después de hacerla
                throw new BusinessRuleException('La toma lleva un dato que el laboratorio ya no pide en campo. Revísala y vuelve a guardarla.');
            }
            $valor = $valor === null ? '' : trim((string) $valor);
            if (str_starts_with($id, 'F:')) {
                $parametro = self::CAMPOS_FIJOS[substr($id, 2)];
                if ($valor !== '' || $parametro !== 'numero_envases') {
                    $operacion[$parametro] = $valor === '' ? null : ($parametro === 'numero_envases' ? self::numeroEnvases($valor) : $valor);
                }
            } else {
                $autodefinibles[substr($id, 2)] = $valor;
            }
        }
        if ($autodefinibles !== []) {
            $operacion['autodefinibles'] = $autodefinibles;
        }

        return $operacion;
    }

    /** Número de envases con coma o punto decimal («2,5»): la columna admite decimales. */
    private static function numeroEnvases(string $valor): int|float
    {
        $numero = str_replace(',', '.', $valor);

        return is_numeric($numero) ? (float) $numero : (int) $valor;
    }

    /**
     * Parámetros que se miden en campo (LABTEC.TECBCAM) y servicios de cada muestra por tomar: los
     * de su operación si ya la tiene (LABRES, LABOYS) o los de su planificación (LABPYT, LABPYS). Cada
     * medida es la primera columna editable de la técnica, sin fórmula. De las tomadas, para el acta
     * de la visita: cuándo se tomaron (OPETREC) y lo que se midió en campo (`medido`).
     */
    private static function conMedidas(array $ctx, array $muestras): array
    {
        $conProcedimiento = VeolabMuestreoAcreditado::conProcedimiento($ctx['delegacion']);
        $hayInSitu = VeolabEsquema::tieneColumna('LABTEC', 'TECBCAM');
        foreach ($muestras as &$m) {
            $m['medidas'] = [];
            $m['claves_servicios'] = [];
            if ($m['estado'] === self::TOMADA && ($clave = self::claveMuestra($m['id'])) !== null
                && ($op = self::operacionDeMuestra($clave)) !== null) {
                $m += self::datosDeLaToma($op, $hayInSitu);
                $m['condiciones'] = (object) self::condicionesDeLaToma($op);
                if ($m['tipo'] === 'no_programada') {
                    // Sin análisis previstos, lo medido va en los campos de la toma
                    $m['campos_medidos'] = (object) self::camposMedidos($op);
                }
            }
            if ($m['estado'] !== self::PENDIENTE || ($clave = self::claveMuestra($m['id'])) === null) {
                continue;
            }
            $op = self::operacionDeMuestra($clave);
            [$tecnicas, $servicios] = $op !== null ? self::tecnicasOperacion($op) : self::tecnicasPlanificacion($clave[1], $clave[2]);
            $m['claves_servicios'] = array_map(fn ($s) => self::id($s), $servicios);
            if ($conProcedimiento) {
                // El que ya tenga la operación (puesto en el laboratorio) o el que proponen sus servicios
                $m['procedimiento_propuesto'] = ($op === null ? null : VeolabMuestreoAcreditado::deOperacion($op)['id'] ?? null)
                    ?? VeolabMuestreoAcreditado::propuesto($servicios);
            }
            if ($hayInSitu) {
                $m['medidas'] = self::medidas(array_filter($tecnicas, fn ($t) => $t->TECBCAM === 'T'));
            }
        }

        return $muestras;
    }

    /**
     * Códigos de etiqueta de cada muestra, para encontrarla al leer su etiqueta (también sin
     * conexión): el de su fecha prevista (tipo 19: 19+DEL+PLANIFICACIÓN+FECHA), el de su operación
     * si la tiene (tipo 13) y las etiquetas genéricas ya ligadas a ella (tipo 27). Sin la URL ni
     * asteriscos, como los deja VeolabLabels::parseReading.
     */
    private static function conCodigos(array $muestras): array
    {
        $etiquetas = VeolabEsquema::tieneTabla(VeolabLabels::TABLE);
        foreach ($muestras as &$m) {
            $m['codigos'] = [];
            if (($clave = self::claveMuestra($m['id'])) === null) {
                continue;
            }
            if ($clave[0] === 'F') {
                $m['codigos'][] = implode(VeolabLabels::SEPARATOR, ['19', $clave[1], $clave[2], $clave[3]]);
            }
            $op = self::operacionDeMuestra($clave);
            if ($op === null) {
                continue;
            }
            $m['codigos'][] = implode(VeolabLabels::SEPARATOR, [VeolabLabels::OPERATION_BARCODE_TYPE, $op[0], $op[1], $op[2]]);
            if ($etiquetas) {
                foreach (DB::connection('dynamic')->table(VeolabLabels::TABLE)->where('OPE2DEL', $op[0])->where('OPE2SER', $op[1])
                    ->where('OPE2COD', $op[2])->where(fn ($w) => $w->whereNull('ETIBANU')->orWhere('ETIBANU', '<>', 'T'))
                    ->get(['DEL3COD', 'ETI1SER', 'ETI1COD']) as $e) {
                    $m['codigos'][] = implode(VeolabLabels::SEPARATOR, [VeolabLabels::BARCODE_TYPE, $e->DEL3COD, $e->ETI1SER, $e->ETI1COD]);
                }
            }
        }

        return $muestras;
    }

    /** Operación ya creada de una muestra ([del, ser, cod]) o null. */
    private static function operacionDeMuestra(array $clave): ?array
    {
        if ($clave[0] === 'O') {
            return [$clave[1], $clave[2], (int) $clave[3]];
        }
        $op = DB::connection('dynamic')->table('LABOPE')->where('PLO2DEL', $clave[1])->where('PLO2COD', $clave[2])
            ->where('FEP2COD', $clave[3])->where(fn ($w) => $w->whereNull('OPEBANU')->orWhere('OPEBANU', '<>', 'T'))
            ->orderBy('OPE1COD')->first(['DEL3COD', 'OPE1SER', 'OPE1COD']);

        return $op === null ? null : [(string) $op->DEL3COD, (string) $op->OPE1SER, (int) $op->OPE1COD];
    }

    /** Campos de la toma que son medidas, con valor (id del campo => valor): temperatura, pH… y los numéricos del laboratorio. */
    private static function camposMedidos(array $op): array
    {
        $columnas = array_values(array_filter(self::MEDIDAS_FIJAS, fn ($c) => VeolabEsquema::tieneColumna('LABOPE', $c)));
        $fila = $columnas === [] ? null : DB::connection('dynamic')->table('LABOPE')
            ->where('DEL3COD', $op[0])->where('OPE1SER', $op[1])->where('OPE1COD', $op[2])->first($columnas);
        $medidos = [];
        foreach ($columnas as $c) {
            $medidos['F:'.$c] = trim((string) ($fila->{$c} ?? ''));
        }
        foreach (VeolabEsquema::tieneTabla('LABOYA') ? VeolabCustomFields::stored('LABOPE', $op, $op[0]) : [] as $valor) {
            if ($valor['def']->AUTCTDD === 'N') {
                $medidos['A:'.trim((string) $valor['def']->AUTCNOM)] = trim((string) $valor['value']);
            }
        }

        return array_filter($medidos, fn ($v) => $v !== '');
    }

    /** Condiciones ambientales y desviaciones del muestreo anotadas en la toma (id del campo => valor), para el acta. */
    private static function condicionesDeLaToma(array $op): array
    {
        $columnas = array_values(array_filter(['OPECAMB', 'OPECDSV'], fn ($c) => VeolabEsquema::tieneColumna('LABOPE', $c)));
        $fila = $columnas === [] ? null : DB::connection('dynamic')->table('LABOPE')
            ->where('DEL3COD', $op[0])->where('OPE1SER', $op[1])->where('OPE1COD', $op[2])->first($columnas);
        $valores = [];
        foreach ($columnas as $c) {
            $valores['F:'.$c] = trim((string) ($fila->{$c} ?? ''));
        }

        return array_filter($valores, fn ($v) => $v !== '');
    }

    /** Cuándo se tomó la muestra y lo medido en campo (nombre, unidad, valor), para el acta. */
    private static function datosDeLaToma(array $op, bool $hayInSitu): array
    {
        $db = DB::connection('dynamic');
        $fila = $db->table('LABOPE')->where('DEL3COD', $op[0])->where('OPE1SER', $op[1])->where('OPE1COD', $op[2])
            ->first(['OPETREC', 'EMP2DEL', 'EMP2COD']);
        $medido = [];
        $procedimiento = VeolabMuestreoAcreditado::deOperacion($op);
        if ($hayInSitu) {
            $equipos = VeolabMuestreoAcreditado::equiposDeOperacion($op);
            [$tecnicas] = self::tecnicasOperacion($op);
            foreach ($tecnicas as $t) {
                if ($t->TECBCAM !== 'T' || ($col = self::columnaMedida((string) $t->TEC3DEL, (string) $t->TEC3COD)) === null) {
                    continue;
                }
                $valor = trim((string) $db->table('LABCOR')->where('OPE3DEL', $op[0])->where('OPE3SER', $op[1])->where('OPE3COD', $op[2])
                    ->where('TEC3DEL', $t->TEC3DEL)->where('TEC3COD', $t->TEC3COD)->where('COR1COD', $col->COT1COD)->value('CORCVAL'));
                if ($valor !== '') {
                    $equipo = $equipos[self::id([(string) $t->TEC3DEL, (string) $t->TEC3COD])]['nombre'] ?? null;
                    $medido[] = ['nombre' => trim((string) $t->TECCNOM), 'unidad' => trim((string) ($t->TECCUNI ?? '')) ?: null, 'valor' => $valor]
                        + ($equipo === null ? [] : ['equipo' => $equipo]);
                }
            }
        }

        return ['tomada' => self::fecha($fila->OPETREC ?? null), 'medido' => $medido] + ($procedimiento === null ? [] : [
            'procedimiento' => $procedimiento,
            'muestreador' => (int) ($fila->EMP2COD ?? 0) > 0 ? self::empleado([(string) $fila->EMP2DEL, (int) $fila->EMP2COD])['nombre'] : null,
        ]);
    }

    /** Técnicas (con su marca de campo) y servicios de una operación. */
    private static function tecnicasOperacion(array $op): array
    {
        $db = DB::connection('dynamic');
        $campo = VeolabEsquema::tieneColumna('LABTEC', 'TECBCAM') ? 't.TECBCAM' : DB::raw('NULL as TECBCAM');
        $tecnicas = $db->table('LABRES as r')
            ->leftJoin('LABTEC as t', fn ($j) => $j->on('t.DEL3COD', '=', 'r.TEC3DEL')->on('t.TEC1COD', '=', 'r.TEC3COD'))
            ->where('r.OPE3DEL', $op[0])->where('r.OPE3SER', $op[1])->where('r.OPE3COD', $op[2])
            ->orderBy('r.RESNORD')->get(['r.TEC3DEL', 'r.TEC3COD', 'r.RESCNOM as TECCNOM', 'r.RESCUNI as TECCUNI', $campo])->all();
        $servicios = $db->table('LABOYS')->where('OPE3DEL', $op[0])->where('OPE3SER', $op[1])->where('OPE3COD', $op[2])
            ->orderBy('OYSNPOS')->get(['SER3DEL', 'SER3COD'])->map(fn ($s) => [(string) $s->SER3DEL, (string) $s->SER3COD])->all();

        return [$tecnicas, $servicios];
    }

    /** Técnicas (con su marca de campo) y servicios de una planificación. */
    private static function tecnicasPlanificacion(string $del, int $plo): array
    {
        $db = DB::connection('dynamic');
        $campo = VeolabEsquema::tieneColumna('LABTEC', 'TECBCAM') ? 't.TECBCAM' : DB::raw('NULL as TECBCAM');
        $tecnicas = $db->table('LABPYT as y')
            ->join('LABTEC as t', fn ($j) => $j->on('t.DEL3COD', '=', 'y.TEC3DEL')->on('t.TEC1COD', '=', 'y.TEC3COD'))
            ->where('y.PLO3DEL', $del)->where('y.PLO3COD', $plo)
            ->orderBy('y.PYTNORD')->get(['y.TEC3DEL', 'y.TEC3COD', 't.TECCNOM', 't.TECCUNI', $campo])->all();
        $servicios = $db->table('LABPYS')->where('PLO3DEL', $del)->where('PLO3COD', $plo)
            ->orderBy('PYSNPOS')->get(['SER3DEL', 'SER3COD'])->map(fn ($s) => [(string) $s->SER3DEL, (string) $s->SER3COD])->all();

        return [$tecnicas, $servicios];
    }

    /** Las medidas de unas técnicas: la columna que se pide de cada una, si tiene alguna que se pueda rellenar. */
    private static function medidas(array $tecnicas): array
    {
        $out = [];
        $conEquipos = VeolabMuestreoAcreditado::conEquipos();
        foreach ($tecnicas as $t) {
            $col = self::columnaMedida((string) $t->TEC3DEL, (string) $t->TEC3COD);
            if ($col === null) {
                continue;
            }
            $lista = (string) ($col->COTCSEL ?? '');
            $opciones = $lista === '' ? [] : array_values(array_filter(array_map('trim',
                explode(str_contains($lista, ';') ? ';' : ',', $lista)), fn ($v) => $v !== ''));
            $out[] = [
                'id' => self::id([(string) $t->TEC3DEL, (string) $t->TEC3COD]),
                'nombre' => trim((string) $t->TECCNOM),
                'unidad' => trim((string) ($t->TECCUNI ?? '')) ?: null,
                'tipo' => match ((string) $col->COTCTIP) {
                    'N' => 'numero', 'F' => 'fecha', 'H' => 'hora', 'C' => 'casilla', default => $opciones !== [] ? 'lista' : 'texto'
                },
                'opciones' => $opciones,
            ] + ($conEquipos ? ['equipos' => VeolabMuestreoAcreditado::equipos((string) $t->TEC3DEL, (string) $t->TEC3COD)] : []);
        }

        return $out;
    }

    /** Primera columna activa y editable de la técnica, sin fórmula (LABCOT), o null. */
    public static function columnaMedida(string $del, string $cod): ?object
    {
        return DB::connection('dynamic')->table('LABCOT')->where('TEC3DEL', $del)->where('TEC3COD', $cod)
            ->where('COTBACT', 'T')->where('COTBEDI', 'T')
            ->where(fn ($w) => $w->whereNull('COTCFOM')->orWhere('COTCFOM', ''))
            ->orderBy('COT1COD')->first(['COT1COD', 'COTCTIP', 'COTCSEL']);
    }

    /**
     * Graba las medidas en campo de la toma (`medidas`: id de técnica => valor) como resultados de
     * su operación, con las reglas de la API de resultados (formato, fórmulas, marcas): analista el
     * recolector de la operación y fechas las de la toma. Solo técnicas de la operación que se miden
     * en campo. En un reintento ($soloVacias), solo donde aún no hay valor. Con $porSeparado, si la API
     * de resultados rechaza el conjunto se graban una a una, para que una medida no deje fuera a las
     * demás: devuelve las rechazadas, con su motivo.
     *
     * @return array<string, string> id de la medida => motivo
     *
     * @throws BusinessRuleException
     */
    private static function guardarMedidas(array $ctx, string $uuid, array $datos, bool $soloVacias = false, ?object $op = null, bool $porSeparado = false): array
    {
        // Al corregir ($op dado) se envían todas: una vacía borra lo medido
        $medidas = array_filter((array) ($datos['medidas'] ?? []), fn ($v) => ($v === null && $op !== null)
            || (is_string($v) && ($op !== null || trim($v) !== '')));
        $equipos = (array) ($datos['equipos'] ?? []);
        if (($medidas === [] && $equipos === []) || ! VeolabEsquema::tieneColumna('LABTEC', 'TECBCAM')) {
            return [];
        }
        $db = DB::connection('dynamic');
        $op ??= $db->table('LABOPE')->where('OPECUUI', $uuid)->first(['DEL3COD', 'OPE1SER', 'OPE1COD', 'EMP2DEL', 'EMP2COD', 'OPETREC']);
        if ($op === null) {
            return [];
        }
        [$tecnicas] = self::tecnicasOperacion([(string) $op->DEL3COD, (string) $op->OPE1SER, (int) $op->OPE1COD]);
        $deCampo = [];
        foreach ($tecnicas as $t) {
            if ($t->TECBCAM === 'T') {
                $deCampo[self::id([(string) $t->TEC3DEL, (string) $t->TEC3COD])] = $t;
            }
        }
        $cuando = $op->OPETREC !== null ? substr((string) $op->OPETREC, 0, 19)
            : (new \DateTimeImmutable((string) $datos['tomada']))->format('Y-m-d H:i:s');
        // El equipo de cada medida, antes que los valores: es el que cuenta para saber si estaba vencido
        // (en un reintento de algo ya registrado, no: puede haberse corregido después)
        if ($equipos !== [] && ! ($soloVacias && VeolabMuestreoAcreditado::registrado($uuid))) {
            VeolabMuestreoAcreditado::anotarEquipos($op, $deCampo, $equipos);
        }
        $lineas = [];
        foreach ($medidas as $id => $valor) {
            $t = $deCampo[$id] ?? null;   // un parámetro quitado de la muestra después de descargarla: se ignora
            $col = $t === null ? null : self::columnaMedida((string) $t->TEC3DEL, (string) $t->TEC3COD);
            if ($col === null) {
                continue;
            }
            $letra = VeolabResults::letter((int) $col->COT1COD);
            if ($soloVacias && trim((string) $db->table('LABCOR')->where('OPE3DEL', $op->DEL3COD)->where('OPE3SER', $op->OPE1SER)
                ->where('OPE3COD', $op->OPE1COD)->where('TEC3DEL', $t->TEC3DEL)->where('TEC3COD', $t->TEC3COD)
                ->where('COR1COD', $col->COT1COD)->value('CORCVAL')) !== '') {
                continue;
            }
            $linea = ['tecnica_delegacion' => (string) $t->TEC3DEL, 'tecnica_codigo' => (string) $t->TEC3COD,
                'valores' => [$letra => self::valorMedida(trim((string) $valor), (string) $col->COTCTIP)],
                'fecha_inicio' => $cuando, 'fecha_fin' => $cuando];
            if ((int) $op->EMP2COD > 0) {
                $linea += ['analista_delegacion' => (string) $op->EMP2DEL, 'analista_codigo' => (int) $op->EMP2COD];
            }
            $lineas[$id] = $linea;
        }
        if ($lineas === []) {
            return [];
        }
        try {
            self::grabarMedidas($ctx, $op, array_values($lineas));
        } catch (BusinessRuleException $e) {
            if (! $porSeparado) {
                throw $e;
            }
            if (count($lineas) === 1) {
                return [(string) array_key_first($lineas) => $e->getMessage()];
            }
            $rechazadas = [];
            foreach ($lineas as $id => $linea) {
                try {
                    self::grabarMedidas($ctx, $op, [$linea]);
                } catch (BusinessRuleException $e) {
                    $rechazadas[(string) $id] = $e->getMessage();
                }
            }

            return $rechazadas;
        }

        return [];
    }

    /**
     * Graba en la operación las líneas de resultados de lo medido en campo.
     *
     * @throws BusinessRuleException
     */
    private static function grabarMedidas(array $ctx, object $op, array $lineas): void
    {
        VeolabAudit::actingAs($ctx['actor']);
        try {
            $respuesta = app(ResultadoController::class)->update(Request::create('/?'.http_build_query([
                'operacion_delegacion' => (string) $op->DEL3COD, 'operacion_serie' => (string) $op->OPE1SER, 'operacion_codigo' => (int) $op->OPE1COD,
            ]), 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['tecnicas' => $lineas])));
        } finally {
            VeolabAudit::actingAs(null);
        }
        if ($respuesta->getStatusCode() >= 300) {
            $json = $respuesta->getData(true);
            $errores = isset($json['errors']) ? ': '.implode(' ', array_merge(...array_values($json['errors']))) : '';
            throw new BusinessRuleException('Medidas en campo: '.($json['message'] ?? 'no se pudieron grabar').$errores);
        }
    }

    /**
     * Medidas en campo al hacer la toma: la operación ya está creada, así que si la API de resultados
     * rechaza alguna (un valor no numérico, un equipo vencido que bloquea, un informe ya firmado) la toma
     * y las demás medidas siguen valiendo y el motivo va en los avisos. Antes se devolvía 422 y la web daba por rechazada
     * una toma que sí existía, sin ligar sus etiquetas; se corrigen desde «Ver toma».
     */
    private static function medidasDeToma(array $ctx, string $uuid, array $datos, bool $soloVacias = false): void
    {
        $rechazadas = self::guardarMedidas($ctx, $uuid, $datos, $soloVacias, null, true);
        array_push(self::$avisos, ...array_values(array_unique($rechazadas)));
        // Lo medido no se pierde: con el registro de muestreo (Veolab 3.2) queda en «Ver toma»
        foreach (array_keys($rechazadas) as $id) {
            $tec = VeolabWebInformes::claveDe((string) $id, 2);
            if ($tec !== null) {
                $nombre = trim((string) DB::connection('dynamic')->table('LABTEC')->where('DEL3COD', (string) $tec[0])
                    ->where('TEC1COD', (string) $tec[1])->value('TECCNOM'));
                self::$sinGrabar[$nombre ?: (string) $tec[1]] = trim((string) $datos['medidas'][$id]);
            }
        }
    }

    /** Valor de una medida como lo espera la columna: fecha dd/mm/aaaa y casilla T/F. */
    private static function valorMedida(string $valor, string $tipo): string
    {
        if ($valor === '') {
            return '';
        }
        if ($tipo === 'F' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $valor, $m)) {
            return "{$m[3]}/{$m[2]}/{$m[1]}";
        }
        if ($tipo === 'C') {
            return in_array(mb_strtolower($valor), ['t', 'true', '1', 'sí', 'si'], true) ? 'T' : 'F';
        }

        return $valor;
    }

    /**
     * Código de la operación ya creada con ese uuid (un reintento), null si no hay ninguna o false
     * si es de otro recolector que el usuario no ve: el uuid no da acceso a la toma de otro.
     */
    private static function operacionDeUuid(array $ctx, string $uuid): string|false|null
    {
        $op = DB::connection('dynamic')->table('LABOPE')->where('OPECUUI', $uuid)
            ->first(['DEL3COD', 'OPE1SER', 'OPE1COD', 'OPECINF', 'EMP2DEL', 'EMP2COD', 'RCG2DEL', 'RCG2SER', 'RCG2COD']);
        if ($op === null) {
            return null;
        }
        if (! self::puedeVer($ctx, self::recolectorDeOperacion($op))) {
            return false;
        }

        return VeolabCodes::format('LABOPE', (string) $op->OPE1COD, (string) $op->DEL3COD, (string) $op->OPE1SER, (string) ($op->OPECINF ?? ''));
    }

    /**
     * Llama a las operaciones de la API (las mismas reglas que Veolab: códigos, planificación,
     * recogida, autodefinibles, fórmulas y auditoría a nombre del usuario de la web) y devuelve el
     * código de la operación. Sus errores de datos se convierten en BusinessRuleException.
     */
    private static function conOperaciones(array $ctx, callable $accion, ?array $clave = null): string
    {
        VeolabAudit::actingAs($ctx['actor']);
        try {
            $respuesta = $accion(app(OperacionController::class));
        } finally {
            VeolabAudit::actingAs(null);
        }
        $json = $respuesta->getData(true);
        if ($respuesta->getStatusCode() >= 300) {
            $errores = isset($json['errors']) ? ': '.implode(' ', array_merge(...array_values($json['errors']))) : '';
            throw new BusinessRuleException(($json['message'] ?? 'No se pudo guardar la toma').$errores);
        }
        $clave ??= [(string) $json['data']['delegacion'], (string) $json['data']['serie'], (int) $json['data']['codigo']];
        $informacion = (string) DB::connection('dynamic')->table('LABOPE')->where('DEL3COD', $clave[0])->where('OPE1SER', $clave[1])
            ->where('OPE1COD', $clave[2])->value('OPECINF');

        return VeolabCodes::format('LABOPE', (string) $clave[2], $clave[0], $clave[1], $informacion);
    }

    /** Petición interna con cuerpo JSON y claves en la query string. */
    private static function peticion(string $metodo, array $query, array $cuerpo): Request
    {
        return Request::create('/?'.http_build_query($query), $metodo, [], [], [],
            ['CONTENT_TYPE' => 'application/json'], json_encode($cuerpo));
    }

    /** Recolector de una operación: el suyo o, si no tiene, el de su recogida. */
    private static function recolectorDeOperacion(object $op): array
    {
        if ((int) ($op->EMP2COD ?? 0) > 0) {
            return [(string) $op->EMP2DEL, (int) $op->EMP2COD];
        }
        if ((int) ($op->RCG2COD ?? 0) > 0) {
            $r = VeolabCollections::find((string) $op->RCG2DEL, (string) ($op->RCG2SER ?? ''), (int) $op->RCG2COD);
            if ($r !== null) {
                return [(string) $r->EMP2DEL, (int) $r->EMP2COD];
            }
        }

        return ['', 0];
    }

    /** Clientes asociados al empleado (SES_ClienteAsociado), o null si puede con todos. */
    private static function asociados(array $ctx): ?array
    {
        if ($ctx['empleado'] === null) {
            return null;
        }
        return VeolabWebInformes::asociadosDeEmpleado($ctx['empleado'][0], $ctx['empleado'][1]);
    }

    private static function clientePermitido(array $ctx, array $cliente): bool
    {
        $asociados = self::asociados($ctx);

        return self::deSuDelegacion($ctx, $cliente[0])
            && DB::connection('dynamic')->table('SINCLI')->where('DEL3COD', $cliente[0])->where('CLI1COD', $cliente[1])->exists()
            && ($asociados === null || in_array([$cliente[0], $cliente[1]], $asociados, true));
    }

    /** Distancia en metros entre dos posiciones (haversine). */
    private static function distancia(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dlat = deg2rad($lat2 - $lat1);
        $dlng = deg2rad($lng2 - $lng1);
        $a = sin($dlat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dlng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /**
     * Visitas (sin las muestras) del recolector en unos días seguidos ($fechas, Y-m-d, en orden):
     * [fecha => visitas], las recogidas por su orden en la ruta y después las muestras sueltas. Se
     * leen todos los días a la vez, no día a día ni recogida a recogida.
     */
    private static function visitasDias(array $empleado, array $fechas): array
    {
        $recogidas = self::visitasRecogidas($empleado, $fechas);
        $sueltas = self::visitasSueltasDias($empleado, $fechas);
        $out = [];
        foreach ($fechas as $f) {
            $out[$f] = array_merge($recogidas[$f], $sueltas[$f]);
        }

        return $out;
    }

    /** Lo del recolector (EMP2*) o, con SIN_RECOLECTOR, lo que no tiene. */
    private static function deRecolector($query, array $empleado)
    {
        return $empleado[1] > 0
            ? $query->where('EMP2DEL', $empleado[0])->where('EMP2COD', $empleado[1])
            : $query->where(fn ($q) => $q->whereNull('EMP2COD')->orWhere('EMP2COD', 0));
    }

    /** Visitas que son recogidas del recolector en esas fechas seguidas: [fecha => visitas], por su orden en la ruta. */
    private static function visitasRecogidas(array $empleado, array $fechas): array
    {
        $recogidas = self::deRecolector(DB::connection('dynamic')->table('LABRCG'), $empleado)
            ->where('RCGDFEC', '>=', reset($fechas).' 00:00:00')->where('RCGDFEC', '<=', end($fechas).' 23:59:59')
            ->where(fn ($q) => $q->whereNull('RCGCEST')->orWhere('RCGCEST', '<>', 'A'))
            ->orderByRaw('CASE WHEN RCGNORD IS NULL THEN 1 ELSE 0 END')->orderBy('RCGNORD')->orderBy('RCGDFEC')->orderBy('RCG1COD')
            ->get();
        $muestras = self::muestrasRecogidas($recogidas->map(fn ($r) => [(string) $r->DEL3COD, (string) ($r->RCG1SER ?? ''), (int) $r->RCG1COD])->all());

        // Repartidas por días conservan el orden de la ruta dentro de cada uno
        $out = array_fill_keys($fechas, []);
        foreach ($recogidas as $r) {
            $dia = substr((string) $r->RCGDFEC, 0, 10);
            if (isset($out[$dia])) {
                $out[$dia][] = self::visitaRecogida($r, false,
                    $muestras[self::claveRecogida((string) $r->DEL3COD, (string) ($r->RCG1SER ?? ''), (int) $r->RCG1COD)] ?? []);
            }
        }

        return $out;
    }

    /** Una recogida como visita; con $conMuestras, la lista entera; si no, solo el recuento. $muestras, si ya se han leído. */
    private static function visitaRecogida(object $r, bool $conMuestras, ?array $muestras = null): array
    {
        $del = (string) $r->DEL3COD;
        $ser = (string) ($r->RCG1SER ?? '');
        $cod = (int) $r->RCG1COD;
        $muestras ??= self::muestrasRecogida($del, $ser, $cod);

        return [
            'id' => self::id(['R', $del, $ser, $cod]),
            'tipo' => 'recogida',
            'codigo' => VeolabCodes::format('LABRCG', (string) $cod, $del, $ser),
            'fecha' => self::fecha($r->RCGDFEC),
            'cliente' => self::cliente((string) $r->CLI2DEL, (string) $r->CLI2COD),
            'orden' => $r->RCGNORD !== null ? (int) $r->RCGNORD : null,
            'llegada' => self::fecha($r->RCGTLLE ?? null),
            'salida' => self::fecha($r->RCGTSAL ?? null),
            'firma' => trim((string) ($r->RCGCFIR ?? '')) ?: null,
            'firmada' => self::fecha($r->RCGTFIR ?? null),
            'observaciones' => trim((string) ($r->RCGCOBS ?? '')) ?: null,
            'resumen' => self::resumen($muestras),
            // La primera hora prevista de sus muestras, para la ruta
            'hora' => self::horaPrevista($muestras),
            'posicion' => self::posicion($muestras),
        ] + ($conMuestras ? [
            'muestras' => $muestras,
            // La firma dibujada (GET …/firma) y si la base de datos la guarda
            'firma_imagen' => VeolabCollections::hasSignature($del, $ser, $cod),
            'firma_dibujada' => VeolabCollections::signatureAvailable(),
            'actas' => self::actasRecogida($del, $ser, $cod),
            'fotos' => self::fotosGuardadas($del, ['RCG2SER' => $ser, 'RCG2COD' => $cod]),
            // Firmas, actas y reaperturas registradas (vacío si el laboratorio no lleva el registro del muestreo)
            'historial' => VeolabMuestreoAcreditado::historialRecogida([$del, $ser, $cod]),
        ] : []);
    }

    /**
     * Muestras previstas sueltas (sin recogida) del recolector ese día, agrupadas por cliente como
     * visitas deducidas, en el orden de su primera muestra.
     */
    private static function visitasSueltas(array $empleado, string $fecha, bool $conMuestras = false): array
    {
        $fechas = VeolabPlanningDates::listBetween([
            'desde' => $fecha, 'hasta' => $fecha, 'recolector_delegacion' => $empleado[0], 'recolector_codigo' => $empleado[1],
            'sin_recolector' => $empleado[1] === 0, 'recogida' => 'F', 'plazo' => 'dia',
        ], self::MAXIMO_DIA);
        $filas = self::filasFechas(array_map(fn ($f) => [$f['planificacion_delegacion'], $f['planificacion_codigo'], $f['codigo']], $fechas));
        // Y lo que tomó ese día fuera de una recogida y sin planificación (una nueva toma): va con su cliente.
        // Sin recolector no: serían todas las operaciones registradas en el laboratorio ese día
        $ops = $empleado[1] === 0 ? collect() : VeolabCollections::whereUnplanned(DB::connection('dynamic')->table('LABOPE'))
            ->where('EMP2DEL', $empleado[0])->where('EMP2COD', $empleado[1])
            ->where('OPETREC', '>=', $fecha.' 00:00:00')->where('OPETREC', '<=', $fecha.' 23:59:59')
            ->where(fn ($q) => $q->whereNull('RCG2COD')->orWhere('RCG2COD', 0))
            ->where(fn ($q) => $q->whereNull('OPEBANU')->orWhere('OPEBANU', '<>', 'T'))
            ->orderBy('OPETREC')->orderBy('OPE1COD')->limit(self::MAXIMO_DIA)
            ->get(['DEL3COD', 'OPE1SER', 'OPE1COD']);
        $filas = array_merge($filas, self::filasOperaciones($ops->map(fn ($o) => [(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD])->all()));

        return self::agruparSueltas($empleado, $fecha, $filas, $conMuestras);
    }

    /**
     * Las muestras sueltas de unos días seguidos ($fechas, Y-m-d, en orden) como visitas, igual que
     * visitasSueltas día a día pero con las mismas consultas para todos: [fecha => visitas]. Si
     * algún día pudiera pasar del máximo, se leen día a día (el máximo es de cada día).
     */
    private static function visitasSueltasDias(array $empleado, array $fechas): array
    {
        // listBetween no lee más de 2000: si se llega al tope, puede faltar algo de algún día
        $tope = min(self::MAXIMO_DIA * count($fechas), 2000);
        $previstas = VeolabPlanningDates::listBetween([
            'desde' => reset($fechas), 'hasta' => end($fechas), 'recolector_delegacion' => $empleado[0], 'recolector_codigo' => $empleado[1],
            'sin_recolector' => $empleado[1] === 0, 'recogida' => 'F', 'plazo' => 'dia',
        ], $tope);
        $ops = count($previstas) >= $tope ? null : ($empleado[1] === 0 ? collect()
            : VeolabCollections::whereUnplanned(DB::connection('dynamic')->table('LABOPE'))
                ->where('EMP2DEL', $empleado[0])->where('EMP2COD', $empleado[1])
                ->where('OPETREC', '>=', reset($fechas).' 00:00:00')->where('OPETREC', '<=', end($fechas).' 23:59:59')
                ->where(fn ($q) => $q->whereNull('RCG2COD')->orWhere('RCG2COD', 0))
                ->where(fn ($q) => $q->whereNull('OPEBANU')->orWhere('OPEBANU', '<>', 'T'))
                ->orderBy('OPETREC')->orderBy('OPE1COD')->limit($tope)
                ->get(['DEL3COD', 'OPE1SER', 'OPE1COD', 'OPETREC']));
        if ($ops === null || $ops->count() >= $tope) {
            $out = [];
            foreach ($fechas as $f) {
                $out[$f] = self::visitasSueltas($empleado, $f);
            }

            return $out;
        }

        // Claves de cada día, en el orden de la consulta y con el máximo de cada día
        $clavesFechas = array_fill_keys($fechas, []);
        foreach ($previstas as $f) {
            $dia = substr((string) $f['fecha'], 0, 10);
            if (isset($clavesFechas[$dia]) && count($clavesFechas[$dia]) < self::MAXIMO_DIA) {
                $clavesFechas[$dia][] = [$f['planificacion_delegacion'], $f['planificacion_codigo'], $f['codigo']];
            }
        }
        $clavesOps = array_fill_keys($fechas, []);
        foreach ($ops as $o) {
            $dia = substr((string) $o->OPETREC, 0, 10);
            if (isset($clavesOps[$dia]) && count($clavesOps[$dia]) < self::MAXIMO_DIA) {
                $clavesOps[$dia][] = [(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD];
            }
        }
        // Las filas de todos los días de una vez, por su id; cada fila depende solo de su clave
        $porId = [];
        foreach (array_merge(self::filasFechas(array_merge(...array_values($clavesFechas))),
            self::filasOperaciones(array_merge(...array_values($clavesOps)))) as $m) {
            $porId[$m['id']] = $m;
        }

        $out = [];
        foreach ($fechas as $f) {
            $filas = [];
            foreach ($clavesFechas[$f] as [$del, $plo, $fep]) {
                if (isset($porId[$id = self::id(['F', (string) $del, (int) $plo, (int) $fep])])) {
                    $filas[] = $porId[$id];
                }
            }
            foreach ($clavesOps[$f] as [$del, $ser, $cod]) {
                if (isset($porId[$id = self::id(['O', (string) $del, (string) $ser, (int) $cod])])) {
                    $filas[] = $porId[$id];
                }
            }
            $out[$f] = self::agruparSueltas($empleado, $f, $filas, false);
        }

        return $out;
    }

    /** Las muestras sueltas de un día agrupadas por cliente como visitas, en el orden de su primera muestra. */
    private static function agruparSueltas(array $empleado, string $fecha, array $filas, bool $conMuestras): array
    {
        $porCliente = [];
        foreach ($filas as $m) {
            $k = $m['_cliente'][0]."\x1B".$m['_cliente'][1];
            $porCliente[$k][] = $m;
        }
        $out = [];
        foreach ($porCliente as $muestras) {
            [$cliDel, $cliCod] = $muestras[0]['_cliente'];
            $muestras = array_map(fn ($m) => array_diff_key($m, ['_cliente' => 1]), $muestras);
            $out[] = [
                'id' => self::id(['C', $empleado[0], $empleado[1], $cliDel, $cliCod, $fecha]),
                'tipo' => 'cliente',
                'codigo' => null,
                'fecha' => $fecha.'T00:00:00',
                'cliente' => self::cliente($cliDel, $cliCod),
                'orden' => null,
                'llegada' => null, 'salida' => null, 'firma' => null, 'observaciones' => null,
                'resumen' => self::resumen($muestras),
                'hora' => self::horaPrevista($muestras),
                'posicion' => self::posicion($muestras),
            ] + ($conMuestras ? ['muestras' => $muestras] : []);
        }

        return $out;
    }

    /** Muestras de una recogida: sus fechas de planificación y sus operaciones no programadas. */
    private static function muestrasRecogida(string $del, string $ser, int $cod): array
    {
        $db = DB::connection('dynamic');
        $fechas = VeolabCollections::whereMember($db->table('LABFEP'), $del, $ser, $cod)->whereNotNull('FEPTINI')
            ->orderByRaw('CASE WHEN FEPNORD IS NULL THEN 1 ELSE 0 END')->orderBy('FEPNORD')->orderBy('FEPTINI')
            ->get(['PLO3DEL', 'PLO3COD', 'FEP1COD']);
        $muestras = self::filasFechas($fechas->map(fn ($f) => [(string) $f->PLO3DEL, (int) $f->PLO3COD, (int) $f->FEP1COD])->all());
        $ops = VeolabCollections::whereUnplanned(VeolabCollections::whereMember($db->table('LABOPE'), $del, $ser, $cod))
            ->orderBy('OPE1SER')->orderBy('OPE1COD')->get(['DEL3COD', 'OPE1SER', 'OPE1COD']);
        $muestras = array_merge($muestras, self::filasOperaciones($ops->map(fn ($o) => [(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD])->all()));

        return array_map(fn ($m) => array_diff_key($m, ['_cliente' => 1]), $muestras);
    }

    /**
     * Muestras de varias recogidas ([[del, ser, cod], ...]) con las mismas consultas para todas:
     * claveRecogida => muestras. Solo para el recuento (resumen): el orden de las muestras de cada
     * recogida puede no ser el de muestrasRecogida en los empates.
     */
    private static function muestrasRecogidas(array $recogidas): array
    {
        $out = [];
        foreach ($recogidas as [$del, $ser, $cod]) {
            $out[self::claveRecogida($del, $ser, $cod)] = [];
        }
        $db = DB::connection('dynamic');
        foreach (array_chunk($recogidas, 200) as $lote) {
            $deLasRecogidas = function ($q) use ($lote) {
                foreach ($lote as [$del, $ser, $cod]) {
                    $q->orWhere(fn ($w) => VeolabCollections::whereMember($w, $del, $ser, $cod));
                }
            };
            $fechas = $db->table('LABFEP')->where($deLasRecogidas)->whereNotNull('FEPTINI')
                ->get(['RCG2DEL', 'RCG2SER', 'RCG2COD', 'PLO3DEL', 'PLO3COD', 'FEP1COD']);
            $ops = VeolabCollections::whereUnplanned($db->table('LABOPE')->where($deLasRecogidas))
                ->get(['RCG2DEL', 'RCG2SER', 'RCG2COD', 'DEL3COD', 'OPE1SER', 'OPE1COD']);
            $deRecogida = [];
            foreach ($fechas as $f) {
                $deRecogida[self::id(['F', (string) $f->PLO3DEL, (int) $f->PLO3COD, (int) $f->FEP1COD])]
                    = self::claveRecogida((string) $f->RCG2DEL, (string) ($f->RCG2SER ?? ''), (int) $f->RCG2COD);
            }
            foreach ($ops as $o) {
                $deRecogida[self::id(['O', (string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD])]
                    = self::claveRecogida((string) $o->RCG2DEL, (string) ($o->RCG2SER ?? ''), (int) $o->RCG2COD);
            }
            $filas = array_merge(
                self::filasFechas($fechas->map(fn ($f) => [(string) $f->PLO3DEL, (int) $f->PLO3COD, (int) $f->FEP1COD])->all()),
                self::filasOperaciones($ops->map(fn ($o) => [(string) $o->DEL3COD, (string) $o->OPE1SER, (int) $o->OPE1COD])->all()));
            foreach ($filas as $m) {
                $clave = $deRecogida[$m['id']] ?? null;
                if ($clave !== null && isset($out[$clave])) {
                    $out[$clave][] = array_diff_key($m, ['_cliente' => 1]);
                }
            }
        }

        return $out;
    }

    /**
     * Clave de una recogida para repartir lo leído de varias. Como compara la base (MySQL, sin
     * distinguir mayúsculas ni espacios al final), y con la serie vacía igual que sin serie.
     */
    private static function claveRecogida(string $del, string $ser, int $cod): string
    {
        return mb_strtoupper(rtrim($del))."\x1B".mb_strtoupper(rtrim($ser))."\x1B".$cod;
    }

    /**
     * Fechas de planificación como muestras, en el orden dado: planificación (descripción, lugar,
     * punto, servicios), operación generada si la hay y estado.
     */
    private static function filasFechas(array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $db = DB::connection('dynamic');
        $donde = function ($q, string $a) use ($claves) {
            foreach ($claves as [$del, $plo, $fep]) {
                $q->orWhere(fn ($w) => $w->where("$a.PLO3DEL", $del)->where("$a.PLO3COD", $plo)->where("$a.FEP1COD", $fep));
            }
        };
        $filas = $db->table('LABFEP as f')
            ->join('LABPLO as p', fn ($j) => $j->on('p.DEL3COD', '=', 'f.PLO3DEL')->on('p.PLO1COD', '=', 'f.PLO3COD'))
            ->where(fn ($q) => $donde($q, 'f'))
            ->get(array_merge(VeolabPlanningDates::columns('f'), ['p.PLOCDES', 'p.PLOCLUR', 'p.PLOCREF', 'p.CLI2DEL', 'p.CLI2COD', 'p.PUM2COD']))
            ->keyBy(fn ($f) => $f->PLO3DEL."\x1B".$f->PLO3COD."\x1B".$f->FEP1COD);
        $ops = $db->table('LABOPE')->where(function ($q) use ($claves) {
            foreach ($claves as [$del, $plo, $fep]) {
                $q->orWhere(fn ($w) => $w->where('PLO2DEL', $del)->where('PLO2COD', $plo)->where('FEP2COD', $fep));
            }
        })->orderBy('OPE1COD')->get(['DEL3COD', 'OPE1SER', 'OPE1COD', 'PLO2DEL', 'PLO2COD', 'FEP2COD', 'OPENEST', 'OPEBANU', 'OPETREC', 'OPECINF'])
            ->keyBy(fn ($o) => $o->PLO2DEL."\x1B".$o->PLO2COD."\x1B".$o->FEP2COD);
        $servicios = self::serviciosPlanificaciones(array_values(array_unique(array_map(fn ($c) => $c[0]."\x1B".$c[1], $claves))));
        $puntos = self::puntos($filas->map(fn ($f) => [(string) $f->CLI2DEL, (string) $f->CLI2COD, (int) $f->PUM2COD])->values()->all());

        $out = [];
        foreach ($claves as [$del, $plo, $fep]) {
            $f = $filas[$del."\x1B".$plo."\x1B".$fep] ?? null;
            if ($f === null) {
                continue;
            }
            $op = $ops[$del."\x1B".$plo."\x1B".$fep] ?? null;
            $estado = match (true) {
                ($f->FEPCEST ?? null) === 'N' && $op === null => self::NO_TOMADA,
                $op !== null && $op->OPEBANU === 'T' => self::NO_TOMADA,
                $op !== null && ((int) $op->OPENEST >= 1 || $op->OPETREC !== null) => self::TOMADA,
                default => self::PENDIENTE,
            };
            $hora = substr((string) $f->FEPTINI, 11, 5);
            $out[] = [
                'id' => self::id(['F', (string) $del, (int) $plo, (int) $fep]),
                'tipo' => 'prevista',
                'descripcion' => trim((string) $f->PLOCDES) ?: (trim((string) $f->PLOCREF) ?: null),
                'lugar' => trim((string) $f->PLOCLUR) ?: null,
                'prevista' => substr((string) $f->FEPTINI, 0, 10),
                'hora' => $hora !== '' && $hora !== '00:00' ? $hora : null,
                'punto' => $puntos[$f->CLI2DEL."\x1B".$f->CLI2COD."\x1B".(int) $f->PUM2COD] ?? null,
                'servicios' => $servicios[$del."\x1B".$plo] ?? [],
                'estado' => $estado,
                'motivo' => $estado === self::NO_TOMADA && $op === null ? (trim((string) $f->FEPCMOT) ?: null) : null,
                'observaciones' => trim((string) ($f->FEPCOBS ?? '')) ?: null,
                'operacion' => $op === null ? null : VeolabCodes::format('LABOPE', (string) $op->OPE1COD, (string) $op->DEL3COD,
                    (string) $op->OPE1SER, (string) ($op->OPECINF ?? '')),
                '_cliente' => [(string) $f->CLI2DEL, (string) $f->CLI2COD],
            ];
        }

        return $out;
    }

    /** Operaciones no programadas de una recogida como muestras. */
    private static function filasOperaciones(array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $db = DB::connection('dynamic');
        $ops = $db->table('LABOPE')->where(function ($q) use ($claves) {
            foreach ($claves as [$del, $ser, $cod]) {
                $q->orWhere(fn ($w) => $w->where('DEL3COD', $del)->where('OPE1SER', $ser)->where('OPE1COD', $cod));
            }
        })->get(['DEL3COD', 'OPE1SER', 'OPE1COD', 'OPECDES', 'OPECREF', 'OPECLUR', 'OPENEST', 'OPEBANU', 'OPETREC', 'OPECINF',
            'CLI2DEL', 'CLI2COD', 'PUM2COD'])
            ->keyBy(fn ($o) => $o->DEL3COD."\x1B".$o->OPE1SER."\x1B".$o->OPE1COD);
        $servicios = [];
        foreach ($db->table('LABOYS as s')->leftJoin('LABSER as r', fn ($j) => $j->on('r.DEL3COD', '=', 's.SER3DEL')->on('r.SER1COD', '=', 's.SER3COD'))
            ->where(function ($q) use ($claves) {
                foreach ($claves as [$del, $ser, $cod]) {
                    $q->orWhere(fn ($w) => $w->where('s.OPE3DEL', $del)->where('s.OPE3SER', $ser)->where('s.OPE3COD', $cod));
                }
            })->orderBy('s.OYSNPOS')->get(['s.OPE3DEL', 's.OPE3SER', 's.OPE3COD', 's.SER3COD', 'r.SERCNOM']) as $s) {
            $servicios[$s->OPE3DEL."\x1B".$s->OPE3SER."\x1B".$s->OPE3COD][] = trim((string) $s->SERCNOM) ?: (string) $s->SER3COD;
        }
        $puntos = self::puntos($ops->map(fn ($o) => [(string) $o->CLI2DEL, (string) $o->CLI2COD, (int) $o->PUM2COD])->values()->all());

        $out = [];
        foreach ($claves as [$del, $ser, $cod]) {
            $o = $ops[$del."\x1B".$ser."\x1B".$cod] ?? null;
            if ($o === null) {
                continue;
            }
            $estado = match (true) {
                $o->OPEBANU === 'T' => self::NO_TOMADA,
                (int) $o->OPENEST >= 1 || $o->OPETREC !== null => self::TOMADA,
                default => self::PENDIENTE,
            };
            $out[] = [
                'id' => self::id(['O', (string) $del, (string) $ser, (int) $cod]),
                'tipo' => 'no_programada',
                'descripcion' => trim((string) $o->OPECDES) ?: (trim((string) $o->OPECREF) ?: null),
                'lugar' => trim((string) $o->OPECLUR) ?: null,
                'prevista' => null,
                'hora' => null,
                'punto' => $puntos[$o->CLI2DEL."\x1B".$o->CLI2COD."\x1B".(int) $o->PUM2COD] ?? null,
                'servicios' => $servicios[$del."\x1B".$ser."\x1B".$cod] ?? [],
                'estado' => $estado,
                'motivo' => null,
                'observaciones' => null,
                'operacion' => VeolabCodes::format('LABOPE', (string) $cod, (string) $del, (string) $ser, (string) ($o->OPECINF ?? '')),
                '_cliente' => [(string) $o->CLI2DEL, (string) $o->CLI2COD],
            ];
        }

        return $out;
    }

    /** Nombres de los servicios de cada planificación ("del\x1Bcod" => [nombres]), en su orden. */
    private static function serviciosPlanificaciones(array $planes): array
    {
        $out = [];
        if ($planes === []) {
            return $out;
        }
        $filas = DB::connection('dynamic')->table('LABPYS as s')
            ->leftJoin('LABSER as r', fn ($j) => $j->on('r.DEL3COD', '=', 's.SER3DEL')->on('r.SER1COD', '=', 's.SER3COD'))
            ->where(function ($q) use ($planes) {
                foreach ($planes as $p) {
                    [$del, $cod] = explode("\x1B", $p);
                    $q->orWhere(fn ($w) => $w->where('s.PLO3DEL', $del)->where('s.PLO3COD', (int) $cod));
                }
            })->orderBy('s.PYSNPOS')->get(['s.PLO3DEL', 's.PLO3COD', 's.SER3COD', 'r.SERCNOM']);
        foreach ($filas as $s) {
            $out[$s->PLO3DEL."\x1B".$s->PLO3COD][] = trim((string) $s->SERCNOM) ?: (string) $s->SER3COD;
        }

        return $out;
    }

    /** Puntos de muestreo ("cliDel\x1BcliCod\x1Bpunto" => {nombre, ubicacion, latitud, longitud}). */
    private static function puntos(array $claves): array
    {
        $claves = array_values(array_filter($claves, fn ($c) => $c[2] > 0));
        $out = [];
        if ($claves === []) {
            return $out;
        }
        $filas = DB::connection('dynamic')->table('LABPUM')->where(function ($q) use ($claves) {
            foreach ($claves as [$del, $cli, $pum]) {
                $q->orWhere(fn ($w) => $w->where('DEL3COD', $del)->where('CLI3COD', $cli)->where('PUM1COD', $pum));
            }
        })->get(['DEL3COD', 'CLI3COD', 'PUM1COD', 'PUMCDES', 'PUMCUBI', 'PUMCLAT', 'PUMCLON']);
        foreach ($filas as $p) {
            $out[$p->DEL3COD."\x1B".$p->CLI3COD."\x1B".(int) $p->PUM1COD] = [
                'nombre' => trim((string) $p->PUMCDES) ?: (string) $p->PUM1COD,
                'ubicacion' => trim((string) $p->PUMCUBI) ?: null,
                'latitud' => self::coordenada($p->PUMCLAT),
                'longitud' => self::coordenada($p->PUMCLON),
            ];
        }

        return $out;
    }

    /** Cliente de una visita: nombre y dirección. */
    private static function cliente(string $del, string $cod): array
    {
        static $cache = [];
        $k = DB::connection('dynamic')->getDatabaseName()."\x1B".$del."\x1B".$cod;
        if (! isset($cache[$k])) {
            // Y el teléfono y la persona de contacto, para avisar o preguntar desde la visita
            $contacto = array_values(array_filter(['CLICTEL', 'CLICMOV', 'CLICPEC'], fn ($col) => VeolabEsquema::tieneColumna('SINCLI', $col)));
            $c = $cod === '' ? null : DB::connection('dynamic')->table('SINCLI')->where('DEL3COD', $del)->where('CLI1COD', $cod)
                ->first(array_merge(['CLICNOM', 'CLICDI1', 'CLICPO1', 'CLICPR1'], $contacto));
            $cache[$k] = [
                'id'         => self::id([$del, $cod]),
                'delegacion' => $del,
                'codigo' => $cod,
                'nombre' => $c ? (trim((string) $c->CLICNOM) ?: $cod) : ($cod ?: null),
                // Dirección, población y provincia (si no es la población), para llegar
                'direccion' => $c ? (implode(', ', array_unique(array_filter(array_map(fn ($v) => trim((string) $v),
                    [$c->CLICDI1, $c->CLICPO1, $c->CLICPR1])))) ?: null) : null,
                'telefono' => $c ? (trim((string) ($c->CLICTEL ?? '')) ?: null) : null,
                'movil' => $c ? (trim((string) ($c->CLICMOV ?? '')) ?: null) : null,
                'contacto' => $c ? (trim((string) ($c->CLICPEC ?? '')) ?: null) : null,
            ];
        }

        return $cache[$k];
    }

    /** Recuento de las muestras de una visita. */
    /**
     * Dónde está la visita para el mapa: el primer punto de muestreo de sus muestras con coordenadas
     * ({latitud, longitud}), o null. Es la posición del punto, no la del muestreador (eso es GEO).
     */
    private static function posicion(array $muestras): ?array
    {
        foreach ($muestras as $m) {
            $p = $m['punto'] ?? null;
            if (isset($p['latitud'], $p['longitud'])) {
                return ['latitud' => $p['latitud'], 'longitud' => $p['longitud']];
            }
        }

        return null;
    }

    /** La primera hora prevista («09:30») de las muestras de una visita, o null si ninguna la tiene. */
    private static function horaPrevista(array $muestras): ?string
    {
        $horas = array_filter(array_map(fn ($m) => $m['hora'] ?? null, $muestras));

        return $horas ? min($horas) : null;
    }

    private static function resumen(array $muestras): array
    {
        $estados = array_count_values(array_column($muestras, 'estado'));

        return [
            'total' => count($muestras),
            'tomadas' => $estados[self::TOMADA] ?? 0,
            'no_tomadas' => $estados[self::NO_TOMADA] ?? 0,
        ];
    }

    /**
     * Fecha de planificación de una muestra prevista sobre la que puede actuar el usuario (la suya o,
     * si organiza, cualquiera), sin operación; con $anulada, la anulada; con $paraTomar, cualquiera.
     * null si no.
     */
    private static function fechaDeMuestra(array $ctx, string $id, bool $anulada = false, bool $paraTomar = false): ?object
    {
        $clave = self::claveMuestra($id);
        if ($clave === null || $clave[0] !== 'F' || ! $ctx['escribe']) {
            return null;
        }
        [, $del, $plo, $fep] = $clave;
        $db = DB::connection('dynamic');
        $f = $db->table('LABFEP as f')->join('LABPLO as p', fn ($j) => $j->on('p.DEL3COD', '=', 'f.PLO3DEL')->on('p.PLO1COD', '=', 'f.PLO3COD'))
            ->leftJoin('LABRCG as r', fn ($j) => $j->on('r.DEL3COD', '=', 'f.RCG2DEL')->on('r.RCG1SER', '=', 'f.RCG2SER')->on('r.RCG1COD', '=', 'f.RCG2COD'))
            ->where('f.PLO3DEL', $del)->where('f.PLO3COD', $plo)->where('f.FEP1COD', $fep)->whereNotNull('f.FEPTINI')
            ->first(array_merge(VeolabPlanningDates::columns('f'), ['p.EMP2DEL as PLOEMPDEL', 'p.EMP2COD as PLOEMPCOD',
                'r.EMP2DEL as RCGEMPDEL', 'r.EMP2COD as RCGEMPCOD']));
        // Para tomarla vale también la generada de antemano (se completa su operación) y la no tomada
        if ($f === null || (! $paraTomar && ($f->FEPBCOM === 'T' || (($f->FEPCEST ?? null) === 'N') !== $anulada))) {
            return null;
        }
        return self::puedeVer($ctx, self::recolectorDeFecha($f)) ? $f : null;
    }

    /** Recolector de una fecha leída por fechaDeMuestra: el de su recogida, el suyo o el de su planificación. */
    private static function recolectorDeFecha(object $f): array
    {
        return match (true) {
            (int) ($f->RCGEMPCOD ?? 0) > 0 => [(string) $f->RCGEMPDEL, (int) $f->RCGEMPCOD],
            (int) ($f->EMP2COD ?? 0) > 0 => [(string) $f->EMP2DEL, (int) $f->EMP2COD],
            default => [(string) $f->PLOEMPDEL, (int) $f->PLOEMPCOD],
        };
    }

    /** ¿Puede ver (y, con permiso de escritura, tocar) lo de ese recolector? */
    private static function puedeVer(array $ctx, array $recolector): bool
    {
        return ($ctx['organiza'] && self::deSuDelegacion($ctx, (string) $recolector[0]))
            || ($ctx['empleado'] !== null && $ctx['empleado'][0] === (string) $recolector[0]
            && $ctx['empleado'][1] === (int) $recolector[1]);
    }

    /** Lo de su delegación o lo común (''), como el resto de la web; sin delegación, todo. */
    private static function deSuDelegacion(array $ctx, string $delegacion): bool
    {
        return $ctx['delegacion'] === '' || $delegacion === '' || $delegacion === $ctx['delegacion'];
    }

    /** Recolector cuya ruta se pide: otro solo para quien organiza, y de su delegación (o común). */
    private static function recolectorPedido(array $ctx, ?string $empleadoId): ?array
    {
        if ($empleadoId !== null && $empleadoId !== '') {
            $clave = self::decodificar($empleadoId);
            if (! $ctx['organiza'] || ! is_array($clave) || count($clave) !== 2 || ! is_string($clave[0]) || ! is_int($clave[1])
                || ! self::deSuDelegacion($ctx, $clave[0])) {
                return null;
            }

            return $clave;
        }

        return $ctx['empleado'];
    }

    /** Empleado {id, nombre}. */
    private static function empleado(array $clave): array
    {
        $nombre = DB::connection('dynamic')->table('GRHEMP')->where('DEL3COD', $clave[0])->where('EMP1COD', $clave[1])->value('EMPCNOM');

        return ['id' => self::id($clave), 'nombre' => trim((string) $nombre) ?: (string) $clave[1]];
    }

    /** Empleados que pueden recoger (de alta), para elegir de quién es la ruta. */
    private static function recolectores(array $ctx): array
    {
        $q = DB::connection('dynamic')->table('GRHEMP');
        if ($ctx['delegacion'] !== '') {
            $q->whereIn('DEL3COD', ['', $ctx['delegacion']]);
        }
        if (VeolabEsquema::tieneColumna('GRHEMP', 'EMPBBAJ')) {
            $q->where(fn ($w) => $w->whereNull('EMPBBAJ')->orWhere('EMPBBAJ', '<>', 'T'));
        }

        return $q->orderBy('EMPCNOM')->limit(500)->get(['DEL3COD', 'EMP1COD', 'EMPCNOM'])
            ->map(fn ($e) => ['id' => self::id([(string) $e->DEL3COD, (int) $e->EMP1COD]), 'nombre' => trim((string) $e->EMPCNOM) ?: (string) $e->EMP1COD])
            ->all();
    }

    private static function id(array $clave): string
    {
        return VeolabWebInformes::id($clave);
    }

    private static function decodificar(string $id)
    {
        $json = base64_decode(strtr($id, '-_', '+/'), true);

        return $json === false ? null : json_decode($json, true);
    }

    /** [R, del, ser, cod] o [C, empDel, empCod, cliDel, cliCod, Y-m-d]. */
    private static function claveVisita(string $id): ?array
    {
        $c = self::decodificar($id);
        if (! is_array($c) || ! isset($c[0])) {
            return null;
        }
        if ($c[0] === 'R' && count($c) === 4 && is_string($c[1]) && is_string($c[2]) && is_int($c[3])) {
            return $c;
        }
        if ($c[0] === 'C' && count($c) === 6 && is_string($c[1]) && is_int($c[2]) && is_string($c[3]) && is_string($c[4])
            && is_string($c[5]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $c[5])) {
            return $c;
        }

        return null;
    }

    /** [F, del, plan, fecha] o [O, del, serie, código]. */
    private static function claveMuestra(string $id): ?array
    {
        $c = self::decodificar($id);
        if (! is_array($c) || count($c) !== 4) {
            return null;
        }
        if ($c[0] === 'F' && is_string($c[1]) && is_int($c[2]) && is_int($c[3])) {
            return $c;
        }
        if ($c[0] === 'O' && is_string($c[1]) && is_string($c[2]) && is_int($c[3])) {
            return $c;
        }

        return null;
    }

    private static function fecha($valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $t = strtotime((string) $valor);

        return $t === false ? null : date('Y-m-d\TH:i:s', $t);
    }

    /**
     * Coordenada como número, o null. Admite coma decimal y la letra del hemisferio que se escribe a
     * veces a mano en Veolab (40.4168N, 3.7038W): S y W la hacen negativa.
     */
    private static function coordenada($valor): ?float
    {
        $v = strtoupper(str_replace(',', '.', trim((string) $valor)));
        $signo = 1;
        if ($v !== '' && in_array(substr($v, -1), ['N', 'S', 'E', 'W', 'O'], true)) {
            $signo = in_array(substr($v, -1), ['S', 'W', 'O'], true) ? -1 : 1;
            $v = rtrim(substr($v, 0, -1));
            if (str_starts_with($v, '-')) {
                return null;        // Signo y letra a la vez: no se sabe cuál vale
            }
        }

        return is_numeric($v) ? $signo * (float) $v : null;
    }
}
