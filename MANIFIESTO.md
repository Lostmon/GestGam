## Manifiesto BojosXtu GestGam

GestGam es la herramienta de gestión de la asociación BojosXtu: socios, grupos, actividades, voluntarios, economía, proyectos y documentos, en una sola
aplicación. Estos principios no se negocian entre versiones. Versión vigente: **2.6.2**.

## 1. Una sola pieza

Un solo `api.php` y un solo `index.html`. Cero dependencias, sin frameworks, sin construir nada. Si algo no cabe en el monolito, no entra: también Datos y documentos (DDE) vive dentro de los monolitos, sin archivos sueltos. Así cualquiera puede
subir la app a un hosting compartido con solo copiar archivos.

## 2. Sin perder nada

Cada versión conserva toda la funcionalidad anterior. Avanzar de versión nunca borra ni rompe lo que ya funcionaba. Lo vinculado no se borra: se desactiva, para no romper enlaces ni historia.

## 3. Los datos mandan

La carpeta de datos es configurable y vive fuera de la web. Si la carpeta configurada no se puede usar, la app avisa en Ajustes y sigue funcionando con la
anterior: nunca se queda muerta por un cambio de carpeta.

## 4. Privacidad

Cada rol ve solo lo que necesita. El administrador ve todo excepto los mensajes y recordatorios personales de los demás. Los datos personales se tratan según el
 RGPD: consentimiento, minimización, exportación y borrado. Sin datos de salud: la app avisa ante palabras clínicas y solo guarda con confirmación expresa registrada.

## 5. Seguridad por defecto

HTTPS obligatorio, verificación en dos pasos, política de seguridad (CSP) con hashes, sesiones revocables, copias de seguridad y papelera con restauración. La
seguridad no es una opción que se activa después. Ante la duda fiscal, se bloquea: un registro VERI*FACTU no se modifica ni se borra, y si no se puede verificar, la operación no sigue.

## 6. Un ingreso, una vez

Recibos, facturas y remesas forman un solo circuito contable: cada euro se contabiliza una sola vez, se facture antes o después de cobrar, y las devoluciones concilian el conjunto de cobros de la factura.

## 7. App instalable, datos en el servidor

GestGam se instala como app (PWA) en móvil y ordenador, pero los datos viven siempre en el servidor. La cáscara puede funcionar sin red; los datos, nunca se
guardan sin conexión.

## 8. El logo es un archivo

El logo es `logo.png`, un archivo junto a `index.html`, no código incrustado. Es también el icono de la app y el botón del menú.

## 9. Si no está documentado, no está hecho

El manual forma parte de la app y el chatbot responde desde él. Cada cambio que afecta al uso queda reflejado en el manual, en el changelog y en el chatbot. El changelog va completo, de la versión más alta a la más baja.

## 10. La asociación publica

Las releases las publica la asociación. Este paquete es el código; la publicación es cosa de BojosXtu. Licencia GPL-2.0: compartir y aportar a la comunidad.


> **docs-internas/**: `database.html` y `functions.html` describen la estructura interna de GestGam. Esa carpeta **no se sube al servidor de producción**.
