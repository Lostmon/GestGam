# CHANGELOG — GestGam 2.0

## v2.0.8 — Auditoría externa: privacidad, subidas, almacenamiento, docs (6 de diciembre de 2026)

- Informe de socios: Junta ya no ve las estadísticas de altas/bajas ni la columna «Fecha de alta» (derivaban de campos ocultos para ese rol). Los agregados se calculan desde los datos proyectados.
- Subidas: el coordinador valida su destino ANTES de guardar el archivo (debe coordinar el grupo o la actividad); ritmo de 30 archivos/hora y 100/día por usuario; cuota de 100 MB por usuario y 500 MB en total (archivos en disco). La subida sigue limitada a PDF/PNG/JPG de 5 MB y los huérfanos se eliminan a las 24 h.
- Almacenamiento: Ajustes ofrece «Migrar datos fuera del webroot» (solo Admin, con reauth): copia toda la carpeta de datos, verifica la copia y apunta el ajuste; la carpeta antigua queda como copia de seguridad. La app sigue arrancando con datos dentro del webroot (avisa), pero ya hay un camino de migración en un clic.
- Docs: README y manual describen el rol Junta real (lectura + tareas, no solo tareas); la ayuda catalana dice «avisa», no «bloqueja».
- Versión: `GG_VERSION` 2.0.8; cabecera y fichas muestran «v2.0.8». CSP regenerado con los hashes de `index.html` y `manual.html` (el de estilo de `index.html` estaba obsoleto desde la 2.0.7); `php install.php csp` ya incluye los hashes del manual.
- MANIFIESTO regenerado con fecha 6 de diciembre.

- Monolito (organización): índice de secciones y banners `===== N. … =====` en `api.php`; permiso único `can()` para subir y descargar archivos; regla de asistencia en `regla_pasar_asistencia()`; uso de archivos en `uploads_uso()`; comentarios de garantías en `schema()`, `a_upload()`, `a_asistencia_save()` y `a_health()`.
- Admin: banner persistente si los datos están dentro del webroot (solo Admin, con botón a Ajustes); «Copias y estado» muestra el tamaño de la base de datos y el uso de archivos («N archivos · X MB de 500 MB»); Ajustes comprueba que la carpeta de datos tiene permisos de escritura antes de aceptarla (o su ancestro existente más cercano).

- Permisos: `can()` cubre `pasar_asistencia` (delega en `regla_pasar_asistencia()`), `ver_economia` (coordinador del grupo del movimiento o de la actividad relacionada) y `ver_documento` optimizado (primero la colección de la subida; quien lo subió puede descargarlo aunque aún no esté vinculado a un registro). `a_asistencia_get` usa la misma regla que `a_asistencia_save`; `can_see()` delega la economía en `can()`.
- Banner de webroot: pasa de `bad-box` a `warn-box` (discreto, no bloquea) y recomienda migrar la carpeta desde Ajustes.
- Anti-doble-envío: todos los botones que mutan, suben, descargan, autentican o ejecutan acciones usan `withBusy`. `modal()`, `act()` y el login ya deshabilitaban el botón con el mismo patrón y no se tocan. Lecturas idempotentes (paginación, ordenar, abrir formularios) quedan fuera.

## v2.0.7 — Archivos vinculados (6 de diciembre de 2026)

**Addenda 3: la subida estaba bloqueada en el servidor para el coordinador.**
- `a_upload` exigía Admin/Editor: aunque el coordinador viera el formulario, al elegir el archivo la subida daba 403 y no podía adjuntar nada. Ahora el coordinador también puede subir; el permiso real sigue estando en el alta del registro (solo sus grupos y sus actividades).
- Los formularios «Añadir documento» y «Añadir movimiento» ya no se ocultan por rol: los ve cualquier usuario con sesión y el servidor decide quién puede guardar (si no puede, avisa con 403). Así «no veo el formulario» deja de ser un modo de fallo.
- El coordinador también ve los documentos privados de las actividades de sus grupos (antes solo los de sus grupos).
- Cada ficha muestra «GestGam v2.0.7 · Tu rol: …» para comprobar de un vistazo qué versión y con qué rol se está viendo. En «Nuevo» aparece el aviso «Guarda primero: después podrás subir archivos y añadir gastos desde la ficha».

