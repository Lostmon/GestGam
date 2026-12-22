## BojosXtu GestGam 2.6.1 — Guía de instalación paso a paso

Instalación limpia, desde cero, **sin migración** y **sin terminal**.
Pensada para hosting compartido (FTP / gestor de archivos del panel de control).

> Si ya tienes GestGam 1.x en el servidor, **no lo mezcles** con esta versión:
> la serie 2.x se instala en una carpeta limpia y los datos se vuelven a crear.
> Los archivos viejos (`GestGam-DEFINITIVO/`, `migrate_1x.php`) se ignoran o se borran.
> Lee antes `DISCLAIMER.md`: software de pruebas, tal cual, sin soporte.

---

## 1. Requisitos previos

| Requisito | Detalle |
| --- | --- |
| Hosting con PHP | **PHP 8.1 o superior** |
| Extensiones PHP | `pdo_sqlite`, `openssl`, `mbstring`, `json`, `fileinfo` (el instalador las comprueba y te avisa si falta alguna) |
| HTTPS | **Obligatorio**. El instalador no deja instalar por `http://`. Tu dominio debe tener certificado (la mayoría de hostings lo dan gratis con Let's Encrypt) |
| Acceso a los archivos | FTP/SFTP (FileZilla, por ejemplo) o el gestor de archivos del panel de control del hosting |
| Navegador | Cualquiera moderno (Chrome, Firefox, Edge, Safari) |
| **No hace falta** | Terminal, SSH, `php -l`, Composer, npm ni base de datos MySQL (GestGam usa SQLite, un solo fichero) |

Datos que te pedirá el instalador (tenlos a mano):

- **Nombre de la entidad** (ej. BojosXtu).
- **Nombre de la persona administradora**.
- **Email** de la persona administradora.
- **Contraseña** de la persona administradora: **mínimo 12 caracteres**.
  Guárdala en un gestor de contraseñas.

---

## 2. Archivos del paquete

El zip de la 2.6.1 trae todo esto. Al servidor se sube solo lo marcado:

| Archivo | Para qué | ¿Al servidor? |
| --- | --- | --- |
| `api.php` | Backend (base de datos, seguridad, reglas) | Sí |
| `index.html` | Aplicación (pantallas) | Sí |
| `install.php` | Instalador (se borra al terminar) | Sí, y se borra |
| `htaccess.txt` | Protección y cabeceras; se sube como `.htaccess` | Sí, como `.htaccess` |
| `manual.html` | Manual completo en español y catalán | Sí |
| `logo.png`, `icon-192.png`, `icon-512.png` | Logo e iconos de la app instalable | Sí |
| `README.md` | Presentación y características | No hace falta |
| `LEEME_2.6.1.txt` | Changelog completo 2.6.1 → 2.0.0 | No hace falta |
| `INSTALACION.md` | Esta guía | No hace falta |
| `DISCLAIMER.md` | Descargo de responsabilidad | No hace falta |
| `MANIFIESTO.md` | Principios del proyecto | No hace falta |
| `SECURITY.md` | Política de seguridad | No hace falta |
| `SEPA-VALIDACION.md` | Validación SEPA y conciliación | No hace falta |
| `SHA256SUMS.txt` | Hashes SHA-256 del paquete | No hace falta |

**No subas** `migrate_1x.php` ni ninguna carpeta vieja. Sin carpeta de
tests ni `verificar.php`: no se usan.

---

## 3. Instalación paso a paso

### Paso 0 — Crea la clave de instalación (`install.token`)

1. Abre un editor de texto plano y escribe una clave aleatoria de
   **al menos 16 caracteres**.
2. Guárdala con el nombre exacto **`install.token`** (sin `.txt`).
3. Sube primero `htaccess.txt` como **`.htaccess`** y después el token:
   así el token nunca queda accesible por web.

> Alternativa: variable de entorno `GESTGAM_SETUP_TOKEN`. En hosting
> compartido lo habitual es el fichero `install.token`. La clave admite
> 5 intentos fallidos en 15 minutos por IP.

### Paso 1 — Sube los archivos

1. Conéctate por FTP o abre el gestor de archivos del panel.
2. Entra en la carpeta pública (`public_html`, `htdocs` o `www`).
3. Crea la carpeta **`GestGam`** y entra en ella.
4. Sube: `api.php`, `index.html`, `install.php`, `manual.html`,
   `logo.png`, `icon-192.png`, `icon-512.png`, `.htaccess` e `install.token`.
5. Comprueba que están en `tu-dominio/GestGam/` y no en `GestGam/GestGam/`.

### Paso 2 — Abre el instalador por HTTPS

```
https://tu-dominio/GestGam/install.php
```

| Mensaje | Qué hacer |
| --- | --- |
| *Se requiere HTTPS* | Activa el certificado en el panel del hosting |
| *Falta la clave de instalación* | Falta `install.token` o tiene menos de 16 caracteres |
| *Faltan requisitos* | Pide al hosting la extensión que lista la página |
| *GestGam ya está instalado* | No se instala encima; para empezar de cero, borra la carpeta de datos (apartado 7) |

### Paso 3 — Rellena el formulario

Nombre de la entidad, nombre, email y contraseña (12+ caracteres).
Pulsa **Instalar**. Se crea la base de datos `gestgam.sqlite` en
`gestgam_data/` **fuera** de la web, la clave `app.key`, las protecciones
`.htaccess` y el candado `installed.lock`. El instalador borra
`install.token` e intenta borrarse a sí mismo. El esquema creado ya
incluye todo lo de la 2.5.0 en adelante (DDE, recibos-factura, tesorería).

### Paso 4 — Verifica

- Sintaxis (con terminal, o la CI de GitHub): `php -l api.php` y `php -l install.php`.
- Línea CSP si actualizas: `php install.php csp`. En instalación limpia
  el instalador ya la genera.
- Prueba funcional de la sección 4.

### Paso 5 — Borra los archivos de instalación

Borra `install.php` si sigue ahí y comprueba que no queda `install.token`.

### Paso 6 — Primer acceso

1. Abre `https://tu-dominio/GestGam/` y entra con email y contraseña.
2. Activa el **2FA** y guarda los códigos de recuperación.
3. Idioma español o catalán, en Ajustes.

### Paso 7 — Configuración inicial (en orden)

1. **Datos de la entidad** y **Ajustes**: remitente (`mail_from`), idioma.
2. **Usuarios**: Admin, Editor, Voluntario, Junta. Cada persona, su cuenta.
3. **Espacios**, **grupos y actividades** (máximo 2 grupos por actividad).
4. **Socios/as** y **cuotas**: Generar cuotas y cobrar desde la ficha.
5. **Economía**: cuentas, ingresos y gastos, donativos, subvenciones.
6. **Datos y documentos** si vas a importar: CSV/XLSX con mapeo y reversión.
7. **Calendario**: comprueba que las actividades aparecen.

---

## 4. Comprobación funcional (5 minutos)

- Entrar y salir; crear un socio de prueba y ver su ficha.
- Generar cuotas, cobrar una y facturar un recibo de prueba.
- Actividad **Realizada sin resultados** (debe bloquear) y con resultados.
- Calendario e Informe con rango de fechas; exportar CSV.
- Cambiar a catalán y volver. Validar una entrada Code39.
- Borrar los datos de prueba.

---

## 5. Copia de seguridad

Antes de cualquier cambio importante y al menos una vez al mes: copia
`gestgam_data/` completa (`gestgam.sqlite` + `app.key`, siempre juntos)
fuera del hosting. Para restaurar, sube la carpeta a su sitio y los
archivos de la aplicación; no ejecutes `install.php` encima de datos.

---

## 6. Actualizar a una versión nueva

1. Copia de seguridad (apartado 5).
2. Sube los archivos nuevos encima (`api.php`, `index.html`, `manual.html`).
   **No** subas ni ejecutes `install.php`: los datos no se tocan y las
   migraciones de esquema se aplican solas al arrancar.
3. Actualiza la línea `Content-Security-Policy` de tu `.htaccess` con
   `php install.php csp` si el `index.html` cambió.
4. Comprueba que entras y que los datos siguen ahí. La versión se lee
   del servidor (`GG_VERSION`): el pie de la app debe mostrar la nueva.

> Datos dentro del webroot: muévelos fuera (`../gestgam_data`) y define
> `GESTGAM_DATA_DIR` o la ruta en Ajustes. Si no, la app avisa, protege
> la carpeta con `.htaccess` y arranca igualmente.

---

## 7. Solución de problemas

| Síntoma | Solución |
| --- | --- |
| Página en blanco | PHP 8.1+, `php -l api.php`, registro de errores del panel |
| *Se requiere HTTPS* | Activa el certificado |
| *Falta la clave* | `install.token` de 16+ caracteres junto a `install.php` |
| *Ya está instalado* | No instales encima; cero = borrar `gestgam_data/` |
| Contraseña incorrecta | Mayúsculas/teclado; el Admin lo restablece quien gestiona el servidor |
| 2FA no acepta | Hora automática en el móvil |
| App en blanco tras actualizar | Resube `api.php`/`index.html` y revisa la CSP |
| Lenta | Hosting compartido saturado |

---

## 8. Seguridad (resumen)

Borra instalador y token, HTTPS siempre, contraseñas de 12+ y 2FA en
Admin, cuentas personales, copia periódica. Detalle en `SECURITY.md`.

## Email: remitente y envíos

El remitente es el ajuste **Remitente (`mail_from`)** en Ajustes, no una
variable de entorno. Se envía con `mail()` de PHP; el SMTP es del
hosting. **Las invitaciones no envían email**: devuelven el enlace y el
administrador lo comparte manualmente.

## Cron diario (una sola línea)

```
GESTGAM_BACKUP_PASS='tu-frase-de-14-o-mas-caracteres' php /ruta/a/GestGam/api.php cron
```

Limpieza, copia automática cifrada (14 copias en `data/backups/`) y
automatizaciones. Sin la frase, el cron corre pero **no hace copia**.
Para restaurar: Copias → Restaurar, con esa misma frase. No ejecutes SQL
a mano contra el SQLite mientras la app corre.

*BojosXtu GestGam 2.6.1 — Instalación limpia, sin migración, sin terminal. Manual: `manual.html`.*

> **docs-internas/**: `database.html` y `functions.html` describen la estructura interna de GestGam. Esa carpeta **no se sube al servidor de producción**.
