# BojosXtu GestGam 2.0 — Guía de instalación paso a paso

Instalación limpia, desde cero, **sin migración** y **sin terminal**.
Pensada para hosting compartido (FTP / gestor de archivos del panel de control).

> Si ya tienes GestGam 1.x en el servidor, **no lo mezcles** con esta versión:
> la 2.0 es la versión definitiva y se instala en una carpeta limpia.
> Los archivos viejos (`GestGam-DEFINITIVO/`, `migrate_1x.php`) se ignoran o se borran.

---

## 1. Requisitos previos

Antes de empezar, comprueba que tienes todo esto:

| Requisito | Detalle |
|---|---|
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
  Guárdala en un gestor de contraseñas: si se pierde, no hay forma de recuperarla
  desde la aplicación.

---

## 2. Archivos del paquete

Sube **solo** estos archivos a la carpeta `/GestGam/` del hosting:

| Archivo | Para qué |
|---|---|
| `api.php` | Backend (base de datos, seguridad, reglas) |
| `index.html` | Aplicación (pantallas) |
| `install.php` | Instalador (se borra al terminar) |
| `manual.html` | Manual completo en español y catalán |
| `manual_ca.html` | Atajo al manual en catalán |
| `LEEME_2.0.txt` | Resumen rápido |
| `ANALISIS_Y_ADOPCION.md` | Registro de fases y correcciones |
| `INSTALACION.md` | Esta guía |

**No subas** `migrate_1x.php` ni ninguna carpeta vieja (`GestGam-DEFINITIVO/`,
`GestGam/` de la versión 1.x). Si la sincronización los restaura, bórralos.

---

## 3. Instalación paso a paso

### Paso 0 — Crea la clave de instalación (`install.token`)

Para que nadie más pueda instalar la aplicación antes que tú, el instalador
exige una clave:

1. Abre el Bloc de notas (o cualquier editor de texto plano).
2. Escribe una clave aleatoria de **al menos 16 caracteres**, por ejemplo:
   `BojosXtu-2026-Instalar-84Kq2`.
3. Guarda el fichero con el nombre exacto **`install.token`** (sin `.txt` al final).
   Si Windows le añade `.txt`, renómbralo a `install.token`.

Sube primero `htaccess.txt` como **`.htaccess`** y después el token: así el token
nunca queda accesible por web.

> Alternativa: definir la variable de entorno `GESTGAM_SETUP_TOKEN` en el
> hosting. En hosting compartido lo habitual es el fichero `install.token`.

### Paso 1 — Sube los archivos

1. Conéctate al hosting por FTP o abre el gestor de archivos del panel.
2. Entra en la carpeta pública de tu dominio (suele llamarse `public_html`,
   `htdocs` o `www`).
3. Crea la carpeta **`GestGam`** (si no existe) y entra en ella.
4. Sube dentro: `api.php`, `index.html`, `install.php`, `manual.html`,
   `manual_ca.html` e `install.token`.
5. Comprueba que los archivos están en `tu-dominio/GestGam/` y **no** en
   `tu-dominio/GestGam/GestGam/`.

### Paso 2 — Abre el instalador por HTTPS

Escribe en el navegador (con `https://`, no `http://`):

```
https://tu-dominio/GestGam/install.php
```

Si algo falla, el instalador te lo dice en la propia página:

| Mensaje | Qué hacer |
|---|---|
| *Se requiere HTTPS* | Entra por `https://`. Si tu dominio aún no tiene HTTPS, actívalo en el panel del hosting (Let's Encrypt) y vuelve a intentarlo. |
| *Falta la clave de instalación* | Falta `install.token` o tiene menos de 16 caracteres. Repite el Paso 0. |
| *Faltan requisitos* | La página lista lo que falta (ej. `pdo_sqlite`). Pide a tu hosting que active esa extensión. |
| *GestGam ya está instalado* | Ya hay una instalación. No se puede volver a instalar encima. Si quieres empezar de cero, borra la carpeta de datos (ver apartado 7) y vuelve a empezar. |

### Paso 3 — Rellena el formulario

- **Nombre de la entidad**: BojosXtu.
- **Nombre**: la persona administradora.
- **Email**: el de la persona administradora.
- **Contraseña**: mínimo 12 caracteres.

Pulsa **Instalar**. El instalador crea:

- La base de datos `gestgam.sqlite` (por defecto en la carpeta
  `gestgam_data/` **fuera** de la web, un nivel por encima de `GestGam/`,
  para que no se pueda descargar desde el navegador).
- La clave de cifrado `app.key`.
- Los ficheros de protección `.htaccess` y el candado `installed.lock`.

Al terminar, el instalador **borra `install.token`** e intenta borrarse a sí mismo.

### Paso 4 — Verifica que todo está bien

Sin cerrar el navegador, comprueba:

- Sintaxis (con terminal, o la CI de GitHub en cada push): `php -l api.php` y `php -l install.php`.
- Línea CSP (si actualizas un GestGam ya instalado): `php install.php csp` te da la línea nueva para tu `.htaccess`. En una instalación limpia el instalador ya la genera solo.
- Prueba funcional: abre la app y haz la comprobación de la sección 4.

### Paso 5 — Borra los archivos de instalación

**Muy importante.** Borra del servidor:

- `install.php` (si sigue ahí).
- `install.token` (normalmente ya lo borró el instalador; compruébalo).
 Si quedan publicados, cualquiera podría intentar usarlos.

### Paso 6 — Primer acceso

1. Abre `https://tu-dominio/GestGam/` (o `index.html`).
2. Entra con el **email y la contraseña** del Paso 3.
3. Activa la **verificación en dos pasos (2FA)**: en tu perfil, escanea el
   código QR con la app de autenticación (Google Authenticator, Microsoft
   Authenticator, etc.) y guarda los códigos de recuperación en un lugar seguro.
4. Cambia el idioma si lo necesitas: español o catalán (arriba a la derecha).

### Paso 7 — Configuración inicial (en orden)

1. **Datos de la entidad**: revisa el nombre y los datos de la asociación.
2. **Usuarios**: crea las cuentas de las personas que van a gestionar el CRM
   (Admin, Editor, Voluntario). Cada persona tiene su propia cuenta.
3. **Espacios**: crea las salas (nombre, capacidad).
4. **Grupos y actividades**: crea los grupos (día, hora, sala, coordinador/a)
   y las actividades. Recuerda: una actividad tiene como máximo 2 grupos,
   con coordinador/a y voluntario/a distintos por grupo.
5. **Socios/as**: da de alta los socios y socias (DNI, estado, cuota, periodicidad).
6. **Cuotas**: pulsa **Generar cuotas** para crear las cuotas anuales de los
   socios en alta, y cobra cada cuota desde su ficha.
7. **Economía**: registra los gastos e ingresos generales, los donativos y
   las subvenciones.
8. **Calendario**: comprueba que las actividades aparecen en el calendario.

---

## 4. Comprobación funcional (5 minutos)

Después de instalar, prueba esto antes de usar la aplicación en serio:

- [ ] Entrar con la cuenta de Admin y salir (cerrar sesión).
- [ ] Crear un socio de prueba y ver su ficha.
- [ ] Generar cuotas y cobrar una cuota de prueba.
- [ ] Crear una actividad de prueba, marcarla como **Realizada sin resultados**
      (debe bloquearla) y luego con resultados (debe dejarla).
- [ ] Abrir el **Calendario**, cambiar de mes y hacer clic en un día y en un evento.
- [ ] Abrir el **Informe**, cambiar el año y exportar el CSV.
- [ ] Cambiar el idioma a **catalán** y volver a español.
- [ ] Validar una entrada con el código **Code39** (sin internet, el código se
      genera en el propio navegador).
- [ ] Borrar los datos de prueba (socio, actividad, cuota) para dejar la base
      de datos limpia.

---

## 5. Copia de seguridad

Guarda una copia de seguridad **antes de cualquier cambio importante** y,
como mínimo, una vez al mes:

1. Copia la carpeta de datos completa: `gestgam_data/` (está **fuera** de la
   web, un nivel por encima de `GestGam/`). Contiene `gestgam.sqlite`
   (todos los datos) y `app.key` (la clave de cifrado).
2. **Guarda los dos juntos**: sin `app.key`, la copia de `gestgam.sqlite`
   no sirve.
3. Guarda la copia en un lugar distinto del hosting (tu ordenador, un disco
   externo o una nube).

Para restaurar: sube la carpeta `gestgam_data/` a su sitio y vuelve a subir
los archivos de la aplicación. No ejecutes `install.php` encima de una
instalación con datos: el instalador se negará (ver apartado 6).

---

## 6. Actualizar a una versión nueva

1. Haz una **copia de seguridad** (apartado 5).
2. Sube los archivos nuevos **encima** de los viejos (`api.php`, `index.html`,
   `manual.html`, `manual_ca.html`). **No** subas `install.php` ni lo ejecutes:
   la base de datos y los datos no se tocan.
3. Saca la línea CSP nueva con `php install.php csp`.
4. **Si ya tenías GestGam instalado**: Esa es la línea `Content-Security-Policy` nueva. Sustituye con ella la línea vieja de tu
   `.htaccess` (la CSP fija los hashes del `index.html` del momento de la
   instalación; si no la actualizas, el `index.html` nuevo quedará bloqueado).
   En instalaciones nuevas no hace falta: `install.php` ya la genera.
4. Comprueba que puedes entrar y que los datos siguen ahí.

> **Si tu instalación tiene la carpeta de datos dentro del webroot** (p. ej.
> `GestGam/data/`): lo recomendado sigue siendo **mover la carpeta fuera**
> (p. ej. `../gestgam_data`) y definir `GESTGAM_DATA_DIR` o poner la ruta en **Ajustes → Carpeta de datos**. Si no la mueves,
> la app **avisa en «Copias y estado», crea un `.htaccess` de protección
> en la carpeta y arranca igualmente** (antes se negaba a arrancar).

> Si alguna vez necesitas reinstalar desde cero, borra la carpeta de datos
> `gestgam_data/` y vuelve al Paso 2. **Esto borra todos los datos.**

---

## 7. Solución de problemas

| Síntoma | Causa probable | Solución |
|---|---|---|
| Página en blanco al abrir `install.php` o `index.html` | Error de PHP o versión vieja | Comprueba que el hosting tiene PHP 8.1+. Ejecuta `php -l api.php`: si `api.php` no responde, hay un error de sintaxis o de servidor; revisa el registro de errores del panel de control. |
| *Se requiere HTTPS* | Entras por `http://` | Usa `https://`. Activa el certificado en el panel del hosting. |
| *Falta la clave de instalación* | Falta `install.token` o es corto | Sube `install.token` con 16+ caracteres a la misma carpeta que `install.php`. |
| *Faltan requisitos* | Falta una extensión PHP | Pide al hosting que active la extensión que lista la página. |
| *GestGam ya está instalado* | Ya hay base de datos | No instales encima. Si quieres empezar de cero, borra `gestgam_data/` (pierdes los datos). |
| No puedo entrar (contraseña incorrecta) | Contraseña olvidada o mal escrita | Revisa mayúsculas y teclado. No hay recuperación por email: la cuenta Admin la debe restablecer quien gestione el servidor. |
| El 2FA no acepta el código | Hora del móvil desajustada | Activa la hora automática en el móvil y vuelve a intentarlo. |
| La app muestra un error o queda en blanco | Archivo viejo o subida incompleta | Vuelve a subir `api.php` e `index.html` completos y comprueba la línea CSP con `php install.php csp` |
| La aplicación va lenta | Hosting compartido saturado | Normal en horas punta. Si es constante, pide al hosting más recursos o revisa cuántos registros hay. |
| Veo archivos `GestGam-DEFINITIVO/` o `migrate_1x.php` | La sincronización los restauró | Bórralos o ignóralos: son de la versión vieja. La definitiva es `GestGam-2.0`. |

---

## 8. Seguridad (resumen)

- Borra `install.php` e `install.token` al terminar.
- Entra siempre por `https://`.
- Contraseñas de 12+ caracteres y 2FA activado en las cuentas Admin.
- No compartas cuentas: cada persona, su cuenta.
- Copia de seguridad periódica de `gestgam_data/` (`gestgam.sqlite` + `app.key`).
  no parte de la aplicación.

---

*BojosXtu GestGam 2.0 — Instalación limpia, sin migración, sin terminal.*
*Manual completo: `manual.html` (español y catalán).*

## Email: remitente y envíos

- El remitente **no** es una variable de entorno: es el ajuste **Remitente (`mail_from`)** en
  **Ajustes** dentro de la aplicación. Sin él, el envío da error («Configura el remitente
  en Ajustes antes de enviar emails»).
- La aplicación envía con `mail()` de PHP. El SMTP es configuración del hosting
  (`php.ini` / sendmail), no de GestGam. Prueba el envío con un solo email antes de usarlo.
- **Las invitaciones no envían email**: al invitar a un usuario la aplicación devuelve
  el enlace y el administrador lo comparte manualmente (email, WhatsApp, etc.).

## Cron diario (una sola línea, lo hace todo)

Programa en el cron del servidor:

```
php /ruta/a/GestGam/api.php cron
```

Ese comando ejecuta `cleanup()` (borra sesiones caducadas, intentos viejos, enlaces
de invitación caducados y archivos huérfanos), `auto_backup()` y las automatizaciones.

### La copia automática necesita su frase (GESTGAM_BACKUP_PASS)

`auto_backup()` cifra cada copia con una frase que **solo vive en el entorno del
cron**: si no está definida, el cron corre pero **NO hace copia** (solo deja un
aviso en el log del servidor, que nadie mira). Programa el cron así, con la
frase delante del comando:

```
GESTGAM_BACKUP_PASS='tu-frase-de-14-o-mas-caracteres' php /ruta/a/GestGam/api.php cron
```

- Mínimo 14 caracteres. Que no sea la contraseña de nadie ni esté escrita en
  ningún archivo del hosting (un `.htaccess` con `SetEnv` NO llega al cron).
- Se guardan las **14 copias más recientes** en `data/backups/` (fuera de
  `public_html`, junto a la base de datos) y se borran las viejas solas.
- Para restaurar una: Copias → Restaurar, con esa misma frase.
- Compruébalo: en Copias debe aparecer la copia automática.
  Ojo: esa comprobación ve el entorno del servidor web; el del cron puede ser
  distinto, así que si sale en rojo ahí pero tu cron tiene la frase puesta,
  la copia sí se está haciendo.
**No hace falta** ejecutar SQL a mano contra la base de datos (`DELETE FROM sessions…`):
la limpieza ya la hace `cleanup()`, y tocar el SQLite con SQL externo mientras la
aplicación corre es más arriesgado.
