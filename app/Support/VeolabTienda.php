<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Tienda online de Veolab Web (/api/tienda/{tienda}): cualquiera, sin cuenta,
 * ve el catálogo del laboratorio y hace un pedido, que entra en Veolab como
 * una solicitud de origen T (tienda), pendiente y sin pagar. Una sola tienda
 * para todos los laboratorios: el identificador público de la URL
 * (users.tienda) dice de cuál es.
 *
 *  - Requisitos: tienda activa, módulo WEB, Veolab Web contratado y módulo SOL.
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

    /** Máximo de análisis distintos y de unidades por análisis en un pedido. */
    /** Observaciones del cliente genérico que crea veolab:web-tienda (así se reconoce). */
    public const OBS_GENERICO = 'Cliente genérico de la tienda online de Veolab Web: pedidos de compradores sin identificar';

    public const MAXIMO_LINEAS = 30;
    public const MAXIMO_CANTIDAD = 1000;

    /**
     * El laboratorio de la tienda, con 'dynamic' ya conectada a su BD, o null si no existe o no
     * tiene la tienda disponible (no se distingue el motivo: la tienda simplemente no está).
     */
    public static function abrir(string $identificador): ?User
    {
        $identificador = mb_strtolower(trim($identificador));
        if (! preg_match(self::PATRON_IDENTIFICADOR, $identificador)) {
            return null;
        }
        $laboratorio = User::where('tienda', $identificador)->where('tienda_activa', true)->first();
        if (! $laboratorio || (string) $laboratorio->tienda_cliente_codigo === '') {
            return null;
        }
        VeolabTenant::conectar($laboratorio->name);
        $db = DB::connection('dynamic');
        if (! VeolabWebUser::moduloWeb() || ! VeolabServicioWeb::contratado($laboratorio->name)
            || ! VeolabLicense::moduleActive('dynamic', $db->getDatabaseName(), 'SOL')) {
            return null;
        }
        $cliente = self::clienteTienda($laboratorio);
        $existe = $db->table('SINCLI')->where('DEL3COD', $cliente[0])->where('CLI1COD', $cliente[1])
            ->where(fn ($w) => $w->whereNull('CLIBBAJ')->orWhere('CLIBBAJ', '<>', 'T'))->exists();

        return $existe ? $laboratorio : null;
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
            'logo'           => $logo ? substr(md5($logo['contenido']), 0, 12) : null,
        ];
    }

    /**
     * Crea el pedido. $datos ya validados por el controlador: comprador {nombre, email, telefono,
     * nif, empresa, direccion, codigo_postal, poblacion, provincia}, lineas [{servicio, cantidad}],
     * envio (E: lo envía, R: recogida, L: la toma el laboratorio), fecha_recogida, franja, observaciones.
     */
    public static function pedido(User $laboratorio, array $datos, int $idioma): array
    {
        // Todo o nada: si el pedido no se puede crear, tampoco queda el cliente dado de alta
        return DB::connection('dynamic')->transaction(fn () => self::crearPedido($laboratorio, $datos, $idioma));
    }

    private static function crearPedido(User $laboratorio, array $datos, int $idioma): array
    {
        $ctx = self::contexto($laboratorio);
        $comprador = self::comprador($datos['comprador'] ?? []);
        [$cliente, $situacion] = self::clienteDelComprador($laboratorio, $comprador);

        $nota = match ($situacion) {
            'encontrado' => '',
            'creado'     => 'Pedido de la tienda online. Cliente dado de alta automáticamente con los datos del comprador: revísalo.',
            'varios'     => 'Pedido de la tienda online. El email del comprador es de varios clientes: asígnale el suyo.',
            default      => 'Pedido de la tienda online. El comprador no se ha podido identificar como cliente: complétalo con sus datos.',
        };
        $direccion = implode(', ', array_filter([$comprador['direccion'],
            trim($comprador['codigo_postal'].' '.$comprador['poblacion']), $comprador['provincia']]));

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

        $resultado = VeolabWebSolicitudes::crearPedidoTienda($ctx, $cliente, $solicitud, $comprador, $nota, $idioma);

        return $resultado + ['email' => $comprador['email']];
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
        ];
    }

    /**
     * Cliente del pedido y cómo se ha llegado a él: encontrado, creado, varios (el email es de
     * varios clientes) o generico (sin datos suficientes o sin poder crearlo).
     *
     * @return array{0: array{0: string, 1: string}, 1: string}
     */
    private static function clienteDelComprador(User $laboratorio, array $comprador): array
    {
        $db = DB::connection('dynamic');
        $tienda = self::clienteTienda($laboratorio);
        $activos = fn () => $db->table('SINCLI')->where(fn ($w) => $w->whereNull('CLIBBAJ')->orWhere('CLIBBAJ', '<>', 'T'));

        if ($comprador['nif'] !== '') {
            $porNif = $activos()->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(CLICNIF, ' ', ''), '-', ''), '.', '')) = ?", [$comprador['nif']])
                ->limit(2)->get(['DEL3COD', 'CLI1COD']);
            if ($porNif->count() === 1) {
                return [[(string) $porNif[0]->DEL3COD, (string) $porNif[0]->CLI1COD], 'encontrado'];
            }
            if ($porNif->count() > 1) {
                return [$tienda, 'varios'];
            }
        }

        // CLICEMA puede tener varios emails separados por «;», «,» o espacios
        $like = '%'.addcslashes($comprador['email'], '%_\\').'%';
        $candidatos = $activos()->where('CLICEMA', 'like', $like)->limit(50)->get(['DEL3COD', 'CLI1COD', 'CLICEMA'])
            ->filter(fn ($c) => in_array($comprador['email'],
                array_map('mb_strtolower', preg_split('/[;,\s]+/', trim((string) $c->CLICEMA))), true))
            ->values();
        if ($candidatos->count() === 1) {
            return [[(string) $candidatos[0]->DEL3COD, (string) $candidatos[0]->CLI1COD], 'encontrado'];
        }
        if ($candidatos->count() > 1) {
            return [$tienda, 'varios'];
        }

        if ($comprador['nombre'] === '' || $comprador['nif'] === '' || ! VeolabCodes::autonumeric('SINCLI')) {
            return [$tienda, 'generico'];
        }

        return [self::crearCliente($laboratorio, $comprador), 'creado'];
    }

    /** Alta del cliente del comprador, con la tarifa del cliente de la tienda (sus mismos precios). */
    private static function crearCliente(User $laboratorio, array $comprador): array
    {
        $db = DB::connection('dynamic');
        $tienda = self::clienteTienda($laboratorio);
        $delegacion = $tienda[0];
        $tarifa = $db->table('SINCLI')->where('DEL3COD', $tienda[0])->where('CLI1COD', $tienda[1])->first(['TAR2DEL', 'TAR2COD']);

        return $db->transaction(function () use ($db, $delegacion, $tarifa, $comprador) {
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
            ]);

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

            return [$delegacion, $codigo, true];
        });
    }

    /** Comprueba el identificador antes de guardarlo (comando veolab:web-tienda). */
    public static function identificadorValido(string $identificador): bool
    {
        return (bool) preg_match(self::PATRON_IDENTIFICADOR, $identificador);
    }
}
