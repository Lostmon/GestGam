# BojosXtu GestGam 2.0 — MANIFIESTO (últimas versiones)

**Regla permanente: siempre se trabaja con las últimas versiones de los archivos.**
La sincronización a veces restaura archivos viejos y copias `*_1`, `*_2`…
Antes de editar ningún archivo, hay que comprobar sus marcadores de última versión.
Si un archivo no tiene sus marcadores, **no se edita encima**: se restaura primero
desde la copia `*_N` más alta (que es la más reciente) y se vuelve a comprobar.

## Cómo comprobarlo

- Con terminal: `php -l api.php`.
- Sin terminal: la CI de GitHub corre `php -l`; la línea CSP sale con `php install.php csp`.
- A mano: buscar en cada archivo los marcadores de la tabla de abajo.

## Marcadores de última versión (si falta uno, el archivo es viejo)

| Archivo | Debe contener |
|---|---|
| `api.php` | `subvenciones'=>['solicitadas'` · `function a_calendario` · `function is_clinical` · `function a_cuotas_generar` · `proyectos'=>['l'=>'Proyectos'` · `Sincronizar ficha de voluntario` · `pick'=>'voluntarios'` · `'voluntario_id'=>$ref('Voluntario/a'` · `function sync_sesion_horas` · `case 'documentos'` · `'voluntarios'=>$refs('Voluntarios/as'` · `'entidad'=>$en('Vinculado a'` · `totp_last_step<?` · `AND token_hash=?` · `is_uploaded_file` · `Limpieza de huérfanos` · `Política RGPD por colección` · `project('socios',$r,$u)` · `asis_fechas` · `asis_status` · `Fecha de la sesión` · `grupo_dias` · `count($out)<1200` · `refs_scrub` · `gg_rec_cache` · `anonimizado@anonimizado.local` · `user_version=3` · `idx_records_col_id` · `a_migrar_datos` · `Cuota de archivos alcanzada` · `Solo puedes subir archivos a los grupos que coordinas` · `GG_VERSION='2.0.8'` · `function can(` · `regla_pasar_asistencia` · `uploads_uso` · `is_writable` · `pasar_asistencia` · `ver_economia` |
| `index.html` | `brand-logo` · `border-radius:12px` · `SCREENS.calendario=async()=>` · `function code39` · `data:image/png` · `Descargar` · `'Quitar'` · `function comboBox` · `actividadesBox` · `sociosBox` · `asistenciaGrupoBox` · `espaciosBox` · `emailForm` · `economiaBox` · `subvencionesBox` · `justificacionBox` · `documentosBox` · `voluntarioResumenBox` · `socioResumenBox` · `acompanamientoBox` · `buildIdPicker` · `mesSel` · `No hay sesiones de` · `Migrar datos fuera del webroot` · `data_en_webroot` · `confirma l'avís` · `v2.0.8` · `Migrar en Ajustes` · `S.user.data_en_webroot` · `GestGam 2.0.8 — 6 de diciembre` · `warn-box` · `withBusy` |
| `htaccess.txt` | `c965d98b6cce` | 1128 bytes | |
| `.htaccess` | `74054797e408` | 1020 bytes | Generado por install.php; copia corregida para el index.html actual |
| `install.php` | `img class="logo"` · `GESTGAM_SETUP_TOKEN` · `installed.lock` · `foreach(['index.html','manual.html']` |
| `manual.html` | `<figure` · `23. Calendario` · `23. Calendari` · `subvenciones (solicitadas` · `INSTALACION.md` · `mismo estilo` · `img class="logo"` · `25. Vinculaciones` · `estadísticas de altas y bajas` |
| `manual_ca.html` | `manual.html#ca` |
| `INSTALACION.md` | `Content-Security-Policy` · `install.token` · `copia de seguridad` · `mail_from` · `cleanup()` · `GESTGAM_BACKUP_PASS` |
| `LEEME_2.0.txt` | `INSTALACION.md` · `php -l api.php` |
| `DISCLAIMER.md` | `tal cual` · `sin garantías` · `BojosXtu` |
| `DISCLAIMER.md` | `17951e452c0b` | 2185 bytes |
| `PARA_ASOCIACIONES.md` | `e9e01003d80b` | 4099 bytes |
| `plantilla_socios.xlsx` | `fba41db3d228` | 6496 bytes |
| `README.md` | `GestGam 2.0` · `hosting compartido` · `php install.php csp` |
| `ANALISIS_Y_ADOPCION.md` | `Logo de BojosXtu` · `Rediseño visual` · `Aviso CSP` · `Revisión externa` · `Correcciones al checklist` |

## Archivos que NO son de la versión definitiva (ignorar o borrar)

- `migrate_1x.php` — migración cancelada, no existe en 2.0.
- `GestGam-DEFINITIVO/` y `GestGam/` (versión 1.x) — carpetas viejas.
- Cualquier archivo `*_1`, `*_2`… — copias restauradas por la sincronización.

## Hashes SHA-256 (referencia, actualizados el 6 de diciembre de 2026)

| Archivo | SHA-256 (12 primeros) | Tamaño |
|---|---|---|
| `DISCLAIMER.md` | `17951e452c0b` | 2185 bytes |
| `README.md` | `42dfcfac2c2e` | 6845 bytes |
| `ANALISIS_Y_ADOPCION.md` | `4fe5618f215d` | 31702 bytes |
| `INSTALACION.md` | `b6db5b7e16df` | 14464 bytes |
| `LEEME_2.0.txt` | `d502ab45f638` | 3692 bytes |
| `api.php` | `6e288bb0f7b4` | 197461 bytes |
| `index.html` | `eb36c0f03992` | 251815 bytes |
| `install.php` | `6dc8830556ec` | 135744 bytes |
| `manual.html` | `aa26ec5591e0` | 1067405 bytes |
| `manual_ca.html` | `5e8c6ef656dc` | 340 bytes |
| `logo.png` | `db0b414581c3` | 49258 bytes |

> Tras cada cambio, hay que actualizar los hashes de esta tabla. Los marcadores son la comprobación fiable; los hashes son referencia.

