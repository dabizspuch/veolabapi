<?php

namespace App\Http\Controllers;

use App\Support\VeolabDocuments;
use App\Support\VeolabWebInformes;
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
        $filtros = $request->validate([
            'q'        => 'nullable|string|max:100',
            'desde'    => 'nullable|date_format:Y-m-d',
            'hasta'    => 'nullable|date_format:Y-m-d',
            'estado'   => 'nullable|integer|between:0,7',
            'servicio' => 'nullable|string|max:300',
            'punto'    => 'nullable|string|max:50',
            'pagina'   => 'nullable|integer|between:1,10000',
        ]);

        return response()->json(VeolabWebInformes::listado($ctx, $filtros, (int) ($filtros['pagina'] ?? 1)));
    }

    /** GET /api/web/informes/filtros: opciones de los filtros y campos que ve el usuario. */
    public function filtros(Request $request)
    {
        $ctx = $this->contexto($request);

        return response()->json(VeolabWebInformes::filtros($ctx) + ['campos' => VeolabWebInformes::camposVisibles($ctx)]);
    }

    /** GET /api/web/informes/operaciones/{id}: ficha con resultados e informes. */
    public function show(Request $request, string $id)
    {
        $ficha = VeolabWebInformes::ficha($this->contexto($request), $id);

        return $ficha === null
            ? response()->json(['message' => 'No encontrado'], 404)
            : response()->json(['data' => $ficha]);
    }

    /** GET /api/web/informes/{id}/pdf[?descargar=1]: PDF del informe (en el navegador o descargado). */
    public function pdf(Request $request, string $id)
    {
        $documento = VeolabWebInformes::documento($this->contexto($request), $id);
        if ($documento === null) {
            return response()->json(['message' => 'No encontrado'], 404);
        }

        $respuesta = VeolabDocuments::download($documento, (int) $documento->VER2COD, $documento->FATBZIP === 'T',
            ! $request->boolean('descargar'));
        // Es un documento del cliente: que no se guarde en cachés compartidas
        $respuesta->headers->set('Cache-Control', 'private, no-store');

        return $respuesta;
    }

    /** Lo que puede ver el usuario de la sesión; 403 si su perfil no tiene Informes. */
    private function contexto(Request $request): array
    {
        $ctx = VeolabWebInformes::contexto($request->attributes->get('web_usuario'));
        abort_if($ctx === null, 403, 'Sin acceso a Informes');

        return $ctx;
    }
}
