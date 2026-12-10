## 2.1.8 — en desarrollo (sin cerrar)

Versión de trabajo abierta tras publicar la 2.1.7. No se cierra hasta decirlo.

### Fase 1 — Actividades y grupos integral

**Historial de asistencia (revisión, prioridad alta).** La asistencia pasada se conserva y se consulta aunque la persona haya salido del grupo o esté de baja: la lista de cada sesión incluye a los miembros actuales más a las personas con marca en esa sesión, señaladas como «ya no pertenece al grupo». Sus marcas se pueden corregir.

**Asistencia por grupo (revisión, prioridad media-alta).** Cada registro de asistencia guarda su `grupo_id`. En una actividad con dos grupos, el guardado de un grupo no toca las marcas del otro ni las antiguas sin grupo. Las filas antiguas sin grupo se atribuyen al grupo si la persona pertenece o perteneció a él (socios) o si el voluntario es del grupo o de toda la actividad.

**Sincronización grupo ↔ actividad (revisión, prioridad alta).** Antes eran N peticiones (una por actividad) y una podía fallar dejando vínculos a medias. Ahora es una sola petición (`grupo_sync_actividades`) que el servidor ejecuta en una única transacción: si una actividad no puede asumir el grupo (ya tiene 2, o comparte coordinador), no se cambia ninguna.

**Plazas y lista de espera (revisión, prioridad media).** La ocupación se calcula con los socios en alta del grupo; al llenarse pasa a Completo y al quedar vacante vuelve a Activo. La lista de espera tiene posición automática por orden de llegada y promoción controlada (`lista_espera_promover`, solo Admin): comprueba plazas, inscribe y marca Admitido. Las entradas pueden vincularse a un socio.

**Indicadores de participación (revisión, prioridad media).** En la ficha del grupo: personas únicas participantes, participación media por sesión, porcentaje de asistencia, incorporaciones y bajas, actividades por estado y evolución por mes. Personas únicas ≠ asistencias acumuladas.

**Historial de pertenencia (revisión, arquitectura).** Nueva colección `pertenencias` (socio, grupo, fecha de alta, fecha de baja, estado, motivo de baja), sincronizada al crear/editar un socio, al borrar/restaurar/anonimizar y al promover desde la lista de espera. La pertenencia actual sigue viviendo en `socios.grupos`; `pertenencias` es su historial.

**Horas.** La ficha del grupo distingue horas programadas (sesiones del grupo × duración) de horas realizadas, y añade horas por persona (sesiones asistidas y horas, incluidas las personas que ya no pertenecen).

**Permisos (decisión 9).** Solo el Admin crea y edita grupos y actividades, y edita la lista de espera. Pasar lista sigue como hasta ahora: Admin, Editor, responsable de la actividad y coordinadores de sus grupos. El alta en lista de espera sigue abierta para apuntarse uno mismo.

### Cierre de la 2.1.8

- **Backfill de pertenencias.** Botón «Generar historial actual» en Actividad → Pertenencias (solo Admin, endpoint `pertenencias_backfill`): crea la pertenencia activa de cada socio en alta con grupo, con fecha de alta = fecha de alta del socio. No duplica las existentes y omite a los de baja. Ejecutarlo una vez al actualizar deja el historial completo desde el primer día.
- **Versión.** `GG_VERSION` y la caché del service worker suben a 2.1.8.
- **Corrección.** En una primera pasada se había restringido pasar lista a solo Admin; se retiró antes de publicar: pasar lista sigue como estaba (Admin, Editor, responsable y coordinadores).

### Corrección: doble clic en un registro abría el formulario varias veces

- **Problema.** En cualquier listado, varios clics rápidos en la misma fila lanzaban varias llamadas a `editRec` en paralelo (hace `await` antes de mostrar el modal) y se apilaban varios formularios iguales.
- **Solución.** Guard `editAbiertos`: mientras un registro (o un «Nuevo» de la misma sección) se está abriendo o está abierto, las siguientes llamadas se ignoran. Al cerrar el formulario, el guard se libera siempre (`finally`), así que el registro se puede volver a abrir con normalidad.

### Pendiente

- (Se irá rellenando con cada cambio.)

# GestGam — Cambios por versión

