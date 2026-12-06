# CHANGELOG — GestGam 2.0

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
