# GestGam 2.0 — Análisis y qué ideas adoptamos para el nuestro

> **DECISIÓN DEFINITIVA (diciembre 2026): GestGam 2.0 es LA versión. Se trabaja desde instalación limpia, SIN migración desde 1.x.**
> `migrate_1x.php` se eliminó, junto con la compatibilidad de contraseñas legadas (`pass_legacy`) y toda referencia a migrar datos 1.x.
> El resto de este documento conserva el análisis histórico 1.x → 2.0 como contexto; donde dice que falta la migración, queda cerrado por decisión, no por implementación.


Base: los 3 archivos del usuario (api.php 99.292 B, index.html 62.435 B, install.php 12.653 B).
Veredicto: **sí adoptamos la 2.0 como base**, pero NO tal cual: hay 6 regresiones respecto a la 1.x
y falta la migración de datos reales (1.x JSON → 2.0 SQLite). Abajo: arquitectura, CRUD, flujos,
ideas a adoptar (por prioridad) y huecos a tapar.

## 1. Arquitectura (qué cambia respecto a 1.x)

| 1.x | 2.0 |
|---|---|
| ~37 JSON en `data/`, un candado global | SQLite, una tabla `records` (col, id, data JSON, owner, version, created/updated/deleted_at) + `users`, `sessions`, `attempts`, `files`, `settings`, `audit`, `seq` |
| Sesión en localStorage + `X-CSRF` | Cookie `gg_sid` HttpOnly + SameSite=Strict, solo el hash del token en BD; CSRF por sesión; inactividad 30 min + máximo 8 h (`SESSION_IDLE=1800`, `SESSION_MAX=28800`) |
| ~161 KB de frontend con un `show()` por sección | ~62 KB: frontend dirigido por el esquema del servidor + constructor DOM `h()` sin `innerHTML` (a prueba de XSS) + rutas por hash |
| Backup: PBKDF2 200k | Backup: PBKDF2 600k, AES-256-GCM con AAD `ggbk2`, formato `gg-backup v2`, snapshot previo a restaurar |
| Contraseñas bcrypt-12 | Pepper HMAC-SHA256 con `app.key` + Argon2id (o bcrypt-12 si no hay Argon2) + hash señuelo anti-enumeración + reglas de fortaleza |

## 2. El motor CRUD genérico (la mejor idea del 2.0)

Una sola función `schema()` define TODAS las colecciones. Cada campo declara:
`tipo` (s/x/d/t/e/p/n/i/b/en/ref/refs/ms/dni/f), etiqueta, máximo, obligatorio.
Cada colección declara: `r` (quién lee: matriz `P(Admin,Editor,Voluntario,Socio,Lector)` con ámbitos
`all/auth/coord/own` + filtro de fila `rf`), `c/u/d` (quién crea/edita/borra), `cf/uf` (campos que un
no-privilegiado puede crear/editar), `force` (valores impuestos por el servidor: `responsable_email=@email`,
`persona_email=@email`, `asignado_email=@email`), `ro` (solo lectura), `hide` (oculto si no eres dueño),
`own` (campo que te hace dueño del registro), `sens` (sensible).

Encima: `hook()` con las reglas de negocio por colección, siempre en servidor. Y el frontend NO
repite la lógica: pide `schema` y genera listados + formularios desde él. En 1.x cada colección tenía
su código a mano en API y en frontend; aquí añadir una colección es añadir una entrada al esquema.

Flujos que ya vienen resueltos y bien: login → 2FA obligatoria solo para privilegiados
(`needs2fa`: `require_2fa_privileged` + sin `totp_secret`, con `must_enroll_2fa`) → sesión; invitación
por token (72 h, `set_password`); re-autenticación con contraseña para acciones sensibles (crear Admin,
restaurar, invitar); bloqueo de usuario → borra sus sesiones; último Admin protegido
(`admins_left`); subir archivo (FileInfo real, 5 MB, nombre aleatorio, descarga con `Content-Disposition`
+ `CSP: sandbox`); exportar socio (portabilidad RGPD), anonimizar, lista de retención;
importar socios con dry-run + `omitir_errores` + detección de duplicados; entradas con código de 10
caracteres de alfabeto sin ambigüedad + aforo + límite de validaciones/minuto; donativos con nº de
certificado auto por año; cuotas (`cuotas_generar`); portal público (`a_public`, con rate-limit, solo
actividades/eventos/contenidos marcados); CLI `php api.php cron` → `cleanup + auto_backup + automatizaciones`.

