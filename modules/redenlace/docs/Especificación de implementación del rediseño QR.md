# Especificación de implementación del módulo QR RedEnlace

**Estado:** propuesta de alcance inicial; no está implementada.  
**Plataforma:** PrestaShop 1.7.8.2 y módulo RedEnlace 0.8.0.  
**Referencias:** [diagnóstico funcional](Diagnóstico%20y%20alcance%20del%20flujo%20QR.md), [revisión técnica de PrestaShop](Revisión%20técnica%20PrestaShop%201.7.8.2.md) y [contrato RedEnlace QR Simple V2](RedEnlace_QR_Simple_V2_Implementacion_PrestaShop.md).

## 1. Objetivo y alcance

Integrar el pago QR de RedEnlace con el checkout y los pedidos nativos de PrestaShop. El módulo debe configurar las credenciales, obtener OAuth, crear un pedido pendiente, generar y mostrar el QR, recibir notificaciones y verificar el pago en el servidor antes de actualizar el pedido.

La versión inicial incluye:

- Configuración segura y separación entre Sandbox y producción.
- Opción de pago en el checkout, validación del carrito y creación del pedido pendiente con `validateOrder()`.
- Generación y consulta del QR asociado al pedido.
- Webhook autenticado y consulta `/verify` conforme al contrato documentado.
- Actualización del pedido y registro del pago mediante APIs nativas, con prevención de duplicados.
- Estado de incidencia cuando el resultado sea incierto y una manera sencilla de consultar o revisar el pago desde el pedido.

No forman parte del alcance inicial un cron obligatorio, un motor autónomo de conciliación, una tabla independiente de auditoría, reservas de inventario propias, facturación propia ni reembolsos automáticos. Se aprovecharán pedidos, estados, stock, documentos y registros de PrestaShop. El cron que existe en 0.8.0 no es requisito del nuevo flujo; su conservación o retirada en instalaciones existentes debe definirse en la migración, sin borrar transacciones históricas.

## 2. Flujo funcional

1. El cliente selecciona QR y confirma la compra. El módulo valida el carrito, el cliente, la moneda, los importes y las condiciones del checkout.
2. PrestaShop crea el pedido en estado **Pendiente de pago QR**. El módulo vincula a ese pedido el intento guardado en `redenlace_transaction`.
3. El módulo solicita el QR a RedEnlace y lo presenta si la respuesta y la verificación necesaria son válidas. El cliente puede consultar nuevamente el estado sin depender de que el carrito original siga en sesión.
4. Al recibir una notificación, el módulo autentica el webhook y consulta `/verify` desde el servidor. Compara referencia ATC, referencia originante, importe y moneda con la transacción local.
5. Solo un `PAGADO` verificado y coincidente permite registrar el pago y cambiar el estado del pedido. Las notificaciones repetidas y las consultas posteriores no deben crear un segundo pago.
6. Si hay un error o el resultado no puede determinarse, el pedido y el intento quedan identificables para revisión. Un timeout no equivale a cancelación ni autoriza otro cobro.

**Límite funcional inicial:** solo se aceptan carritos que produzcan un pedido. Antes de crear el pedido o solicitar el QR debe comprobarse que el empaquetado efectivo de PrestaShop produce exactamente uno; si no puede determinarse o hay varios, ofrecer otro método de pago. Después de `validateOrder()` deben comprobarse todos los pedidos del carrito; ante múltiples pedidos o una creación parcial, detener el QR y dejar una incidencia, sin eliminar pedidos. La equivalencia de la comprobación previa debe validarse en 1.7.8.2 con productos físicos y virtuales, direcciones y transporte.

## 3. Responsabilidades nativas de PrestaShop

| Área | Responsabilidad |
| --- | --- |
| Carritos, clientes y pedidos | PrestaShop administra las entidades. El módulo valida sus relaciones y conserva el vínculo entre pedido e intento QR. |
| Stock | PrestaShop administra existencias y efectos de estados. El módulo no crea una reserva paralela. |
| Facturas, abonos y albaranes | PrestaShop y la tienda administran los documentos. Un abono no implica un reembolso bancario. |
| Pago RedEnlace | El módulo solicita y verifica el QR, conserva sus referencias y aplica el pago confirmado al pedido nativo. |

