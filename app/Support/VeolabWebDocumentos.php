<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Documentos de Veolab Web: las carpetas de la gestión documental que el laboratorio comparte, de
 * solo consulta, con las mismas reglas que el Explorador de documentos de Veolab 3
 * (Documentos.bas, Explorador.frm y ControlDocumentos.bas):
 *
 *  - Módulo DOC activo y funcionalidad DOC_EXP del perfil (lectura basta). Nunca los WEB_* del
 *    portal antiguo.
 *  - Carpetas de la delegación del usuario o comunes (todas si el usuario no tiene delegación), sin
 *    las de planificación, y las especiales solo si el perfil tiene el privilegio de ese apartado
 *    (y el módulo, en las de Calidad, solicitudes y recogidas): DOC_CondicionCarpetasVisibles.
 *  - Modo de compartir (DOCDIR.DIRCCOM), DOC_CarpetaCompartida: U todos; E empleados; C empleados y
 *    clientes; O empleados y «otros»; P solo los perfiles de la carpeta (DOCDYP), también empleados.
 *    Una carpeta común (ZZZDIR) de la raíz sin modo es solo para empleados; una especial de la raíz
 *    sin modo, para quien tenga el privilegio del apartado. Una subcarpeta sin modo no se comparte.
 *  - Una subcarpeta solo se ve si se ve su carpeta superior (el árbol de Veolab 3 la descarta).
 *  - El especial 3 de DOC_EXP ve todas las carpetas y la versión principal de todo.
 *  - Un cliente no ve los documentos vinculados a fichas de otro cliente: su ficha, operaciones,
 *    informes (sin los históricos), facturas, contratos y presupuestos tienen que ser suyos (o de
 *    sus subclientes, como en el resto de Veolab Web), y los mismos que ve en esos apartados: ni
 *    informes no visibles o sustituidos, ni presupuestos sin enviar o archivados, ni facturas en borrador.
 *  - Documentos controlados (módulo Calidad), DCT_VersionAAbrir: quien solo consulta ve la edición
 *    aprobada; quien lo elabora, puede aprobar o ve todas las versiones, la principal; uno nunca
 *    aprobado (borrador), la principal para todos. Los obsoletos no salen.
 *  - Accesos directos: se entrega su destino, con estas mismas reglas (y fuera si está en la
 *    papelera).
 *  - Ver en el navegador solo PDF e imágenes; el resto se descarga (un HTML o un SVG abierto en
 *    veolab.es podría ejecutar código).
 *
 * Requiere la conexión 'dynamic' apuntando a la BD del laboratorio.
 */
class VeolabWebDocumentos
{
    /** Resultados de una búsqueda en todas las carpetas */
    public const MAX_BUSQUEDA = 200;

    /** Documentos de una carpeta (protección: una carpeta normal tiene muchos menos) */
    public const MAX_CARPETA = 2000;

    /** Documentos que se preparan juntos, con las mismas consultas (accesos directos y versiones) */
    private const LOTE = 200;

    /** Carpetas especiales que nunca salen (DOC_CondicionCarpetasVisibles). */
    private const EXCLUIDAS = ['PLAPLA'];

    /**
     * Carpetas especiales que salen si el perfil tiene alguna de esas funcionalidades y, si se
     * indica, el módulo está activo (DOC_CondicionCarpetasVisibles). Las demás no dependen de
     * ningún privilegio.
     */
    private const ESPECIALES = [
        'SINPRO' => [['FIC_PRO', 'ALM_PRO']],
        'SINCLI' => [['FIC_CLI', 'VEN_CLI']],
        'LABTEC' => [['FIC_TEC']],
        'LABEQU' => [['LAB_EQU', 'FIC_EQU']],
        'GRHEMP' => [['GRH_EMP']],
        'LABOPE' => [['LAB_REC', 'LAB_OPE', 'LAB_RES']],
        'LABORD' => [['LAB_ORD']],
        'LABINF' => [['LAB_INF']],
        'LABLOT' => [['LAB_LOT']],
        'AGEAGE' => [['AGE_CAL']],
        'LABPLO' => [['LAB_PLA']],
        'FACCON' => [['FAC_CON']],
        'FACPRE' => [['VEN_PRE']],
        'FACFAC' => [['FAC_FAC']],
        'ALMSEL' => [['ALM_INV']],
        'ALMPRD' => [['ALM_INV']],
        'ALMPRE' => [['ALM_PRE']],
        'ALMPED' => [['ALM_COM']],
        'ALMALB' => [['ALM_ENT']],
        'CALINC' => [['CAL_INC'], 'CAL'],
        'LABSOL' => [['LAB_SOL'], 'SOL'],
        'CALEAP' => [['CAL_EAP'], 'CAL'],
        'CALAUI' => [['CAL_AUI'], 'CAL'],
        'CALRDI' => [['CAL_RDI'], 'CAL'],
        'LABRCG' => [['LAB_PLA'], 'PLA'],
        'GRHPAF' => [['GRH_PAF']],
        'LABCDC' => [['LAB_CDC']],
    ];