**Addenda 2: las secciones estaban enterradas.**
- En la ficha del grupo, «Documentos» era la última de 8 secciones y «Economía» la quinta; en la actividad, «Documentos» era la última. Al abrir la ficha se veía el formulario y las primeras secciones, y la subida quedaba abajo del todo. Ahora «Documentos» y «Ingresos y gastos» son las dos primeras secciones, justo después del formulario, en grupos y en actividades.
- Cada sección se carga blindada: si una falla, muestra su error y las demás siguen apareciendo; antes un fallo en una sección podía tragarse el resto de la ficha.

**Addenda: el coordinador también puede subir.**
- Los formularios de «Añadir documento» y «Añadir movimiento» solo se mostraban a Admin/Editor. Ahora también los ve el coordinador (Voluntario) en las fichas de sus grupos y de las actividades de sus grupos, y el servidor lo valida: solo se acepta si el documento o el movimiento está vinculado a un grupo que coordina o a una actividad de uno de sus grupos. Cualquier otro destino se rechaza (403).
- El coordinador también ve el listado de economía de sus grupos/actividades y puede descargar sus facturas; antes la economía era invisible para él.
- Descarga de archivos genérica: un archivo se puede descargar si algún registro que lo referencia es visible para el usuario (documento, factura o justificante), no solo los documentos.


## v2.0.7 — Archivos vinculados (6 de diciembre de 2026)

**Corrección importante: el «Añadir documento» de las fichas no funcionaba.**
- El formulario enviaba el campo `data` cuando el servidor lee `d`, y `id` cuando el campo es `entidad_id`. Resultado: al subir un archivo desde la ficha de un grupo, actividad, socio, voluntario, proyecto o subvención, el alta fallaba (o el documento quedaba sin vincular). Ahora el documento se crea vinculado a la ficha desde la que se sube.
- Etiqueta del grupo: los documentos heredados de las actividades mostraban «De la actividad «»» porque leía `nombre` en vez de `titulo`.

**Gastos con factura desde la ficha**
- El bloque de economía de cada ficha era solo lectura. Ahora permite añadir un movimiento (tipo, fecha, concepto, importe, categoría, estado) con su factura o ticket (PDF, PNG o JPG, máx. 5 MB), y descargar la factura de cada movimiento listado.
- Las subvenciones vinculadas también muestran el botón para descargar su justificante.

**Descargas**
- Antes solo podían descargar Admin/Editor y los documentos públicos. Ahora también puede descargar quien puede ver el documento: su propietario (documento de su ficha de socio, voluntario o usuario) y el coordinador del grupo al que está vinculado. El criterio es el mismo que el del listado.
- Los documentos de cada ficha tienen botón «Eliminar» (a papelera, restaurable).


## v2.0.6 — Integridad y permisos (6 de diciembre de 2026)

Revisión externa de la 2.0.5: cinco puntos, sin módulos nuevos.

**Asistencia**
- Un coordinador ya no puede operar sin `grupo_id` en una actividad con grupos: el servidor exige el grupo cuando el usuario no es Admin/Editor ni responsable general de la actividad. Se aplica igual en lectura (`asistencia_get`) y escritura (`asistencia_save`). La interfaz ya enviaba el grupo; ahora el servidor no depende de ello.

**Informes**
- Informe de socios: los agregados («Por periodicidad») se calculan desde los datos proyectados con `project()`. Si la cuota está oculta para el rol (Junta), tampoco aparece en las sumas ni en los desgloses; en su lugar se muestra «—».
- Criterio documentado (manual 17.1, ES/CA): un socio cuenta en cada grupo al que pertenece; si pertenece a dos grupos que comparten una actividad, su asistencia cuenta en ambos desgloses. El total general cuenta cada marca de «presente» una sola vez. Las marcas de voluntarios cuentan en el total general; en los desgloses por grupo solo cuentan si el voluntario está vinculado a un socio de ese grupo.

**Almacenamiento**
- `data_dir_valid()` rechaza cualquier carpeta dentro del `DOCUMENT_ROOT` real, no solo dentro de la carpeta de la aplicación. Una ruta como `/public_html/datos/` queda rechazada aunque esté fuera de la carpeta de la app. Las carpetas de datos ya existentes dentro del webroot siguen arrancando con aviso y protección, sin bloquear instalaciones en curso.

