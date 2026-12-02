# Revisión técnica del rediseño QR para PrestaShop 1.7.8.2

**Estado:** análisis previo; no autoriza ni implementa el rediseño. Complementa [Diagnóstico y alcance](Diagnóstico%20y%20alcance%20del%20flujo%20QR.md). Las observaciones del núcleo se contrastaron con el código oficial etiquetado `1.7.8.2`; la instalación de Tasmita podría tener overrides o módulos que cambien su comportamiento y debe probarse por separado.

**Decisión posterior:** el rediseño inicial no requiere cron; usa webhook y verificación bajo demanda desde Front Office o Back Office. El cron existente es opcional para la nueva arquitectura. Sus límites y el procedimiento manual están en la [especificación de implementación](Especificación%20de%20implementación%20del%20rediseño%20QR.md).

**Alcance ajustado:** esta revisión conserva los riesgos identificados, pero las propuestas de auditoría y coordinación avanzada que aparecen más abajo no son requisitos de la versión inicial. La especificación vigente prioriza las entidades existentes de PrestaShop y la tabla de transacciones del módulo.

## 1. Hallazgos comprobados y sus consecuencias

### Pedido, paquetes y pago inicial

- En [PaymentModule.php 1.7.8.2](https://github.com/PrestaShop/PrestaShop/blob/1.7.8.2/classes/PaymentModule.php), `validateOrder()` comprueba el carrito, recorre sus paquetes y puede crear **más de un pedido** con una misma referencia. No se puede diseñar suponiendo que `id_cart` identifica siempre un único pedido.
- La misma función registra `OrderPayment` si el estado inicial tiene `logable` activo. El estado pendiente instalado por RedEnlace actualmente usa `logable=false`, `paid=false`, `invoice=false` y `delivery=false`. Las propiedades reales deben verificarse también en los estados existentes de la instalación, porque pueden haberse editado.
- Los pagos se relacionan mediante la referencia del pedido: [Order.php 1.7.8.2](https://github.com/PrestaShop/PrestaShop/blob/1.7.8.2/classes/order/Order.php) implementa `getOrderPaymentCollection()` y `addOrderPayment()` usando esa referencia. Un pago compartido por varios pedidos no debe duplicarse por cada `id_order`.
- La comprobación de existencia del carrito en `validateOrder()` no constituye por sí sola una demostración de exclusión mutua frente a peticiones concurrentes. La idempotencia y la recuperación tras una interrupción deben diseñarse y probarse con la base de datos real.

### Transición a pagado y documentos

- En [OrderHistory.php 1.7.8.2](https://github.com/PrestaShop/PrestaShop/blob/1.7.8.2/classes/order/OrderHistory.php), `changeIdOrderState()` ejecuta hooks, actualiza el pedido y puede generar factura o albarán. Al pasar a un estado con `paid=1`, también puede crear un `OrderPayment` por el importe pendiente de una factura y asociarlo. El parámetro `use_existing_payment` interviene en `setInvoice()`; **no es una garantía general de idempotencia**.
- Por ello, añadir manualmente un pago y luego cambiar de estado, o hacer ambas operaciones en orden inverso, no debe declararse seguro sin verificar las asociaciones con facturas, importes, referencia y `total_paid_real`. Se necesita una secuencia probada específicamente en 1.7.8.2, también en recuperación tras fallos parciales.
- Las transiciones y la creación del pedido activan efectos y hooks de PrestaShop y de otros módulos. La ausencia de factura en el estado inicial no garantiza que no se envíe ningún correo al crear un pedido: probar las notificaciones y la configuración real.

### Inventario

`OrderHistory::changeIdOrderState()` contiene lógica de stock y actualiza cantidades físicas; la creación de detalles del pedido también interviene en el flujo de existencias. Los efectos dependen del estado, configuración, productos y módulos presentes. No se ha demostrado todavía en Tasmita si un pedido QR pendiente reduce la cantidad vendible, cómo se revierte al cancelar o qué ocurre con pagos tardíos.

**Conclusión:** crear el pedido antes reduce la dependencia posterior del carrito mutable, pero no garantiza por sí solo disponibilidad ni define una reserva. No implementar una reserva paralela hasta haber medido el comportamiento nativo.

## 2. Revisión del código actual de RedEnlace

| Componente | Estado actual | Cambio a diseñar |
| --- | --- | --- |
| `redenlace.php` | Ofrece `PaymentOption`; instala estados QR; solo registra los hooks de pago. | Conservar la integración y revisar propiedades de estados y restricciones. Diseñar el hook de back office compatible con 1.7.8.2, incluyendo permisos y multitienda. |
| `controllers/front/payment.php` | El POST valida contexto y token e inicia el intento por carrito; el GET recupera una transacción. | Crear o recuperar el pedido pendiente antes del QR y permitir recuperar la página incluso si la generación falló. Revisar el ciclo de sesión después de crear el pedido. |
| `RedEnlaceCartAttemptService.php` | Usa bloqueo por carrito; rechaza carritos que ya tienen pedido; crea un intento sin pedido y comprueba instantáneas. | Sustituir esa premisa por un flujo basado en el pedido o grupo de pedidos; definir bloqueo, recuperación y reintentos sin pagos simultáneos. |
| `RedEnlacePaidOrderCreator.php` | Tras `PAGADO` verificado comprueba la compra y llama a `validateOrder()` con estado pagado; rechaza compras con múltiples paquetes. | No volver a crear el pedido del flujo nuevo al confirmar el pago. Conservar una vía explícita y probada para intentos históricos sin pedido. |
| `RedEnlaceOrderSynchronizer.php` | Para transacciones sin pedido delega la creación al recibir `PAGADO`; para pedidos existentes cambia el estado y usa bloqueo por pedido. | Separar flujos histórico y nuevo; diseñar registro financiero y transición recuperables. Revisar la sincronización existente: cambiar el estado no demuestra por sí solo que la referencia ATC, el importe y las asociaciones de `OrderPayment` queden correctas. |
| `RedEnlaceWebhookProcessor.php` | Autentica la notificación, verifica con RedEnlace y compara referencias, monto y moneda; recupera una referencia perdida cuando un webhook verificable la proporciona. | Conservar las verificaciones y adaptar la sincronización e idempotencia al pedido ya creado. No tratar el cuerpo del webhook como prueba de pago. |
| `RedEnlacePendingReconciler.php` y repositorio | Reintentan verificaciones y marcan intentos inciertos; `findIncompleteAttempts()` selecciona intentos `INITIALIZING` sin pedido. | Adaptar búsquedas para incluir intentos nuevos con pedido y conservar los históricos. Evitar que un pedido con generación fallida quede sin seguimiento. |
| `controllers/front/status.php` | Consulta el estado local y redirige a confirmación solo cuando el pedido pagado está sincronizado. | Revisar autorización, sesión, recuperación y UX con pedido pendiente, invitados, cambios manuales y el nuevo modelo de intentos. |
| Tabla `redenlace_transaction` | Contiene `id_cart`, `id_order` nullable y referencias únicas; métodos como `findByOrderId()` eligen el último intento. | Definir consultas explícitas para todos los intentos, el activo y el incierto. Para múltiples pedidos se necesita un modelo de agrupación o una restricción previa; un `id_order` por transacción no representa por sí solo varios pedidos. |

Los registros previos del carrito 110 muestran una generación incierta, no su causa. El rediseño no debe cambiar automáticamente el intento 37 ni deducir que no existió un QR.

## 3. Decisiones de arquitectura pendientes

### P0 — Política de varios paquetes

Antes de iniciar el pago debe elegirse una de estas opciones:

1. **Alcance inicial limitado:** detectar y rechazar con un mensaje claro, antes de crear pedido o solicitar QR, los carritos que generarían varios pedidos. Debe comprobarse que la detección corresponde al empaquetado efectivo de 1.7.8.2.
2. **Soporte completo:** modelar una compra con varios pedidos y una única operación financiera, importes, referencia compartida, cancelaciones parciales y recuperación de creación incompleta.

La segunda opción requiere un diseño y pruebas adicionales; no asumir que una simple relación `id_cart → id_order` o consultar el primer pedido es suficiente. La opción seleccionada requiere aprobación funcional antes de programar.

### P0 — Registro de un pago verificado

Definir para el flujo nuevo un procedimiento único con una referencia de transacción estable, comprobación de pagos ya existentes, registro mediante APIs nativas y transición de estado. Debe especificar el orden exacto y cómo se recupera cada interrupción: antes y después del registro, de la factura, del historial y del marcador de sincronización. Un bloqueo del módulo debe abarcar webhook, consultas FO y acciones administrativas, así como cualquier cron opcional; comprobar además la interacción con cambios manuales y otros módulos.

La secuencia concreta queda **pendiente de una prueba de integración** sobre 1.7.8.2: el código del núcleo puede crear pagos durante la transición de una factura y las operaciones no deben darse por atómicas solo por estar en un mismo método PHP. Si la evidencia financiera existente es ambigua o no coincide, registrar revisión en vez de crear otro pago.

### P0 — Pedido creado y QR no disponible

Registrar el vínculo y la fase de procesamiento de forma recuperable. Cubrir como mínimo: interrupción después de crear el pedido y antes de guardar el vínculo; fallo antes de enviar a RedEnlace; solicitud enviada con respuesta perdida; respuesta recibida y fallo de persistencia; y QR guardado pero página cerrada. Solo se puede reintentar automáticamente cuando exista evidencia suficiente de que no hay otra operación financiera activa o incierta.

### P0 — Política comercial y existencias

Definir un vencimiento comercial del pedido separado de la vigencia del QR, y decidir qué sucede con el pedido al expirar un QR. El transcurso del plazo no demuestra ausencia de pago. Antes de una cancelación o liberación automática debe considerarse el estado verificado y cualquier intento incierto; especificar el tratamiento de pagos confirmados tardíamente. Medir stock vendible, físico y movimientos durante creación, pago y cancelación en la instalación real.

### P1 — Reintentos, auditoría y operación

Un pedido o grupo de compra podrá tener intentos históricos, con como máximo un intento activo o financieramente incierto según la política acordada. Definir la asociación entre cada intento y los pedidos y cómo impedir cambios manuales conflictivos. Mostrar transacciones y conciliaciones en el detalle del pedido mediante hooks compatibles con la versión; validar que el hook elegido existe y se ejecuta en el tema administrativo de Tasmita.

Definir una auditoría de operaciones con identificador interno, origen, fecha, resultado y categoría segura de error, sin secretos ni payloads completos; su persistencia, retención y permisos quedan por diseñar. La resolución manual de una incertidumbre requiere evidencia y autorización; la acción no debe inventar un estado del proveedor.

## 4. Secuencia propuesta de trabajo

1. **Contrato y pruebas de núcleo:** definir estados y política de stock; reproducir en una instalación 1.7.8.2 el registro de pago, factura e historial, con y sin factura previa, y los fallos parciales. Resolver el alcance multipaquete.
2. **Diseño de persistencia y migración:** especificar relaciones, bloqueos, recuperación e invariantes; conservar intentos históricos sin pedido y verificar upgrades en copia de datos.
3. **Checkout y pedido pendiente:** crear o recuperar la compra de forma idempotente, generar QR y recuperar el flujo sin duplicar pedidos o intentos.
4. **Confirmación y conciliación:** adaptar webhook, consultas bajo demanda y sincronizador a ambos modelos; probar concurrencia, duplicados y pagos tardíos sin requerir cron.
5. **Back office y validación integral:** mostrar incidencias y auditoría; ensayar stock, documentos, correos, clientes invitados y restricciones en staging y Sandbox.

## 5. Criterios de aceptación mínimos

- Un reenvío del checkout y ejecuciones concurrentes no crean una segunda compra para el mismo acto de confirmación; el comportamiento multipaquete se ajusta a la opción aprobada.
- Un pedido pendiente no se presenta como pagado y sus efectos reales en stock, correo y documentos están documentados y aprobados.
- El mismo pago verificado, repetido mediante webhook y consultas FO o BO, produce un único registro financiero coherente con moneda, importe, referencia, facturas y estado; los fallos parciales son recuperables o quedan en revisión.
- Un QR vencido permite o no un nuevo intento según la política aprobada y solo después de resolver el intento anterior. Una generación incierta nunca se da por inexistente por timeout.
- Un pago tardío o un pedido editado/cancelado no provoca una transición automática contradictoria; conserva evidencia y requiere el procedimiento definido.
- Los intentos históricos, incluido el 37, siguen siendo visibles y no son modificados masivamente. Se prueban instalación, upgrade, webhook, recuperación bajo demanda y checkout completo sin cron en PrestaShop 1.7.8.2 con PHP y base de datos del entorno objetivo; cualquier cron opcional se prueba por separado.

## 6. Referencias

- [Código fuente oficial: PaymentModule.php, 1.7.8.2](https://github.com/PrestaShop/PrestaShop/blob/1.7.8.2/classes/PaymentModule.php).
- [Código fuente oficial: OrderHistory.php, 1.7.8.2](https://github.com/PrestaShop/PrestaShop/blob/1.7.8.2/classes/order/OrderHistory.php).
- [Código fuente oficial: Order.php, 1.7.8.2](https://github.com/PrestaShop/PrestaShop/blob/1.7.8.2/classes/order/Order.php).
- [Documentación oficial de módulos de pago, PrestaShop 1.7](https://devdocs.prestashop-project.org/1.7/modules/payment/).
- [Contrato RedEnlace documentado en el repositorio](RedEnlace_QR_Simple_V2_Implementacion_PrestaShop.md).
