# BojosXtu · GestGam 2.0

Gestión interna para una asociación: socios, grupos, actividades, voluntariado,
economía, donativos, subvenciones, entradas, asistencia y calendario.
Instalación limpia, sin migración desde 1.x.

**Stack:** PHP 8.1+ · SQLite (PDO) · sin frameworks, sin Composer, sin npm.
Un archivo por capa: `api.php` (backend) + `index.html` (frontend).
Pensado para **hosting compartido sin terminal**.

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
- **Sin datos de salud:** el servidor bloquea palabras clínicas en notas de socio,
  objetivo de acompañamiento y resumen de sesión (error 422).

## Estructura

| Archivo | Qué es |
|---|---|
| `install.php` | Instalador. Crea la cuenta Admin. **Se borra solo al terminar.** |
| `api.php` | Backend completo (1305 líneas). |
| `index.html` | Aplicación (menú ES/CA, ayuda, Code39, informe con rango). |
| `manual.html` | Manual 2.0 ES/CA, 16 figuras, interruptor Español/Català. |
| `manual_ca.html` | Redirección a `manual.html#ca`. |
| `logo.png` | Logo BojosXtu (fondo transparente). |
| `verificar.php` | Verificación en el navegador para hosting sin terminal: 86 checks + línea CSP. |
| `LEEME_2.0.txt` | Resumen + pruebas funcionales. |
| `INSTALACION.md` | Guía paso a paso: requisitos, instalación, email, cron, copias. |
| `MANIFIESTO.md` | Marcadores y hashes de las últimas versiones. |
| `ANALISIS_Y_ADOPCION.md` | Registro de fases, revisión externa y correcciones. |

## Instalación (hosting compartido)

1. Sube los archivos a `/GestGam/` (PHP 8.1+, SQLite).
2. Abre `https://tu-dominio/GestGam/verificar.php`: todo en verde.
   Si actualizas un GestGam ya instalado, sustituye la línea
   `Content-Security-Policy` de tu `.htaccess` por la que muestra esta página.
3. Abre `install.php` y crea la cuenta Admin (`install.php` se borra solo).
4. **Borra `verificar.php`** del servidor.
5. En **Ajustes**: pon el Remitente (`mail_from`), el idioma y el resto de ajustes.
6. Cron diario (una sola línea: limpieza + copia + automatizaciones):

```bash
php /ruta/a/GestGam/api.php cron
```

7. Prueba el flujo: invitación → set password → 2FA → actividad →
   pasar lista → subir archivo → Descargar desde la tabla → Quitar.

Guía completa en [`INSTALACION.md`](INSTALACION.md).

## Verificación

- Con terminal: `php -l api.php`.
- Sin terminal: sube `verificar.php`, ábrelo en el navegador y comprueba
  que todo sale en verde; después **bórralo**.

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