**Clínico**
- La ayuda del frontend ya no dice que el sistema «bloquea» palabras clínicas: describe lo que hace de verdad, aviso 422 con confirmación expresa y auditoría (`clinical_override`). El manual ya lo describía así; ahora la ayuda coincide.


## v2.0.5 — Integridad + revisión del frontend (6 de diciembre de 2026)

**Integridad relacional**
- **Papelera:** al eliminar, se guarda una instantánea de las relaciones
  que `refs_scrub()` limpia (vínculos, documentos, usuarios, registros
  en cascada). Restaurar vuelve a aplicar esas relaciones cuando sigue
  siendo seguro hacerlo, y la papelera informa de cuántas se
  recuperaron y cuántas no (por ejemplo, porque el registro destino
  cambió entretanto).
- **Asistencia:** el servidor comprueba que el `grupo_id` pertenece a
  la actividad y limita las marcas a los socios de ese grupo, también
  al leer. Un coordinador solo gestiona la asistencia de los grupos
  que coordina (o si es responsable de la actividad).
- **Conflictos:** la detección de solapes de actividades compara la
  intersección de los intervalos de fechas (inicio-fin), no solo la
  fecha de inicio.
- **Horas de sesión:** `sync_sesion_horas()` aplica el mismo máximo
  diario que el registro manual y compara también el
  `acompanamiento_id` al decidir si hay cambios.

**Informes**
- Los listados de los informes usan la misma proyección de campos
  que las fichas (`project()`): con rol Junta se ocultan los campos
  restringidos (p. ej. la cuota individual de cada socio) y solo se
  muestran estadísticas agregadas.
- El informe de actividades atribuye la asistencia a cada grupo a
  partir de sus propios socios (una persona en ambos grupos cuenta
  en ambos), en lugar de contar toda la asistencia en cada grupo.
- Los donativos no se atribuyen a ningún grupo: con filtro de grupo
  aparecen como «sin asignar» y no se suman al informe de ese grupo.

**Frontend (revisión externa)**
- **CSV:** `csvCell()` endurecida frente a inyección de fórmulas:
  ignora espacios y caracteres de control al inicio y protege
  también los prefijos `|` y `%`.
- **Dobles envíos:** nuevo `withBusy()` que desactiva el botón
  mientras dura la operación. Aplicado a los botones de diálogo
  (`modal()`), botones de fila, generar cuotas, guardar asistencia,
  emitir entradas, crear/restaurar copias, anonimizar socios y
  restaurar registros. El login ya lo hacía.
- **Exposición:** la comprobación de Copias y estado también revisa
  `config.php`, `diag.php`, `.env`, `.git/config` y `data/`.
- **Accesibilidad:** los días del calendario son botones ARIA
  (`role="button"`, `tabindex`, `aria-label`, `aria-pressed`) y se
  activan con Enter/Espacio. Los buscadores desplegables
  (`comboBox` y el selector de usuario/voluntario) navegan con
  flechas arriba/abajo, seleccionan con Enter, cierran con Escape
  y exponen roles `combobox`/`listbox`/`option` con
  `aria-activedescendant`.

**Otros**
- **Carpeta de datos:** `Ajustes` rechaza configurar una carpeta de
  datos dentro de la web (la instalación nueva ya la creaba fuera).
  El arranque mantiene la protección `.htaccess` para no bloquear
  instalaciones existentes.
- **Datos de salud:** la documentación ya no dice que el servidor
  «bloquea» las palabras clínicas: avisa con un 422
  (`clinical_warning`) y solo guarda con confirmación expresa,
  registrada en la auditoría (README, LEEME y manual ES/CA).
- **CSP:** `htaccess.txt` regenerado con el nuevo hash del `<script>`.

**Seguridad (anti-DoS)**
- Límite global: 600 peticiones por IP cada 5 minutos en cualquier endpoint, además de los límites propios de login, 2FA, token, reauth, portal público y validación de entradas.
- Cuerpo JSON limitado a 1 MB (413 si se supera), registros a 65 KB, archivos a 5 MB (solo PDF/PNG/JPG, fuera del web root) y copias de restauración a 64 MB.

## v2.0.4 — Informes por categoría (6 de diciembre de 2026)

