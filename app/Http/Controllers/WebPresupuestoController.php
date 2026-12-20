<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\VeolabDocuments;
use App\Support\VeolabWebAvisos;
use App\Support\VeolabWebPresupuestos;
use App\Support\VeolabWebRegistro;
use App\Support\VeolabWebSolicitudes;
use Illuminate\Http\Request;

/**
 * Presupuestos de Veolab Web (/api/web/presupuestos): los enviados al usuario, su ficha, su PDF y,
 * para clientes con escritura en VEN_PRE, aceptarlos o rechazarlos. Las reglas están en
 * VeolabWebPresupuestos.
 */
class WebPresupuestoController extends Controller
{
    /** GET /api/web/presupuestos: listado paginado. */
    public function index(Request $request)
    {
        $ctx = $this->contexto($request);
        $filtros = $request->validate([
            'grupo'  => 'nullable|in:por_responder,aceptados,cerrados',
            'q'      => 'nullable|string|max:100',
            'pagina' => 'nullable|integer|between:1,10000',
        ]);

        return response()->json(VeolabWebPresupuestos::listado($ctx, $filtros, (int) ($filtros['pagina'] ?? 1))
            + ['precios' => $ctx['precios'], 'ver_cliente' => VeolabWebPresupuestos::verCliente($ctx)]);
    }

    /** GET /api/web/presupuestos/{id}: ficha. */
    public function show(Request $request, string $id)
    {
        $usuario = $request->attributes->get('web_usuario');
        $ficha = VeolabWebPresupuestos::ficha($this->contexto($request), $id, VeolabWebSolicitudes::contexto($usuario));
        abort_if($ficha === null, 404, 'Presupuesto no encontrado');
        VeolabWebAvisos::documentoLeido($request->attributes->get('web_cuenta'), 'presupuesto', $id);
        VeolabWebRegistro::lectura($request, 'FACPRE', $ficha['codigo']);

        return response()->json($ficha);
    }

    /** GET /api/web/presupuestos/{id}/pdf[?descargar=1]: el PDF guardado en la gestión documental. */
    public function pdf(Request $request, string $id)
    {
        $documento = VeolabWebPresupuestos::pdf($this->contexto($request), $id);
        if ($documento === null) {
            return response()->json(['message' => 'No encontrado'], 404);
        }

        $respuesta = VeolabDocuments::download($documento, (int) $documento->VER2COD, $documento->FATBZIP === 'T',
            ! $request->boolean('descargar'));
        // Es un documento del cliente: que no se guarde en cachés compartidas
        $respuesta->headers->set('Cache-Control', 'private, no-store');

        return $respuesta;
    }

    /** POST /api/web/presupuestos/{id}/aceptar {orden_compra?, comentario?} */
    public function aceptar(Request $request, string $id)
    {
        $ctx = $this->contexto($request);
        abort_unless($ctx['escritura'], 403, 'No puedes responder presupuestos');
        $datos = $request->validate([
            'orden_compra' => 'nullable|string|max:20',
            'comentario'   => 'nullable|string|max:2000',
        ]);

        return $this->conReglas(function () use ($request, $ctx, $id, $datos) {
            abort_unless(VeolabWebPresupuestos::aceptar($request, $ctx, $id, (string) ($datos['orden_compra'] ?? ''),
                (string) ($datos['comentario'] ?? '')), 404, 'Presupuesto no encontrado');

            return response()->noContent();
        });
    }

    /** POST /api/web/presupuestos/{id}/rechazar {motivo?} */
    public function rechazar(Request $request, string $id)
    {
        $ctx = $this->contexto($request);
        abort_unless($ctx['escritura'], 403, 'No puedes responder presupuestos');
        $motivo = $request->validate(['motivo' => 'nullable|string|max:2000'])['motivo'] ?? '';

        return $this->conReglas(function () use ($request, $ctx, $id, $motivo) {
            abort_unless(VeolabWebPresupuestos::rechazar($request, $ctx, $id, (string) $motivo), 404, 'Presupuesto no encontrado');

            return response()->noContent();
        });
    }

    /** Una regla de negocio incumplida (ya respondido, vencido) es un 422 con su código. */
    private function conReglas(callable $accion)
    {
        try {
            return $accion();
        } catch (BusinessRuleException $e) {
            return response()->json($e->cuerpo(), 422);
        }
    }

    private function contexto(Request $request): array
    {
        $ctx = VeolabWebPresupuestos::contexto($request->attributes->get('web_usuario'));
        abort_if($ctx === null, 403, 'Sin acceso a Presupuestos');

        return $ctx;
    }
}
