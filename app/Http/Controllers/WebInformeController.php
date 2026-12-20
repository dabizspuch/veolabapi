<?php

namespace App\Http\Controllers;

use App\Support\VeolabDocuments;
use App\Support\VeolabWebAvisos;
use App\Support\VeolabWebInformes;
use App\Support\VeolabWebRegistro;
use App\Support\VeolabWebVista;
use Illuminate\Http\Request;

/**
 * Informes de Veolab Web (/api/web/informes): las operaciones del usuario,
 * su ficha con resultados y el PDF de sus informes. Las reglas de qué puede
 * ver cada usuario están en VeolabWebInformes.
 */
class WebInformeController extends Controller
{
    /** GET /api/web/informes: listado paginado con filtros. */
    public function index(Request $request)
    {
        $ctx = $this->contexto($request);
        $filtros = $request->validate($this->reglasFiltros() + ['pagina' => 'nullable|integer|between:1,10000']);

        return response()->json(VeolabWebInformes::listado($ctx, $filtros, (int) ($filtros['pagina'] ?? 1)));
    }

    /**
     * GET /api/web/informes/filtros[?cliente=id]: opciones de los filtros y campos que ve el
     * usuario. Con ?cliente, los puntos de muestreo son solo los de ese cliente (el personal del
     * laboratorio solo los recibe así).
     */
    public function filtros(Request $request)
    {
        $ctx = $this->contexto($request);
        $cliente = $request->validate(['cliente' => 'nullable|string|max:300'])['cliente'] ?? null;

        return response()->json(VeolabWebInformes::filtros($ctx, $cliente) + ['campos' => VeolabWebInformes::camposVisibles($ctx)]);
    }

    /**
     * GET /api/web/informes/exportar: las operaciones del listado con esos mismos filtros y orden
     * (hasta VeolabWebInformes::MAXIMO_EXPORTAR), con sus resultados, para que la web arme el CSV
     * o el Excel.
     */
    public function exportar(Request $request)
    {
        $ctx = $this->contexto($request);
        $exportacion = VeolabWebInformes::exportacion($ctx, $request->validate($this->reglasFiltros()));
        // En el registro de cambios, una lectura por exportación (no una por análisis)
        VeolabWebRegistro::lectura($request, 'LABOPE', 'Exportación: '.count($exportacion['data']).' análisis', false);

        return response()->json($exportacion);
    }

    /**
     * GET /api/web/informes/pdfs: los PDF de los informes del listado con esos filtros, en un ZIP
     * (hasta VeolabWebInformes::MAXIMO_PDFS). Cuántos van y si quedaron fuera otros, en las
     * cabeceras X-Veolab-Informes y X-Veolab-Truncado. Para un cliente quedan como vistos, igual
     * que al descargarlos de uno en uno.
     */
    public function pdfs(Request $request)
    {
        $ctx = $this->contexto($request);
        ['data' => $pdfs, 'truncado' => $truncado] = VeolabWebInformes::pdfsDelListado($ctx, $request->validate($this->reglasFiltros()));
        if ($pdfs === []) {
            return response()->json(['message' => 'No hay PDF de informes con estos filtros'], 404);
        }
        @set_time_limit(300);

        $zipPath = tempnam(sys_get_temp_dir(), 'veoinf');
        $temporales = [];
        try {
            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('No se ha podido crear el ZIP');
            }
            $nombres = [];
            foreach ($pdfs as $pdf) {
                $documento = $pdf['documento'];
                $temporales[] = $temporal = tempnam(sys_get_temp_dir(), 'veopdf');
                VeolabDocuments::saveTo($documento, (int) $documento->VER2COD, $documento->FATBZIP === 'T', $temporal);
                $nombre = $this->nombreEnZip($pdf['codigo'], (string) $documento->FATCTIP, $nombres);
                $zip->addFile($temporal, $nombre);
                // Los PDF ya van comprimidos: guardarlos tal cual es más rápido y ocupa casi lo mismo
                $zip->setCompressionName($nombre, \ZipArchive::CM_STORE);
            }
            if (! $zip->close()) {
                throw new \RuntimeException('No se ha podido crear el ZIP');
            }
        } catch (\Throwable $e) {
            // Sin esto, al destruirse el objeto se intentaría escribir el ZIP a medias
            if (isset($zip)) {
                $zip->unchangeAll();
                @$zip->close();
            }
            @unlink($zipPath);
            throw $e;
        } finally {
            foreach ($temporales as $temporal) {
                @unlink($temporal);
            }
        }

