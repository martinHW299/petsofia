# Prueba de Capture Context en sandbox

Esta prueba genera localmente el JWT de autenticación y solicita una sesión Microform con Postman. No crea pedidos ni procesa pagos. El módulo de checkout permanece en vista previa.

## Datos necesarios

- `CYBERSOURCE_KEY_OWNER_MERCHANT_ID`: merchant ID que creó la clave. Confirmar este dato en Key Management; no asumir que el Account ID es necesariamente el propietario de la clave.
- `CYBERSOURCE_MERCHANT_ID`: merchant ID transaccional; probar `redenlace_000009`, sujeto a validación.
- `CYBERSOURCE_KEY_ID` y `CYBERSOURCE_SHARED_SECRET`: valores de la clave REST Shared Secret de sandbox. El secreto debe ser Base64.
- `CYBERSOURCE_TARGET_ORIGIN`: origen HTTPS del staging de Tasmita, por ejemplo `https://staging.ejemplo.com` o `https://staging.ejemplo.com:8443`, sin ruta ni barra final. Usar el origen real donde se cargará Microform; no usar el dominio de producción para esta prueba.

## Generación y prueba

Desde la raíz del repositorio, en una terminal local privada (macOS/zsh), asignar las variables sin escribir sus valores en el historial:

```sh
read 'CYBERSOURCE_KEY_OWNER_MERCHANT_ID?Merchant ID propietario de la clave: '
read 'CYBERSOURCE_MERCHANT_ID?Merchant ID transaccional: '
read 'CYBERSOURCE_KEY_ID?Key ID: '
read -s 'CYBERSOURCE_SHARED_SECRET?Shared Secret Base64: '
echo
read 'CYBERSOURCE_TARGET_ORIGIN?Origen HTTPS de staging: '
export CYBERSOURCE_KEY_OWNER_MERCHANT_ID CYBERSOURCE_MERCHANT_ID CYBERSOURCE_KEY_ID CYBERSOURCE_SHARED_SECRET CYBERSOURCE_TARGET_ORIGIN
php modules/cybersource/tests/generate-capture-context.php
```

1. Importar `modules/cybersource/tests/capture-context.postman_collection.json` en Postman.
2. Crear las variables `cybersource_jwt` y `capture_context_body` en un entorno local de Postman. Copiar en la primera solo el token después de `Bearer `; en la segunda, el cuerpo JSON completo generado en la terminal. Mantener los valores locales y no compartirlos ni sincronizarlos.
3. Enviar inmediatamente «Crear Capture Context». El JWT expira a los dos minutos y contiene un identificador único: generar uno nuevo para cada envío. El reloj del equipo debe estar sincronizado.
4. No modificar ni reformatear el cuerpo copiado: el JWT contiene el hash de esos bytes exactos. Si cambia el origen o el cuerpo, volver a generar ambos.
5. Tratar tanto el JWT de autorización como la respuesta Capture Context como datos sensibles de corta duración. No compartirlos en capturas, logs ni tickets. Borrar las variables locales y cerrar la terminal al terminar.

Una respuesta exitosa devuelve un Capture Context firmado por CyberSource; esto no confirma que el checkout, 3DS o pagos estén habilitados o funcionando. Un error de autenticación puede deberse a credenciales, propietario de la clave, MID, reloj o firma; una respuesta de error debe revisarse sin divulgar credenciales ni tokens. La habilitación de Microform y las redes contratadas requieren validación con el proveedor.

El script es únicamente CLI y no debe distribuirse en un sitio público. No se necesita archivo `.env` ni almacenar credenciales en el repositorio. La versión PHP del servidor aún debe verificarse; el generador requiere PHP 7 o superior y usa `random_bytes`.

Referencias: [JWT con Shared Secret](https://developer.cybersource.com/docs/cybs/en-us/platform/developer/all/rest/rest-getting-started/restgs-jwt-shared-secret-intro/restgs-jwt-con-shared-secret-intro.html) y [Capture Context API](https://developer.cybersource.com/docs/cybs/en-us/digital-accept-flex/developer/all/rest/digital-accept-flex/microform-integ-v2/micro-v2-reference/flex-capture-context-api-intro.html).