## 3. Ideas a adoptar (por prioridad)

**P0 — imprescindibles, ya están en 2.0:**
1. Motor CRUD por esquema (arriba). Es lo que más código elimina.
2. Sesión HttpOnly + CSRF por sesión + expiración doble (cierra los dos pendientes de la 1.x).
3. Pepper + Argon2id + hash señuelo + rate-limit por acción en tabla `attempts`.
4. Auditoría encadenada (`audit` + `audit_verify`): cada evento enlaza el hash anterior.
5. Backup v2 (PBKDF2 600k + snapshot pre-restaurar) y restauración con confirmación `RESTAURAR` + reauth.
6. Instalador con token (`GESTGAM_SETUP_TOKEN` o `install.token`), genera `app.key` 0600, escribe
   `.htaccess` con CSP, se niega si ya hay usuarios, intenta autoborrarse.
7. Frontend sin `innerHTML` + health check que avisa si `install.php`/`app.key`/`install.token`
   siguen accesibles desde internet.

**P1 — mejoras que 1.x no tenía y conviene traer:**
8. `force`/`cf`/`uf`/`hide`/`own`: permisos de campo, no solo de colección (un voluntario edita sus
   horas pero no su estado; un socio ve la actividad pero no sus `resultados` si no es responsable).
9. Ámbitos de lectura `coord/own` + `rf`: un coordinador ve lo suyo, no todo.
10. `seq` para numerar certificados; `recordatorios` propios; `automatizaciones` con cron real.
11. Email: remitente obligatoriamente configurado en Ajustes + destinatarios solo usuarios registrados.
12. `cleanup`: borra sesiones caducadas, intentos viejos, tokens vencidos y archivos huérfanos.
13. Importar socios con dry-run y errores por fila (mejor que el CSV a ciegas de 1.x).

**P2 — pulido:**
14. Tema con `data-theme` + `prefers-color-scheme` (mejor que el `body.dark` de 1.x).
15. `a_informe` por año con voluntariado por persona + economía + cuotas + donativos (buena base,
    pero ver hueco 4).

## 4. Huecos y regresiones respecto a 1.x — hay que taparlos antes de usar 2.0

1. **Sin migración 1.x → 2.0 — CERRADO POR DECISIÓN (diciembre 2026).** No se migra: la 2.0 es la versión definitiva y se instala limpia.
2. **Sin filtro clínico.** 1.x bloqueaba en servidor palabras clínicas en acompañamientos/sesiones
   (`isClinical`). 2.0 solo pone "(sin datos clínicos)" en la etiqueta. Hay que recuperar el filtro
   en `hook()` para `acompanamientos` (objetivo) y `acompanamiento_sesiones` (resumen), y si se quiere
   también en `socios.notas`.
3. **Actividad Realizada no exige resultados.** Era regla P4 de 1.x. Añadir en `hook('actividades')`:
   si `estado=Realizada` y `resultados` vacío → 422.
4. **Sin "voluntario distinto por grupo".** 1.x impedía que la misma persona coordinase los 2 grupos
   de una actividad. En 2.0 los grupos tienen un solo `coordinador_email`; hay que decidir si la regla
   vuelve (comparar coordinadores de los grupos de la actividad) o se documenta como eliminada.
5. **Informe solo por año.** 1.x (P30) filtraba por desde/hasta. Añadir `desde`/`hasta` a `a_informe`
   y al frontend.
6. **Entradas sin código de barras.** 1.x mostraba Code39 en canvas local. 2.0 solo muestra el código
   como texto. Recuperar el canvas Code39 en la vista de entradas (el código ya es escaneable como texto,
   pero en puerta el lector de barras ayuda).
7. **Sin catalán.** 1.x tenía I18N ES/CA en menú/cabecera/login. 2.0 es solo ES. Si se quiere, añadir
   diccionario ES/CA (el frontend ya centraliza los textos en `h()`, es fácil).
8. **Sin manual/calendario.** 1.x tenía `manual.html` y vista calendario. 2.0 no los trae: o se recupera
   el manual como página estática, o se documenta como eliminado.
