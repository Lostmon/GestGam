# Validación del XML SEPA (pain.008.001.02) — 2.3.1

## Método

Sin PHP ejecutable en el entorno de desarrollo, el generador
`sepa_pain008()` se portó a Python con su lógica exacta
(`sepa_txt`, agrupación FRST/RCUR, totales, escapes) y se validó
su salida con un validador independiente que comprueba las reglas
de pain.008.001.02 y del rulebook SEPA: estructura y orden de
elementos, totales de cabecera y por PmtInf, IBAN (mod-97), BIC,
importes, longitudes, fechas, duplicados y juego de caracteres.

No se pudo validar contra el fichero XSD oficial (sin internet)
ni contra el validador del banco. Eso sigue pendiente.

## Hallazgos y correcciones

- **F1 (grave).** El primer cobro de un mandato se emitía como
  RCUR. Causa: `a_remesa_sepa()` y `a_factura_sepa()` no pasaban
  `'primer'` a los adeudos, aunque `sepa_preparar_deudor()` lo
  devolvía. Corregido: ambos llamadores pasan `'primer'`.
- **F2.** Nombre que se sanea a vacío → `<Nm>` vacío (XML
  inválido). Corregido: el generador rechaza con mensaje claro.
- **F3.** Concepto que se sanea a vacío → `<Ustrd>` vacío.
  Corregido: pasa a «CUOTA» (el valor por defecto que ya usaba
  el código).
- **F4.** Fecha de cobro en el pasado → el banco la rechazaría.
  Corregido: el generador y el validador la rechazan.
- **F5.** Importe cero o negativo → `InstdAmt`/`CtrlSum` con
  formato inválido. Corregido: el generador rechaza importes
  no positivos.
- **F6/F7.** IBAN con mod-97 incorrecto y BIC inválido: el
  generador confiaba en los llamadores. Corregido: valida
  IBAN y BIC de acreedor y deudores antes de emitir.
- **F8.** Mandato firmado en el futuro. Corregido: el generador
  y el validador lo rechazan.
- **Bien.** El truncado a 70/140/35 caracteres, los totales de
  cabecera y por PmtInf y el juego de caracteres ya eran correctos.

## Pruebas (tras las correcciones)

- Remesa mixta: 1 FRST + 2 RCUR en 2 `PmtInf`, totales correctos.
- Factura individual FRST y RCUR.
- Campos largos: truncado correcto.
- Los 8 casos de error (F2, F4, F5, F6, F7, F8) ahora son
  rechazados en generación con mensaje claro; el concepto vacío
  pasa a «CUOTA».
- 7 manipulaciones cazadas por el validador: `CtrlSum` de
  `PmtInf` alterado, `EndToEndId`/`InstrId` duplicados, `Ccy`
  cambiado a USD, `SeqTp` inventado, orden de elementos
  alterado, `MndtId` borrado, `NbOfTxs` de `PmtInf` alterado.

## Observación (no es defecto)

Si la remesa se genera un fin de semana, `ReqdColltnDt` cae en
fin de semana y el banco la desplaza al siguiente día hábil.
El generador no la mueve: cambiar la fecha de cobro en silencio
sería peor. No se bloquea.

## Pendiente

- Validador del banco y XSD oficial con una remesa real.
- Prueba en vivo: generar, enviar, marcar cobrada, devolución.

## Auditoría del commit 3d9a7ce (2.3.1, trabajo)

- **Fecha de cobro de facturas SEPA.** `a_factura_sepa()` usaba la
  fecha de emisión de la factura como fecha de cobro; con el
  generador rechazando fechas pasadas, una factura emitida hace
  días no podía generar su XML. Corregido: la fecha de cobro la
  elige el usuario junto al botón (hoy por defecto), se valida
  (no pasada, no anterior a la emisión) y se guarda en
  `sepa_fecha_cobro`. Las remesas no necesitaban el cambio: su
  `fecha` ya es la fecha de cobro y es editable.
- **Mandatos B2B.** El esquema de socios ofrecía CORE/B2B, pero
  el generador emitía siempre CORE. Corregido: el tipo de mandato
  se propaga, se valida y los adeudos se agrupan por esquema y
  secuencia (un PmtInf por combinación, con su LclInstrm). Los
  `MsgId` pasan a `GG-R…` / `GG-F…` para que los identificadores
  quepan en 35 caracteres con el sufijo de esquema.
- **Migración fiscal.** El `try/catch` de `db()` se tragaba el
  error de la migración a `user_version=4` en silencio. Corregido:
  el error se registra y `vf_esquema_ok()` bloquea las operaciones
  VERI*FACTU hasta que la migración se complete.
- **LEEME.** Eliminado el bloque rancio que decía que el JS
  estaba en `app.js`; la instrucción de despliegue queda única
  y con la versión 2.3.1.

## Auditoría del commit f8f31a6 (2.3.1, trabajo)

