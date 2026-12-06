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

    /**
     * PUT /api/web/inicio/fichas {fichas, conocidas}: las fichas que quiere ver, en su orden, y
     * todas las que había para elegir (las que aparezcan después se le muestran sin preguntar).
     * Qué fichas existen y cuáles puede ver lo decide la web según sus permisos.
     */
    public function guardarFichas(Request $request)
    {
        $id = ['string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'];
        $datos = $request->validate([
            'fichas'      => 'present|array|max:40',
            'fichas.*'    => $id,
            'conocidas'   => 'present|array|max:40',
            'conocidas.*' => $id,
        ]);
        $request->attributes->get('web_cuenta')->forceFill(['inicio' => [
            'fichas'    => array_values(array_unique($datos['fichas'])),
            'conocidas' => array_values(array_unique($datos['conocidas'])),
        ]])->save();

        return response()->noContent();
    }

    /** DELETE /api/web/inicio/fichas: vuelve a las fichas de por defecto. */
    public function restablecerFichas(Request $request)
    {
        $request->attributes->get('web_cuenta')->forceFill(['inicio' => null])->save();

        return response()->noContent();
    }
}