    /** Carpeta normal, creada por el usuario. */
    private const GENERAL = 'ZZZDIR';

    /** Tipos que se pueden ver en el navegador sin riesgo. */
    private const VISIBLES = ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp'];

    // ------------------------------------------------------------------
    // Contexto

    /** Lo que puede ver el usuario de Veolab (fila de ACCUSU), o null sin acceso a Documentos. */
    public static function contexto(object $usuario): ?array
    {
        $db = DB::connection('dynamic');
        if (! VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'DOC')) {
            return null;
        }

        $perfil = [(string) ($usuario->PER2DEL ?? ''), (int) ($usuario->PER2COD ?? 0)];
        $permisos = $usuario->PER2COD === null ? [] : VeolabPermissions::values($perfil[0], $perfil[1]);
        if (VeolabPermissions::access($permisos['DOC_EXP'] ?? 0) === null) {
            return null;
        }

        $tipo = (int) $usuario->USUNTIP;
        $cliente = $tipo === 1 ? [(string) $usuario->CLI2DEL, (string) $usuario->CLI2COD] : null;
        // Un usuario cliente sin cliente no ve nada
        if ($cliente !== null && $cliente[1] === '') {
            return null;
        }

        // SES_ObtenAcceso(fun, especial): (acceso And especial) = especial
        $especial = fn (string $fun, int $n) => VeolabPermissions::access((int) ($permisos[$fun] ?? 0)) !== null
            && ((int) $permisos[$fun] & (VeolabPermissions::ESPECIAL1 << ($n - 1))) !== 0;
        $empleado = (int) ($usuario->EMP2COD ?? 0);
        $estados = $cliente === null ? null : $db->table('ACCPER')->where('DEL3COD', $perfil[0])->where('PER1COD', $perfil[1])
            ->first(['PERNESD', 'PERNESH']);