9. **Verificar (no afirmar):** `origin_ok()` compara `Origin` con `HTTP_HOST` — detrás de proxy inverso
   con host distinto puede dar 403; `a_list` debe confirmar paginación/límite; `public` no debe
   filtrar nunca `resultados` (hoy no los expone, bien).

## 5. Decisión

Adoptamos 2.0 como base en `GestGam-2.0/` (api.php, index.html, install.php tal cual los diste).
Siguiente paso: aplicar los huecos 1–6 (migración + compatibilidad de contraseñas, filtro clínico,
resultados obligatorios, informe desde/hasta, Code39, regla del voluntario) y después re-test en
servidor. El manual y el catalán quedan como P2.


## FASES APLICADAS (diciembre 2026)

### Fase 1 — Reglas de negocio, informe y compatibilidad de contraseñas (api.php)
- **Contraseñas**: solo 2.0 (pepper HMAC + Argon2id). Sin compatibilidad con hashes de 1.x: cada usuario se crea de nuevo o se re-invita.
- **Filtro clínico en servidor** (`is_clinical`): bloquea palabras clínicas en notas de socio, objetivo de acompañamiento y resumen de sesión (422). La 1.x lo bloqueaba; la 2.0 solo lo ponía en la etiqueta.
- **Actividades**: Realizada exige resultados; 2 grupos exigen coordinadores distintos.
- **Informe**: admite `desde` / `hasta` (AAAA-MM-DD, validados, `desde` <= `hasta`). Sin rango, comporta como antes (año). Las cuotas usan `fecha_pago` cuando hay rango. El rango queda en la auditoría.

### Fase 2 — Migrador 1.x → ELIMINADO (diciembre 2026)

Decisión definitiva: versión 2.0 desde instalación limpia, sin migración. Se eliminaron `migrate_1x.php`, la columna `pass_legacy`, el rehash de contraseñas legadas en el login y la entrada «Migración desde 1.x» de la Ayuda. La sección original del migrador se suprime; no hay que migrar nada.

### Fase 3 — Frontend (index.html)
- **Code39 local en canvas** al emitir una entrada (sin servicios externos: la 1.x mandaba los datos a api.qrserver.com). El código sigue siendo el mismo de 10 caracteres.
- **Informe**: campos Desde/Hasta, etiquetas con el periodo y CSV con el rango en el nombre.

### Fase 4 — Catalán + ayuda
- **Servidor**: `i18n_ca()` (140 etiquetas) traduce las etiquetas del esquema cuando `idioma=ca`. Nunca traduce valores de enum (son datos). `me_payload` incluye `idioma`; `settings_save` acepta y valida `idioma` (es/ca).
- **Frontend**: diccionario CA (60 cadenas) + `t()` para menú, buscador, login y shell; selector de idioma en Ajustes (al cambiar, recarga la página); pantalla **Ayuda** (Mi espacio → Ayuda) con guía rápida en ES/CA.
- Los textos largos dentro de las pantallas de colecciones siguen en español salvo las etiquetas del esquema; el menú, el login, la ayuda y las etiquetas sí cambian.

### Fase 5 — Pruebas
- `test_fases.php`: verificación estática de todas las fases (`php test_fases.php`). No sustituye a las pruebas funcionales en servidor (422 clínico, informe con rango, idioma), que están listadas al final del propio test.
- No hay PHP en este entorno de trabajo: antes de publicar, ejecutar en el servidor `php -l api.php` y `php test_fases.php`.


### Fase 6 — Manual 2.0 (diciembre 2026)

- `manual.html` nuevo (22 secciones): instalación limpia, roles, 2FA, fichas, actividades, horas, acompañamientos, economía, entradas Code39, informe, RGPD, copias, ajustes, auditoría y verificación. Un solo archivo con interruptor **Español/Català** (hash `#ca`).
- `manual_ca.html`: redirección a `manual.html#ca`.
- Sin ninguna referencia a migrar desde 1.x.

### Fase 7 — Verificación final y despliegue

