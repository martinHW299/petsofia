# Especificación técnica — Módulo de pagos con tarjetas Cybersource para PrestaShop

> **Proyecto:** Petsofia — Pasarelas de pago  
> **Módulo propuesto:** `cybersource`  
> **Plataforma:** PrestaShop 1.7.8.2  
> **Estado:** Diseño técnico inicial / inicio de desarrollo  
> **Fecha:** 28 de noviembre de 2026  
> **Base documental:** `payer-auth.pdf`, *Cybersource Payer Authentication REST API Developer Guide*, versión 26.11.02 (359 páginas).  
> **Alcance:** Tarjetas de **crédito y débito** admitidas y habilitadas para el comercio por su adquirente/procesador. No se presume que todas las redes o emisores estén habilitados.

## 1. Propósito

Implementar un **segundo módulo de pago**, independiente de `redenlace`, que permita realizar pagos con tarjetas de crédito y débito desde el checkout de Petsofia, mediante servicios de Cybersource, con autenticación **EMV 3-D Secure**, autorización financiera y actualización fiable de los pedidos en PrestaShop.

El objetivo funcional es equivalente al del proyecto QR: **permitir que el comprador seleccione un medio de pago, complete la operación de forma segura y que PrestaShop refleje el resultado real y verificable**. La implementación, los estados técnicos y las credenciales de cada proveedor se mantienen aislados.

### 1.1. Dentro del alcance

- Instalación, activación, desactivación y configuración del módulo `cybersource` en Back Office.
- Método «Tarjeta de crédito o débito» en el checkout, mediante los mecanismos de módulos de pago de PrestaShop 1.7.8.2.
- Integración del proceso 3-D Secure de Cybersource para navegadores web.
- Integración de autorización de pago; definición expresa de captura inmediata o diferida antes de implementar la transición final de pedido.
- Registro interno de operaciones, errores saneados, reintentos controlados e identificadores para auditoría.
- Tratamiento de aprobación, rechazo, autenticación con desafío, cancelación de cliente, timeout y resultado desconocido.
- Validación sandbox e integración con órdenes reales de prueba de PrestaShop.
- Separación estricta de sandbox y producción.

### 1.2. Fuera de alcance de la primera entrega, salvo decisión expresa

- Pagos recurrentes, suscripciones, pagos en cuotas e instrumentos alternativos.
- Billeteras digitales (por ejemplo, Google Pay) y SDK de aplicaciones nativas Android/iOS.
- Almacenamiento de tarjetas para compras futuras.
- Devoluciones y anulaciones automáticas en Back Office: quedan como extensión posterior **y requieren documentación de Payments**.
- Cualquier supuesto de «webhook de pago» cuya existencia, contrato y firma no estén verificados con la documentación correspondiente.

## 2. Relación con el módulo QR existente

| Dimensión | `redenlace` (QR) | `cybersource` (tarjetas) |
|---|---|---|
| Medio de pago | Código QR | Tarjeta de crédito/débito |
| Integración | RedEnlace QR Simple V2 | Cybersource REST API + EMV 3-D Secure |
| Configuración | Credenciales y URLs RedEnlace | Credenciales y URLs Cybersource |
| Ruta de checkout | Opción de pago QR | Opción independiente de tarjeta |
| Registro de operaciones | Tabla/s propias del módulo QR | Tabla/s propias del módulo de tarjetas |
| Confirmación | Webhook QR + consulta/conciliación | Resultado de autorización/captura verificado mediante API y mecanismo de consulta documentado |
| Activación/desinstalación | Independiente | Independiente |

**Reglas de aislamiento:**
1. `cybersource` no modifica código, credenciales ni tablas `ps_redenlace_*`.
2. No reutilizar `REDENLACE_CRON_TOKEN`, Client ID/Secret de RedEnlace ni su lógica de webhook.
3. Ambos módulos podrán aparecer como opciones distintas en el paso «Pago» del checkout si están activados y cumplen restricciones de moneda/país/contexto.
4. Cada transacción debe vincularse al carrito, pedido (cuando exista), importe, moneda y proveedor que la originó.
5. No se comparten interpretaciones de estados técnicos entre QR y tarjeta sin una traducción explícita a estados de PrestaShop.

## 3. Fuente y límites de la documentación

### 3.1. Respaldado por `payer-auth.pdf`

