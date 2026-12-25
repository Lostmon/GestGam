# GestGam: contexto, partes, bugs y decisiones

Registro vivo para no perder contexto entre sesiones. Actualizado: 2026-12-25 (2.6.4) · Versión: 2.6.4

## Reglas anti-regresión
- Una sola copia canonica; las demas GestGam-* son historicas y no se copia codigo de ellas.
- Verificar antes y despues de cada cambio: python3 GestGam-control/verificar.py. Si falla, no se entrega.
- Toda parte anadida o bug corregido se registra aqui con su marcador en el mismo cambio.
- Nunca sobrescribir la canonica con sincronizaciones o copias viejas sin comprobar version y hashes.
- Si el servidor tiene algo mas nuevo, se pide ese archivo y se fusiona encima; nunca al reves.
- No subir version sin indicacion expresa del usuario.
- Monolito PHP/JS sin librerias ni dependencias nuevas; mensajes en espanol.
- No debilitar permisos, CSRF, reautenticacion, auditoria ni 2FA.
- Cada ingreso se contabiliza una sola vez; lo vinculado se desactiva o pausa, no se borra como historial.
- Bots de ayuda flotantes, no integrados ni solapados con la interfaz.

## Partes añadidas y bugs corregidos
### [parte] Menus Personas y Economia
Voluntarios y Usuarios en Personas solo como listados; Economia muestra Ingresos y gastos; nada sin enlazar al menu.
Marcadores vigilados: `Personas` en index.html, `Ingresos y gastos` en index.html

### [parte] Recibos y facturacion
Facturar varios desde listado o ficha, socio y voluntario vinculado, vincular a factura existente no enviada, un recibo no se factura dos veces, estados Pendiente/Devuelto/Pagado, visibilidad de facturado y ciclo de rectificativas.
Marcadores vigilados: `Facturar seleccionados` en index.html, `reciboFacturable` en index.html, `rectificativa` en index.html, `factura_id` en api.php

### [parte] Calendario por rango de meses
Rango de meses uno debajo de otro, p. ej. ultimos 12; filtros por grupos activos/de baja y actividades; actividad solo si vinculada a grupo y en dias marcados del grupo.
Marcadores vigilados: `Rango` en index.html, `Últimos 12` en index.html

### [parte] Filtros de Asistencias
Filtros combinables por actividad, grupo, socio, voluntario y estado, con buscadores perezosos que no cargan todos.
Marcadores vigilados: `asis-filtros` en index.html, `function relCombo` en index.html, `Fecha desde` en index.html, `Limpiar filtros` en index.html

### [bug] Bug nullnull en Asistencias
Piezas vacias al pintar el listado; se descartan con filter(Boolean) antes de replaceChildren.
Marcadores vigilados: `kids.filter(Boolean)` en index.html

### [parte] Selector de temas y cabecera
Selector pequeno a la medida de Salir, en la linea del logo a la derecha con Salir en la misma linea. Temas: Automatico, Claro, Oscuro, Verde, Azul, Calido, guardados en gg_theme.
Marcadores vigilados: `themeSelect` en index.html, `data-theme=verde` en index.html, `top-actions` en index.html
No debe reaparecer: `toggleTheme`

### [parte] Avisos arriba en primer plano
Toasts arriba y por encima de formularios.
Marcadores vigilados: `z-index:9999` en index.html

### [parte] Ficha/perfil de registro
Clic en listado abre ficha de lectura tipo perfil con boton Editar que abre el formulario. Actividad y grupo igual. Usuario o voluntario con socio vinculado muestran la ficha del socio, con Editar socio.
Marcadores vigilados: `function viewRec` en index.html, `function viewUser` en index.html, `Editar socio` en index.html
No debe reaparecer: `editRec(col,r,load)`

