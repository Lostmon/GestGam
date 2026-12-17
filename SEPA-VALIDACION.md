## Validación del XML SEPA (pain.008.001.02) — vigente en 2.6.1

## Estado en 2.6.1: circuito recibos → factura → remesa → devolución

La validación del XML (abajo, desde la 2.3.1) sigue vigente. En la
2.6.0–2.6.1 se cerró además la **conciliación contable**:

- **TES-02** Facturar recibos ya cobrados: el importe ya contabilizado
  en la remesa entra como `cobro_previo_importe` y el movimiento de la
  factura se reduce en esa cantidad. Un solo ingreso.
- **TES-03/04/05** Devolución total y parcial: se revierte el cobro
  previo de los recibos devueltos, se sincroniza el movimiento de la
  factura y la compensación no duplica importes ya contabilizados
  vía factura.
- **TES-06** Cobrar una remesa con recibos ya facturados: el cobro
  entra en el movimiento de la remesa, se acumula en el cobro previo
  de la factura y, si cubre el total, la factura pasa a Pagada. En
  devoluciones el estado se recalcula según el cobro que queda, no
  solo según lo devuelto (una factura puede cobrarse en varias remesas).
- **TES-07** Factura ya Pagada por otro medio con recibo pendiente:
  ese recibo no entra al crear la remesa y, si la factura se paga
  entretanto, el cobro se bloquea. Conciliación explícita, nunca
  doble ingreso.
- **Mandatos**: el ciclo FRST/RCUR pertenece al mandato, no al socio
  (huella SHA256 socio|referencia|esquema); la devolución revierte el
  primer cobro solo si no queda ningún cobro confirmado de ese mandato.
- **VERI*FACTU**: una factura con registro fiscal no admite añadir
  recibos ni modificar campos/líneas fiscales; si la comprobación
  falla, se bloquea (fail-closed).

Pendiente, como desde el principio: validador del banco y XSD oficial
con una remesa real, y prueba en vivo completa.

---

## Método (2.3.1)

Sin PHP ejecutable en el entorno de desarrollo, el generador `sepa_pain008()` se portó a Python con su lógica exacta
(`sepa_txt`, agrupación FRST/RCUR, totales, escapes) y se validó
su salida con un validador independiente que comprueba las reglas
de pain.008.001.02 y del rulebook SEPA: estructura y orden de
elementos, totales de cabecera y por PmtInf, IBAN (mod-97), BIC,
importes, longitudes, fechas, duplicados y juego de caracteres.
No se pudo validar contra el fichero XSD oficial (sin internet)
ni contra el validador del banco. Eso sigue pendiente.

## Hallazgos y correcciones

- **F1 (grave).** El primer cobro de un mandato se emitía como RCUR.
  Corregido: ambos llamadores pasan `'primer'`.
- **F2.** Nombre que se sanea a vacío → `<Nm>` vacío. Corregido: rechazo claro.
- **F3.** Concepto vacío → `<Ustrd>` vacío. Corregido: pasa a «CUOTA».
- **F4.** Fecha de cobro en el pasado. Corregido: se rechaza.
- **F5.** Importe cero o negativo. Corregido: se rechaza.
- **F6/F7.** IBAN mod-97 y BIC inválidos. Corregido: se validan acreedor y deudores.
- **F8.** Mandato firmado en el futuro. Corregido: se rechaza.
- **Bien.** Truncado 70/140/35, totales y juego de caracteres ya correctos.

## Pruebas (tras las correcciones)

Remesa mixta 1 FRST + 2 RCUR, factura FRST/RCUR, campos largos,
8 casos de error rechazados y 7 manipulaciones cazadas por el validador.

## Observación (no es defecto)

Si `ReqdColltnDt` cae en fin de semana, el banco desplaza al siguiente
día hábil. El generador no mueve la fecha en silencio. No se bloquea.

## Auditorías 2.3.1 (resumen)

- Fecha de cobro de facturas SEPA elegible y validada (`sepa_fecha_cobro`).
- Mandatos B2B propagados y agrupados por esquema y secuencia; B2B solo
  para empresas (`tipo_deudor`), también en importación CSV.
- Migración fiscal: el error se registra y `vf_esquema_ok()` bloquea
  VERI*FACTU hasta completarla.
- Identificadores ≤ 35 caracteres en todos los niveles, validados antes
  de construir el XML.
- Regeneración = presentación nueva con identificadores distintos;
  MsgId con generación + aleatorio; historial de generaciones con
  SHA-256 y estado generado/enviado/sustituido.
- Máquina de estados Preparada → Generada → Enviada → Cobrada →
  Devuelta; regenerar tras el envío bloqueado salvo excepción motivada;
  cobrar exige Enviada + última generación enviada, o cobro manual
  explícito auditado.
