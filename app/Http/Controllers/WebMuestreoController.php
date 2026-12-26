<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Support\VeolabDocuments;
use App\Support\VeolabLanguage;
use App\Support\VeolabMuestreoAcreditado;
use App\Support\VeolabWebMuestreo;
use Illuminate\Http\Request;

/**
 * Muestreo de Veolab Web (/api/web/muestreo): la ruta del día del técnico, sus visitas y las
 * tomas. Las reglas están en VeolabWebMuestreo.
 */
class WebMuestreoController extends Controller
{
    /** GET /api/web/muestreo: el técnico, si organiza, los motivos de «no se pudo tomar» y los recolectores. */
    public function inicio(Request $request)
    {
        return response()->json(VeolabWebMuestreo::inicio($this->contexto($request)));
    }

    /** GET /api/web/muestreo/ruta?fecha=Y-m-d[&empleado=id]: las visitas del día, en orden. */
    public function ruta(Request $request)
    {
        $datos = $request->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'empleado' => 'nullable|string|max:200',
        ]);
        $ruta = VeolabWebMuestreo::ruta($this->contexto($request), $datos['fecha'], $datos['empleado'] ?? null);
        abort_if($ruta === null, 404, 'Tu usuario no tiene ficha de empleado');

        return response()->json($ruta);
    }

    /**
     * GET /api/web/muestreo/atrasadas?fecha=Y-m-d[&empleado=id]: las visitas de los 30 días antes de
     * la fecha (hoy en el dispositivo) con muestras aún por tomar.
     */
    public function atrasadas(Request $request)
    {
        $datos = $request->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'empleado' => 'nullable|string|max:200',
        ]);
        $atrasadas = VeolabWebMuestreo::atrasadas($this->contexto($request), $datos['fecha'], $datos['empleado'] ?? null);
        abort_if($atrasadas === null, 404, 'Tu usuario no tiene ficha de empleado');

        return response()->json($atrasadas);
    }

    /** GET /api/web/muestreo/semana?fecha=&empleado=: las visitas de los siete días desde la fecha. */
    public function semana(Request $request)
    {
        $datos = $request->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'empleado' => 'nullable|string|max:200',
        ]);
        $semana = VeolabWebMuestreo::semana($this->contexto($request), $datos['fecha'], $datos['empleado'] ?? null);
        abort_if($semana === null, 404, 'Tu usuario no tiene ficha de empleado');

        return response()->json($semana);
    }

    /**
     * GET /api/web/muestreo/mes?mes=Y-m[&empleado=id]: las visitas de plazo mensual aún sin día del
     * mes, las del mes anterior que se quedaron sin hacer y el resumen del mes.
     */
    public function mes(Request $request)
    {
        $datos = $request->validate([
            'mes' => 'required|date_format:Y-m',
            'empleado' => 'nullable|string|max:200',
        ]);
        $mes = VeolabWebMuestreo::mes($this->contexto($request), $datos['mes'], $datos['empleado'] ?? null);
        abort_if($mes === null, 404, 'Tu usuario no tiene ficha de empleado');

        return response()->json($mes);
    }

    /**
     * POST /api/web/muestreo/mes/fijar {visita, fecha}: da ese día a lo que queda por tomar de una
     * visita del mes; devuelve {visita} con el id de la visita de ese día.
     */
    public function fijarDia(Request $request)
    {
        $datos = $request->validate([
            'visita' => 'required|string|max:300',
            'fecha' => 'required|date_format:Y-m-d',
        ]);
        try {
            $fijada = VeolabWebMuestreo::fijarDia($this->contexto($request), $datos['visita'], $datos['fecha']);
        } catch (BusinessRuleException $e) {
            return response()->json($e->cuerpo(), 422);
        }
        abort_if($fijada === null, 404, 'Visita no encontrada');

        return response()->json(['visita' => $fijada[0], 'deshacer' => $fijada[1]]);
    }

    /**
     * POST /api/web/muestreo/mes/soltar {visita}: deshace fijar; las muestras de plazo mensual con
     * día fijado de esa visita suelta que siguen por tomar vuelven a su mes. Devuelve {visita}, la del mes.
     */
    public function soltarDia(Request $request)
    {
        $datos = $request->validate(['visita' => 'required|string|max:300']);
        $id = VeolabWebMuestreo::soltarDia($this->contexto($request), $datos['visita']);
        abort_if($id === null, 404, 'Visita no encontrada');

        return response()->json(['visita' => $id]);
    }

    /**
     * GET /api/web/muestreo/organizar?fecha=Y-m-d: el día de todos los muestreadores, con lo que está
     * sin asignar. Solo quien organiza (planificador).
     */
    public function organizar(Request $request)
    {
        $fecha = $request->validate(['fecha' => 'required|date_format:Y-m-d'])['fecha'];
        $dia = VeolabWebMuestreo::organizar($this->contexto($request), $fecha);
        abort_if($dia === null, 403, 'Sin acceso al planificador');

        return response()->json($dia);
    }

    /**
     * POST /api/web/muestreo/organizar/mover: pasa una visita a un día y a un muestreador (vacío,
     * sin asignar) en una posición de su ruta. Devuelve el id de la visita, ya como recogida.
     */
    public function mover(Request $request)
    {
        $datos = $request->validate([
            'visita' => 'required|string|max:300',
            'fecha' => 'required|date_format:Y-m-d',
            'recolector' => 'nullable|string|max:200',
            'posicion' => 'required|integer|min:0|max:1000',
        ]);
        try {
            $id = VeolabWebMuestreo::mover($this->contexto($request), $datos['visita'], $datos['fecha'],
                $datos['recolector'] ?? null, (int) $datos['posicion']);
        } catch (BusinessRuleException $e) {
            return response()->json($e->cuerpo(), 422);
        }
        abort_if($id === null, 404, 'Visita no encontrada');

        return response()->json(['visita' => $id]);
    }

    /** GET /api/web/muestreo/campos: los campos de la toma (pestaña Recolección y autodefinibles). */
    public function campos(Request $request)
    {
        return response()->json(['campos' => VeolabWebMuestreo::campos($this->contexto($request), VeolabLanguage::fromRequest($request))]);
    }

    /** GET /api/web/muestreo/clientes?q=: clientes para una nueva toma. */
    public function clientes(Request $request)
    {
        $q = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? '';

        return response()->json(['clientes' => VeolabWebMuestreo::clientes($this->contexto($request), (string) $q)]);
    }

    /** GET /api/web/muestreo/clientes/{id}/puntos: puntos de muestreo del cliente. */
    public function puntos(Request $request, string $id)
    {
        $puntos = VeolabWebMuestreo::puntosCliente($this->contexto($request), $id);
        abort_if($puntos === null, 404, 'Cliente no encontrado');

        return response()->json(['puntos' => $puntos]);
    }

    /** GET /api/web/muestreo/cerca?latitud&longitud: puntos de muestreo cercanos. */
    public function cerca(Request $request)
    {
        $datos = $request->validate([
            'latitud' => 'required|numeric|between:-90,90',
            'longitud' => 'required|numeric|between:-180,180',
        ]);

        return response()->json(['puntos' => VeolabWebMuestreo::puntosCerca($this->contexto($request),
            (float) $datos['latitud'], (float) $datos['longitud'])]);
    }

    /**
     * GET /api/web/muestreo/lectura?codigo=: la muestra de una etiqueta leída (código o QR entero);
     * {visita, muestra, estado}. 404 si no es de ninguna muestra que pueda ver.
     */
    public function lectura(Request $request)
    {
        $datos = $request->validate(['codigo' => 'required|string|max:300']);
        $hallada = VeolabWebMuestreo::lectura($this->contexto($request), $datos['codigo']);
        abort_if($hallada === null, 404, 'Etiqueta no encontrada');

        return response()->json($hallada);
    }

    /** GET /api/web/muestreo/visitas/{id}: una visita con sus muestras. */
    public function visita(Request $request, string $id)
    {
        $visita = VeolabWebMuestreo::visita($this->contexto($request), $id);
        abort_if($visita === null, 404, 'Visita no encontrada');

        return response()->json($visita);
    }

    /** PUT /api/web/muestreo/visitas/{id}: llegada, salida, quién firma y posición al llegar. */
    public function actualizarVisita(Request $request, string $id)
    {
        $datos = $request->validate([
            'llegada' => 'sometimes|nullable|date',
            'salida' => 'sometimes|nullable|date',
            'firma' => 'sometimes|nullable|string|max:100',
            'firmada' => 'sometimes|nullable|date',
            // PNG en base64: una firma a mano ocupa pocas decenas de kB
            'firma_imagen' => 'sometimes|nullable|string|max:700000',
            'latitud' => 'sometimes|nullable|numeric|between:-90,90',
            'longitud' => 'sometimes|nullable|numeric|between:-180,180',
        ]);
        try {
            $hecho = VeolabWebMuestreo::actualizarVisita($this->contexto($request), $id, $datos);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        abort_unless($hecho, 404, 'Visita no encontrada');

        return response()->json(VeolabWebMuestreo::visita($this->contexto($request), $id));
    }

    /** GET /api/web/muestreo/visitas/{id}/firma: la firma dibujada del cliente (PNG). */
    public function firma(Request $request, string $id)
    {
        $png = VeolabWebMuestreo::firmaVisita($this->contexto($request), $id);
        abort_if($png === null, 404, 'Sin firma');

        return response($png, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-cache']);
    }

    /** GET /api/web/muestreo/muestras/{id}/toma: lo que se hizo al tomar la muestra, para verlo. */
    public function toma(Request $request, string $id)
    {
        $toma = VeolabWebMuestreo::tomaDeMuestra($this->contexto($request), $id, VeolabLanguage::fromRequest($request));
        abort_if($toma === null, 404, 'Toma no encontrada');

        return response()->json($toma);
    }

    /**
     * PUT /api/web/muestreo/muestras/{id}/toma: corrige lo anotado al tomarla (tomada, campos,
     * medidas) mientras la muestra no se ha recibido en el laboratorio; devuelve la toma.
     */
    public function corregirToma(Request $request, string $id)
    {
        $datos = $request->validate([
            'tomada' => 'required|date',
            'campos' => 'nullable|array',
            'medidas' => 'nullable|array',
            'medidas.*' => 'nullable|string|max:255',
            'motivo' => 'nullable|string|max:255',
        ] + self::ACREDITADO);
        $ctx = $this->contexto($request);
        $idioma = VeolabLanguage::fromRequest($request);
        try {
            $hecho = VeolabWebMuestreo::corregirToma($ctx, $id, $datos, $idioma);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        abort_if($hecho === null, 404, 'Toma no encontrada');
        abort_if($hecho === false, 409, 'La muestra ya se ha recibido en el laboratorio: la corrige el laboratorio');

        return response()->json(VeolabWebMuestreo::tomaDeMuestra($ctx, $id, $idioma) + ['avisos' => VeolabWebMuestreo::avisos()]);
    }

    /** POST /api/web/muestreo/visitas/{id}/reabrir {motivo}: quita la firma de una visita bloqueada; la devuelve. */
    public function reabrirVisita(Request $request, string $id)
    {
        $motivo = $request->validate(['motivo' => 'required|string|max:255'])['motivo'];
        $ctx = $this->contexto($request);
        try {
            $hecho = VeolabWebMuestreo::reabrirVisita($ctx, $id, $motivo);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        abort_if($hecho === null, 404, 'Visita no encontrada');

        return response()->json(VeolabWebMuestreo::visita($ctx, $id));
    }

    /** GET /api/web/muestreo/procedimientos/{id}: el PDF en vigor de un procedimiento de muestreo. */
    public function procedimiento(Request $request, string $id)
    {
        $documento = VeolabMuestreoAcreditado::documentoDe($this->contexto($request), $id);
        abort_if($documento === null, 404, 'Procedimiento sin documento');
        $respuesta = VeolabDocuments::download($documento[0], $documento[1], $documento[0]->FATBZIP === 'T', true);
        $respuesta->headers->set('Cache-Control', 'private, no-cache');

        return $respuesta;
    }

    /** GET /api/web/muestreo/mi-firma: la firma del usuario (BMP, JPG o GIF), para el acta. */
    public function miFirma(Request $request)
    {
        $firma = VeolabMuestreoAcreditado::firmaUsuario($this->contexto($request));
        abort_if($firma === null, 404, 'Sin firma');

        return response($firma[0], 200, ['Content-Type' => $firma[1], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** GET /api/web/muestreo/fotos/{id}: una foto guardada de una toma o de una visita (JPEG). */
    public function verFoto(Request $request, string $id)
    {
        $documento = VeolabWebMuestreo::fotoGuardada($this->contexto($request), $id);
        abort_if($documento === null, 404, 'Foto no encontrada');
        $respuesta = VeolabDocuments::download($documento, (int) $documento->VER2COD, $documento->FATBZIP === 'T', true);
        $respuesta->headers->set('Cache-Control', 'private, max-age=86400');

        return $respuesta;
    }

    /** GET /api/web/muestreo/visitas/{id}/actas/{acta}: un acta guardada de la visita (PDF). */
    public function acta(Request $request, string $id, string $acta)
    {
        $documento = VeolabWebMuestreo::actaVisita($this->contexto($request), $id, $acta);
        abort_if($documento === null, 404, 'Acta no encontrada');
        $respuesta = VeolabDocuments::download($documento, (int) $documento->VER2COD, $documento->FATBZIP === 'T', true);
        $respuesta->headers->set('Cache-Control', 'private, no-store');

        return $respuesta;
    }

    /**
     * POST /api/web/muestreo/fotos: foto hecha en campo (JPEG en base64), de una toma (`toma`: el
     * uuid con el que se envió) o de una visita que es una recogida (`visita`).
     */
    public function foto(Request $request)
    {
        $datos = $request->validate([
            'uuid' => 'required|uuid',
            // foto (JPEG) o acta (PDF de la visita a una recogida)
            'tipo' => 'nullable|in:foto,acta',
            'toma' => 'required_without_all:visita,muestra|nullable|uuid',
            'visita' => 'required_without_all:toma,muestra|nullable|string|max:300',
            // Una toma ya hecha (también fuera de la web), por su muestra
            'muestra' => 'required_without_all:toma,visita|nullable|string|max:300',
            'tomada' => 'required|date',
            'descripcion' => 'nullable|string|max:255',
            // Unos 8 MB de base64; la web la reduce antes a unos cientos de kB
            'contenido' => 'required|string|max:11000000',
        ]);
        try {
            $nombre = VeolabWebMuestreo::guardarFoto($this->contexto($request), $datos);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        abort_if($nombre === null, 404, 'Toma o visita no encontrada');

        return response()->json(['documento' => $nombre], 201);
    }

    /** POST /api/web/muestreo/muestras/{id}/tomar: toma una muestra prevista o no programada. */
    public function tomar(Request $request, string $id)
    {
        $datos = $this->validarToma($request);
        try {
            $codigo = VeolabWebMuestreo::tomar($this->contexto($request), $id, $datos, VeolabLanguage::fromRequest($request));
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        abort_if($codigo === null, 404, 'La muestra ya no está por tomar: puede que ya se haya tomado, que se haya anulado o que ahora sea de otro muestreador');

        return response()->json(['operacion' => $codigo, 'avisos' => VeolabWebMuestreo::avisos()]);
    }

    /** POST /api/web/muestreo/tomas: nueva toma, sin programar. */
    public function nuevaToma(Request $request)
    {
        $datos = $this->validarToma($request) + $request->validate([
            'cliente' => 'required|string|max:300',
            'punto' => 'nullable|integer|min:1',
            'descripcion' => 'nullable|string|max:255',
            'visita' => 'nullable|string|max:300',
        ]);
        try {
            $codigo = VeolabWebMuestreo::nuevaToma($this->contexto($request), $datos, VeolabLanguage::fromRequest($request));
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        abort_if($codigo === null, 404, 'Cliente o punto no encontrado');

        return response()->json(['operacion' => $codigo, 'avisos' => VeolabWebMuestreo::avisos()], 201);
    }

    /** POST /api/web/muestreo/muestras/{id}/no-tomada: no se pudo tomar, con su motivo. */
    public function noTomada(Request $request, string $id)
    {
        $datos = $request->validate([
            'motivo' => 'required|string|max:100',
            'observaciones' => 'nullable|string|max:255',
            'cuando' => 'nullable|date',
        ]);
        try {
            $hecho = VeolabWebMuestreo::noTomada($this->contexto($request), $id, $datos['motivo'], $datos['observaciones'] ?? null,
                $datos['cuando'] ?? null);
        } catch (BusinessRuleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        abort_unless($hecho, 404, 'La muestra ya no está por tomar: puede que ya se haya tomado, que se haya anulado o que ahora sea de otro muestreador');

        return response()->noContent();
    }

    /** DELETE /api/web/muestreo/muestras/{id}/no-tomada: vuelve a estar pendiente. */
    public function deshacerNoTomada(Request $request, string $id)
    {
        abort_unless(VeolabWebMuestreo::deshacerNoTomada($this->contexto($request), $id), 404, 'Muestra no encontrada');

        return response()->noContent();
    }

    /**
     * Muestreo acreditado, todo opcional: el procedimiento ('' = ninguno), quién la tomó (solo de quien
     * organiza), el equipo de cada medida y la hora del dispositivo al guardar.
     */
    private const ACREDITADO = [
        'procedimiento' => 'nullable|string|max:300',
        'tomador' => 'nullable|string|max:300',
        'equipos' => 'nullable|array',
        'equipos.*' => 'nullable|string|max:300',
        'registrada' => 'nullable|date',
    ];

    private function validarToma(Request $request): array
    {
        return $request->validate([
            'uuid' => 'required|uuid',
            'tomada' => 'required|date',
            'latitud' => 'nullable|numeric|between:-90,90',
            'longitud' => 'nullable|numeric|between:-180,180',
            // Con la posición: pasarla al punto de muestreo si aún no tiene coordenadas
            'guardar_en_punto' => 'sometimes|boolean',
            'campos' => 'nullable|array',
            'medidas' => 'nullable|array',
            'medidas.*' => 'nullable|string|max:255',
            'etiquetas' => 'nullable|array|max:20',
            'etiquetas.*' => 'string|max:300',
            'hora_editada' => 'nullable|boolean',
        ] + self::ACREDITADO);
    }

    private function contexto(Request $request): array
    {
        $ctx = VeolabWebMuestreo::contexto($request->attributes->get('web_usuario'));
        abort_if($ctx === null, 403, 'Sin acceso a Muestreo');

        return $ctx;
    }
}