| Tema | Páginas del PDF |
|---|---|
| Alcance del documento y referencias complementarias | 13–14 |
| Conceptos 3-D Secure, frictionless/challenge | 16–22 |
| Alta y habilitación del comercio para Payer Authentication | 23–25 |
| Hosts de prueba/producción y endpoints | 25–26 |
| Flujo Direct API y prerrequisitos | 28–29 |
| Setup | 30–33 |
| Device Data Collection | 34–40 |
| Check Enrollment | 41–47 |
| Challenge / Step-Up iframe | 48–53 |
| Validation | 54–57 |
| Vínculo entre autenticación y autorización | 58–62 |
| Ejemplos combinados con autorización | 104–119 |
| Ejemplos de integración con tokens Flex Microform | 183–193 |
| Casos de prueba 3-D Secure | 244–325 |

**Precisión esencial:** el PDF incluye `POST /pts/v2/payments` y ejemplos combinados de autenticación/autorización, pero **no reemplaza** el manual completo de Payments ni el de firma de llamadas REST. Un resultado `AUTHENTICATION_SUCCESSFUL` **no equivale** a un pago autorizado, capturado o liquidado.

### 3.2. Documentación adicional requerida antes de cerrar la integración

- **Getting Started with REST:** mecanismo de autenticación de llamadas REST, generación y gestión de claves, encabezados/firma y errores de transporte.
- **Payments API / Payments Developer Guide:** solicitudes y respuestas de autorización, captura, consulta de pagos, void, refund, errores y políticas de reintento/idempotencia.
- **Flex Microform / Flex API:** creación del instrumento/token en campos alojados, requisitos de navegador y procesamiento del token; *Payer Authentication* solo documenta cómo **consumir** tokens Flex en autenticación.
- **Documentación de eventos/notificaciones**, solo si la cuenta dispone de un mecanismo aplicable al resultado financiero.
- **Aprobación comercial/técnica:** MID de Cybersource de sandbox y producción, habilitación 3DS, tarjetas, moneda BOB, procesador/adquirente y posibilidad de capturar pagos. No deducir estas habilitaciones del PDF genérico.

## 4. Arquitectura propuesta

```text
COMPRADOR / CHECKOUT PRESTASHOP 1.7.8.2
       |
       +--> Método 1: QR ----------> módulo redenlace (existente)
       |
       +--> Método 2: Tarjeta -----> módulo cybersource (nuevo)
                                         |
                       Campos de tarjeta tokenizados (objetivo: Flex Microform)
                                         |
                          PHP backend / servicios de Cybersource
                                         |
                      +------------------+------------------+
                      |                  |                  |
                    Setup             3DS Auth          Payments API
                      |                  |                  |
                 DDC iframe       challenge/validate  autorización/captura
                      |                  |                  |
                      +------------------+------------------+
                                         |
                          Validador de resultado financiero
                                         |
                            Registro transaccional propio
                                         |
                       Creación/actualización de pedido PrestaShop
```

**Decisión de diseño recomendada [inferencia técnica]:** adoptar captura de datos con **Flex Microform**, de forma que los datos sensibles de tarjeta se introduzcan en campos controlados por el proveedor y la aplicación trabaje con un token transitorio. Esto reduce exposición respecto de recibir PAN/CVV directamente en el servidor PHP, pero **no elimina** la necesidad de evaluación PCI DSS y una configuración correcta del checkout.

> **Puerta de decisión A:** no implementar un formulario HTML propio de PAN/CVV ni almacenarlos en PrestaShop sin revisión de cumplimiento, arquitectura y proveedor. El PDF incluye ejemplos con PAN para explicar los servicios, pero esos ejemplos no autorizan un diseño de captura inseguro.

## 5. Interfaces y endpoints documentados

### 5.1. Hosts

```text
SANDBOX:    https://apitest.cybersource.com
PRODUCCIÓN: https://api.cybersource.com
```

El sandbox de **PrestaShop** está en el servidor de pruebas de **Tasmita**. El dominio **petsofia.bo** corresponde exclusivamente a producción: no usarlo para callbacks/return URLs ni pruebas de sandbox.

### 5.2. Endpoints