        $ids = array_column($pdfs, 'id');
        VeolabWebInformes::informesDescargados($ctx, $ids);
        $this->avisosLeidos($request, $ids);
        foreach ($pdfs as $pdf) {
            VeolabWebRegistro::lectura($request, 'LABINF', $pdf['codigo']);
        }

        $respuesta = response()->download($zipPath, 'informes.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
        $respuesta->headers->set('Cache-Control', 'private, no-store');
        $respuesta->headers->set('X-Veolab-Informes', (string) count($pdfs));
        $respuesta->headers->set('X-Veolab-Truncado', $truncado ? '1' : '0');

        return $respuesta;
    }

    /** Nombre del PDF dentro del ZIP: el código del informe, sin caracteres no válidos y sin repetir. */
    private function nombreEnZip(string $codigo, string $extension, array &$usados): string
    {
        $base = trim(preg_replace('~[\x00-\x1F\\\\/:*?"<>|]~', '_', $codigo));
        $base = $base === '' ? 'informe' : $base;
        $extension = strtolower(trim($extension)) ?: 'pdf';
        $nombre = "{$base}.{$extension}";
        for ($n = 2; isset($usados[strtolower($nombre)]); $n++) {
            $nombre = "{$base} ({$n}).{$extension}";
        }
        $usados[strtolower($nombre)] = true;

        return $nombre;
    }

    /** GET /api/web/informes/operaciones/{id}: ficha con resultados e informes. */
    public function show(Request $request, string $id)
    {
        $ficha = VeolabWebInformes::ficha($this->contexto($request), $id);
        if ($ficha !== null) {
            $this->avisosLeidos($request, array_column($ficha['informes'], 'id'), $id);
            VeolabWebRegistro::lectura($request, 'LABOPE', $ficha['codigo']);
        }

        return $ficha === null
            ? response()->json(['message' => 'No encontrado'], 404)
            : response()->json(['data' => $ficha]);
    }

    /**
     * GET /api/web/informes/operaciones/{id}/evolucion/{tecnica}: resultados de ese parámetro en el
     * punto de muestreo de la operación, a lo largo del tiempo.
     */
    public function evolucion(Request $request, string $id, string $tecnica)
    {
        $evolucion = VeolabWebInformes::evolucion($this->contexto($request), $id, $tecnica);

        return $evolucion === null
            ? response()->json(['message' => 'No encontrado'], 404)
            : response()->json($evolucion);
    }

    /** GET /api/web/informes/{id}/pdf[?descargar=1]: PDF del informe (en el navegador o descargado). */
    public function pdf(Request $request, string $id)
    {
        $documento = VeolabWebInformes::documento($this->contexto($request), $id);
        if ($documento === null) {
            return response()->json(['message' => 'No encontrado'], 404);
        }
        $this->avisosLeidos($request, [$id]);
        VeolabWebRegistro::lectura($request, 'LABINF', VeolabWebInformes::codigoInforme($id));

        $respuesta = VeolabDocuments::download($documento, (int) $documento->VER2COD, $documento->FATBZIP === 'T',
            ! $request->boolean('descargar'));
        // Es un documento del cliente: que no se guarde en cachés compartidas
        $respuesta->headers->set('Cache-Control', 'private, no-store');

        return $respuesta;
    }

    /** GET /api/web/informes/vista: vista guardada del usuario (null en lo que no ha personalizado). */
    public function vista(Request $request)
    {
        $ctx = $this->contexto($request);

        return response()->json(['data' => $this->vistaValida($ctx,
            VeolabWebVista::leer($request->attributes->get('web_usuario'), 'Informes'))]);
    }

    /** PUT /api/web/informes/vista: guarda columnas, filtros, panel y orden (lo que no ve, se descarta). */
    public function guardarVista(Request $request)
    {
        $ctx = $this->contexto($request);
        $datos = $request->validate([
            'columnas'       => 'present|array|max:30',
            'columnas.*'     => 'string|max:30',
            'filtros'        => 'present|array|max:30',
            'filtros.*'      => 'string|max:30',
            'panel_abierto'  => 'required|boolean',
            'orden'          => 'nullable|array',
            'orden.campo'    => 'required_with:orden|string|max:30',
            'orden.sentido'  => 'required_with:orden|in:asc,desc',
        ]);
        $vista = $this->vistaValida($ctx, $datos);
        VeolabWebVista::guardar($request->attributes->get('web_usuario'), 'Informes', $vista);

        return response()->json(['data' => $vista]);
    }