- **Nuevo: Economía → Informes por categoría.** Ocho informes con
  resumen, desgloses y listado, y descarga en CSV: **Económico**
  (ingresos, gastos, balance, cuotas, donativos y subvenciones, por
  mes, categoría, proyecto y grupo), **Usuarios (socios)** (en alta,
  altas/bajas, por grupo y periodicidad, listado), **Voluntarios**
  (horas validadas/pendientes por persona, tipo y mes, acompañamientos,
  listado), **Gastos** (total, medio, mayor, por categoría, mes,
  proyecto, grupo y subvención, listado), **Actividades** (realizadas,
  canceladas, planificadas, asistencia, por tipo, grupo y mes, listado),
  **Acompañamientos** (por estado, sesiones por mes, listados),
  **Subvenciones** (solicitadas, concedidas, justificadas y pendiente
  de justificar, por estado, listado) y **Documentos** (por categoría
  y entidad, listado).
- **Filtros:** año, rango de fechas (Desde/Hasta) y grupo. El filtro
  de grupo muestra solo los datos de ese grupo.
- **Permisos:** cada registro pasa por el alcance del usuario (lo que
  no puede leer no aparece). Junta puede pedir los informes de las
  categorías que puede leer; las de economía le saldrán vacías porque
  no tiene acceso a esa colección.
- **Manual:** sección 17.1 «Informes por categoría» añadida en español y en catalán.
- **CSP:** `htaccess.txt` regenerado con el nuevo hash del `<script>`.

## v2.0.3 — Junta ve Informes, Usuarios, Voluntarios, Actividades y Grupos (6 de diciembre de 2026)

- **Causa:** el rol Junta tenía alcance de lectura vacío (`''`) en Socios,
  Grupos, Actividades y Voluntarios, y el Informe y Usuarios exigían ser
  Admin/Editor. Como el menú oculta lo que no se puede leer, a una cuenta
  Junta le faltaban justo esos cinco apartados.
- **Cambios (solo lectura para Junta):** lectura `auth` en Socios, Grupos,
  Actividades y Voluntarios (sin crear, editar ni borrar: `c`/`u`/`d` sin
  cambios; en Socios Junta sigue viendo la vista recortada, sin notas);
  Informe y memoria abierto a Junta (datos agregados); lista de Usuarios
  visible para Junta en solo lectura y recortada (sin 2FA, sin último
  acceso, sin socio vinculado, sin botones de gestión).
- **Sin cambios para el resto:** crear/editar usuarios, invitaciones y
  cerrar sesiones siguen siendo solo Admin; Auditoría, Privacidad, Copias
  y Ajustes siguen siendo solo Admin.
- **CSP:** al cambiar el `<script>` de `index.html`, `htaccess.txt` se
  regenera con el nuevo hash del script (el del estilo no cambió). Hay que
  desplegar el nuevo `.htaccess` en el servidor; si no, el navegador
  bloquea el script y la app queda en blanco.

## v2.0.2 — Diseño como los mockups del manual (5 de diciembre de 2026)

- **Restyle solo CSS** (sin tocar el JS): fondo frío `#eef2f1`, verde azulado
  `#17a2a8` en botones principales y opción activa del menú (sólido, no
  degradado), titulares en sans negrita (sin Georgia serif), tarjetas KPI
  limpias sin borde superior, píldoras de estado con más aire, campos y
  diálogos más redondeados, celdas de tabla con más aire, sombras más suaves.
- Tema oscuro alineado con la misma paleta. `htaccess.txt` regenerado con el
  nuevo hash del `<style>` (el hash del `<script>` no cambia: el JS está intacto).

## v2.0.1 — Auditoría de integridad y relaciones (5 de diciembre de 2026)

- **Anonimización RGPD completa**: al anonimizar a un socio también se anonimiza
  su cuenta de usuario (bloqueo + nombre/email/contraseña/2FA/tokens) y su
  ficha de voluntario si es la misma persona, y se borra su email de mensajes,
  avisos, tareas, entradas, horas y acompañamientos donde conste como
  voluntario/a. No se puede anonimizar la propia ficha (lo haría otro admin).
- **Índices nuevos**: `records(col,deleted_at,id DESC)` (sustituye al anterior)
  y `audit(action,id DESC)`. Las bases ya instaladas los crean solas en la
  siguiente petición (migración ligera en `db()`, `user_version` 3).
