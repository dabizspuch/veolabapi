<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\VeolabWebResultados;
use Illuminate\Http\Request;

/**
 * Resultados de Veolab Web (/api/web/resultados): la hoja de trabajo para introducir
 * resultados. Las reglas están en VeolabWebResultados; el cálculo, en ResultadoController.
 */
class WebResultadoController extends Controller
{
    /** GET /api/web/resultados/filtros: permisos y parámetros y secciones con pendientes. */
    public function filtros(Request $request)
    {
        return response()->json(VeolabWebResultados::filtros($this->contexto($request)));
    }

    /** GET /api/web/resultados/hoja?parametro=&seccion=&operacion=&mias=&todas=: las filas. */
    public function hoja(Request $request)
    {
        $datos = $request->validate([
            'parametro' => 'nullable|string|max:300',
            'seccion' => 'nullable|string|max:300',
            'operacion' => 'nullable|string|max:300',
            'mias' => 'nullable|boolean',
            'todas' => 'nullable|boolean',
        ]);
        $hoja = VeolabWebResultados::hoja($this->contexto($request), [
            'parametro' => $datos['parametro'] ?? null,
            'seccion' => $datos['seccion'] ?? null,
            'operacion' => $datos['operacion'] ?? null,
            'mias' => (bool) ($datos['mias'] ?? false),
            'todas' => (bool) ($datos['todas'] ?? false),
        ]);
        abort_if($hoja === null, 404, 'Filtro no válido');

        return response()->json($hoja);
    }

    /** GET /api/web/resultados/lectura?codigo=: la operación de una etiqueta leída o un número tecleado. */
    public function lectura(Request $request)
    {
        $datos = $request->validate(['codigo' => 'required|string|max:300']);
        $hallada = VeolabWebResultados::lectura($this->contexto($request), $datos['codigo']);
        abort_if($hallada === null, 404, 'Operación no encontrada');

        return response()->json($hallada);
    }

    /** GET /api/web/resultados/opciones: marcas y analistas del detalle de la fila, y si hay historial. */
    public function opciones(Request $request)
    {
        return response()->json(VeolabWebResultados::opciones($this->contexto($request)));
    }

    /** GET /api/web/resultados/historial?fila=: las modificaciones de una fila (con ACC_AUD). */
    public function historial(Request $request)
    {
        $datos = $request->validate(['fila' => 'required|string|max:400']);
        $historial = VeolabWebResultados::historial($this->contexto($request), $datos['fila']);
        abort_if($historial === null, 404, 'Sin historial');

        return response()->json($historial);
    }

    /** POST /api/web/resultados/calcular: cómo quedarían las filas con lo tecleado, sin grabar. */
    public function calcular(Request $request)
    {
        return response()->json(VeolabWebResultados::calcular($this->contexto($request), $this->operaciones($request)));
    }

    /** POST /api/web/resultados/guardar: graba lo tecleado, operación a operación. */
    public function guardar(Request $request)
    {
        try {
            return response()->json(VeolabWebResultados::guardar($this->contexto($request), $this->operaciones($request)));
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    private function operaciones(Request $request): array
    {
        $datos = $request->validate([
            'operaciones' => 'required|array|min:1|max:'.VeolabWebResultados::MAXIMO_OPERACIONES,
            'operaciones.*.id' => 'required|string|max:300',
            'operaciones.*.tecnicas' => 'required|array|min:1|max:200',
            'operaciones.*.tecnicas.*.tecnica' => 'required|string|max:300',
            'operaciones.*.tecnicas.*.valores' => 'nullable|array|max:100',
            'operaciones.*.tecnicas.*.valores.*' => 'nullable|string|max:255',
            'operaciones.*.tecnicas.*.originales' => 'nullable|array|max:100',
            'operaciones.*.tecnicas.*.originales.*' => 'nullable|string|max:255',
            'operaciones.*.tecnicas.*.recalcular' => 'nullable|boolean',
            // Detalle de la fila: marcas a mano por letra (id o null), fechas, analista y observaciones
            'operaciones.*.tecnicas.*.marcas' => 'nullable|array|max:100',
            'operaciones.*.tecnicas.*.marcas.*' => 'nullable|string|max:200',
            'operaciones.*.tecnicas.*.inicio' => 'nullable|date',
            'operaciones.*.tecnicas.*.fin' => 'nullable|date',
            'operaciones.*.tecnicas.*.analista' => 'nullable|string|max:200',
            'operaciones.*.tecnicas.*.observaciones' => 'nullable|string|max:255',
        ]);

        return $datos['operaciones'];
    }

    private function contexto(Request $request): array
    {
        $ctx = VeolabWebResultados::contexto($request->attributes->get('web_usuario'));
        abort_if($ctx === null, 403, 'Sin acceso a Resultados');

        return $ctx;
    }
}
