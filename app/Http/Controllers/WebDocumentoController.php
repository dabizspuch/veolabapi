<?php

namespace App\Http\Controllers;

use App\Support\VeolabDocuments;
use App\Support\VeolabWebDocumentos;
use App\Support\VeolabWebRegistro;
use Illuminate\Http\Request;

/**
 * Documentos de Veolab Web (/api/web/documentos): las carpetas que el laboratorio comparte con el
 * usuario y sus documentos, solo para consultar. Las reglas están en VeolabWebDocumentos.
 */
class WebDocumentoController extends Controller
{
    /** GET /api/web/documentos/carpetas: las carpetas compartidas, con el padre de cada una. */
    public function carpetas(Request $request)
    {
        return response()->json(['data' => VeolabWebDocumentos::carpetas($this->contexto($request))]);
    }

    /** GET /api/web/documentos?carpeta= | ?q=: los documentos de una carpeta o la búsqueda en todas. */
    public function index(Request $request)
    {
        $ctx = $this->contexto($request);
        $filtros = $request->validate([
            'carpeta' => 'required_without:q|nullable|string|max:200',
            'q'       => 'required_without:carpeta|nullable|string|max:100',
        ]);
        $resultado = VeolabWebDocumentos::documentos($ctx, $filtros['carpeta'] ?? null, $filtros['q'] ?? null);
        abort_if($resultado === null, 404, 'Carpeta no encontrada');

        return response()->json($resultado);
    }

    /** GET /api/web/documentos/{id}/contenido[?descargar=1]: el documento (PDF e imágenes, en el navegador). */
    public function contenido(Request $request, string $id)
    {
        $doc = VeolabWebDocumentos::contenido($this->contexto($request), $id);
        if ($doc === null) {
            return response()->json(['message' => 'No encontrado'], 404);
        }
        $documento = $doc['documento'];
        VeolabWebRegistro::lectura($request, 'DOCFAT', VeolabDocuments::fullName((string) $documento->FATCNOM, $documento->FATCTIP));

        $respuesta = VeolabDocuments::download($documento, $doc['version'], $doc['comprimido'],
            $doc['inline'] && ! $request->boolean('descargar'));
        $respuesta->headers->set('Cache-Control', 'private, no-store');

        return $respuesta;
    }

    private function contexto(Request $request): array
    {
        $ctx = VeolabWebDocumentos::contexto($request->attributes->get('web_usuario'));
        abort_if($ctx === null, 403, 'Sin acceso a Documentos');

        return $ctx;
    }
}
