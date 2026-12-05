# CHANGELOG — GestGam 2.0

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

### Hashes SHA-256 (12 primeros caracteres) de esta entrega
- `api.php`: `c8993f4916d9`
- `index.html`: `665018c52402`
- `install.php`: `895f48b8691a`
- `manual.html`: `508bd28b67ea`
- `manual_ca.html`: `5e8c6ef656dc`
- `README.md`: `1825b62cbb0e`
- `INSTALACION.md`: `1537525a957f`
- `LEEME_2.0.txt`: `2dae87c5af55`
- `MANIFIESTO.md`: `004f242086a1`
- `ANALISIS_Y_ADOPCION.md`: `5d876f5351a6`
- `DISCLAIMER.md`: `17951e452c0b`
- `SECURITY.md`: `626593cd6539`
- `PARA_ASOCIACIONES.md`: `e9e01003d80b`
- `plantilla_socios.xlsx`: `fba41db3d228`
- `logo.png`: `db0b414581c3`
- `logo-bojosxtu.png`: `f4117105518f`
- `htaccess.txt`: `70d53629d25c`