| Fase | Método / ruta | Uso |
|---|---|---|
| Setup | `POST /risk/v1/authentication-setups` | Inicia la sesión de autenticación; devuelve `accessToken`, `deviceDataCollectionUrl` y `referenceId` (págs. 30–32). |
| Check Enrollment | `POST /risk/v1/authentications` | Solicita evaluación 3DS; respuesta frictionless, challenge o fallo (págs. 41–46). |
| Validation | `POST /risk/v1/authentication-results` | Verifica el resultado después de un challenge (págs. 54–56). |
| Payments | `POST /pts/v2/payments` | Endpoint de pagos/autorizar; el PDF incluye casos de combinación con autenticación (págs. 58–62, 104–119). |

**No inventar rutas** para capture/refund/void/search: incorporarlas solo tras examinar la guía Payments y validar cuáles aplica al contrato del comercio.

### 5.3. Datos relevantes del 3DS

- Setup: la guía contempla información de tarjeta cifrada o token; devuelve `consumerAuthenticationInformation.accessToken`, `.deviceDataCollectionUrl`, `.referenceId`.
- DDC: POST del JWT hacia la URL **recibida en la respuesta**, mediante iframe oculto (págs. 34–40). No fijar en código una URL cardinal de ejemplo como si fuera universal.
- Check Enrollment: `referenceId`, `returnUrl`, importe, moneda, datos de facturación, información del dispositivo y medio de pago/token.
- Challenge: `stepUpUrl` + `accessToken`; el iframe debe abrirse oportunamente (la guía indica un margen de 30 s desde la respuesta de enrollment, pág. 49).
- Validation: `authenticationTransactionId`; si el challenge es satisfactorio, conservar para autorización los valores 3DS pertinentes (por ejemplo ECI, CAVV o AAV/UCAF, DS Transaction ID, versión 3DS), según esquema y procesador.
- El PDF señala una **vigencia de 15 minutos para tokens Flex Microform** (pág. 183): contemplar regeneración cuando expiren, sin intentar reutilizarlos.

## 6. Máquina de estados funcional y financiera

### 6.1. Estados internos propuestos del módulo (diseño, no códigos oficiales de Cybersource)

| Estado interno | Significado | Estado de pedido |
|---|---|---|
| `INITIATED` | Intento creado y vinculado al carrito | No marcar pagado |
| `TOKENIZED` | Token de tarjeta disponible | No marcar pagado |
| `AUTHENTICATING` | Proceso 3DS en curso | No marcar pagado |
| `CHALLENGE_REQUIRED` | Espera verificación del banco | No marcar pagado |
| `AUTHENTICATED` | Titular autenticado | **No marcar pagado** |
| `AUTHORIZATION_PENDING` | Solicitud financiera enviada / en evaluación | No marcar pagado |
| `AUTHORIZED` | Autorización confirmada; captura pendiente si aplica | Estado específico por decidir |
| `CAPTURED` | Captura confirmada según API | Puede pasar a pago aceptado conforme a política comercial |
| `DECLINED` | Rechazo financiero o 3DS no superado | Fallido / permitir nuevo intento |
| `CANCELED` | Operación abortada por el comprador | No pagado |
| `UNKNOWN` | Timeout, respuesta ambigua o estado no verificable | **No marcar pagado; conciliar** |

**Nota:** la correspondencia `AUTHORIZED`/`CAPTURED` con estados de PrestaShop depende del modelo financiero elegido (captura inmediata frente a captura posterior). No presuponer una liquidación por el solo hecho de obtener autorización.

### 6.2. Estados documentados de Payer Authentication

- `PENDING_AUTHENTICATION`: se requiere **Step-Up**; típicamente `PARes = C`.
- `AUTHENTICATION_SUCCESSFUL`: autenticación completada sin challenge o después de validación; típicamente `PARes = Y`.
- Autenticación intentada (`PARes = A`): tratar según el contrato/criterios del adquirente, preservando los datos 3DS pertinentes.
- No inscrita/no disponible (`VERes = B/U`, `PARes = U`): el PDF describe escenarios donde podría continuar la autorización sin desplazamiento de responsabilidad; requiere política explícita del comercio.
- `AUTHENTICATION_FAILED` (`PARes = N/R`): no continuar a autorización en los escenarios de rechazo señalados por la guía.

**No traducir `AUTHENTICATION_SUCCESSFUL` automáticamente a `PS_OS_PAYMENT`**. La operación financiera es independiente.

## 7. Flujo del comprador (versión inicial)