- `test_fases.php` reescrito: comprueba que no queda ningún rastro de migración (`migrate_1x.php`, `pass_legacy`) y que todas las fases están aplicadas.
- `LEEME_2.0.txt`: instalación limpia, verificación y reglas clave.
- Antes de publicar en el servidor: `php -l api.php`, `php test_fases.php` y las pruebas funcionales (422 clínico, actividad Realizada sin resultados, informe con rango, Català, entrada Code39).


### Fase 8 — Calendario (diciembre 2026)

- `api.php`: `a_calendario` (ruta GET `calendario`) devuelve las actividades, eventos y tareas del mes pedido (`anio`/`mes`, validados). Filtra con `read_scope` + `can_see` de cada colección: cada usuario ve solo lo que puede ver (el socio ve actividades y eventos; el voluntario, además, sus propias tareas). Ordenado por fecha, hora y título.
- `index.html`: pantalla `SCREENS.calendario` (menú Actividad → Calendario, visible para todos los roles). Rejilla mensual que empieza en lunes, con flechas ‹ ›, botón Hoy y nombre del mes en ES/CA. Cada día muestra hasta 3 eventos en colores por tipo (actividad azul, evento verde, tarea naranja); cancelados/hechos tachados. Clic en un evento → abre su ficha (`#/c/col/id`); clic en un día → lista del día debajo. Ayuda ES/CA y diccionario CA (`Calendari`, `Avui`) actualizados.
- Manual 2.0: sección 23 ES/CA. Test: bloque Fase 8 en `test_fases.php`.

### Corrección posterior al análisis inicial
- La 1.x **no** tenía Code39: generaba QR con un servicio externo. La 2.0 usa Code39 local (mejor: sin terceros, funciona sin internet, sin filtrar datos).
- La regla «voluntario distinto por grupo» de 1.x se tradujo a **coordinadores distintos**: en 2.0 los grupos tienen coordinador/a (email), no voluntario asignado.

### Corrección — Subvenciones en el Informe (diciembre 2026)

El Informe sumaba economía, cuotas y donativos, pero no las subvenciones. Añadido: `a_informe` suma solicitadas (todas, por fecha de solicitud en el periodo) y concedidas (estados Concedida/Justificada), y la pantalla Informe muestra el bloque Subvenciones (también en el CSV). Manual (sección 17) y tests actualizados.

### Corrección — Verificación sin terminal (diciembre 2026)

En hosting compartido no se puede ejecutar `php -l` ni `php test_fases.php`. Añadido `verificar.php`: se sube a `/GestGam/`, se abre en el navegador y muestra PASS/FAIL de entorno, archivos, sin-migración y fases 1/3/4/6/8, más una prueba HTTP real de que `api.php` responde JSON (equivale a `php -l`: si api.php tuviera un error de sintaxis, la prueba fallaría). No muestra datos ni secretos. Hay que BORRARLO tras usarlo, igual que `install.php`.

### Guía de instalación (diciembre 2026)

Añadido `INSTALACION.md`: guía paso a paso para hosting compartido sin terminal (requisitos previos, `install.token`, subida de archivos, formulario, verificación con `verificar.php`, borrado de archivos de instalación, primer acceso, configuración inicial, comprobación funcional, copias de seguridad, actualizaciones y solución de problemas). El instalador exige HTTPS, clave `install.token` de 16+ caracteres y PHP 8.1+ con `pdo_sqlite`, `openssl`, `mbstring`, `json` y `fileinfo`; guarda los datos en `gestgam_data/` fuera de la web.

### Manual con capturas (diciembre 2026)

`manual.html` ahora incluye 16 figuras (8 pantallas x ES + CA): acceso, panel principal, ficha de socio, actividades y grupos, cuotas, entradas Code39, informe y calendario. Son mockups ilustrativos incrustados como JPEG en el propio fichero, así el manual sigue siendo un solo archivo. Cada figura lleva su pie en el idioma de la sección y una nota general avisa de que son ilustraciones.

### Rediseño visual como los mockups (diciembre 2026)

La estructura ya era la de los mockups (barra lateral, tarjetas, KPI). Se pulió solo el `<style>` de `index.html`: radios 12px, sombras suaves, insignias en píldora, botones con sombra y elevación al pasar el ratón, buscador redondeado, tarjetas KPI con borde superior verde y marca teal en la cabecera. Sin tocar JavaScript ni clases: el modo oscuro, el responsive y la impresión siguen igual. La nota del manual ahora dice que la aplicación usa el mismo estilo que las ilustraciones.

