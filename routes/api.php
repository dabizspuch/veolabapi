<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\TiendaController;
use App\Http\Controllers\VerificacionController;
use App\Http\Controllers\WebAuthController;
use App\Http\Controllers\WebInformeController;
use App\Http\Controllers\WebPresupuestoController;
use App\Http\Controllers\WebDocumentoController;
use App\Http\Controllers\WebFacturaController;
use App\Http\Controllers\WebSolicitudController;
use App\Http\Controllers\WebAvisoController;
use App\Http\Controllers\WebInicioController;
use App\Http\Controllers\WebMensajeController;
use App\Http\Controllers\WebMuestreoController;
use App\Http\Controllers\WebResultadoController;
use App\Http\Middleware\WebCondiciones;
use App\Http\Middleware\WebSesion;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Autenticación
|--------------------------------------------------------------------------
*/
// Máximo 5 intentos por minuto y nombre de laboratorio + IP (fuerza bruta).
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('auth:sanctum');

/*
|--------------------------------------------------------------------------
| Veolab Web
|--------------------------------------------------------------------------
| Cada persona entra con su cuenta (email) y una sesión por cookie, solo
| desde los dominios de SANCTUM_STATEFUL_DOMAINS. Estas rutas aplican el
| perfil y el cliente del usuario; una sesión web no puede usar /api/v2.
*/
/*
|--------------------------------------------------------------------------
| Tienda online de Veolab Web (sin sesión)
|--------------------------------------------------------------------------
| Cualquiera ve el catálogo del laboratorio y hace un pedido, que entra como
| solicitud de la tienda. {tienda} es el identificador público (users.tienda).
*/
Route::prefix('tienda/{tienda}')->middleware('throttle:tienda')->group(function () {
    Route::get('/', [TiendaController::class, 'show']);
    Route::get('/servicios', [TiendaController::class, 'servicios']);
    Route::get('/logo', [TiendaController::class, 'logo']);
    Route::post('/pedidos', [TiendaController::class, 'pedido'])->middleware('throttle:tienda-pedido');
    Route::get('/pedidos/{token}', [TiendaController::class, 'muestras']);
    Route::get('/pedidos/{token}/plantillas/{plantilla}', [TiendaController::class, 'plantilla'])->whereNumber('plantilla');
    Route::put('/pedidos/{token}/muestras', [TiendaController::class, 'guardarMuestras'])->middleware('throttle:tienda-comprador');
    Route::post('/pedidos/{token}/bonos/{bono}', [TiendaController::class, 'gastarBono'])->middleware('throttle:tienda-comprador');
    Route::match(['get', 'post'], '/pagos/{token}', [TiendaController::class, 'pago']);
    Route::post('/pagos/{token}/reintento', [TiendaController::class, 'reintento'])->middleware('throttle:tienda-comprador');
});
// Veolab registra la tienda de su laboratorio (Configurar tienda): se identifica con un código de un solo uso de su propia BD
Route::post('tienda-configuracion', [TiendaController::class, 'configuracion'])->middleware('throttle:tienda-configuracion');
// Veolab avisa al comprador de que su pedido ya consta como pagado, con el mismo tipo de código
Route::post('tienda-pagado', [TiendaController::class, 'pagado'])->middleware('throttle:tienda-configuracion');
// «Ver ejemplo» de una plantilla de muestras (Configurar tienda), con el mismo tipo de código; el enlace caduca
Route::post('tienda-plantilla', [TiendaController::class, 'enlacePlantilla'])->middleware('throttle:tienda-configuracion');
Route::get('tienda-plantilla/{token}', [TiendaController::class, 'ejemploPlantilla'])->middleware('throttle:tienda');
// Aviso de Redsys: llega de sus servidores (todos los laboratorios desde las mismas direcciones)
Route::post('tienda/{tienda}/redsys', [TiendaController::class, 'redsys'])->middleware('throttle:600,1');

// Verificación de informes por QR (página /v): pública. Veolab pide antes la dirección que llevan los suyos
Route::get('verificar/{laboratorio}/{codigo}', [VerificacionController::class, 'show'])->middleware('throttle:verificar');
Route::post('verificacion-configuracion', [VerificacionController::class, 'configuracion'])->middleware('throttle:tienda-configuracion');