El estado pendiente debe ser no pagado y no generar factura ni albarán por sí mismo. Las propiedades de los estados reales, correos y efectos en stock deben comprobarse en Tasmita. Un pedido pendiente no debe considerarse una reserva garantizada sin esa prueba.

## 4. Transacciones y prevención de duplicados

Reutilizar `redenlace_transaction` y sus campos existentes: `id_cart`, `id_order`, referencias originante y ATC, importe, moneda, estado y datos de procesamiento. Conservar los registros históricos con `id_order` nulo. Revisar índices y agregar solo los campos o restricciones que resulten necesarios tras verificar el esquema y los casos reales; no se propone una nueva tabla de compra ni una tabla de auditoría.

Antes de crear un pedido o iniciar otro QR, el módulo debe recuperar el pedido y todos los intentos relacionados. Una compra puede tener intentos históricos, pero no debe tener más de un QR activo o financieramente incierto. Usar los bloqueos y actualizaciones condicionales necesarios, comprobar el resultado y releer los datos; probar su comportamiento con conexiones concurrentes del motor del hosting.

Registrar el intento antes de contactar al proveedor. Si se pierde la respuesta y no existe referencia ATC, conservar el intento como incierto y mostrarlo para revisión. El `INITIALIZING` histórico sin referencia ATC, como el intento 37, no se convierte automáticamente en cancelado. El webhook puede ayudar a recuperar la referencia solo si una verificación válida permite correlacionarla.

No añadir nuevas fases de procesamiento por defecto. Si durante el diseño se demuestra que los campos actuales no permiten distinguir con seguridad los casos necesarios, proponer el cambio mínimo con migración y pruebas antes de implementarlo. Si la evidencia no permite determinar qué sucedió, impedir la generación automática de otro QR y solicitar revisión.

## 5. Registro del pago y cambio de estado

Para el nuevo flujo el pedido ya existe cuando se recibe `PAGADO`: no volver a llamar a `validateOrder()` para crearlo. Antes de cualquier cambio, comprobar el pedido, importe, moneda, referencias y pagos existentes. Si el pedido cambió, ya tiene un pago incompatible o fue cancelado, dejar el caso en revisión.

**La secuencia exacta de `OrderPayment`, factura y cambio de estado aún no está aprobada.** En PrestaShop 1.7.8.2 una transición de estado puede generar efectos en pagos y facturas. Se debe probar con factura previa y sin ella, pagos existentes y fallos entre pasos; después documentar una secuencia recuperable con APIs nativas. No basta con llamar consecutivamente a `addOrderPayment()` y `changeIdOrderState()` ni con comprobar únicamente el estado del pedido.

Webhook y consultas bajo demanda deben usar la misma sincronización. La idempotencia debe comprobar también los registros de pago y sus asociaciones, no solo un indicador local. Si existe ambigüedad, no crear otro pago ni marcar la operación completada.

## 6. Webhook y consulta bajo demanda

El webhook es el mecanismo principal: autenticarlo con el mecanismo documentado, verificar el pago servidor a servidor y usar los controles de importe, moneda y referencias. No confirmar un pago a partir de la redirección del navegador o del cuerpo del webhook por sí solo.

El Front Office consulta principalmente el estado local. Cuando corresponda y exista referencia ATC, el backend puede verificar bajo demanda con una frecuencia limitada y bloqueo compartido; el navegador no consulta directamente a RedEnlace. En Back Office se propone una acción sencilla de consulta para empleados autorizados, con protección CSRF, contexto de tienda y uso del mismo servicio de verificación. La opción administrativa debe mostrar la incidencia y el resultado disponible sin revelar secretos.

Sin cron ni otro proceso periódico, un webhook perdido y un pedido que nadie vuelve a consultar pueden permanecer pendientes indefinidamente. Una consulta bajo demanda puede recuperar el estado si existe referencia ATC y el proveedor responde. Sin referencia ATC, el caso sigue en revisión salvo que aparezca otra evidencia verificable. La tienda debe aceptar y operar esta limitación antes de producción.

## 7. Cambios previstos en el módulo