    /** DELETE /api/web/informes/vista: vuelve a la vista por defecto. */
    public function restablecerVista(Request $request)
    {
        $this->contexto($request);
        VeolabWebVista::restablecer($request->attributes->get('web_usuario'), 'Informes');

        return response()->noContent();
    }

    /** La vista con solo las columnas, filtros y orden que el perfil deja usar. */
    private function vistaValida(array $ctx, array $vista): array
    {
        $columnas = VeolabWebInformes::camposVisibles($ctx)['operacion'];
        $filtros = array_filter(array_keys(VeolabWebInformes::FILTROS), fn ($f) => VeolabWebInformes::filtroPermitido($ctx, $f));
        $orden = $vista['orden'] ?? null;

        return [
            'columnas'      => $vista['columnas'] === null ? null : array_values(array_unique(array_intersect($vista['columnas'], $columnas))),
            'filtros'       => $vista['filtros'] === null ? null : array_values(array_unique(array_intersect($vista['filtros'], $filtros))),
            'panel_abierto' => $vista['panel_abierto'] === null ? null : (bool) $vista['panel_abierto'],
            'orden'         => $orden && in_array($orden['campo'], VeolabWebInformes::ordenesPermitidos($ctx), true) ? $orden : null,
        ];
    }

    /**
     * Un cliente ha abierto estos informes: sus avisos quedan leídos (como el informe en Veolab).
     * Si ha abierto la ficha de la operación, también las notificaciones de Veolab de esta.
     */
    private function avisosLeidos(Request $request, array $informes, ?string $operacion = null): void
    {
        // Una página de otro sitio puede cargar el PDF con la cookie del cliente (un <img> o un
        // enlace): eso no es que lo haya leído (como en VeolabWebInformes::marcarVistos)
        if ((int) $request->attributes->get('web_usuario')->USUNTIP === 1
            && $request->headers->get('Sec-Fetch-Site') !== 'cross-site') {
            $cuenta = $request->attributes->get('web_cuenta');
            VeolabWebAvisos::informesLeidos($cuenta->laboratorio_id, $informes);
            if ($operacion !== null) {
                VeolabWebAvisos::operacionLeida($cuenta, $operacion);
            }
        }
    }

    /** Filtros y orden del listado (los mismos en la exportación). */
    private function reglasFiltros(): array
    {
        $reglas = [
            'q'           => 'nullable|string|max:100',
            'desde'       => 'nullable|date_format:Y-m-d',
            'hasta'       => 'nullable|date_format:Y-m-d',
            'estado'      => ['nullable', 'string', 'regex:/^[0-7](,[0-7])*$/'],
            'informe'     => 'nullable|string|max:100',
            'referencia'  => 'nullable|string|max:100',
            'servicio'    => 'nullable|string|max:300',
            'parametro'   => 'nullable|string|max:100',
            'matriz'      => 'nullable|string|max:100',
            'cliente'     => 'nullable|string|max:300',
            'punto'       => 'nullable|string|max:300',
            'lugar'       => 'nullable|string|max:100',
            'acreditados' => 'nullable|boolean',
            'nuevos'      => 'nullable|boolean',
            'con_pdf'     => 'nullable|boolean',
            'marca'       => 'nullable|string|max:100',
            'orden'       => 'nullable|string|max:30',
            'sentido'     => 'nullable|in:asc,desc',
        ];
        foreach (array_keys(VeolabWebInformes::FECHAS_FILTRO) as $fecha) {
            $reglas["{$fecha}_desde"] = 'nullable|date_format:Y-m-d';
            $reglas["{$fecha}_hasta"] = 'nullable|date_format:Y-m-d';
        }

        return $reglas;
    }

    /** Lo que puede ver el usuario de la sesión; 403 si su perfil no tiene Informes. */
    private function contexto(Request $request): array
    {
        $ctx = VeolabWebInformes::contexto($request->attributes->get('web_usuario'));
        abort_if($ctx === null, 403, 'Sin acceso a Informes');

        return $ctx;
    }
}
