# GestGam 2.1.4 — Léeme

Gestión para asociaciones: socios, grupos, actividades, voluntarios, economía, proyectos y documentos. Monolito PHP + JS, cero dependencias, hosting compartido.

## Contenido del paquete

| Archivo | Qué es |
| --- | --- |
| `api.php` | Toda la lógica del servidor |
| `index.html` | Toda la aplicación (pantallas, estilos y PWA) |
| `install.php` | Instalador de un solo uso (borrar tras instalar) |
| `manual.html` | Manual completo en español y catalán, con chatbot |
| `htaccess.txt` | Cabeceras de seguridad: copiar como `.htaccess` |
| `logo.png` | Logo de la app, icono PWA y botón del menú |
| `icon-192.png` | Icono de la app (192×192) |
| `icon-512.png` | Icono de la app (512×512, también maskable) |
| `CHANGELOG.md` | Cambios por versión |
| `MANIFIESTO.md` | Principios del proyecto |
| `SHA256SUMS.txt` | Hashes para comprobar los archivos |

## Instalación limpia

1. Sube todos los archivos a la carpeta `GestGam/` del hosting (PHP 8.1 o superior, con SQLite, por HTTPS).
2. Crea un archivo `install.token` en esa carpeta con una clave aleatoria de al menos 16 caracteres (por FTP).
3. Abre `https://tu-dominio/GestGam/install.php` y sigue el instalador: crea la base de datos, la clave (`app.key`) y el primer administrador.
4. **Borra `install.php` e `install.token` del servidor.**

## Actualización desde una versión anterior

1. Sube los archivos nuevos encima de los viejos (sin borrar la carpeta de datos).
2. Incluye el `htaccess.txt` nuevo como `.htaccess`: desde la 2.1.2 el CSP ya no usa hashes, así que no hace falta regenerarlo al actualizar.
3. Si existe `install.php` en el servidor, bórralo: con la base ya creada, el instalador no debe quedar publicado.
4. Al abrir la app instalada, el service worker descarga solo la versión nueva.

## Comprobar los archivos

Desde un terminal, en la carpeta del paquete:

```
sha256sum -c SHA256SUMS.txt
```

Todos los archivos deben dar OK.

## Carpeta de datos

La carpeta de datos se cambia en la app, en **Ajustes → Carpeta de datos**. Debe vivir fuera de la web. Copia `gestgam.sqlite` y `app.key` juntos a la carpeta nueva (van en pareja) y luego cambia la ruta en Ajustes. Si la carpeta nueva no es usable, la app sigue funcionando con la anterior y muestra el motivo en Ajustes.

## Instalar como app (PWA)

- **Android (Chrome) y ordenador (Chrome/Edge):** botón **Instalar app** en la barra superior, cuando el navegador ofrece instalar.
- **iPhone (Safari):** Compartir → Añadir a pantalla de inicio.
- **Ordenador (Chrome/Edge):** icono de instalar en la barra de direcciones.

La cáscara se guarda para abrir sin red; los datos siempre viajan al servidor.

## Ayuda

El manual (`manual.html`) cubre cada pantalla y el chatbot responde cómo se hace cada cosa, en español y catalán.
