## 2.3.1 — Caché del service worker (2026-12-12)

`GG_VERSION` 2.3.0 → 2.3.1 (`api.php`): el service worker usa la caché `gestgam-2.3.1` y al activarse borra las `gestgam-*` viejas, así que ningún navegador sigue sirviendo el `index.html` viejo. `?ggv=`, aviso de arranque y textos de versión en `index.html` suben a 2.3.1. Verificado: las 75 rutas de `api.php` apuntan a funciones que existen (las 7 de remesas/SEPA incluidas); las 65 llamadas `api('…')` del frontend resuelven; `chat_test.php` responde 404 sin `GESTGAM_TESTS=1`. Pendiente al desplegar: entrar y salir de sesión en Chrome, Firefox y Safari (rechazo de POST sin Origin ni Referer).

## 2.3.1 — en desarrollo (sin cerrar, candidata a estable)

### P1 de la auditoría 2.3.1 (antes del commit)

- `a_remesa_crear()`: la selección de pagos y el cálculo del total se hacen dentro de la transacción (`BEGIN IMMEDIATE`); el total y el contador son los de los recibos realmente asignados.
- SEPA idempotente: `a_remesa_sepa()` / `a_factura_sepa()` guardan el identificador de generación (`sepa_msgid`) y no regeneran sin `regenerar=1`; el botón pasa a «Regenerar XML SEPA» cuando ya existe fichero.
- `vf_dump_tablas()`: si una tabla VeriFactu existe y no se puede leer, la copia se cancela y se audita el error (ya no se sustituye por tabla vacía).
- `a_informe_categoria()`: Junta ya no recibe listados por persona (socios, voluntarios, acompañamientos); solo agregados.
- `a_remesa_cobrar()`: exige remesa Enviada con fichero SEPA, salvo cobro manual explícito (`manual=1`, auditado).
- Docs: `install.php` 2.1.8 → 2.3.1; manual: el enlace de restablecimiento caduca en 1 hora (no 72); «Versión definitiva» → «Versión 2.3.1»; la 2.3.0 queda cerrada.

### Auditoría del commit 67309ac (máquina de estados SEPA, regeneración tras envío, MsgId 64 bits)

- Máquina de estados de remesa: Preparada → Generada → Enviada → Cobrada → Devuelta, y Anulada desde Preparada/Generada/Enviada. Crear deja la remesa Preparada (antes Pendiente). Generar deja la remesa Generada, no Enviada. Marcar como enviada es la transición a Enviada. Los estados antiguos se normalizan al leer (Pendiente sin fichero → Preparada; con fichero → Generada; con historial, manda la última generación).
- Regeneración tras el envío bloqueada: si la última generación ya está marcada como enviada, regenerar está bloqueado. Solo como operación excepcional con el motivo (cancelación bancaria, incidencia, etc.), que queda registrado en la remesa (`sepa_incidencias`) y en la auditoría. Lo mismo para facturas.
- Cobrar exige Enviada + última generación marcada como enviada, salvo cobro manual explícito.
- El estado de una remesa ya no se puede cambiar directamente (el botón Enviada por `patch` del detalle desaparece; `rec_write` rechaza cambios directos de estado en remesas). Las acciones del detalle usan la máquina de estados.
- `MsgId` con 8 bytes aleatorios (64 bits) en lugar de 4. Se mantiene la validación de longitud (≤ 35). El comentario ya no afirma unicidad matemática.
- Docs: manual §32 y chatbot (estados, regeneración) actualizados.

### Auditoría del commit 2bbe9ab (MsgId único, fichero versionado, historial SEPA)

- `MsgId` único por generación: lleva la generación y 4 bytes aleatorios (`GG-R1-G2-a1b2c3d4`). Dos generaciones nunca comparten `MsgId`, ni en el mismo segundo ni tras restaurar una copia de seguridad. Se mantiene la validación de longitud (≤ 35).
- Nombre de fichero versionado: `sepa-remesa-1-G2-2026-12-12.xml` (la generación 1 no lleva sufijo, como en los identificadores). Dos generaciones del mismo día ya no se llaman igual.
- Historial de generaciones: cada remesa/factura guarda su historial (número, fecha, usuario, `MsgId`, fichero, SHA-256 y estado: generado, enviado o sustituido). La anterior queda sustituida al generar una nueva; la enviada se conserva como enviada. Panel Historial en Economía → SEPA y botón Marcar como enviado.
- Docs: manual §32 y chatbot (historial) actualizados.

### Auditoría del commit 90f7a97 (regeneración SEPA, importación tipo_deudor)

- Política de regeneración SEPA: cada regeneración explícita es una presentación NUEVA con identificadores distintos (generación 1, 2, 3…: `R1`, `R1-G2`…). El frontend pide confirmación antes de regenerar y avisa de que solo se debe subir al banco el último fichero. Un fichero generado antes de este cambio cuenta como generación 1, así que su regeneración es la 2.
- Importación CSV de socios: admite `tipo_deudor` (Persona/Empresa, Persona por defecto, normaliza mayúsculas). Un valor distinto lo rechaza la validación del esquema.
- Migración: los socios que ya tenían mandato B2B quedan bloqueados hasta que se clasifiquen como Empresa (Tipo de deudor). Documentado en el LEEME y en el manual §32.
- Docs: manual §32, chatbot (regeneración) y LEEME actualizados.

### Auditoría del commit f8f31a6 (identificadores SEPA, B2B solo para empresas)

- Identificadores SEPA independientes por nivel: `PmtInfId`, `InstrId` y `EndToEndId` se construyen desde la base (`R1` / `F7`), no desde el `MsgId`, para que nunca desborden el límite de 35 caracteres por la longitud del `MsgId`. Se validan antes de construir el XML (además del validador de salida).
- B2B solo para empresas: los socios tienen `Tipo de deudor` (Persona/Empresa, por defecto Persona) y el campo DNI admite CIF (`DNI/NIE/CIF`). Un mandato B2B en un socio Persona se bloquea al guardar y al generar el fichero SEPA.
- Docs: manual §32 y chatbot actualizados (B2B y tipos de deudor).

### Auditoría del commit 3d9a7ce (fecha de cobro SEPA, CORE/B2B, migración VERI*FACTU, LEEME)

