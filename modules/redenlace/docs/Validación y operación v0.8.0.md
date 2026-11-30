# Validación y operación de RedEnlace 0.8.0

## Alcance y decisiones

El checkout registra un intento por carrito y conserva una instantánea de la compra. Generar o recuperar el QR no crea un pedido. El webhook y el cron consultan al proveedor; únicamente un resultado PAGADO verificado permite crear un pedido mediante `validateOrder()` con `PS_OS_PAYMENT`. Después se asocia al intento. Si ya se creó un pedido y falló la asociación, se comprueba su referencia, contenido e importe antes de recuperarlo. Las incidencias se conservan para revisión; nunca se supone que un error de red sea una cancelación.

No se implementa una reserva de inventario. La disponibilidad se comprueba al iniciar y procesar el pago, pero puede cambiar entre las comprobaciones y la creación del pedido. Un pago confirmado sin stock requiere intervención y no se reembolsa automáticamente. El carrito también puede cambiar desde otras pestañas u otros módulos: las comparaciones y bloqueos del módulo no obligan a otros componentes de PrestaShop a respetarlos. Si el pedido ya se creó y su contenido no coincide, queda una incidencia para revisión; deben revisarse el pedido y el pago antes de actuar.

Las referencias de origen son numéricas aleatorias de nueve dígitos. Antes de operar hay que confirmar en Sandbox sus límites, unicidad y tratamiento por el proveedor, y probar colisiones. Un intento con respuesta de generación desconocida no se vuelve a generar a ciegas. La recuperación por webhook requiere que la verificación del proveedor permita vincular la referencia de origen; de lo contrario necesita revisión manual.

## Estados

| Resultado financiero verificado | Sin pedido | Pedido histórico |
| --- | --- | --- |
| PENDIENTE | Conservar intento, sin pedido | Mantener pendiente y conciliar |
| PAGADO | Comprobar compra y stock; crear pedido pagado o registrar incidencia | Sincronizar sin duplicar el pago |
| CANCELADO o EXPIRADO | Cerrar intento, sin pedido | Usar `PS_OS_CANCELED` cuando proceda y conservar el motivo en la transacción |
| ERROR o desconocido | Registrar incidencia y reintentar según corresponda | No cancelar por error de comunicación |

Los estados históricos personalizados se mantienen; no hay modificación masiva de pedidos. La migración 0.8.0 reutiliza la actualización 0.7.0, admite `id_order` nulo y agrega campos de procesamiento y una tabla de concesión para el cron. Conservar una copia de seguridad antes de actualizar y verificar las credenciales y registros después. La migración no ejecuta conciliación masiva.

## Validación automatizada

En el entorno de desarrollo se ejecutaron comprobaciones de sintaxis de todos los PHP y pruebas simuladas con PHP 7.4.33 y PHP 8.5, además de la prueba JavaScript del vencimiento. Las simulaciones cubren intentos, huella del carrito, cancelación, pedidos históricos, creación y recuperación de pedidos, conciliación, concurrencia simulada, migración, cliente QR y webhook. No sustituyen una instalación real, MySQL real ni el Sandbox. La prueba OAuth que requiere credenciales no se ejecutó.

## Matriz obligatoria de Sandbox

Usar una instalación aislada de PrestaShop 1.7.8.2 y credenciales de Sandbox; no mezclar endpoints ni datos de producción. Comprobar logs sin registrar secretos.

1. Instalar desde cero y actualizar una copia de 0.7.0 con registros históricos; verificar versión, esquema, credenciales y conservación de datos. Probar la migración con el motor y versión MySQL/MariaDB del hosting.
2. Con usuario autenticado e invitado, generar QR: comprobar carrito, sesión, detalle, importe, referencia, ausencia de pedido y stock sin variaciones.
3. Recargar varias veces y navegar atrás y adelante: comprobar que se recupera el mismo QR y que no se reenvía el POST ni se crean intentos o pedidos de más.
4. Abandonar y esperar el vencimiento; ejecutar el cron protegido y verificar el estado confirmado por RedEnlace, sin pedido ni cambio de stock.
5. Cancelar un QR mediante el flujo documentado y comprobar que otro intento solo se genera una vez confirmada la cancelación o expiración anterior.
6. Cambiar producto, dirección, transporte o descuento y verificar que no se reutiliza el QR anterior. Probar intento de pago mientras el carrito cambia desde otra pestaña.
7. Pagar correctamente: verificar importe, moneda, referencia, un único pedido en `PS_OS_PAYMENT`, pago registrado y movimiento de stock propio de PrestaShop.
8. Repetir notificaciones y ejecutar webhook y cron simultáneamente, con varias conexiones reales: verificar un único pedido y un único movimiento de inventario.
9. Simular caída de red, respuesta perdida, referencia ATC ausente y fallo al guardar la respuesta: confirmar revisión y ausencia de nuevos cobros automáticos.
10. Interrumpir el proceso después de crear el pedido y antes de asociarlo; ejecutar conciliación y verificar que recupera exactamente el pedido correcto.
11. Agotar el stock tras generar el QR y confirmar pago: verificar incidencia y procedimiento operativo, sin cancelación ni reembolso automático.
12. Probar pedidos históricos pendientes, pagados, cancelados, sin referencia y con varios intentos; confirmar cancelación nativa solo tras verificación definitiva y comprobar que el stock se restaura una sola vez.
13. Probar instalación, desinstalación, configuración, visibilidad del método, condiciones del checkout, acceso no autorizado, webhook inválido, importe y moneda incorrectos.
14. Verificar que el cron se ejecuta periódicamente con su token, que no hay dos ejecuciones simultáneas y que los reintentos avanzan; probar caídas y recuperación de la concesión.
15. Probar pagos simultáneos del último artículo, cambios concurrentes de carrito y pago mediante otro módulo. Documentar y resolver resultados antes de habilitar producción.

Los bloqueos del módulo usan `GET_LOCK`; se debe verificar el comportamiento de bloqueos anidados y conexiones del motor concreto del hosting. No se ha validado la atomicidad frente a otros módulos, ni el checkout completo, ni la ejecución real del cron o webhook en Tasmita. No habilitar producción hasta superar la matriz y resolver las incidencias observadas.
