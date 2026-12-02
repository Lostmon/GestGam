# BojosXtu GestGam 2.0 — MANIFIESTO (últimas versiones)

**Regla permanente: siempre se trabaja con las últimas versiones de los archivos.**
La sincronización a veces restaura archivos viejos y copias `*_1`, `*_2`…
Antes de editar ningún archivo, hay que comprobar sus marcadores de última versión.
Si un archivo no tiene sus marcadores, **no se edita encima**: se restaura primero
desde la copia `*_N` más alta (que es la más reciente) y se vuelve a comprobar.

## Cómo comprobarlo

- Con terminal: `php test_fases.php` (bloque VERSIONES).
- Sin terminal: abrir `verificar.php` en el navegador (comprueba fases y CSP).
- A mano: buscar en cada archivo los marcadores de la tabla de abajo.

## Marcadores de última versión (si falta uno, el archivo es viejo)

| Archivo | Debe contener |
|---|---|
| `api.php` | `subvenciones'=>['solicitadas'` · `function a_calendario` · `function is_clinical` · `function a_cuotas_generar` |
| `index.html` | `brand-logo` · `border-radius:12px` · `SCREENS.calendario=async()=>` · `function code39` · `data:image/png` · `Descargar` · `'Quitar'` |
| `install.php` | `img class="logo"` · `GESTGAM_SETUP_TOKEN` · `installed.lock` |
| `manual.html` | `<figure` · `23. Calendario` · `23. Calendari` · `subvenciones (solicitadas` · `INSTALACION.md` · `mismo estilo` · `img class="logo"` |
| `manual_ca.html` | `manual.html#ca` |
| `test_fases.php` | `Logo BojosXtu` · `Diseño visual` · `F6 manual tiene capturas` · `Bug3 tabla` · `Bug4 formulario` · `Deploy:` |
| `verificar.php` | `csp_line` · `img class="logo"` · `a_calendario` · `Descargar` · `'Quitar'` · `__GG_CLEAR__` · `mail_from` |
| `INSTALACION.md` | `Content-Security-Policy` · `install.token` · `copia de seguridad` · `mail_from` · `cleanup()` |
| `LEEME_2.0.txt` | `INSTALACION.md` · `verificar.php` |
| `ANALISIS_Y_ADOPCION.md` | `Logo de BojosXtu` · `Rediseño visual` · `Aviso CSP` · `Revisión externa` · `Correcciones al checklist` |

## Archivos que NO son de la versión definitiva (ignorar o borrar)

- `migrate_1x.php` — migración cancelada, no existe en 2.0.
- `GestGam-DEFINITIVO/` y `GestGam/` (versión 1.x) — carpetas viejas.
- Cualquier archivo `*_1`, `*_2`… — copias restauradas por la sincronización.

## Hashes SHA-256 (referencia, actualizados el 2 de diciembre de 2026)

| Archivo | SHA-256 (12 primeros) | Tamaño |
|---|---|---|
| `ANALISIS_Y_ADOPCION.md` | `1556b0b5f0a6` | 20914 bytes |
| `INSTALACION.md` | `9be07a3df192` | 13332 bytes |
| `LEEME_2.0.txt` | `cd69f756a8a2` | 2448 bytes |
| `api.php` | `bef49885e9c1` | 108620 bytes |
| `index.html` | `8d9b53a94a79` | 137093 bytes |
| `install.php` | `3d06e6c6543b` | 78460 bytes |
| `manual.html` | `f8c7e67d28bb` | 1031621 bytes |
| `manual_ca.html` | `5e8c6ef656dc` | 340 bytes |
| `test_fases.php` | `a480f1f82b6b` | 11199 bytes |
| `verificar.php` | `16065ec9c8a9` | 75260 bytes |
| `logo.png` | `db0b414581c3` | 49258 bytes |

> Tras cada cambio, hay que actualizar los hashes de esta tabla y las comprobaciones
> de `test_fases.php`. Los marcadores son la comprobación fiable; los hashes son referencia.