## 2.1.7 — .htaccess: Error 500 — 9 de diciembre de 2026

**El bug:** el `.htaccess` de la 2.1.6 daba Error 500 en este hosting. Dos intentos:
1. La primera 2.1.7 sustituyó el bloqueo de archivos por una `RewriteRule` con `[F]` (403), pero en este hosting también daba 500.
2. La versión final vuelve al `<FilesMatch>` de la 2.1.6, corregido: ahora lleva los dos métodos de denegar, cada uno con su `<IfModule>` — Apache 2.4 usa `Require all denied`, Apache 2.2 usa `Order allow,deny` + `Deny from all`. Antes solo llevaba el de 2.4. **Esta es la que funciona.**

**El arreglo (`htaccess.txt` + el `.htaccess` que genera `install.php`):** mismo bloqueo de archivos sensibles (`install.token`, `installed.lock`, `.sqlite`, `.key`, `.ggbak`, `.ggsnap`) con el doble método. Las cabeceras de seguridad (CSP, HSTS, etc.) no cambian.

**Si aun así da 500:** el hosting no permite directivas en `.htaccess`. Borra el `.htaccess` y pon las cabeceras en el panel del servidor. La app funciona igual sin él.

**Ajustes de formularios (misma 2.1.7, sin subir versión):** el campo de hora es un selector en 24 h: dos desplegables (hora 00–23 y minutos 00–59), sin teclear, sin «:» y sin AM/PM; el servidor sigue aceptando `1650`. El aviso de webroot del panel se puede cerrar con la ✕ (queda oculto hasta que la situación cambie). Los campos de los formularios llevan icono según el tipo (🕐 hora, 📅 fecha, ✉️ correo, 💶 importe…). Las secciones de la ficha (Documentos, gastos, tareas…) son acordeones desplegables.

**Voluntarios, duración y horas del grupo (misma 2.1.7, sin subir versión):** ser voluntario no exige ser socio. La ficha de voluntario tiene campo Apellidos, y al elegir un socio vinculado rellena sola nombre, apellidos, teléfono y email (solo los campos vacíos). Actividades y grupos tienen campo de duración en minutos (la actividad: 90 min = 1 h 30 min; si no se escribe, se calcula de su hora de inicio a su hora de fin). La ficha del grupo tiene un apartado «Horas del grupo» que hereda las horas de sus actividades: por cada actividad, días realizados (fechas con asistencia) × duración de la sesión, más el total global del grupo.

### Fichas, horas, lugar y calendario
- La **hora** (inicio y fin) **se escribe a mano** en 24 h: «16:30», «4:30», «4», «16.30» o «4:30 PM». Al salir del campo se normaliza a HH:MM. Adiós a los desplegables de hora/minutos.
- El **lugar del grupo** se elige de **Espacios** (ya no es texto libre). Junto al campo hay un botón **📍 Maps** que abre la ubicación del espacio en Google Maps. Si un grupo tenía el lugar escrito a mano y coincide con el nombre de un Espacio, al abrir la ficha se convierte solo a ese Espacio.
- Las **fichas** usan **pestañas** (Datos, Documentos, gastos, actividades…) en vez de acordeones: se entra directo a la pestaña que se quiere. Todas las fichas y formularios tienen una **✕ arriba a la derecha** para cerrar sin bajar al botón Cerrar.
- **Duración calculada:** la de la actividad es la diferencia entre su hora de inicio y su hora de fin; la **duración habitual del grupo** es la suma de las duraciones de sus actividades. Ambos campos son de solo lectura y se recalculan solos.
- **Color:** actividades y grupos tienen campo de color. El calendario muestra cada evento con el color de su actividad o grupo (si no tienen, el de su tipo).
- **Calendario:** vistas de **día, semana y mes**, con filtro **Todo / Actividades / Grupos**. Los grupos aparecen en cada día de la semana que tienen marcado, dentro de su fecha de inicio y fin. En la vista de semana, clic en un día para pasar a su vista de día.

## 2.1.6 — Hora en 24 h de verdad: campo de texto con normalización — 9 de diciembre de 2026