- **Identificadores SEPA.** Los identificadores derivados del
  MsgId (PmtInfId, InstrId, EndToEndId) podían superar los 35
  caracteres con identificadores de remesa/factura de 5 o más
  dígitos y adeudos CORE (p. ej. remesa 99999: InstrId de 36).
  Corregido: cada nivel tiene su identificador independiente
  (PmtInfId `GG-PR1-CORE-FRST`, InstrId/EndToEndId
  `GG-IR1-CORE-FRST-1`), construido desde la base R1/F7, y se
  valida su longitud ANTES de construir el XML (además del
  validador de salida, que sigue comprobándolo todo).
- **B2B solo para empresas.** B2B es para adeudos entre empresas,
  no para consumidores. Corregido: los socios tienen `Tipo de
  deudor` (Persona/Empresa, por defecto Persona) y el campo DNI
  admite CIF. Un mandato B2B en un socio Persona se bloquea al
  guardar la ficha y al generar el fichero SEPA.

## Auditoría del commit 90f7a97 (2.3.1, trabajo)

- **Política de regeneración.** Regenerar producía un MsgId
  nuevo con los mismos InstrId/EndToEndId: justo la
  combinación que un banco puede confundir con un segundo
  cobro. Corregido: cada regeneración explícita es una
  presentación NUEVA con identificadores distintos
  (generación 1, 2, 3…: base R1, R1-G2…). El frontend pide
  confirmación antes de regenerar y avisa de que solo se
  debe subir al banco el último fichero. Un fichero generado
  antes de este cambio cuenta como generación 1, así que
  su regeneración es la 2. Regenerar NO anula un envío ya
  subido al banco: si ya se subió el fichero anterior, no
  regenerar.
- **Importación de socios.** El CSV no incluía tipo_deudor,
  así que un socio importado con CIF quedaba como Persona y
  había que cambiarlo a mano para usar B2B. Corregido: el
  CSV admite tipo_deudor (Persona/Empresa, Persona por
  defecto, normaliza mayúsculas/minúsculas).
- **Migración.** Los socios que ya tenían mandato B2B quedan
  bloqueados hasta que se clasifiquen como Empresa (Tipo de
  deudor). Documentado en el LEEME y en el manual §32.

## Auditoría del commit 2bbe9ab (2.3.1, trabajo)

- **MsgId único por generación.** El MsgId seguía siendo
  solo timestamp (`GG-R1-20261212143000`): dos generaciones
  de la misma remesa en el mismo segundo lo compartirían.
  Corregido: el MsgId lleva la generación y 4 bytes
  aleatorios (`GG-R1-G2-a1b2c3d4`). Dos generaciones nunca
  comparten MsgId, ni en el mismo segundo ni tras
  restaurar una copia de seguridad. Se mantiene la
  validación de longitud (≤ 35).
- **Nombre de fichero versionado.** El fichero seguía
  llamándose `sepa-remesa-1-2026-12-12.xml` en todas las
  generaciones: dos generaciones del mismo día se llamaban
  igual. Corregido: la generación 2 en adelante lleva
  `-G2` (`sepa-remesa-1-G2-2026-12-12.xml`); la 1 no lleva
  sufijo, como en los identificadores.
- **Historial de generaciones.** Cada remesa/factura guarda
  su historial (número, fecha, usuario, MsgId, fichero,
  SHA-256 y estado: generado, enviado o sustituido). La
  anterior queda sustituida al generar una nueva; la
  enviada se conserva como enviada. Panel Historial en
  Economía → SEPA y botón Marcar como enviado. Regenerar
  sigue sin anular un envío ya subido al banco.

## Auditoría del commit 67309ac (2.3.1, trabajo)

- **Máquina de estados.** La remesa pasa por Preparada →
  Generada → Enviada → Cobrada → Devuelta, y Anulada desde
  Preparada/Generada/Enviada. Crear deja la remesa
  Preparada (antes Pendiente). Generar deja la remesa
  Generada, no Enviada: Enviada es la transición de Marcar
  como enviada. Los estados antiguos se normalizan al leer
  (Pendiente sin fichero → Preparada; con fichero →
  Generada; con historial, manda la última generación).
- **Regeneración tras el envío bloqueada.** Si la última
  generación ya está marcada como enviada, regenerar está
  bloqueado (`SEPA_YA_ENVIADO`). Solo como operación
  excepcional con el motivo (cancelación bancaria,
  incidencia, etc.), que queda registrado en la remesa
  (`sepa_incidencias`) y en la auditoría. Lo mismo para
  facturas. La regeneración excepcional deja la remesa
  Generada (la nueva presentación aún no se ha enviado).
- **Cobrar exige Enviada + última generación enviada.**
  Cobrar sin marcar como enviada falla, salvo cobro manual
  explícito (auditado).
- **Estado no editable directamente.** El botón Enviada por
  `patch` del detalle desaparece; `rec_write` rechaza
  cambios directos de estado en remesas. Las acciones del
  detalle usan la máquina de estados.
- **MsgId con 8 bytes aleatorios (64 bits).** Se mantiene
  la validación de longitud (≤ 35). El comentario ya no
  afirma unicidad matemática: la unicidad la da la
  generación + el aleatorio.
