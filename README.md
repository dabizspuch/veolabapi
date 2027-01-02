# API REST de Veolab

API REST de **Veolab**, el sistema de gestión de laboratorios (LIMS) de Spuch. Permite que otras
aplicaciones —una aplicación web, un ERP, un portal de clientes, equipos de laboratorio— lean y
escriban los datos de un laboratorio Veolab con las **mismas reglas de negocio que la aplicación de
escritorio**: códigos, estados, precios, resultados, fórmulas, firmas, existencias, auditoría y
Verifactu.

- **Versión:** 2.0 (rutas `/api/v2`).
- **Licencia de Veolab:** exclusiva de la **Edición Empresarial**.
- **URL del servicio de Spuch:** `https://api.veolab.es`
- **Formato:** JSON sobre HTTPS, autenticación con token Bearer.
- **[Manual de referencia](https://www.spuch.com/downloads/API%20REST%20Veolab%20-%20Manual%20de%20referencia.pdf)** (PDF con todos los recursos y campos).

## Índice

- [Novedades de la versión 2](#novedades-de-la-versión-2)
- [Inicio rápido](#inicio-rápido)
- [Autenticación](#autenticación)
- [Convenciones](#convenciones)
  - [Claves y direccionamiento](#claves-y-direccionamiento)
  - [Filtros](#filtros)
  - [Orden y paginación](#orden-y-paginación)
  - [Formato de las respuestas](#formato-de-las-respuestas)
  - [Tipos de datos](#tipos-de-datos)
  - [Errores](#errores)
  - [Auditoría y sesiones](#auditoría-y-sesiones)
- [Recursos](#recursos)
- [Lo que se hace desde Veolab](#lo-que-se-hace-desde-veolab)
- [Ejemplos](#ejemplos)
- [Instalación en un servidor propio](#instalación-en-un-servidor-propio)
- [Documentación](#documentación)
- [Historial de versiones](#historial-de-versiones)
- [Licencia](#licencia)

## Novedades de la versión 2

La versión 2 es una reescritura completa que **sustituye a la 1.0** (archivada en la etiqueta
`v1.0.0`; sus rutas sin versión ya no existen):

- Más de 100 recursos: todo el laboratorio, la facturación, el almacén, el personal, la gestión
  documental, la agenda y las comunicaciones.
- Claves con nombre en la query string, válidas para las claves compuestas de Veolab (de 1 a 7 columnas).
- Respuesta uniforme `{data, meta}`, filtros con operadores, orden por cualquier campo y paginación.
- Reglas de negocio de Veolab: estados y fechas de las operaciones, precios por cliente, tarifa o
  presupuesto, resultados con formato, fórmulas y marcas, firmas de informes, existencias, etc.
- Auditoría como Veolab (cada token es una sesión) y registros encadenados de Verifactu.
- Errores de validación en español (`422`), sin detalles internos.

## Inicio rápido

```bash
# 1. Obtener un token
curl -s -X POST https://api.veolab.es/api/login \
  -H "Content-Type: application/json" \
  -d '{"name": "mi_laboratorio", "password": "********"}'
# → {"token": "12|AbC...", "expires_at": "2026-11-01T10:00:00+00:00"}

# 2. Usarlo
curl -s "https://api.veolab.es/api/v2/operaciones?estado=1,2&sort=-fecha_registro&limit=10" \
  -H "Authorization: Bearer 12|AbC..."
```

La API es exclusiva de la Edición Empresarial de Veolab. El nombre de laboratorio y la contraseña de
la API los facilita Spuch al contratar el servicio
(son distintos de los usuarios de Veolab).

## Autenticación

Las rutas de autenticación no llevan versión:

| Método | Ruta | Uso |
|---|---|---|
| `POST` | `/api/login` | `{"name": "<laboratorio>", "password": "..."}` → `{"token", "expires_at"}`. Credenciales incorrectas: `401`. |
| `POST` | `/api/refresh` | Revoca el token actual y devuelve uno nuevo (requiere Bearer). |
| `POST` | `/api/logout` | Revoca el token actual. |

- Todas las demás peticiones llevan la cabecera `Authorization: Bearer <token>`.
- Los tokens **caducan a los 30 días** (`expires_at`); renuévelos con `/api/refresh` antes de esa fecha
  o vuelva a hacer login. Un token caducado o revocado da `401`.
- El login admite **5 intentos por minuto** por laboratorio e IP (y 20 por IP); al superarlos, `429`
  con la cabecera `Retry-After`.
- **Un token da acceso total a los datos de su laboratorio.** La API no aplica los privilegios de los
  usuarios de Veolab: eso corresponde a la aplicación que la usa, que puede leerlos de
  `/perfiles/permisos`. Guarde el token en el servidor, nunca en el navegador de usuarios no autorizados.

### Veolab Web (sesión por usuario)

Veolab Web no usa el token del laboratorio: cada persona entra con **su cuenta** (email y contraseña
propios, en la tabla `web_usuarios` de la base central), ligada a un usuario de Veolab (`ACCUSU`). La
sesión va en una cookie httpOnly de Sanctum y solo se abre desde los dominios de
`SANCTUM_STATEFUL_DOMAINS` (antes del login, `GET /sanctum/csrf-cookie` y la cabecera `X-XSRF-TOKEN`).

| Método | Ruta | Uso |
|---|---|---|
| `POST` | `/api/web/login` | `{"email", "password", "remember"}` → datos del usuario. Cualquier fallo: `401` con el mismo mensaje. 5 intentos por minuto por email e IP. |
| `POST` | `/api/web/enlace` | `{"email", "remember"}`: envía por correo un enlace de acceso (15 min, un solo uso). Siempre `202`. |
| `POST` | `/api/web/enlace/verificar` | `{"token"}` → abre la sesión y devuelve los datos del usuario; enlace usado o caducado: `401`. |
| `GET` | `/api/web/me` | Usuario de la sesión: `email`, `nombre`, `laboratorio`, `delegacion {codigo, nombre, logo}` (`logo`: versión del logotipo de la delegación o `null`), `tipo` (`empleado`, `cliente`, `otro`) y `permisos` del perfil (`{"LAB_INF": "L", "LAB_SOL": "E"}`). |
| `GET` | `/api/web/delegacion/logo` | Logotipo de la delegación del usuario (PNG, JPG, GIF o BMP tal cual, de `ACCLGO`, Veolab 3.1), para el menú de la web; 404 si no tiene o la BD no tiene la tabla. La web lo pide con `?v=<logo>` y se guarda en caché un año. |
| `PUT` | `/api/web/contrasena` | `{"actual", "nueva"}`: la primera vez (cuenta sin contraseña) no hace falta `actual`. Mínimo 10 caracteres con letras y números. |
| `POST` | `/api/web/logout` | Cierra la sesión. |

- Solo entra si están activos la cuenta, el módulo `WEB` de Veolab (lo controla el laboratorio) y el
  servicio contratado (lo controla SPUCH: «Veolab Web» en la aplicación de licencias), y si el
  usuario de Veolab existe y no está de baja. Se comprueba en cada petición.
- **Servicio contratado:** la API calcula el número de cliente de la BD (el «Nº cliente» de la
  aplicación de licencias, el mismo que envía Veolab al buscar actualizaciones) y pregunta a
  `getversion.php?servicio=web&cliente=…` de spuch.com (`VEOLAB_SERVICIO_URL`). La respuesta se
  guarda 10 minutos por laboratorio; si spuch.com no responde vale la última conocida. Sin los
  patrones de la licencia no hay servicio. `php artisan veolab:licencia <bd>` lo muestra.
- **Una sesión web no puede usar `/api/v2`**: las rutas de Veolab Web aplican el perfil y el cliente
  del usuario.
- **Licencias (bases 3.0):** cada sesión web se registra en `ACCCNX` con origen `W`, como hace Veolab 3.
  Un usuario que no es cliente consume una licencia si no tiene ya otra conexión activa (escritorio, web
  o campo); sin licencias libres, el login responde `403` con `"codigo": "sin_licencias"`. El latido se
  anota como mucho una vez por minuto y la conexión deja de contar a los 10 minutos sin él. Si un
  administrador la libera en Gestión de licencias, la sesión se cierra (`401`).
- **Registro de cambios (Auditoría del sistema):** si el laboratorio audita accesos (nivel de
  auditoría distinto de «Desactivado»), cada sesión web es una sesión de Veolab (`ACCSES`) de su usuario,
  con observaciones `Veolab Web · <navegador> · <IP>` y la hora de salida; la conexión de `ACCCNX` apunta
  a ella. Una contraseña incorrecta de una cuenta que existe se anota como acceso fallido (después de
  responder, para no delatar la cuenta). Con «Auditar lecturas», son sucesos «Lectura» de esa sesión
  abrir la ficha de un análisis (`LABOPE`), ver o descargar el PDF de un informe, también en el ZIP
  (`LABINF`), cada uno una vez por sesión, y cada exportación del listado. Si el registro falla, la web
  sigue funcionando (el error queda en el log).
- **Alta automática (bases 3.0):** si se pide un enlace con un email que no tiene cuenta, la API lo
  busca en `ACCUSU.USUCEMA` de los laboratorios con el módulo `WEB` y Veolab Web contratado. Si es de un único usuario sin
  baja, crea su cuenta (sin contraseña) y le envía el enlace; si ese usuario tenía cuenta con otro
  email, se lo cambia. Manda el email de Veolab: una cuenta cuyo usuario tiene ahora otro email deja
  de entrar. Un email repetido en varios usuarios no crea nada. `/api/web/me` indica
  `tiene_contrasena`.
- Alta a mano (bases anteriores a 3.0, sin email en el usuario):
  `php artisan veolab:web-usuario <email> <bd> <delegacion.usuario> --enlace` (muestra un enlace de
  primer acceso de 24 h para que la persona entre y ponga su contraseña).

#### Condiciones de uso, privacidad y conservación

- **Condiciones de uso:** `/api/web/me` devuelve `condiciones {version, aceptadas}`. Hasta que la
  persona acepta la versión vigente (`veolab.web.condiciones_version`) con
  `POST /api/web/condiciones {version}`, las rutas de datos responden `403` con
  `codigo: "condiciones"` (solo responden `me`, `logout`, `contrasena` y `condiciones`). Se guarda
  la prueba en `web_usuarios`: versión, fecha e IP. Si las condiciones cambian de forma sustancial,
  se sube la versión en `config/veolab.php` y en la web (`src/legal/textos.ts`) y se vuelven a pedir.
- **Responsable del tratamiento:** `/api/web/me` devuelve `responsable {nombre, nif, direccion,
  email, telefono, privacidad_url}` con los datos de la delegación del usuario (`ACCDEL`) y la
  política de privacidad: la de la delegación (`ACCDEL.DELCPRI`, Veolab 3.1, si es https) o, si no
  la tiene, la del laboratorio, que se indica con
  `php artisan veolab:web-privacidad <bd> <https://...>` (sin dirección, la quita).
- **Conservación:** cada día se borran los avisos de más de 12 meses
  (`veolab.web.avisos_meses`), los enlaces de acceso usados o caducados y los tokens caducados; las
  suscripciones push caducadas se borran al enviar y las sesiones caducan solas (2 horas sin uso).
- **Baja:** una cuenta deja de entrar cuando el usuario se da de baja en Veolab, pierde el email o
  se desactiva (`veolab:web-usuario ... --desactivar`). Para borrarla del todo, a petición del
  laboratorio o al acabar el servicio: `php artisan veolab:web-borrar <bd> [email]` (sin email,
  todas las cuentas del laboratorio), con sus avisos, suscripciones, enlaces y sesiones.

#### Informes de Veolab Web

Requieren `LAB_INF` con acceso en el perfil (si no, `403`). Aplican las reglas de la ventana de
Informes de Veolab 3:

- **Qué operaciones:** las de su cliente si el usuario es cliente, y también las de sus subclientes
  (`SINCLI.CLI2DEL/CLI2COD`, un nivel, como en Veolab); las de su delegación y las comunes si tiene
  delegación. Se aplica el rango de estados del perfil (`PERNESD`/`PERNESH`, cada límite solo si es
  mayor que 0) y los especiales de `LAB_INF`: 6, solo desde Enviada; 7, solo las vinculadas a su
  empleado; 4 y 5, solo las de los departamentos de sus cargos. Las anuladas no salen nunca.
- **Qué campos:** solo los de operación (`PERCCAO`) y resultados (`PERCCAR`) que estén en el perfil.
  El estado también es uno de ellos. No se puede buscar ni filtrar por un campo que no se ve.
  `validado` del informe solo sale con `LABINF.INFCVAL`. El nombre de servicios y parámetros es el
  del informe (`SERCNOI`, `RESCNOI`; si está vacío, el interno, como en el PDF) si el perfil lo
  tiene, o si no el interno (`SERCNOM`, `RESCNOM`); sin ninguno de los dos nombres de parámetro no
  hay `resultados` ni filtro `parametro`, que solo busca en los nombres que se ven.
- **Qué informes:** los vigentes (ni históricos ni sustituidos) y, para clientes, los visibles
  (`INFBVIS`). Los resultados no exigen informe validado ni enviado: lo decide el perfil. Cuando un cliente
  abre la ficha o el PDF, el informe queda como visto (`INFBVIC`), igual que en Veolab. «Nuevo» es un
  informe sin ver de los últimos 60 días (por fecha de envío o, sin ella, de creación): sin ese límite,
  al empezar con la web todo el histórico saldría como nuevo.

| Método | Ruta | Uso |
|---|---|---|
| `GET` | `/api/web/informes` | Operaciones, 25 por página: `id`, `codigo`, los campos permitidos, `servicios`, `informes [{id, codigo, fecha, fecha_envio, validado?, nuevo, pdf}]`, `nuevo` y, si ve los resultados, `marcas [{nombre, color, fondo, estilo}]` (las distintas de sus resultados, las mismas que se ven en la ficha); `meta {pagina, hay_mas}`. Filtros (cada uno solo si el usuario ve su campo; si no, se ignora): `q` (código, referencia o descripción), `estado` (`4,6`), `informe` (código), `referencia`, `servicio`, `parametro` (nombre), `cliente` y `punto` (el `id` de `filtros.clientes` y `filtros.puntos`), `matriz`, `lugar`, `<fecha>_desde`/`<fecha>_hasta` (`AAAA-MM-DD`, fechas `recogida`, `recepcion`, `validacion`, `envio`; `desde`/`hasta` son las de recepción), `acreditados`, `nuevos` (algún informe sin abrir por el cliente), `con_pdf`, `marca` (`cualquiera`: algún resultado con marca; o el `id` de una de `filtros.marcas`). Orden: `orden` (una columna de `ordenes`) y `sentido` (`asc`/`desc`); por defecto, los más recientes. `pagina`. |
| `GET` | `/api/web/informes/filtros` | Opciones de los filtros (`clientes`: los suyos y sus subclientes, o para el laboratorio los de su delegación; vacío si solo tiene uno, y entonces no hay columna ni filtro `cliente`; `puntos`: de sus clientes o, para el laboratorio, del `?cliente` elegido; `servicios`, `matrices`, `estados`, `marcas [{id, nombre, color, fondo, estilo}]`: a un cliente, las de sus resultados; al laboratorio, las vigentes), `disponibles` (filtros que puede usar), `ordenes` (columnas por las que puede ordenar) y `campos {operacion, resultado}` que ve el usuario. |
| `GET` | `/api/web/informes/exportar` | Para exportar a Excel o CSV: los análisis del listado con los mismos filtros y orden, sin paginar y con un máximo de 1000, con los campos permitidos y sus `resultados` (como en la ficha). `meta {truncado, maximo}`. No los marca como vistos. Límite: 10 por minuto y cuenta. |
| `GET` | `/api/web/informes/pdfs` | Los PDF de los informes vigentes de los análisis del listado (mismos filtros y orden), en un ZIP (`informes.zip`, cada uno con el código del informe como nombre), sin repetir y hasta 100 (cabeceras `X-Veolab-Informes`, cuántos van, y `X-Veolab-Truncado`, `1` si quedaron fuera otros). Para un cliente quedan como vistos. Sin ninguno: `404`. Límite: 5 por minuto y cuenta. |
| `GET`, `PUT`, `DELETE` | `/api/web/informes/vista` | Vista del usuario: `{columnas, filtros, panel_abierto, orden {campo, sentido}}`, cada parte `null` si no la ha personalizado. `PUT` la guarda (descarta lo que el perfil no deja ver) y `DELETE` vuelve a la de por defecto. Se guarda en `ACCUYV`, como las vistas de Veolab, con las ventanas `WEB_Informes` (columnas; panel abierto en `UYVCBUS`) y `WEB_Informes_FILTROS` (filtros; orden en `UYVCBUS`). |
| `GET` | `/api/web/informes/operaciones/{id}` | Ficha con más campos y `resultados` por técnica: campos permitidos y `valores [{titulo, valor, marca {nombre, color, fondo, estilo}}]` de las columnas que salen en el informe. |
| `GET` | `/api/web/informes/operaciones/{id}/evolucion/{tecnica}` | Evolución de un parámetro (`tecnica`: el identificador que trae cada resultado de la ficha) en el punto de muestreo de la operación: `{parametro, punto, resultados [{id, codigo, fecha, valor, marca, unidades, referencia}]}` (`referencia`: los límites según normativa, `RESCNOR`), del más antiguo al más reciente (los 300 últimos; `meta {truncado, maximo}`), por fecha de recogida o, si no la tiene, de recepción. Solo de operaciones del mismo cliente y punto que el usuario puede ver; hace falta ver el punto, el nombre de los parámetros y una de esas fechas (la ficha lo dice en `evolucion`). Sin eso: `404`. |
| `GET` | `/api/web/informes/{id}/pdf` | PDF vigente del informe (carpeta 10 de la gestión documental), para verlo en el navegador; con `?descargar=1`, como descarga. Sin PDF: `404`. |
| `GET` | `/api/web/inicio` | Resumen para el inicio, un bloque por módulo (`null` sin acceso). `informes`: `nuevos` (solo clientes), `en_curso` (sin validar), `recibidos_mes`, `enviados_mes`, `por_mes [{mes, total}]` (12 meses), `por_estado [{estado, total}]` (de Registrada a Validada), `terminadas [{estado, total}]` (enviadas y archivadas, el histórico) y `ultimos` (5 operaciones con PDF, como en el listado); cada cifra es `null` si el perfil no ve su campo. Se guarda 10 minutos por laboratorio y contexto del usuario, y se borra cuando un cliente abre un informe. |
| `PUT`, `DELETE` | `/api/web/inicio/fichas` | Fichas del inicio que ha elegido la persona: `{fichas, conocidas}` (las elegidas en su orden y todas las que había para elegir, para mostrarle las que se añadan después), o vuelve a las de por defecto. Qué fichas hay y cuáles puede ver lo decide la web según sus permisos; `/api/web/me` las devuelve en `inicio` (`null`, por defecto). Solo en `web_usuarios`, nunca en Veolab. |

#### Solicitudes de Veolab Web

Requieren el módulo SOL activo y `LAB_SOL` con acceso en el perfil (si no, `403`). El cliente pide
análisis; el laboratorio decide (aceptar, rechazar, presupuesto) desde Veolab, como siempre. No hay
pago: la solicitud sigue el proceso habitual hasta facturar.

- **Qué solicitudes:** las de su cliente y sus subclientes si el usuario es cliente; para el
  personal, las de su delegación y las comunes, o solo las de sus clientes asociados (`GRHCLI`) si
  tiene alguno.
- **Quién pide:** solo clientes con escritura en `LAB_SOL`. Pueden cancelar mientras la solicitud
  esté pendiente (`SOLCEST='P'`) y sin operaciones; modificar, además, solo si es de la web
  (`SOLCORI='W'`) y el laboratorio no la ha ajustado con algo que la web no conserva (líneas que no
  son servicios, servicios fuera del catálogo web o muestras descartadas). Al modificar, lo ya pedido
  conserva su precio. El personal solo consulta.
- **Catálogo:** servicios sin baja, de su delegación o comunes, con `SERBWEB='T'` y no exclusivos de
  otro cliente. Los datos de cada muestra son los autodefinibles de operación (`LABAUT`, `AUTCTIP='O'`)
  marcados para la web y los campos fijos elegidos (`AUTCTDD='X'`), aplicados por servicio (`LABAYS`).
- **Precios:** salen si el perfil no los oculta (`PERBPRE`). Se calculan como en Veolab: precio del
  cliente (`LABSYC`), su tarifa (`LABSYF`, con `CONBTAR='T'`) o el del servicio. La API los guarda y los
  recalcula siempre; nunca los toma del navegador.
- **Al crear:** `SOLCORI='W'`, serie de `LABCON.CONCSOW` (o la predeterminada de `ACCCLT`), una
  muestra por unidad (`LABSOM`) con sus datos (`LABSMA`), auditoría con la sesión web y notificación
  al personal con escritura en `LAB_SOL` (si está activado `CONBSOL`).
- **Fase** que ve el cliente, según el estado y sus operaciones: `pendiente`, `aceptada`,
  `en_analisis` (alguna muestra recibida), `terminada`, `presupuesto`, `toma_prevista`, `rechazada`,
  `cancelada`. `presupuesto` y `toma_prevista` duran hasta la primera operación; después sigue el
  camino normal.
- **Al cancelar:** como Veolab, se borran los recordatorios de pendiente (`ACCNOT` tipo `T`) y quien
  la registró recibe la decisión (`D`) si no es quien cancela.

| Método | Ruta | Uso |
|---|---|---|
| `GET` | `/api/web/solicitudes` | Listado, 25 por página: `id`, `codigo`, `fecha`, `referencia`, `descripcion`, `servicios` (lo que pide: el nombre de sus líneas, en orden, sin repetir y hasta 12), `estado`, `fase`, `urgente`, `muestras {total, recibidas, terminadas}`, `cliente` (si ve varios) e `importe` (con precios). `puede {pedir}`, `precios`, `ver_cliente`, `meta {pagina, hay_mas}`. Filtros: `grupo` (`en_curso`, `terminadas`, `cerradas`), `q` (referencia, descripción, número o un servicio que pide), `cliente`, `desde`, `hasta`; `orden`, `sentido`, `pagina`. |
| `GET` | `/api/web/solicitudes/catalogo` | Para pedir (`403` sin escritura): `cliente`, `clientes` (si pide para varios; `?cliente=` elige), `total` (servicios que puede pedir), `matrices [{id, nombre, total}]` (categorías: las matrices de los servicios; `sin` agrupa los que no tienen), `habituales` (hasta 8 servicios: los que más pide en operaciones y solicitudes y los que tiene con precio propio), `campos [{id, nombre, tipo, opciones, libre, obligatorio, predeterminado}]`, `puntos`, `contacto` y `precios`. La lista de servicios va aparte, por páginas, para que valga igual con diez que con miles. |
| `GET` | `/api/web/solicitudes/servicios` | Servicios que puede pedir, 24 por página: `[{id, codigo, nombre, texto, matriz, toma_laboratorio, campos, precio?, descuento?}]` (`matriz`: el `id` de su categoría) y `meta {pagina, hay_mas, total}`. Filtros: `cliente`, `q` (nombre para el cliente, nombre, código o descripción web), `matriz` (un `id` de `matrices`) e `ids` (separados por comas, hasta 100: los ya elegidos de una solicitud que se modifica o repite; con `ids` van todos, sin páginas); `pagina`. |
| `POST` | `/api/web/solicitudes` | Crea una solicitud: datos de cabecera y entrega (`toma`: `C` la trae, `E` la envía, `R` recogida, `L` toma del laboratorio), `lineas [{servicio, cantidad}]` y `muestras [{linea, identificacion, descripcion, tipo, punto, fecha_toma, campos}]` (`linea`: índice en `lineas`). Hace falta `uuid`: repetir el envío con el mismo no crea otra. Devuelve `201 {id}`. Reglas incumplidas: `422 {message, codigo, datos}` (mensaje en español; `codigo` y `datos` para que la web lo traduzca). Envío en curso con el mismo `uuid`: `409 {codigo: enviando}`. Límite: 20 por minuto y cuenta. |
| `GET` | `/api/web/solicitudes/{id}` | Ficha: lo del listado más observaciones, presupuesto, motivo, `presupuesto_codigo` (el presupuesto vinculado), `cancelada_por` (`cliente` o `laboratorio`), `toma_prevista` (la próxima fecha pendiente de su planificación en LABFEP: ni generada ni anulada), entrega, `lineas`, `muestras_detalle` (con su operación y estado, si ya la tiene), `campos` y `puede {editar, cancelar, repetir}`. Si la abre un cliente, su aviso de decisión queda leído. |
| `PUT` | `/api/web/solicitudes/{id}` | Modifica una solicitud pendiente sin operaciones (mismo cuerpo que al crear, sin `uuid`). |
| `POST` | `/api/web/solicitudes/{id}/cancelar` | La cancela (`SOLCEST='C'`) con un `motivo` opcional, en las mismas condiciones. `204`. |

#### Presupuestos de Veolab Web

Requieren el módulo VEN activo y `VEN_PRE` con acceso en el perfil (si no, `403`), como en Veolab.

- **Qué presupuestos:** los mismos clientes que en Solicitudes (su cliente y subclientes; para el
  personal, su delegación y las comunes o sus clientes asociados). Nunca los pendientes
  (`PRECEST='P'`, borradores) ni los archivados (`PREBARC='T'`).
- **Situación** que ve el cliente: `por_responder` (enviado y sin vencer), `vencido` (enviado con
  `PREDVEN` anterior a hoy), `aceptado` (`A` o `V`; validado es interno), `rechazado` y `cancelado`.
- **Líneas** como las saca la plantilla de exportación: cantidad, precio y descuento solo con
  `LIPBVER='T'` (en un grupo a precio cero, sin precio ni descuento); importe con `LIPBVER` o en los
  grupos. Las líneas de un grupo agrupado (`LIPBAGR='T'`, plegado en la ficha del escritorio) no
  salen, como en el informe (`Presupuestos.frm`): solo el grupo con su importe. `tipo` es el de la
  línea (`LIPCTIP`) para su icono; una línea de grupo con gasto llega como `G`, igual que en la
  ficha. Precios, importes y totales solo si el perfil no los oculta (`PERBPRE`). Las notas
  (`PRECNOT`) no salen: pueden ser internas.
- **PDF:** el documento PDF más reciente del presupuesto en su carpeta especial de la gestión
  documental (`DOCFAT`, carpeta 15), si la plantilla lo guardó en la base de datos.
- **Responder:** solo clientes con escritura en `VEN_PRE`, mientras esté por responder. Aceptar pone
  `PRECEST='A'`, `PREDACE` (hoy, aunque tuviera otra) y la orden de compra (`PRECORC`) si la da; rechazar,
  `PRECEST='R'`. Además, como Veolab: suceso de seguimiento comercial (`CLISEG`, con el comentario o
  motivo en `SEGCCOM` y el usuario como contacto), fuera la notificación de seguimiento (`ACCNOT`
  tipo `P`) y, con el módulo MEN, un mensaje del cliente al buzón del laboratorio con su aviso a
  quien atiende mensajes de clientes. Auditoría con la sesión web. Como al cambiar el estado desde
  el listado de Veolab, sin registro de Verifactu.

| Método | Ruta | Uso |
|---|---|---|
| `GET` | `/api/web/presupuestos` | Listado, 25 por página, del más reciente: `id`, `codigo`, `fecha`, `descripcion`, `servicios` (lo que se analiza, hasta 12 sin repetir: servicios, operaciones, líneas de grupo libres que no son un gasto y técnicas sueltas; sin gastos ni suplidos), `situacion`, `vencimiento`, `cliente` (si ve varios) y `total` (con precios). `precios`, `ver_cliente`, `meta {pagina, hay_mas, total}`. Filtros: `grupo` (`por_responder`, `aceptados`, `cerrados`: rechazados, cancelados y vencidos), `q` (descripción, información adicional, orden de compra, número o un servicio, operación o técnica de sus líneas); `pagina`. |
| `GET` | `/api/web/presupuestos/{id}` | Ficha: lo del listado más `estado`, `adicional`, `solicitado_por`, `orden_compra`, `lugar`, `horario`, `recogida`, `facturacion`, `observaciones`, `fecha_envio`, `fecha_aceptacion`, `desglose`, `lineas [{nivel, grupo, tipo, referencia, descripcion, cantidad?, precio?, descuento?, importe?, destacada}]`, `totales {subtotal, descuento, base, impuestos [{nombre, valor, importe}], suplidos, total}` (con precios; la retención en negativo), `pdf`, `solicitud {id, codigo}` (la de la que sale, si el usuario ve Solicitudes), `comercial` y `puede {responder}`. |
| `GET` | `/api/web/presupuestos/{id}/pdf` | El PDF (`?descargar=1` para descargarlo). `404` si no hay. |
| `POST` | `/api/web/presupuestos/{id}/aceptar` | `{orden_compra?, comentario?}`. `204`. Ya respondido o vencido: `422` con `codigo` `yaRespondido` o `vencido`. |
| `POST` | `/api/web/presupuestos/{id}/rechazar` | `{motivo?}`. `204`, con los mismos `422`. |

#### Facturas de Veolab Web

Requieren el módulo FAC activo (y una licencia que lo incluya) y `FAC_FAC` con acceso en el perfil
(si no, `403`). Solo consulta: no se cambia nada desde la web.

- **Qué facturas:** todas las emitidas de los mismos clientes que en Presupuestos (su cliente y
  subclientes; para el personal, su delegación y las comunes o sus clientes asociados), aunque no se
  hayan enviado. Nunca los borradores (`FACBBOR='T'`).
- **Importes siempre:** quien tiene acceso a Facturas ve los importes aunque el perfil oculte los
  precios (`PERBPRE`) en el resto.
- **Situación:** `rectificativa` (`FACBREC`), `pagada` (`FACBCOB`), `vencida` (`FACDPRV` anterior a
  hoy) o `pendiente`. `pendiente` en el listado es lo que queda (`FACNPEN`) solo si ya se pagó una parte.
- **Líneas** con las mismas reglas que en Presupuestos (`LIFBVER`, grupos plegados con `LIFBAGR`,
  `tipo`), cada una con su `analisis {id, codigo}` si factura una operación (`OPE2*`), para ir a su
  informe; Informes decide si el usuario lo ve. Las notas (`FACCNOT`) no salen.
- **Cobro:** forma de pago (`FACCFOP`) y solo las cuatro últimas cifras de la cuenta (`FACCNUC`).
- **PDF:** el documento PDF más reciente de la factura en su carpeta especial (`DOCFAT`, carpeta 16).
- Abrir una ficha queda en el registro de cambios de Veolab si se auditan las lecturas (`PARBAUL`).

| Método | Ruta | Uso |
|---|---|---|
| `GET` | `/api/web/facturas` | Listado, 25 por página, de la más reciente: `id`, `codigo`, `fecha`, `concepto`, `servicios` (como en Presupuestos), `situacion`, `vencimiento`, `fecha_pago` (pagadas), `total`, `pendiente` (si se pagó una parte) y `cliente` (si ve varios). `ver_cliente`, `anios` (los años con facturas, del más reciente), `meta {pagina, hay_mas, total}`. Filtros: `grupo` (`pendientes`: sin cobrar y no rectificativas; `pagadas`), `anio`, `q` (concepto, número o un servicio, operación o técnica de sus líneas); `pagina`. |
| `GET` | `/api/web/facturas/{id}` | Ficha: lo del listado más `forma_pago`, `cuenta`, `titular {nombre, nif}`, `rectifica {id, codigo}` (la que rectifica), `rectificativas [{id, codigo}]`, `presupuesto {id, codigo}` (si el usuario ve Presupuestos), `verifactu` (registrada y aceptada), `desglose`, `lineas` (como en Presupuestos, con `analisis`), `totales` y `pdf`. |
| `GET` | `/api/web/facturas/{id}/pdf` | El PDF (`?descargar=1` para descargarlo). `404` si no hay. |

#### Muestreo de Veolab Web

Para el personal con `LAB_MUE` y base de Veolab 3 con recogidas (si no, `403`). Escribir exige
modificar en `LAB_MUE`. Con el planificador (módulo PLA y `LAB_PLA`) organiza: ve la ruta de cualquier
recolector. Sin ficha de empleado (`ACCUSU.EMP2*`) solo puede ver la de otro si organiza.

- **Visita:** una recogida (`LABRCG`) del técnico ese día, en su orden (`RCGNORD`), o el cliente de
  sus muestras previstas sueltas de ese día (sin recogida), que se deduce.
- **Muestra:** una fecha de planificación (`LABFEP`, recolector: el de la recogida, el de la fecha o
  el de la planificación) o una operación no programada de la recogida. `estado`: `pendiente`,
  `tomada` (operación con fecha de recogida o recibida) o `no_tomada` (`FEPCEST = 'N'` o anulada).
- **Tomar:** genera la operación desde su fecha (como `POST /planificaciones/generar`) o completa la
  que ya existe, en estado registrada, con la fecha de recogida, el recolector (el de la muestra, aunque
  la tome quien organiza; si no tiene, quien la toma), la posición, el `uuid`
  del dispositivo (`OPECUUI`: repetir la toma no la duplica) y los campos de la toma. Auditoría a
  nombre de «Veolab Web: usuario».
- **Campos de la toma:** los de la pestaña Recolección como los configura la delegación en «Campos»
  (ocultos fuera; sin configurar, los nuevos de la 3.0 ocultos) y los autodefinibles de operación,
  en su orden. `obligatorio`: lo exige `CONCCAO` para recibir; la toma no lo impide.
  Con la casilla «Se toma en campo» (`LABAUT.AUTBCAM`) marcada en alguno, solo los marcados; sin
  ninguna, todos los activos (solo cuenta la marca de un campo que se vería: ni filas tapadas por la
  de la delegación ni campos de baja). Como en «Campos» del escritorio, cloro libre, pH y
  conductividad sin fila de configuración (ni de la delegación ni común) cuentan como marcados; con
  fila, solo si tienen la marca. `medida`: temperatura, cloro, pH, conductividad y autodefinibles
  numéricos. `servicios`: los autodefinibles ligados a servicios (`LABAYS`) solo van en las muestras
  que llevan alguno (la muestra trae `claves_servicios`).
- **Medidas in situ:** las técnicas con «In situ» (`LABTEC.TECBCAM`) de cada muestra por tomar
  (`medidas [{id, nombre, unidad, tipo, opciones}]`, de su operación o de su planificación). Al
  tomar, `medidas: {id: valor}` se graban como resultados (primera columna editable sin fórmula),
  con las reglas de `PUT /resultados`: analista el recolector, fechas las de la toma; no mueven las
  fechas de la operación. Un reintento solo rellena las celdas vacías.
- **Etiquetas:** cada muestra trae `codigos`, los de sus etiquetas sin dirección web ni asteriscos
  (`19+DEL+PLANIFICACIÓN+FECHA` de la fecha prevista, `13+DEL+SERIE+CÓDIGO` de su operación y
  `27+DEL+SERIE+NÚMERO` de las genéricas ya ligadas), para encontrarla al leer su etiqueta también
  sin conexión. Al tomar, `etiquetas` (lecturas tal cual, hasta 20) liga las genéricas (tipo 27,
  `LABETI`) a la operación con las reglas de `PUT /etiquetas/ligar`; la que no se puede ligar (de
  otra operación, anulada, sin emitir u otro código) no impide la toma y vuelve en `avisos`.
- **Firma del cliente:** en una visita que es una recogida, `PUT` admite `firma_imagen` (PNG en
  base64 o data URL; vacía, la borra) y `firmada` (fecha y hora). Se guarda en `LABRFI` (Veolab 3.1,
  en trozos como el logotipo) y la hora en `LABRCG.RCGTFIR`: la de `firmada` si viene y, si no, la
  del momento de grabar la imagen (al borrar la imagen se vacía; al borrar la recogida se borra la
  imagen); sin esa tabla solo se guarda el nombre. La auditoría anota el campo `LABRFI`, como la ficha.
  El detalle de la visita trae `firma_imagen` (si la tiene), `firma_dibujada` (si la base la guarda)
  y `firmada`; `GET /api/web/muestreo/visitas/{id}/firma` da el PNG.
- **Fotos:** `POST /api/web/muestreo/fotos {uuid, toma | muestra | visita, tomada, descripcion?, contenido}`
  (JPEG en base64). La de una toma (`toma`: el uuid con el que se envió; o `muestra`, para añadirla a
  una ya tomada) va a los documentos de su operación; la de una visita que es una recogida, a los de
  la recogida. Se crea con las reglas de
  `POST /documentos` y se llama «Foto AAAA-MM-DD HH.MM.SS»: un reintento no la duplica.
- **Acta de la visita:** la genera la web en el dispositivo (PDF) y la envía por la misma ruta con
  `tipo: acta` y `visita` (solo de una recogida): va a sus documentos como «Acta AAAA-MM-DD HH.MM.SS».
  Para el acta, cada muestra tomada del detalle de la visita trae `tomada` (OPETREC) y `medido`
  (`[{nombre, unidad, valor}]`, lo grabado de los parámetros que se miden en campo).
  El detalle de la visita trae también `actas` (`[{id, nombre}]`, las guardadas en sus documentos,
  la más reciente primero) y `GET /api/web/muestreo/visitas/{id}/actas/{acta}` da el PDF.
- **Ver lo hecho:** `GET /api/web/muestreo/muestras/{id}/toma` da de una muestra tomada `operacion`,
  `recolector`, `tomada`, `medido`, `campos` (`[{nombre, valor}]`, los de la toma con valor),
  `etiquetas` y `fotos` (`[{id, nombre}]`); el detalle de la visita a una recogida trae también sus
  `fotos`. `GET /api/web/muestreo/fotos/{id}` da el JPEG (solo fotos de tomas o visitas que se ven).
- **Plazo mensual (Veolab 3.1, `LABPLO.PLOCPLZ = M`):** la fecha de la planificación solo dice el mes;
  mientras no se le da un día (`LABFEP.FEPBDIA = T`) no sale en la ruta, la semana, Organizar ni
  atrasadas, sino en `/mes`. Con día fijado es como cualquier otra. Sin las columnas, todo tiene día.
- **Corregir la toma:** mientras la muestra no se ha recibido en el laboratorio (operación registrada),
  la toma trae `corregible`, `valores` (por id de campo) y `medidas` (in situ, con `valor`), y
  `PUT /api/web/muestreo/muestras/{id}/toma {tomada, campos?, medidas?}` corrige la fecha y hora, los
  campos y lo medido (vacío borra) con las reglas y la auditoría de las operaciones; recibida, 409.

| Método | Ruta | Uso |
|---|---|---|
| `GET` | `/api/web/muestreo` | `empleado {id, nombre}`, `organiza` (acceso al planificador), `organiza_escribe` (escritura en él: mover visitas al organizar), `escribe` (escritura en Muestreo: tomar), `geoposicion` (módulo GEO activo: si no, la web no pide la ubicación), `plazo_mensual` (hay planificaciones con plazo mensual: la web enseña «Este mes»), `motivos` (`LABMOT`) y `recolectores` (si organiza). |
| `GET` | `/api/web/muestreo/ruta?fecha=AAAA-MM-DD[&empleado=id]` | `fecha`, `empleado`, `visitas [{id, tipo (recogida, cliente), codigo, fecha, cliente {id, delegacion, codigo, nombre, direccion}, orden, llegada, salida, firma, observaciones, resumen {total, tomadas, no_tomadas}, posicion {latitud, longitud} \| null}]`. `posicion` es la del primer punto de muestreo de sus muestras con coordenadas (para el mapa), no la del muestreador. Las visitas «cliente» juntan las fechas previstas sueltas y las tomas del técnico ese día sin recogida ni planificación (nuevas tomas). |
| `GET` | `/api/web/muestreo/semana?fecha=AAAA-MM-DD[&empleado=id]` | `desde`, `empleado`, `dias [{fecha, visitas}]`: los siete días desde la fecha, con las visitas como en la ruta. |
| `GET` | `/api/web/muestreo/atrasadas?fecha=AAAA-MM-DD[&empleado=id]` | `desde`, `hasta`, `empleado`, `visitas`: las visitas de los 30 días antes de la fecha (hoy en el dispositivo) con alguna muestra por tomar, de la más antigua a la más reciente, como en la ruta. |
| `GET` | `/api/web/muestreo/organizar?fecha=AAAA-MM-DD` | Solo quien organiza (`LAB_PLA` y módulo PLA; si no, 403). `fecha`, `columnas [{recolector {id, nombre} \| null, visitas}]`: primero «Sin asignar» (recogidas sin recolector y fechas sueltas sin recolector ni en la fecha ni en la planificación, de su delegación) y después cada muestreador con trabajo ese día, por nombre; las visitas, como en la ruta. |
| `GET` | `/api/web/muestreo/mes?mes=AAAA-MM[&empleado=id]` | `mes`, `empleado`, `resumen` (todas las fechas de plazo mensual del mes, con día o sin él), `visitas [{id, tipo: mes, mes, cliente, resumen, posicion, descripciones}]` (las fechas de plazo mensual sin día y sin recogida, por cliente) y `anteriores` (igual, las del mes anterior que se quedaron sin día y por tomar). |
| `POST` | `/api/web/muestreo/mes/fijar` | `visita` (de `/mes`), `fecha`: da ese día a lo que le queda por tomar y devuelve `{visita, deshacer}`, la visita de ese día y si se puede deshacer. Como «Fijar el día» de Veolab, el día tiene que ser del mes de la visita (`FEPTINI` con su hora y `FEPBDIA = T`; rehace el aviso de la agenda); si no, 422 `dia_fuera_del_mes`. Con el mes ya acabado no se fija: se crea una recogida ese día con esas fechas, que siguen en su mes (`deshacer: false`). Las suyas, con escritura en Muestreo; las de otro, con `organiza_escribe`. |
| `POST` | `/api/web/muestreo/mes/soltar` | `visita` (la suelta de un día): deshace `fijar`; sus fechas de plazo mensual con día fijado que siguen por tomar vuelven al mes (día 1, `FEPBDIA` vacío). Devuelve `{visita}`, la del mes. Mismos permisos que `fijar`; 404 si no hay ninguna. |
| `POST` | `/api/web/muestreo/organizar/mover` | Exige escritura en `LAB_PLA` (`organiza_escribe` en `/api/web/muestreo`), no en Muestreo. `visita`, `fecha`, `recolector` (id o null: sin asignar), `posicion` (desde 0). Pasa la visita a ese día y muestreador en esa posición de su ruta (`RCGNORD` desde 1; detrás de las recogidas si se pide más allá) y devuelve `{visita}`, su id. Una visita suelta se convierte antes en recogida (como «Organizar recogidas…»: sus fechas sin operación y sus tomas sueltas; ligada a la recogida periódica si es una sola). Empezada (llegada, tomadas o no tomadas), solo cambia de orden: 422 `visita_empezada`; sin nada que pueda entrar en una recogida, 422 `muestras_con_operacion`. |
| `GET` | `/api/web/muestreo/lectura?codigo=` | La muestra de una etiqueta leída (código de barras o QR entero, con la dirección web o sin ella): tipo 19 (fecha prevista), 13 (operación) o 27 (genérica ya ligada). Devuelve `{visita, muestra, estado}`; 404 si no es de ninguna muestra de una visita que pueda ver. Para la ruta `/q/` de Veolab Web. |
| `GET` | `/api/web/muestreo/visitas/{id}` | La visita y sus `muestras [{id, tipo (prevista, no_programada), descripcion, lugar, prevista, hora, punto {nombre, ubicacion, latitud, longitud}, servicios, estado, motivo, observaciones, operacion}]`. |
| `PUT` | `/api/web/muestreo/visitas/{id}` | `llegada`, `salida`, `firma`, `latitud`, `longitud` de una recogida. Sin el módulo GEO la posición no se guarda (se ignora). |
| `GET` | `/api/web/muestreo/campos` | `campos [{id, nombre, tipo (texto, numero, fecha, lista, extenso), opciones, libre, obligatorio, predeterminado}]`. |
| `POST` | `/api/web/muestreo/muestras/{id}/tomar` | `{uuid, tomada, latitud?, longitud?, guardar_en_punto?, campos: {id: valor}}` → `{operacion}`. `404` si no es suya o ya está tomada. La posición solo se guarda con el módulo GEO; con `guardar_en_punto`, pasa también al punto de muestreo de la operación si aún no tiene coordenadas (nunca las pisa; auditado en la ficha del cliente). |
| `POST` | `/api/web/muestreo/muestras/{id}/no-tomada` | `{motivo, observaciones?, cuando?}`: solo muestras previstas sin operación. `DELETE` lo deshace. |
| `POST` | `/api/web/muestreo/tomas` | Nueva toma sin programar: lo de tomar más `cliente`, `punto?`, `descripcion?` y `visita?` (si es una recogida, entra en ella). En una visita de otro recolector (quien organiza), la operación es a su nombre. |
| `GET` | `/api/web/muestreo/clientes?q=` | Clientes (los asociados al empleado si los tiene), 30 como mucho. |
| `GET` | `/api/web/muestreo/clientes/{id}/puntos` | Puntos de muestreo en vigor del cliente. |
| `GET` | `/api/web/muestreo/cerca?latitud&longitud` | Los 20 puntos más cercanos (hasta 50 km), con `cliente` y `metros`. Vacío sin el módulo GEO. Las coordenadas de los puntos admiten coma decimal y la letra del hemisferio (`40.4168N`, `3.7038W`). |

Datos de prueba: `php artisan veolab:muestreo-pruebas <bd> <usuario>` crea, para el empleado del
usuario, muestras previstas de hoy, de los dos días siguientes y atrasadas (hace 2 y 5 días), en
recogidas y sueltas, con «Prueba de muestreo» en la referencia de la planificación y en las
observaciones de la recogida. `--borrar` las quita, con las operaciones de las tomas hechas en ellas.

#### Resultados de Veolab Web

Para el personal (nunca clientes) con `LAB_RES` en el perfil (si no, `403`). Los especiales limitan
lo que se ve como en Resultados de Veolab: 1 o 3 todas las operaciones, 2 o 4 las técnicas vinculadas
al empleado del usuario (`LABRES.EMP2`), 5 o 6 las de las secciones de los departamentos de sus
puestos (sin ninguno, solo las secciones sin departamento); además, la delegación del usuario, los estados del perfil
(`PERNESD`/`PERNESH`) y nunca las anuladas. Una fila es una técnica de una operación; «pendiente»,
estado < 5 con alguna celda activa, editable, no casilla y vacía. El cálculo es el de
`ResultadoController` (fórmulas, rangos, marcas, fechas, estado): la web nunca calcula. Como en
FichaResultados, un usuario con delegación solo escribe en las operaciones de su delegación (las
comunes las ve, pero `editable: false` y `bloqueo` con el motivo). Tampoco se escribe en una
operación con un informe validado o pendiente con alguna firma aplicada (con acceso por
departamento, la de uno de sus departamentos o la total), ni en un parámetro que FichaResultados
deja en rojo al abrirla: gráfico de control en error (módulo CDC), equipos vencidos con
«Bloquear» (módulo ALM) o analista sin autorización vigente con «Bloquear» (`bloqueo_parametro`).

| Método | Ruta | Qué hace |
|---|---|---|
| `GET` | `/api/web/resultados/filtros?seccion&recepcion&estados` | La lista de trabajo: `escribe`, `alcance` (todas, vinculadas, departamento), `pendientes` (resultados por introducir: técnicas con alguna celda editable vacía), `estados` (`{desde, hasta}` del perfil, PERNESD/PERNESH, que también limitan lo que ve; null sin límite), `estados_permitidos` (los del perfil, 0 Registrada … 7 Archivada), `estados_predeterminados` (como Resultados de Veolab: Preparada, Iniciada y Finalizada dentro del perfil o, si no llega a ninguno, todos los suyos) y `estados_elegidos` (los aplicados). `estados` en la consulta: los de la muestra separados por comas (`2,3,4`); sin ellos o si ninguno es del perfil, los predeterminados. Se aplican también a `muestras` y a la `hoja` sin lote. `parametros` `[{id, nombre, unidad, seccion, pendientes, antigua, icono, acreditado}]` (`antigua`: la recepción de la muestra pendiente más antigua, null sin pendientes) de todo lo que ve con la sección y la recepción (`hoy`, `semana`: últimos 7 días) elegidas, y `secciones` `[{id, nombre, pendientes, icono}]`. `icono` es `LABSEC.SECNICO` (0-16, la bola de color de la sección en Veolab); `acreditado`, si tiene `RESDACR` (la medalla). Las filas de la hoja llevan igual `seccion_icono` y `acreditado`. |
| `GET` | `/api/web/resultados/muestras?seccion&recepcion&estados&todas&desde` | `{muestras, siguiente}`: las muestras con algo por introducir en los estados elegidos, cada una con `pendientes` (parámetros que le faltan), `inicio`, `fin` y `estado`, para elegirlas de una lista; tandas de 50, de la recepción más antigua a la más reciente. Con `todas`, también las completas, de la más reciente a la más antigua (como el listado de Resultados de Veolab). |
| `GET` | `/api/web/resultados/buscar?texto=` | `muestras [{id, codigo, cliente, descripcion, referencia, recepcion}]` que ve por número (`26-67` o `67`), etiqueta, referencia, descripción o cliente; las 20 más recientes. |
| `GET` | `/api/web/resultados/hoja?parametro&seccion&recepcion&estados&lote&operacion&todas&desde` | `{filas, hay_mas, siguiente, lote}`: una tanda de 50, de la recepción más antigua a la más reciente (`desde` = `siguiente` para la próxima). `lote`: ids de operación separados por comas (50 como mucho), y en la respuesta esas muestras aunque no tengan filas. Solo lo que falta por introducir salvo `todas` (también lo completo); `operacion` (una, de antes) incluye lo completo. Con lote, ni recepción ni estados: las muestras elegidas salen en cualquier estado. Cada fila: `operacion` (con `inicio`, `fin` y `dictamen {id, nombre}` de la muestra), `parametro`, `seccion`, `inicio`, `fin`, `analista`, `observaciones`, `editable`, `bloqueo` (de la operación: delegación, informe validado o firmado), `bloqueo_parametro` (solo de ese parámetro: carta, equipos o autorización) y `celdas [{letra, titulo, tipo (numero, texto, fecha, hora, casilla), valor, marcada, editable, formula, opciones, predeterminado (en las casillas, `T` si se marcan por defecto), marca, grabado}]` (solo las visibles en resultados). |
| `GET` | `/api/web/resultados/opciones` | Lo que ofrece el detalle de una fila: `marcas [{id, nombre, color, fondo, estilo, sustituye}]` (LABMAR sin dar de baja, comunes o de la delegación del usuario), `analistas [{id, nombre}]` (GRHEMP con `EMPBANA` y sin baja, igual), `dictamenes [{id, nombre}]` (LABDIC sin baja, igual) e `historial` (acceso a `ACC_AUD`). |
| `GET` | `/api/web/resultados/historial?fila=` | «Ver modificaciones»: `cambios [{fecha, quien, campo (resultado, inicio, fin, analista, observaciones, otro), letra, titulo, valor, anterior}]` de `ACCAUD` (tabla `LABRES`, fila «operación técnica [columna]»), el más reciente primero, 200 como mucho. Exige `ACC_AUD`; 404 sin él o si no ve la fila. Solo hay lo que Veolab audita (nivel 3). |
| `GET` | `/api/web/resultados/lectura?codigo=` | `{operacion}`: la operación de una etiqueta leída o de un número tecleado; 404 si no es exactamente una de las que ve. Con «Fecha de inicio al leer el código de barras» (`LABCON.CONBFIB`) y escritura, también `inicio` (aaaa-mm-ddThh:mm, la hora del servidor) y `filas [{id, operacion, tecnica}]`, las editables sin inicio: la web les propone esa fecha, que se graba con «Guardar», como FichaResultados. |
| `POST` | `/api/web/resultados/calcular` | `operaciones [{id, tecnicas [{tecnica, valores {letra: valor}, originales?, recalcular?, marcas? {letra: id \| null}, inicio?, fin?, analista? (id \| null), observaciones?}], muestra? {inicio?, fin?, dictamen? (id \| null)}}]` (50 como mucho; `tecnicas` puede ir vacío si solo cambia la muestra; lo que no viene no se toca y null vacía; fin antes que el inicio, error). `muestra` son las fechas y el dictamen de la operación, de arriba de la ficha de Veolab; el motor ajusta el estado como allí (con fin o dictamen, finalizada; sin inicio, sin fin ni dictamen). Aplica lo tecleado sin grabar nada y devuelve por operación `{id, guardada: false, error, avisos [{fila, letra, texto}], filas, muestra {inicio, fin, dictamen}}` con la rejilla resultante. |
| `POST` | `/api/web/resultados/guardar` | Lo mismo, grabando (exige escritura; si no, `403`). Antes comprueba el bloqueo y que nadie haya cambiado las celdas: `conflictos [{fila, letra, valor}]` si el valor actual no es ni el de `originales` ni el nuevo (entonces no graba esa operación). Auditado como «Veolab Web: usuario». |

#### Documentos de Veolab Web

Requieren el módulo DOC activo y `DOC_EXP` con acceso en el perfil (si no, `403`). Nunca los `WEB_*`
del portal antiguo. Solo consulta, con las reglas del Explorador de documentos de Veolab 3:

- **Carpetas** (`DOC_CondicionCarpetasVisibles`): de la delegación del usuario o comunes (todas si
  no tiene delegación), nunca la de planificación, y las especiales solo con el privilegio de su
  apartado (y el módulo en las de Calidad, solicitudes y recogidas).
- **Modo de compartir** (`DIRCCOM`, `DOC_CarpetaCompartida`): `U` todos; `E` empleados; `C`
  empleados y clientes; `O` empleados y otros; `P` solo los perfiles de `DOCDYP` (también los
  empleados). En la raíz, una común (`ZZZDIR`) sin modo es solo para empleados y una especial sin
  modo, de quien tenga el privilegio del apartado. Una subcarpeta sin modo no se comparte, y solo se
  ve si se ve la carpeta superior (no sube a la raíz).
- El **especial 3 de `DOC_EXP`** ve todas las carpetas y la versión principal de todo.
- **Clientes:** no ven los documentos vinculados a fichas de otro cliente (su ficha, operaciones,
  informes sin los históricos, facturas, contratos y presupuestos tienen que ser suyos o de sus
  subclientes), ni lo que no verían en su apartado: informes no visibles (`INFBVIS`), sustituidos o
  de operaciones anuladas o fuera de los estados del perfil, presupuestos sin enviar o archivados y
  facturas en borrador. El personal y los «otros» ven todo lo de sus carpetas.
- **Controlados** (módulo Calidad, `DCT_VersionAAbrir`): con otra edición en curso, quien solo
  consulta recibe la aprobada; quien lo elabora, puede aprobar (especial 1 de `DOC_CTL`) o tiene el
  especial 3 de `DOC_EXP`, la principal. Uno nunca aprobado (borrador) sale con su versión
  principal, como en Veolab 3. Los obsoletos no salen.
- **Accesos directos:** se entrega su destino con las mismas reglas; fuera si está en la papelera.
- Solo PDF e imágenes se abren en el navegador; el resto se descarga siempre (un HTML o un SVG
  abierto en el dominio de la web podría ejecutar código). Cada descarga queda en el registro de
  cambios si se auditan las lecturas (`PARBAUL`).

| Método | Ruta | Uso |
|---|---|---|
| `GET` | `/api/web/documentos/carpetas` | `data [{id, nombre, descripcion, padre}]` por nombre; `padre` es null en la raíz. |
| `GET` | `/api/web/documentos` | `?carpeta=` (sus documentos; `404` si no la ve) o `?q=` (nombre o descripción en todas, hasta 200, con `carpeta {id, nombre}` y `truncado`). Cada uno: `id`, `nombre` (con extensión), `tipo`, `descripcion`, `modificado`, `tamano` (bytes), `edicion` (controlados) y `ver` (se puede abrir en el navegador). |
| `GET` | `/api/web/documentos/{id}/contenido` | El documento (`?descargar=1` para descargarlo). `404` si no lo ve. |

#### Mensajes de Veolab Web

La conversación de un usuario cliente con el laboratorio, sobre la mensajería de Veolab 3 (`MENMEN`
tipo `C`, la ventana Mensajería del escritorio), sin tablas propias. Solo usuarios cliente con
cliente, con el módulo MEN activo (y licencia), Veolab 3 o posterior y `MEN_MEN` en el perfil:
lectura para leer, escritura para escribir (si no, `403`). Sin mensajería no hay alternativa por
email.

- Los mensajes del usuario van al buzón del laboratorio (destino vacío) y avisan (`ACCAVI` tipo `M`)
  a los empleados que atienden mensajes de clientes: `MEN_MEN` con privilegio especial 1 o 2, de la
  delegación del usuario o comunes (como `VeolabMessages`, que usan también los Presupuestos).
- Cada mensaje puede tratar de un análisis (operación), una solicitud o una factura que el usuario ve
  (`MENMEN.OPE2*`, `SOL2*`, `FAC2*`, Veolab 3.1; antes, sin referencias: `referencias: false` y `422`
  `mensajes_sin_referencias` si se envía una). Lo que no ve da `422` `mensajes_referencia`. Veolab
  muestra la referencia con enlace a la ficha y la respuesta la hereda.
- Abrir la conversación (página 1) deja leídos por el usuario los mensajes del laboratorio
  (`MENTLEI`, `USL2*`), quita sus `ACCAVI` y deja leídos sus avisos de la campana.
- Avisos: la tarea `veolab:web-avisos` crea un aviso `mensaje` por mensaje del laboratorio sin leer
  (`mensaje`, `autor`, `referencia {tipo, codigo}`; nunca el texto), en la campana y por push; por
  email no.

| Método | Ruta | Uso |
|---|---|---|
| `GET` | `/api/web/mensajes` | 50 mensajes por página, la 1 la más reciente, en orden cronológico: `id`, `texto`, `fecha`, `propio`, `autor` (los del laboratorio), `leido` (los propios: cuándo los leyó el laboratorio) y `referencia {tipo: informe\|solicitud\|factura, id, codigo (null si ya no la puede abrir), existe, enlace}` o `null`; `fecha` en ISO con desfase. `hay_mas`, `escritura`, `referencias`. `antes=id`: la página anterior a ese mensaje (por cursor: un mensaje nuevo no desplaza las antiguas); `pagina`, la forma antigua. La más reciente deja leídos los del laboratorio, salvo si llega desde otra web (`Sec-Fetch-Site: cross-site`). |
| `POST` | `/api/web/mensajes` | `{texto (hasta 4000), referencia?: {tipo, id}}`: envía un mensaje; `201` con el mensaje. Como mucho 10 por minuto. |

#### Avisos de Veolab Web

Avisos de informes nuevos y notificaciones de Veolab para los clientes: en la campana, por email y como notificación push.

- La tarea `veolab:web-avisos` (programada cada 15 minutos; requiere el cron de
  `php artisan schedule:run`) revisa las cuentas activas de clientes que ya han entrado alguna vez
  y tienen Informes, Solicitudes o Mensajes (con solo uno, solo sus avisos).
  Busca sus informes «nuevos» (los que marca la web) y guarda un aviso por informe en `web_avisos`.
  La primera vez solo toma la foto: lo que ya tenía queda en la campana como leído y no se avisa.
  Si la base se ha recargado con los datos de prueba de Veolab 3.1 (`ACCPAR.PARTPRU` posterior a
  la foto + 30 días), borra los avisos de la cuenta y pone la foto 30 días antes de la carga, para
  volver a avisar de lo reciente de la demostración.
- Email: uno por cuenta y ronda, solo con códigos y enlaces (nunca el PDF ni resultados). La
  persona elige `no`, `inmediato` (en la ronda) o `diario` (`veolab:web-avisos --resumen`, a las 8:00
  de Madrid). El laboratorio puede desactivarlo para todas sus cuentas con
  `php artisan veolab:web-avisos-email {bd} no`. No se envían avisos de más de 72 horas.
- Push (Web Push con VAPID, `minishlink/web-push`): una notificación por ronda a cada dispositivo
  suscrito. Las claves se crean una vez con `php artisan veolab:web-push-claves`, que las escribe en
  el `.env` (`VEOLAB_PUSH_PUBLICA`, `VEOLAB_PUSH_PRIVADA`); sin ellas no se ofrece push. Las
  suscripciones caducadas se borran solas. Al salir de la cuenta, la web da de baja el dispositivo.
- Notificaciones a clientes de Veolab: con el módulo de comunicaciones y el modo de notificación a
  clientes «Usuario» o «Ambos», Veolab crea en `ACCNOT` las de muestra recibida (`B`) y valores
  marcados (`M`, con el texto de aviso de las marcas) para los usuarios del cliente. La tarea las lee
  (las de los últimos 60 días, de operaciones que la cuenta ve) y las muestra en la campana y por
  push (tipos `recibida` y `marcas`); por email no, porque ya las envía Veolab en modo «Email» o
  «Ambos». Si Veolab vuelve a notificar una operación, el aviso vuelve a quedar sin leer. La de
  informe nuevo (`I`) no se usa: la web avisa de los informes por su cuenta.
- Decisiones sobre sus solicitudes: la que crea Veolab (`D`, al aceptar, rechazar o cancelar) para
  quien la registró sale en la campana y por push como tipo `solicitud` (`solicitud`, `codigo`,
  `estado`, `fase`, `descripcion`), solo con el módulo de solicitudes y `CONBSOL`. Al abrir la
  solicitud queda leída.
- Al abrir la ficha o el PDF de un informe, su aviso queda leído en todas las cuentas del
  laboratorio; al abrir la ficha, también las notificaciones de Veolab de esa operación (solo para
  quien la abre). Los avisos se borran a los 90 días. Todo va en tablas de la API, nunca en las de Veolab.

| Método | Ruta | Descripción |
|---|---|---|
| `GET` | `/api/web/avisos` | Los 30 avisos más recientes de los últimos 60 días (`id`, `tipo`, `operacion`, `fecha`, `leido`, `analisis`, `descripcion`; en los de informe `codigo` y `pdf`; en los de marcas `aviso`) y `pendientes` (sin leer). |
| `POST` | `/api/web/avisos/leidos` | Marca leídos los avisos `ids` o, sin `ids`, todos. |
| `PUT` | `/api/web/avisos/preferencias` | `{email: no\|inmediato\|diario}`. |
| `POST`, `DELETE` | `/api/web/avisos/push` | Suscribe este dispositivo (`{endpoint, keys {p256dh, auth}}`, la `PushSubscription` del navegador) o lo da de baja (`{endpoint}`). |

`/api/web/me` incluye `avisos {email, email_laboratorio, push}` para los clientes (`push`: clave
pública VAPID o `null`) y `null` para el resto.

## Convenciones

### Claves y direccionamiento

Cada recurso tiene **una sola ruta** y la clave del registro va **con nombre en la query string**:

```
GET    /api/v2/clientes                                   → listado
GET    /api/v2/clientes?delegacion=&codigo=C001           → un cliente (data con 1 elemento)
POST   /api/v2/clientes                                   → alta (datos en el cuerpo)
PUT    /api/v2/clientes?delegacion=&codigo=C001           → modificación (cambios en el cuerpo)
DELETE /api/v2/clientes?delegacion=&codigo=C001           → baja
```

- Las claves de Veolab son compuestas: `delegacion` + `codigo`, o `delegacion` + `serie` + `codigo`
  (operaciones, informes, facturas...). En las relaciones y subtablas la clave lleva el nombre de cada
  entidad: `servicio_delegacion` + `servicio_codigo` + `tecnica_delegacion` + `tecnica_codigo`.
- **La delegación vacía es un valor válido** (laboratorios sin delegaciones): se envía `delegacion=`
  vacía, o se omite al crear.
- `PUT` y `DELETE` necesitan la clave completa (`400` si falta una parte); el `GET` con la clave
  completa devuelve un elemento, o `data` vacío si no existe.
- Al crear, si no se indica el código, **la API lo genera** con los contadores y el formato de códigos
  de Veolab, y lo devuelve en la respuesta.

### Filtros

Se puede filtrar por cualquier campo del recurso:

| Filtro | Ejemplo |
|---|---|
| Igual | `?estado=2` |
| Uno de varios | `?estado=1,2,3` |
| Mayor o igual / menor o igual | `?fecha_registro[gte]=2026-01-01&fecha_registro[lte]=2026-01-31` |
| Mayor / menor | `?precio[gt]=10&precio[lt]=50` |
| Distinto | `?estado[ne]=7` |
| Contiene | `?descripcion[like]=agua` |
| Vacío / no vacío | `?fecha_baja[null]=T` · `?cliente_codigo[null]=F` |
| Búsqueda de texto | `?search=agua` (en los campos de texto principales del recurso) |
| Dados de baja | `?is_deleted=F` (solo vigentes) · `?is_deleted=T`, en los recursos con baja o anulación (también se puede filtrar por `es_baja`) |

Los campos desconocidos se ignoran. Un valor imposible para el campo (una fecha mal escrita) da `422`.
En campos con fecha y hora, `[lte]=2026-01-31` llega hasta las 00:00 de ese día: use
`[lt]=2026-02-01` para incluirlo entero.

### Orden y paginación

- `?sort=campo` o `?sort=-campo` (descendente); varios separados por comas: `?sort=estado,-codigo`.
  Siempre se desempata por la clave, así que el orden es estable.
- `?page=1&limit=25`: página y tamaño (por defecto 25, máximo 100).

### Formato de las respuestas

Las lecturas devuelven siempre:

```json
{
  "data": [ { "delegacion": "", "serie": "26", "codigo": 143, "estado": 2, "...": "..." } ],
  "meta": { "total": 342, "page": 1, "per_page": 25, "last_page": 14 }
}
```

| Petición | Respuesta |
|---|---|
| `POST` | `201` `{"message": "...", "data": { <clave del registro creado> }}` |
| `PUT`, `DELETE` | `200` `{"message": "..."}` |

Muchos recursos añaden datos relacionados a la lectura (las `lineas` de un presupuesto, las
`fechas` de una planificación, las `columnas` de un resultado, los `autodefinibles` de una
operación...) y los aceptan en la escritura con la misma forma.

### Tipos de datos

- **Booleanos:** `"T"` / `"F"`, como Veolab.
- **Fechas:** `"aaaa-mm-dd"` o `"aaaa-mm-dd hh:mm:ss"`.
- **Referencias vacías:** una referencia a otra ficha sin valor sale como `null` en todos sus campos
  (`cliente_delegacion`, `cliente_codigo`); para quitarla, envíe `null`.
- **Códigos:** numéricos o de texto según la tabla (clientes, productos, usuarios, lotes... son de
  texto y se ordenan alfabéticamente, como en Veolab).
- **Separador decimal:** los textos con números (descuentos como `"10,5%"`, resultados, rangos) se
  aceptan con coma o punto y se guardan con el separador decimal del laboratorio, el mismo que usa
  Veolab en sus equipos. Los importes numéricos son números JSON.

### Versiones de Veolab

La API funciona con bases de datos de Veolab 2.4 y de Veolab 3. Los campos y recursos añadidos
en Veolab 3 (marcados «desde Veolab 3») no se devuelven en una base anterior, y enviarlos da `422`
con un mensaje que lo indica. `meta.version_bd` en los listados y `version_bd` en
`/configuracion/general` dicen la versión de la base de datos de cada laboratorio.

### Errores

| Código | Significado |
|---|---|
| `400` | Falta una parte de la clave. |
| `401` | Sin token, o token caducado o revocado. |
| `404` | Ruta o registro inexistente (en `PUT`/`DELETE`). |
| `405` | Método no admitido en esa ruta. |
| `413` | Fichero demasiado grande. |
| `422` | Datos no válidos o regla de negocio incumplida. |
| `429` | Demasiados intentos de login. |
| `500` | Error interno. Lleva una `referencia` que identifica el error en el registro del servidor: indíquela al comunicar la incidencia. |

Los errores llevan siempre `message` en español; los de validación, además, `errors` por campo:

```json
{ "message": "Datos no válidos", "errors": { "estado": ["El campo estado debe ser un número entero."] } }
{ "message": "La operación está en un informe validado y no puede modificarse" }
```

### Auditoría y sesiones

- Los cambios se auditan como en Veolab, según el nivel de auditoría del laboratorio: altas, bajas,
  modificaciones de fila o de cada campo con su valor anterior. Cambiar solo listas (líneas, operaciones,
  autodefinibles...) deja un suceso de fila; los valores se recortan a 255 caracteres, o a 50 si la base
  no tiene ampliadas `ACCAUD` y `ACAAUD`.
- Cada token aparece en Veolab como una sesión `API REST v2 (token N)`. Con la cabecera opcional
  `X-Veolab-Sesion: <texto>` (por ejemplo, el usuario de su aplicación) la sesión pasa a ser
  `API REST v2 (token N) - <texto>`, para saber en Veolab quién hizo cada cambio.
- Con Verifactu o con la auditoría de facturación activada, presupuestos, contratos y borradores de
  factura dejan además registros encadenados con hash.

## Recursos

Todas las rutas cuelgan de `https://api.veolab.es/api/v2`. `G` = `GET`, `P` = `POST`, `U` = `PUT`,
`D` = `DELETE`. El [manual de referencia](#documentación) detalla los campos de cada recurso.

### Clientes y proveedores

Fichas de clientes con sus puntos de muestreo, proveedores y los catálogos que los clasifican.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/clientes` | G P U D | `SINCLI` | Clientes del laboratorio (datos fiscales, direcciones, facturación, contacto). |
| `/clientes/puntos-muestreo` | G P U D | `LABPUM` | Puntos de muestreo de un cliente, en un árbol de un nivel (categorías y puntos). |
| `/tipos-cliente` | G P U D | `SINTIC` | Tipos de cliente. |
| `/proveedores` | G P U D | `SINPRO` | Proveedores. |
| `/proveedores/productos` | G P U D | `ALMPYP` | Productos que suministra cada proveedor, con su referencia y precio. |
| `/proveedores/evaluaciones` | G P U D | `SINEVA` | Evaluaciones de un proveedor; la última se lleva al proveedor (desde Veolab 3). |
| `/tipos-evaluacion` | G P U D | `SINTIE` | Tipos de evaluación. |
| `/formas-envio` | G P U D | `LABFDE` | Formas de envío de informes. |

- Un punto de muestreo cuelga de la raíz o de una categoría del mismo cliente. Un punto usado en operaciones, planificaciones o facturas no se borra (se da de baja); borrar una categoría borra sus puntos.
- Los códigos de cliente y proveedor son de texto y se ordenan alfabéticamente, como en Veolab.

### Catálogo de análisis

Servicios, parámetros (técnicas) y todo lo que define cómo se analiza, se valora y se cobra.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/servicios` | G P U D | `LABSER` | Servicios: conjuntos de técnicas que se contratan juntas. Desde Veolab 3, opcionalmente exclusivos de un cliente (`cliente_delegacion`, `cliente_codigo`); `?para_cliente_codigo=` (y `para_cliente_delegacion`) lista los que se pueden elegir para ese cliente: los suyos y los que no tienen cliente. |
| `/servicios/tecnicas` | G P U D | `LABSYT` | Técnicas de un servicio, en orden. |
| `/servicios/gastos` | G P U D | `LABSYE` | Gastos (escandallo) de un servicio. |
| `/servicios/precios-cliente` | G P U D | `LABSYC` | Precio y descuento de un servicio para un cliente. |
| `/servicios/precios-tarifa` | G P U D | `LABSYF` | Precio y descuento de un servicio en una tarifa. |
| `/servicios/autodefinibles` | G P U D | `LABAYS` | Campos autodefinibles que se muestran en las operaciones de un servicio. |
| `/parametros` | G P U D | `LABTEC` | Parámetros o técnicas de análisis (unidades, metodología, límites, precio...). |
| `/parametros/columnas` | G P U D | `LABCOT` | Estructura de resultados de una técnica: columnas, formato, fórmulas e intervalos por rango. |
| `/parametros/matrices` | G P U D | `LABTYM` | Matrices en las que se analiza una técnica. |
| `/parametros/normativas` | G P U D | `LABTYN` | Valor y rango de una técnica en una normativa. |
| `/parametros/precios-cliente` | G P U D | `LABTYC` | Precio de una técnica para un cliente. |
| `/parametros/precios-tarifa` | G P U D | `LABTYF` | Precio de una técnica en una tarifa. |
| `/parametros/empleados` | G P U D | `LABTYE` | Personal cualificado para una técnica, en orden. |
| `/parametros/equipos` | G P U D | `LABTYQ` | Equipos de una técnica, con el formato de importación de resultados. |
| `/parametros/consumibles` | G P U D | `LABTYP` | Consumibles que gasta una técnica y en qué cantidad. |
| `/gastos` | G P U D | `LABESC` | Gastos y suplidos que se repercuten en servicios y facturas. |
| `/tarifas` | G P U D | `LABTAR` | Tarifas de precios. |
| `/matrices` | G P U D | `LABMAT` | Matrices (tipos de muestra). |
| `/normativas` | G P U D | `LABNOR` | Normativas de referencia. |
| `/secciones` | G P U D | `LABSEC` | Secciones del laboratorio. |
| `/tipos-operacion` | G P U D | `LABTIO` | Tipos de operación. |
| `/tipos-operacion/matrices` | G P U D | `LABOYM` | Matrices de un tipo de operación. |
| `/marcas` | G P U D | `LABMAR` | Marcas de resultados (incluidas la predeterminada y la de "no evaluable"). |
| `/rangos` | G P U D | `LABRAN` | Rangos de resultados: intervalos con nombre que concreta cada columna de técnica. |
| `/dictamenes` | G P U D | `LABDIC` | Dictámenes de operación y la marca que los provoca. |
| `/opiniones` | G P U D | `LABOEI` | Opiniones e interpretaciones para los informes, con la propuesta automática. |
| `/descripciones` | G P U D | `LABDES` | Descripciones predefinidas de operaciones. |
| `/recolectores` | G P U D | `LABREC` | Recolectores de muestras. |
| `/envases` | G P U D | `LABENV` | Envases predefinidos de las operaciones (desde Veolab 3). |
| `/lugares` | G P U D | `LABLUG` | Lugares de recogida predefinidos (desde Veolab 3). |
| `/motivos-anulacion` | G P U D | `LABMOT` | Motivos predefinidos al anular una fecha de planificación (desde Veolab 3). |
| `/temperaturas` | G P U D | `LABTEM` | Temperaturas predefinidas (desde Veolab 3). |
| `/autodefinibles` | G P U D | `LABAUT` | Definición de los campos autodefinibles de operaciones y lotes. |

- Las relaciones (técnicas de un servicio, precios, matrices...) se direccionan con las dos entidades: `{grupo}_delegacion` + `{grupo}_codigo` de cada una. Con una sola entidad, el GET lista sus relaciones.
- `posicion` es el orden en la ficha; sin indicarla, al final. Las técnicas de un servicio empiezan en la 2.
- Descuentos y precios en texto (`"10%"`, `"15"`) se aceptan con coma o punto y se guardan con el separador decimal del laboratorio.
- Columnas de resultados: se añaden al final y solo se borra la última; las demás se desactivan. `rangos` sustituye los intervalos de la columna.
- Un autodefinible se identifica por su nombre (empieza por letra, sin símbolos, no repetido). Con valores en alguna operación o lote no se borra.
- Desde Veolab 3, un autodefinible puede tener valor predeterminado o fórmula (`predeterminado`), que la API aplica al crear operaciones, planificaciones y lotes y recalcula al modificarlos.
- Marcas, dictámenes y tipos usados por otros registros no se borran (`422`): se dan de baja.

### Operaciones y resultados

El trabajo diario del laboratorio: operaciones (muestras), sus resultados, lotes, órdenes de trabajo, planificaciones y cartas de control.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/operaciones` | G P U D | `LABOPE` | Operaciones (muestras): datos generales, estado, servicios al crear y autodefinibles. |
| `/resultados` | G U | `LABRES` | Resultados: técnicas de cada operación con sus columnas. Lectura y grabación (PUT). Técnicas de las operaciones con sus `columnas` (valor, tipo, formato, fórmula, marca...). `?operacion_*` (cuerpo `{tecnicas: [...], usuario_*...}`) o además `&tecnica_*` (cuerpo de la técnica). |
| `/lotes` | G P U D | `LABLOT` | Lotes de operaciones, con sus autodefinibles de lote. |
| `/ordenes` | G P U D | `LABORD` | Órdenes de trabajo con sus operaciones y su personal. |
| `/planificaciones` | G P U D | `LABPLO` | Planificaciones: operaciones previstas, con fechas únicas o periódicas. `plazo` (Veolab 3.1, si la base tiene `PLOCPLZ`; sin la columna no se devuelve y escribirlo da `422`): D o vacío, el día de cada fecha; M, cualquier día de su mes. Solo con periodicidad mensual o anual. Al regenerar las fechas de una planificación mensual, cada fecha se reconoce por su mes: la que tiene el día fijado lo conserva. |
| `/planificaciones/generar` | P | `LABOPE` | Genera una operación a partir de una planificación. Cuerpo `{delegacion, codigo, fecha, operacion: {...}}`: copia la planificación en una operación nueva. |
| `/planificaciones/fechas` | G U | `LABFEP` | PUT: cambia una fecha planificada (`?delegacion=&codigo=&fecha=`): `{completada: T|F}` y, desde Veolab 3, `anular` (motivo), recolector del día, `observaciones`, `orden` y `fecha_real`. GET (Veolab 3): fechas de todas las planificaciones entre `desde` y `hasta` (máximo 92 días), por recolector, estado, recogida o `plazo` (`dia`, `mes`: plazo mensual sin día, `mensual`); con el plazo de la 3.1, cada fecha trae `plazo` (D o M) y `dia_fijado`, y las de plazo mensual sin día fijado entran si su mes toca el periodo (como el escritorio: se pueden hacer cualquier día del mes; `plazo=dia` las deja fuera). |
| `/recogidas` | G P U D | `LABRCG` | Recogidas (desde Veolab 3): salidas a un cliente con sus muestras (fechas de planificación y operaciones no programadas), estado y totales. |
| `/recogidas/muestras` | P D | `LABRCG` | Añade o quita muestras de una recogida: `{fechas: [...], operaciones: [...]}`. Sin muestras, la recogida se elimina. |
| `/recogidas/ruta` | G | `LABRCG` | Ruta del día de un recolector: sus recogidas en orden y las fechas sueltas asignadas (solo las que tienen día: las de plazo mensual sin día fijado no salen). |
| `/recogidas/orden` | U | `LABRCG` | Orden de las recogidas en la ruta: `{recogidas: [{delegacion, serie, codigo}, ...]}`. |
| `/etiquetas` | G | `LABETI` | Etiquetas genéricas preimpresas (desde Veolab 3); acciones `/etiquetas/emitir` (P), `/etiquetas/estado` (G), `/etiquetas/ligar` y `/etiquetas/anular` (U). |
| `/cartas-control` | G P U D | `LABCDC` | Cartas de control de calidad (módulo CDC): técnicas, resultados, límites e incidencias. |

- Estados de una operación: 0 registrada, 1 recibida, 2 preparada, 3 iniciada, 4 finalizada, 5 validada, 6 enviada, 7 archivada. Al avanzar se rellenan las fechas vacías hasta el nuevo estado; al retroceder se borran las posteriores, como la barra de estados de Veolab.
- Al crear una operación, `servicios` genera sus técnicas, columnas de resultado, gastos, analistas y consumos de almacén con los precios del cliente, la tarifa o el presupuesto. Después, los servicios se cambian en Veolab.
- Si un servicio está varias veces en el presupuesto de la operación (con técnicas o precios distintos), `servicios: [{ "codigo": "160", "linea_presupuesto": 25 }]` elige la línea: su `codigo` en las `lineas` de `GET /presupuestos`. Se toman el precio de esa línea y solo las técnicas que tiene debajo. Sin `linea_presupuesto` se comporta como Veolab: precio de la primera línea del servicio y técnicas de todas ellas. Un servicio solo puede estar una vez en la operación: se crea una operación por línea.
- Los campos autodefinibles van como `"autodefinibles": {"Nombre": valor}`, por nombre.
- Desde Veolab 3: campos de recolección (`fecha_elaboracion`, `fecha_caducidad`, `cloro_libre`, `ph`, `conductividad`, `condiciones_recepcion`, `informacion_cliente`, `pedido`, `transporte`, `conservacion`) en operaciones y planificaciones, comercial de la planificación (heredado del presupuesto) y valores predeterminados y fórmulas de autodefinibles y campos, como en las fichas de Veolab.
- Desde Veolab 3.2: `condiciones_ambientales` y `desviaciones_muestreo` (texto, 255) en operaciones y planificaciones. En bases anteriores no se devuelven, y escribirlos responde 422.
- Lo que se mide en campo (parámetros con `en_campo` = T) se comprueba, en la caducidad de los equipos y en la autorización del analista, con la fecha de la toma; el resto, con la de inicio de la operación.
- Una operación en un informe validado, o pendiente con alguna firma aplicada (de un departamento o la total), no se modifica.
- Resultados: `PUT /resultados` con los valores por letra de columna. La API aplica el formato de la columna, calcula las fórmulas, asigna las marcas por rangos y actualiza fechas, estado y dictamen como la ficha de resultados de Veolab.
- Los números de los resultados se aceptan como número JSON o como texto con coma o punto, y se guardan con el separador decimal del laboratorio.
- Planificaciones: sin fecha, fecha única o periódica (`repeticion`). Con aviso, la API crea el evento de agenda para los usuarios con acceso a planificaciones.
- Fechas de planificación (Veolab 3): cada una está pendiente, generada o anulada (`estado`, `motivo`). Anular solo vale sin operación y se deshace marcándola pendiente; generar la operación también la quita. El recolector del día (`empleado_recolector_*` de la fecha; null = el de la planificación) pasa a toda su recogida si la tiene; cambiar el de la planificación lo cambia en todas sus fechas sin generar. Al cambiar la periodicidad, las fechas pendientes que siguen en el calendario conservan su código, y las generadas y anuladas no se tocan.
- Recogidas (Veolab 3): solo entran fechas sin operación, sin otra recogida y del mismo cliente; toman el recolector de la recogida. Una operación existente entra solo si es suelta (no sale de una fecha planificada). La operación generada desde una fecha entra en la recogida de su fecha con el recolector de la fecha. Estado: `prevista`, `en_curso`, `realizada`, `con_incidencias` o `anulada`. Borrar una recogida deja sus muestras sueltas y manda sus documentos a la papelera.
- Operaciones (Veolab 3): `recogida_*` al crear una muestra no programada y `uuid`, el identificador de la toma en el dispositivo: crear otra vez con el mismo `uuid` devuelve la operación ya creada (`200`) en vez de repetirla.

### Informes y firmas

Informes de resultados con sus operaciones, sus firmas y su estado de validación.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/informes` | G P U D | `LABINF` | Informes con sus operaciones (y operaciones históricas) y sus firmas. |
| `/informes/firmas` | U | `LABINF` | Firma, rechazo o eliminación de una firma de un informe. `?delegacion=&serie=&codigo=` del informe; cuerpo `{accion: firmar|rechazar|eliminar, tipo_firma_*, usuario_*, departamento_*, comentario}`. |
| `/tipos-firma` | G | `LABTIF` | Tipos de firma configurados en Veolab (solo lectura). |

- Un informe final traslada sus fechas y su estado a las operaciones (finalizada, validada, enviada).
- El estado de validación (P pendiente, V validado, R rechazado) lo deciden las firmas. La API no tiene usuario: quien firma se indica en la petición y sus privilegios los comprueba la aplicación cliente.
- Las firmas se aplican en orden; un informe firmado no admite cambios en sus operaciones ni en sus datos principales.
- El documento PDF del informe y su exportación se generan en Veolab.

### Facturación

Presupuestos, contratos y facturas con sus líneas e importes calculados.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/presupuestos` | G P U D | `FACPRE` | Presupuestos con sus líneas e importes. |
| `/contratos` | G P U D | `FACCON` | Contratos con sus líneas. |
| `/facturas` | G P U D | `FACFAC` | Facturas: borradores (alta, cambio y borrado) y estado de las emitidas; sin Verifactu, también facturas definitivas. |
| `/facturas/emitir` | P | `FACFAC` | Sin Verifactu, emite un borrador: `?delegacion=&serie=BOR&codigo=N`. Pasa a su `serie_final` con un código nuevo, que devuelve en `data`. Sin `serie_final`, se emite en la serie vacía, como en Veolab: conviene indicarla siempre al crear el borrador. |

- Las líneas se indican como `lineas` (la rejilla completa) o `servicios` (cada servicio con sus técnicas y gastos, con los precios del cliente o la tarifa). En un PUT sustituyen la rejilla entera.
- Subtotal, base imponible, impuestos, suplidos y total se calculan siempre.
- Desde Veolab 3, `fecha_seguimiento` en presupuestos: al pasarlos a enviado se rellena con los días configurados en Veolab.
- **Con Verifactu la API no emite facturas.** Las definitivas, rectificativas y el envío a la AEAT se hacen en Veolab. Desde la API: borradores (si el laboratorio los tiene activados) y, en las emitidas, solo enviada, cobrada, contabilizada, pendiente, vencimiento, fecha de pago y notas. Si la API no puede leer la licencia, se comporta como con Verifactu.
- **Sin Verifactu la API factura como Veolab**, sin huella ni envío:
  - Con borradores activados, el alta crea un borrador y `/facturas/emitir` lo emite. La fecha de la factura no cambia.
  - Sin borradores, el alta crea la factura definitiva en la `serie` indicada. El `codigo` es opcional: sin él se usa el contador con su múltiplo.
  - Las operaciones de una factura definitiva quedan facturadas y se archivan según el modo de archivo de Veolab (al facturar, al enviar, al cobrar o al contabilizar).
  - Las emitidas sin Verifactu se modifican y eliminan como un borrador. Las rectificativas, solo en Veolab.
- Un borrador puede generarse desde operaciones (como la facturación de Veolab) o convertir un presupuesto o contrato.
- Con Verifactu, presupuestos y contratos no se borran y cada cambio deja un registro encadenado con hash.

### Almacén

Productos, sus series o lotes reales, movimientos, materias primas y préstamos de material.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/productos` | G P U D | `ALMPRD` | Catálogo de productos (equipos y consumibles), con sus existencias. |
| `/familias` | G P U D | `ALMFAM` | Familias de productos (árbol). |
| `/inventario` | G P U D | `ALMSEL` | Series y lotes de cada producto: los elementos reales del almacén. |
| `/inventario/materias` | G P U D | `ALMMAT` | Materias primas consumidas para fabricar una serie o lote. |
| `/inventario/movimientos` | G P U D | `ALMMOV` | Movimientos de almacén (historial de cada serie o lote). |
| `/inventario/trazabilidad` | G | `ALMMOV` | Cadena de trazabilidad de una serie (Veolab 3, ISO 17025 6.5): con qué patrones y materiales de referencia se calibra o verifica, si eran válidos ese día, y qué series se calibran o verifican con ella. `?producto_delegacion=&producto_codigo=&codigo=`. |
| `/inventario/operaciones-afectadas` | G P | `LABOPE` | Equipo no conforme (Veolab 3, ISO 17025 6.4.9): `GET` lista las operaciones en las que se usó la serie desde la última calibración o verificación conforme (o `desde`/`hasta`); `POST` crea la incidencia de trabajo no conforme (clase `T`, origen `Q`) enlazada con la serie y las operaciones elegidas. |
| `/prestamos` | G P U D | `ALMPRE` | Préstamos de material (módulo ALM) con sus líneas. |
| `/pedidos` | G P U D | `ALMPED` | Pedidos a proveedor con sus líneas, estado según lo recibido y requisitos de compra (módulo ALM, desde Veolab 3). |
| `/entregas` | G P U D | `ALMALB` | Entregas de proveedor: el alta crea series o lotes, movimientos de compra y existencias y lleva lo recibido a los pedidos; verificación de lo recibido (módulo ALM, desde Veolab 3). `?pedido_codigo=` (con `pedido_delegacion` y `pedido_serie`) lista las de un pedido. |
| `/equipos` | G P U D | `LABEQU` | Equipos de los clientes que se muestrean (p. ej. transformadores). |
| `/tipos-equipos` | G P U D | `LABTEQ` | Tipos de equipo (árbol). |

- Las existencias de un producto son la suma de sus series y lotes vigentes y se recalculan con cada cambio.
- Cambiar las existencias de una serie o lote genera un movimiento de ajuste; darla de baja, uno de baja. En Veolab 3, como en su ficha de movimiento, un movimiento anotado a mano cambia las existencias de su serie (entradas suman; salidas, bajas, préstamos, anulaciones y consumos restan; el ajuste lleva su signo; el uso no cuenta) y borrarlo lo deshace; los de operaciones, préstamos y entregas se gestionan desde su origen. En bases 2.4 los movimientos a mano no cambian existencias.
- Las operaciones consumen sus consumibles y usan sus equipos al crearse, y los devuelven al borrarse.
- Préstamos: estados R registrado, E entregado, P parcialmente devuelto, D devuelto, C cancelado. Sin existencias suficientes no se graba.
- Pedidos: estados B borrador, E enviado, P recibido en parte, R recibido, C cancelado; P y R los ponen las entregas. Sin referencia, precio o formato, las líneas toman los del proveedor. Un pedido con algo recibido no se borra (se cancela o archiva).
- Patrones y materiales de referencia (Veolab 3, con su script): `tipo_metrologico` (`R` patrón de referencia, `T` patrón de trabajo, `C` material de referencia certificado, `M` material de referencia o control; vacío, producto normal) y `dias_validez_apertura` en `/productos`; datos del certificado (`valor_certificado`, `incertidumbre`, `trazabilidad`, `numero_certificado`, `fecha_certificado`, `acreditado`) y, de solo lectura, `tipo_metrologico` y `caducidad_efectiva` (la menor entre la caducidad y la apertura más los días de validez) en `/inventario`. Filtros `?tipo_metrologico=R,T` y `?patrones=T` en los dos.
- Entregas: las líneas (de pedido, de producto o sueltas) solo se indican al crear. `actualizar_precios: "T"` guarda en el proveedor los precios de compra distintos de los suyos; `verificacion` `A`/`N` apunta fecha y `verificador_*`, y con `poner_fuera_de_uso: "T"` una entrega no conforme deja fuera de uso sus series. Solo se borra si sus series no se han usado, y entonces se deshace todo lo que hizo.

### Residuos

Gestión de residuos del laboratorio (módulo GDR).

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/residuos` | G P U D | `LABRED` | Residuos generados. |
| `/residuos/registro` | P | `LABRED` | Alta masiva: unos datos comunes y una línea por tipo de residuo. Datos comunes y `lineas` `[{tipo_residuo_*, unidades, valor_unitario, valor_total}]`. |
| `/tipos-residuo` | G P U D | `LABTDR` | Tipos de residuo. |

- `es_baja` y `fecha_baja` van juntas; el valor total lo indica el usuario.

### Calidad

Incidencias de calidad (módulo CAL, desde Veolab 3; ISO/IEC 17025 7.9, 7.10 y 8.5-8.7): quejas, trabajo no conforme, hallazgos de auditoría, mejoras y riesgos. Ensayos de aptitud e intercomparaciones (7.7.2): rondas, muestras y resultados con su puntuación. Auditorías internas y externas (8.8): programa, alcance, hallazgos y cobertura.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/incidencias` | G P U D | `CALINC` | Incidencias: clase, origen, tipo, datos, tratamiento, verificación y cierre. Además de los campos, `?enlace_tabla=&enlace_delegacion=&enlace_serie=&enlace_codigo=` (las de un registro: operación, informe, cliente...), `?propias_usuario_codigo=` (las que ve un usuario sin privilegio de ver todas) y `?abiertas=T`. |
| `/incidencias/estado` | U | `CALINC` | Cambio de estado. `?delegacion=&serie=&codigo=`; cuerpo `{estado, motivo_anulacion, usuario_*}`. |
| `/incidencias/historial` | G | `ACCAUD` | Historial de la incidencia (registro de cambios y su archivo): quién cambió qué y cuándo, de la incidencia y de sus acciones, enlaces e implicados. `?delegacion=&serie=&codigo=`; `meta.aviso` si el registro está desactivado, no hay sucesos o no hay detalle por campo. |
| `/incidencias/acciones` | G P U D | `CALACC` | Acciones (corrección, correctiva, mejora) con responsable, fechas y eficacia. |
| `/incidencias/enlaces` | G P D | `CALIYE` | A qué afecta: operaciones, informes, clientes, proveedores, empleados, técnicas, equipos o productos, cartas de control, otras incidencias, ensayos de aptitud y auditorías. |
| `/incidencias/enlaces/informes` | P | `CALIYE` | Enlaza los informes de las operaciones enlazadas. Cuerpo `{incidencia_delegacion, incidencia_serie, incidencia_codigo}`. |
| `/incidencias/implicados` | G P D | `CALIEM` | Empleados implicados, que reciben los avisos. |
| `/tipos-incidencia` | G P U D | `CALTIN` | Tipos de incidencia, con la clase que proponen. |
| `/ensayos-aptitud` | G P U D | `CALEAP` | Ensayos de aptitud e intercomparaciones (ISO/IEC 17025 7.7.2): organizador (proveedor), programa, ronda, fechas, estado, límites de evaluación y conclusión. Además de los campos, `?abiertas=T`, `?anio=`, `?con_insatisfactorios=T`, `?parametro_codigo=` y `?operacion_codigo=` (las rondas de una operación). |
| `/ensayos-aptitud/incidencia` | P | `CALINC` | Abre una incidencia de trabajo no conforme enlazada a la ronda y a sus muestras. `?delegacion=&serie=&codigo=`; cuerpo `{incidencia_detectada_por_*, incidencia_usuario_*, incidencia_serie}`. |
| `/ensayos-aptitud/muestras` | G P U D | `CALEAO` | Operaciones que son las muestras de la ronda, con su identificación (A, B...). |
| `/ensayos-aptitud/resultados` | G P U D | `CALEAR` | Resultados por parámetro: lo enviado, lo que da el organizador y la puntuación y la evaluación que calcula la API, con el aviso de tendencia. Además de los campos, `?no_satisfactorias=T`, `?difiere=T`, `?aviso_tendencia=T`, `?organizador_codigo=`, `?programa=`, `?ronda=`, `?anio=` y `?estado_ensayo=`. |
| `/ensayos-aptitud/resultados/traer` | P | `CALEAR` | Trae los parámetros con resultado de las muestras. Cuerpo `{ensayo_delegacion, ensayo_serie, ensayo_codigo}`. |
| `/ensayos-aptitud/familias` | G P U D | `CALFAE` | Familias de ensayos del plan de intercomparaciones: nombre, frecuencia mínima en años, programa y organizador previstos, justificación, baja y `parametros` (`CALFAT`, se sustituyen). Además de los campos, `?parametro_codigo=`. |
| `/ensayos-aptitud/plan` | G | `CALFAE` | Plan de intercomparaciones (solo lectura): por familia, cada año de `?desde=` a `?hasta=` (realizado con la peor evaluación, en curso, no realizado o previsto), la próxima participación y la situación; los parámetros acreditados sin familia y el resumen para la revisión por la dirección. `?bajas=T`, `?delegacion=`. |
| `/ensayos-aptitud/tendencia` | G | `CALEAR` | Tendencia de un parámetro (solo lectura): sus resultados en el orden del tiempo con la puntuación y las rachas de aviso (cuestionables seguidos o posible sesgo). `?parametro_delegacion=&parametro_codigo=`. |
| `/auditorias-calidad` | G P U D | `CALAUI` | Auditorías internas y externas (ISO/IEC 17025 8.8): tipo, año del programa, fechas, estado, auditor jefe o entidad externa, criterios y conclusión, con `equipo` y `auditados` (`CALAUQ`), `apartados` (`CALAUX`), `delegaciones` (`CALAUL`) y `ensayos_presenciados` (`CALAUV`), que se sustituyen; la lectura añade los `hallazgos` (incidencias enlazadas) y `hallazgos_abiertos`. Además de los campos, `?auditor_codigo=`, `?auditado_codigo=`, `?con_hallazgos_abiertos=T`, `?apartado=` y `?parametro_codigo=`. |
| `/revisiones-direccion` | G P U D | `CALRDI` | Revisión por la dirección (ISO/IEC 17025 8.9): periodo revisado, fecha y lugar de la reunión, estado, quién la aprueba, asistentes externos, las cuatro salidas de 8.9.3 y observaciones, con `asistentes` (`CALRDA`) y `delegaciones` (`CALRDL`), que se sustituyen, y los quince `temas` de 8.9.2 (`CALRDX`: datos del sistema y análisis), que se cambian por tema; la lectura añade `decisiones` y `decisiones_abiertas`. Además de los campos, `?anio=`, `?asistente_codigo=` y `?con_decisiones_abiertas=T`. Modificar, recoger datos y eliminar admiten `?usuario_delegacion=&usuario_codigo=` (debe ser responsable de calidad). |
| `/revisiones-direccion/recoger-datos` | P | `CALRDX` | Escribe los datos del sistema de los temas b (objetivos de calidad del año), c (control de documentos) y d-o (resumen del periodo y las delegaciones de la revisión). Solo en borrador. `?delegacion=&serie=&codigo=`; cuerpo `{sobrescribir: "T"}` si ya los tenían. |
| `/revisiones-direccion/decisiones` | G | `CALIYE` | Decisiones de la revisión (incidencias enlazadas): código, título, responsable, fecha prevista de la acción más próxima y estado. `?delegacion=&serie=&codigo=`. |
| `/indicadores-calidad` | G P U D | `CALKPI` | Indicadores de calidad: descripción, `calculo` (los 18 automáticos de Veolab, `INF_PLAZO`…; vacío = manual), unidad, `sentido` (`S` mejor si sube, `B` si baja), `periodicidad` de los valores manuales (`M`, `T`, `S`, `A`), decimales, definición y baja. La API crea solo manuales (código = el siguiente al mayor, nunca menos de 19); los de Veolab solo admiten cambiar la baja y no se eliminan; no se elimina el que usa algún objetivo. `?para_delegacion=`, `?automatico=T`. |
| `/indicadores-calidad/valores` | G U D | `CALKPV` | Valores de un indicador manual (`?delegacion=&codigo=`, más `&fecha_inicio=` en PUT y DELETE): `PUT` crea o sustituye `{valor, fecha_fin, observaciones}` (sin `fecha_fin`, el fin según la periodicidad). `GET` admite `?desde=&hasta=`. |
| `/indicadores-calidad/valor` | G | `CALKPI` | Valor calculado del indicador `?codigo=` de `?desde=` a `?hasta=` (por defecto, del 1 de enero a hoy) con los datos de `?delegacion=` (vacía = todo el laboratorio). Manuales: la media de sus valores con inicio en el periodo. |
| `/objetivos-calidad` | G P U D | `CALOBJ` | Objetivos de calidad anuales: año, descripción, indicador, meta, responsable, plan y, al cerrarlos, valor alcanzado, resultado (`S`, `P`, `N`), conclusión y fecha de cierre. La lectura añade `valor` (el congelado si está cerrado; si no, el calculado del año hasta hoy), `cumple`, `semaforo` (`verde`, `ambar`, `rojo`) y `mejoras`. Solo los abiertos se modifican o eliminan. Además de los campos (`?anio=`…), `?para_delegacion=`. |
| `/objetivos-calidad/cerrar`, `/reabrir` | P | `CALOBJ` | Cierra (`{valor, resultado, conclusion}`; sin `valor`, el calculado del año) o reabre el objetivo. `?delegacion=&codigo=`. |
| `/objetivos-calidad/duplicar` | P | `CALOBJ` | Copia los objetivos de `?anio=` (y `?delegacion=`, si se indica) al año siguiente, abiertos. |
| `/objetivos-calidad/seguimiento` | G | `CALOBJ` | Valor, cumplimiento y semáforo por trimestres y del año. `?delegacion=&codigo=`. |
| `/objetivos-calidad/mejora` | P | `CALINC` | Crea la incidencia de mejora (clase `M`, origen `D`) y la enlaza al objetivo (`CALIYE` tipo `CALOBJ`). `?delegacion=&codigo=`; cuerpo opcional `{delegacion, serie, descripcion, detalle, detectada_por_*, usuario_*}`. |
| `/auditorias-calidad/cobertura` | G | `CALAUX` | Cobertura del programa (solo lectura): cada apartado de la norma por años de `?desde=` a `?hasta=` (auditado, previsto o, hasta el año actual, sin auditar) y los parámetros acreditados sin ensayo presenciado desde `?ciclo_desde=` (por defecto, hace un año). `?delegacion=`. |
| `/auditorias-calidad/listas` | G P U D | `CALLVE` | Listas de verificación de auditorías (plantillas): descripción, `uso` (`G` auditoría, `T` ensayo presenciado), `predeterminada` (una por uso y delegación), `baja` y `preguntas` (`CALLVQ`: orden, apartado, pregunta, qué revisar y referencia), que se sustituyen. El código es el siguiente al mayor. Solo se eliminan si ninguna auditoría las ha usado, y nunca las comunes 1 y 2 de Veolab. `?para_delegacion=`. |
| `/auditorias-calidad/listas/duplicar` | P | `CALLVE` | Copia una lista con sus preguntas. `?delegacion=&codigo=`; cuerpo opcional `{delegacion, descripcion}`. |
| `/auditorias-calidad/lista` | G P U D | `CALAUP` | Lista de verificación de una auditoría (`?delegacion=&serie=&codigo=`, más `&linea=` en PUT y DELETE): pregunta, resultado (`C`, `N`, `O`, `X`; vacío sin responder), evidencia, orden y hallazgo (incidencia enlazada a la auditoría). El GET añade `meta.resumen` y `meta.resumen_apartados` (por apartado en el orden de la norma: `apartado`, `titulo`, `preguntas`, `conformes`, `no_conformes`, `observaciones`, `no_aplican`, `sin_responder`; sin `?auv=`, solo las de la auditoría, como el marcador `resumenapartadoslistaauditoria`); `?auv=` filtra por ensayo presenciado (`0`, las de la auditoría). Anulada, solo lectura. |
| `/auditorias-calidad/lista/cargar` | P | `CALAUP` | Copia las preguntas de `listas[]` a la auditoría (o a su ensayo presenciado `auv`), sin repetir apartado y texto; con `solo_alcance` (por defecto), solo las de los apartados del alcance (si está vacío, todas). |
| `/auditorias-calidad/lista/hallazgo` | P | `CALINC` | Crea la incidencia del hallazgo de una pregunta «No conforme» u «Observación» (clase N, origen según el tipo, apartado, título = la pregunta, detalle = la evidencia), la enlaza a la auditoría y la guarda en la pregunta. `?delegacion=&serie=&codigo=&linea=`. |

- Estados: R registrada → T en tratamiento → V en verificación → C cerrada, y A anulada. Las no conformidades, las quejas y las incidencias con una acción correctiva pasan por verificación; el resto se cierra al terminar el tratamiento. Cada paso exige lo mismo que la ficha de Veolab (gravedad y responsable, causa y acción correctiva, decisión, eficacia, verificador, comunicación al cliente, motivo de anulación).
- Cerrada o anulada, la incidencia y sus acciones, enlaces e implicados son de solo lectura hasta que se reabre. Las acciones solo se cambian en tratamiento o en verificación.
- Las quejas no se eliminan nunca: se anulan. La API no tiene sesión: `usuario_*` es quien registra la incidencia y, en el cambio de estado y el borrado, quien da el paso (opcional: con él se comprueban sus privilegios como en Veolab; sin él, la API actúa como responsable de calidad).
- Al registrar, cambiar de estado o tocar las acciones se crean los avisos de calidad (notificaciones `Q` y `K`), según la configuración de notificaciones.
- Ensayos de aptitud: estados P pendiente de enviar, E enviada (sola al poner la fecha de envío), V evaluada (sola al poner la fecha del informe del organizador) y C cerrada, que exige la conclusión del laboratorio y deja la ronda, sus muestras y sus resultados en solo lectura hasta que se reabre; una cerrada no se elimina. La puntuación de comprobación (z, z′, zeta, En, D %, sobre log10 si se indica) y la evaluación (la del organizador o la propuesta según los límites de la ronda, ±2/±3 por defecto) las calcula la API al grabar, como Veolab. Con `abrir_incidencia=T`, si hay insatisfactorios y ninguna incidencia, se abre la que Veolab propone.
- Auditorías: estados P prevista, R realizada (exige la fecha de inicio), I informe emitido (exige la fecha del informe), C cerrada (exige que ningún hallazgo siga abierto) y A anulada. Los hallazgos son incidencias de clase `N` con su `apartado` de la norma, enlazadas a la auditoría (`/incidencias/enlaces` con la tabla `CALAUI`). En la interna se guarda el auditor jefe y en la contratada y las externas la entidad y el nombre del auditor externo (lo otro se vacía). Al grabar se devuelven en `avisos`, sin bloquear, el auditor que está entre los auditados (independencia) y la auditoría interna sin auditor. `/auditorias` sigue siendo el registro de auditoría de cambios (`ACCAUD`).
- Revisión por la dirección: estados B borrador → C celebrada (exige la fecha de la reunión, algún asistente y el análisis de los quince temas) → P aprobada (exige quién la aprueba y pone la fecha de aprobación), y A anulada desde borrador o celebrada; reabrir es volver a borrador. Aprobada o anulada es de solo lectura. Al crearla, el periodo por defecto va desde el día siguiente al fin de la última revisión no anulada hasta hoy (sin ninguna, el año anterior). Solo se elimina en borrador y sin decisiones ni documentos. Las decisiones son incidencias de clase `M` con origen `D` enlazadas con la tabla `CALRDI`.
- Objetivos e indicadores de calidad: solo el responsable de calidad (especial 1 de `CAL_OBJ`) escribe; con `?usuario_delegacion=&usuario_codigo=` se comprueba y sin él la API actúa como tal. Cumple si el valor alcanza la meta (mejor si sube: `>=`; si baja: `<=`); semáforo ámbar si se queda a menos de un 10 % de la meta. El tema b de la revisión por la dirección («Recoger datos») trae una línea por objetivo del año del fin del periodo.

### Personal y formación

Empleados, cargos, departamentos y el plan de formación.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/empleados` | G P U D | `GRHEMP` | Empleados. |
| `/empleados/ausencias` | G P U D | `GRHAUS` | Ausencias de un empleado. |
| `/empleados/curriculum` | G P U D | `GRHCUR` | Currículum de un empleado en la empresa (cargo y departamento por periodo). |
| `/empleados/formacion` | G P U D | `GRHFOR` | Formación de un empleado fuera del plan de formación. |
| `/empleados/clientes` | G P U D | `GRHCLI` | Clientes asociados a un empleado. |
| `/empleados/cargos` | G P U D | `GRHEYC` | Cargos de un empleado, en orden. |
| `/empleados/autorizaciones` | G P U D | `GRHAUT` | Autorizaciones de un empleado por técnica (desde Veolab 3). |
| `/cargos` | G P U D | `GRHCAR` | Cargos (puestos de trabajo). |
| `/cargos/tareas` | G P U D | `GRHTAR` | Tareas de un cargo. |
| `/departamentos` | G P U D | `GRHDEP` | Departamentos. |
| `/cursos` | G P U D | `GRHPAF` | Cursos del plan de formación. |
| `/cursos/alumnos` | G P U D | `GRHALU` | Alumnos de un curso y su evaluación. |
| `/cursos/profesores` | G P U D | `GRHPRO` | Profesores de un curso. |

- Las subtablas (ausencias, currículum, formación, tareas) se direccionan con la entidad padre y un `codigo` de línea, que sin indicarlo es el siguiente dentro del padre.

### Gestión documental

Carpetas y documentos con versiones, vinculados a cualquier ficha de Veolab.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/documentos` | G P U D | `DOCFAT` | Documentos: propiedades, carpeta y entidad vinculada. El alta va en multipart. |
| `/documentos/contenido` | G P | `DOCFAT` | Descarga (GET) o sustitución (POST, multipart) del contenido. `?delegacion=&codigo=[&version=][&inline=T]`: descarga el fichero. `?delegacion=&codigo=`, multipart con `fichero`: contenido nuevo (o versión nueva). |
| `/documentos/accesos` | G | `DOCFAT` | Veolab 3. Accesos directos que apuntan a un documento (`?delegacion=&codigo=`), con su carpeta y ficha. |
| `/documentos/versiones` | G U D | `DOCVER` | Versiones de un documento: restablecer o borrar. Versiones de un documento. `es_actual: "T"` restablece la versión. Borra una versión (no la actual). |
| `/documentos/carpetas` | G P U D | `DOCDIR` | Carpetas. |
| `/documentos/carpetas/perfiles` | G P D | `DOCDYP` | Perfiles con los que se comparte una carpeta. |
| `/documentos/controlados` | G | `DOCFAT` | Veolab 3. Lista de documentos controlados (ISO 17025 8.3) con su edición vigente. Filtros `estado` (B, V, P pendiente de aprobar, O), `tipo`, `carpeta_*` (con subcarpetas), `revision_vencida`, `revision_proxima` y `texto`. |
| `/documentos/aprobar` | P | `DOCFAT` | Veolab 3. Aprueba la versión principal como edición vigente: `{edicion, motivo, fecha_edicion, aprobada_por_*, requiere_lectura}`. Con revisión antes de aprobar, solo una edición revisada. |
| `/documentos/revisar` | P | `DOCFAT` | Veolab 3. Revisión sin cambios: última revisión hoy y próxima recalculada (sin periodicidad, la próxima revisión no se toca; tampoco al aprobar). |
| `/documentos/descartar` | P | `DOCFAT` | Veolab 3. Descarta las versiones sin aprobar y vuelve a la edición aprobada. |
| `/documentos/lecturas` | G P | `DOCLEC` | Veolab 3. Lecturas de ediciones aprobadas por empleado. |
| `/documentos/lecturas/estado` | G | `DOCLEC` | Veolab 3, fase 2. Lecturas de la edición vigente de un documento (`?delegacion=&codigo=`) con sus destinatarios resueltos en personas: leída (con fecha), pendiente o vencida. |
| `/documentos/lecturas/pendientes` | G | `DOCLEC` | Veolab 3, fase 2. Documentos que un empleado tiene pendientes de leer (`?empleado_delegacion=&empleado_codigo=` o `usuario_*`), vencidos primero. |
| `/documentos/destinatarios` | G U | `DOCDIS` | Veolab 3, fase 2. Destinatarios de un documento (`?delegacion=&codigo=`) o de una carpeta (`?carpeta_delegacion=&carpeta_codigo=`): todo el personal, empleado, cargo, departamento o autorizados del parámetro. PUT con la lista entera. |
| `/documentos/revisar-edicion` | P | `DOCVER` | Veolab 3, fase 2. Revisa la edición en curso antes de aprobarla (carpetas con revisión antes de aprobar): `{comentario}`. |
| `/documentos/devolver-edicion` | P | `DOCVER` | Veolab 3, fase 2. Devuelve la edición en curso a borrador: `{motivo}` obligatorio. |
| `/documentos/copias` | G P U D | `DOCCOP` | Veolab 3, fase 2. Copias controladas en papel de un documento, con `por_retirar` (de una edición anterior a la vigente y sin retirar). |

- El alta y el contenido se envían en `multipart/form-data` con el campo `fichero`; el resto, en JSON.
- Un documento se vincula a una ficha (cliente, operación, informe, factura...) de su misma delegación.
- La papelera es la carpeta 0: `DELETE` envía a la papelera y `definitivo=T` (o borrar desde la papelera) lo elimina.
- Con control de versiones, cada contenido nuevo crea una versión. La compresión ZIP sigue la configuración de Veolab.
- Control de documentos (Veolab 3): por carpeta (heredado por las subcarpetas) con excepción por documento (`controlado`). Un controlado lleva siempre versiones: subir contenido crea una versión nueva que queda pendiente de aprobar hasta `POST /documentos/aprobar`, y quien solo consulta descarga la edición aprobada si se indica el usuario. Aprobar, revisar, marcar obsoleto y cambiar el control exigen el privilegio de aprobar documentos (`DOC_CTL` especial 1) si se indica el usuario. Solo con el módulo Calidad activo: sin él no hay documentos controlados, los datos de control se leen pero no se escriben y las rutas del control responden `422`.
- Accesos directos (Veolab 3): `POST /documentos` sin fichero con `acceso_directo_delegacion` y `acceso_directo_codigo` (más carpeta y ficha) crea un acceso a ese documento, que puede estar en cualquier carpeta o ficha. No tiene contenido propio: la descarga entrega el destino con sus reglas de control; versiones, lecturas, aprobar, revisar y descartar se hacen sobre el destino (`422` en el acceso). Renombrar el destino renombra sus accesos y borrarlo definitivamente los borra. Los accesos no cuentan como documentos controlados.
- El tamaño máximo lo fija el servidor (en el de Spuch, 100 MB); por encima, `413`.

### Agenda y comunicaciones

Agenda de los usuarios, festivos, notificaciones, mensajería y avisos emergentes.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/agenda` | G P U D | `AGEAGE` | Eventos de agenda de un usuario (fecha única o periódicos), con asistentes y avisos. |
| `/agenda/fechas` | G | `AGEAGE` | Fechas de los eventos de un usuario entre dos fechas (vista de calendario). `?usuario_*&desde=&hasta=`: fechas propias y de los eventos a los que asiste. |
| `/agenda/estados` | G P U D | `AGEEST` | Estados de los eventos. |
| `/agenda/clasificaciones` | G P U D | `AGECLA` | Clasificaciones de los eventos. |
| `/periodicidad/fechas` | P | `—` | Vista previa de las fechas que genera una periodicidad, sin grabar. Cuerpo `{inicio, repeticion, delegacion, horizonte}`. |
| `/festivos` | G P U D | `AGEFES` | Calendario de festivos (para las fechas laborables). |
| `/notificaciones` | G D | `ACCNOT` | Notificaciones de los usuarios: lectura y borrado. |
| `/mensajes` | G P | `MENMEN` | Mensajes entre usuarios (módulo MEN desde Veolab 3, COM antes); con Veolab 3, conversación de los usuarios cliente con el laboratorio y fecha de lectura. Con referencias (Veolab 3.1), la respuesta del laboratorio a un cliente hereda la del último mensaje del cliente si lo referido aún existe. |
| `/mensajes/conversacion` | G | `MENMEN` | Conversación entre dos usuarios, en orden. `?usuario_*&con_*[&desde=]`. |
| `/mensajes/leidos` | P | `MENMEN` | Marca como leídos los mensajes de un usuario. Cuerpo `{usuario_*[, con_*]}`. |
| `/avisos` | G D | `ACCAVI` | Avisos emergentes pendientes de un usuario. |
| `/avisos/vistos` | P | `ACCAVI` | Marca como vistos todos los avisos vencidos de un usuario. Cuerpo `{usuario_*[, tipo]}`. |
| `/avisos-servicio` | G | — | Avisos de servicio de SPUCH vigentes para el laboratorio (cortes programados, incidencias urgentes y comunicaciones), los mismos que muestra Veolab; urgentes primero. Solo lectura. Si spuch.com no responde, `data` vacío y `meta.disponible = false`, nunca un error. Fechas en hora peninsular española (`meta.zona_horaria`). |
| `/tareas-pendientes` | G | `—` | Tareas pendientes de un usuario (Veolab 3, módulo COM, funcionalidad `COM_TAR`), calculadas al vuelo: incidencias y acciones, auditorías, ensayos de aptitud, revisión por la dirección y documentos controlados (revisar y aprobar ediciones, revisión periódica, lecturas pendientes y copias por retirar, con el módulo CAL), proveedores, autorizaciones, firmas, solicitudes, fecha de compromiso de las operaciones, calibración, verificación y mantenimiento de equipos, patrones y materiales de referencia caducados o a punto de caducar, stock bajo el mínimo, seguimiento de presupuestos, gráficos de control en error, familias del plan de intercomparaciones, objetivos de calidad sin definir o sin cerrar y, del muestreo de campo (Veolab 3.1), muestras no tomadas y muestras de campo sin recibir; desde Veolab 3.1, las tareas manuales que tiene asignadas (`TM`). `?usuario_*[&tipo=&grupo=&solo_vencidas=T&solo_mias=T]`. Solo lectura. |
| `/tareas-pendientes/recuento` | G | `—` | Recuento de las tareas pendientes de un usuario: `{total, vencidas, por_tipo}`. Mismos parámetros. |
| `/tareas-manuales` | G P U D | `ACCTMA` | Tareas anotadas a mano (Veolab 3.1) para uno mismo o para otro usuario: tarea, notas, fecha límite, asignada a, realizada (fecha y usuario) y registro relacionado opcional. `?usuario_*` obligatorio en todos los métodos; solo las ven y cambian su creador y su asignado. Filtros `realizada=T\|F`, `asignadas_a_mi=T`, `encargadas_a_otros=T`. |

- La API no tiene sesión de usuario: estas rutas trabajan sobre el usuario que se indique (`usuario_delegacion` + `usuario_codigo`), que la aplicación cliente toma de su usuario conectado.
- Periodicidad (`repeticion`): diaria, semanal, mensual o anual, con fin por fecha o por número de repeticiones y traslado opcional al siguiente día laborable. Las fechas se generan hasta el horizonte de periodicidades de Veolab (al menos 180 días).

### Usuarios, configuración y auditoría

Usuarios de Veolab y sus perfiles, la configuración del laboratorio (lectura) y la auditoría.

| Ruta | Métodos | Tabla | Descripción |
|---|---|---|---|
| `/usuarios` | G P U D | `ACCUSU` | Usuarios de Veolab (con su contraseña de Veolab, solo de escritura). Con Veolab 3, `abrir_tareas_al_iniciar` (`T`/`F`). |
| `/usuarios/firma` | G P D | `—` | Firma digitalizada de un usuario (imagen BMP, JPG o GIF). `?delegacion=&codigo=[&inline=T]`: descarga la imagen. Multipart con `fichero`: sustituye la firma. Quita la firma. |
| `/perfiles` | G P U D | `ACCPER` | Perfiles de usuario. |
| `/perfiles/permisos` | G U | `—` | Permisos de un perfil sobre cada funcionalidad. `?perfil_delegacion=&perfil_codigo=`: todas las funcionalidades con su acceso. Cuerpo `{permisos: [{funcionalidad, acceso: E|L|null, especial}]}`. El portal web (`WEB*`) no aparece: todo perfil lo tiene siempre. |
| `/funcionalidades` | G | `ACCFUN` | Funcionalidades de Veolab (solo lectura). Descripción en el idioma de `?idioma=` o `Accept-Language`. |
| `/modulos` | G | `ACCMOD` | Módulos de Veolab, activos y licenciados (solo lectura). |
| `/delegaciones` | G P U D | `ACCDEL` | Delegaciones del laboratorio. |
| `/configuracion/general` | G | `ACCPAR` | Configuración general (solo lectura, sin contraseñas). |
| `/configuracion/laboratorio` | G | `LABCON` | Configuración del laboratorio (solo lectura). |
| `/configuracion/codigos` | G | `ACCCFC` | Formato y numeración de los códigos por tabla (solo lectura). |
| `/configuracion/imagen-acreditacion` | G | `—` | Imagen de acreditación de los informes (solo lectura). Descarga la imagen (`inline=T` para mostrarla). |
| `/series` | G | `ACCCLT` | Series y contadores (solo lectura). |
| `/auditorias` | G | `ACCAUD` | Registro de auditoría (solo lectura). |
| `/auditorias-archivadas` | G | `ACAAUD` | Auditoría archivada (solo lectura). |

- **La API no aplica privilegios de usuario:** el token da acceso total al laboratorio. Los perfiles y permisos se mantienen para que la aplicación cliente los aplique.
- La contraseña (`contrasena`) se guarda como Veolab, para que el usuario entre en Veolab con ella; nunca se devuelve.
- La configuración se mantiene en las pantallas de Veolab; la API solo la lee y nunca devuelve contraseñas ni la licencia cifrada.


## Lo que se hace desde Veolab

La API cubre la gestión diaria; estas tareas siguen en la aplicación de escritorio:

- Con Verifactu, emitir facturas definitivas y el envío a la AEAT; siempre, las rectificativas.
- Generar el documento (PDF) de los informes y su exportación automática.
- Configuración: pantallas *Configurar...*, series, módulos, tipos de firma (la API la lee).
- Estadísticas y plantillas de exportación.
- Cambiar los servicios de una operación ya creada.
- Algunos avisos que crea Veolab al grabar (al analista, fecha de compromiso, marcas en resultados).

## Ejemplos

**Crear una operación con sus servicios y un campo autodefinible:**

```http
POST /api/v2/operaciones
Authorization: Bearer 12|AbC...
Content-Type: application/json

{
  "serie": "26",
  "cliente_codigo": "C001",
  "descripcion": "Agua de red - grifo cocina",
  "fecha_recogida": "2026-10-02 09:30:00",
  "estado": 1,
  "servicios": [{ "codigo": "AGUA-CONTROL" }],
  "autodefinibles": { "Temperatura de llegada": "4,5" }
}
```
```json
{ "message": "Registro creado correctamente", "data": { "delegacion": "", "serie": "26", "codigo": 144 } }
```

**Grabar resultados de una técnica:**

```http
PUT /api/v2/resultados?operacion_delegacion=&operacion_serie=26&operacion_codigo=144&tecnica_delegacion=&tecnica_codigo=PH
Content-Type: application/json

{ "valores": { "A": 7.2 }, "usuario_codigo": "ANALISTA1" }
```

**Python:**

```python
import requests

API = "https://api.veolab.es/api"
token = requests.post(f"{API}/login", json={"name": "mi_laboratorio", "password": "********"}).json()["token"]
s = requests.Session()
s.headers.update({"Authorization": f"Bearer {token}", "X-Veolab-Sesion": "Portal de clientes"})

page = 1
while True:
    r = s.get(f"{API}/v2/informes", params={"estado_validacion": "V", "page": page, "limit": 100}).json()
    for informe in r["data"]:
        print(informe["serie"], informe["codigo"], informe["fecha_creacion"])
    if page >= r["meta"]["last_page"]:
        break
    page += 1
```

**JavaScript:**

```js
const API = "https://api.veolab.es/api/v2";
const res = await fetch(`${API}/clientes?search=${encodeURIComponent("aguas")}&is_deleted=F`, {
  headers: { Authorization: `Bearer ${token}` },
});
const { data, meta } = await res.json();
```

**Subir un documento y vincularlo a un cliente:**

```bash
curl -X POST https://api.veolab.es/api/v2/documentos \
  -H "Authorization: Bearer 12|AbC..." \
  -F "fichero=@certificado.pdf" -F "cliente_codigo=C001" -F "descripcion=Certificado 2026"
```

## Instalación en un servidor propio

Spuch ofrece la API como servicio en `https://api.veolab.es`. Para alojarla en un servidor propio:

**Requisitos:** licencia de Veolab Edición Empresarial; PHP 8.3, 8.4 u 8.5 con las extensiones `pdo_mysql`, `mbstring`, `zip` y `fileinfo`;
Composer 2; MySQL o MariaDB con las bases de datos de Veolab; Apache o Nginx con HTTPS. La API usa
Laravel 13 (parches de seguridad hasta marzo de 2028).

```bash
git clone https://github.com/dabizspuch/veolabapi.git api
cd api
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
php artisan migrate          # tablas propias de la API (usuarios y tokens) en la BD central
```

**Configuración (`.env`):**

| Variable | Uso |
|---|---|
| `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` | Servidor MySQL de los laboratorios. El usuario necesita acceso a la BD central y a las de los laboratorios. |
| `DB_DATABASE` | BD central de la API (por defecto `veolabapi`). |
| `SANCTUM_EXPIRATION` | Caducidad de los tokens en minutos (43200 = 30 días; vacío = sin caducidad). |
| `VEOLAB_SEPARADOR_DECIMAL` | `,` o `.`: el separador decimal de los equipos Veolab de los laboratorios del servidor. |
| `VEOLAB_ENC_*` | Patrones de la licencia y de las contraseñas de Veolab. Los facilita Spuch; sin ellos se aplican siempre las restricciones de Verifactu y no se pueden poner contraseñas de usuario en bases anteriores a la 3.0 (desde la 3.0 se guardan con hash PBKDF2 y no los necesitan). |

**Laboratorios:** cada laboratorio es un usuario de la API cuyo `name` es **el nombre exacto de su
base de datos de Veolab**:

```bash
php artisan tinker
>>> \App\Models\User::create(['name' => 'mi_laboratorio', 'email' => 'lab@ejemplo.com', 'password' => \Hash::make('una-contraseña-larga')]);
```

**Servidor web:** la raíz pública es la carpeta `public/`. Para la gestión documental, ajuste el
tamaño máximo de subida (`upload_max_filesize` y `post_max_size` de PHP, `client_max_body_size` de
Nginx y el límite del cortafuegos web si lo hay). Programe `php artisan schedule:run` cada minuto
en el cron para borrar a diario los tokens caducados. Compruebe la licencia de un laboratorio con
`php artisan veolab:licencia <bd>`.

**Actualizar:** `git pull`, `composer install --no-dev` y `php artisan route:clear`.

## Documentación

- **[Manual de referencia](https://www.spuch.com/downloads/API%20REST%20Veolab%20-%20Manual%20de%20referencia.pdf)**
  (PDF): todos los recursos, sus reglas y sus campos, con ejemplos.
- **[Presentación](https://www.spuch.com/downloads/API%20REST%20Veolab.pdf)** (PDF): qué es la API y cómo empezar.
- Otros recursos de Veolab: [spuch.com/resources.php](https://www.spuch.com/resources.php).
- **Diseño técnico y reglas de negocio**, recurso por recurso: [`docs/v2/CONVENCIONES.md`](docs/v2/CONVENCIONES.md).

## Historial de versiones

### 2.1.0 — octubre de 2026
- Paridad con el escritorio (24-dic, cambios del 23 y 24-dic de Veolab 3.1 y 3.2). Planificaciones y bajas de equipo o
  serie: las fechas anuladas salen de su recogida y la recogida vacía se elimina; en la baja no se tocan las ya anuladas.
  Evento de agenda de una planificación: dueño y avisos solo entre usuarios que no son de tipo cliente ni están de baja.
  Periodicidades: el día de fin cuenta entero y valen también los festivos de central. Rangos con espacios al final y
  `round(x)` tras otro `round`. Inventario: eliminar una serie creada por una entrega descuenta lo recibido del pedido,
  quita su línea de la entrega y recalcula el pedido; una serie con planificaciones no se elimina; el código automático
  ignora los de más de 9 caracteres. Nuevos 422 al eliminar: proveedor con historial, usuario con historial o dueño de
  eventos de planificación, empleado que consta en Calidad, compras o control documental, cargo en la distribución de un
  documento; y al borrar, dar de baja, pasar a cliente o cambiar de perfil al último usuario que gestiona usuarios.
  Operaciones: al borrarlas quedan libres sus etiquetas. Facturas: marcar enviada, cobrada o contabilizada una emitida
  archiva sus operaciones según `CONCARC` (esto y el bloqueo del dueño de eventos, solo en Veolab 3); archivar graba `OPEDARC` y desarchivar la quita. Probado el 26-12-2026 en copias 3.2, 3.1, 3.0, 2.4 y 2.3.
- Veolab 3.2 (28-dic): `orden` en `/opiniones` (`OEINORD`): posición en el listado dentro de su delegación; sin
  indicarlo, la nueva va al final. La opinión automática de un informe nuevo es la primera según ese orden y, en todas
  las versiones, solo de la delegación del informe o común.
- Veolab 3.2 (22-dic): `entorno_igeo` en `/operaciones` (`OPECIGO`: P producción, T pruebas) e `igeo_entorno`
  en `/configuracion/general` (`PARCIGE`, entorno activo). Una nueva exportación de un informe rechazado por iGEO
  (`OPECIGE = X`) vuelve a dejarlo pendiente de enviar.
- Revisión previa a Veolab 3.1 (20-dic): la caché de estructura (`VeolabEsquema`) lleva en la clave
  la versión de la base (`PARCVBD`), así que convertir una base o restaurar una copia anterior se
  nota en el acto. Firma dibujada de una recogida: con imagen nueva, `RCGTFIR` pasa a ser la hora de
  grabarla si no viene `firmada`, y la auditoría anota `LABRFI` como la ficha (antes `LABRCGFIRMA`).
  `POST /mensajes`: la respuesta del laboratorio a un cliente hereda la referencia del último
  mensaje del cliente (como `Mensajeria.frm`). `/recogidas/ruta` ya no da como sueltas del día 1 las
  fechas de plazo mensual sin día fijado, y `GET /planificaciones/fechas` incluye esas fechas si su
  mes toca el periodo (`PLN_SQLEntreFechas`). `plazo` en `/planificaciones` sin `PLOCPLZ` responde
  `422` en vez de descartarse. Toma en campo de la web: cloro libre, pH y conductividad sin fila de
  configuración cuentan como «Se toma en campo», como en «Campos».
- Contadores (`VeolabCodes`): cuando falta la fila del contador en `ACCCLT` y la tabla ya tiene
  registros para esa delegación y serie, el primer código es el siguiente al mayor grabado (con
  múltiplo, el primero del bloque siguiente), no 1, igual que el escritorio desde la 3.0.3. Si el
  contador existe, manda su valor. Sin tabla propia o con códigos de texto se empieza en 1 como antes.
- Contadores (`VeolabCodes`): si el código que toca ya existe en la tabla (introducido a mano o
  contador atrasado), `next()` avanza de uno en uno y, tras 25 ocupados seguidos, salta tras el
  mayor grabado conservando el resto del múltiplo; `reserve()` toma el bloque tras el mayor si
  alguno de sus códigos existe. Así quedan protegidas las altas que insertan el código sin
  comprobarlo (avisos, notificaciones, sesiones, mensajes, solicitudes, recogidas, agenda,
  evaluaciones, seguimiento, firmas, conexiones). Excepción: `LABFEP` (fechas de planificación) no
  se comprueba código a código, porque no tiene índice por el código.
- Veolab 3: el portal web (`WEB`, `WEB_RES`, `WEB_DOC`) ya no aparece en `/perfiles/permisos` y no se
  puede cambiar (`422`): todo perfil lo tiene siempre con acceso 3, y `POST` y `PUT /perfiles` y
  `PUT /perfiles/permisos` lo añaden si falta. Nueva funcionalidad `LAB_MUE` (Muestreo, grupo
  Laboratorio, ámbito web).
- `/funcionalidades`, `/modulos` y `/perfiles/permisos` devuelven las descripciones en el idioma
  pedido con `?idioma=` (1-4 o `es`, `en`, `ca`, `gl`) o la cabecera `Accept-Language`; por
  defecto, y para los textos que falten, en español.
- Sin Verifactu, `/facturas` crea facturas definitivas cuando no hay borradores y modifica o elimina
  las emitidas. `/facturas/emitir` emite un borrador, como Veolab y sin huella ni envío.
- Veolab 3: los movimientos de inventario anotados a mano (`/inventario/movimientos`) cambian las
  existencias de su serie al crearlos, modificarlos o borrarlos, como la ficha de movimiento; los de
  préstamos y entregas de proveedor, como los de operaciones, solo se cambian desde su origen (`422`).
- Compatible con bases de datos de Veolab 3 y anteriores: lo nuevo de Veolab 3 se omite o se
  rechaza con `422` en las bases que no lo tienen; `meta.version_bd` en los listados.
- Veolab 3: patrones y materiales de referencia (ISO 17025 6.5 y 6.4.9; script de los patrones).
  `tipo_metrologico` y `dias_validez_apertura` en `/productos`; datos del certificado,
  `tipo_metrologico` y `caducidad_efectiva` en `/inventario`; filtros `tipo_metrologico` y
  `patrones`. Rutas nuevas `/inventario/trazabilidad` y `/inventario/operaciones-afectadas` (`GET`
  y `POST`, que abre la incidencia de trabajo no conforme). Tarea pendiente nueva `MP` (renovar
  patrón o material de referencia, grupo `M`) y una línea más en el tema l de la revisión por la
  dirección. Sin el script, los campos no aparecen y escribirlos o filtrar por ellos responde `422`.
- Veolab 3: al eliminar una operación generada desde una planificación, su fecha vuelve a quedar
  pendiente si no le queda otra operación, como en el escritorio.
- `GET /planificaciones` devuelve los servicios de cada planificación
  (`servicios: [{delegacion, codigo, nombre}]`, en el orden de la rejilla). En un `PUT` se aceptan
  si no cambian.
- Veolab 3: campos de recolección y predeterminados o fórmulas de autodefinibles y campos en
  operaciones, planificaciones y lotes; envases, lugares y temperaturas; comercial en
  planificaciones; fecha de seguimiento de presupuestos; mensajería con conversaciones de
  clientes y lectura; contraseñas con hash; opciones nuevas de configuración; reglas de
  subclientes; notificaciones de seguimiento y de iGEO.
- Veolab 3: los cambios de estado de presupuestos y el envío de facturas registran sucesos en el
  seguimiento comercial del cliente, y al borrar un cliente se borran sus sucesos.
- Veolab 3: `/documentos` se vincula también a pedidos, entregas, incidencias, solicitudes,
  ensayos de aptitud, auditorías de calidad y revisiones por la dirección.
- Veolab 3: al enviar documentos a la papelera se guarda su carpeta de origen (`FATCDPA`,
  `FATNCPA`), para que el escritorio pueda restaurarlos.
- Veolab 3: control de documentos (ISO 17025 8.3, fase 1). Datos de control en `/documentos`
  (código, tipo, entidad emisora, estado, quien lo elabora, revisión periódica; calculados
  `es_controlado` y `pendiente_aprobar`), `/documentos/versiones` (edición, motivo, aprobador y
  fechas) y `/documentos/carpetas` (`controlada`, tipo y periodicidad por defecto). Rutas nuevas
  `/documentos/controlados`, `/documentos/aprobar`, `/documentos/revisar`, `/documentos/descartar`
  y `/documentos/lecturas`. Con control de versiones, una versión sin nombre se llama «Versión N».
  El control solo actúa con el módulo Calidad (`CAL`) activo, como en el escritorio. Al aprobar sin
  indicar aprobador se toma el empleado del usuario o, si no tiene, el de la edición anterior.
- Veolab 3: control de documentos, fase 2 (distribución, lectura y revisión; script que crea
  `DOCDIS` y `DOCCOP`). Destinatarios de documentos y carpetas (`/documentos/destinatarios`, con
  herencia de la carpeta y resolución en personas), lecturas pendientes y vencidas
  (`/documentos/lecturas/estado` y `/pendientes`; plazo `dias_lectura` de la carpeta, 15 por
  defecto), revisión antes de aprobar (`revision_antes_aprobar` en la carpeta, `revisor_*` en el
  documento, `/documentos/revisar-edicion` y `/devolver-edicion`; especial 2 de `DOC_CTL`),
  `requiere_lectura` al aprobar y copias controladas (`/documentos/copias`). La lista de controlados
  añade lecturas («leídas/destinatarios», pendientes y vencidas), el estado de la edición en curso y
  el filtro `pendiente=revisar|aprobar`; las tareas pendientes, `DE` revisar edición y `DC` retirar
  copias, y `DL` usa los destinatarios; «Recoger datos» de la revisión por la dirección rellena el
  tema c. Sin el script, esas rutas y campos responden `422` o no aparecen.
- Veolab 3: accesos directos a documentos (`DOCFAT.FAT2DEL`/`FAT2COD`). Campos
  `acceso_directo_delegacion`, `acceso_directo_codigo` y `es_acceso_directo` en `/documentos`; alta
  con `POST /documentos` sin fichero; la descarga de un acceso entrega el destino; ruta nueva
  `/documentos/accesos`. Los accesos no aparecen en `/documentos/controlados`.
- Veolab 3: servicios exclusivos de un cliente. Al indicar `servicios` en operaciones,
  planificaciones, presupuestos, contratos y facturas, un documento sin cliente toma el de esos
  servicios; con otro cliente, o con servicios de clientes distintos, se responde `422`. No se puede
  borrar un cliente con servicios exclusivos.
- Veolab 3: listas de normativas en servicios, operaciones e informes. La API sigue exponiendo la
  normativa principal, que es la primera de la lista; cambiarla la sube a ese puesto sin perder las
  demás. Cada línea nueva toma el valor y el rango de la primera normativa con datos, y guarda
  cuál se aplicó. Un informe nuevo reúne las listas de sus operaciones.
- Veolab 3: productos sin series ni lotes (`existencias_por_series` = `F`, y todos en el inventario
  básico, `inventario_basico` en la configuración). Llevan las existencias en una serie oculta con
  código `-`, que se crea sola y se ajusta con un movimiento al cambiar las existencias del producto;
  los consumos y usos de las operaciones la toman siempre. No admiten series nuevas, el código `-`
  está reservado y un producto sin historial se puede borrar con su serie oculta. Las series con
  consumos, usos o préstamos solo se pueden dar de baja. Al recalcular, una serie sin estado cuenta
  como activa y un producto sin ninguna serie conserva sus existencias.
- Veolab 3: las fechas `SELDCAL`, `SELDVER` y `SELDMAN` de la serie son la próxima calibración,
  verificación y mantenimiento. Al grabar operaciones o resultados, borrar operaciones y grabar
  planificaciones o marcar sus fechas, si el tipo es uno de los reservados (2, 3, 4) se ponen a la
  primera fecha pendiente de su planificación o a la de una operación generada sin finalizar
  (`VeolabStock::syncMetrologyDates`). Sin planificación del tipo, la fecha es la que se ponga.
- Veolab 3: informes sustitutos. `GET /informes` devuelve, de solo lectura, `sustituye_*`,
  `motivo_sustitucion` y `es_sustituido`. Un informe sustituido no se modifica, ni se firma ni se
  borra (`422`), y deja de bloquear sus operaciones y resultados. Al borrar un sustituto, el
  original deja de estar sustituido. La sustitución se hace en el escritorio.
- Veolab 3: rangos con cálculos (`U`, `LI`, `LS`, letras de columna, `result(...)` y funciones) y
  banda de guarda (`RANBGUA`, valor ± incertidumbre) al marcar resultados, como FichaResultados.
  Un extremo que no se puede calcular deja el rango sin aplicar. Tras grabar, se vuelven a evaluar
  los resultados cuyos rangos dependen de otras celdas, salvo los de marca indicada a mano.
- Veolab 3: al borrar una operación de una solicitud de cliente, su muestra vuelve a quedar
  pendiente; al borrar un proveedor se borran sus evaluaciones y su aviso de la próxima.
- Veolab 3: notificaciones Q, K (calidad), L, T, D (solicitudes) y H (evaluación de proveedores),
  con `incidencia_*`, `solicitud_*` y `proveedor_*`.
- Veolab 3 (ISO 17025): conformidad en recepción (`conformidad_recepcion`: C, N, D o vacía) en
  operaciones y planificaciones, copiada al generar la operación; validación de métodos en
  parámetros (`estado_metodo`, `fecha_validacion_metodo`, `fecha_revision_metodo`,
  `fecha_proxima_revision`); fechas de los compromisos de confidencialidad e imparcialidad en
  empleados (`fecha_compromiso_confidencialidad`, `fecha_compromiso_imparcialidad`).
- Veolab 3: autorizaciones del personal por técnica (`/empleados/autorizaciones`), con
  `es_vigente` y `situacion` en la lectura; se borran con el empleado o la técnica. Al asignar
  automáticamente el analista (titular de la técnica), si tiene una autorización registrada no
  vigente se pasa al siguiente sustituto que no la tenga. Al grabar resultados de técnicas
  acreditadas con un analista sin autorización vigente, aviso en `avisos` o `422` según
  `autorizaciones_analistas` (`CONCAUT`) en la configuración.
- Veolab 3: equipos vencidos o fuera de uso al grabar resultados (módulo de almacén). Si una técnica
  con valores o marcas en la petición tiene registrado el uso de un equipo fuera de uso, de baja o
  con la próxima calibración, verificación, mantenimiento o caducidad alcanzada en la fecha de
  inicio de la operación, no se graba (`422`) o se añade un aviso en `avisos`, según
  `equipos_vencidos` (`CONCVEN`: vacío bloquear, `A` avisar, `N` no comprobar) en la configuración.
- Veolab 3: acreditación del laboratorio subcontratado (`numero_acreditacion`,
  `organismo_acreditacion`, `fecha_caducidad_acreditacion`, `alcance_acreditacion`) y
  `requisitos_compra` en proveedores, con `fecha_ultima_evaluacion` y `fecha_proxima_evaluacion`
  de solo lectura. Evaluaciones de proveedores (`/proveedores/evaluaciones`): la última se lleva
  al proveedor (fechas, aceptado y tipo de evaluación) y rehace el aviso de la próxima
  (notificación H, con `notificar_evaluaciones_proveedores`). Un tipo de evaluación usado en
  evaluaciones no se borra.
- Veolab 3: módulo Calidad (`/incidencias` con su estado, acciones, enlaces e implicados, y
  `/tipos-incidencia`), con el flujo de estados, el camino corto o completo, la solo lectura de las
  cerradas, el borrado limitado (las quejas nunca), la auditoría y los avisos `Q` y `K` de Veolab.
  Solo con el módulo `CAL` activo para escribir. La licencia reconoce ahora los módulos `MEN`, `CAL`
  y `SOL` de Veolab 3.
- Veolab 3: compras. Pedidos a proveedor (`/pedidos`) con sus líneas, formatos de compra, estado
  según lo recibido y requisitos de compra propuestos desde el proveedor; entregas (`/entregas`)
  que, como la ficha de entrega, crean las series o lotes (o suman a la serie oculta de los
  productos sin series), los movimientos de compra y las existencias, llevan lo recibido a los
  pedidos y actualizan los precios del proveedor; verificación de lo recibido y puesta fuera de
  uso de una entrega no conforme. Solo con el módulo `ALM` activo para escribir. Avisos del
  proveedor (evaluación vencida o no aceptado) en `avisos`.
- Veolab 3: ensayos de aptitud (`/ensayos-aptitud` con sus muestras y resultados), con los pasos
  automáticos de estado por las fechas de envío e informe, la conclusión obligatoria para cerrar,
  la solo lectura de las cerradas, el cálculo de la puntuación y la evaluación propuesta (ISO
  13528, como Veolab), «traer resultados de las operaciones» y la incidencia de la ronda
  (`POST /ensayos-aptitud/incidencia` o `abrir_incidencia`). `/incidencias/enlaces` admite la
  tabla `CALEAP`.
- Veolab 3: plan de intercomparaciones de los ensayos de aptitud. Familias de ensayos
  (`/ensayos-aptitud/familias`) con su frecuencia mínima y sus parámetros; el cuadro del plan
  (`GET /ensayos-aptitud/plan`) con lo realizado y lo previsto por año, la situación de cada
  familia, los parámetros acreditados sin familia y el resumen; la tendencia de un parámetro
  (`GET /ensayos-aptitud/tendencia`) y `aviso_tendencia` en los resultados (2 cuestionables
  seguidos o 4 puntuaciones seguidas del mismo signo). Al grabar una ronda se rehace el aviso de
  la fecha límite de envío (notificación J con `ensayo_*`, con `notificar_ensayos_aptitud`) y al
  eliminarla se borra.
- Veolab 3: auditorías internas y externas (`/auditorias-calidad`, ISO/IEC 17025 8.8) con su equipo
  auditor y auditados (en la interna el auditor jefe; en la contratada y las externas, la entidad y
  el auditor externo), apartados de la norma, delegaciones y ensayos presenciados; los hallazgos
  (incidencias enlazadas) con los abiertos; las reglas de estado (realizada con fecha de inicio,
  informe emitido con su fecha, cerrada sin hallazgos abiertos) y los avisos de independencia y de
  auditoría interna sin auditor; la cobertura del programa (`GET /auditorias-calidad/cobertura`) con
  los apartados por años y los parámetros acreditados sin ensayo presenciado. Las incidencias tienen
  `apartado` (`INCCAPA`, en hallazgos de auditoría) y `/incidencias/enlaces` admite la tabla `CALAUI`.
- Veolab 3: revisión por la dirección (`/revisiones-direccion`, ISO/IEC 17025 8.9) con sus asistentes,
  delegaciones y los quince temas de entrada; las reglas de estado (celebrada, aprobada, anulada,
  reabrir) y de borrado, solo para el responsable de calidad si se indica el usuario; «Recoger datos»
  (`POST /revisiones-direccion/recoger-datos`), que resume el periodo en los temas d-o (decisiones
  de la revisión anterior, auditorías, acciones correctivas, volumen de trabajo, quejas, mejoras,
  recursos, riesgos, validez de los resultados, formación y plazos), y las decisiones
  (`GET /revisiones-direccion/decisiones`). `/incidencias/enlaces` admite la tabla `CALRDI`.
- Veolab 3: objetivos e indicadores de calidad (`/indicadores-calidad` y `/objetivos-calidad`, ISO/IEC
  17025 8.2.1 y 8.9.2 b): los 18 indicadores automáticos de Veolab y los manuales con sus valores
  (`/indicadores-calidad/valores`), el valor calculado en un periodo (`GET /indicadores-calidad/valor`),
  objetivos anuales con valor, cumplimiento y semáforo, cerrar, reabrir, duplicar al año siguiente,
  seguimiento por trimestres y «Abrir mejora». «Recoger datos» de la revisión por la dirección
  rellena el tema b con los objetivos del año. `/incidencias/enlaces` admite la tabla `CALOBJ`. Tareas
  pendientes `OB` (objetivos del año sin definir desde febrero) y `OA` (de años anteriores sin cerrar);
  `RA` toma como referencia la última revisión celebrada o aprobada y solo la suprime una en borrador.
- Al crear operaciones, la serie de un producto sin series se usa solo si no está fuera de uso
  ni vencida, como las demás. Veolab 3: de los equipos alternativos de una técnica
  (`TYQNGRU`) solo se registra el uso de uno: el predeterminado si tiene serie utilizable, si
  no el primero del grupo que la tenga.
- Veolab 3: varias cartas de control de cada tipo por parámetro. `/cartas-control` tiene
  `numero_carta` (1 = principal) y `nombre`, y cada resultado su `fecha` (del análisis) y
  `analista_*`; `/parametros/columnas` tiene `carta_exactitud` y `carta_precision` (vacío o 1 =
  principal). Al grabar resultados, cada columna de control va a la carta de su número (la primera
  con valor de cada número) y se copian a los puntos la fecha de inicio (o fin) del análisis y el
  analista. Las cartas que se abren al llenarse heredan número y nombre. Si una columna de control
  tiene valor y el parámetro no tiene carta de ese tipo y número, se graba igualmente y se
  devuelve un aviso en `avisos` (el valor no va a ninguna carta).
- Veolab 3: criterios de cada carta de control. `reglas` (`V` las de siempre, `N` Nordtest),
  `limites` de las cartas siguientes (`C` calculados, `F` fijos, `P` porcentaje del valor central
  con `porcentaje_limite`; la desviación pasa a ser promedio × porcentaje / 300). Las cartas que se
  abren al llenarse heredan criterios y número de resultados. Quitar el estado `E` pide `motivo`
  (se añade a las observaciones). Una carta nueva cierra las abiertas del mismo parámetro, tipo y
  número. Al corregir un resultado se recalculan las incidencias de los posteriores. Los límites
  calculados no usan operaciones anuladas ni valores que no son números. En microbiología, la
  exactitud usa ±3s (la fórmula de rangos queda para la precisión).
- Veolab 3: cartas de control, fase 3. `blancos` = `T` en una carta de exactitud la convierte en
  carta de blancos: solo cuentan los valores altos (límites superiores, subidas y puntos por encima
  del valor central) y el valor central calculado es la media de los blancos (no 100); las cartas
  que se abren al llenarse lo heredan. Cada resultado lleva `lote` (del material de control) y
  `comentario`, en lectura y escritura (si no se envían, se conservan los que tenía). Cambiar
  `promedio` o `desviacion` de una carta con resultados se anota en las observaciones con los
  valores anteriores.
- Veolab 3: tareas pendientes (`GET /tareas-pendientes` y `/tareas-pendientes/recuento`), las del
  usuario indicado calculadas con las mismas consultas y reglas que el escritorio; en `/usuarios`,
  `abrir_tareas_al_iniciar` (`ACCUSU.USUBTAP`).
- Veolab 3: tareas pendientes, fase 2. Basta el módulo `COM` (las de Calidad siguen exigiendo `CAL`);
  tipos nuevos `OC` (fecha de compromiso, grupo `O` operaciones) y `MC`, `MV` y `MM` (calibrar,
  verificar y mantener equipo, grupo `M` equipos).
- Veolab 3: tareas pendientes, cuatro tipos más (26): `ST` reponer stock (grupo `M`, que pasa a
  llamarse inventario), `PS` seguimiento de presupuesto (grupo nuevo `V` ventas), `GC` revisar gráfico
  de control y `FA` participar en intercomparación (grupo `Q`).
- En bases 2.4 se mantiene lo de Veolab 2.4.5: contratos solo con importe de facturación `C` u `O`
  (y sin marcar `facturar_operaciones` por defecto) y cartas de control con tendencia de 5/4 puntos,
  el estado de la última incidencia y todas las columnas de control.
- Se quita `id_igeo` de `/parametros` y `/servicios`: sus columnas (`TECCIGC`, `SERCIGC`) se
  eliminaron en Veolab 2.1, así que siempre salía `null` y escribirlo o filtrar por él daba error 500.
- Veolab 3: con `motivo_rechazo_firmas` (`CONBCRF`, nuevo en `/configuracion/laboratorio`), rechazar
  una firma sin `comentario` responde `422`. Notificaciones W (próxima revisión de un documento
  controlado) con `documento_*`.
- En bases 2.4 vuelve lo de Veolab 2.4.5, que se había cambiado para todas: redondeo con Double (el
  de 15 cifras, que da 1,01 al redondear 1,005, es de Veolab 3), el signo tras un paréntesis en las
  fórmulas, la normativa de cada línea nueva (solo la de su servicio), la normativa de un informe
  nuevo (la del primer servicio de la operación de menor código), la serie predeterminada de
  equipos y consumibles (orden de texto) y la fecha de planificación al borrar una operación (no
  vuelve a pendiente).
- Calidad, como el escritorio: al cerrar una incidencia, las acciones con la eficacia evaluada sin
  fecha de verificación o sin quien verifica toman la fecha de hoy y el verificador de la
  incidencia (8.7.1 d). Las listas de verificación de Veolab no admiten cambios de `descripcion` ni
  de `preguntas` (`422`), y una lista nueva nunca toma los códigos 1 y 2. Los enlaces a tablas de
  código numérico se guardan sin ceros a la izquierda. El hallazgo creado desde una pregunta lo
  detecta por defecto el empleado de `usuario_*` y, si no es empleado, el auditor jefe.
- Objetivos e indicadores, como el escritorio: reabrir un objetivo conserva el valor y el resultado
  del cierre anterior; cerrarlo sin `valor` toma el calculado redondeado a los decimales del
  indicador y, si no lo hay, responde `422`; un objetivo con mejoras se puede eliminar (se quitan
  sus enlaces). El fin por defecto de un valor manual suma los meses como `DateAdd` (31-ene + 1 mes
  − 1 día = 27-feb).
- Revisión por la dirección: el periodo de una nueva solo empieza tras la última si esta acabó antes
  de hoy (si no, el año natural anterior); el filtro `anio` usa la fecha de la reunión o, sin ella,
  el fin del periodo; los patrones solo cuentan los de productos activos en uso, y la línea solo
  sale si hay alguno; el tiempo medio de cierre de quejas lleva siempre un decimal.
- Control de documentos, como el escritorio:
  - aprobar, revisar sin cambios y grabar los datos de control rehacen el aviso W de la próxima
    revisión (y obsoleto lo quita);
  - las versiones de un documento controlado no se eliminan (`422`);
  - aprobar sin cuerpo propone la edición, el motivo y la fecha que ya tenía la versión principal;
  - los datos de control solo los cambia quien puede aprobar, y no en un documento no controlado;
    una periodicidad nueva recalcula la próxima revisión desde la última;
  - con `version` distinta de la principal, un usuario con el especial 2 de `DOC_EXP` recibe `403`;
  - las carpetas nuevas heredan el acceso de la superior (y sus perfiles);
  - «Todo el personal» incluye a los empleados comunes y no cuentan los cargos de baja;
  - las lecturas solo se registran de la edición aprobada vigente de un documento no obsoleto;
  - quien elabora puede devolver una edición si puede aprobar; revisar no lo puede tampoco el autor
    de la versión, una edición aprobada no se revisa y la fecha de revisión va sin hora;
  - con edición aprobada, el estado efectivo es vigente aunque `FATCEST` diga borrador.
- Patrones y ensayos de aptitud, como el escritorio: la trazabilidad no cuenta la propia serie y
  da una fila por operación y serie usada; un patrón que ya no existe no sale como válido; sin fecha
  del uso se evalúa con hoy. Una muestra nueva sin identificación toma la primera letra libre, y
  quitarla audita también los resultados (`CALEAR`). El periodo por defecto de las operaciones
  afectadas busca la última calibración conforme entre todas, y la incidencia de equipo no conforme
  con una sola operación propone su cliente.
- En bases 2.4 vuelve el borrado de inventario de Veolab 2.4.5: un producto con cualquier serie no
  se borra, no se miran consumos, materias primas ni operaciones, no se borran movimientos y el
  código de serie «-» no está reservado.
- Inventario y proveedores, como el escritorio:
  - recalcular existencias crea el aviso S de stock mínimo (módulo COM y `CONBSTM`) para los
    productos por debajo del mínimo, también en bases 2.4; en 2.4 el recálculo vuelve al de 2.4.5
    (las series sin estado no suman y un producto sin series queda a 0);
  - la serie oculta de un producto con unidades y sin cantidad se crea con una cantidad por unidad
    de 1, y en Veolab 3 una serie sin cantidad por unidad toma como unidades la cantidad;
  - en Veolab 3, eliminar un producto borra sus formatos de compra y sus avisos, y solo los
    movimientos de su serie oculta;
  - el texto de una evaluación de proveedor es obligatorio (`422`); modificar una evaluación o una
    autorización se audita como modificación (`M`), y la situación de una autorización avisa
    «Caduca en menos de 30 días».

- Veolab 3: fechas de planificación con estado (pendiente, generada, anulada con motivo y hora),
  recolector del día, observaciones y orden en la ruta, en `GET /planificaciones` y en
  `PUT /planificaciones/fechas` (`anular`, `empleado_recolector_*`, `observaciones`, `orden`,
  `fecha_real`); marcar generada o pendiente quita la anulación. `GET /planificaciones/fechas`
  lista las fechas de un periodo por recolector (el de la fecha o el de la planificación), estado o
  recogida. Al cambiar la periodicidad, las fechas pendientes que siguen en el calendario conservan
  su código (etiquetas y rutas descargadas siguen valiendo) y las anuladas se conservan como las
  generadas; cambiar el recolector de la planificación lo cambia en sus fechas sin generar.
- Veolab 3: recogidas (`/recogidas`, `LABRCG`) con sus muestras, estado deducido y totales; altas
  con fechas y operaciones, `/recogidas/muestras` para añadir o quitar (sin muestras se elimina),
  `/recogidas/ruta` (ruta del día de un recolector) y `/recogidas/orden`. Borrar planificaciones
  elimina las recogidas que se quedan vacías.
- Veolab 3: operaciones con `recogida_*` (muestras no programadas) y `uuid` (envío repetido = la
  misma operación). Generar desde una fecha copia el recolector de la fecha y liga la operación a su
  recogida.
- Veolab 3: etiquetas genéricas preimpresas y de envase (`LABETI`). `POST /etiquetas/emitir`
  (`delegacion`, `serie`, `cantidad` hasta 500) reserva los números del contador de la delegación y la
  serie y devuelve cada etiqueta con su código de barras (`*27+DEL+SER+NÚMERO*`) y el texto del QR
  (la dirección web de la configuración delante, si la hay). `GET /etiquetas/estado` (`?lectura=` con
  lo leído, con o sin la dirección, o la clave) da el estado: 0 no emitida, 1 libre, 2 ligada (con su
  operación) o 3 anulada. `PUT /etiquetas/ligar` liga una etiqueta libre a una operación (sin cambios
  si ya lo estaba a esa) y `PUT /etiquetas/anular` anula una libre. `GET /etiquetas` lista las ligadas
  y anuladas, que son las únicas con fila.
- Veolab 3: medidas in situ. `en_campo` en `/parametros` (`TECBCAM`) y, de solo lectura, en
  `/resultados` (`RESBCAM`, que la técnica copia al crearse en la operación). Al grabar resultados,
  las técnicas in situ no marcan las fechas de inicio y fin de la operación: si hay técnicas de
  laboratorio, solo ellas deciden si está empezada o completa. Una operación con solo técnicas in
  situ funciona como siempre.
- Veolab 3: `url_qr` en `/configuracion/laboratorio` (dirección web delante del código en los QR).
- Veolab 3: `/documentos` se vincula también a recogidas (`recogida_serie` + `recogida_codigo`).
- Veolab 3: `/motivos-anulacion` (`LABMOT`), los motivos que se eligen al anular una fecha.
- Veolab 3.1: tareas pendientes del muestreo de campo (grupo `O`). `MN` muestras no tomadas: fechas
  de planificación no realizadas en los últimos 30 días que nadie ha vuelto a programar (sin una
  fecha posterior generada en la planificación), para quien modifica el planificador (`LAB_PLA`);
  `tabla` `LABFEP`, `codigo` = planificación y `serie` = código de la fecha. `MR` muestras de campo
  sin recibir: operaciones tomadas con Veolab Web (`OPECUUI`) que siguen en estado 0 un día después
  de tomarlas (vencen ese día), para quien modifica la recepción (`LAB_REC`).
- Veolab 3.1: tareas manuales (`/tareas-manuales`, `ACCTMA`), el «por hacer» que un usuario anota a
  mano para sí o para otro. El usuario que actúa va en la query (`usuario_delegacion` +
  `usuario_codigo`, con el acceso de las tareas pendientes) y solo su creador y su asignado la ven,
  cambian, marcan realizada (`realizada: true`, con fecha y usuario) o pendiente y eliminan. Se crea
  en la delegación del usuario con el contador `ACCCLT`; sin asignado, para él mismo; asignable a
  usuarios activos que no son de tipo cliente y tienen acceso a las tareas pendientes (`COM_TAR` en
  su perfil), de su delegación o de la central (un `PUT` que no cambia el asignado no lo revalida). Registro relacionado
  opcional (`relacionado_tabla` de una lista de fichas y su clave). Pendientes, salen en las tareas
  pendientes de su asignado como tipo `TM`, grupo `T` («Tareas manuales»), con la fecha límite como
  vencimiento. En bases anteriores a la 3.1, `422`.
- Veolab Web, muestreo: la posición (llegada a la visita, tomas y puntos cercanos) solo con el
  módulo de geoposicionamiento (`GEO`) activo, como en Veolab; `GET /web/muestreo` lo dice en
  `geoposicion`. Las coordenadas de los puntos admiten la letra del hemisferio.
- Clientes: `aviso_registro` (hasta 255 caracteres), el «Aviso al registrar» de la ficha del cliente:
  nota interna del laboratorio que Veolab muestra al elegir el cliente en una operación. Solo en
  bases 3.2 o posteriores.
- Órdenes de trabajo: `laboratorio_externo_delegacion` y `laboratorio_externo_codigo`, el laboratorio
  subcontratado al que va la orden (un proveedor marcado como laboratorio subcontratado; si no lo es,
  `422`). Vacío en las órdenes internas. Veolab acota con él la exportación de la orden a los parámetros
  subcontratados a ese laboratorio. Solo en bases 3.2 o posteriores.

### 2.0.0 — octubre de 2026
- Reescritura completa con rutas `/api/v2`, claves con nombre, respuesta `{data, meta}`, filtros,
  orden y paginación.
- Más de 100 recursos con las reglas de negocio de Veolab, auditoría y Verifactu.
- Caducidad y renovación de tokens, límite de intentos de login.

### 1.0.0 — enero de 2025
- Primera versión (archivada en la etiqueta `v1.0.0`).

## Licencia

Código bajo [licencia MIT](LICENSE); consulte también los [términos de uso](TERMS_OF_USE.md).
Veolab es un producto de [Spuch](https://www.spuch.com).
