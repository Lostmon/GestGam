# Consolidación 2.3.x — plan de trabajo

Objetivo: que la 2.3.x deje de ser «la versión con más funcionalidades»
y pase a ser la versión estable que otras asociaciones pueden instalar,
actualizar y usar sin nosotros. Sin nuevas funcionalidades hasta que
esto esté cerrado.

## 1. Congelación de alcance

- En 2.3.x solo entran correcciones de estabilidad, seguridad,
  integridad y documentación. Nada de módulos nuevos.
- La 2.3.1 es la candidata a estable (commit 27ecc04).
  Si la consolidación exige cambios con impacto, se decide entonces
  si se mantienen en 2.3.1 o se sube versión. No se sube versión
  sin decirlo explícitamente.
- Rectificativas R1-R5, QR, historial de envíos y envío AEAT ya
  están en la 2.3.1 (commit 27ecc04), así que quedan DENTRO de
  la consolidación: la batería de regresión y la auditoría los
  cubren. Lo que sigue fuera: módulos nuevos.

## 2. VeriFactu: de «en desarrollo» a «estable y verificado»

Sin afirmar conformidad con la AEAT en ningún texto hasta que
las pruebas de esta sección pasen.

- [ ] Validar el XML generado contra el XSD de la AEAT
      (RegFactu) con casos reales: factura emitida, factura
      recibida, anulación, rectificativa.
- [ ] Probar el envío en el entorno de pruebas de la AEAT
      (si está disponible) o documentar por qué no se pudo.
- [ ] Revisar que el encadenamiento y la huella no se rompen
      al restaurar una copia (restaurar → emitir → verificar
      cadena completa).
- [ ] Revisar que desactivar VeriFactu en Ajustes deja de
      generar registros sin borrar el historial.
- [ ] Revisar que la copia de seguridad incluye el historial
      fiscal completo (ya corregido: una tabla ilegible cancela
      la copia en vez de silenciarse).
- [ ] Ajustar el manual a lo que realmente hace la versión
      (ni más ni menos).
- [x] Auditoría del commit 27ecc04 (cuatro puntos): rectificativas
      creadas por rec_write (número, movimiento, registro fiscal);
      ajustes VERI*FACTU devueltos por settings_all; respuesta AEAT
      interpretada (aceptado / aceptado con errores / rechazado /
      respuesta recibida, nunca "enviado" por un HTTP 2xx);
      migración fiscal con error registrado y operaciones
      bloqueadas si faltan tablas (vf_esquema_ok).
- [x] Devolución parcial todo-o-nada (falla si algún ID no
      existe, no es de la remesa o no está pagado) y R2 única
      por original (R1/R3/R4/R5 son por diferencias).

## 3. SEPA: de «genera XML» a «el banco lo acepta»

- [x] Validar el pain.008.001.02 contra las reglas del XSD y del
      rulebook SEPA (validador interno reforzado + 11 casos y 7
      manipulaciones). Ver SEPA-VALIDACION.md.
- [x] Fecha de cobro de facturas SEPA: la elige el usuario
      (hoy por defecto), validada y guardada. Ver
      SEPA-VALIDACION.md.
- [x] Mandatos B2B: se propagan y agrupan por esquema y
      secuencia (un PmtInf por combinación).
- [x] Migración fiscal: si falla, se registra y se bloquean
      las operaciones VERI*FACTU (vf_esquema_ok).
- [x] Identificadores SEPA independientes por nivel
      (PmtInfId, InstrId, EndToEndId desde la base R1/F7),
      validados antes de construir el XML.
- [x] B2B solo para empresas: Tipo de deudor en socios,
      CIF admitido, B2B en Persona bloqueado.
- [x] Política de regeneración SEPA: cada regeneración es
      una presentación nueva (R1, R1-G2…), confirmación en
      el frontend, solo el último fichero al banco.
- [x] Importación CSV: tipo_deudor (Persona/Empresa,
      Persona por defecto, normaliza mayúsculas).
- [x] Migración B2B: socios con B2B deben pasar a Empresa,
      documentado en LEEME y manual §32.
- [x] MsgId único por generación (generación + 4 bytes
      aleatorios), nombre de fichero versionado (R1-G2).
- [x] Historial de generaciones SEPA (número, fecha,
      usuario, MsgId, fichero, SHA-256, estado:
      generado/enviado/sustituido) + Marcar como enviado.
- [x] Máquina de estados de remesa (Preparada/Generada/
      Enviada/Cobrada/Devuelta/Anulada) + normalización de
      estados antiguos.
- [x] Regeneración tras el envío bloqueada salvo
      excepcional con motivo (incidencia registrada).
- [x] Cobrar exige Enviada + última generación enviada.
- [x] Estado de remesa no editable directamente.
- [x] MsgId con 8 bytes aleatorios (64 bits).
- [ ] Validar el pain.008.001.02 contra el validador del banco
      o contra el XSD oficial con una remesa real (pendiente:
      sin internet en el entorno de desarrollo y sin acceso
      al validador del banco todavía).
- [ ] Probar el flujo completo en vivo: crear remesa → generar
      XML → enviar → marcar cobrada → verificar movimiento
      económico y primer cobro del mandato (FRST → RCUR).
- [ ] Probar la regeneración explícita: generar, regenerar,
      confirmar que el segundo fichero es distinto y que el
      primero ya no se puede regenerar por accidente.
- [ ] Probar la devolución: marcar devuelta → movimiento a
      papelera → pagos libres para volver a remesarse.
- [ ] Probar dos remesas simultáneas con los mismos pagos
      (la carrera ya está corregida en código; falta la
      prueba en vivo).
- [ ] Documentar en el manual el procedimiento de devoluciones
      y la reconciliación con el extracto del banco.

## 4. Documentación para quien no somos nosotros

La 2.3.x debe instalarla alguien que no conoce el proyecto.
- [ ] Guía de instalación limpia (requisitos, permisos,
      .htaccess / CSP, primer acceso, 2FA).
- [ ] Guía de actualización desde 2.1.9: copia de seguridad
      antes, pasos, verificación, vuelta atrás.
- [ ] Problemas conocidos con solución: la pantalla «Cargando
      GestGam…» (caché del service worker, versión), el
      rechazo de POST sin Origin/Referer, el .htaccess.
- [ ] Qué hace cada módulo en una página (para decidir si
      la herramienta sirve a otra asociación).

## 5. Batería de regresión manual (antes de publicar)

- [ ] Entrar y salir de sesión en Chrome, Firefox y Safari
      (rechazo de POST sin Origin ni Referer).
- [ ] Login + 2FA.
- [ ] Remesa SEPA completa y factura SEPA individual.
- [ ] Restaurar una copia 2.3.0.
- [ ] Borrar y restaurar un socio y una remesa.
- [ ] Informe de Junta: solo agregados, sin listados por persona.
- [ ] Recarga limpia forzada (sin caché vieja).
- [ ] Instalación limpia desde cero.
- [ ] Chatbot: las respuestas coinciden con el manual
      (misma base, sin deriva).

## 6. Criterio de salida: cuándo la 2.3.x es «estable»

La 2.3.1 se publica como estable cuando:
1. Las secciones 2 y 3 tienen todas sus casillas probadas
   (no solo corregidas en código).
2. La sección 5 pasa completa en los tres navegadores.
3. La sección 4 está escrita y revisada.
4. No queda ningún P1 abierto.

Hasta entonces, la valoración honesta es la misma: madurez
fiscal en desarrollo y estabilidad pendiente de pruebas
completas. La consolidación consiste exactamente en cerrar
esas dos filas.