1. El comprador arma el carrito y llega al paso «Pago».
2. Selecciona **Tarjeta de crédito o débito — Cybersource**; QR permanece como alternativa independiente.
3. PrestaShop obtiene el importe y moneda **desde el servidor**, nunca desde un valor manipulable por el navegador.
4. El frontend obtiene un token transitorio mediante la solución segura de captura seleccionada (objetivo: Flex Microform).
5. El backend crea un **intento de pago único** asociado al carrito y a su huella de importe/moneda.
6. El backend solicita **Setup** y el navegador ejecuta **Device Data Collection** en iframe oculto.
7. El backend solicita **Check Enrollment** cuando la recolección finaliza o después de controlar el timeout documentado.
8. Si se solicita **challenge**, se muestra el iframe del emisor y posteriormente el backend invoca **Validation**.
9. Una autenticación válida habilita la **solicitud de autorización financiera**, según los datos retornados por 3DS y la API Payments.
10. El backend valida el estado financiero comunicado por Cybersource; captura de forma inmediata solo si el modo confirmado lo exige y los servicios lo permiten.
11. Se crea o actualiza el pedido de PrestaShop **una sola vez** mediante una operación idempotente y una asociación verificable carrito ↔ intento ↔ operación del proveedor ↔ pedido.
12. Se muestra confirmación únicamente cuando existe un resultado que sustenta ese estado; ante duda, se informa «Estamos verificando el pago» y se conserva para conciliación.

### 7.1. Retorno de 3DS no es confirmación de cobro

El `returnUrl` del Step-Up recibe información para finalizar la **autenticación** (por ejemplo el Transaction ID). Es distinto de un supuesto webhook de **pago**. La decisión de marcar un pedido pagado debe venir del resultado financiero comprobado en el backend, no del redirect ni de JavaScript.

## 8. Estructura propuesta del módulo

> Estructura objetivo susceptible de ajuste tras revisar APIs, versión PHP del servidor y convenciones del código local. **No representa archivos ya desarrollados.**

```text
modules/
└── cybersource/
    ├── cybersource.php                 # Clase principal: instalación, hooks, BO, paymentOptions
    ├── config.xml                       # Metadatos del módulo, si se utiliza
    ├── controllers/
    │   └── front/
    │       ├── payment.php              # Presentación / preparación segura de checkout
    │       ├── initiate.php             # Inicio de intento y setup/autenticación
    │       ├── return3ds.php            # Recepción de retorno del challenge
    │       ├── result.php               # Vista de resultado, consultada desde backend
    │       └── retry.php                # Reintento controlado
    ├── src/
    │   ├── Client/CybersourceRestClient.php
    │   ├── Service/PaymentAttemptService.php
    │   ├── Service/PayerAuthenticationService.php
    │   ├── Service/PaymentAuthorizationService.php
    │   ├── Service/PaymentReconciliationService.php
    │   ├── Security/RequestSigner.php
    │   ├── Security/ReturnValidator.php
    │   └── Repository/TransactionRepository.php
    ├── views/
    │   ├── templates/front/
    │   ├── templates/hook/
    │   ├── js/
    │   └── css/
    ├── sql/
    │   ├── install.sql
    │   └── uninstall.sql
    └── README.md
```

**Criterios de implementación:**
- Usar `PaymentModule` y hooks de opciones de pago compatibles con PrestaShop 1.7.8.2.
- Evitar lógica de negocio extensa en controladores; delegar a servicios.
- Validar los parámetros de todos los controladores públicos (sesión/contexto, carrito, token propio, expiración y pertenencia del intento).
- Gestionar el `returnUrl` del iframe y la transición de estado de forma server-side; no considerar confiables parámetros arbitrarios de la URL.
- Diseñar el módulo para **PHP 7.4** solo si se confirma que esa es la versión efectiva del servidor de despliegue; no introducir dependencias sin verificar compatibilidad.
- Al desinstalar, **no borrar automáticamente históricos financieros** sin política de conservación/consentimiento expreso.

## 9. Persistencia propuesta

### 9.1. Tabla lógica `ps_cybersource_transaction`

> Usar el prefijo real de la instalación (`_DB_PREFIX_`); `ps_` es solo ilustrativo.

| Campo lógico | Propósito |
|---|---|
| `id_cybersource_transaction` | Identificador interno |
| `id_cart` | Carrito PrestaShop |
| `id_order` | Pedido, inicialmente nullable |
| `attempt_uuid` | Clave idempotente interna única |
| `client_reference_code` | Referencia enviada a Cybersource |
| `provider_authentication_id` | Identificador de autenticación, si aplica |
| `provider_payment_id` | Identificador de pago/autorización |
| `amount` | Importe congelado y validado |
| `currency` | ISO de moneda |
| `environment` | `sandbox` / `production` |
| `status_internal` | Estado de la máquina de estados |
| `auth_status` | Resultado 3DS, independiente del financiero |
| `financial_status` | Resultado de autorización/captura |
| `failure_code` | Código técnico no sensible |
| `created_at`, `updated_at` | Trazabilidad |

