## BojosXtu · GestGam 2.6.2

Gestión interna para una asociación: socios, voluntarios, usuarios, grupos,
actividades, asistencias, acompañamientos, economía, recibos, facturación,
donativos, subvenciones, entradas y calendario.

Instalación limpia, sin migración desde 1.x.

**Stack:** PHP 8.1+ · SQLite (PDO) · sin frameworks, sin Composer, sin npm.

Un archivo por capa: `api.php` (backend) + `index.html` (frontend).

Pensado para **hosting compartido sin terminal**.

Si eres una asociación y estás valorando adoptarlo, gracias por tu interés en GestGam.

## Características

- **Personas:** socios, voluntarios y usuarios, con buscadores, importación
  masiva (CSV/pegado) con control de DNI/email duplicado, exportación y
  anonimización RGPD. Guardar un usuario con rol Voluntario crea su ficha en
  Voluntarios si no existe (sin duplicados).
- **Actividades y grupos:** hasta 2 grupos por actividad, con coordinadores
  distintos; una actividad `Realizada` exige resultados. Desde la ficha de la
  actividad se pasa la asistencia por grupo; el espacio se elige con buscador
  desplegable. Ficha de grupo: asignar actividades y socios con buscador, y
  pasar asistencia por actividad. Ficha de espacio: ver dónde se usa.
- **Proyectos:** estado, responsable (email desde la ficha del voluntario),
  grupos y actividades vinculadas, fechas, presupuesto y prioridad.
- **Acompañamientos:** sesiones y seguimiento, sin datos de salud (ver abajo).
- **Correo:** botón *Enviar correo* en cada ficha (socio, voluntario,
  contacto, entidad, usuario); solo a personas registradas y activas.
- **Voluntariado:** horas con validación, máximo configurable por día.
- **Economía:** ingresos y gastos, cuentas y tesorería con saldo real y
  previsto, donativos con certificado, subvenciones con justificación;
  informe con rango de fechas (Desde/Hasta).
- **Recibos y cuotas:** estados Pendiente, Pagado, Devuelto y Anulado.
  Facturar recibos desde el listado (selección múltiple), desde la ficha del
  recibo, del socio o del voluntario vinculado: factura nueva con una línea
  por recibo, o vinculación a una factura existente no enviada y sin registro
  fiscal. Un recibo facturado no se factura dos veces.
- **Facturación VERI*FACTU:** registro fiscal inmutable (fail-closed: si no
  se puede verificar, se bloquea), rectificativas R1–R5, QR y envío a la
  AEAT. La factura generada desde recibos entra en el mismo ciclo.
- **SEPA:** remesas de domiciliación y cobro de facturas, mandatos con
  huella por mandato (FRST/RCUR), devoluciones totales y parciales con
  conciliación de las facturas vinculadas.
- **Datos y documentos (DDE):** importar CSV/XLSX con mapeo de columnas,
  modos crear/actualizar, control de duplicados y reversión; exportar
  CSV/XLSX/XML/JSON (IBAN enmascarado); plantillas de documento con
  variables y versiones; documentos generados descargables en PDF generado
  por el servidor (PHP puro, sin librerías); importar usuarios (solo Admin).
- **Entradas:** código de barras Code39 generado en local (sin servicios
  externos), cada entrada vale una sola vez en la puerta.
- **Asistencia:** pasar lista solo en actividades de los grupos del
  coordinador, nunca en futuro.
- **Calendario:** vista mensual de actividades y eventos.
- **App instalable (PWA):** se instala en móvil y ordenador sin tienda; la
  caché es solo estática, nunca guarda datos, documentos ni sesiones.
- **Navegación:** barra inferior Inicio, Personas, Actividad, Economía y
  Más, con chips de categoría.
- **Idioma ES/CA:** menú, login, etiquetas y ayuda; el idioma se fija en
  Ajustes.
- **Seguridad:** sesión por cookie HttpOnly, CSRF, Argon2id + pepper HMAC,
  2FA TOTP con códigos de recuperación, rate limit en login, auditoría con
  cadena hash verificable, copias cifradas AES-GCM, re-auth para acciones
  sensibles.
- **Sin datos de salud:** el servidor **no bloquea**: avisa ante palabras
  clínicas en notas de socio, objetivo de acompañamiento y resumen de sesión
  (error 422, código clinical_warning) y solo guarda si se confirma
  expresamente; la confirmación queda registrada en la auditoría.

## Estructura

