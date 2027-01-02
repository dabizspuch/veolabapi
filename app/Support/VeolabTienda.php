<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Tienda online de Veolab Web (/api/tienda/{tienda}): cualquiera, sin cuenta,
 * ve el catálogo del laboratorio y hace un pedido, que entra en Veolab como
 * una solicitud de origen T (tienda), pendiente y sin pagar. Una sola tienda
 * para todos los laboratorios: el identificador público de la URL
 * (users.tienda) dice de cuál es.
 *
 *  - Requisitos: tienda activa, módulo WEB, Veolab Web y tienda contratados (aplicación de
 *    licencias de SPUCH) y módulo SOL.
 *  - Configuración: desde la 3.2, la tabla LABTIE del laboratorio (Configurar tienda) con el módulo
 *    TIE activo; en la base central quedan solo el identificador y los datos de Redsys, que registra
 *    Veolab (VeolabTiendaRegistro). En bases anteriores, users.tienda_* (veolab:web-tienda).
 *  - Catálogo y precios: los de Solicitudes (SERBWEB, no exclusivos de otro
 *    cliente) para el cliente de la tienda (users.tienda_cliente_*): su tarifa
 *    da los precios. Nunca se acepta el precio del navegador.
 *  - Comprador: se busca su cliente por NIF y, si no, por email. Si no existe
 *    y dio nombre, email y NIF, se crea (alta automática) con la tarifa del
 *    cliente de la tienda; si faltan datos, si el email es de varios clientes o
 *    los códigos de cliente no son automáticos, el pedido va al cliente de la
 *    tienda y el laboratorio lo completa. Lo que haya pasado se anota en las
 *    notas internas de la solicitud, que avisa al laboratorio como cualquier
 *    otra solicitud nueva.
 *
 * Requiere la conexión 'dynamic' apuntando a la BD del laboratorio (abrir()).
 */
class VeolabTienda
{
    /** Identificador público: minúsculas, números y guiones (para la URL). */
    public const PATRON_IDENTIFICADOR = '/^[a-z0-9](?:[a-z0-9-]{0,48}[a-z0-9])?$/';

    /** Observaciones del cliente genérico que crea veolab:web-tienda (así se reconoce). */
    public const OBS_GENERICO = 'Cliente genérico de la tienda online de Veolab Web: pedidos de compradores sin identificar';

    /** Máximo de análisis distintos y de unidades por análisis en un pedido (y entre todos, VeolabWebSolicitudes::MAXIMO_MUESTRAS). */
    public const MAXIMO_LINEAS = 30;
    public const MAXIMO_CANTIDAD = 1000;

    /** Bonos de un mismo análisis y tamaño por pedido: cada uno es una fila que se crea sin pagar. */
    public const MAXIMO_BONOS = 20;

    /** Clientes que la tienda da de alta sola, como mucho, por día. */
    public const MAXIMO_ALTAS_DIA = 50;

    /** Pedidos por tienda y día, de todos los compradores (además del límite por IP). */
    public const MAXIMO_PEDIDOS_DIA = 300;

    /**
     * El laboratorio de la tienda, con 'dynamic' ya conectada a su BD, o null si no existe o no
     * tiene la tienda disponible (no se distingue el motivo: la tienda simplemente no está).
     */
    public static function abrir(string $identificador): ?User
    {
        $laboratorio = self::laboratorio($identificador);
        if (! $laboratorio || ! $laboratorio->tienda_activa || ! self::conectar($laboratorio) || (string) $laboratorio->tienda_cliente_codigo === '') {
            return null;
        }
        $db = DB::connection('dynamic');
        if (! VeolabWebUser::moduloWeb() || ! VeolabServicioWeb::contratado($laboratorio->name, VeolabServicioWeb::TIENDA)
            || ! VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'SOL')) {
            return null;
        }
        $cliente = self::clienteTienda($laboratorio);
        $existe = $db->table('SINCLI')->where('DEL3COD', $cliente[0])->where('CLI1COD', $cliente[1])
            ->where(fn ($w) => $w->whereNull('CLIBBAJ')->orWhere('CLIBBAJ', '<>', 'T'))->exists();

