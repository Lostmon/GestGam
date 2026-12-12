# GestGam 2.3.0 — Auditoría y correcciones (2026-12-12)

Revisión en paralelo (backend, seguridad, frontend, integridad) sobre la base
2.3.0, más un refuerzo posterior de la restauración VERI*FACTU. Todo lo de
abajo está aplicado en esta carpeta; la versión sigue siendo 2.3.0.

## Errores corregidos (lo que rompía algo)

- **SEPA sin ruta (P1).** El frontend llamaba a `remesa_sepa` y `factura_sepa`
  pero `routes()` no las tenía: el botón daba 404. Añadidas.
- **Restaurar copia duplicaba números de factura (P0).** El regex de `seq`
  (`/^[a-z_0-9]{1,40}$/`) descartaba las claves `factura-AAAA-serie`, así que
  tras restaurar, `next_id()` repetía números. Ahora admite el guion.
- **Borrado de socio/grupo dejaba pertenencias huérfanas (P1).**
  `rec_delete()` llamaba a `pertenencias_finalizar()` DESPUÉS de `refs_scrub()`,
  que ya había anulado `socio_id`/`grupo_id`: no encontraba ninguna Activa.
  Ahora finaliza antes.
- **Editar un registro histórico fallaba con 422 (P1).** `build_data()`/`vfield()`
  rechazaban refs a registros en papelera aunque el cliente no los tocara.
  Ahora se aceptan cuando el valor no cambia; lo que el cliente cambia se
  valida de forma estricta.
- **Un update genérico borraba campos internos (P1).** `build_data()` solo
  conoce los campos de `schema()`, así que un guardado borraba
  `socios.sepa_primer_cobro` y `remesas.economia_id`/`fecha_cobro`. Se
  restauran desde el registro anterior.
- **Donativo que deja de estar Recibido (P1).** Conservaba `certificado=true`,
  así que `a_certificados_generar()` nunca lo reemitía. Ahora limpia
  `certificado`/`certificado_fecha`; el número queda reservado.
- **Borrar una remesa dejaba sus pagos huérfanos (P1).** Los pagos quedaban
  Pendiente con `remesa_id` a una remesa en papelera, sin poder re-remesarse.
  Ahora se libera `remesa_id` y se registra como `ref_clear` (reversible).
- **`hook()` tenía dos `case 'tareas'` y dos `case 'lista_espera'` (P1).**
  El segundo de cada uno era inalcanzable. Fusionados: la regla de
  auto-asignación y el anti-duplicado de email en lista de espera ahora sí
  se ejecutan.
- **Factura pagada (P2).** La protección solo cubría importe/cuenta; ahora
  también estado y fecha.
- **Factura sincronizada sin versión (P1).**
  `factura_sincronizar_movimiento()` escribía la factura sin
  `version=version+1`/`updated_at` en la rama de creación del movimiento.
- **Borrado físico en `a_remesa_devolver` (P1).** El movimiento económico se
  borraba con `DELETE FROM records`. Ahora es borrado lógico (papelera).

## Seguridad

- **Restauración VERI*FACTU (P1, reforzada).** La restauración de las 8
  tablas VERI*FACTU usaba SQL dinámico con columnas tomadas del JSON de la
  copia y sin validar valores. Ahora pasa por `restore_fila()`: columna
  contra `PRAGMA table_info`, identificador entrecomillado y valor validado
  contra el tipo real de la columna (INTEGER/REAL/TEXT/BLOB, NULL solo si
  la columna lo admite, escalares solo, booleanos JSON normalizados).
  Lo mismo para `a_file` (mime con lista blanca) y el `mime` de ficheros
  al restaurar.
- **`a_informe` y `a_grupo_horas` (P1).** Junta recibía el desglose por
  persona (`por_persona` con emails y horas). Junta ahora recibe solo
  agregados; el desglose por persona de `a_grupo_horas` solo lo ven
  Admin/Editor o el coordinador del grupo.
- **Login sin oráculo (P2).** Cuenta no activa devolvía un 403 distinto
  tras contraseña correcta. Ahora es el mismo 401 genérico.
- **POST sin Origin ni Referer (P2).** `origin_ok()` aceptaba POST sin
  ninguno (CSRF de login). Ahora se rechaza. Nota: clientes no-navegador
  (curl) deben enviar `-H "Origin: https://tu-dominio"`.
- **Auditoría.** `a_factura_recalcular`, `a_2fa_setup`, `a_logout` y
  `a_session_revoke` ahora escriben en `audit` (recalcular y 2FA además
  dentro de transacción).

## Integridad / cascada

- `refs_scrub()` ahora incluye `facturas → factura_lineas`,
  `proyectos → fases` y `subvenciones → subv_partidas` (antes quedaban
  huérfanas tras borrar el padre).
- `install.php`: versión 2.1.8 → 2.3.0 (tres sitios), `$rules` alineado con
  `htaccess.txt` (bloque no-store para `index.html`/`api.php`) y límite de
  5 intentos / 15 min para la clave de instalación.
- `index.html`: el botón «Forzar recarga limpia» ahora espera a que
  terminen `unregister()` y `caches.delete()` (antes navegaba antes de
  que terminaran); dos textos SEPA pasan por `t()` con su entrada en
  el diccionario catalán.

## No se cambió (decisión documentada)

- Las rutas sin UI (`grupo_horas`, `grupo_inscribir`, `grupo_admitir_espera`,
  `iban_ver`, `verifactu_*`) se mantienen como superficie de API; se
  corrigió su autorización, no se les hizo UI.
- Sin bloqueo de sesión por IP/UA: en móvil la IP cambia a menudo y
  generaría falsos positivos. La sesión ya es token aleatorio, httponly,
  SameSite=Strict y con caducidad.
- `chat_test` sigue usando `new Function` pero solo con token de admin y
  sin acceso a datos (es un sandbox de pruebas, no una vía de ejecución).
- El `last_login`/re-hash de login y el `last_seen` de `auth()` siguen
  fuera de transacción: no hay corrupción, solo una posible escritura
  perdida en carrera, sin efecto visible.

## Verificación

- Funciones parcheadas extraen limpias (balance de llaves de `api.php` = 0).
- `SHA256SUMS.txt` regenerado; solo cambian `api.php`, `index.html` e
  `install.php` respecto a la base 2.3.0.
- Checklist manual pendiente: login + 2FA, SEPA (remesa y factura),
  restaurar una copia 2.3.0, borrar/restaurar socio y remesa, informe
  como Junta, forzar recarga limpia, instalar desde cero.
