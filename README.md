# BojosXtu · GestGam 2.1.x

Gestión interna para una asociación: socios, grupos, actividades, voluntariado,
economía, donativos, subvenciones, entradas, asistencia y calendario.
Instalación limpia, sin migración desde 1.x.

**Stack:** PHP 8.1+ · SQLite (PDO) · sin frameworks, sin Composer, sin npm.
Un archivo por capa: `api.php` (backend) + `index.html` (frontend).
Pensado para **hosting compartido sin terminal**.

Si eres una asociación y estás valorando adoptarlo, lee primero [PARA_ASOCIACIONES.md](PARA_ASOCIACIONES.md): costes reales, requisitos previos y primera semana.

## Características

- **Socios y grupos:** altas, bajas, cuotas anuales, importación masiva (CSV/pegado)
  con control de DNI/email duplicado, exportación y anonimización RGPD.
- **Actividades:** hasta 2 grupos por actividad, con coordinadores distintos;
  una actividad `Realizada` exige resultados. Desde la ficha de la actividad
  se pasa la asistencia por grupo; el espacio se elige con buscador desplegable.
- **Proyectos:** estado, responsable (email desde la ficha del voluntario),
  grupos y actividades vinculadas, fechas, presupuesto y prioridad.
- **Ficha de grupo:** asignar actividades y socios con buscador, y pasar
  asistencia por actividad. Ficha de espacio: ver dónde se usa.
- **Correo:** botón *Enviar correo* en cada ficha (socio, voluntario,
  contacto, entidad, usuario); solo a personas registradas y activas.
- **Voluntarios:** guardar un usuario con rol Voluntario crea su ficha en
  Voluntarios si no existe (sin duplicados).
- **Voluntariado:** horas con validación, máximo configurable por día.
- **Economía:** pagos, donativos con certificado, subvenciones; informe con
  rango de fechas (Desde/Hasta).
- **Entradas:** código de barras Code39 generado en local (sin servicios externos),
  cada entrada vale una sola vez en la puerta.
- **Asistencia:** pasar lista solo en actividades de los grupos del coordinador,
  nunca en futuro.
- **Calendario:** vista mensual de actividades y eventos.
- **Idioma ES/CA:** menú, login, etiquetas y ayuda; el idioma se fija en Ajustes.
- **Seguridad:** sesión por cookie HttpOnly, CSRF, Argon2id + pepper HMAC,
  2FA TOTP con códigos de recuperación, rate limit en login, auditoría con
  cadena hash verificable, copias cifradas AES-GCM, re-auth para acciones
  sensibles.
- **Sin datos de salud:** el servidor **no bloquea**: avisa ante palabras clínicas en notas de socio,
  objetivo de acompañamiento y resumen de sesión (error 422,
  código clinical_warning) y solo guarda si se confirma expresamente;
  la confirmación queda registrada en la auditoría.

## Estructura

| Archivo | Qué es |
|---|---|
| `install.php` | Instalador. Crea la cuenta Admin. **Se borra solo al terminar.** |
| `api.php` | Backend completo (2221 líneas). |
| `index.html` | Aplicación (menú ES/CA, ayuda, Code39, informe con rango). |
| `manual.html` | Manual 2.0 ES/CA, 16 figuras, interruptor Español/Català. |
| `manual_ca.html` | Redirección a `manual.html#ca`. |
| `logo.png` | Logo BojosXtu (fondo transparente). |
| `LEEME_2.0.txt` | Resumen + pruebas funcionales. |
| `INSTALACION.md` | Guía paso a paso: requisitos, instalación, email, cron, copias. |
| `MANIFIESTO.md` | Marcadores y hashes de las últimas versiones. |
| `ANALISIS_Y_ADOPCION.md` | Registro de fases, revisión externa y correcciones. |

## Instalación (hosting compartido)

1. Sube los archivos a `/GestGam/` (PHP 8.1+, SQLite).
2. Comprueba la sintaxis: `php -l api.php` y `php -l install.php`.
    Si actualizas un GestGam ya instalado, saca la línea nueva con `php install.php csp` y sustituye la línea
   `Content-Security-Policy` de tu `.htaccess` por la que muestra esta página.
3. Abre `install.php` y crea la cuenta Admin (`install.php` se borra solo).
4. Comprueba que no queda `install.token` en el servidor.
5. En **Ajustes**: pon el Remitente (`mail_from`), el idioma y el resto de ajustes.
6. Cron diario (una sola línea: limpieza + copia + automatizaciones):

```bash
php /ruta/a/GestGam/api.php cron
```

7. Prueba el flujo: invitación → set password → 2FA → actividad →
   pasar lista → subir archivo → Descargar desde la tabla → Quitar.

Guía completa en [`INSTALACION.md`](INSTALACION.md).

## Verificación

- Con terminal: `php -l api.php`, `php -l install.php` y `php install.php csp` (línea CSP para el `.htaccess`).
- Sin terminal: la CI de GitHub corre `php -l` en cada push; en el servidor, abre la app y haz la prueba funcional.

## Despliegue (checklist)

- [ ] `GESTGAM_DATA_DIR` fuera de `public_html` (por defecto `../gestgam_data`).
- [ ] HTTPS forzado; `GESTGAM_ALLOW_HTTP` sin definir en producción.
- [ ] Cron diario: `php /ruta/a/GestGam/api.php cron`.
- [ ] Copia periódica de `gestgam.sqlite` **+** `app.key` (sin la clave no se
      leen los secretos 2FA).
- [ ] Primer admin vía `install.php` (se borra solo).
- [ ] Remitente en **Ajustes** (`mail_from`). La app envía con `mail()` de PHP;
      el SMTP es configuración del hosting. Las invitaciones **no** envían
      email: devuelven el enlace y el administrador lo comparte manualmente.
- [ ] Probar el flujo completo con un socio real.

## RGPD

Consentimiento del socio, anonimización (sustituye los datos personales y
conserva los pagos por `socio_id`), retención configurable en años y
exportación del socio en JSON.

## Versiones

La referencia de última versión es [`MANIFIESTO.md`](MANIFIESTO.md):
marcadores de código + hashes SHA-256. Si un archivo no tiene sus marcadores,
no es la última versión: no se edita encima.

## Estado

GestGam 2.0 — versión definitiva, revisión externa cerrada (diciembre 2026).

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