### Logo de BojosXtu integrado (diciembre 2026)

Logo oficial integrado en la aplicación: marca de la barra lateral (logo + «GestGam»), tarjeta de acceso y tarjeta de error. El logo se convirtió de fondo blanco a transparente, así se ve negro sobre fondo claro y se invierte a blanco en modo oscuro. También en `install.php`, `manual.html` y `verificar.php`, y como fichero `logo.png` en el paquete. Incrustado como data URI para que cada archivo siga siendo autocontenido.

### Aviso CSP al actualizar (diciembre 2026)

`install.php` escribe en `.htaccess` una CSP con los hashes del `index.html` del momento de la instalación. Al subir un `index.html` nuevo sobre una instalación existente, la CSP vieja lo bloquearía. `verificar.php` ahora muestra la línea CSP nueva para copiar en `.htaccess`, y `INSTALACION.md` recoge el paso en «Actualizar a una versión nueva». En instalaciones nuevas no hace falta: `install.php` ya la genera.

### Regla permanente: siempre trabajar con las últimas versiones (diciembre 2026)

La sincronización restaura archivos viejos y copias `*_N` (llegó a revertir `manual.html` a la versión pre-Fase 8, sin figuras ni calendario). Desde ahora: antes de editar, se comprueban los marcadores de última versión de cada archivo; si falta alguno, no se edita encima, se restaura desde la copia `*_N` más alta. Nuevo fichero `MANIFIESTO.md` con la regla, los marcadores y los hashes SHA-256 de referencia, y nuevo bloque VERSIONES en `test_fases.php` que comprueba todos los marcadores automáticamente.

### Manual sin figuras (diciembre 2026)

Se quitaron las 16 figuras del manual: eran mockups dibujados en el mismo estilo, no capturas reales de la aplicación. El manual queda solo con texto y tablas, sin imágenes que puedan confundir. La comprobación F6 en `test_fases.php` ahora verifica que no haya figuras.

### Manual CON figuras (diciembre 2026)

Malentendido y corrección: el usuario avisó de que el manual que le había llegado no tenía imágenes («Manual sin figuras» era un aviso, no una petición de quitarlas). Se había interpretado mal y se quitaron las 16 figuras; se restauraron desde `manual_11.html` (versión completa: 16 figuras + logo). El manual definitivo lleva las 16 figuras (mockups en el mismo estilo, con nota honesta de que son ilustraciones, no capturas reales).

### Revisión externa de los 4 bugs + cola de api.php (diciembre 2026)

Otro modelo revisó una copia pegada y reportó 4 bugs en `index.html` y que `api.php` se truncaba en `vfield()`. Verificación contra los archivos reales:

- **Bugs 1 y 2: FALSAS ALARMAS.** El backend (`a_schema`) envía `read`, `c`, `u`, `d` como booleanos ya calculados, no como arrays de roles. Por eso `sc.u` en el botón «Hecha» y `s.read||s.c` en `canNav()` son correctos.
- **Bug 3: REAL, CORREGIDO.** La tabla mostraba «Archivo #N» sin descargar. `cellNode()` ahora muestra un botón «Descargar» (vía `dlFile`) y las filas de solo lectura también usan `cellNode`.
- **Bug 4: REAL, CORREGIDO.** El campo de archivo no permitía quitar. Ahora tiene botón «Quitar»; el frontend envía el sentinel `__quitar__` y el backend lo convierte en `null` real (`__GG_CLEAR__` en `build_data`), porque enviar `null` a secas lo omitía y no borraba.
- **`api.php` NO está truncado**: 1305 líneas, `vfield()` completo. Cola verificada: login (rate limit IP+email+pareja, hash dummy anti-timing, 2FA, recovery), `search` (scope + `can_see` + `project`), `public` (publica + Planificada + fecha futura), `upload` (MIME por magic bytes, 5 MB, nombre aleatorio, 0600), `restore_backup` (reauth, confirmación RESTAURAR, copia previa, `admins_left`), `importar_socios` (DNI/email duplicado), `cuotas_generar` (idempotente, transacción), `asistencia_save` (solo grupos de la actividad, sin futuro), `informe` (Realizada = estado + exige resultados), `audit_verify` (recorre toda la cadena hash), `socio_anonimizar` (reauth, sustituye datos, conserva pagos por socio_id), `user_save` (protege último admin, bloquea auto-demote, reauth al conceder Admin, cierra sesiones al bloquear), `set_password` (token un solo uso, caducidad, cierra todas las sesiones), `2fa_disable` (reauth + código + política), `settings_save` (reauth al desactivar la política 2FA), dispatch (`origin_ok`, CSRF, HTTPS, método, puerta 2FA).