- **Auditoría verificada**: cobertura de `refs_scrub` completa para las 30
  colecciones; `next_id` seguro dentro de `tx()` en todos sus llamadores;
  frontend sin `innerHTML` (nodos de texto), CSRF en todos los POST con sesión.

## v2.0.0 — diciembre de 2026

Versión definitiva, revisión externa cerrada. Instalación limpia, SIN migración desde 1.x.

- Esquema dirigido por servidor, RBAC de campo y fila, 2FA TOTP, auditoría encadenada, backups AES-GCM.
- Rol `Junta` = rol de tareas (ve sus tareas asignadas; solo el Admin le asigna tareas).
- Sin `verificar.php` ni `test_fases.php` en el paquete: la verificación es `php -l` + CI + pruebas funcionales.
- Nuevos: `SECURITY.md`, `.gitignore`, CI en `.github/workflows/ci.yml`.
- Eliminados `migrate_1x.php`, `verificar.php` y `test_fases.php` (la decisión es instalación limpia, sin migración).
- Logo de BojosXtu actualizado (fondo transparente) en `index.html` e `install.php`.
- Seguridad (revisión externa 2): exportación RGPD con proyección propia (sin email del voluntario, objetivo ni resúmenes); datos nunca dentro del web root, ni para instalaciones antiguas; reautenticación ante cualquier cambio sensible de usuarios (roles, estado, vinculación, creación); restauración con escritura y tamaño verificados.
- Adopción: `PARA_ASOCIACIONES.md` (costes reales, requisitos previos, primera semana, gobernanza en positivo, salida) y `plantilla_socios.xlsx` para importar socios.
- **Chatbot de ayuda en el manual**: el `manual.html` tiene un botón ? abajo a la derecha. Pregúntale cómo se hace algo y te da los pasos: busca en el propio manual (por secciones, en tu idioma) y en una base de pasos. Todo en local: no envía nada a ningún servicio externo. Se quitó de la app para no cargar la interfaz.
- **Documentos en las fichas**: cada ficha (grupo, actividad, subvención, socio, voluntario/a, proyecto y usuario) muestra sus documentos con botón Descargar y formulario «Añadir documento» (título, categoría, archivo). Nuevas categorías: Cartel, Para firmar, Para entregar. Los documentos de las actividades vinculadas a un grupo aparecen también en la ficha del grupo, indicando de qué actividad son. Nueva entidad «Usuario» para vincular documentos a un usuario.
- **Carpeta de datos en Ajustes**: nuevo campo «Carpeta de datos» junto al dominio de la aplicación. Si la carpeta configurada existe y contiene `gestgam.sqlite`, se usa esa; si no, se sigue con la de por defecto. Para mover los datos: mueve la carpeta con el gestor de archivos y luego pon la ruta en Ajustes.
- Sin `config.php`: la ruta de datos vuelve a ser como antes (variable `GESTGAM_DATA_DIR` o `../gestgam_data`). Si los datos quedan dentro del web root, la app avisa en «Copias y estado», crea un `.htaccess` de protección en la carpeta y arranca igualmente (antes se negaba con 503).
- Diseño 2.2: rediseño solo con CSS (paleta cálida, jerarquía, botones píldora, KPI con acento de color, cabecera de tabla fija). El JavaScript no cambió.

### Hashes SHA-256 (12 primeros caracteres) de esta entrega
- `api.php`: `7ba2b3df5d94`
- `index.html`: `4d4ef804b31d`
- `install.php`: `b536d03dadc8`
- `manual.html`: `508bd28b67ea`
- `manual_ca.html`: `5e8c6ef656dc`
- `README.md`: `1825b62cbb0e`
- `INSTALACION.md`: `b6db5b7e16df`
- `LEEME_2.0.txt`: `2dae87c5af55`
- `MANIFIESTO.md`: `065c3658d964`
- `ANALISIS_Y_ADOPCION.md`: `4fe5618f215d`
- `DISCLAIMER.md`: `17951e452c0b`
- `SECURITY.md`: `626593cd6539`
- `PARA_ASOCIACIONES.md`: `e9e01003d80b`
- `plantilla_socios.xlsx`: `fba41db3d228`
- `logo.png`: `db0b414581c3`
- `logo-bojosxtu.png`: `f4117105518f`
- `htaccess.txt`: `214d21700a13`