- `a_factura_sepa()`: la fecha de cobro es la que elige el usuario junto al botón (`fecha_cobro`, hoy por defecto), validada (no pasada, no anterior a la emisión) y guardada en `sepa_fecha_cobro`. Antes usaba la fecha de emisión de la factura y una factura emitida hace días no podía generar su XML.
- Mandatos B2B: `sepa_preparar_deudor()` devuelve el `mandato_tipo` (CORE/B2B, validado); `sepa_pain008()` agrupa por esquema y secuencia (un PmtInf por combinación) con `LclInstrm` CORE o B2B. Antes todos los adeudos salían como CORE. Los `MsgId` pasan a `GG-R…` / `GG-F…` para que los identificadores quepan en 35 caracteres con el sufijo de esquema.
- `db()`: la migración fiscal ya no se traga el error en silencio; lo registra (`error_log` + `VF_MIGRATION_ERROR`) y `vf_esquema_ok()` bloquea las operaciones VERI*FACTU hasta que la migración se complete.
- LEEME: eliminado el bloque rancio que decía que el JS estaba en `app.js`; la instrucción de despliegue queda única y con la versión 2.3.1.
- Docs: manual §32 y chatbot actualizados (fecha de cobro de facturas SEPA).

### Validación del XML SEPA (pain.008.001.02)

- `a_remesa_sepa()` / `a_factura_sepa()` ya pasan `primer` a los adeudos: el primer cobro de un mandato se emite como FRST (antes todos salían como RCUR).
- `sepa_pain008()` rechaza generar XML inválido: nombre o mandato que se sanea a vacío, importe no positivo, IBAN/BIC no válidos, fecha de cobro en el pasado, mandato firmado en el futuro. El concepto que se sanea a vacío pasa a «CUOTA».
- `sepa_validar_pain008()` reescrito: estructura y orden de elementos, totales de cabecera y por PmtInf, IBAN/BIC, importes, longitudes, fechas, duplicados y juego de caracteres SEPA.
- Validado contra las reglas de pain.008.001.02 y del rulebook SEPA con 11 casos + 7 manipulaciones. Pendiente: validador del banco y XSD oficial (sin internet en el entorno de desarrollo).

## 2.3.0 — cerrada (ver 2.3.1)

Versión de trabajo abierta tras la 2.1.9. Cerrada con la 2.3.1.

### 2.3.0 — Seguridad: SEPA, IBAN cifrado, restablecer contraseña, certificados, estadísticas Junta, botón sin inline, caché desde GG_VERSION

