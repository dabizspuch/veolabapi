<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use App\Models\WebUsuario;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Mensajes de Veolab Web: la conversación de un usuario cliente con el laboratorio, sobre la
 * mensajería de Veolab 3 (MENMEN tipo C, Mensajeria.frm), sin tablas propias:
 *
 *  - Solo usuarios cliente (con cliente), con el módulo MEN activo y licenciado, Veolab 3 o posterior
 *    (antes no hay buzón de clientes) y la funcionalidad MEN_MEN en su perfil: lectura para leer,
 *    escritura para escribir. Sin mensajería no hay alternativa por correo (decisión de producto).
 *  - Sus mensajes van al buzón del laboratorio (destino vacío) y avisan (ACCAVI tipo M) a los
 *    empleados que atienden a clientes (VeolabMessages); los del laboratorio le llegan con destino él.
 *  - Cada mensaje puede tratar de una operación (su informe), una solicitud o una factura que el usuario
 *    ve (MENMEN.OPE2*, SOL2* y FAC2*, Veolab 3.1; antes, sin referencias). La mensajería de Veolab lo
 *    muestra con enlace a la ficha y la respuesta hereda la referencia.
 *  - Al abrir la conversación, los mensajes del laboratorio quedan leídos por él (MENTLEI, USL2*), como
 *    al abrirla en Veolab, y sus avisos de la campana también.
 *
 * Requiere la conexión 'dynamic' apuntando a la BD del laboratorio.
 */
class VeolabWebMensajes
{
    public const POR_PAGINA = 50;

    /** Largo máximo de un mensaje (MENCDES es text; la ventana de Veolab no tiene límite). */
    public const MAX_TEXTO = 4000;

    public const TIPOS = ['informe', 'solicitud', 'factura'];

    // ------------------------------------------------------------------
    // Contexto

    /** Lo que puede hacer el usuario de Veolab (fila de ACCUSU), o null sin acceso a los mensajes. */
    public static function contexto(object $usuario): ?array
    {
        if ((int) $usuario->USUNTIP !== 1 || trim((string) ($usuario->CLI2COD ?? '')) === '') {
            return null;
        }
        if (! VeolabMessages::customerDeskAvailable()) {
            return null;
        }
        $valor = (int) (DB::connection('dynamic')->table('ACCPYF')->where('DEL3COD', (string) ($usuario->PER2DEL ?? ''))
            ->where('PER3COD', (int) ($usuario->PER2COD ?? 0))->where('FUN3COD', 'MEN_MEN')->value('PYFNACC') ?? 0);
        $acceso = VeolabPermissions::access($valor);
        if ($acceso === null) {
            return null;
        }

        return [
            'usuario'     => [(string) $usuario->DEL3COD, (string) $usuario->USU1COD],
            'escritura'   => $acceso === 'E',
            'referencias' => self::conReferencias(),
            'fila'        => $usuario,
        ];
    }

    /** ¿Lleva MENMEN las referencias a operación, solicitud y factura (Veolab 3.1)? */
    public static function conReferencias(): bool
    {
        return VeolabEsquema::tieneColumna('MENMEN', 'OPE2COD') && VeolabEsquema::tieneColumna('MENMEN', 'SOL2COD')
            && VeolabEsquema::tieneColumna('MENMEN', 'FAC2COD');
    }

    /** Para los tests: olvida lo que se sabe del esquema. */
    public static function reiniciar(): void
    {
        VeolabEsquema::olvidar();
    }

    // ------------------------------------------------------------------
    // Conversación

