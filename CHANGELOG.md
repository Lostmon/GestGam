# CHANGELOG — GestGam 2.0

## v2.0.0 — diciembre de 2026

Versión definitiva, revisión externa cerrada. Instalación limpia, SIN migración desde 1.x.

- Esquema dirigido por servidor, RBAC de campo y fila, 2FA TOTP, auditoría encadenada, backups AES-GCM.
- Rol `Junta` = rol de tareas (ve sus tareas asignadas; solo el Admin le asigna tareas).
- Sin `verificar.php` ni `test_fases.php` en el paquete: la verificación es `php -l` + CI + pruebas funcionales.
- Nuevos: `SECURITY.md`, `.gitignore`, CI en `.github/workflows/ci.yml`.
- Eliminado `migrate_1x.php` (la sincronización lo había restaurado; la decisión es no migrar).
- Eliminados `verificar.php` y `test_fases.php` del paquete (la verificación es `php -l` + CI).

### Hashes SHA-256 (12 primeros caracteres) de esta entrega
- `api.php`: `16027a16c196`
- `index.html`: `685537a819da`
- `install.php`: `2b6f7b5385e8`
- `manual.html`: `e52a99e5fc06`
- `README.md`: `081ba074810f`
- `INSTALACION.md`: `2c018af675cb`
- `MANIFIESTO.md`: `5eafd17c2725`
- `DISCLAIMER.md`: `17951e452c0b`
- `SECURITY.md`: `f656e6ab07df`
- `.gitignore`: `0b95be9b1c6a`