        return $existe ? $laboratorio : null;
    }

    /**
     * El laboratorio de la tienda para los pedidos ya hechos (su enlace, sus muestras y sus bonos): vale aunque la
     * tienda esté cerrada, mientras tenga Veolab Web. Con 'dynamic' ya conectada a su BD.
     */
    public static function abrirPedidos(string $identificador): ?User
    {
        $laboratorio = self::laboratorio($identificador);
        if (! $laboratorio) {
            return null;
        }
        self::conectar($laboratorio);

        return VeolabWebUser::moduloWeb() && VeolabServicioWeb::contratado($laboratorio->name) ? $laboratorio : null;
    }

    /** De quién es ese identificador (el de ahora o uno que tuvo antes), sin conectar con su base ni mirar si está abierta. */
    public static function laboratorio(string $identificador): ?User
    {
        $identificador = mb_strtolower(trim($identificador));
        if (! preg_match(self::PATRON_IDENTIFICADOR, $identificador)) {
            return null;
        }

        return User::where('tienda', $identificador)->first()
            ?? User::find(DB::table('tienda_identificadores')->where('identificador', $identificador)->value('user_id'));
    }

    /** Conecta 'dynamic' con la base del laboratorio y le pone lo configurado en LABTIE. False si la tienda está cerrada allí. */
    public static function conectar(User $laboratorio): bool
    {
        VeolabTenant::conectar($laboratorio->name);

        return ! self::conModulo() || self::aplicarConfiguracion($laboratorio);
    }

    /** ¿Configura el laboratorio la tienda desde Veolab (tabla LABTIE, desde la 3.2)? */
    public static function conModulo(): bool
    {
        return VeolabEsquema::tieneTabla('LABTIE');
    }

    /**
     * Pone en $laboratorio (solo en memoria, no se guarda) lo configurado en LABTIE. False si la
     * tienda está cerrada o el módulo TIE no está activo.
     */
    private static function aplicarConfiguracion(User $laboratorio): bool
    {
        $db = DB::connection('dynamic');
        $t = $db->table('LABTIE')->where('TIE1COD', 1)->first();
        if (! $t) {
            return false;
        }
        // También cerrada: los pedidos ya hechos siguen usando sus datos
        $laboratorio->forceFill([
            'tienda_cliente_delegacion' => (string) $t->CLI2DEL,
            'tienda_cliente_codigo'     => (string) $t->CLI2COD,
            'tienda_delegacion'         => (string) $t->DEL2COD,
        ]);
        $condiciones = trim((string) ($t->TIECCON ?? ''));
        self::$opciones[$laboratorio->id] = [
            'condiciones_url' => preg_match('~^https?://~i', $condiciones) ? $condiciones : null,
            'transferencia'   => ($t->TIEBTRA ?? '') === 'T',
            'instrucciones'   => trim((string) ($t->TIECTRA ?? '')),
        ];

        return ($t->TIEBACT ?? '') === 'T' && VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'TIE');
    }

    /** Lo configurado en LABTIE que no está en users, por laboratorio (de la última vez que se abrió). */
    private static array $opciones = [];

    /**
     * Condiciones de venta y pago por transferencia. Sin LABTIE: sin condiciones y con transferencia.
     *
     * @return array{condiciones_url: ?string, transferencia: bool, instrucciones: string}
     */
    public static function opciones(User $laboratorio): array
    {
        return self::conModulo() && isset(self::$opciones[$laboratorio->id]) ? self::$opciones[$laboratorio->id]
            : ['condiciones_url' => null, 'transferencia' => true, 'instrucciones' => ''];
    }

    /** Cliente de la tienda (genérico): sus precios y, si el comprador no se identifica, el de su pedido. */
    public static function clienteTienda(User $laboratorio): array
    {
        return [(string) $laboratorio->tienda_cliente_delegacion, (string) $laboratorio->tienda_cliente_codigo];
    }

    /** Delegación de la tienda: la de sus pedidos y su catálogo (vacía: la común). */
    public static function delegacion(User $laboratorio): string
    {
        return (string) ($laboratorio->tienda_delegacion ?? '');
    }

    /**
     * Delegación cuyos datos y logotipo muestra la tienda: la suya o, si es la común (vacía, que no
     * está en ACCDEL), la primera del laboratorio (la central).
     */
    public static function delegacionDatos(User $laboratorio): string
    {
        $db = DB::connection('dynamic');
        $delegacion = self::delegacion($laboratorio);
        if ($delegacion !== '' && $db->table('ACCDEL')->where('DEL1COD', $delegacion)->exists()) {
            return $delegacion;
        }

        return (string) ($db->table('ACCDEL')->orderBy('DEL1COD')->value('DEL1COD') ?? '');
    }

    /** Contexto como el de un cliente de Solicitudes con escritura y precios: el cliente de la tienda. */
    public static function contexto(User $laboratorio): array
    {
        $cliente = self::clienteTienda($laboratorio);

        return [
            'tipo'       => 1,
            'cliente'    => $cliente,
            'clientes'   => [$cliente],
            'asociados'  => null,
            'delegacion' => self::delegacion($laboratorio),
            'usuario'    => ['', ''],
            'escritura'  => true,
            'precios'    => true,
            // Catálogo de tienda: variantes agrupadas en una ficha y bonos
            'tienda'     => true,
        ];
    }

    /** Lo que la tienda muestra del laboratorio: nombre, contacto, privacidad y si tiene logotipo. */
    public static function datos(User $laboratorio): array
    {
        $delegacion = self::delegacionDatos($laboratorio);
        $fila = (array) (DB::connection('dynamic')->table('ACCDEL')->where('DEL1COD', $delegacion)->first() ?? []);
        $dato = fn (string $columna) => trim((string) ($fila[$columna] ?? ''));
        $logo = VeolabWebUser::logo($delegacion);

        return [
            'identificador'  => (string) $laboratorio->tienda,
            'nombre'         => VeolabWebUser::nombreLaboratorio($fila),
            'nif'            => $dato('DELCNIF'),
            'direccion'      => implode(', ', array_filter([$dato('DELCDIR'), trim($dato('DELCCOP').' '.$dato('DELCPOB')), $dato('DELCPRO')])),
            'email'          => $dato('DELCEMA'),
            'telefono'       => $dato('DELCTEL'),
            'privacidad_url' => str_starts_with(strtolower($dato('DELCPRI')), 'https://') ? $dato('DELCPRI') : $laboratorio->web_privacidad_url,
            // Con él empieza elegido el país del comprador
            'pais'           => VeolabTiendaImpuestos::paisIso2($dato('DELCPAI')),
            'condiciones_url' => self::opciones($laboratorio)['condiciones_url'],
            'logo'           => $logo ? substr(md5($logo['contenido']), 0, 12) : null,
        ];
    }

    /**
     * Crea el pedido. $datos ya validados por el controlador: comprador {nombre, email, telefono,
     * nif, empresa, direccion, codigo_postal, poblacion, provincia, pais, es_empresa, sin_vies}, lineas [{servicio, cantidad, bono?}] (bono: muestras del
     * bono que se compra de ese análisis; sin él, muestras sueltas),
     * envio (E: lo envía, R: recogida, L: la toma el laboratorio), fecha_recogida, franja, observaciones.
     */
    public static function pedido(User $laboratorio, array $datos, int $idioma): array
    {
        // El mismo pedido otra vez (se perdió la respuesta, o falló algo después de crearlo): no se hace otro
        $hecho = VeolabWebSolicitudes::pedidoConHuella((string) $datos['uuid'], $datos['lineas']);
        if ($hecho !== null) {
            return self::conPago($laboratorio, $hecho);
        }

        // Antes de la transacción: VIES puede tardar unos segundos
        $comprador = self::comprador($datos['comprador'] ?? []);
        $impuestos = VeolabTiendaImpuestos::delComprador($laboratorio, $comprador);

        // Todo o nada: si el pedido no se puede crear, tampoco queda el cliente dado de alta
        return DB::connection('dynamic')->transaction(fn () => self::crearPedido($laboratorio, $datos, $comprador, $impuestos, $idioma));
    }

    private static function crearPedido(User $laboratorio, array $datos, array $comprador, ?array $impuestos, int $idioma): array
    {
        $ctx = self::contexto($laboratorio);
        [$cliente, $situacion, $sugeridos] = self::clienteDelComprador($laboratorio, $comprador, $impuestos);

        $nota = match ($situacion) {
            'sugerido' => 'Pedido de la tienda online. Por su NIF, email o nombre podría ser del cliente '.$sugeridos
                .'. No se asigna solo porque esos datos no se verifican: compruébalo con el comprador y asígnaselo.',
            'creado'   => 'Pedido de la tienda online. Cliente dado de alta automáticamente con los datos del comprador: revísalo.',
            default    => 'Pedido de la tienda online. El comprador no se ha podido identificar como cliente: complétalo con sus datos.',
        };
        $nota = trim($nota.' '.($impuestos['nota'] ?? ''));
        $direccion = implode(', ', array_filter([$comprador['direccion'],
            trim($comprador['codigo_postal'].' '.$comprador['poblacion']), $comprador['provincia'], $comprador['pais'] === 'ES' ? '' : $comprador['pais']]));

        // E: la envía; R: recogida; L: la toma el laboratorio (análisis que lo exigen, SERBTOM)
        $toma = in_array($datos['envio'] ?? 'E', ['E', 'R', 'L'], true) ? $datos['envio'] : 'E';
        $conVisita = $toma !== 'E';
        $solicitud = [
            'lineas'         => $datos['lineas'],
            'descripcion'    => 'Pedido de la tienda online',
            'observaciones'  => $datos['observaciones'] ?? null,
            'toma'           => $toma,
            'fecha_deseada'  => $conVisita ? ($datos['fecha_recogida'] ?? null) : null,
            'franja'         => $conVisita ? ($datos['franja'] ?? null) : null,
            'direccion'      => $direccion,
            'contacto'       => $comprador['nombre'],
            'email'          => $comprador['email'],
            'telefono'       => $comprador['telefono'],
        ];
        $revisar = ($impuestos['tratamiento'] ?? '') === VeolabTiendaImpuestos::REVISAR;
        $cobro = ['impuestos' => $impuestos, 'idioma' => (string) ($datos['idioma'] ?? ''),
            'huella'     => (string) ($datos['uuid'] ?? ''), 'total_visto' => $datos['total_visto'] ?? null,
            'forma'      => $revisar ? '' : (($datos['pago'] ?? '') === 'T' && VeolabTiendaPago::activo($laboratorio) ? 'T' : 'B')];

        $resultado = VeolabWebSolicitudes::crearPedidoTienda($ctx, $cliente, $solicitud, $comprador, $nota, $idioma, $cobro);

        return self::conPago($laboratorio, $resultado + ['email' => $comprador['email'], 'forma' => $cobro['forma']]);
    }

    /** El pedido con las instrucciones de pago, si es por transferencia. */
    private static function conPago(User $laboratorio, array $pedido): array
    {
        $instrucciones = self::opciones($laboratorio)['instrucciones'];

        return array_diff_key($pedido, ['forma' => true])
            + ($pedido['forma'] === 'B' && $instrucciones !== '' ? ['instrucciones' => $instrucciones] : []);
    }

    /** Datos del comprador recortados a lo que cabe en Veolab. */
    private static function comprador(array $c): array
    {
        $texto = fn (string $clave, int $largo) => mb_substr(trim((string) ($c[$clave] ?? '')), 0, $largo);

        return [
            'nombre'        => $texto('nombre', 100),
            'empresa'       => $texto('empresa', 255),
            'nif'           => mb_strtoupper(preg_replace('/[\s.-]+/', '', $texto('nif', 30))),
            'email'         => mb_strtolower($texto('email', 255)),
            'telefono'      => $texto('telefono', 40),
            'direccion'     => $texto('direccion', 255),
            'codigo_postal' => $texto('codigo_postal', 10),
            'poblacion'     => $texto('poblacion', 100),
            'provincia'     => $texto('provincia', 100),
            'pais'          => mb_strtoupper($texto('pais', 2)) ?: 'ES',
            'es_empresa'    => (bool) ($c['es_empresa'] ?? false),
            'sin_vies'      => $texto('sin_vies', 1),
        ];
    }

    /**
     * Cliente del pedido, cómo se ha llegado a él y los clientes que podrían ser el comprador.
     *
     * Un cliente que ya existe nunca se asigna solo: el NIF, el email y el nombre los puede escribir
     * cualquiera, y el pedido (con los datos de contacto de quien lo hace) acabaría en la ficha y en
     * las solicitudes web de otro. Si alguno coincide, el pedido va al cliente de la tienda con los
     * candidatos en la nota, para que el laboratorio lo compruebe y lo asigne (sugerido). Si no, se
     * da de alta un cliente con los datos del comprador, con o sin NIF (creado), salvo que los
     * códigos no sean automáticos o se hayan dado ya de alta demasiados hoy (generico).
     *
     * @return array{0: array{0: string, 1: string}, 1: string, 2: string}
     */
    private static function clienteDelComprador(User $laboratorio, array $comprador, ?array $impuestos): array
    {
        $tienda = self::clienteTienda($laboratorio);
        $candidatos = self::clientesParecidos($comprador);
        if ($candidatos !== []) {
            $texto = implode(', ', array_map(fn ($c) => $c['codigo'].' «'.$c['nombre'].'»', array_slice($candidatos, 0, 3)))
                .(count($candidatos) > 3 ? ' u otros' : '');

            return [$tienda, 'sugerido', $texto];
        }

        // Tope de altas automáticas por tienda y día: un robot no llena la ficha de clientes
        $altas = 'tienda-altas|'.$laboratorio->id.'|'.now()->format('Y-m-d');
        if ($comprador['nombre'] === '' || ! VeolabCodes::autonumeric('SINCLI') || RateLimiter::tooManyAttempts($altas, self::MAXIMO_ALTAS_DIA)) {
            return [$tienda, 'generico', ''];
        }
        RateLimiter::hit($altas, 86400);

        return [self::crearCliente($laboratorio, $comprador, $impuestos), 'creado', ''];
    }

    /** Clientes activos cuyo NIF, alguno de sus emails o su nombre coinciden con los del comprador. */
    private static function clientesParecidos(array $comprador): array
    {
        $db = DB::connection('dynamic');
        $activos = fn () => $db->table('SINCLI')->where(fn ($w) => $w->whereNull('CLIBBAJ')->orWhere('CLIBBAJ', '<>', 'T'));
        $columnas = ['DEL3COD', 'CLI1COD', 'CLICNOM'];
        $filas = collect();

        if ($comprador['nif'] !== '') {
            $filas = $filas->merge($activos()->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(CLICNIF, ' ', ''), '-', ''), '.', '')) = ?", [$comprador['nif']])
                ->limit(5)->get($columnas));
        }

        // CLICEMA puede tener varios emails separados por «;», «,» o espacios
        $like = '%'.addcslashes($comprador['email'], '%_\\').'%';
        $filas = $filas->merge($activos()->where('CLICEMA', 'like', $like)->limit(50)->get([...$columnas, 'CLICEMA'])
            ->filter(fn ($c) => in_array($comprador['email'],
                array_map('mb_strtolower', preg_split('/[;,\s]+/', trim((string) $c->CLICEMA))), true)));

        // Por nombre: el de la empresa o el de la persona, igual que el nombre o la razón social
        foreach (array_unique(array_filter([$comprador['empresa'], $comprador['nombre']])) as $nombre) {
            $nombre = mb_strtoupper($nombre);
            $filas = $filas->merge($activos()->where(fn ($w) => $w->whereRaw('UPPER(CLICNOM) = ?', [$nombre])
                ->orWhereRaw('UPPER(CLICRAS) = ?', [$nombre]))->limit(5)->get($columnas));
        }

        return $filas->unique(fn ($c) => $c->DEL3COD."\x1B".$c->CLI1COD)
            ->map(fn ($c) => ['codigo' => trim((string) $c->CLI1COD), 'nombre' => trim((string) $c->CLICNOM)])
            ->values()->all();
    }

    /** Alta del cliente del comprador, con la tarifa del cliente de la tienda (sus mismos precios). */
    private static function crearCliente(User $laboratorio, array $comprador, ?array $impuestos): array
    {
        $db = DB::connection('dynamic');
        $tienda = self::clienteTienda($laboratorio);
        $delegacion = $tienda[0];
        $tarifa = $db->table('SINCLI')->where('DEL3COD', $tienda[0])->where('CLI1COD', $tienda[1])->first(['TAR2DEL', 'TAR2COD']);
        $fiscales = [];
        if ($impuestos !== null) {
            // Los impuestos que se le han aplicado; por revisar, en blanco para que los ponga el laboratorio
            $impuesto = VeolabTiendaImpuestos::impuesto($laboratorio);
            $fiscales = [
                'CLICPA1' => VeolabTiendaImpuestos::paisVeolab($comprador['pais']),
                'CLICTIP' => $comprador['es_empresa'] ? 'J' : 'F',
                'CLICRES' => VeolabTiendaImpuestos::residencia($comprador['pais']),
            ] + ($impuestos['tratamiento'] === VeolabTiendaImpuestos::REVISAR ? [] : [
                'CLICTI1' => $impuesto['nombre'],
                'CLICII1' => str_replace('.', ',', (string) $impuestos['porcentaje']).'%',
            ]);
        }

        return $db->transaction(function () use ($db, $delegacion, $tarifa, $comprador, $fiscales) {
            $codigo = self::codigoLibre($delegacion);
            $nombre = $comprador['empresa'] !== '' ? $comprador['empresa'] : $comprador['nombre'];
            $db->table('SINCLI')->insert([
                'DEL3COD' => $delegacion,
                'CLI1COD' => $codigo,
                'CLICNOM' => $nombre,
                'CLICRAS' => $nombre,
                'CLICNIF' => mb_substr($comprador['nif'], 0, 15),
                'CLICDI1' => $comprador['direccion'] ?: null,
                'CLICCO1' => $comprador['codigo_postal'] ?: null,
                'CLICPO1' => $comprador['poblacion'] ?: null,
                'CLICPR1' => $comprador['provincia'] ?: null,
                'CLIBDF1' => 'T',
                'CLICTEL' => $comprador['telefono'] ?: null,
                'CLICPEC' => $comprador['empresa'] !== '' ? $comprador['nombre'] : null,
                'CLICEMA' => $comprador['email'],
                'CLIDALT' => now()->format('Y-m-d'),
                'CLIBBAJ' => 'F',
                'CLICOBS' => 'Alta automática desde la tienda online de Veolab Web',
                'TAR2DEL' => (int) ($tarifa->TAR2COD ?? 0) > 0 ? (string) $tarifa->TAR2DEL : null,
                'TAR2COD' => (int) ($tarifa->TAR2COD ?? 0) > 0 ? (int) $tarifa->TAR2COD : null,
            ] + $fiscales);
            VeolabAudit::recordAs('Tienda online', VeolabAudit::INSERCION, 'SINCLI', VeolabCodes::format('SINCLI', $codigo, $delegacion));

            return [$delegacion, $codigo];
        });
    }

    /** Siguiente código de cliente libre del contador de Veolab (ACCCLT). */
    private static function codigoLibre(string $delegacion): string
    {
        $db = DB::connection('dynamic');
        $multiple = VeolabCodes::multiple('SINCLI');
        for ($intento = 0; $intento < 1000; $intento++) {
            $codigo = (string) VeolabCodes::next('SINCLI', '', $delegacion, $multiple);
            if (! $db->table('SINCLI')->where('DEL3COD', $delegacion)->where('CLI1COD', $codigo)->exists()) {
                return $codigo;
            }
        }
        throw new \RuntimeException('No se encuentra un código de cliente libre');
    }

    /**
     * Cliente genérico de la tienda («Venta web»), para activarla sin indicar uno: el de los
     * pedidos cuyo comprador no se identifica, sin tarifa (precios normales de los análisis).
     * Si ya existe uno creado así, lo reutiliza. Va en la delegación que usan los clientes del
     * laboratorio. Devuelve [delegación, código, creado].
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    public static function clienteGenerico(): array
    {
        $db = DB::connection('dynamic');
        $existente = $db->table('SINCLI')->where('CLICOBS', self::OBS_GENERICO)->where(fn ($q) => $q->whereNull('CLIBBAJ')->orWhere('CLIBBAJ', '<>', 'T'))
            ->orderBy('CLI1COD')->first(['DEL3COD', 'CLI1COD']);
        if ($existente) {
            return [(string) $existente->DEL3COD, (string) $existente->CLI1COD, false];
        }
        $delegacion = (string) ($db->table('SINCLI')->select('DEL3COD')->groupBy('DEL3COD')
            ->orderByRaw('COUNT(*) DESC')->value('DEL3COD') ?? '');
        if (! VeolabCodes::autonumeric('SINCLI')) {
            throw new \RuntimeException('Los códigos de cliente no son automáticos: crea el cliente en Veolab e indícalo con --cliente');
        }

        return $db->transaction(function () use ($db, $delegacion) {
            $codigo = self::codigoLibre($delegacion);
            $db->table('SINCLI')->insert([
                'DEL3COD' => $delegacion,
                'CLI1COD' => $codigo,
                'CLICNOM' => 'Venta web',
                'CLICRAS' => 'Venta web',
                'CLIDALT' => now()->format('Y-m-d'),
                'CLIBBAJ' => 'F',
                'CLICOBS' => self::OBS_GENERICO,
            ]);
            VeolabAudit::recordAs('Tienda online', VeolabAudit::INSERCION, 'SINCLI', VeolabCodes::format('SINCLI', $codigo, $delegacion));

            return [$delegacion, $codigo, true];
        });
    }

    /** Comprueba el identificador antes de guardarlo (comando veolab:web-tienda). */
    public static function identificadorValido(string $identificador): bool
    {
        return (bool) preg_match(self::PATRON_IDENTIFICADOR, $identificador);
    }
}