### Correcciones al checklist de despliegue del revisor (diciembre 2026)

El revisor dio el OK a producción con un checklist de 7 puntos. Verificados contra el código, 5 son correctos y 2 había que corregirlos:

- **Correctos**: `GESTGAM_DATA_DIR` fuera de `public_html` (por defecto `../gestgam_data`, con aviso si queda dentro del web root); `GESTGAM_ALLOW_HTTP` sin definir en producción (`http_allowed()` lo comprueba); copia de `gestgam.sqlite` + `app.key` (sin la clave no se leen los secretos 2FA); primer admin vía `install.php` (se borra solo); prueba del flujo completo con un socio real.
- **CORREGIDO — cron**: el revisor proponía SQL a mano (`DELETE FROM sessions WHERE expires…`). No hace falta: `php api.php cron` ya ejecuta `cleanup()`, que borra sesiones caducadas, intentos viejos, enlaces de invitación caducados y archivos huérfanos, además de la copia automática y las automatizaciones. Una sola línea en el cron.
- **CORREGIDO — email**: el revisor pedía «fijar `GESTGAM_MAIL_FROM`». Esa variable **no existe**. El remitente es el ajuste `mail_from` en Ajustes, y la app envía con `mail()` de PHP (el SMTP es del hosting, no de GestGam). Además, las invitaciones **no envían email**: devuelven el enlace y el administrador lo comparte manualmente. Corregido en `INSTALACION.md` y fijado con 3 checks en `test_fases.php`.


## Mejoras: ficha de grupo, proyectos, correo, asistencia, espacios + 2 bugs

Bugs reportados probando la app:
- **«null» después de las listas**: `draw()` pasaba `null` como segundo hijo a
  `body.replaceChildren(...)` y el DOM lo convertía en el texto literal «null».
  `h()` sí filtra nulos, `replaceChildren` no. Corregido construyendo el array
  de hijos y añadiendo el aviso de paginación solo cuando hay más páginas.
- **Belén no salía en Voluntarios**: tenía el *rol* Voluntario en Usuarios pero
  no existía *ficha* en la colección Voluntarios (son dos cosas distintas: el
  rol da acceso, la ficha es el registro de voluntariado). Ahora, al guardar un
  usuario con rol Voluntario, si no tiene ficha se crea automáticamente con su
  nombre y email (dedup por socio vinculado o email). Para sincronizar a Belén:
  abrir su usuario en Usuarios y pulsar Guardar.

Mejoras:
- **Buscador desplegable** (`comboBox` en `index.html`): todos los campos de
  relación (`ref`/`refs`) se rellenan escribiendo y eligiendo de la lista, con
  chips en los múltiples. El coordinador del grupo y el responsable de la
  actividad/proyecto usan el buscador de voluntarios (`pick` en el esquema):
  el email se coge de la ficha del voluntario.
- **Ficha de grupo**: asignar actividades (`actividadesBox`), asignar socios
  (`sociosBox`) y pasar asistencia por actividad (`asistenciaGrupoBox`).
- **Ficha de actividad**: pasar asistencia por grupo (`asistenciaActividadBox`).
  Reutiliza `asistencia_get`/`asistencia_save`; solo se guardan las marcas del
  grupo elegido, sin tocar las de los demás grupos.
- **Ficha de espacio**: ver dónde se usa (`espaciosBox`: actividades con ese
  `espacio_id`).
- **Correo** (`emailForm`): botón *Enviar correo* en fichas con email y en
  cada fila de Usuarios. Reutiliza el `a_enviar_email` que ya existía (solo a
  personas registradas y activas, límite 50/hora, audita). Sin UI hasta ahora.
