# Flex Microform v2: fase 1 sandbox

La opción de tarjeta existente abre una página del módulo con campos de número y código de seguridad alojados por Microform. El formulario envía solamente el Transient Token al servidor, donde se comprueba su firma y se descarta. Esta fase no ejecuta autorización ni captura, no crea pedidos y no conserva el token. El nombre del titular se valida en el navegador y se descarta en esta fase.

## Configuración del entorno de pruebas

Habilitar la vista previa del módulo en Back Office exclusivamente en staging. Configurar en el proceso PHP del servidor, fuera del directorio público y sin incluirlas en el paquete del módulo:

- `CYBERSOURCE_MERCHANT_ID`: MID transaccional de sandbox.
- `CYBERSOURCE_KEY_ID` y `CYBERSOURCE_SHARED_SECRET`: credenciales REST Shared Secret de sandbox.
- `CYBERSOURCE_KEY_OWNER_MERCHANT_ID`: MID propietario de la clave. Puede omitirse únicamente si coincide con el MID transaccional, como en la prueba facilitada.
- `CYBERSOURCE_TARGET_ORIGIN`: origen HTTPS exacto del staging, por ejemplo `https://tasmita.com`, sin barra final, ruta ni comodines. Debe coincidir con el origen del navegador y el host de la solicitud. El módulo rechaza `petsofia.bo` y sus subdominios como origen.

El host API está restringido a `apitest.cybersource.com`. Se solicita VISA, la red incluida en la prueba sandbox existente. La configuración PHP debe exponer estas variables al proceso web, no solo a la terminal. Deben estar disponibles cURL, OpenSSL y `random_bytes`, y el reloj debe estar sincronizado.

## Seguridad y operación

El backend verifica el carrito, cliente, sesión, CSRF, HTTPS y origen antes de solicitar un Capture Context. Valida su firma RS256 con la clave pública recuperada del endpoint oficial sandbox, verifica origen, vencimiento y la ubicación de la biblioteca, y usa la clave del contexto para validar el Transient Token recibido. El contexto público de verificación se vincula al carrito y cliente mediante la cookie protegida de PrestaShop; iniciar otra sesión en el mismo navegador invalida la anterior. El Capture Context y los tokens no se registran ni almacenan deliberadamente.

La página carga la biblioteca e integridad entregadas por CyberSource para cada contexto y crea los campos protegidos. Al expirar la sesión se permite generar otra. Usar solamente números de prueba autorizados por CyberSource.

No distribuir `.certs`, `cybersource-sandbox`, `tests` ni archivos de configuración privados. Existe un archivo PEM bajo `modules/cybersource/.certs`: hay que moverlo fuera del árbol público mediante el procedimiento seguro del servidor antes de copiar o publicar el módulo. Se añadieron reglas `.htaccess` para Apache como protección adicional, pero no se aplican en Nginx ni cuando Apache ignora estos archivos. Las restricciones CLI de los scripts PHP no impiden que un servidor web sirva directamente un PEM; configurar además el servidor para denegar acceso a archivos privados y evitar registrar cuerpos HTTP, cabeceras de autorización y tokens.

## Verificación

Las pruebas locales se ejecutan con `php modules/cybersource/tests/test-sandbox-authentication.php`, `php modules/cybersource/tests/test-jwt-verifier.php`, `php modules/cybersource/tests/test-microform-service.php`, `php modules/cybersource/tests/test-checkout-preview.php` y `find modules/cybersource -type f -name '*.php' -exec php -l {} \;`. Para JavaScript: `node --check modules/cybersource/views/js/microform.js` y `node modules/cybersource/tests/test-microform-frontend.js`. El controlador se comprueba con `php modules/cybersource/tests/test-controller-fixture.php valid` y los casos `cart`, `token`, `origin`, `csrf`.

Validar en staging real: activación del módulo, carrito y checkout, carga de biblioteca bajo la CSP del sitio, tarjetas sandbox, vencimiento y recuperación de errores, verificación del token, ausencia de pedido y pruebas con PHP 7.4. La prueba previa por CLI de `/microform/v2/sessions` no sustituye esta validación integrada.

Referencias: [Capture Context y claves](https://developer.cybersource.com/docs/cybs/en-us/digital-accept-flex/developer/all/rest/digital-accept/microform-integ-v2/microform-integ-getting-started-v2/validate-capture-context-microv2.html) y [validación del Transient Token](https://developer.cybersource.com/docs/cybs/en-us/digital-accept-flex/developer/all/rest/digital-accept/microform-integ-v2/microform-integ-getting-started-v2/setting-up-client-side-v2/validating-the-transient-token-v2.html).