**SEPA y acentos (`api.php`, `sepa_txt()`).** Nueva `sepa_txt(string $s,int $max)`: mayúsculas, ñ→N, ç→C, vocales con tilde/diéresis a su letra base (catalán incluido: à è é í ï ò ó ú ü, l·l→L-L), solo el juego SEPA (A–Z, 0–9, / - ? : ( ) . , ' + espacio), espacios colapsados y recorte a `$max`. Se aplica en todos los textos del XML (`sepa_pain008`: nombres 70, mandato/id acreedor 35, concepto 140) y en el escape XML (`ENT_XML1`).

**`chat_test.php`.** Sin `GESTGAM_TESTS=1` responde 404 y termina. No se sube a producción (aviso en `LEEME_2.3.0.txt`).

**Restablecer contraseña (`a_request_password_reset`).** Límite por email: máx. 3 solicitudes/hora (`pwdreset`/`em:`), además del de IP. No se emite token nuevo si el de restablecimiento tiene menos de 15 min de vida. El enlace caduca en 1 h (`new_token($uid,1)`; las invitaciones siguen en 72 h). Retardo mínimo constante de 600 ms para igualar tiempos. Si faltan `mail_from` o `app_url`, se audita `reset_no_enviado` con el motivo. La respuesta pública sigue siendo siempre la misma.

**IBAN.** Validación mod 97 al guardar (socios, proveedores, cuentas). Cifrado en reposo con `enc()` y prefijo `ENC:`; se descifra solo al usarlo (remesa, XML, ficha vía `iban_ver`). En listados y exportaciones, enmascarado (••••1234). Ver el completo exige Admin/Editor y audita `iban_visto` (solo el id). Migración idempotente `iban_migrar()` al guardar y en el cron: cifra los IBAN en texto plano sin perder datos (los inválidos se dejan tal cual).

**Certificados de donativo.** `certificado` y `certificado_fecha` en el esquema y en `ro` (solo lectura: `build_data` ya no los borra). Número correlativo por año sin huecos con `next_id('cert'.$anio)` dentro de `tx()` (ya no el id del registro).

**`a_estadisticas`.** Junta ve solo cifras agregadas: los tops salen sin nombres de socios ni de voluntarios. Admin y Editor siguen viendo el detalle.

**`index.html`.** El botón «Forzar recarga limpia» ya no lleva `onclick` ni `style` inline: `id="gg-force-reload"`, estilo en el `<style>` y `addEventListener` desde el script.

**Caché del service worker.** El nombre se construye a partir de `GG_VERSION` (`SW_JS_HEAD.GG_VERSION.SW_JS_TAIL`): ya no hay versión duplicada en el SW.

### 2.3.0 — Chatbot: precisión (cobertura, ranking y «Ninguna de estas»)

**Problema.** El bot respondía por coincidencia parcial: una pregunta de un tema acababa en la respuesta de otro («Cómo veo las estadísticas» → «Cómo crear un espacio»), y los sinónimos genéricos (`factura → economía/proveedor`, `ver → estadística`) contaminaban el ranking.

**Guarda de cobertura (`chatCover`).** Solo se responde directo si cada palabra con contenido de la pregunta aparece en el documento candidato. Palabras genéricas que ya no cuentan para cubrir: `quiero`, `puedo`, `veo`, `ver`, `hago`, `hacer`, `gestiono`, `doy`, `meto`, `dónde`, `quién`, `cuándo`, etc. Si la pregunta no tiene ninguna palabra con contenido, no hay cobertura.

**Ranking en dos niveles.** Los candidatos se ordenan por `kWords` (palabras de la pregunta que coinciden con las `k` de la entrada), luego por `kWordsNZ` (lo mismo sin genéricas) y luego por puntuación. Solo se ofrece elección cuando los dos primeros empatan en los dos niveles y en puntuación.

**Sinónimos envenenados eliminados** de `CHAT_SYN` (en los dos idiomas): `factura → economía/proveedor`, `ver → estadística`, `listado → informe`.

**Conocimiento nuevo y `k` ampliadas** (en castellano y catalán): crear un proveedor, generar un certificado, justificar una subvención; `añadir/afegir` en socio y voluntario; `configurar` en ajustes; `deben/deuda` y `deuen/deute` en vencimientos. **Rutas nuevas:** `certificados`, `c/proveedores`, `c/remesas`, `c/pertenencias`, `c/ideas`.

**Botón «Ninguna de estas» / «Cap d’aquestes»** en toda elección: desactiva las opciones y muestra el mensaje de no encontrado.

**Pruebas.** `chat_test.php` ejecuta un corpus de 90 preguntas (castellano y catalán, con erratas, sinónimos, ambigüedades y preguntas por rol) y comprueba que `CHAT_COMO`, `CHAT_ROLES`, `CHAT_ROUTES` y `CHAT_SYN` son idénticos en `index.html` y `manual.html`. Resultado: 90/90, sin deriva.


### 2.3.0 — Correcciones auditoría (P0/P1/P2)

**P0 — Factura emitida y registro fiscal, una sola transacción.** En `rec_write()` ya no hay `try/catch` alrededor de la generación fiscal: `rec_write` corre dentro de `tx()` y la generación usa el mismo `tx()` reentrante, así que si el registro fiscal no se puede generar, la excepción sube, el `tx` exterior hace ROLLBACK y la factura NO queda guardada. Antes, el error se tragaba y la factura quedaba emitida sin registro.

**P1 — Devolución de remesa SEPA.** Nueva acción `remesa_devolver` (botón «Marcar devuelta» en remesas cobradas): los recibos vuelven a Pendiente sin remesa (si conservaran la `remesa_id`, `a_remesa_crear` los ignoraría para siempre), se borra el movimiento de ingreso del cobro (con constancia en auditoría) y el flag `sepa_primer_cobro` se revierte si el mandato ya no tiene ningún cobro confirmado. La remesa queda en estado nuevo `Devuelta` (cerrado). `a_remesa_cobrar` ahora guarda `economia_id` y `fecha_cobro` en la remesa para que la devolución revierta exactamente ese movimiento.

**P1 — Tesorería.** La previsión ya suma facturas en estado `Vencida` además de `Pendiente`, tanto a cobrar (emitidas) como a pagar (recibidas). Antes las vencidas desaparecían de la previsión.

**P0b — Pantalla SEPA: faltaba un `)` en cada tabla.** En `SCREENS.sepa`, cada tabla ternaria cerraba el `div.twrap` con un `)` de menos: el `script` entero no parseaba y la app se quedaba en «Cargando…». Corregido añadiendo el cierre que faltaba en las dos tablas (remesas y facturas). Este era el «Cargando…» real de la 2.3.0.

**P2 — Despliegue.** El LEEME tenía dos bloques contradictorios sobre `app.js` (uno decía que el JS estaba en `app.js`); se eliminó el rancio. El CHANGELOG aclaraba ya que el JS va inline, pero una línea histórica decía «Corregido en `app.js`» sin contexto: ahora dice que era entonces y que hoy va inline en `index.html`. Despliegue: subir `index.html`, `api.php` y `.htaccess` de la 2.3.0 (no existe `app.js`).

### 2.3.0 — VERI*FACTU: XML RegFactu

Ya se genera el XML de cada registro fiscal. `SistemaFacturacion` con `Cabecera` (obligado, `TipoComunicacion` A0) y un `RegistroFactura`: `RegistroAlta` (emisor, serie, fecha, tipo F1/F2, clave régimen 01, descripción, destinatario si es F1, desglose IVA, cuota, total, encadenamiento, sistema informático, fecha-hora, `TipoHuella` 01 y huella) o `RegistroAnulacion` (datos de la factura anulada + encadenamiento). El encadenamiento es `PrimerRegistro` S en el primero y `RegistroAnterior` (emisor, serie, fecha, huella) en los siguientes. El XML se guarda en `verifactu_records.xml_payload` al crear el registro; los registros antiguos (sin XML) se regeneran al vuelo al pedirlos, sin reescribir nada (los registros fiscales son solo de añadir).

Nueva acción `verifactu_xml` (Admin, GET): `?action=verifactu_xml&id=123` o `?action=verifactu_xml&factura_id=45&tipo=alta|anulacion`. Devuelve el XML y el nombre de fichero `verifactu-alta-45.xml`. `verifactu_registros` ahora indica `xml: true/false` por registro.

Pendiente: envío a AEAT (la cola sigue en `pending`), QR fiscal, rectificativas y pantalla de administración. Antes de usar en producción, validar el XML contra el XSD de AEAT en el entorno de pruebas.

### 2.3.0 — monolito restaurado (app.js reintegrado en index.html)

Decisión del usuario: GestGam es un monolito. El JavaScript vuelve a ir INLINE en `index.html`; no existe `app.js` como archivo separado. El intento de separarlo (para resistir un CSP sin `'unsafe-inline'`) se revierte: la contrapartida es que el `.htaccess` del servidor DEBE ser el de la 2.3.0, con `script-src 'self' 'unsafe-inline'`, porque sin `'unsafe-inline'` el navegador bloquea el script inline y la app se queda en «Cargando…» sin error visible. La corrección del paréntesis de SEPA se mantiene (iba en el JS, ahora inline).

### 2.3.0 — corrección «se queda en Cargando» (causa real encontrada)

**Causa real: error de sintaxis en el JavaScript.** En la pantalla SEPA, las dos tablas (remesas y facturas pendientes) tenían un `)` de menos al cerrar el `div` de la tabla dentro del ternario. Al faltar ese paréntesis, el navegador no podía ni siquiera parsear el script: no corría `boot()`, ni el vigilante de arranque, ni el botón de recarga. La página se quedaba en «Cargando…» para siempre, sin tarjeta de error, porque el código que debía mostrar el error tampoco llegaba a ejecutarse. Corregido en el JavaScript (entonces en `app.js`, hoy inline en `index.html`; un `)` en cada tabla) y verificado con `node --check` sobre todo el archivo.

**Monolito.** El JavaScript va INLINE en `index.html` (no hay `app.js` separado). El service worker sube a caché `gestgam-2.3.0` (borra la vieja al activarse). El `.htaccess` del servidor DEBE ser el de la 2.3.0, con `'unsafe-inline'`. Para aplicar la corrección hay que subir `index.html`, `api.php` y `.htaccess` de la 2.3.0 y borrar los datos del sitio en el navegador.

### Auditoría 2.3.0 — correcciones aplicadas

**P0 Copias: las tablas fiscales ya entran en la copia.** `dump_payload()` volaba `records`, `seq`, `settings` y `users`, pero no `verifactu_*`: una restauración recuperaba facturas y ajustes y perdía el historial fiscal. Ahora la copia (formato v3) incluye las 8 tablas fiscales; la restauración las repone, recrea los triggers de solo-añadir y **verifica la cadena** de cada obligado (huellas + puntero de cadena): si la copia trae una cadena rota, la restauración se cancela con rollback. Las copias v2 antiguas se restauran como antes (sus tablas fiscales se tratan como vacías). Además, la restauración ya no pierde el interruptor `verifactu_enabled`.

**P0 Mandatos SEPA: GestGam ya no inventa mandatos.** `sepa_preparar_deudor()` generaba una referencia `M-id-mes` y la fecha de hoy cuando faltaban. Una referencia creada automáticamente no acredita que exista un mandato firmado. Ahora, si falta la referencia o la fecha de firma, la generación del fichero falla con un mensaje claro: hay que registrar en la ficha del socio la referencia y la fecha de firma del mandato firmado (campos que ya son editables en la ficha).

**P0 Secuencia SEPA: FRST/RCUR por mandato.** El XML fijaba `SeqTp` en `RCUR` para todos los recibos. Ahora cada fichero lleva un `PmtInf` por secuencia: el primer adeudo de cada mandato va como `FRST` y los siguientes como `RCUR`. El socio marca su primer cobro real al cobrar la remesa o al pagarse una factura con fichero SEPA; generar el fichero no cambia la secuencia.

**P0 Validación del XML SEPA.** Cada `pain.008` generado pasa una validación estructural (XML bien formado, GrpHdr, NbOfTxs, CtrlSum, mandato y fecha de firma en cada adeudo, SeqTp válido). No hay validación contra el XSD (no hay fichero XSD disponible sin conexión) ni prueba de aceptación con el banco: **pendiente de probar con el banco antes de usar recibos reales**. El BIC sigue siendo opcional (norma SEPA: basta el IBAN).

**P1 `case 'socios'` duplicado en `hook()`.** Había dos bloques `case 'socios'` en el mismo `switch`: el primero terminaba con `break`, así que el segundo (validación de IBAN y BIC al guardar la ficha) nunca se ejecutaba. Ahora la validación está en el primer bloque y el segundo se eliminó. El generador SEPA ya volvía a comprobar el IBAN al preparar el adeudo, así que no aceptaba IBAN inválidos; lo que no funcionaba era la validación al guardar la ficha.

**P1 Registro fiscal automático.** Emitir una factura emitida (crear la factura con VERI*FACTU activado) genera su registro fiscal automáticamente. Si VERI*FACTU está desactivado o no hay obligado configurado, la factura se crea igual y el fallo queda en auditoría; el registro se puede generar a mano. Las facturas anteriores a esta corrección siguen generándose a mano.

**Pendiente (no incluido).** Envío efectivo a la AEAT y tratamiento de respuestas; facturas rectificativas (R1–R5); XML fiscal completo y QR en factura; conciliación bancaria y adeudos devueltos; validación XSD y prueba bancaria; pruebas de migración desde 2.1.9. No se activa VERI*FACTU en producción hasta resolver los P0, y los P0 de esta lista ya están resueltos salvo la prueba bancaria.

### Corrección «se queda en Cargando…» (la que dejaba la app bloqueada)

**Causa real: error de sintaxis, no el CSP.** El `<script>` del Index tenía un error de sintaxis en las dos tablas SEPA (remesas y facturas emitidas): faltaba un paréntesis de cierre al final de cada tabla. Cuando un bloque `<script>` tiene un error de sintaxis, el navegador no ejecuta nada de él: ni el arranque, ni el vigilante de 12 segundos. Por eso la app se quedaba en «Cargando…» para siempre, y el botón de recarga limpia sí funcionaba (es un `onclick` aparte, fuera de ese bloque).

**Reparación.** Las dos tablas se construyen ahora con una función auxiliar (`tablaSEPA`), sin la expresión gigante anidada. Todo el script verificado con `node --check`: 0 errores.

**El CSP no cambió.** Es exactamente el mismo que el de la 2.1.7 (`script-src 'self' 'unsafe-inline'`, etc.). Lo que sí cambió en el `.htaccess`: `index.html` y `api.php` con `no-store, no-cache`, para que ni el navegador ni el proxy guarden copias viejas.

**Service worker.** La caché se llamaba `gestgam-2.1.8` desde la 2.1.8: al instalarse el worker nuevo, descargaba el Index pasando por el worker viejo, que lo servía desde su caché, y la app quedaba en bucle en la copia vieja. Ahora la caché es `gestgam-2.3.0` (la activación borra las cachés viejas) y la instalación usa cache-busting (`?ggv=2.3.0` + `no-store`).

**Pantalla de carga.** El mensaje muestra la versión (2.3.0) para saber de un vistazo si el navegador sirve la copia nueva o la vieja, y lleva un botón «Forzar recarga limpia» que anula el service worker, borra sus cachés y recarga.

### SEPA integrado con la facturación

**Pantalla SEPA (Economía → SEPA).** Datos del acreedor (se configuran en Ajustes: identificador, nombre, IBAN, BIC), remesas pendientes de fichero y facturas emitidas pendientes de adeudo individual.

**Fichero SEPA.** Botón «Descargar XML SEPA» por remesa y por factura: genera el adeudo directo SEPA (pain.008.001.02) para subir al banco. Al cobrar la remesa, GestGam marca las cuotas como pagadas y crea el movimiento en Economía.

**Requisitos por socio.** Solo entran en remesa los socios con IBAN válido, autorización de domiciliación y referencia de mandato (se crea sola si falta).

### VERI*FACTU

**Registro de facturación.** Alta y anulación de registros con cadena de hash encadenada, firma y verificación de la cadena. Acciones `verifactu_alta`, `verifactu_anulacion`, `verifactu_registros`, `verifactu_verificar`, `verifactu_generar` y `verifactu_evento`.

**Activable desde Ajustes.** VERI*FACTU se puede activar y desactivar desde Ajustes (`verifactu_enabled`), con entorno (`verifactu_entorno`) y modo (`verifactu_modo`). Datos del emisor: NIF y nombre (`verifactu_nif`, `verifactu_nombre`).

**Pendiente.** Fase 4: auditoría de integridad/referencias, corrección de errores y optimización del código. Fases 5–7 (XML/envío AEAT, QR en la factura, pantalla de administración) solo si se confirman.

### Manual y notas

Manual actualizado (corrección del «se queda en Cargando…» documentada) y LEEME_2.3.0.txt con las notas de la versión. Los iconos (`icon-192.png`, `icon-512.png`, `logo.png`) siguen en el host, en la misma carpeta que el Index: no van en el paquete.

---

## 2.1.8 — en desarrollo (sin cerrar)

Versión de trabajo abierta tras publicar la 2.1.7. No se cierra hasta decirlo.

### ERP Fase 4 — Justificación de subvenciones y certificados de donación

**Partidas de justificación.** Nueva colección con subvención, concepto, importe previsto e importe justificado. Pestaña «Partidas de justificación» en la ficha de la subvención: totales, porcentaje justificado, pendiente de justificar y días para el límite.

**Gastos vinculados.** El movimiento de Economía puede indicar su partida de subvención. Los gastos confirmados vinculados se muestran en la pestaña para comparar lo justificado con lo gastado.

**Justificación.** Nueva pantalla (Economía → Justificación): subvenciones pendientes con límite, días restantes, concedido, justificado, pendiente y porcentaje; justificadas aparte.

**Transiciones.** Botones Concedida (desde Solicitada) y Justificada (desde Concedida) en la ficha de la subvención.

**Certificados.** Nueva pantalla (Economía → Certificados): por año, genera los certificados pendientes de todos los donativos recibidos (marca, fecha y número CERT-año-id), imprime el certificado de un donativo y el certificado anual por donante con el total y el desglose. Manual actualizado (sección 12 quinquies, en español y catalán).

### ERP Fase 3 — Cobros, recibos, domiciliación y morosos

**Recibos.** Botón Recibo en los pagos Pagados: vista imprimible con número de recibo (R-año-id), socio, concepto, importe, fecha de pago y método.

**Domiciliación.** Ficha del socio con IBAN y Autoriza domiciliación. Solo entran en remesa las cuotas pendientes con método Domiciliación de socios con IBAN y autorización.

**Remesas.** Nueva colección con fecha, cuenta destino, estado y total. Botón Nueva remesa en la lista: agrupa las cuotas pendientes por domiciliación. Pestaña «Recibos de la remesa» en la ficha. Botones Enviada, Marcar cobrada (marca los recibos como Pagados y crea un ingreso en Economía por el total) y Anular (desvincula los recibos).

**Morosos.** Nueva pantalla (Economía → Morosos): cuotas vencidas y facturas vencidas con días de vencimiento y total, botones Cobrado/Pagada y Avisar (correo al socio).

**Vencimientos.** Las cuotas generadas vencen el 31 de marzo de su año. Los pagos tienen vencimiento y remesa (solo lectura). Las facturas Pendientes pueden marcarse como Vencidas. Manual actualizado (sección 12 quater, en español y catalán).

### ERP Fase 2 — Tesorería

**Cuentas.** Nueva colección con nombre, tipo (Banco/Caja/Otro), banco, IBAN, saldo inicial y activa. Solo Admin/Editor crean y editan; solo Admin borra.

**Tesorería.** Nueva pantalla (Economía → Tesorería): saldos por cuenta calculados en vivo desde los movimientos confirmados de Economía (saldo inicial + ingresos − gastos), previsión (a cobrar: cuotas + facturas emitidas + donativos pendientes; a pagar: facturas recibidas pendientes; saldo previsto) y movimientos por cuenta (con «Sin cuenta» aparte).

**Ficha de la cuenta.** Pestaña «Movimientos de la cuenta» con su saldo actual.

**Economía.** El movimiento puede indicar su cuenta (campo Cuenta). Solo cuentan en el saldo los movimientos con cuenta asignada. Manual actualizado (sección 12 ter, en español y catalán).

### ERP Fase 1 — Facturación y Proveedores

**Proveedores.** Nueva colección con nombre, CIF/NIF, contacto, teléfono, email, dirección e IBAN. Solo Admin/Editor crean y editan; solo Admin borra.

**Facturas.** Nueva colección con tipo Emitida/Recibida, serie, número, fechas, proveedor o cliente (socio o nombre+DNI), concepto, base, % IVA, cuota IVA, total, estado y enlace a movimiento económico. Numeración automática y correlativa por serie y año (A-1, A-2…); el número no es editable. El IVA y el total se calculan solos; si la factura tiene líneas, la base es la suma de las líneas. La factura recibida exige proveedor; la emitida exige cliente.

**Líneas de factura.** Nueva colección con descripción, cantidad, precio e importe calculado. Se gestionan en la pestaña «Líneas de factura» dentro de la ficha de la factura; borrar una línea recalcula la factura.

**Lista de facturas.** Botones Pagada, Anular, Recalcular e Imprimir (vista imprimible con líneas y totales, con aviso de revisar con gestoría).

**Economía.** El movimiento puede ligarse a una factura (campo Factura). Manual actualizado (sección 12 bis, en español y catalán).

### Fase 1 — Actividades y grupos integral

**Historial de asistencia (revisión, prioridad alta).** La asistencia pasada se conserva y se consulta aunque la persona haya salido del grupo o esté de baja: la lista de cada sesión incluye a los miembros actuales más a las personas con marca en esa sesión, señaladas como «ya no pertenece al grupo». Sus marcas se pueden corregir.

**Asistencia por grupo (revisión, prioridad media-alta).** Cada registro de asistencia guarda su `grupo_id`. En una actividad con dos grupos, el guardado de un grupo no toca las marcas del otro ni las antiguas sin grupo. Las filas antiguas sin grupo se atribuyen al grupo si la persona pertenece o perteneció a él (socios) o si el voluntario es del grupo o de toda la actividad.

**Sincronización grupo ↔ actividad (revisión, prioridad alta).** Antes eran N peticiones (una por actividad) y una podía fallar dejando vínculos a medias. Ahora es una sola petición (`grupo_sync_actividades`) que el servidor ejecuta en una única transacción: si una actividad no puede asumir el grupo (ya tiene 2, o comparte coordinador), no se cambia ninguna.

**Plazas y lista de espera (revisión, prioridad media).** La ocupación se calcula con los socios en alta del grupo; al llenarse pasa a Completo y al quedar vacante vuelve a Activo. La lista de espera tiene posición automática por orden de llegada y promoción controlada (`lista_espera_promover`, solo Admin): comprueba plazas, inscribe y marca Admitido. Las entradas pueden vincularse a un socio.

**Indicadores de participación (revisión, prioridad media).** En la ficha del grupo: personas únicas participantes, participación media por sesión, porcentaje de asistencia, incorporaciones y bajas, actividades por estado y evolución por mes. Personas únicas ≠ asistencias acumuladas.

**Historial de pertenencia (revisión, arquitectura).** Nueva colección `pertenencias` (socio, grupo, fecha de alta, fecha de baja, estado, motivo de baja), sincronizada al crear/editar un socio, al borrar/restaurar/anonimizar y al promover desde la lista de espera. La pertenencia actual sigue viviendo en `socios.grupos`; `pertenencias` es su historial.

**Horas.** La ficha del grupo distingue horas programadas (sesiones del grupo × duración) de horas realizadas, y añade horas por persona (sesiones asistidas y horas, incluidas las personas que ya no pertenecen).

**Permisos (decisión 9).** Solo el Admin crea y edita grupos y actividades, y edita la lista de espera. Pasar lista sigue como hasta ahora: Admin, Editor, responsable de la actividad y coordinadores de sus grupos. El alta en lista de espera sigue abierta para apuntarse uno mismo.

### Cierre de la 2.1.8

- **Backfill de pertenencias.** Botón «Generar historial actual» en Actividad → Pertenencias (solo Admin, endpoint `pertenencias_backfill`): crea la pertenencia activa de cada socio en alta con grupo, con fecha de alta = fecha de alta del socio. No duplica las existentes y omite a los de baja. Ejecutarlo una vez al actualizar deja el historial completo desde el primer día.
- **Versión.** `GG_VERSION` y la caché del service worker suben a 2.1.8.
- **Corrección.** En una primera pasada se había restringido pasar lista a solo Admin; se retiró antes de publicar: pasar lista sigue como estaba (Admin, Editor, responsable y coordinadores).

### Corrección: doble clic en un registro abría el formulario varias veces

- **Problema.** En cualquier listado, varios clics rápidos en la misma fila lanzaban varias llamadas a `editRec` en paralelo (hace `await` antes de mostrar el modal) y se apilaban varios formularios iguales.
- **Solución.** Guard `editAbiertos`: mientras un registro (o un «Nuevo» de la misma sección) se está abriendo o está abierto, las siguientes llamadas se ignoran. Al cerrar el formulario, el guard se libera siempre (`finally`), así que el registro se puede volver a abrir con normalidad.

### Corrección: error al elegir actividad en Pasar lista

- Al elegir la actividad, vaciar el buscador de grupo rompía con `Cannot read properties of null (reading 'map')`: `clearSel` llamaba a `renderChips` con `chosen=null` en modo simple. Ahora `renderChips` solo itera en modo múltiple y `clearSel` solo la llama en ese modo.

### Selects con buscador y carga perezosa

- **Nuevo componente `relCombo`.** Todos los campos que eligen un registro (actividad, grupo, socio, voluntario, evento…) ya no son `<select>` con la colección entera: son buscadores. No piden nada al servidor hasta que se empieza a escribir, y solo muestran las coincidencias (máximo 30).
- **Dónde cambia:** Pasar lista (actividad y grupo), formularios (campos `ref` y `refs`: socio, grupo, actividad…), asistencia por actividad/grupo, emitir entradas (evento), informes por categoría (grupo), editar usuario (ficha de socio), lista de espera y socios del grupo (buscar socio), documentos (registro vinculado) y los pick de usuario/voluntario.
- **Se quedan como listas** los desplegables de valores fijos: estado, mes, día de la sesión, año, tipo, categoría… Ahí no hay colección que cargar.
- **Detalles:** al abrir una ficha, el valor guardado se muestra con su nombre (una sola petición `get`, sin cargar la colección). En Pasar lista, al elegir la actividad el grupo se vacía y solo busca entre los grupos de esa actividad; si la actividad tiene un solo grupo, se elige solo. La × borra la selección; con flechas + Enter se elige sin ratón.
- `comboBox` queda sin uso (se conserva por si hace falta); el buscador nuevo es `relCombo`.

### Corrección: calendario en móvil

- **Vista Mes.** Las celdas se añadían sueltas, sin rejilla: las letras L M X J V S D salían apiladas en vertical y los días de uno en uno a ancho completo. Ahora van dentro de una rejilla de 7 columnas.
- **Vista Semana.** La rejilla era `repeat(7,1fr)` y los chips tienen `white-space:nowrap`: cada columna empujaba con su contenido mínimo y la rejilla reventaba el ancho de la pantalla, cortando el resto de la página por la izquierda. Ahora es `repeat(7,minmax(0,1fr))` y las celdas llevan `min-width:0`, así que las columnas se encogen y los chips recortan con puntos suspensivos.

### Pendiente

- (Se irá rellenando con cada cambio.)

# GestGam — Cambios por versión

## 2.1.7 — .htaccess: Error 500 — 9 de diciembre de 2026

**El bug:** el `.htaccess` de la 2.1.6 daba Error 500 en este hosting. Dos intentos:
1. La primera 2.1.7 sustituyó el bloqueo de archivos por una `RewriteRule` con `[F]` (403), pero en este hosting también daba 500.
2. La versión final vuelve al `<FilesMatch>` de la 2.1.6, corregido: ahora lleva los dos métodos de denegar, cada uno con su `<IfModule>` — Apache 2.4 usa `Require all denied`, Apache 2.2 usa `Order allow,deny` + `Deny from all`. Antes solo llevaba el de 2.4. **Esta es la que funciona.**

**El arreglo (`htaccess.txt` + el `.htaccess` que genera `install.php`):** mismo bloqueo de archivos sensibles (`install.token`, `installed.lock`, `.sqlite`, `.key`, `.ggbak`, `.ggsnap`) con el doble método. Las cabeceras de seguridad (CSP, HSTS, etc.) no cambian.

**Si aun así da 500:** el hosting no permite directivas en `.htaccess`. Borra el `.htaccess` y pon las cabeceras en el panel del servidor. La app funciona igual sin él.

**Ajustes de formularios (misma 2.1.7, sin subir versión):** el campo de hora es un selector en 24 h: dos desplegables (hora 00–23 y minutos 00–59), sin teclear, sin «:» y sin AM/PM; el servidor sigue aceptando `1650`. El aviso de webroot del panel se puede cerrar con la ✕ (queda oculto hasta que la situación cambie). Los campos de los formularios llevan icono según el tipo (🕐 hora, 📅 fecha, ✉️ correo, 💶 importe…). Las secciones de la ficha (Documentos, gastos, tareas…) son acordeones desplegables.

**Voluntarios, duración y horas del grupo (misma 2.1.7, sin subir versión):** ser voluntario no exige ser socio. La ficha de voluntario tiene campo Apellidos, y al elegir un socio vinculado rellena sola nombre, apellidos, teléfono y email (solo los campos vacíos). Actividades y grupos tienen campo de duración en minutos (la actividad: 90 min = 1 h 30 min; si no se escribe, se calcula de su hora de inicio a su hora de fin). La ficha del grupo tiene un apartado «Horas del grupo» que hereda las horas de sus actividades: por cada actividad, días realizados (fechas con asistencia) × duración de la sesión, más el total global del grupo.

### Fichas, horas, lugar y calendario
- La **hora** (inicio y fin) **se escribe a mano** en 24 h: «16:30», «4:30», «4», «16.30» o «4:30 PM». Al salir del campo se normaliza a HH:MM. Adiós a los desplegables de hora/minutos.
- El **lugar del grupo** se elige de **Espacios** (ya no es texto libre). Junto al campo hay un botón **📍 Maps** que abre la ubicación del espacio en Google Maps. Si un grupo tenía el lugar escrito a mano y coincide con el nombre de un Espacio, al abrir la ficha se convierte solo a ese Espacio.
- Las **fichas** usan **pestañas** (Datos, Documentos, gastos, actividades…) en vez de acordeones: se entra directo a la pestaña que se quiere. Todas las fichas y formularios tienen una **✕ arriba a la derecha** para cerrar sin bajar al botón Cerrar.
- **Duración calculada:** la de la actividad es la diferencia entre su hora de inicio y su hora de fin; la **duración habitual del grupo** es la suma de las duraciones de sus actividades. Ambos campos son de solo lectura y se recalculan solos.
- **Color:** actividades y grupos tienen campo de color. El calendario muestra cada evento con el color de su actividad o grupo (si no tienen, el de su tipo).
- **Calendario:** vistas de **día, semana y mes**, con filtro **Todo / Actividades / Grupos**. Los grupos aparecen en cada día de la semana que tienen marcado, dentro de su fecha de inicio y fin. En la vista de semana, clic en un día para pasar a su vista de día.

## 2.1.6 — Hora en 24 h de verdad: campo de texto con normalización — 9 de diciembre de 2026

**El bug real (la 2.1.5 no lo resolvía):** en el móvil, el picker nativo de hora muestra 12 h sin PM. Al elegir las 4:50 de la tarde, el navegador guardaba **04:50 de la madrugada**. Como 04:50 es antes que 10:50, saltaba «la hora de fin debe ser posterior a la de inicio». La 2.1.5 solo mostraba el valor guardado al lado (`· 04:50`), pero no dejaba corregirlo.

**Formulario (`index.html`):** el campo de hora ya no es el picker nativo: es un campo de texto en 24 h (`HH:MM`, teclado numérico). Escribe `16:50` (o `4:50 PM`) y se guarda `16:50`. La normalización admite `16:50`, `4:50`, `4`, `16.50`, `4,50` y `4:50 PM` / `4:50 AM`, y avisa si el formato no se reconoce.

**Servidor (`api.php`):** `norm_hora()` también acepta AM/PM y separadores `.` o `,` y los convierte a 24 h (`4:50 PM` → `16:50`). Es defensa en profundidad: aunque llegue un valor en 12 h, ya no se malinterpreta como madrugada.


## 2.1.5 — Fechas y horas: validación estricta y formato 24 h — 9 de diciembre de 2026

**El bug:** al crear un grupo con hora de inicio 12:00 y hora de fin 13:00, el error que saltaba era el de fechas. Causa: el servidor comparaba fechas y horas como texto, sin comprobar que una fecha sea fecha ni que una hora sea hora. Una hora en un campo de fecha («13:00» en fecha fin) se comparaba como cadena («13:00» < «2026-12-09» porque '1' < '2') y daba el error confuso.

**Servidor (`api.php`):** nuevos `norm_fecha()` y `norm_hora()`. La fecha debe ser `AAAA-MM-DD` real (rechaza «13:00» en un campo de fecha con «Fecha fin no es una fecha válida»); la hora debe ser `HH:MM` en 24 h (rechaza valores fuera de rango o mal formados con mensaje claro) y se guarda normalizada (`3:00` → `03:00`, `15:00:00` → `15:00`). Se aplica en grupos, actividades, proyectos y fases, antes de comparar. En proyectos y fases, el mismo día de inicio y fin ya está permitido (antes exigía «posterior»; ahora «igual o posterior», como en grupos y actividades).

**Formulario (`index.html`):** el campo de hora muestra siempre el valor en 24 h al lado (`· 15:00`), aunque el picker nativo del móvil sea de 12 h. El formulario avisa en el momento si la hora o la fecha no tienen el formato correcto, antes de enviar. Traducciones al catalán de los mensajes nuevos.


## 2.1.4 — Auditoría 2.1.3: copias, integridad y versionado — 7 de diciembre de 2026

**Copias automáticas: una incompleta ya no pasa por buena (prioridad 1).** `dump_payload()` incluye ahora los nombres de los adjuntos omitidos en el JSON (`files_omitted_names`). `auto_backup()` (cron) guarda la copia con `-INCOMPLETO` en el nombre, deja un `.txt` con los adjuntos omitidos y escribe una alerta en STDERR (log del cron). La escritura es atómica (temporal + `rename()`). La copia manual y la restauración ya avisaban de omitidos en el frontend; ahora la automática también queda marcada y la pantalla «Copias y estado» la muestra en rojo.

**Integridad de archivos.** La descarga (`a_file`) comprueba el SHA-256 guardado y no sirve un archivo corrupto o manipulado (audita `file_corrupt`). Salud verifica el SHA-256 de todos los adjuntos, además de la existencia del archivo físico. `cleanup()` recupera los `.staging` que tienen registro en la base (crash entre el commit y el `rename`), en vez de borrarlos.

**Paquete perfectamente versionado.** Cabecera de `api.php` (decía 2.0), cabecera de `install.php`, `.htaccess` generado, título de instalación y comentarios CSP: todos en 2.1.4. Los comentarios CSP ya no llevan un prefijo de versión caduco: dicen «desde la 2.1.2» donde corresponde.

**Filtro clínico: heurístico, en castellano y catalán.** `is_clinical()` quita acentos antes de comparar y usa tallos que cubren ambas lenguas (depressió, ansietat, diabetis, fòbia…). Sigue siendo un aviso, no un bloqueo ni una garantía: no detecta todos los datos sensibles ni todos los campos. El chatbot ya dice «nunca escribas datos de salud» en acompañamientos.

**CSP: sin cambio de política.** Ya tiene `object-src 'none'`, `base-uri 'none'` y `frame-ancestors 'none'`. Se mantiene `unsafe-inline` porque `index.html` es estático y lo sirve Apache: no hay dónde inyectar un nonce por petición. La protección XSS está en construir el DOM con nodos de texto, sin `innerHTML`.

**Auditoría y escalabilidad (documentado, no reescrito).** La cadena SHA-256 + triggers detecta alteraciones ordinarias, no a un atacante con control de la base: exporta periódicamente el último hash a un destino externo de solo escritura. La paginación SQL real queda pendiente: no se reescribe el CRM en esta versión (`rec_all()` sigue cargando colecciones en memoria; válido para asociaciones pequeñas).


## 2.1.3 — Chatbot con base compartida, respuestas por rol y sugerencias por módulo — 7 de diciembre de 2026

**Un solo cerebro, dos puntos de acceso.** La base de conocimiento es la misma en el manual y en la app (`CHAT_COMO`, `CHAT_ROLES`, `CHAT_ROUTES`): un cambio en una respuesta se aplica en los dos chatbots. El chatbot del manual ignora el campo `rol` (sin sesión); el de la app lo usa para adaptarse.

**Respuestas adaptadas al rol.** Los «cómo» que solo puede hacer un perfil llevan su rol (`rol: ['Admin']` o `['Admin','Editor']`). Si preguntas por algo que tu perfil no puede hacer, el bot te dice quién lo hace, cuál es tu perfil y qué sí puedes hacer tú (por ejemplo, si un Voluntario pregunta cómo validar horas, le ofrece «¿Cómo registrar horas?»). Esto es solo ayuda: nunca sustituye la autorización de `api.php`, que sigue validando cada operación. El chatbot no accede a fichas ni a datos personales.

**Sugerencias por módulo.** Al abrir el chatbot, las sugerencias (chips) son primero las preguntas del módulo en el que estás (según `location.hash` y `CHAT_ROUTES`), y después las generales. Si estás en Actividades, te sugiere cómo crear una actividad; si estás en Horas, cómo registrar horas.


## 2.1.2 — Arreglo del «Cargando…» y CSP sin hashes — 7 de diciembre de 2026

**La app ya no se puede quedar en «Cargando…» sin mostrar el login.** El CSP del `.htaccess` usaba hashes del script y del estilo de `index.html`, así que cualquier cambio en `index.html` sin regenerar el `.htaccess` hacía que el navegador bloqueara el script sin ningún error visible. Desde la 2.1.2 el CSP ya no usa hashes (`script-src 'self' 'unsafe-inline'`, `style-src 'self' 'unsafe-inline'`): actualizar `index.html` no puede volver a dejar la app bloqueada. La protección XSS sigue estando en construir el DOM con nodos de texto, sin `innerHTML`.

**Vigilante de arranque.** Si la respuesta de `api.php` se queda colgada, a los 12 segundos aparece un botón «Ir al login». Si hay un error de arranque no capturado, se muestra el diagnóstico en vez de quedarse en blanco. Las peticiones a `api.php` tienen timeout (20 s, 120 s para subidas de archivos).

**El `h()` que tapaba al traductor.** Al pasar `h()` a traducir en la 2.1.1 (catalán), su primer parámetro se seguía llamando `t` y tapaba al traductor global `t()`: `t(v)` y `t(c)` llamaban a la etiqueta (`'div'(...)` → «t is not a function») y la app moría en `showLogin()`. Ahora el parámetro se llama `tag` y `t()` vuelve a ser el traductor.

**Chatbot solo una vez logado.** El botón «?» ya no aparece en la pantalla de entrar: se muestra al entrar (`buildShell()`) y se oculta al salir (`showLogin()`). En la pantalla de entrar, la ayuda está en el manual.

**Sin conexión, al login.** Si no se puede conectar con el servidor, `boot()` ya no muestra un error fatal: aparece la pantalla de entrar con el aviso, para volver a intentarlo.

También: el service worker pasa a la caché `gestgam-2.1.2` (purga la cáscara vieja al actualizar) y el instalador genera el CSP nuevo con `php install.php csp`.


## 2.1.1 — Traducción completa al catalán, chatbot en la app y recuperación de contraseña — 7 de diciembre de 2026

**Catalán completo.** Todos los textos de la app se traducen al pasar a catalán en Ajustes: menús, botones, formularios, avisos, errores del servidor y textos que se construyen concatenando. En la pantalla de entrar hay dos botones, Español y Català, para ver el login en el idioma que se prefiera antes de entrar; la aplicación recuerda la elección. Diccionario ampliado a más de 800 entradas ES→CA.

**Chatbot dentro de la app.** El mismo chatbot del manual está en todas las pantallas (también en la de entrar), con el botón «?» abajo a la derecha. Responde con los pasos y un enlace al apartado del manual, que se abre en otra pestaña, además del enlace «Abrir en la app» a la pantalla. Los apartados del manual se cargan de `manual.html` al preguntar; sin red, sigue respondiendo con las preguntas «cómo se hace». Nuevas preguntas: cómo recuperar la contraseña y cómo usar el chatbot en la app.

**Recuperación de contraseña.** En la pantalla de entrar, «¿Has olvidado tu contraseña?» envía un enlace para restablecerla (caduca en 72 horas, igual que la invitación). La página no dice si el correo existe o no, para no revelar qué cuentas hay. El correo sale en el idioma de la aplicación y la petición queda registrada en la auditoría. Límite de 5 peticiones por IP y hora.

También: corrección del borrado de filas con casillas (una fila marcada ya no se borraba al cambiar de orden), del chatbot del manual, del bloqueo de 2FA tras 5 intentos y de la invitación (el enlace ya no se invalida al entrar con otra sesión).


## 2.1.0 — App instalable (PWA) y auditoría — 7 de diciembre de 2026

La app se instala en móvil y ordenador: manifiesto incrustado, service worker servido por `api.php?action=sw` (sin archivos nuevos), iconos cuadrados `icon-192.png` e `icon-512.png`, botón Instalar app y aviso de sin conexión. La caché del service worker es solo estática: nunca guarda datos, documentos ni sesiones. Barra superior que envuelve en móvil (el buscador ya no desborda), menú que se cierra al tocar fuera y cabecera del lateral sin desborde. Pantallas adaptadas a app: zonas seguras del notch, alto real (`100dvh`), sin rebote al tirar para refrescar. El botón del menú es el logo de BojosXtu. Asistencia de voluntarios aislada por grupo. Subidas atómicas: ritmo y cuotas dentro de la transacción, sin archivos huérfanos ni registros sin archivo. Migración de datos bajo bloqueo, con verificación de integridad, esquema y recuentos antes de cambiar la ruta. Los datos siguen viajando siempre al servidor.

## 2.0.9 — Proyectos, economía y estadísticas

Paleta del usuario, gestión integral de proyectos (objetivos, resultados, progreso, fases), presupuestos, pantalla de Estadísticas con gráficos, chatbot ampliado y manual completo.

## 2.0.8 — Auditoría y disciplina de monolito

Logo externo (`logo.png`), sin pérdida de funciones al avanzar de versión.

## 2.0.7 — Documentos y subidas del coordinador

Archivos en fichas de grupos, actividades, usuarios, voluntarios, subvenciones y proyectos; el coordinador sube y descarga en sus grupos y actividades.

## 2.0.6 — Asistencia, privacidad y carpeta de datos

Validación de asistencia por grupo, proyección de privacidad y carpeta de datos configurable.

## 2.0.5 — Integridad

Restaurar desde instantánea en la papelera, coherencia de enlaces económicos y límites anti-DoS.

## 2.0.4 — Informes por categoría

Informes económico, usuarios, voluntarios, gastos, actividades, acompañamientos, subvenciones y documentos; se eliminan los informes por entidad.

## 2.0.3 — Lectura de Junta

La Junta ve en solo lectura socios, grupos, actividades, voluntarios, informes y lista de usuarios.

## 2.0.2 — Restilo

Tarjetas, logo, colores e iconos como los bocetos del manual.

## 2.0.1 — Auditoría

Primeras correcciones de seguridad y coherencia.