        return [
            'tipo'       => $tipo,
            'clientes'   => $cliente === null ? null : VeolabWebInformes::conSubclientes($cliente),
            'perfil'     => $perfil,
            // Estados de operación que ve en Informes (PERNESD/PERNESH y especial 6 de LAB_INF)
            'estados'    => VeolabWebInformes::rangoEstados([
                'estado_desde' => (int) ($estados->PERNESD ?? 0),
                'estado_hasta' => (int) ($estados->PERNESH ?? 0),
                'especiales'   => (int) ($permisos['LAB_INF'] ?? 0),
            ]),
            'funciones'  => array_keys(array_filter($permisos, fn ($v) => VeolabPermissions::access((int) $v) !== null)),
            'delegacion' => (string) $usuario->DEL3COD,
            // Especial 3 de DOC_EXP: todas las carpetas y todas las versiones (DOC_VerTodasCarpetas)
            'todas'      => $especial('DOC_EXP', 3),
            // Para DCT_VersionAAbrir (VeolabDocumentControl::versionToOpen)
            'control'    => [
                'empleado'        => $empleado !== 0 ? [(string) ($usuario->EMP2DEL ?? ''), $empleado] : null,
                'aprobar'         => $especial(VeolabDocumentControl::FUNCTIONALITY, 1),
                'todas_versiones' => $especial('DOC_EXP', 3),
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Carpetas

    /**
     * Carpetas que ve el usuario, por nombre: [clave "del\x1Bcod" => fila]. Como el árbol del
     * Explorador de Veolab 3: las de la raíz según su modo efectivo y las demás si están
     * compartidas con el usuario y se ve su carpeta superior.
     */
    public static function carpetasVisibles(array $ctx): array
    {
        $db = DB::connection('dynamic');
        $consulta = $db->table('DOCDIR')->where('DIR1COD', '<>', 0)->orderBy('DIRCNOM');
        if ($ctx['delegacion'] !== '') {
            $consulta->where(fn ($q) => $q->where('DEL3COD', '')->orWhere('DEL3COD', $ctx['delegacion']));
        }
        $filas = [];
        $modulos = [];
        foreach ($consulta->get(['DEL3COD', 'DIR1COD', 'DIRCNOM', 'DIRCDES', 'DIRCTAB', 'DIRCCOM', 'DIR2DEL', 'DIR2COD']) as $f) {
            if (self::tipoVisible($ctx, trim((string) $f->DIRCTAB), $modulos)) {
                $filas[self::clave($f->DEL3COD, $f->DIR1COD)] = $f;
            }
        }

        $porPerfil = null;
        $compartida = function (object $f, string $modo) use ($ctx, &$porPerfil): bool {
            if ($ctx['todas']) {
                return true;
            }

            return match ($modo) {
                'U'     => true,
                'E'     => $ctx['tipo'] === 0,
                'C'     => $ctx['tipo'] === 0 || $ctx['tipo'] === 1,
                'O'     => $ctx['tipo'] === 0 || $ctx['tipo'] === 2,
                'P'     => in_array(self::clave($f->DEL3COD, $f->DIR1COD), $porPerfil ??= self::carpetasDelPerfil($ctx), true),
                default => false,
            };
        };

        // Cada carpeta se resuelve una vez; la marca previa evita los ciclos de datos rotos
        $resultado = [];
        $visible = function (string $clave) use (&$visible, &$resultado, $filas, $compartida): bool {
            if (isset($resultado[$clave])) {
                return $resultado[$clave];
            }
            $resultado[$clave] = false;
            $f = $filas[$clave] ?? null;
            if ($f === null) {
                return false;
            }
            $modo = trim((string) ($f->DIRCCOM ?? ''));
            if ((int) $f->DIR2COD === 0) {
                // DOC_ModoEfectivo: una común sin modo es solo para empleados; una especial sin modo, de quien vea el apartado
                $tabla = trim((string) $f->DIRCTAB);
                if ($modo === '' && $tabla === self::GENERAL) {
                    $modo = 'E';
                }
                $ok = $modo === '' || $compartida($f, $modo);
            } else {
                $ok = $compartida($f, $modo) && $visible(self::clave($f->DIR2DEL, $f->DIR2COD));
            }

            return $resultado[$clave] = $ok;
        };

        $out = [];
        foreach ($filas as $clave => $f) {
            if ($visible($clave)) {
                $out[$clave] = $f;
            }
        }

        return $out;
    }

    /** GET /api/web/documentos/carpetas: el árbol, como lista con el padre de cada una. */
    public static function carpetas(array $ctx): array
    {
        $visibles = self::carpetasVisibles($ctx);

        return array_values(array_map(function ($f) use ($visibles) {
            $padre = self::clave($f->DIR2DEL, $f->DIR2COD);

            return [
                'id'          => VeolabWebInformes::id([(string) $f->DEL3COD, (int) $f->DIR1COD]),
                'nombre'      => (string) $f->DIRCNOM,
                'descripcion' => trim((string) ($f->DIRCDES ?? '')),
                'padre'       => (int) $f->DIR2COD !== 0 && isset($visibles[$padre])
                    ? VeolabWebInformes::id([(string) $f->DIR2DEL, (int) $f->DIR2COD]) : null,
            ];
        }, $visibles));
    }

    /** $modulos guarda los módulos ya consultados en esta petición. */
    private static function tipoVisible(array $ctx, string $tabla, array &$modulos): bool
    {
        if (in_array($tabla, self::EXCLUIDAS, true)) {
            return false;
        }
        if (! isset(self::ESPECIALES[$tabla])) {
            return true;
        }
        [$funciones, $modulo] = self::ESPECIALES[$tabla] + [1 => null];
        if (array_intersect($funciones, $ctx['funciones']) === []) {
            return false;
        }
        if ($modulo === null) {
            return true;
        }
        $db = DB::connection('dynamic')->getDatabaseName();

        return $modulos[$modulo] ??= VeolabLicense::moduleActive('dynamic', $db, $modulo);
    }

    private static function carpetasDelPerfil(array $ctx): array
    {
        return DB::connection('dynamic')->table('DOCDYP')
            ->where('PER3DEL', $ctx['perfil'][0])->where('PER3COD', $ctx['perfil'][1])
            ->get(['DIR3DEL', 'DIR3COD'])->map(fn ($r) => self::clave($r->DIR3DEL, $r->DIR3COD))->all();
    }

    private static function clave($del, $cod): string
    {
        return (string) $del."\x1B".(int) $cod;
    }

    // ------------------------------------------------------------------
    // Documentos

    /**
     * GET /api/web/documentos?carpeta= | ?q=: los documentos de una carpeta, o los que coinciden
     * en todas. Null si la carpeta no existe o no la ve.
     */
    public static function documentos(array $ctx, ?string $carpeta, ?string $q): ?array
    {
        $visibles = self::carpetasVisibles($ctx);
        $consulta = self::consulta($ctx);

        if ($carpeta !== null) {
            $clave = VeolabWebInformes::claveDe($carpeta, 2);
            if ($clave === null || ! is_int($clave[1]) || ! isset($visibles[self::clave($clave[0], $clave[1])])) {
                return null;
            }
            $consulta->where('DIR2DEL', (string) $clave[0])->where('DIR2COD', $clave[1]);
        } else {
            if ($visibles === []) {
                return ['data' => [], 'truncado' => false];
            }
            $consulta->where(function ($w) use ($visibles) {
                foreach ($visibles as $f) {
                    $w->orWhere(fn ($c) => $c->where('DIR2DEL', (string) $f->DEL3COD)->where('DIR2COD', (int) $f->DIR1COD));
                }
            });
        }
        if ($q !== null && trim($q) !== '') {
            $texto = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($q)).'%';
            $consulta->where(fn ($w) => $w->where('FATCNOM', 'like', $texto)->orWhere('FATCDES', 'like', $texto));
        }

        $out = [];
        $truncado = false;
        $maximo = $carpeta === null ? self::MAX_BUSQUEDA : self::MAX_CARPETA;
        foreach ($consulta->orderBy('FATCNOM')->orderBy('FAT1COD')->cursor()->chunk(self::LOTE) as $lote) {
            $precargado = self::precargar($ctx, $lote->all());
            foreach ($lote as $fila) {
                $doc = self::preparar($ctx, $fila, $visibles, $precargado);
                if ($doc === null) {
                    continue;
                }
                if (count($out) >= $maximo) {
                    $truncado = true;
                    break 2;
                }
                $out[] = self::resumen($fila, $doc, $carpeta === null ? $visibles : null);
            }
        }

        return ['data' => $out, 'truncado' => $truncado];
    }

    /**
     * El documento que se entrega de un id ([documento, versión, comprimido]), o null si el usuario
     * no lo ve: está en una carpeta que ve, no es de otro cliente y, si es controlado, tiene
     * edición vigente.
     */
    public static function contenido(array $ctx, string $id): ?array
    {
        $clave = VeolabWebInformes::claveDe($id, 2);
        if ($clave === null || ! is_int($clave[1])) {
            return null;
        }
        $fila = self::consulta($ctx)->where('DEL3COD', (string) $clave[0])->where('FAT1COD', $clave[1])->first();
        $visibles = self::carpetasVisibles($ctx);
        if (! $fila || ! isset($visibles[self::clave($fila->DIR2DEL, $fila->DIR2COD)])) {
            return null;
        }
        $doc = self::preparar($ctx, $fila, $visibles);
        if ($doc === null) {
            return null;
        }
        $doc['inline'] = in_array(strtolower((string) $doc['documento']->FATCTIP), self::VISIBLES, true);

        return $doc;
    }

    /**
     * Lo que se entrega de una fila de DOCFAT: su destino si es un acceso directo, la versión
     * (la aprobada vigente en un controlado) y si está comprimida. Null si no se ve.
     *
     * El acceso directo no se salta la restricción de la carpeta de su destino (DestinoAcceso en
     * Documentos.bas: ACC_DESTINO_SIN_PERMISO si DCT_CarpetaVisible falla): el destino tiene que
     * estar en una carpeta que el usuario ve, no basta con la del acceso.
     */
    private static function preparar(array $ctx, object $fila, array $visibles, array $precargado = []): ?array
    {
        $doc = $fila;
        if (VeolabDocuments::isShortcut($fila)) {
            $doc = $precargado['destinos'][self::clave($fila->FAT2DEL ?? '', $fila->FAT2COD)] ?? null;
            if ($doc === null || VeolabDocuments::isShortcut($doc)) {
                $doc = VeolabDocuments::shortcutTarget($fila);   // sin precargar, o un acceso a otro acceso
            }
            if (! $doc || (int) $doc->DIR2COD === 0
                || ! isset($visibles[self::clave($doc->DIR2DEL, $doc->DIR2COD)])
                || (! isset($precargado['permitidos'][self::clave($doc->DEL3COD, $doc->FAT1COD)])
                    && ! self::consulta($ctx)->where('DEL3COD', (string) $doc->DEL3COD)->where('FAT1COD', (int) $doc->FAT1COD)->exists())) {
                return null;
            }
        }

        // Los controlados obsoletos no salen (DCT_CondicionObsoletos, sin «Ver obsoletos»)
        $estado = VeolabDocumentControl::state($doc);
        if ($estado === 'O') {
            return null;
        }
        // DCT_VersionAAbrir: la aprobada a quien solo consulta un controlado con otra edición en curso
        $version = VeolabDocumentControl::versionToOpen($doc, $ctx['control']);
        $fichaVersion = null;
        if ($version !== (int) $doc->VER2COD || $estado !== null) {
            $fichaVersion = $precargado['versiones'][self::clave($doc->DEL3COD, $doc->FAT1COD)."\x1B".$version]
                ?? DB::connection('dynamic')->table('DOCVER')
                    ->where('DEL3COD', (string) $doc->DEL3COD)->where('FAT3COD', (int) $doc->FAT1COD)->where('VER1COD', $version)
                    ->first();
            if (! $fichaVersion && $version !== (int) $doc->VER2COD) {
                return null;
            }
        }
        // Como DOC_AbrirDocumento: la versión actual dice si está comprimida el documento (FATBZIP); otra, la versión
        $comprimido = $version === (int) $doc->VER2COD || ! $fichaVersion ? $doc->FATBZIP === 'T' : $fichaVersion->VERBZIP === 'T';

        return ['documento' => $doc, 'version' => $version, 'comprimido' => $comprimido, 'ficha_version' => $fichaVersion];
    }

    /**
     * Lo que preparar() leería fila a fila de un lote de documentos, con una consulta para todos:
     * destinos de los accesos directos, cuáles de ellos son documentos que el usuario puede ver
     * (consulta()) y las versiones (DOCVER) que hacen falta. Solo coincidencias exactas: lo que no
     * esté aquí, preparar() lo consulta como siempre.
     */
    private static function precargar(array $ctx, array $filas): array
    {
        $db = DB::connection('dynamic');
        $out = ['destinos' => [], 'permitidos' => [], 'versiones' => []];

        $atajos = array_values(array_filter($filas, fn ($f) => VeolabDocuments::isShortcut($f)));
        if ($atajos !== []) {
            $destinos = $db->table('DOCFAT')->where(function ($w) use ($atajos) {
                foreach ($atajos as $f) {
                    $w->orWhere(fn ($o) => $o->where('DEL3COD', (string) ($f->FAT2DEL ?? ''))->where('FAT1COD', (int) $f->FAT2COD));
                }
            })->get();
            foreach ($destinos as $d) {
                $out['destinos'][self::clave($d->DEL3COD, $d->FAT1COD)] = $d;
            }
            if ($destinos->isNotEmpty()) {
                $permitidos = self::consulta($ctx)->where(function ($w) use ($destinos) {
                    foreach ($destinos as $d) {
                        $w->orWhere(fn ($o) => $o->where('DOCFAT.DEL3COD', (string) $d->DEL3COD)->where('DOCFAT.FAT1COD', (int) $d->FAT1COD));
                    }
                })->get(['DOCFAT.DEL3COD', 'DOCFAT.FAT1COD']);
                foreach ($permitidos as $d) {
                    $out['permitidos'][self::clave($d->DEL3COD, $d->FAT1COD)] = true;
                }
            }
        }

        // Las versiones que preparar() buscará: la que se abre de los controlados y de los que no abren la principal
        $versiones = [];
        foreach ($filas as $f) {
            $doc = VeolabDocuments::isShortcut($f) ? ($out['destinos'][self::clave($f->FAT2DEL ?? '', $f->FAT2COD)] ?? null) : $f;
            if ($doc === null || VeolabDocuments::isShortcut($doc)) {
                continue;
            }
            $estado = VeolabDocumentControl::state($doc);
            $version = VeolabDocumentControl::versionToOpen($doc, $ctx['control']);
            if ($estado !== 'O' && ($version !== (int) $doc->VER2COD || $estado !== null)) {
                $versiones[] = [(string) $doc->DEL3COD, (int) $doc->FAT1COD, $version];
            }
        }
        if ($versiones !== []) {
            $filasVersion = $db->table('DOCVER')->where(function ($w) use ($versiones) {
                foreach ($versiones as [$del, $fat, $ver]) {
                    $w->orWhere(fn ($o) => $o->where('DEL3COD', $del)->where('FAT3COD', $fat)->where('VER1COD', $ver));
                }
            })->get();
            foreach ($filasVersion as $v) {
                $out['versiones'][self::clave($v->DEL3COD, $v->FAT3COD)."\x1B".(int) $v->VER1COD] = $v;
            }
        }

        return $out;
    }

    private static function resumen(object $fila, array $doc, ?array $carpetas): array
    {
        $d = $doc['documento'];
        $v = $doc['ficha_version'];
        $tipo = strtolower(trim((string) ($d->FATCTIP ?? '')));
        $out = [
            'id'          => VeolabWebInformes::id([(string) $fila->DEL3COD, (int) $fila->FAT1COD]),
            'nombre'      => VeolabDocuments::fullName((string) $fila->FATCNOM, $fila->FATCTIP ?? $d->FATCTIP),
            'tipo'        => $tipo,
            'descripcion' => trim((string) ($d->FATCDES ?? '')),
            'modificado'  => self::fecha($v ? ($v->VERDEDI ?? $v->VERDAPR ?? $v->VERTEMI ?? null) : ($d->FATTMOD ?? $d->FATTCRE ?? null)),
            'tamano'      => (int) ($v ? $v->VERNTAM : $d->FATNTAM),
            'edicion'     => $v ? (trim((string) ($v->VERCEDI ?? '')) ?: null) : null,
            'ver'         => in_array($tipo, self::VISIBLES, true),
        ];
        if ($carpetas !== null) {
            $c = $carpetas[self::clave($fila->DIR2DEL, $fila->DIR2COD)];
            $out['carpeta'] = ['id' => VeolabWebInformes::id([(string) $c->DEL3COD, (int) $c->DIR1COD]), 'nombre' => (string) $c->DIRCNOM];
        }

        return $out;
    }

    /**
     * Documentos fuera de la papelera, de la delegación del usuario o comunes, sin los de otros
     * clientes si el usuario es un cliente.
     */
    private static function consulta(array $ctx): Builder
    {
        $q = DB::connection('dynamic')->table('DOCFAT')->where('DOCFAT.DIR2COD', '<>', 0);
        if ($ctx['delegacion'] !== '') {
            $q->where(fn ($w) => $w->where('DOCFAT.DEL3COD', '')->orWhere('DOCFAT.DEL3COD', $ctx['delegacion']));
        }
        if ($ctx['clientes'] === null) {
            return $q;
        }
        $clientes = $ctx['clientes'];
        $deCliente = function ($w, string $tabla) use ($clientes) {
            $w->where(function ($o) use ($clientes, $tabla) {
                foreach ($clientes as [$del, $cod]) {
                    $o->orWhere(fn ($c) => $c->where("{$tabla}.CLI2DEL", $del)->where("{$tabla}.CLI2COD", $cod));
                }
            });
        };
        $vacio = fn ($w, string $col) => $w->whereNull("DOCFAT.$col")->orWhere("DOCFAT.$col", 0);

        // Su ficha (el cliente del documento es de su delegación)
        $q->where(function ($w) use ($clientes) {
            $w->whereNull('DOCFAT.CLI2COD')->orWhere('DOCFAT.CLI2COD', '');
            foreach ($clientes as [$del, $cod]) {
                $w->orWhere(fn ($c) => $c->where('DOCFAT.DEL3COD', $del)->where('DOCFAT.CLI2COD', $cod));
            }
        });
        // Sus operaciones
        $q->where(fn ($w) => $vacio($w, 'OPE2COD')->orWhereExists(fn ($e) => $e->from('LABOPE')
            ->whereColumn('LABOPE.DEL3COD', 'DOCFAT.DEL3COD')->whereColumn('LABOPE.OPE1SER', 'DOCFAT.OPE2SER')
            ->whereColumn('LABOPE.OPE1COD', 'DOCFAT.OPE2COD')->where(fn ($w2) => $deCliente($w2, 'LABOPE'))));
        // Sus informes: los que ve en Informes (visibles, sin sustituir ni enlaces históricos, y con alguna
        // operación suya sin anular y en los estados de su perfil)
        [$desde, $hasta] = $ctx['estados'];
        $q->where(fn ($w) => $vacio($w, 'INF2COD')->orWhereExists(fn ($e) => $e->from('LABIYO')
            ->join('LABOPE', fn ($j) => $j->on('LABOPE.DEL3COD', '=', 'LABIYO.OPE3DEL')
                ->on('LABOPE.OPE1SER', '=', 'LABIYO.OPE3SER')->on('LABOPE.OPE1COD', '=', 'LABIYO.OPE3COD'))
            ->join('LABINF', fn ($j) => $j->on('LABINF.DEL3COD', '=', 'LABIYO.INF3DEL')
                ->on('LABINF.INF1SER', '=', 'LABIYO.INF3SER')->on('LABINF.INF1COD', '=', 'LABIYO.INF3COD'))
            ->whereColumn('LABIYO.INF3DEL', 'DOCFAT.DEL3COD')->whereColumn('LABIYO.INF3SER', 'DOCFAT.INF2SER')
            ->whereColumn('LABIYO.INF3COD', 'DOCFAT.INF2COD')
            ->where(fn ($h) => $h->whereNull('LABIYO.IYOBHIS')->orWhere('LABIYO.IYOBHIS', '<>', 'T'))
            ->where('LABINF.INFBVIS', 'T')
            ->where(fn ($h) => $h->whereNull('LABINF.INFBSUS')->orWhere('LABINF.INFBSUS', '<>', 'T'))
            ->where(fn ($h) => $h->whereNull('LABOPE.OPEBANU')->orWhere('LABOPE.OPEBANU', '<>', 'T'))
            ->when($desde > 0, fn ($h) => $h->where('LABOPE.OPENEST', '>=', $desde))
            ->when($hasta < 7, fn ($h) => $h->where('LABOPE.OPENEST', '<=', $hasta))
            ->where(fn ($w2) => $deCliente($w2, 'LABOPE'))));
        // Lo que no ve en Facturas y Presupuestos tampoco sale aquí: facturas en borrador y presupuestos sin
        // enviar o archivados
        $publicado = [
            'FAC' => fn ($w) => $w->where(fn ($b) => $b->whereNull('FACFAC.FACBBOR')->orWhere('FACFAC.FACBBOR', '<>', 'T')),
            'PRE' => fn ($w) => $w->whereIn('FACPRE.PRECEST', VeolabWebPresupuestos::ESTADOS)
                ->where(fn ($b) => $b->whereNull('FACPRE.PREBARC')->orWhere('FACPRE.PREBARC', '<>', 'T')),
        ];
        // Sus facturas, contratos y presupuestos, y sus solicitudes y recogidas (el Explorador de Veolab 3
        // no filtra estas dos, pero allí no entran clientes; en bases sin esos enlaces, nada que filtrar)
        foreach ([['FACFAC', 'FAC'], ['FACCON', 'CON'], ['FACPRE', 'PRE'], ['LABSOL', 'SOL'], ['LABRCG', 'RCG']] as [$tabla, $p]) {
            if (in_array($p, ['SOL', 'RCG'], true) && ! VeolabEsquema::tieneColumna('DOCFAT', "{$p}2COD")) {
                continue;
            }
            $q->where(fn ($w) => $vacio($w, "{$p}2COD")->orWhereExists(fn ($e) => $e->from($tabla)
                ->whereColumn("{$tabla}.DEL3COD", 'DOCFAT.DEL3COD')->whereColumn("{$tabla}.{$p}1SER", "DOCFAT.{$p}2SER")
                ->whereColumn("{$tabla}.{$p}1COD", "DOCFAT.{$p}2COD")->where(fn ($w2) => $deCliente($w2, $tabla))
                ->when(isset($publicado[$p]), fn ($w2) => $publicado[$p]($w2))));
        }

        return $q;
    }

    private static function fecha($valor): ?string
    {
        return $valor === null || $valor === '' ? null : substr((string) $valor, 0, 10);
    }
}
