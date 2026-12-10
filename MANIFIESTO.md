# Manifiesto BojosXtu GestGam

GestGam es la herramienta de gestión de la asociación BojosXtu: socios, grupos, actividades, voluntarios, economía, proyectos y documentos, en una sola aplicación. Estos principios no se negocian entre versiones.

## 1. Una sola pieza

Un solo `api.php` y un solo `index.html`. Cero dependencias, sin frameworks, sin construir nada. Si algo no cabe en el monolito, no entra. Así cualquiera puede subir la app a un hosting compartido con solo copiar archivos.

## 2. Sin perder nada

Cada versión conserva toda la funcionalidad anterior. Avanzar de versión nunca borra ni rompe lo que ya funcionaba.

## 3. Los datos mandan

La carpeta de datos es configurable y vive fuera de la web. Si la carpeta configurada no se puede usar, la app avisa en Ajustes y sigue funcionando con la anterior: nunca se queda muerta por un cambio de carpeta.

## 4. Privacidad

Cada rol ve solo lo que necesita. El administrador ve todo excepto los mensajes y recordatorios personales de los demás. Los datos personales se tratan según el RGPD: consentimiento, minimización, exportación y borrado.

## 5. Seguridad por defecto

HTTPS obligatorio, verificación en dos pasos, política de seguridad (CSP) con hashes, sesiones revocables, copias de seguridad y papelera con restauración. La seguridad no es una opción que se activa después.

## 6. App instalable, datos en el servidor

GestGam se instala como app (PWA) en móvil y ordenador, pero los datos viven siempre en el servidor. La cáscara puede funcionar sin red; los datos, nunca se guardan sin conexión.

## 7. El logo es un archivo

El logo es `logo.png`, un archivo junto a `index.html`, no código incrustado. Es también el icono de la app y el botón del menú.

## 8. Si no está documentado, no está hecho

El manual forma parte de la app y el chatbot responde desde él. Cada cambio que afecta al uso queda reflejado en el manual, en el changelog y en el chatbot.

## 9. La asociación publica

Las releases las publica la asociación. Este paquete es el código; la publicación es cosa de BojosXtu.