### [bug] Socio que desaparece de Socios (caso Belen)
Maria Belen Alcaraz Campillo, unica socia y voluntaria, con recibos y facturas, aparecia en Voluntarios pero no en Socios sin estar borrada. Recuperacion de huerfanos: deteccion segun esquema y misma politica historica que el borrado, vista previa de fuentes, confirmacion con contrasena, papelera se restaura con relaciones, si no existe ficha provisional en Pendiente sin fecha de alta, exenta y sin roles. Nunca recrear en Alta.
Marcadores vigilados: `preview:true` en index.html, `confirmar:true` en index.html, `function a_socios_recuperar_huerfanos` en api.php, `function socios_huerfanos_detectar` en api.php, `function restore_record` en api.php, `function refs_historicas` en api.php, `discrepancias_fuentes` en api.php, `falsas advertencias` en api.php
No debe reaparecer: `$keep=['asistencias'`

### [parte] Seguridad 2.6.2
Lista de seguridad aplicada como 2.6.2 y subida a 2.6.3: permisos, CSRF, reautenticacion, auditoria y 2FA intactos.
Marcadores vigilados: `csrf` en api.php, `totp` en api.php, `reauth` en api.php, `function askPassword` en index.html

### [parte] SEPA y VERI*FACTU
Remesas, preaviso SEPA, mandato, QR y registro VERI*FACTU, rectificativas.
Marcadores vigilados: `verifactuQR` en index.html, `sepa_preaviso` en index.html, `verifactu` en api.php

### [parte] PDF en backend
Generacion PDF en PHP puro incorporada.
Marcadores vigilados: `pdf_` en api.php

### [parte] Manual y chatbots
Manual y chatbots de app, manual, documentacion, database y functions actualizados; boton flotante.
Marcadores vigilados: `ggChatSync` en index.html, `gg-chat` en manual.html, `Chatbot sigue el tema` en index.html

### [parte] Documentacion y LEEME
LEEME completo con version mas alta arriba descendiendo desde 2.0.0; zip con README, DISCLAIMER, INSTALACION, MANIFIESTO, SEPA-VALIDACION y SECURITY actualizados.
Marcadores vigilados: `Socios huerfanos` en LEEME_2.6.3.txt, `selector de temas` en LEEME_2.6.3.txt, `Ficha de registro` en LEEME_2.6.3.txt

### [parte] Version 2.6.4
Auditoria de huerfanos sin datos personales y validacion vfield/duplicados antes de insertar. QR VERI*FACTU en plantilla factura por defecto. Preaviso SEPA agrupado por socio, correos tras tx, antelacion configurable 0-30 con aviso sin bloqueo. Filtro de avisos con my_socio por email.
Marcadores vigilados: `detalleAudit` en api.php, `no válido en las fuentes` en api.php, `{{verifactu_qr}}` en api.php, `No se cumple la antelación` en api.php, `sepa_preaviso_dias` en index.html, `(int)(my_socio($u)??0)` en api.php

### [parte] Pertenencias documentado
Pertenencias es el historial socio-grupo. Estaba en los chatbots pero no explicado en el cuerpo del manual; anadido en seccion Grupos ES y CA y bot reforzado para que es pertenencias.
Marcadores vigilados: `no son objetos` en manual.html, `que es pertenencias` en index.html, `que es pertenencias` en manual.html

## Pendientes
- Bateria manual en servidor del usuario: php -l, cobro completo/parcial, devolucion, refacturacion tras anulacion, QR/PDF, preaviso SEPA, mandato modificado, recuperacion de huerfanos.
- Decidir si la ficha de lectura incorpora secciones de recibos/documentos sin entrar a editar.
- Exportacion integral de modulos relacionados propuesta para 2.6: no consta entregada.
- Diseno 3 de fichas unificadas/manual quedo pendiente tras Diseno 1 y 2.
- Cerrar paquete/release 2.6.3 solo tras hashes, archivos completos, manuales/chatbots y verificador en verde.

## Decisiones
- GestGam es de BojosXtu, entidad de salud mental; GPL, gratuito, instalacion guiada en hosting web, acceso por navegador/movil. GitHub: Lostmon/GestGam.
- Versiones: 2.6 tras 2.5.3; 2.6.1 revision; 2.6.2 seguridad; 2.6.3 base de trabajo. Correcciones sin subir version salvo indicacion.
- Sin pruebas automatizadas del proyecto; validacion con bateria manual y servidor del usuario, mas este verificador de marcadores.
- Si falta codigo o especificacion, se pide; no se inventa.