Route::prefix('web')->group(function () {
    Route::post('/login', [WebAuthController::class, 'login'])->middleware('throttle:web-login');
    Route::post('/enlace', [WebAuthController::class, 'enlace'])->middleware('throttle:web-enlace');
    Route::post('/enlace/verificar', [WebAuthController::class, 'verificarEnlace'])->middleware('throttle:web-enlace-verificar');

    Route::middleware([WebSesion::class, 'throttle:web-general'])->group(function () {
        Route::post('/logout', [WebAuthController::class, 'logout'])->name('web.logout');
        Route::get('/me', [WebAuthController::class, 'me']);
        Route::get('/delegacion/logo', [WebAuthController::class, 'logo']);
        Route::put('/contrasena', [WebAuthController::class, 'contrasena'])->middleware('throttle:web-contrasena');
        Route::post('/condiciones', [WebAuthController::class, 'aceptarCondiciones']);

        // Todo lo demás exige haber aceptado la versión vigente de las condiciones de uso
        Route::middleware(WebCondiciones::class)->group(function () {
        Route::get('/inicio', [WebInicioController::class, 'index']);
        Route::put('/inicio/fichas', [WebInicioController::class, 'guardarFichas']);
        Route::delete('/inicio/fichas', [WebInicioController::class, 'restablecerFichas']);

        // Avisos: campana, preferencias de email y suscripciones push de los dispositivos
        Route::get('/avisos', [WebAvisoController::class, 'index']);
        Route::post('/avisos/leidos', [WebAvisoController::class, 'leidos']);
        Route::put('/avisos/preferencias', [WebAvisoController::class, 'preferencias']);
        Route::post('/avisos/push', [WebAvisoController::class, 'suscribir'])->middleware('throttle:web-push');
        Route::delete('/avisos/push', [WebAvisoController::class, 'desuscribir']);

        // Informes (LAB_INF): operaciones del usuario, su ficha y el PDF de sus informes
        Route::get('/informes', [WebInformeController::class, 'index']);
        Route::get('/informes/filtros', [WebInformeController::class, 'filtros']);
        Route::get('/informes/exportar', [WebInformeController::class, 'exportar'])->middleware('throttle:web-exportar');
        Route::get('/informes/pdfs', [WebInformeController::class, 'pdfs'])->middleware('throttle:web-pdfs');
        Route::get('/informes/vista', [WebInformeController::class, 'vista']);
        Route::put('/informes/vista', [WebInformeController::class, 'guardarVista']);
        Route::delete('/informes/vista', [WebInformeController::class, 'restablecerVista']);
        Route::get('/informes/operaciones/{id}', [WebInformeController::class, 'show']);
        Route::get('/informes/operaciones/{id}/evolucion/{tecnica}', [WebInformeController::class, 'evolucion']);
        Route::get('/informes/{id}/pdf', [WebInformeController::class, 'pdf'])->middleware('throttle:web-descargas');

        // Solicitudes (LAB_SOL): las del usuario, su ficha y, para clientes, pedir, modificar y cancelar
        Route::get('/solicitudes', [WebSolicitudController::class, 'index']);
        Route::get('/solicitudes/catalogo', [WebSolicitudController::class, 'catalogo']);
        Route::get('/solicitudes/servicios', [WebSolicitudController::class, 'servicios']);
        Route::post('/solicitudes', [WebSolicitudController::class, 'store'])->middleware('throttle:web-solicitudes');
        Route::get('/solicitudes/bonos', [WebSolicitudController::class, 'bonos']);
        Route::post('/solicitudes/bonos/{bono}', [WebSolicitudController::class, 'gastarBono'])->middleware('throttle:web-solicitudes');
        Route::get('/solicitudes/{id}', [WebSolicitudController::class, 'show']);
        Route::put('/solicitudes/{id}', [WebSolicitudController::class, 'update'])->middleware('throttle:web-solicitudes');
        Route::get('/solicitudes/{id}/muestras', [WebSolicitudController::class, 'muestras']);
        Route::get('/solicitudes/{id}/plantillas/{plantilla}', [WebSolicitudController::class, 'plantilla'])->whereNumber('plantilla');
        Route::put('/solicitudes/{id}/muestras', [WebSolicitudController::class, 'guardarMuestras'])->middleware('throttle:web-solicitudes');
        Route::post('/solicitudes/{id}/cancelar', [WebSolicitudController::class, 'cancelar'])->middleware('throttle:web-solicitudes');

        // Presupuestos (VEN_PRE): los enviados al usuario, su ficha, su PDF y, para clientes, aceptar o rechazar
        Route::get('/presupuestos', [WebPresupuestoController::class, 'index']);
        Route::get('/presupuestos/{id}', [WebPresupuestoController::class, 'show']);
        Route::get('/presupuestos/{id}/pdf', [WebPresupuestoController::class, 'pdf'])->middleware('throttle:web-descargas');
        Route::post('/presupuestos/{id}/aceptar', [WebPresupuestoController::class, 'aceptar'])->middleware('throttle:web-solicitudes');
        Route::post('/presupuestos/{id}/rechazar', [WebPresupuestoController::class, 'rechazar'])->middleware('throttle:web-solicitudes');
        Route::get('/facturas', [WebFacturaController::class, 'index']);
        Route::get('/facturas/{id}', [WebFacturaController::class, 'show']);
        Route::get('/facturas/{id}/pdf', [WebFacturaController::class, 'pdf'])->middleware('throttle:web-descargas');
        Route::get('/documentos/carpetas', [WebDocumentoController::class, 'carpetas']);
        Route::get('/documentos', [WebDocumentoController::class, 'index']);
        Route::get('/documentos/{id}/contenido', [WebDocumentoController::class, 'contenido'])->middleware('throttle:web-descargas');

        // Mensajes (MEN_MEN, solo clientes): la conversación con el laboratorio en la mensajería de Veolab
        Route::get('/mensajes', [WebMensajeController::class, 'index']);
        Route::post('/mensajes', [WebMensajeController::class, 'store'])->middleware('throttle:web-mensajes');

        // Resultados (LAB_RES): la hoja de trabajo del laboratorio, el cálculo sin grabar y el guardado
        Route::get('/resultados/filtros', [WebResultadoController::class, 'filtros']);
        Route::get('/resultados/hoja', [WebResultadoController::class, 'hoja']);
        Route::get('/resultados/muestras', [WebResultadoController::class, 'muestras']);
        Route::get('/resultados/buscar', [WebResultadoController::class, 'buscar'])->middleware('throttle:web-muestreo');
        Route::get('/resultados/opciones', [WebResultadoController::class, 'opciones']);
        Route::get('/resultados/historial', [WebResultadoController::class, 'historial']);
        Route::get('/resultados/lectura', [WebResultadoController::class, 'lectura'])->middleware('throttle:web-muestreo');
        Route::post('/resultados/calcular', [WebResultadoController::class, 'calcular'])->middleware('throttle:web-resultados');
        Route::post('/resultados/guardar', [WebResultadoController::class, 'guardar'])->middleware('throttle:web-resultados');

        // Muestreo (LAB_MUE): la ruta del día del técnico, sus visitas y las tomas
        Route::get('/muestreo', [WebMuestreoController::class, 'inicio']);
        Route::get('/muestreo/ruta', [WebMuestreoController::class, 'ruta']);
        Route::get('/muestreo/semana', [WebMuestreoController::class, 'semana']);
        Route::get('/muestreo/atrasadas', [WebMuestreoController::class, 'atrasadas']);
        Route::get('/muestreo/mes', [WebMuestreoController::class, 'mes']);
        Route::post('/muestreo/mes/fijar', [WebMuestreoController::class, 'fijarDia'])->middleware('throttle:web-muestreo');
        Route::post('/muestreo/mes/soltar', [WebMuestreoController::class, 'soltarDia'])->middleware('throttle:web-muestreo');
        Route::get('/muestreo/organizar', [WebMuestreoController::class, 'organizar']);
        Route::post('/muestreo/organizar/mover', [WebMuestreoController::class, 'mover'])->middleware('throttle:web-muestreo');
        Route::get('/muestreo/campos', [WebMuestreoController::class, 'campos']);
        Route::get('/muestreo/clientes', [WebMuestreoController::class, 'clientes']);
        Route::get('/muestreo/clientes/{id}/puntos', [WebMuestreoController::class, 'puntos']);
        Route::get('/muestreo/cerca', [WebMuestreoController::class, 'cerca'])->middleware('throttle:web-muestreo');
        Route::get('/muestreo/lectura', [WebMuestreoController::class, 'lectura'])->middleware('throttle:web-muestreo');
        Route::get('/muestreo/visitas/{id}', [WebMuestreoController::class, 'visita']);
        Route::put('/muestreo/visitas/{id}', [WebMuestreoController::class, 'actualizarVisita'])->middleware('throttle:web-muestreo');
        Route::get('/muestreo/visitas/{id}/firma', [WebMuestreoController::class, 'firma'])->middleware('throttle:web-descargas');
        Route::post('/muestreo/visitas/{id}/reabrir', [WebMuestreoController::class, 'reabrirVisita'])->middleware('throttle:web-muestreo');
        Route::get('/muestreo/procedimientos/{id}', [WebMuestreoController::class, 'procedimiento'])->middleware('throttle:web-descargas');
        Route::get('/muestreo/mi-firma', [WebMuestreoController::class, 'miFirma'])->middleware('throttle:web-descargas');
        Route::get('/muestreo/visitas/{id}/actas/{acta}', [WebMuestreoController::class, 'acta'])->middleware('throttle:web-descargas');
        Route::post('/muestreo/fotos', [WebMuestreoController::class, 'foto'])->middleware('throttle:web-fotos');
        Route::get('/muestreo/fotos/{id}', [WebMuestreoController::class, 'verFoto'])->middleware('throttle:web-descargas');
        Route::get('/muestreo/muestras/{id}/toma', [WebMuestreoController::class, 'toma']);
        Route::put('/muestreo/muestras/{id}/toma', [WebMuestreoController::class, 'corregirToma'])->middleware('throttle:web-muestreo');
        Route::post('/muestreo/tomas', [WebMuestreoController::class, 'nuevaToma'])->middleware('throttle:web-muestreo');
        Route::post('/muestreo/muestras/{id}/tomar', [WebMuestreoController::class, 'tomar'])->middleware('throttle:web-muestreo');
        Route::post('/muestreo/muestras/{id}/no-tomada', [WebMuestreoController::class, 'noTomada'])->middleware('throttle:web-muestreo');
        Route::delete('/muestreo/muestras/{id}/no-tomada', [WebMuestreoController::class, 'deshacerNoTomada'])->middleware('throttle:web-muestreo');
        });
    });
});

