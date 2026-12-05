<?php

namespace App\Http\Controllers;

use App\Support\VeolabWebInformes;
use Illuminate\Http\Request;

/**
 * Inicio de Veolab Web (/api/web/inicio): un resumen por cada módulo al que tiene acceso
 * el usuario, en una sola petición. Un módulo sin acceso va como null.
 */
class WebInicioController extends Controller
{
    /** GET /api/web/inicio */
    public function index(Request $request)
    {
        $ctx = VeolabWebInformes::contexto($request->attributes->get('web_usuario'));

        return response()->json([
            'informes' => $ctx === null ? null : VeolabWebInformes::resumen($ctx),
        ]);
    }
}