| Archivo | Qué es |
| --- | --- |
| `install.php` | Instalador. Crea la cuenta Admin. **Se borra solo al terminar.** |
| `api.php` | Backend completo. |
| `index.html` | Aplicación (menú ES/CA, ayuda, Code39, informe con rango). |
| `manual.html` | Manual ES/CA con interruptor Español/Català. |
| `manual_ca.html` | Redirección a `manual.html#ca`. |
| `logo.png` | Logo BojosXtu (fondo transparente). |
| `LEEME_2.6.2.txt` | Changelog completo 2.6.1 → 2.0.0, de la versión más alta a la más baja. |
| `INSTALACION.md` | Guía paso a paso: requisitos, instalación, email, cron, copias. |
| `MANIFIESTO.md` | Marcadores y hashes de las últimas versiones. |
| `ANALISIS_Y_ADOPCION.md` | Registro de fases, revisión externa y correcciones. |
| `DISCLAIMER.md` | Descargo de responsabilidad: software de pruebas, tal cual. |
| `SECURITY.md` | Política de seguridad y reporte de vulnerabilidades. |
| `SEPA-VALIDACION.md` | Validación SEPA pain.008 y conciliación recibos/facturas/remesas. |
| `SHA256SUMS.txt` | Hashes SHA-256 del paquete. |

## Instalación (hosting compartido)

1. Sube los archivos a `/GestGam/` (PHP 8.1+, SQLite).
2. Comprueba la sintaxis: `php -l api.php` y `php -l install.php`.
   Si actualizas un GestGam ya instalado, saca la línea nueva con
   `php install.php csp` y sustituye la línea `Content-Security-Policy` de
   tu `.htaccess` por la que muestra esta página.
3. Abre `install.php` y crea la cuenta Admin (`install.php` se borra solo).
4. Comprueba que no queda `install.token` en el servidor.
5. En **Ajustes**: pon el Remitente (`mail_from`), el idioma y el resto de
   ajustes.
6. Cron diario (una sola línea: limpieza + copia + automatizaciones):

```
php /ruta/a/GestGam/api.php cron
```

7. Prueba el flujo: invitación → set password → 2FA → actividad →
   pasar lista → subir archivo → Descargar desde la tabla → Quitar.

Guía completa en `INSTALACION.md`.

## Verificación

- Con terminal: `php -l api.php`, `php -l install.php` y
  `php install.php csp` (línea CSP para el `.htaccess`).
- Sin terminal: la CI de GitHub corre `php -l` en cada push; en el
  servidor, abre la app y haz la prueba funcional.

## Despliegue (checklist)

- `GESTGAM_DATA_DIR` fuera de `public_html` (por defecto `../gestgam_data`).
- HTTPS forzado; `GESTGAM_ALLOW_HTTP` sin definir en producción.
- Cron diario: `php /ruta/a/GestGam/api.php cron`.
- Copia periódica de `gestgam.sqlite` **+** `app.key` (sin la clave no se
  leen los secretos 2FA).
- Primer admin vía `install.php` (se borra solo).
- Remitente en **Ajustes** (`mail_from`). La app envía con `mail()` de PHP;
  el SMTP es configuración del hosting. Las invitaciones **no** envían
  email: devuelven el enlace y el administrador lo comparte manualmente.
- Probar el flujo completo con un socio real.

## RGPD

Consentimiento del socio, anonimización (sustituye los datos personales y
conserva los pagos por `socio_id`), retención configurable en años y
exportación del socio en JSON.

## Versiones

La referencia de última versión es `LEEME_2.6.2.txt`: changelog completo
de la 2.6.2 a la 2.0.0, de la versión más alta a la más baja. Los hashes
SHA-256 de cada entrega van en `SHA256SUMS.txt`.

## Estado

GestGam 2.6.2 — correcciones de auditoría sobre recibos, facturación
VERI*FACTU, tesorería y remesas SEPA (diciembre 2026). La 2.6.0 trajo el
PDF generado por backend, la navegación por categorías y la facturación
desde recibos; la 2.5.0, Datos y documentos (DDE).

## Rol Junta

`Junta` es un rol de **lectura + tareas**. Un usuario solo con `Junta` puede:

- Leer socios (solo nombre, apellidos, email, teléfono, grupos y estado),
  grupos, actividades (sin resultados) y voluntarios.
- Ver la lista de usuarios en solo lectura y recortada.
- Ver el informe por categoría sin los campos restringidos: en el informe
  de socios no ve la cuota individual ni las fechas de alta y baja, y
  tampoco las estadísticas de altas y bajas que derivan de esas fechas.
- Ver y marcar sus tareas asignadas (`own`). Solo el Admin puede asignar
  tareas a miembros de la Junta.

Crear o editar registros y subir archivos sigue siendo solo para
Admin/Editor (y coordinadores en sus grupos). Si un miembro de la Junta
necesita editar, combínale `Junta` con otro rol.

## Gobernanza: léelo antes de usarlo con datos reales

GestGam es software de pruebas, tal cual, sin soporte garantizado y que
puede abandonarse (ver `DISCLAIMER.md`). Quien lo adopte acepta por
escrito: mantener PHP actualizado, revisar backups, y tener a alguien
capaz de atender incidencias. Si no tienes esa capacidad, no lo uses
con datos reales.

## Licencia

GPL-2.0. Desarrollado por BojosXtu, con la filosofía de compartir y
aportar a la comunidad.
