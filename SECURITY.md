## Política de seguridad — GestGam 2.6.5

## Cómo reportar una vulnerabilidad

Usa **GitHub → Security → Report a vulnerability** (aviso privado) en el
repositorio. No publiques el fallo en issues ni en redes antes de que se
corrija. Describe cómo reproducirlo y qué datos podría exponer.

## Alcance

- `api.php` (autenticación, 2FA, RBAC, auditoría, backups, subida de archivos,
  importación/exportación DDE, plantillas y PDF, facturación VERI*FACTU,
  remesas SEPA y conciliación de recibos/facturas)
- `install.php`, `index.html`
- No entran en alcance: el hosting de quien despliega, su configuración de
  correo/cron ni los datos que cada asociación introduzca.

## Qué esperar

GestGam es software de pruebas, tal cual, sin soporte garantizado (ver `DISCLAIMER.md`). Los avisos se revisan cuando hay capacidad para ello;
no hay SLA ni recompensas. Si usas GestGam con datos reales, asumes su
mantenimiento: mantener PHP actualizado, revisar backups y aplicar los
parches que publiques tú o tu proveedor.

## Buenas prácticas al desplegar

- No subas nunca `gestgam_data/`, `app.key`, `install.token` ni `*.sqlite` a git ni a ningún sitio público (ver `.gitignore`).
- Guarda `gestgam.sqlite` + `app.key` juntos: sin la clave no se leen los
  secretos 2FA ni los snapshots.
- No rotes `app.key` sin plan: los snapshots pre-restore se cifran con ella
  y quedarían ilegibles.
- El certificado VERI*FACTU y su contraseña viven fuera de la app: la
  contraseña solo por variable de entorno
  `GESTGAM_VERIFACTU_CERT_PASS`, nunca en Ajustes ni en la base de datos.
- Borra `install.php` e `install.token` al terminar de instalar.
- La importación de usuarios (DDE) es solo Admin y exige confirmación de
  contraseña; las exportaciones enmascaran el IBAN.