**Reglas:**
- Índice único sobre `attempt_uuid`; índices por `id_cart`, `id_order` y `provider_payment_id` cuando exista.
- Evitar pedidos duplicados ante doble clic, reintento de navegador o devolución repetida del challenge.
- No registrar PAN completo, CVV/CVC, JWT de sesión, tokens de tarjeta, encabezados firmados, claves ni respuestas sin sanitizar.
- Registrar solo metadatos 3DS estrictamente necesarios, según políticas de retención y cumplimiento.
- No confiar en una sola llamada HTTP para resolver casos de respuesta desconocida.

## 10. Configuración de Back Office

**Diseño funcional recomendado**: ofrecer al administrador únicamente ajustes necesarios; no mostrar campos internos como `returnUrl`, `stepUpUrl`, parámetros del iframe, webhook ficticio o moneda libre si la tienda ya los determina.

| Campo | Editable | Observación |
|---|---|---|
| Habilitar módulo | Sí | Toggle general |
| Ambiente | Sí | Sandbox / Producción |
| Merchant ID (Cybersource MID) | Sí | Asignado por proveedor; **distinto** de un MID bancario cuando corresponda |
| Identificador de clave REST | Sí, protegido | Nombre exacto pendiente de guía de autenticación |
| Secreto/clave de firma REST | Sí, protegido | Oculto; nunca devolver al frontend; cifrado o protección apropiada en servidor |
| Modo de captura | Condicionado | Inmediata/diferida solo después de validar contrato y Payments API |
| Modo de diagnóstico | Sí, limitado | Log sin datos sensibles |

**Automático / no editable por el cliente:**
- Host del API según ambiente, utilizando valores documentados y lista permitida.
- URLs de retorno de 3DS generadas a partir del dominio y las rutas del módulo en el entorno correcto.
- Importe/moneda calculados desde carrito/orden.
- Campos técnicos 3DS; `referenceId`, access tokens, URL de DDC y challenge son valores **dinámicos** por transacción.

**Pendiente de confirmar:** credenciales y método de firma definitivo, habilitación de Cybersource Payments/3DS, moneda `BOB`, redes de tarjetas, adquirente, país y campos obligatorios reales del comercio.

## 11. Seguridad y fiabilidad

1. **Datos de tarjeta**: evitar PAN/CVV en servidores, bases, sesiones, logs, analytics y controladores propios; preferir tokenización con campos alojados verificados.
2. **Firma de API**: implementar exactamente el esquema oficial REST; no reutilizar el OAuth de RedEnlace ni crear un esquema de firma supuesto.
3. **HTTPS**: obligatorio en checkout, endpoints de retorno y comunicaciones externas; aplicar lista permitida de destinos para DDC/Step-Up derivados de respuestas oficiales.
4. **CSRF, sesión y ownership**: validar que quien inicia la operación corresponde al carrito; comprobar acceso sin utilizar exclusivamente `id_cart` o URL pública.
5. **Montos**: validar en servidor importe, moneda, carrito y estado antes de autorizar; no confiar en parámetros JS.
6. **Idempotencia**: evitar múltiples autorizaciones por doble clic, errores de red o recarga; verificar estado previo antes de repetir solicitudes monetarias.
7. **Transiciones atómicas**: actualizar intento y orden con control de concurrencia. Una operación aprobada no debe «volver» a pendiente por una respuesta vieja.
8. **Resultados ambiguos**: si hay timeout tras enviar autorización, consultar el estado antes de reintentar el cargo.
9. **Protección de secretos**: en almacenamiento y logs, con acceso mínimo; respaldos y exportaciones no deben exponerlos.
10. **Cumplimiento**: revisar PCI DSS y requisitos del proveedor; el uso de tokenización no garantiza por sí mismo una categoría de cumplimiento.
11. **Telemetría**: registrar `attempt_uuid`, ID de carrito/pedido, ID del proveedor, fase, duración y error técnico saneado.
12. **Separación ambiental**: jamás mezclar claves, MIDs, URLs ni órdenes de sandbox con producción.