    /** Los mensajes del usuario con el laboratorio (alias M), con el nombre de quien escribe. */
    private static function mensajes(array $ctx): Builder
    {
        [$del, $cod] = $ctx['usuario'];
        $q = DB::connection('dynamic')->table('MENMEN as M')
            ->leftJoin('ACCUSU as ORI', function ($j) {
                $j->on('ORI.DEL3COD', '=', 'M.USO2DEL')->on('ORI.USU1COD', '=', 'M.USO2COD');
            })
            ->where(function ($w) use ($del, $cod) {
                $w->where(fn ($o) => $o->where('M.USO2DEL', $del)->where('M.USO2COD', $cod))
                    ->orWhere(fn ($o) => $o->where('M.USD2DEL', $del)->where('M.USD2COD', $cod));
            });
        $campos = ['M.DEL3COD', 'M.MEN1COD', 'M.MENCDES', 'M.MENTENV', 'M.MENTLEI', 'M.USO2DEL', 'M.USO2COD', 'ORI.USUCNOM as AUTOR'];
        if ($ctx['referencias']) {
            // Para saber si lo ligado sigue existiendo
            $q->leftJoin('LABOPE as OPE', function ($j) {
                $j->on('OPE.DEL3COD', '=', 'M.OPE2DEL')->on('OPE.OPE1SER', '=', 'M.OPE2SER')->on('OPE.OPE1COD', '=', 'M.OPE2COD');
            })->leftJoin('LABSOL as SOL', function ($j) {
                $j->on('SOL.DEL3COD', '=', 'M.SOL2DEL')->on('SOL.SOL1SER', '=', 'M.SOL2SER')->on('SOL.SOL1COD', '=', 'M.SOL2COD');
            })->leftJoin('FACFAC as FAC', function ($j) {
                $j->on('FAC.DEL3COD', '=', 'M.FAC2DEL')->on('FAC.FAC1SER', '=', 'M.FAC2SER')->on('FAC.FAC1COD', '=', 'M.FAC2COD');
            });
            array_push($campos, 'M.OPE2DEL', 'M.OPE2SER', 'M.OPE2COD', 'M.SOL2DEL', 'M.SOL2SER', 'M.SOL2COD',
                'M.FAC2DEL', 'M.FAC2SER', 'M.FAC2COD', 'OPE.OPE1COD as EXIOPE', 'SOL.SOL1COD as EXISOL', 'FAC.FAC1COD as EXIFAC');
        }

        return $q->select($campos);
    }

    /**
     * Una página de la conversación, en orden cronológico: la más reciente o, con $antes (id de un
     * mensaje), la anterior a ese mensaje. Por cursor y no por número de página: un mensaje nuevo no
     * desplaza las páginas antiguas (saldrían repetidos). $pagina: la forma antigua, para la web que
     * aún no se haya actualizado. La más reciente deja leídos los mensajes del laboratorio y sus
     * avisos, salvo $marcar falso (una petición que llega desde otra web).
     */
    public static function conversacion(array $ctx, int $pagina, ?WebUsuario $cuenta = null, ?string $antes = null, bool $marcar = true): array
    {
        if ($pagina === 1 && $antes === null && $marcar) {
            self::marcarLeidos($ctx, $cuenta);
        }
        $q = self::mensajes($ctx)->orderByDesc('M.MENTENV')->orderByDesc('M.MEN1COD')->limit(self::POR_PAGINA + 1);
        if ($antes !== null) {
            // El id de un mensaje es [delegación, código] (mensaje())
            $json = base64_decode(strtr($antes, '-_', '+/'), true);
            $clave = $json === false ? null : json_decode($json, true);
            $tope = ! is_array($clave) || count($clave) !== 2 || ! is_string($clave[0] ?? null) || ! is_int($clave[1] ?? null) ? null
                : self::mensajes($ctx)->where('M.DEL3COD', $clave[0])->where('M.MEN1COD', $clave[1])->first();
            if ($tope === null) {
                return ['data' => [], 'hay_mas' => false, 'escritura' => $ctx['escritura'], 'referencias' => $ctx['referencias']];
            }
            $q->where(function ($w) use ($tope) {
                $w->where('M.MENTENV', '<', $tope->MENTENV)
                    ->orWhere(fn ($o) => $o->where('M.MENTENV', $tope->MENTENV)->where('M.MEN1COD', '<', $tope->MEN1COD));
            });
        } else {
            $q->offset(($pagina - 1) * self::POR_PAGINA);
        }
        $filas = $q->get();
        $hayMas = $filas->count() > self::POR_PAGINA;
        $visibles = [];

        return [
            'data'        => $filas->take(self::POR_PAGINA)->reverse()->values()
                ->map(fn ($m) => self::mensaje($ctx, $m, $visibles))->all(),
            'hay_mas'     => $hayMas,
            'escritura'   => $ctx['escritura'],
            'referencias' => $ctx['referencias'],
        ];
    }

