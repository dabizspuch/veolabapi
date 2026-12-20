<?php

namespace App\Http\Controllers;

use App\Support\VeolabDocuments;
use App\Support\VeolabWebAvisos;
use App\Support\VeolabWebFacturas;
use App\Support\VeolabWebPresupuestos;
use App\Support\VeolabWebRegistro;
use Illuminate\Http\Request;

/**
 * Facturas de Veolab Web (/api/web/facturas): las emitidas al usuario, su ficha y su PDF, solo para
 * consultar. Las reglas están en VeolabWebFacturas.
 */
class WebFacturaController extends Controller
{
    /** GET /api/web/facturas: listado paginado, con los años que tienen facturas. */
    public function index(Request $request)
    {
        $ctx = $this->contexto($request);
        $filtros = $request->validate([
            'grupo'  => 'nullable|in:pendientes,pagadas',
            'anio'   => 'nullable|integer|between:1990,2200',
            'q'      => 'nullable|string|max:100',
            'pagina' => 'nullable|integer|between:1,10000',
        ]);

        return response()->json(VeolabWebFacturas::listado($ctx, $filtros, (int) ($filtros['pagina'] ?? 1))
            + ['ver_cliente' => VeolabWebFacturas::verCliente($ctx)]);
    }

    /** GET /api/web/facturas/{id}: ficha. */
    public function show(Request $request, string $id)
    {
        $usuario = $request->attributes->get('web_usuario');
        $ficha = VeolabWebFacturas::ficha($this->contexto($request), $id, VeolabWebPresupuestos::contexto($usuario));
        abort_if($ficha === null, 404, 'Factura no encontrada');
        VeolabWebAvisos::documentoLeido($request->attributes->get('web_cuenta'), 'factura', $id);
        VeolabWebRegistro::lectura($request, 'FACFAC', $ficha['codigo']);

        return response()->json($ficha);
    }

    /** GET /api/web/facturas/{id}/pdf[?descargar=1]: el PDF guardado en la gestión documental. */
    public function pdf(Request $request, string $id)
    {
        $documento = VeolabWebFacturas::pdf($this->contexto($request), $id);
        if ($documento === null) {
            return response()->json(['message' => 'No encontrado'], 404);
        }

        $respuesta = VeolabDocuments::download($documento, (int) $documento->VER2COD, $documento->FATBZIP === 'T',
            ! $request->boolean('descargar'));
        // Es un documento del cliente: que no se guarde en cachés compartidas
        $respuesta->headers->set('Cache-Control', 'private, no-store');

        return $respuesta;
    }

    private function contexto(Request $request): array
    {
        $ctx = VeolabWebFacturas::contexto($request->attributes->get('web_usuario'));
        abort_if($ctx === null, 403, 'Sin acceso a Facturas');

        return $ctx;
    }
}