## 12. Pruebas y criterios de aceptación

### 12.1. Pruebas funcionales mínimas

- Módulo instalado y visible únicamente donde corresponde; QR continúa funcionando.
- Credenciales guardadas persisten y se pueden actualizar sin mostrar el secreto.
- El checkout calcula en servidor el mismo importe/moneda que se autorizará.
- Setup responde y DDC completa o se trata su timeout sin romper la compra.
- Autenticación **frictionless exitosa**.
- **Challenge exitoso** con validación posterior.
- **Challenge fallido**, rechazo y autenticación no disponible manejados correctamente.
- Autorización aprobada, rechazada, error HTTP y timeout con política de reintento.
- Varios clics o callbacks repetidos no crean cargos ni pedidos duplicados.
- Pedido reflejado correctamente en Back Office **solo según resultado financiero**.
- La opción QR y sus tablas siguen intactas tras instalar/desinstalar `cybersource`.
- Ningún log o registro contiene datos de tarjeta o secretos.

### 12.2. Matriz de pruebas 3-D Secure basada en PDF

La guía contiene escenarios específicos, incluidos: frictionless exitosa/no exitosa, unavailable, rejected, errores de enrollment, timeouts, step-up exitoso/fallido/no disponible y bypass (págs. 246–313). Para la primera entrega seleccionar casos que cubran los flujos críticos y después completar la matriz contractual de redes aceptadas.

### 12.3. Criterios de salida a producción

- Validación integral en **PrestaShop sandbox Tasmita**, utilizando cuentas de prueba de Cybersource.
- Revisión de seguridad y tratamiento de datos de tarjeta.
- Confirmación formal de credenciales y servicios productivos por Cybersource/adquirente.
- Prueba controlada en producción y evidencia de resultado financiero/pedido.
- Plan de rollback que permita desactivar **solo** `cybersource` sin afectar `redenlace`.

## 13. Fases de ejecución

### Fase 0 — Diseño y desbloqueos documentales

- [ ] Confirmar cuentas/MIDs Cybersource de sandbox y producción.
- [ ] Verificar habilitación de **Payer Authentication**, **Payments** y redes/moneda del comercio.
- [ ] Obtener documentación REST firma, Payments, Flex Microform y, si aplica, consultas de transacción.
- [ ] Definir **captura inmediata vs. diferida** y cuándo PrestaShop considera pagada la orden.
- [ ] Confirmar versión PHP, PrestaShop, tema/checkout y restricciones de hosting Tasmita.

**Entregable:** contrato de integración y mapeo de estados financieros verificados.

### Fase 1 — Esqueleto del módulo

- [ ] Crear carpeta `modules/cybersource/` y clase principal.
- [ ] Implementar install/uninstall, configuración BO y selección de ambiente.
- [ ] Registrar opción de pago por tarjeta en checkout sin ejecutar cobros.
- [ ] Crear esquema de base de datos y repositorios.
- [ ] Validar coexistencia con `redenlace`.

**Entregable:** módulo instalable, opción visible y configuración persistente.

### Fase 2 — Cliente REST y tokenización

- [ ] Implementar firma REST verificada con ejemplos oficiales.
- [ ] Integrar campos seguros/tokenización conforme a la guía Flex.
- [ ] Implementar creación de intentos y Setup 3DS.
- [ ] Probar DDC y observabilidad sin exponer información sensible.

**Entregable:** token + Setup + DDC funcionales en sandbox.

### Fase 3 — Autenticación 3DS completa

- [ ] Check Enrollment y análisis de estados.
- [ ] Challenge en iframe, return URL y Validation.
- [ ] Validar medidas de seguridad, expiración y escenarios negativos.

**Entregable:** autenticación frictionless/challenge en sandbox, sin marcar pedidos pagados.

### Fase 4 — Autorización financiera y orden PrestaShop

- [ ] Implementar `/pts/v2/payments` según Payments API.
- [ ] Incorporar señales/valores 3DS exigidos en autorización.
- [ ] Implementar modo de captura confirmado.
- [ ] Implementar mapeo financiero a estado PrestaShop y creación idempotente de orden.
- [ ] Añadir consultas de conciliación con endpoints **verificados**.

**Entregable:** flujo integral tarjeta → estado financiero confirmado → orden PrestaShop.

### Fase 5 — QA, hardening y liberación