    /** Un mensaje para la web. $visibles: caché de qué referencias puede abrir el usuario. */
    private static function mensaje(array $ctx, object $m, array &$visibles): array
    {
        $propio = (string) $m->USO2DEL === $ctx['usuario'][0] && (string) $m->USO2COD === $ctx['usuario'][1];

        return [
            'id'         => VeolabWebInformes::id([(string) $m->DEL3COD, (int) $m->MEN1COD]),
            'texto'      => (string) $m->MENCDES,
            'fecha'      => self::iso($m->MENTENV),
            'propio'     => $propio,
            // Quién del laboratorio escribe (sus mensajes) y si el laboratorio ha leído los del usuario
            'autor'      => $propio ? null : (trim((string) ($m->AUTOR ?? '')) ?: null),
            'leido'      => $propio ? self::iso($m->MENTLEI) : null,
            'referencia' => $ctx['referencias'] ? self::referencia($ctx, $m, $visibles) : null,
        ];
    }

    /** La operación, solicitud o factura del mensaje: tipo, id de la web, código y si se puede abrir. */
    private static function referencia(array $ctx, object $m, array &$visibles): ?array
    {
        [$tipo, $tabla, $clave, $existe] = match (true) {
            $m->OPE2COD !== null => ['informe', 'LABOPE', [(string) $m->OPE2DEL, (string) $m->OPE2SER, (int) $m->OPE2COD], $m->EXIOPE !== null],
            $m->SOL2COD !== null => ['solicitud', 'LABSOL', [(string) $m->SOL2DEL, (string) $m->SOL2SER, (int) $m->SOL2COD], $m->EXISOL !== null],
            $m->FAC2COD !== null => ['factura', 'FACFAC', [(string) $m->FAC2DEL, (string) $m->FAC2SER, (int) $m->FAC2COD], $m->EXIFAC !== null],
            default              => [null, null, null, false],
        };
        if ($tipo === null) {
            return null;
        }
        $id = VeolabWebInformes::id($clave);
        // Se enlaza solo si el usuario la ve ahora (su perfil puede haber cambiado desde que escribió)
        if ($existe && ! isset($visibles[$tipo.$id])) {
            $ve = self::visible($ctx, $tipo, $id, $visibles);
            $visibles[$tipo.$id] = $ve;
        }
        $enlace = $existe && $visibles[$tipo.$id];

        return [
            'tipo'    => $tipo,
            'id'      => $id,
            // Ni el código de lo que ya no ve (un mensaje del laboratorio puede ligar algo ajeno)
            'codigo'  => $enlace ? VeolabCodes::format($tabla, (string) $clave[2], $clave[0], $clave[1]) : null,
            'existe'  => $existe,
            'enlace'  => $enlace,
        ];
    }

    /**
     * ¿Ve el usuario esa operación, solicitud o factura? $memoria: donde recordar el contexto de cada
     * módulo entre llamadas de la misma petición (una página tiene hasta 50 referencias).
     */
    public static function visible(array $ctx, string $tipo, string $id, ?array &$memoria = null): bool
    {
        $usuario = $ctx['fila'];
        $calcular = fn () => match ($tipo) {
            'informe'   => VeolabWebInformes::contexto($usuario),
            'solicitud' => VeolabWebSolicitudes::contexto($usuario),
            'factura'   => VeolabWebFacturas::contexto($usuario),
            default     => null,
        };
        if ($memoria === null) {
            $modulo = $calcular();
        } else {
            $memoria['modulo:'.$tipo] ??= ['valor' => $calcular()];
            $modulo = $memoria['modulo:'.$tipo]['valor'];
        }
        if ($modulo === null) {
            return false;
        }

        return match ($tipo) {
            'informe'   => VeolabWebInformes::operacionVisible($modulo, $id),
            'solicitud' => VeolabWebSolicitudes::visible($modulo, $id),
            'factura'   => VeolabWebFacturas::visible($modulo, $id),
        };
    }

    // ------------------------------------------------------------------
    // Envío y lectura

