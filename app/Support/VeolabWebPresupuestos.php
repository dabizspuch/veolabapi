<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Presupuestos de Veolab Web (FACPRE con sus líneas FACLIP), con las reglas de Veolab 3
 * (Presupuestos.frm, FichaPresupuesto.frm, Exportar.bas):
 *
 *  - Módulo VEN activo y funcionalidad VEN_PRE del perfil: lectura para verlos y, si el usuario es
 *    cliente, escritura para aceptarlos o rechazarlos. El personal solo consulta.
 *  - Cliente: los de su cliente y sus subclientes (como en Informes). Personal: los de su delegación
 *    y los comunes; con clientes asociados (GRHCLI), solo los de esos clientes.
 *  - No se ven los pendientes (P, borradores del laboratorio) ni los archivados (PREBARC).
 *  - Lo que ve el cliente (situación): por responder (enviado y no vencido), vencido (enviado con
 *    PREDVEN anterior a hoy; en Veolab solo es un color), aceptado (A, y también V, que es interno),
 *    rechazado o cancelado.
 *  - Líneas como las pinta la plantilla de exportación: cantidad, precio y descuento solo con
 *    LIPBVER; el importe, con LIPBVER o en los grupos. Precios e importes, solo si el perfil no los
 *    restringe (ACCPER.PERBPRE). Las notas (PRECNOT) no salen: pueden ser internas.
 *  - PDF: el documento PDF más reciente del presupuesto en su carpeta especial de la gestión
 *    documental (DOCFAT, carpeta 15 «Presupuestos»), si la plantilla lo guardó en la base de datos.
 *  - Aceptar (orden de compra y comentario opcionales) o rechazar (motivo opcional) mientras está
 *    por responder: estado A con la fecha de aceptación de hoy o R, suceso de
 *    seguimiento comercial con el comentario (SEG_RegistrarPresupuesto), fuera la notificación de
 *    seguimiento pendiente (COM_CrearNotificacionesSeguimiento) y un mensaje del cliente al buzón
 *    del laboratorio en la Mensajería (Mensajeria.Enviar), si el módulo MEN está activo. Como al
 *    cambiar el estado desde el listado de Veolab, no deja registro de Verifactu.
 *
 * Requiere la conexión 'dynamic' apuntando a la BD del laboratorio.
 */
class VeolabWebPresupuestos
{
    public const POR_PAGINA = 25;

    /** Servicios de cada presupuesto en el listado (la web los muestra en una línea, cortada) */
    private const MAX_SERVICIOS = 12;

    /** Carpeta especial de presupuestos en la gestión documental (predef.sql). */
    private const CARPETA = 15;

    /** Tipos de línea que son grupo (Facturacion.bas, FAC_EsLineaGrupo). */
    private const GRUPOS = ['S', 'O', 'L', 'E', 'A', 'U'];

    // ------------------------------------------------------------------
    // Contexto

    /** Lo que puede hacer el usuario de Veolab (fila de ACCUSU), o null sin acceso a Presupuestos. */
    public static function contexto(object $usuario): ?array
    {
        $db = DB::connection('dynamic');
        if (! VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'VEN')) {
            return null;
        }

        $perfilDel = (string) ($usuario->PER2DEL ?? '');
        $perfilCod = (int) ($usuario->PER2COD ?? 0);
        $valor = (int) ($db->table('ACCPYF')->where('DEL3COD', $perfilDel)->where('PER3COD', $perfilCod)
            ->where('FUN3COD', 'VEN_PRE')->value('PYFNACC') ?? 0);
        $acceso = VeolabPermissions::access($valor);
        if ($acceso === null) {
            return null;
        }

        $tipo = (int) $usuario->USUNTIP;
        $cliente = $tipo === 1 ? [(string) $usuario->CLI2DEL, (string) $usuario->CLI2COD] : null;
        // Un usuario cliente sin cliente no ve nada
        if ($cliente !== null && $cliente[1] === '') {
            return null;
        }
        $perfil = $db->table('ACCPER')->where('DEL3COD', $perfilDel)->where('PER1COD', $perfilCod)->first(['PERBPRE']);