| Archivo o componente | Cambio necesario |
| --- | --- |
| `redenlace.php` | Mantener configuración y `PaymentOption`; asegurar estado pendiente correcto y registrar el punto de integración administrativa elegido. |
| `controllers/front/payment.php` | Validar checkout, crear o recuperar el pedido pendiente, iniciar el QR y permitir recuperar la página sin depender del carrito en sesión. |
| `RedEnlaceCartAttemptService.php` | Dejar de rechazar automáticamente un carrito por tener el pedido QR esperado; vincular los intentos al pedido y revisar todos los intentos antes de generar otro. |
| `RedEnlaceTransactionRepository.php` | Reutilizar tabla y referencias; incorporar consultas de todos los intentos por pedido y asociación segura antes del pago. La actual `attachOrder()` solo admite intentos `PAGADO` y debe adaptarse sin romper históricos. |
| `RedEnlacePaidOrderCreator.php` | Conservar una vía para las transacciones históricas sin pedido; el nuevo flujo no debe crear otro pedido después del cobro. |
| `RedEnlaceOrderSynchronizer.php` | Aplicar la secuencia financiera probada al pedido existente, verificando pagos y evitando transiciones duplicadas. |
| `RedEnlaceWebhookProcessor.php` y `webhook.php` | Mantener autenticación y comprobación contra el proveedor; usar el sincronizador común. |
| `status.php`, plantilla y JavaScript | Mostrar estado local y permitir verificación controlada desde el servidor. El contador visual no confirma por sí solo la expiración. |
| Verificación administrativa | Incorporar una consulta sencilla y autorizada desde el pedido. Usar un hook o controlador compatible con 1.7.8.2 y las APIs nativas. |
| `RedEnlacePendingReconciler.php` y `cron.php` | El cron no forma parte del flujo inicial. Reutilizar solo la lógica necesaria para verificar bajo demanda; conservar compatibilidad histórica hasta decidir una migración segura. La consulta actual de intentos incompletos excluye registros con pedido y debe revisarse si se reutiliza. |

No es necesario crear servicios o tablas adicionales si las clases y campos existentes cumplen las invariantes. Los cambios deben ser pequeños y mantener controladores delgados.

## 8. Decisiones y pruebas previas

Antes de implementar la confirmación financiera se debe:

1. Comprobar en PrestaShop 1.7.8.2 la creación de pedido pendiente, su efecto sobre stock, correos y documentos, y el funcionamiento con un solo paquete.
2. Definir y aprobar la política comercial: duración de espera, tratamiento del QR vencido, cancelación del pedido y pagos tardíos. Sin cron no se supone una cancelación o liberación automática de stock.
3. Demostrar una secuencia idempotente de pago, factura e historial; probar interrupciones y pagos ya existentes.
4. Definir cómo recuperar o marcar para revisión una creación de pedido interrumpida y una generación QR incierta, sin modificar automáticamente transacciones históricas.
5. Verificar en Sandbox que el webhook, `/verify`, referencias y estados coinciden con el contrato documentado y que el límite de consultas es adecuado sin inventar un rate limit del proveedor.

## 9. Criterios de aceptación

- Un cliente registrado o invitado completa el checkout y crea un único pedido pendiente dentro del alcance de un paquete; el pedido es visible en PrestaShop.
- Reenvíos y solicitudes concurrentes no generan pedidos ni QRs duplicados. Una creación parcial queda en revisión.
- Un pago confirmado por webhook se verifica con RedEnlace, se registra una sola vez y actualiza el pedido. Webhook duplicado y consultas FO/BO simultáneas no duplican el pago.
- Con webhook perdido, una consulta autorizada recupera el estado cuando existe referencia ATC y `/verify` responde. Sin consulta posterior el pedido puede permanecer pendiente; sin referencia ATC queda en revisión.
- Fallos de red, pagos tardíos, cambios manuales, importe o moneda incorrectos no generan una confirmación falsa ni un nuevo intento inseguro.
- Stock, correos, factura, abonos y albaranes se comportan según la configuración y política aprobadas de PrestaShop; el módulo no administra estos procesos por separado.
- Las transacciones históricas y el intento 37 se conservan. Instalación y flujo inicial funcionan sin configurar cron.
- Se ejecutan pruebas locales y pruebas completas en staging con PrestaShop 1.7.8.2, runtime del hosting y credenciales Sandbox. Producción requiere validación y autorización.
