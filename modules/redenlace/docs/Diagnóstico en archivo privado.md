# Diagnóstico en archivo privado

El módulo puede guardar eventos técnicos seleccionados en un archivo existente fuera del directorio público. El registro habitual de PrestaShop continúa activo. El archivo complementario no contiene credenciales, tokens, cuerpos de peticiones o respuestas, direcciones ni códigos QR.

1. Crear un archivo vacío fuera de `public_html`, por ejemplo `/home/USUARIO/redenlace.log`, con permiso `0600` y propiedad que permita escribir al proceso PHP de la tienda. La ruta es solo un ejemplo; comprobarla en cPanel.
2. Subir el código del módulo a staging mediante el procedimiento habitual y abrir la configuración de RedEnlace en el back office.
3. En **Diagnóstico opcional**, introducir la ruta absoluta completa del archivo y guardar. El módulo comprueba que el archivo existe, es privado, escribible por PHP, no es un enlace simbólico y no está dentro de la raíz de PrestaShop ni del `DOCUMENT_ROOT` conocido.
4. Descargar el archivo mediante SFTP cuando se produzca uno de los eventos registrados. No se escribe una línea al guardar la configuración.

El archivo utiliza una línea JSON por evento, con fecha UTC, nombre fijo de evento, identificador numérico de carrito o transacción y, cuando corresponde, estado HTTP y `Retry-After` numérico. Los eventos principales cubren errores de inicio de pago, verificación, webhook, sincronización y marcado de revisión. No se guardan respuestas completas del proveedor, por lo que el archivo no determina necesariamente la causa de un HTTP 429.

Si la ruta se deja vacía, no se escribe archivo. Si posteriormente el archivo no está disponible, el registro de PrestaShop continúa; para errores de inicio el módulo registra además que el archivo de diagnóstico no está disponible. `0600` no garantiza que PHP pueda escribir: también se necesita que su usuario efectivo sea el propietario y pueda atravesar los directorios superiores. No usar `0777`. La rotación y el tamaño del archivo deben administrarse mediante las herramientas del hosting.

Validación local:

```sh
php tests/test-file-logger.php
find modules/redenlace -type f -name '*.php' -exec php -l {} \;
```

El resultado real depende de la configuración de cPanel, PHP y del servidor web; comprobar el acceso privado y la escritura en staging antes de usarlo con datos reales.