- [ ] Ejecutar matriz funcional, seguridad, concurrencia y errores.
- [ ] Verificar no regresión de QR.
- [ ] Preparar configuración productiva segregada.
- [ ] Documentar instalación, operación, incidentes y rollback.

**Entregable:** versión candidata a producción validada.

## 14. Instrucciones para el agente de VSCode / AGENTS.md

El agente de desarrollo debe:

- Trabajar **exclusivamente** sobre el código local del nuevo módulo de tarjetas, salvo aprobación específica para una integración común.
- No modificar `redenlace` ni alterar su comportamiento QR.
- Proponer cambios por iteraciones pequeñas y verificables; indicar archivos afectados y pruebas ejecutadas.
- No generar payloads «productivos» de Payments, firmas REST o endpoints no presentes en la documentación analizada.
- No inventar credenciales ni marcar una autenticación 3DS como pago aprobado.
- No registrar PAN, CVV, tokens ni secretos en fixtures, capturas o logs.
- No ejecutar **commits, push, pull requests ni ninguna acción de Git/GitHub**: esas operaciones corresponden exclusivamente al usuario.
- Diferenciar inequívocamente **sandbox en Tasmita** de **producción en petsofia.bo**.
- Respetar la versión técnica real de PHP y PrestaShop antes de agregar dependencias.

## 15. Decisiones abiertas y riesgos

| Punto abierto | Riesgo si se omite | Bloquea |
|---|---|---|
| Credenciales Cybersource y acceso a sandbox | No se pueden validar solicitudes reales | Fase 2 |
| Método REST de firma | Solicitudes rechazadas o integración insegura | Fase 2 |
| Tokenización Flex o alternativa aprobada | Exposición de datos PAN/CVV | Fase 2 |
| Habilitación de Payments + 3DS + BOB | Flujo técnico válido pero cobro no disponible | Fase 4 |
| Captura inmediata/diferida | Pedido «pagado» antes de captura o fondos inmovilizados | Fase 4 |
| Consultas y recuperación ante timeout | Cobro duplicado o orden pendiente pese a un pago válido | Fase 4 |
| Mapeo de estados de PrestaShop | Pedidos inconsistentes | Fase 4 |
| Cumplimiento y soporte de la cuenta | Incumplimiento o fallos en producción | Go-live |

## 16. Definición de terminado (DoD)

El módulo `cybersource` estará **terminado** únicamente cuando:

1. Un comprador pueda elegir **tarjeta de crédito/débito** y completar un cobro real de prueba controlada, con autenticación 3DS cuando corresponda.
2. El servidor confirme el **resultado financiero** con Cybersource.
3. Un pedido de PrestaShop sea creado/actualizado **una única vez**, y su estado refleje correctamente autorización/captura según la política acordada.
4. Los rechazos, errores, retornos repetidos y respuestas inciertas no creen cobros ni pedidos duplicados.
5. El módulo QR `redenlace` continúe funcionando sin cambios.
6. La integración cumpla los controles de seguridad y tenga logs de auditoría sin datos sensibles.
7. Las pruebas sandbox, la evidencia funcional y el procedimiento de despliegue/rollback estén documentados.

## 17. Próximo paso recomendado

**Primera iteración de desarrollo:** crear el esqueleto de `modules/cybersource`, habilitar configuración persistente y mostrar la opción «Tarjeta de crédito o débito» en el checkout de PrestaShop, **sin procesar todavía tarjetas ni declarar pedidos pagados**. En paralelo, cerrar los puntos documentales de firma REST y tokenización que bloquean la fase siguiente.

---

### Referencias

- **Fuente primaria:** `payer-auth.pdf` — *Cybersource Payer Authentication REST API Developer Guide*, revisión **26.11.02**.
- **Secciones clave:** 3DS Direct API (págs. 28–62), integraciones Flex Microform en Payer Authentication (págs. 183–193), pruebas (págs. 244–325).
- **Fuentes complementarias por obtener:** Cybersource *Getting Started with REST*, *Payments API/Developer Guide*, *Flex Microform/Flex API*, y documentación de notificaciones/consulta si es aplicable.

**Convención epistemológica:** cuando el documento habla de endpoints, respuestas o requisitos EMV 3-D Secure, se trata de información de la fuente primaria. La estructura de carpetas, nombres de tablas, máquina de estados interna, fases y controles de PrestaShop son **propuestas de diseño** para el proyecto, sujetas a revisión durante la implementación.