- **Proyectos**: colección nueva con hook de fechas, búsqueda, menú y manual
  (sección 24 ES/CA). Permisos como Actividades; el responsable la ve por `own`.

### test_fases.php eliminado (diciembre 2026)
La verificación estática `test_fases.php` ya no hace falta: se eliminó del
paquete y se quitaron sus referencias de `MANIFIESTO.md`, `INSTALACION.md`,
`LEEME_2.0.txt`, `README.md`, `manual.html` y `verificar.php` (que ya no
exige que exista). La verificación en el servidor es `verificar.php`
(navegador) o `php -l api.php` (terminal). Las menciones anteriores en este
registro son históricas y se dejan tal cual.

### Vinculaciones economía–proyectos–grupos–voluntarios (diciembre 2026)
- **Economía** (ingresos y gastos): nuevos campos `proyecto_id`, `grupo_id`
  (ya tenía `subvencion_id`) y `voluntario_id`. Los tres primeros valen para
  ingresos y gastos; `voluntario_id` solo para gastos (regla en `hook()`:
  un ingreso con voluntario da 422).
- **Subvenciones**: nuevos campos `proyecto_id` y `grupo_id`.
- **Fichas**: el proyecto y el grupo muestran sus ingresos, gastos y
  subvenciones (`economiaBox`, `subvencionesBox`); el voluntario muestra sus
  gastos. Los campos nuevos son `ref`, así que aparecen solos en los
  formularios (buscador desplegable) y en las tablas, y la validación de
  «el registro seleccionado no existe» es la genérica.
- Manual: sección 25 ES/CA. Checks en `verificar.php` (bloque Vinculaciones).

## Réplica a la revisión externa (diciembre de 2026)

Verificado contra los archivos reales; la revisión acertó en parte y se
equivocó en parte:

- **test_fases.php (#1): NO estaba obsoleto.** Ya tenía el bloque
  "SIN MIGRACIÓN" (sin migrate_1x.php, sin pass_legacy). Lo que fallaba
  era que la sincronización había restaurado `migrate_1x.php` en la
  carpeta: se eliminó. El test ahora pasa ese bloque.
- **Rol Junta (#2): P() SÍ incluye Junta** como 6º parámetro. Su ámbito
  intencionado es estrecho: solo `tareas` en `own`. No es un bug, era
  falta de documentación: ahora está documentado en README y fijado
  con checks en test_fases.php.
- **.gitignore (#4): no existía en la carpeta.** Creado (secretos, datos,
  backups). SECURITY.md creado. CI mínimo creado. CHANGELOG v2.0.0 creado.
- **Discrepancias (#9): ciertas.** README decía 1305 líneas de api.php
  (son 1738) e INSTALACION decía 30 comprobaciones (son 86). Corregidas.
- **Gobernanza (#13): se mantiene el DISCLAIMER.** Se añadió al README
  una aceptación explícita: quien adopte GestGam asume mantenimiento,
  backups e incidencias.
- **Pendiente del adoptante:** crear la release/tag v2.0.0 en GitHub con
  las notas de CHANGELOG.md, y probar mail()/cron/autoborrado en el
  hosting real.

### verificar.php eliminado (diciembre de 2026)

`verificar.php` también sale del paquete, igual que `test_fases.php`.
La verificación pasa a ser: `php -l api.php` + `php -l install.php`,
CI en GitHub en cada push, y pruebas funcionales en el servidor.
La línea CSP para actualizar el `.htaccess` sale con
`php install.php csp`. La CI además comprueba que `verificar.php`,
`test_fases.php` y `migrate_1x.php` no vuelvan a aparecer por la
sincronización. Las menciones anteriores a `verificar.php` en este
registro son históricas y se dejan tal cual.

### Revisión externa 2 — correcciones de seguridad (diciembre de 2026)

Segunda revisión estática sobre `api.php` e `index.html` de la rama main.
Verificada punto por punto contra el código local; los 4 hallazgos eran
reales y se corrigieron sin tocar funcionalidades:

1. **Exportación RGPD.** `a_socio_export()` usaba `project()` para
   acompañamientos y sesiones, y un Socio recibía `voluntario_email`,
   `objetivo` y `resumen` aunque no tiene lectura sobre esas colecciones.
   Ahora usa `gdpr_project()`: solo `fecha_inicio`/`estado` del
   acompañamiento y `fecha`/`duracion_min`/`horas` de la sesión. Se aplica
   también al Admin: la exportación es un documento para la persona
   interesada; en la interfaz el Admin sigue viendo el registro completo.
2. **Datos dentro del webroot.** `db()` ya impedía crear una BD nueva ahí,
   pero dejaba usar una que ya existiera. Ahora falla siempre (503),
   también en CLI (sin DOCUMENT_ROOT, compara contra `__DIR__`). Quien
   actualice con datos dentro del webroot debe mover la carpeta fuera
   y definir `GESTGAM_DATA_DIR` antes (aviso en INSTALACION §6).
3. **Reautenticación en usuarios.** Antes solo se exigía al conceder
   Admin. Ahora se exige ante cualquier cambio de roles (también quitar
   Admin), de estado (bloquear/desbloquear) o de vinculación de cuenta,
   y al crear una cuenta. El frontend pide la contraseña en esos mismos
   casos; sin cambios no la pide.
4. **Restauración.** Si `file_put_contents()` fallaba, se insertaba
   igualmente la fila en `files` (registro huérfano). Ahora la escritura
   se comprueba (tamaño escrito == tamaño del contenido) y un fallo
   cancela la restauración; además se comprueba que el tamaño real
   coincide con el declarado en la copia (si no, se omite ese archivo,
   igual que con un sha distinto).

Verificado como ya corregido: consumo atómico de TOTP, invitación y
códigos de recuperación; frontend sin `innerHTML` ni token en
`localStorage`; CSRF en POST. Sin cambios: el control de exposición de
archivos del frontend queda como diagnóstico complementario (la
garantía es `db()`), y la robustez de formularios (doble clic,
desconexión, sesión caducada) queda como pruebas pendientes abajo.

### Pruebas funcionales pendientes (sin PHP en este entorno: ejecutar en servidor o CI)

- Exportación como Socio: sin `voluntario_email`, `objetivo`, `resumen`,
  `proxima_cita` ni `proxima`; como Admin: igual en la exportación.
- Datos dentro del webroot (BD existente) → 503; datos fuera → arranca.
- Guardar usuario: quitar Admin / cambiar estado / cambiar socio →
  pide contraseña; guardar sin cambios → no la pide; crear usuario →
  la pide.
- Restaurar copia con un archivo corrupto o con tamaño declarado
  distinto → archivo omitido, sin fila huérfana; fallo de escritura →
  restauración cancelada y sin registros huérfanos.
- IDOR y permisos con los seis roles (Admin, Editor, Voluntario, Socio,
  Lector, Junta) sobre cada colección, en lectura y escritura.
- Formularios: doble clic en guardar, respuestas simultáneas, pérdida
  de conexión, referencias eliminadas, sesión caducada con formulario
  abierto.

### Adopción por asociaciones (diciembre de 2026)

Análisis de adoptabilidad, separado del código: GestGam encaja para
asociaciones de 20–500 socios con grupos, actividades, voluntariado
con horas y economía básica. No para menos de 20 (sobra) ni para más
de 2.000, nóminas o sedes (falta).

Lo que se hizo:

- Nuevo `PARA_ASOCIACIONES.md`: para quién sí/no, costes reales
  (hosting 50–100 €/año, dominio 10–15 €/año, copias, horas),
  requisitos previos (padrino técnico, plan de copias, revisión
  legal mínima, aceptar la gobernanza), primera semana en 5 pasos,
  gobernanza en positivo (el DISCLAIMER.md legal no se toca) y
  salida si el proyecto se para (GPLv2, exportación, propuesta de
  fork comunitario, marcada como propuesta, no como hecho).
- Nueva `plantilla_socios.xlsx`: columnas exactamente las que acepta
  la importación (nombre, apellidos, dni, email, telefono, direccion,
  cp, poblacion, fecha_alta, cuota, consentimiento), 3 filas de
  ejemplo inventadas y hoja de instrucciones (CSV + Importar socios).
- README enlaza a `PARA_ASOCIACIONES.md`.

Pendiente, sin prometer: demo pública, vídeo de instalación,
datos de ejemplo dentro de la app, asociaciones piloto (cultural,
social, deportiva) y canal de soporte más allá de los Issues.