**El bug real (la 2.1.5 no lo resolvía):** en el móvil, el picker nativo de hora muestra 12 h sin PM. Al elegir las 4:50 de la tarde, el navegador guardaba **04:50 de la madrugada**. Como 04:50 es antes que 10:50, saltaba «la hora de fin debe ser posterior a la de inicio». La 2.1.5 solo mostraba el valor guardado al lado (`· 04:50`), pero no dejaba corregirlo.

**Formulario (`index.html`):** el campo de hora ya no es el picker nativo: es un campo de texto en 24 h (`HH:MM`, teclado numérico). Escribe `16:50` (o `4:50 PM`) y se guarda `16:50`. La normalización admite `16:50`, `4:50`, `4`, `16.50`, `4,50` y `4:50 PM` / `4:50 AM`, y avisa si el formato no se reconoce.

**Servidor (`api.php`):** `norm_hora()` también acepta AM/PM y separadores `.` o `,` y los convierte a 24 h (`4:50 PM` → `16:50`). Es defensa en profundidad: aunque llegue un valor en 12 h, ya no se malinterpreta como madrugada.


## 2.1.5 — Fechas y horas: validación estricta y formato 24 h — 9 de diciembre de 2026

**El bug:** al crear un grupo con hora de inicio 12:00 y hora de fin 13:00, el error que saltaba era el de fechas. Causa: el servidor comparaba fechas y horas como texto, sin comprobar que una fecha sea fecha ni que una hora sea hora. Una hora en un campo de fecha («13:00» en fecha fin) se comparaba como cadena («13:00» < «2026-12-09» porque '1' < '2') y daba el error confuso.

**Servidor (`api.php`):** nuevos `norm_fecha()` y `norm_hora()`. La fecha debe ser `AAAA-MM-DD` real (rechaza «13:00» en un campo de fecha con «Fecha fin no es una fecha válida»); la hora debe ser `HH:MM` en 24 h (rechaza valores fuera de rango o mal formados con mensaje claro) y se guarda normalizada (`3:00` → `03:00`, `15:00:00` → `15:00`). Se aplica en grupos, actividades, proyectos y fases, antes de comparar. En proyectos y fases, el mismo día de inicio y fin ya está permitido (antes exigía «posterior»; ahora «igual o posterior», como en grupos y actividades).

**Formulario (`index.html`):** el campo de hora muestra siempre el valor en 24 h al lado (`· 15:00`), aunque el picker nativo del móvil sea de 12 h. El formulario avisa en el momento si la hora o la fecha no tienen el formato correcto, antes de enviar. Traducciones al catalán de los mensajes nuevos.


## 2.1.4 — Auditoría 2.1.3: copias, integridad y versionado — 7 de diciembre de 2026

**Copias automáticas: una incompleta ya no pasa por buena (prioridad 1).** `dump_payload()` incluye ahora los nombres de los adjuntos omitidos en el JSON (`files_omitted_names`). `auto_backup()` (cron) guarda la copia con `-INCOMPLETO` en el nombre, deja un `.txt` con los adjuntos omitidos y escribe una alerta en STDERR (log del cron). La escritura es atómica (temporal + `rename()`). La copia manual y la restauración ya avisaban de omitidos en el frontend; ahora la automática también queda marcada y la pantalla «Copias y estado» la muestra en rojo.

**Integridad de archivos.** La descarga (`a_file`) comprueba el SHA-256 guardado y no sirve un archivo corrupto o manipulado (audita `file_corrupt`). Salud verifica el SHA-256 de todos los adjuntos, además de la existencia del archivo físico. `cleanup()` recupera los `.staging` que tienen registro en la base (crash entre el commit y el `rename`), en vez de borrarlos.

**Paquete perfectamente versionado.** Cabecera de `api.php` (decía 2.0), cabecera de `install.php`, `.htaccess` generado, título de instalación y comentarios CSP: todos en 2.1.4. Los comentarios CSP ya no llevan un prefijo de versión caduco: dicen «desde la 2.1.2» donde corresponde.

**Filtro clínico: heurístico, en castellano y catalán.** `is_clinical()` quita acentos antes de comparar y usa tallos que cubren ambas lenguas (depressió, ansietat, diabetis, fòbia…). Sigue siendo un aviso, no un bloqueo ni una garantía: no detecta todos los datos sensibles ni todos los campos. El chatbot ya dice «nunca escribas datos de salud» en acompañamientos.