/*
|--------------------------------------------------------------------------
| API v2
|--------------------------------------------------------------------------
| Rediseño con claves nombradas en query string. Un único endpoint de
| colección por entidad (GET lista o registro único según la clave),
| POST crea, PUT/DELETE actúan sobre la clave completa en query string.
| Respuestas siempre {data, meta}. Ver docs/v2/CONVENCIONES.md.
*/
Route::prefix('v2')->middleware(['auth:sanctum', \App\Http\Middleware\SetClientDatabase::class])->group(function () {

    $ns = 'App\\Http\\Controllers\\';

    // Recurso CRUD estándar: claves en query string (GET lista o registro único,
    // POST crea, PUT/DELETE actúan sobre la clave completa).
    $resource = function (string $slug, string $controller) use ($ns) {
        Route::get($slug, [$ns.$controller, 'index']);
        Route::post($slug, [$ns.$controller, 'store']);
        Route::put($slug, [$ns.$controller, 'update']);
        Route::delete($slug, [$ns.$controller, 'destroy']);
    };

    // --- Tablas sencillas (2 claves, salvo delegaciones/auditorías que son de 1) ---
    $resource('/clientes', 'ClienteController');
    $resource('/tipos-cliente', 'TipoClienteController');
    $resource('/tipos-evaluacion', 'TipoEvaluacionController');
    $resource('/tipos-operacion', 'TipoOperacionController');
    $resource('/tipos-equipos', 'TipoEquipoController');
    $resource('/formas-envio', 'FormaEnvioController');
    $resource('/secciones', 'SeccionController');
    $resource('/familias', 'FamiliaController');
    $resource('/normativas', 'NormativaController');
    $resource('/matrices', 'MatrizController');
    $resource('/cargos', 'CargoController');
    $resource('/departamentos', 'DepartamentoController');
    $resource('/delegaciones', 'DelegacionController');
    $resource('/perfiles', 'PerfilController');
    $resource('/gastos', 'GastosController');
    $resource('/cursos', 'CursoController');
    $resource('/equipos', 'EquipoController');
    $resource('/usuarios', 'UsuarioController');
    $resource('/tarifas', 'TarifaController');
    $resource('/parametros', 'ParametroController');
    $resource('/empleados', 'EmpleadoController');
    $resource('/productos', 'ProductoController');
    $resource('/proveedores', 'ProveedorController');
    $resource('/servicios', 'ServicioController');
    $resource('/marcas', 'MarcaController');
    $resource('/rangos', 'RangoController');
    $resource('/dictamenes', 'DictamenController');
    $resource('/opiniones', 'OpinionController');
    $resource('/descripciones', 'DescripcionController');
    $resource('/recolectores', 'RecolectorController');
    // Valores predefinidos de recolección (LABENV, LABLUG, LABTEM): solo en bases de datos de Veolab 3
    $resource('/envases', 'EnvaseController');
    $resource('/lugares', 'LugarController');
    $resource('/temperaturas', 'TemperaturaController');
    // Motivos de anulación de fechas de planificación (LABMOT): solo en bases de datos de Veolab 3
    $resource('/motivos-anulacion', 'MotivoAnulacionController');
    $resource('/tipos-residuo', 'TipoResiduoController');
    $resource('/festivos', 'FestivoController');
    $resource('/autodefinibles', 'AutodefinibleController');

    // --- Firma digitalizada del usuario (ACCFIR). POST en multipart/form-data. ---
    Route::get('/usuarios/firma', [$ns.'UsuarioFirmaController', 'show']);
    Route::post('/usuarios/firma', [$ns.'UsuarioFirmaController', 'store']);
    Route::delete('/usuarios/firma', [$ns.'UsuarioFirmaController', 'destroy']);

    // --- Permisos de perfil (ACCPYF) y catálogos de solo lectura (ACCFUN, ACCMOD) ---
    Route::get('/perfiles/permisos', [$ns.'PerfilPermisoController', 'index']);
    Route::put('/perfiles/permisos', [$ns.'PerfilPermisoController', 'update']);
    Route::get('/funcionalidades', [$ns.'FuncionalidadController', 'index']);
    Route::get('/modulos', [$ns.'ModuloController', 'index']);

    // --- Estructura de resultados de una técnica (LABCOT + LABCYR; clave tecnica_* + columna) ---
    $resource('/parametros/columnas', 'ParametroColumnaController');

    // --- Subtablas (clave = la entidad padre + codigo de línea) ---
    $resource('/cargos/tareas', 'CargoTareaController');
    $resource('/empleados/ausencias', 'EmpleadoAusenciaController');
    $resource('/empleados/curriculum', 'EmpleadoCurriculumController');
    $resource('/empleados/formacion', 'EmpleadoFormacionController');
    $resource('/clientes/puntos-muestreo', 'ClientePuntoMuestreoController');
    // Evaluaciones de proveedores (SINEVA, desde Veolab 3): llevan la última al proveedor y avisan de la próxima
    $resource('/proveedores/evaluaciones', 'ProveedorEvaluacionController');

    // --- Tablas con serie (3 claves: delegacion + serie + codigo) ---
    $resource('/operaciones', 'OperacionController');
    // Resultados (LABRES + LABCOR): las técnicas vienen de los servicios de la operación.
    Route::get('/resultados', [$ns.'ResultadoController', 'index']);
    Route::put('/resultados', [$ns.'ResultadoController', 'update']);
    $resource('/lotes', 'LoteController');
    $resource('/ordenes', 'OrdenController');
    $resource('/informes', 'InformeController');
    Route::put('/informes/firmas', [$ns.'InformeController', 'sign']);
    // Tipos de firma: se configuran en Veolab (solo lectura).
    Route::get('/tipos-firma', [$ns.'TipoFirmaController', 'index']);
    $resource('/presupuestos', 'PresupuestoController');
    $resource('/contratos', 'ContratoController');
    // Facturas: borradores y estado de las emitidas; sin Verifactu, además, alta de
    // definitivas (sin borradores), emisión de borradores y edición de emitidas.
    $resource('/facturas', 'FacturaController');
    Route::post('/facturas/emitir', [$ns.'FacturaController', 'issue']);

    // --- Cartas de control (módulo CDC): LABCDC + técnicas (LABCYT) + resultados (LABRCD) ---
    $resource('/cartas-control', 'CartaControlController');

    // --- Calidad (módulo CAL, desde Veolab 3): incidencias (CALINC), su estado, acciones (CALACC),
    //     a qué afectan (CALIYE), implicados (CALIEM) y tipos (CALTIN) ---
    $resource('/incidencias', 'IncidenciaController');
    Route::put('/incidencias/estado', [$ns.'IncidenciaController', 'changeState']);
    Route::get('/incidencias/historial', [$ns.'IncidenciaController', 'history']);
    $resource('/incidencias/acciones', 'IncidenciaAccionController');
    Route::get('/incidencias/enlaces', [$ns.'IncidenciaEnlaceController', 'index']);
    Route::post('/incidencias/enlaces', [$ns.'IncidenciaEnlaceController', 'store']);
    Route::delete('/incidencias/enlaces', [$ns.'IncidenciaEnlaceController', 'destroy']);
    Route::post('/incidencias/enlaces/informes', [$ns.'IncidenciaEnlaceController', 'linkReports']);
    Route::get('/incidencias/implicados', [$ns.'IncidenciaImplicadoController', 'index']);
    Route::post('/incidencias/implicados', [$ns.'IncidenciaImplicadoController', 'store']);
    Route::delete('/incidencias/implicados', [$ns.'IncidenciaImplicadoController', 'destroy']);
    $resource('/tipos-incidencia', 'TipoIncidenciaController');

    // --- Ensayos de aptitud (módulo CAL, desde Veolab 3): rondas (CALEAP), sus muestras (CALEAO)
    //     y resultados (CALEAR) con la puntuación y la evaluación (ISO 13528) ---
    $resource('/ensayos-aptitud', 'EnsayoAptitudController');
    Route::post('/ensayos-aptitud/incidencia', [$ns.'EnsayoAptitudController', 'openIncident']);
    $resource('/ensayos-aptitud/muestras', 'EnsayoAptitudMuestraController');
    $resource('/ensayos-aptitud/resultados', 'EnsayoAptitudResultadoController');
    Route::post('/ensayos-aptitud/resultados/traer', [$ns.'EnsayoAptitudResultadoController', 'bring']);
    // Fase 2: familias de ensayos (CALFAE + CALFAT), plan de intercomparaciones y tendencia por parámetro
    $resource('/ensayos-aptitud/familias', 'EnsayoAptitudFamiliaController');
    Route::get('/ensayos-aptitud/plan', [$ns.'EnsayoAptitudFamiliaController', 'plan']);
    Route::get('/ensayos-aptitud/tendencia', [$ns.'EnsayoAptitudResultadoController', 'trend']);

    // --- Auditorías internas y externas (módulo CAL, desde Veolab 3; ISO/IEC 17025 8.8): CALAUI con su equipo
    //     y auditados (CALAUQ), apartados (CALAUX), ensayos presenciados (CALAUV) y delegaciones (CALAUL).
    //     /auditorias es el registro de auditoría de cambios (ACCAUD). ---
    Route::get('/auditorias-calidad/cobertura', [$ns.'AuditoriaCalidadController', 'coverage']);
    // Fase 2: listas de verificación (plantillas CALLVE + CALLVQ) y la lista de cada auditoría (CALAUP)
    Route::post('/auditorias-calidad/listas/duplicar', [$ns.'ListaVerificacionController', 'duplicate']);
    $resource('/auditorias-calidad/listas', 'ListaVerificacionController');
    Route::post('/auditorias-calidad/lista/cargar', [$ns.'AuditoriaListaController', 'load']);
    Route::post('/auditorias-calidad/lista/hallazgo', [$ns.'AuditoriaListaController', 'createFinding']);
    $resource('/auditorias-calidad/lista', 'AuditoriaListaController');
    $resource('/auditorias-calidad', 'AuditoriaCalidadController');

    // --- Revisión por la dirección (módulo CAL, desde Veolab 3; ISO/IEC 17025 8.9): CALRDI con sus asistentes
    //     (CALRDA), temas de entrada a-o (CALRDX) y delegaciones (CALRDL); decisiones = incidencias enlazadas ---
    Route::post('/revisiones-direccion/recoger-datos', [$ns.'RevisionDireccionController', 'collectData']);
    Route::get('/revisiones-direccion/decisiones', [$ns.'RevisionDireccionController', 'decisions']);
    $resource('/revisiones-direccion', 'RevisionDireccionController');

    // --- Objetivos e indicadores de calidad (módulo CAL, desde Veolab 3; ISO/IEC 17025 8.2.1 y 8.9.2 b): indicadores
    //     (CALKPI, automáticos de Veolab o manuales con sus valores CALKPV) y objetivos anuales (CALOBJ) ---
    Route::get('/indicadores-calidad/valor', [$ns.'IndicadorCalidadController', 'value']);
    Route::get('/indicadores-calidad/valores', [$ns.'IndicadorCalidadController', 'values']);
    Route::put('/indicadores-calidad/valores', [$ns.'IndicadorCalidadController', 'putValue']);
    Route::delete('/indicadores-calidad/valores', [$ns.'IndicadorCalidadController', 'deleteValue']);
    $resource('/indicadores-calidad', 'IndicadorCalidadController');
    Route::post('/objetivos-calidad/cerrar', [$ns.'ObjetivoCalidadController', 'close']);
    Route::post('/objetivos-calidad/reabrir', [$ns.'ObjetivoCalidadController', 'reopen']);
    Route::post('/objetivos-calidad/duplicar', [$ns.'ObjetivoCalidadController', 'duplicate']);
    Route::post('/objetivos-calidad/mejora', [$ns.'ObjetivoCalidadController', 'createImprovement']);
    Route::get('/objetivos-calidad/seguimiento', [$ns.'ObjetivoCalidadController', 'tracking']);
    $resource('/objetivos-calidad', 'ObjetivoCalidadController');

    // --- Planificaciones (delegacion + codigo) y su generación de operaciones ---
    $resource('/planificaciones', 'PlanificacionController');
    Route::post('/planificaciones/generar', [$ns.'OperacionController', 'generateFromPlanning']);
    Route::put('/planificaciones/fechas', [$ns.'PlanificacionController', 'markDate']);
    // Veolab 3: fechas de todas las planificaciones en un periodo (agenda o ruta de un recolector)
    Route::get('/planificaciones/fechas', [$ns.'PlanificacionController', 'listDates']);

    // --- Recogidas (LABRCG, desde Veolab 3): salidas a un cliente con sus muestras ---
    $resource('/recogidas', 'RecogidaController');
    Route::post('/recogidas/muestras', [$ns.'RecogidaController', 'addMembers']);
    Route::delete('/recogidas/muestras', [$ns.'RecogidaController', 'removeMembers']);
    Route::get('/recogidas/ruta', [$ns.'RecogidaController', 'route']);
    Route::put('/recogidas/orden', [$ns.'RecogidaController', 'order']);

    // --- Etiquetas genéricas preimpresas y de envase (LABETI, desde Veolab 3): lotes, estado, ligar y anular ---
    Route::get('/etiquetas', [$ns.'EtiquetaController', 'index']);
    Route::post('/etiquetas/emitir', [$ns.'EtiquetaController', 'issue']);
    Route::get('/etiquetas/estado', [$ns.'EtiquetaController', 'status']);
    Route::put('/etiquetas/ligar', [$ns.'EtiquetaController', 'link']);
    Route::put('/etiquetas/anular', [$ns.'EtiquetaController', 'cancel']);

    // --- Relaciones N:N (clave = las dos entidades: {grupo}_delegacion + {grupo}_codigo) ---
    $resource('/servicios/tecnicas', 'ServicioTecnicaController');
    $resource('/servicios/gastos', 'ServicioGastoController');
    $resource('/servicios/precios-cliente', 'ServicioPrecioClienteController');
    $resource('/servicios/precios-tarifa', 'ServicioPrecioTarifaController');
    $resource('/servicios/autodefinibles', 'ServicioAutodefinibleController');
    $resource('/parametros/matrices', 'ParametroMatrizController');
    $resource('/parametros/normativas', 'ParametroNormativaController');
    $resource('/parametros/precios-cliente', 'ParametroPrecioClienteController');
    $resource('/parametros/precios-tarifa', 'ParametroPrecioTarifaController');
    $resource('/parametros/empleados', 'ParametroEmpleadoController');
    $resource('/parametros/equipos', 'ParametroEquipoController');
    $resource('/parametros/consumibles', 'ParametroConsumibleController');
    $resource('/empleados/clientes', 'EmpleadoClienteController');
    $resource('/empleados/cargos', 'EmpleadoCargoController');
    // Autorizaciones del personal por técnica (GRHAUT, desde Veolab 3; clave empleado + técnica)
    $resource('/empleados/autorizaciones', 'EmpleadoAutorizacionController');
    $resource('/cursos/alumnos', 'CursoAlumnoController');
    $resource('/cursos/profesores', 'CursoProfesorController');
    $resource('/tipos-operacion/matrices', 'TipoOperacionMatrizController');
    $resource('/proveedores/productos', 'ProveedorProductoController');

    // --- Inventario: series y lotes (ALMSEL), materias primas (ALMMAT) y movimientos (ALMMOV) ---
    // Patrones y materiales de referencia (Veolab 3, ISO/IEC 17025 6.5 y 6.4.9): cadena de trazabilidad de una
    // serie y operaciones afectadas por un equipo no conforme (GET lista, POST crea la incidencia de trabajo no conforme).
    Route::get('/inventario/trazabilidad', [$ns.'InventarioController', 'traceability']);
    Route::get('/inventario/operaciones-afectadas', [$ns.'InventarioController', 'affectedOperations']);
    Route::post('/inventario/operaciones-afectadas', [$ns.'InventarioController', 'createNonconformity']);
    $resource('/inventario', 'InventarioController');
    $resource('/inventario/materias', 'InventarioMateriaController');
    $resource('/inventario/movimientos', 'InventarioMovimientoController');
    // Préstamos (ALMPRE + líneas ALMPYS): movimientos P/D y existencias.
    $resource('/prestamos', 'PrestamoController');
    // Compras (desde Veolab 3, módulo ALM): pedidos a proveedor (ALMPED + ALMLPE) y entregas (ALMALB + ALMLAL),
    // que crean series, movimientos de compra y existencias y llevan lo recibido a los pedidos.
    $resource('/pedidos', 'PedidoController');
    $resource('/entregas', 'EntregaController');

    // --- Residuos (LABRED, módulo GDR); /residuos/registro es el alta masiva por tipo ---
    Route::post('/residuos/registro', [$ns.'ResiduoController', 'register']);
    $resource('/residuos', 'ResiduoController');

    // --- Gestión documental (DOCDIR, DOCFAT, DOCVER, DOCBLO, DOCDYP) ---
    // POST /documentos y POST /documentos/contenido van en multipart/form-data.
    $resource('/documentos', 'DocumentoController');
    Route::get('/documentos/contenido', [$ns.'DocumentoController', 'download']);
    Route::post('/documentos/contenido', [$ns.'DocumentoController', 'upload']);
    // Accesos directos (Veolab 3): los que apuntan a un documento.
    Route::get('/documentos/accesos', [$ns.'DocumentoController', 'shortcuts']);
    Route::get('/documentos/versiones', [$ns.'DocumentoVersionController', 'index']);
    Route::put('/documentos/versiones', [$ns.'DocumentoVersionController', 'update']);
    Route::delete('/documentos/versiones', [$ns.'DocumentoVersionController', 'destroy']);
    // Control de documentos (Veolab 3, ISO 17025 8.3): lista de controlados, aprobar, revisar, descartar y lecturas (DOCLEC).
    Route::get('/documentos/controlados', [$ns.'DocumentoControlController', 'index']);
    Route::post('/documentos/aprobar', [$ns.'DocumentoControlController', 'approve']);
    Route::post('/documentos/revisar', [$ns.'DocumentoControlController', 'review']);
    Route::post('/documentos/descartar', [$ns.'DocumentoControlController', 'discard']);
    Route::get('/documentos/lecturas', [$ns.'DocumentoLecturaController', 'index']);
    Route::post('/documentos/lecturas', [$ns.'DocumentoLecturaController', 'store']);
    // Control de documentos, fase 2: destinatarios (DOCDIS), lecturas pendientes, revisión antes de aprobar y copias (DOCCOP).
    Route::get('/documentos/destinatarios', [$ns.'DocumentoDestinatarioController', 'index']);
    Route::put('/documentos/destinatarios', [$ns.'DocumentoDestinatarioController', 'update']);
    Route::get('/documentos/lecturas/estado', [$ns.'DocumentoLecturaController', 'status']);
    Route::get('/documentos/lecturas/pendientes', [$ns.'DocumentoLecturaController', 'pending']);
    Route::post('/documentos/revisar-edicion', [$ns.'DocumentoControlController', 'reviewEdition']);
    Route::post('/documentos/devolver-edicion', [$ns.'DocumentoControlController', 'returnEdition']);
    $resource('/documentos/copias', 'DocumentoCopiaController');
    $resource('/documentos/carpetas', 'CarpetaDocumentoController');
    Route::get('/documentos/carpetas/perfiles', [$ns.'CarpetaPerfilController', 'index']);
    Route::post('/documentos/carpetas/perfiles', [$ns.'CarpetaPerfilController', 'store']);
    Route::delete('/documentos/carpetas/perfiles', [$ns.'CarpetaPerfilController', 'destroy']);

    // --- Agenda: eventos (AGEAGE + AGEFEC + AGEASI), sus fechas por usuario y catálogos ---
    Route::get('/agenda/fechas', [$ns.'AgendaController', 'dates']);
    Route::post('/periodicidad/fechas', [$ns.'PeriodicidadController', 'dates']);
    $resource('/agenda/estados', 'AgendaEstadoController');
    $resource('/agenda/clasificaciones', 'AgendaClasificacionController');
    $resource('/agenda', 'AgendaController');

    // --- Comunicaciones: notificaciones (ACCNOT), mensajes (MENMEN) y avisos pendientes (ACCAVI) ---
    Route::get('/notificaciones', [$ns.'NotificacionController', 'index']);
    Route::delete('/notificaciones', [$ns.'NotificacionController', 'destroy']);
    Route::get('/mensajes', [$ns.'MensajeController', 'index']);
    Route::post('/mensajes', [$ns.'MensajeController', 'store']);
    Route::get('/mensajes/conversacion', [$ns.'MensajeController', 'conversation']);
    Route::post('/mensajes/leidos', [$ns.'MensajeController', 'markRead']);
    Route::get('/avisos', [$ns.'AvisoController', 'index']);
    Route::delete('/avisos', [$ns.'AvisoController', 'destroy']);
    Route::post('/avisos/vistos', [$ns.'AvisoController', 'markSeen']);
    // Avisos de servicio de SPUCH (cortes del servidor, incidencias): los lee de spuch.com, solo lectura
    Route::get('/avisos-servicio', [$ns.'AvisoServicioController', 'index']);
    // Tareas pendientes (COM_TAR, desde Veolab 3, módulos CAL y COM): calculadas al vuelo, solo lectura
    Route::get('/tareas-pendientes/recuento', [$ns.'TareaPendienteController', 'count']);
    Route::get('/tareas-pendientes', [$ns.'TareaPendienteController', 'index']);
    // Tareas manuales (ACCTMA, desde Veolab 3.1): las que se anotan a mano; pendientes, salen como tipo TM
    $resource('/tareas-manuales', 'TareaManualController');

    // --- Configuración de Veolab: solo lectura (se mantiene en las pantallas Configurar...) ---
    Route::get('/configuracion/general', [$ns.'ConfiguracionGeneralController', 'index']);
    Route::get('/configuracion/laboratorio', [$ns.'ConfiguracionLaboratorioController', 'index']);
    Route::get('/configuracion/codigos', [$ns.'ConfiguracionCodigoController', 'index']);
    Route::get('/configuracion/imagen-acreditacion', [$ns.'ConfiguracionImagenController', 'show']);
    Route::get('/series', [$ns.'SerieController', 'index']);

    // Auditoría: solo lectura.
    Route::get('/auditorias', [$ns.'AuditoriaController', 'index']);
    Route::get('/auditorias-archivadas', [$ns.'AuditoriaArchivadaController', 'index']);
});
