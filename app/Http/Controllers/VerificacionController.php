<?php

namespace App\Http\Controllers;

use App\Support\ServerError;
use App\Support\VeolabVerificacion;
use Illuminate\Http\Request;
use Throwable;

/** Verificación de informes por QR (VeolabVerificacion), sin sesión. */
class VerificacionController extends Controller
{
    /** GET /api/verificar/{laboratorio}/{codigo}: lo que se emitió con ese código; 404 si no consta. */
    public function show(string $laboratorio, string $codigo)
    {
        try {
            $informe = VeolabVerificacion::consultar($laboratorio, $codigo);
        } catch (Throwable $e) {
            return ServerError::response('verificar informe', $e, 'No se ha podido comprobar el informe');
        }

        return $informe === null
            ? response()->json(['message' => 'No consta ningún informe con este código', 'codigo' => 'noConsta'], 404)
            : response()->json($informe)->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    /**
     * POST /api/verificacion-configuracion: Veolab pide la dirección que llevan los QR de sus informes al activarlos en
     * Configurar informes. Responde texto: «OK dirección» o «ERROR código».
     */
    public function configuracion(Request $request)
    {
        $datos = $request->validate(['bd' => 'required|string|max:100', 'codigo' => 'required|string|max:100']);

        return response(VeolabVerificacion::registrar($datos))->header('Content-Type', 'text/plain');
    }
}