**CSP: sin cambio de política.** Ya tiene `object-src 'none'`, `base-uri 'none'` y `frame-ancestors 'none'`. Se mantiene `unsafe-inline` porque `index.html` es estático y lo sirve Apache: no hay dónde inyectar un nonce por petición. La protección XSS está en construir el DOM con nodos de texto, sin `innerHTML`.

**Auditoría y escalabilidad (documentado, no reescrito).** La cadena SHA-256 + triggers detecta alteraciones ordinarias, no a un atacante con control de la base: exporta periódicamente el último hash a un destino externo de solo escritura. La paginación SQL real queda pendiente: no se reescribe el CRM en esta versión (`rec_all()` sigue cargando colecciones en memoria; válido para asociaciones pequeñas).


## 2.1.3 — Chatbot con base compartida, respuestas por rol y sugerencias por módulo — 7 de diciembre de 2026

**Un solo cerebro, dos puntos de acceso.** La base de conocimiento es la misma en el manual y en la app (`CHAT_COMO`, `CHAT_ROLES`, `CHAT_ROUTES`): un cambio en una respuesta se aplica en los dos chatbots. El chatbot del manual ignora el campo `rol` (sin sesión); el de la app lo usa para adaptarse.

**Respuestas adaptadas al rol.** Los «cómo» que solo puede hacer un perfil llevan su rol (`rol: ['Admin']` o `['Admin','Editor']`). Si preguntas por algo que tu perfil no puede hacer, el bot te dice quién lo hace, cuál es tu perfil y qué sí puedes hacer tú (por ejemplo, si un Voluntario pregunta cómo validar horas, le ofrece «¿Cómo registrar horas?»). Esto es solo ayuda: nunca sustituye la autorización de `api.php`, que sigue validando cada operación. El chatbot no accede a fichas ni a datos personales.

**Sugerencias por módulo.** Al abrir el chatbot, las sugerencias (chips) son primero las preguntas del módulo en el que estás (según `location.hash` y `CHAT_ROUTES`), y después las generales. Si estás en Actividades, te sugiere cómo crear una actividad; si estás en Horas, cómo registrar horas.


## 2.1.2 — Arreglo del «Cargando…» y CSP sin hashes — 7 de diciembre de 2026

**La app ya no se puede quedar en «Cargando…» sin mostrar el login.** El CSP del `.htaccess` usaba hashes del script y del estilo de `index.html`, así que cualquier cambio en `index.html` sin regenerar el `.htaccess` hacía que el navegador bloqueara el script sin ningún error visible. Desde la 2.1.2 el CSP ya no usa hashes (`script-src 'self' 'unsafe-inline'`, `style-src 'self' 'unsafe-inline'`): actualizar `index.html` no puede volver a dejar la app bloqueada. La protección XSS sigue estando en construir el DOM con nodos de texto, sin `innerHTML`.

**Vigilante de arranque.** Si la respuesta de `api.php` se queda colgada, a los 12 segundos aparece un botón «Ir al login». Si hay un error de arranque no capturado, se muestra el diagnóstico en vez de quedarse en blanco. Las peticiones a `api.php` tienen timeout (20 s, 120 s para subidas de archivos).

**El `h()` que tapaba al traductor.** Al pasar `h()` a traducir en la 2.1.1 (catalán), su primer parámetro se seguía llamando `t` y tapaba al traductor global `t()`: `t(v)` y `t(c)` llamaban a la etiqueta (`'div'(...)` → «t is not a function») y la app moría en `showLogin()`. Ahora el parámetro se llama `tag` y `t()` vuelve a ser el traductor.

**Chatbot solo una vez logado.** El botón «?» ya no aparece en la pantalla de entrar: se muestra al entrar (`buildShell()`) y se oculta al salir (`showLogin()`). En la pantalla de entrar, la ayuda está en el manual.

**Sin conexión, al login.** Si no se puede conectar con el servidor, `boot()` ya no muestra un error fatal: aparece la pantalla de entrar con el aviso, para volver a intentarlo.