    /**
     * Envía un mensaje al laboratorio, opcionalmente sobre algo que el usuario ve ($referencia: tipo e
     * id de la web). Devuelve el mensaje como lo da la conversación, o un error de negocio.
     */
    public static function enviar(array $ctx, string $texto, ?array $referencia): array
    {
        $columnas = [];
        if ($referencia !== null) {
            if (! $ctx['referencias']) {
                throw new BusinessRuleException('La versión de Veolab del laboratorio no admite mensajes sobre un informe, una solicitud o una factura', 'mensajes_sin_referencias');
            }
            $clave = VeolabWebInformes::claveDeId((string) $referencia['id']);
            if ($clave === null || ! self::visible($ctx, (string) $referencia['tipo'], (string) $referencia['id'])) {
                throw new BusinessRuleException('No se encuentra aquello sobre lo que escribes', 'mensajes_referencia');
            }
            $prefijo = ['informe' => 'OPE', 'solicitud' => 'SOL', 'factura' => 'FAC'][$referencia['tipo']];
            $columnas = ["{$prefijo}2DEL" => $clave[0], "{$prefijo}2SER" => $clave[1], "{$prefijo}2COD" => $clave[2]];
        }

        [$del, $cod] = $ctx['usuario'];
        $codigo = DB::connection('dynamic')->transaction(fn () => VeolabMessages::fromCustomer($del, $cod, $texto, $columnas));
        abort_if($codigo === null, 403, 'La mensajería no está disponible');

        $visibles = [];

        return self::mensaje($ctx, self::mensajes($ctx)->where('M.DEL3COD', $del)->where('M.MEN1COD', $codigo)->first(), $visibles);
    }

    /**
     * Los mensajes del laboratorio quedan leídos por el usuario, como al abrir la conversación en Veolab;
     * se quitan sus avisos de Veolab (ACCAVI, que solo usa el escritorio) y los de la campana.
     */
    public static function marcarLeidos(array $ctx, ?WebUsuario $cuenta): void
    {
        [$del, $cod] = $ctx['usuario'];
        $db = DB::connection('dynamic');
        $pendientes = self::delLaboratorioSinLeer($ctx);
        if ((clone $pendientes)->exists()) {
            $ahora = (string) $db->selectOne('SELECT CURRENT_TIMESTAMP AS n')->n;
            $pendientes->update(['MENTLEI' => $ahora, 'USL2DEL' => $del, 'USL2COD' => $cod]);
            $db->table('ACCAVI')->where('AVICTIP', 'M')->where('USU2DEL', $del)->where('USU2COD', $cod)->delete();
        }
        $cuenta?->avisos()->where('tipo', 'mensaje')->whereNull('leido')->update(['leido' => now()]);
    }

    /** Mensajes del laboratorio al usuario sin leer. */
    private static function delLaboratorioSinLeer(array $ctx): Builder
    {
        [$del, $cod] = $ctx['usuario'];

        return DB::connection('dynamic')->table('MENMEN')->where('USD2DEL', $del)->where('USD2COD', $cod)->whereNull('MENTLEI');
    }

    /**
     * Mensajes del laboratorio sin leer de los últimos $dias, para los avisos (VeolabWebAvisos): id,
     * fecha (de la BD), autor y la referencia (tipo y código) si la tienen.
     */
    public static function paraAvisar(array $ctx, int $dias): array
    {
        [$del, $cod] = $ctx['usuario'];
        $desde = now('Europe/Madrid')->subDays($dias)->format('Y-m-d H:i:s');
        $visibles = [];

        return self::mensajes($ctx)->where('M.USD2DEL', $del)->where('M.USD2COD', $cod)->whereNull('M.MENTLEI')
            ->where('M.MENTENV', '>=', $desde)->orderByDesc('M.MENTENV')->orderByDesc('M.MEN1COD')->limit(50)->get()
            ->map(function ($m) use ($ctx, &$visibles) {
                $datos = self::mensaje($ctx, $m, $visibles);

                return [
                    'mensaje'    => $datos['id'],
                    'fecha'      => substr((string) $m->MENTENV, 0, 19),
                    'autor'      => $datos['autor'],
                    'referencia' => $datos['referencia'] === null ? null
                        : ['tipo' => $datos['referencia']['tipo'], 'codigo' => $datos['referencia']['codigo']],
                ];
            })->all();
    }

    /**
     * Fecha y hora de la BD (hora de España) en ISO con su desfase (2026-12-10T09:30:00+01:00), o null:
     * así se ve bien desde otra zona horaria (Canarias, alguien de viaje).
     */
    private static function iso(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return CarbonImmutable::parse(substr((string) $valor, 0, 19), 'Europe/Madrid')->toIso8601String();
    }
}