        // Personal con clientes asociados: solo los suyos (SES_ClienteAsociado)
        $asociados = null;
        if ($tipo === 0 && ($usuario->EMP2COD ?? null) !== null) {
            $lista = $db->table('GRHCLI')->where('EMP3DEL', (string) $usuario->EMP2DEL)->where('EMP3COD', (int) $usuario->EMP2COD)
                ->get(['CLI3DEL', 'CLI3COD'])->map(fn ($c) => [(string) $c->CLI3DEL, (string) $c->CLI3COD])->all();
            $asociados = $lista === [] ? null : $lista;
        }

        return [
            'tipo'       => $tipo,
            'cliente'    => $cliente,
            'clientes'   => $cliente === null ? null : VeolabWebInformes::conSubclientes($cliente),
            'asociados'  => $asociados,
            'delegacion' => (string) $usuario->DEL3COD,
            'usuario'    => [(string) $usuario->DEL3COD, (string) $usuario->USU1COD],
            'nombre'     => trim((string) ($usuario->USUCNOM ?? '')) ?: (string) $usuario->USU1COD,
            'escritura'  => $tipo === 1 && $acceso === 'E',
            'precios'    => ($perfil->PERBPRE ?? '') !== 'T',
        ];
    }

    /** ¿Ve presupuestos de varios clientes? Entonces necesita saber de cuál es cada uno. */
    public static function verCliente(array $ctx): bool
    {
        return $ctx['clientes'] === null || count($ctx['clientes']) > 1;
    }

    // ------------------------------------------------------------------
    // Consulta

    /** Presupuestos que puede ver el usuario (alias PRE): enviados o ya respondidos, sin archivar. */
    private static function presupuestos(array $ctx): Builder
    {
        $q = DB::connection('dynamic')->table('FACPRE as PRE')
            ->whereIn('PRE.PRECEST', ['E', 'A', 'V', 'R', 'C'])
            ->where(fn ($w) => $w->whereNull('PRE.PREBARC')->orWhere('PRE.PREBARC', '<>', 'T'));

        if ($ctx['clientes'] !== null) {
            self::deClientes($q, $ctx['clientes']);
        } else {
            if ($ctx['delegacion'] !== '') {
                $q->whereIn('PRE.DEL3COD', ['', $ctx['delegacion']]);
            }
            if ($ctx['asociados'] !== null) {
                self::deClientes($q, $ctx['asociados']);
            }
        }

        return $q;
    }

    private static function deClientes(Builder $q, array $clientes): void
    {
        $q->where(function ($w) use ($clientes) {
            foreach ($clientes as [$del, $cod]) {
                $w->orWhere(fn ($o) => $o->where('PRE.CLI2DEL', $del)->where('PRE.CLI2COD', $cod));
            }
        });
    }

    /** Hoy en España, a las 00:00: PREDVEN se guarda sin hora y vale hasta ese día incluido. */
    private static function hoy(): string
    {
        return now('Europe/Madrid')->format('Y-m-d').' 00:00:00';
    }

    /** Enviado y vencido. */
    private static function condicionVencido(Builder $q): void
    {
        $q->where('PRE.PRECEST', 'E')->whereNotNull('PRE.PREDVEN')->where('PRE.PREDVEN', '<', self::hoy());
    }

    /** Página del listado. Filtros: grupo (por_responder, aceptados, cerrados) y q. */
    public static function listado(array $ctx, array $filtros, int $pagina): array
    {
        $q = self::presupuestos($ctx);

        match ($filtros['grupo'] ?? '') {
            'por_responder' => $q->where('PRE.PRECEST', 'E')
                ->where(fn ($w) => $w->whereNull('PRE.PREDVEN')->orWhere('PRE.PREDVEN', '>=', self::hoy())),
            'aceptados'     => $q->whereIn('PRE.PRECEST', ['A', 'V']),
            'cerrados'      => $q->where(fn ($w) => $w->whereIn('PRE.PRECEST', ['R', 'C'])->orWhere(fn ($v) => self::condicionVencido($v))),
            default         => null,
        };

        $texto = trim((string) ($filtros['q'] ?? ''));
        if ($texto !== '') {
            $like = '%'.addcslashes($texto, '%_\\').'%';
            $q->where(function ($w) use ($like, $texto) {
                $w->where('PRE.PRECDES', 'like', $like)->orWhere('PRE.PRECADI', 'like', $like)->orWhere('PRE.PRECORC', 'like', $like)
                    // También por los servicios y técnicas que incluye
                    ->orWhereExists(fn ($e) => $e->from('FACLIP')->whereColumn('FACLIP.PRE3DEL', 'PRE.DEL3COD')
                        ->whereColumn('FACLIP.PRE3SER', 'PRE.PRE1SER')->whereColumn('FACLIP.PRE3COD', 'PRE.PRE1COD')
                        ->whereIn('FACLIP.LIPCTIP', ['S', 'O', 'T'])->where('FACLIP.LIPCDES', 'like', $like));
                // «2026/118» o «118»: el número del presupuesto
                if (preg_match('/^(?:.*\/)?(\d{1,9})$/', $texto, $m)) {
                    $w->orWhere('PRE.PRE1COD', (int) $m[1]);
                }
            });
        }

        $total = (clone $q)->count();
        $filas = self::seleccionar($q)
            ->orderByDesc('PRE.PREDFEC')->orderByDesc('PRE.PRE1COD')
            ->offset(($pagina - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA + 1)->get();
        $hayMas = $filas->count() > self::POR_PAGINA;
        $filas = $filas->take(self::POR_PAGINA);
        $servicios = self::servicios($filas->map(fn ($p) => self::clave($p))->all());

        return [
            'data' => $filas->map(fn ($p) => self::resumenFila($ctx, $p)
                + ['servicios' => $servicios[implode("	", self::clave($p))] ?? []])->values()->all(),
            'meta' => ['pagina' => $pagina, 'hay_mas' => $hayMas, 'total' => $total],
        ];
    }

    /**
     * Lo que se analiza en cada presupuesto, para el listado: los servicios y operaciones, las
     * líneas de grupo libres que no son un gasto y las técnicas sueltas (las que no van dentro de
     * un servicio u operación). Sin gastos ni suplidos; sin repetir y como mucho MAX_SERVICIOS.
     *
     * @param  list<array{0: string, 1: string, 2: int}>  $claves
     * @return array<string, list<string>>  por «delegación	serie	número»
     */
    private static function servicios(array $claves): array
    {
        if ($claves === []) {
            return [];
        }
        $filas = DB::connection('dynamic')->table('FACLIP')
            ->where(function ($w) use ($claves) {
                foreach ($claves as $c) {
                    $w->orWhere(fn ($v) => $v->where('PRE3DEL', $c[0])->where('PRE3SER', $c[1])->where('PRE3COD', $c[2]));
                }
            })
            ->orderBy('PRE3DEL')->orderBy('PRE3SER')->orderBy('PRE3COD')->orderBy('LIP1COD')
            ->get(['PRE3DEL', 'PRE3SER', 'PRE3COD', 'LIPCTIP', 'LIPCDES', 'ESC2COD']);

        $servicios = [];
        $enServicio = [];
        foreach ($filas as $l) {
            $id = $l->PRE3DEL."	".$l->PRE3SER."	".(int) $l->PRE3COD;
            $tipo = (string) ($l->LIPCTIP ?: 'D');
            if (in_array($tipo, self::GRUPOS, true)) {
                $enServicio[$id] = $tipo === 'S' || $tipo === 'O';
            }
            $cuenta = match ($tipo) {
                'S', 'O' => true,
                'L'      => (int) ($l->ESC2COD ?? 0) === 0,
                'T'      => ! ($enServicio[$id] ?? false),
                default  => false,
            };
            $texto = trim((string) ($l->LIPCDES ?? ''));
            if ($cuenta && $texto !== '' && count($servicios[$id] ?? []) < self::MAX_SERVICIOS
                && ! in_array($texto, $servicios[$id] ?? [], true)) {
                $servicios[$id][] = $texto;
            }
        }

        return $servicios;
    }

    private static function seleccionar(Builder $q): Builder
    {
        return $q->leftJoin('SINCLI as CLI', function ($j) {
            $j->on('CLI.DEL3COD', '=', 'PRE.CLI2DEL')->on('CLI.CLI1COD', '=', 'PRE.CLI2COD');
        })->select(['PRE.*', 'CLI.CLICNOM']);
    }

    private static function clave(object $p): array
    {
        return [(string) $p->DEL3COD, (string) $p->PRE1SER, (int) $p->PRE1COD];
    }

    public static function codigo(array $clave): string
    {
        return VeolabCodes::format('FACPRE', (string) $clave[2], $clave[0], $clave[1]);
    }

    private static function resumenFila(array $ctx, object $p): array
    {
        $fila = [
            'id'          => VeolabWebInformes::id(self::clave($p)),
            'codigo'      => self::codigo(self::clave($p)),
            'fecha'       => self::fecha($p->PREDFEC),
            'descripcion' => (string) ($p->PRECDES ?? ''),
            'situacion'   => self::situacion($p),
            'vencimiento' => self::fecha($p->PREDVEN),
        ];
        if (self::verCliente($ctx)) {
            $fila['cliente'] = trim((string) ($p->CLICNOM ?? '')) ?: (string) $p->CLI2COD;
        }
        if ($ctx['precios']) {
            $fila['total'] = round((float) $p->PRENTOT, 2);
        }

        return $fila;
    }

    /** Lo que ve el cliente: por_responder, vencido, aceptado (también el validado), rechazado o cancelado. */
    private static function situacion(object $p): string
    {
        return match ((string) $p->PRECEST) {
            'A', 'V' => 'aceptado',
            'R'      => 'rechazado',
            'C'      => 'cancelado',
            default  => self::vencido($p) ? 'vencido' : 'por_responder',
        };
    }

    private static function vencido(object $p): bool
    {
        $vence = self::fecha($p->PREDVEN);

        return $vence !== null && $vence < substr(self::hoy(), 0, 10);
    }

    /** El presupuesto con ese id si el usuario lo ve, o null. */
    private static function buscar(array $ctx, string $id): ?object
    {
        $clave = VeolabWebInformes::claveDeId($id);
        if ($clave === null) {
            return null;
        }

        return self::seleccionar(self::presupuestos($ctx))
            ->where('PRE.DEL3COD', $clave[0])->where('PRE.PRE1SER', $clave[1])->where('PRE.PRE1COD', $clave[2])
            ->first();
    }

    /** Ficha del presupuesto, o null si no existe o no lo ve. $solicitudes: contexto de Solicitudes o null. */
    public static function ficha(array $ctx, string $id, ?array $solicitudes): ?array
    {
        $p = self::buscar($ctx, $id);
        if (! $p) {
            return null;
        }
        $db = DB::connection('dynamic');
        $clave = self::clave($p);
        $situacion = self::situacion($p);

        $comercial = '';
        if ((int) ($p->EMP2COD ?? 0) !== 0) {
            $comercial = trim((string) $db->table('GRHEMP')->where('DEL3COD', (string) $p->EMP2DEL)
                ->where('EMP1COD', (int) $p->EMP2COD)->value('EMPCNOM'));
        }

        $ficha = self::resumenFila($ctx, $p) + [
            'estado'           => (string) $p->PRECEST,
            'adicional'        => (string) ($p->PRECADI ?? ''),
            'solicitado_por'   => (string) ($p->PRECSOL ?? ''),
            'orden_compra'     => (string) ($p->PRECORC ?? ''),
            'lugar'            => (string) ($p->PRECLUG ?? ''),
            'horario'          => (string) ($p->PRECHOR ?? ''),
            'recogida'         => (string) ($p->PRECREC ?? ''),
            'facturacion'      => (string) ($p->PRECFAC ?? ''),
            'observaciones'    => (string) ($p->PRECOBS ?? ''),
            'fecha_envio'      => self::fecha($p->PREDENT),
            'fecha_aceptacion' => self::fecha($p->PREDACE),
            'desglose'         => in_array((string) $p->PRECTID, ['S', 'T', 'O', 'N'], true) ? (string) $p->PRECTID : 'S',
            'lineas'           => self::lineas($ctx, $clave),
            'pdf'              => self::documento($clave) !== null,
            'solicitud'        => $solicitudes === null ? null : self::solicitud($solicitudes, $clave),
            'comercial'        => $comercial,
            'puede'            => ['responder' => $ctx['escritura'] && $situacion === 'por_responder'],
        ];
        if ($ctx['precios']) {
            $ficha['totales'] = self::totales($p);
        }

        return $ficha;
    }

    /**
     * Líneas como las saca la plantilla de exportación (ObtenValorCamposLineasPresupuestos): las de
     * detalle cuelgan del grupo anterior; cantidad, precio y descuento solo con LIPBVER (y sin precio ni
     * descuento en un grupo a precio cero); el importe con LIPBVER o en los grupos.
     */
    private static function lineas(array $ctx, array $clave): array
    {
        $filas = DB::connection('dynamic')->table('FACLIP')
            ->where('PRE3DEL', $clave[0])->where('PRE3SER', $clave[1])->where('PRE3COD', $clave[2])
            ->orderBy('LIP1COD')->get();

        // Como el informe del escritorio (Presupuestos.frm): las líneas de un grupo agrupado
        // (LIPBAGR = 'T', plegado en la ficha) no se muestran; solo el grupo con su importe.
        $visibles = [];
        $plegado = false;
        foreach ($filas as $l) {
            $tipo = (string) ($l->LIPCTIP ?: 'D');
            if (in_array($tipo, self::GRUPOS, true)) {
                $plegado = ($l->LIPBAGR ?? '') === 'T';
            } elseif ($plegado) {
                continue;
            }
            $visibles[] = [$tipo, $l];
        }

        $lineas = [];
        $enGrupo = false;
        foreach ($visibles as $i => [$tipo, $l]) {
            $esGrupo = in_array($tipo, self::GRUPOS, true);
            $siguiente = $visibles[$i + 1][0] ?? null;
            $conLineas = $esGrupo && $siguiente !== null && ! in_array($siguiente, self::GRUPOS, true);
            if ($esGrupo) {
                $enGrupo = true;
            }
            $ver = ($l->LIPBVER ?? '') === 'T';
            $precio = (float) $l->LIPNPRE;

            $linea = [
                'nivel'       => ! $esGrupo && $enGrupo ? 1 : 0,
                'grupo'       => $conLineas,
                // Para el icono, como la ficha del escritorio: una línea de grupo con gasto es un gasto en línea propia
                'tipo'        => $tipo === 'L' && (int) ($l->ESC2COD ?? 0) !== 0 ? 'G' : $tipo,
                'referencia'  => (string) ($l->LIPCREF ?? ''),
                'descripcion' => (string) ($l->LIPCDES ?? ''),
                'destacada'   => ($l->LIPBDES ?? '') === 'T',
            ];
            if ($ver) {
                $linea['cantidad'] = (float) $l->LIPNCAN;
            }
            if ($ctx['precios']) {
                if ($ver && ! ($esGrupo && $precio == 0.0)) {
                    $linea['precio'] = round($precio, 5);
                    if (trim((string) $l->LIPCDTO) !== '') {
                        $linea['descuento'] = trim((string) $l->LIPCDTO);
                    }
                }
                if ($ver || $esGrupo) {
                    $linea['importe'] = round((float) $l->LIPNTOT, 2);
                }
            }
            $lineas[] = $linea;
        }

        return $lineas;
    }

    /** Totales (CalcularTotalesPresupuesto): el impuesto 2 es una retención y resta. */
    private static function totales(object $p): array
    {
        $impuestos = [];
        foreach ([1 => 1, 2 => -1] as $n => $signo) {
            $nombre = trim((string) ($p->{"PRECTI{$n}"} ?? ''));
            $valor = trim((string) ($p->{"PRECII{$n}"} ?? ''));
            $importe = round((float) ($p->{"PRENVI{$n}"} ?? 0), 2);
            if ($nombre !== '' || $valor !== '' || $importe != 0.0) {
                $impuestos[] = ['nombre' => $nombre, 'valor' => $valor, 'importe' => $signo * $importe];
            }
        }

        return [
            'subtotal'  => round((float) $p->PRENSUB, 2),
            'descuento' => trim((string) ($p->PRECDTO ?? '')),
            'base'      => round((float) $p->PRENBAS, 2),
            'impuestos' => $impuestos,
            'suplidos'  => round((float) $p->PRENSUP, 2),
            'total'     => round((float) $p->PRENTOT, 2),
        ];
    }

    /** Solicitud de la que sale (LABSOL.PRE2*), si el usuario la puede ver en Solicitudes. */
    private static function solicitud(array $solicitudes, array $clave): ?array
    {
        $q = DB::connection('dynamic')->table('LABSOL')
            ->where('PRE2DEL', $clave[0])->where('PRE2SER', $clave[1])->where('PRE2COD', $clave[2]);
        $clientes = $solicitudes['clientes'] ?? $solicitudes['asociados'] ?? null;
        if ($clientes !== null) {
            $q->where(function ($w) use ($clientes) {
                foreach ($clientes as [$del, $cod]) {
                    $w->orWhere(fn ($o) => $o->where('CLI2DEL', $del)->where('CLI2COD', $cod));
                }
            });
        }
        $s = $q->orderBy('SOL1COD')->first(['DEL3COD', 'SOL1SER', 'SOL1COD']);
        if (! $s) {
            return null;
        }
        $claveSol = [(string) $s->DEL3COD, (string) $s->SOL1SER, (int) $s->SOL1COD];

        return [
            'id'     => VeolabWebInformes::id($claveSol),
            'codigo' => VeolabCodes::format('LABSOL', (string) $claveSol[2], $claveSol[0], $claveSol[1]),
        ];
    }

    /** PDF del presupuesto (fila de DOCFAT) si el usuario lo ve, o null. */
    public static function pdf(array $ctx, string $id): ?object
    {
        $p = self::buscar($ctx, $id);

        return $p ? self::documento(self::clave($p)) : null;
    }

    /** El PDF más reciente del presupuesto en la carpeta de presupuestos. */
    private static function documento(array $clave): ?object
    {
        return DB::connection('dynamic')->table('DOCFAT')
            ->where('DIR2DEL', '')->where('DIR2COD', self::CARPETA)
            ->where('DEL3COD', $clave[0])->where('PRE2SER', $clave[1])->where('PRE2COD', $clave[2])
            ->whereRaw('LOWER(FATCTIP) = ?', ['pdf'])
            ->orderByDesc('FAT1COD')
            ->first(['DEL3COD', 'FAT1COD', 'FATCNOM', 'FATCNOC', 'FATCTIP', 'FATBZIP', 'VER2COD']);
    }

    // ------------------------------------------------------------------
    // Responder

    /** Acepta el presupuesto. False si no existe o no lo ve. */
    public static function aceptar(Request $request, array $ctx, string $id, string $ordenCompra, string $comentario): bool
    {
        return self::responder($request, $ctx, $id, 'A', mb_substr(trim($ordenCompra), 0, 20), mb_substr(trim($comentario), 0, 2000));
    }

    /** Rechaza el presupuesto. False si no existe o no lo ve. */
    public static function rechazar(Request $request, array $ctx, string $id, string $motivo): bool
    {
        return self::responder($request, $ctx, $id, 'R', '', mb_substr(trim($motivo), 0, 2000));
    }

    private static function responder(Request $request, array $ctx, string $id, string $estado, string $ordenCompra, string $texto): bool
    {
        $p = self::buscar($ctx, $id);
        if (! $p) {
            return false;
        }
        $clave = self::clave($p);

        DB::connection('dynamic')->transaction(function () use ($request, $ctx, $clave, $estado, $ordenCompra, $texto) {
            $db = DB::connection('dynamic');
            $donde = fn () => $db->table('FACPRE')->where('DEL3COD', $clave[0])->where('PRE1SER', $clave[1])->where('PRE1COD', $clave[2]);
            $actual = $donde()->lockForUpdate()->first();
            if (! $actual || (string) $actual->PRECEST !== 'E') {
                throw new BusinessRuleException('El presupuesto ya está respondido', 'yaRespondido');
            }
            if (self::vencido($actual)) {
                throw new BusinessRuleException('El presupuesto ha vencido: pide al laboratorio que lo renueve', 'vencido');
            }

            $cambios = ['PRECEST' => $estado];
            if ($estado === 'A') {
                // El cliente acepta ahora: hoy, aunque quedara la fecha de una aceptación anterior que el
                // laboratorio deshizo (en Veolab, ActualizarFechasEstado la conserva, pero quien cambia el estado la ve)
                $cambios['PREDACE'] = self::hoy();
                if ($ordenCompra !== '') {
                    $cambios['PRECORC'] = $ordenCompra;
                }
            }
            $donde()->update($cambios);

            $fila = self::codigo($clave);
            VeolabWebRegistro::suceso($request, VeolabAudit::MODIFICACION_FILA, 'FACPRE', $fila);
            $anteriores = ['PRECEST' => (string) $actual->PRECEST, 'PREDACE' => $actual->PREDACE, 'PRECORC' => (string) ($actual->PRECORC ?? '')];
            foreach ($cambios as $columna => $valor) {
                VeolabWebRegistro::suceso($request, VeolabAudit::MODIFICACION_CAMPO, 'FACPRE', $fila, 'FACPRE'.$columna,
                    VeolabAudit::value($valor), VeolabAudit::value($anteriores[$columna]));
            }

            VeolabFollowUp::budget($clave[0], $clave[1], $clave[2], $estado, $texto, $ctx['nombre']);
            self::quitarSeguimiento($clave);
            VeolabMessages::fromCustomer($ctx['usuario'][0], $ctx['usuario'][1], self::mensaje($fila, $estado, $ordenCompra, $texto));
        });

        return true;
    }

    /** COM_CrearNotificacionesSeguimiento con un estado que no es P ni E: fuera la notificación de seguimiento y sus avisos. */
    private static function quitarSeguimiento(array $clave): void
    {
        $db = DB::connection('dynamic');
        if (! Schema::connection('dynamic')->hasColumn('ACCNOT', 'PRE2COD')) {
            return;
        }
        $notificaciones = $db->table('ACCNOT')->where('NOTCTIP', 'P')
            ->where('PRE2DEL', $clave[0])->where('PRE2SER', $clave[1])->where('PRE2COD', $clave[2])
            ->get(['DEL3COD', 'NOT1COD']);
        foreach ($notificaciones as $n) {
            $db->table('ACCAVI')->where('AVICTIP', 'N')->where('NOT2DEL', $n->DEL3COD)->where('NOT2COD', $n->NOT1COD)->delete();
            $db->table('ACCNOT')->where('DEL3COD', $n->DEL3COD)->where('NOT1COD', $n->NOT1COD)->delete();
        }
    }

    /** Mensaje del cliente al laboratorio (en español, como los textos automáticos de la API). */
    private static function mensaje(string $codigo, string $estado, string $ordenCompra, string $texto): string
    {
        $partes = [$estado === 'A'
            ? "He aceptado el presupuesto {$codigo} desde Veolab Web."
            : "He rechazado el presupuesto {$codigo} desde Veolab Web."];
        if ($ordenCompra !== '') {
            $partes[] = "Orden de compra: {$ordenCompra}.";
        }
        if ($texto !== '') {
            $partes[] = ($estado === 'A' ? 'Comentario: ' : 'Motivo: ').$texto;
        }

        return implode("\n", $partes);
    }

    private static function fecha($valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return substr((string) $valor, 0, 10);
    }
}