También: el service worker pasa a la caché `gestgam-2.1.2` (purga la cáscara vieja al actualizar) y el instalador genera el CSP nuevo con `php install.php csp`.


## 2.1.1 — Traducción completa al catalán, chatbot en la app y recuperación de contraseña — 7 de diciembre de 2026

**Catalán completo.** Todos los textos de la app se traducen al pasar a catalán en Ajustes: menús, botones, formularios, avisos, errores del servidor y textos que se construyen concatenando. En la pantalla de entrar hay dos botones, Español y Català, para ver el login en el idioma que se prefiera antes de entrar; la aplicación recuerda la elección. Diccionario ampliado a más de 800 entradas ES→CA.

**Chatbot dentro de la app.** El mismo chatbot del manual está en todas las pantallas (también en la de entrar), con el botón «?» abajo a la derecha. Responde con los pasos y un enlace al apartado del manual, que se abre en otra pestaña, además del enlace «Abrir en la app» a la pantalla. Los apartados del manual se cargan de `manual.html` al preguntar; sin red, sigue respondiendo con las preguntas «cómo se hace». Nuevas preguntas: cómo recuperar la contraseña y cómo usar el chatbot en la app.

**Recuperación de contraseña.** En la pantalla de entrar, «¿Has olvidado tu contraseña?» envía un enlace para restablecerla (caduca en 72 horas, igual que la invitación). La página no dice si el correo existe o no, para no revelar qué cuentas hay. El correo sale en el idioma de la aplicación y la petición queda registrada en la auditoría. Límite de 5 peticiones por IP y hora.

También: corrección del borrado de filas con casillas (una fila marcada ya no se borraba al cambiar de orden), del chatbot del manual, del bloqueo de 2FA tras 5 intentos y de la invitación (el enlace ya no se invalida al entrar con otra sesión).


## 2.1.0 — App instalable (PWA) y auditoría — 7 de diciembre de 2026

La app se instala en móvil y ordenador: manifiesto incrustado, service worker servido por `api.php?action=sw` (sin archivos nuevos), iconos cuadrados `icon-192.png` e `icon-512.png`, botón Instalar app y aviso de sin conexión. La caché del service worker es solo estática: nunca guarda datos, documentos ni sesiones. Barra superior que envuelve en móvil (el buscador ya no desborda), menú que se cierra al tocar fuera y cabecera del lateral sin desborde. Pantallas adaptadas a app: zonas seguras del notch, alto real (`100dvh`), sin rebote al tirar para refrescar. El botón del menú es el logo de BojosXtu. Asistencia de voluntarios aislada por grupo. Subidas atómicas: ritmo y cuotas dentro de la transacción, sin archivos huérfanos ni registros sin archivo. Migración de datos bajo bloqueo, con verificación de integridad, esquema y recuentos antes de cambiar la ruta. Los datos siguen viajando siempre al servidor.

## 2.0.9 — Proyectos, economía y estadísticas

Paleta del usuario, gestión integral de proyectos (objetivos, resultados, progreso, fases), presupuestos, pantalla de Estadísticas con gráficos, chatbot ampliado y manual completo.

## 2.0.8 — Auditoría y disciplina de monolito

Logo externo (`logo.png`), sin pérdida de funciones al avanzar de versión.

## 2.0.7 — Documentos y subidas del coordinador

Archivos en fichas de grupos, actividades, usuarios, voluntarios, subvenciones y proyectos; el coordinador sube y descarga en sus grupos y actividades.

## 2.0.6 — Asistencia, privacidad y carpeta de datos

Validación de asistencia por grupo, proyección de privacidad y carpeta de datos configurable.

## 2.0.5 — Integridad

Restaurar desde instantánea en la papelera, coherencia de enlaces económicos y límites anti-DoS.

## 2.0.4 — Informes por categoría

Informes económico, usuarios, voluntarios, gastos, actividades, acompañamientos, subvenciones y documentos; se eliminan los informes por entidad.

## 2.0.3 — Lectura de Junta

La Junta ve en solo lectura socios, grupos, actividades, voluntarios, informes y lista de usuarios.

## 2.0.2 — Restilo

Tarjetas, logo, colores e iconos como los bocetos del manual.

## 2.0.1 — Auditoría

Primeras correcciones de seguridad y coherencia.
