# Validación y operación de RedEnlace 0.9.0

La versión 0.9.0 crea un pedido pendiente antes del QR para un carrito de un solo paquete. El webhook y la consulta autorizada de estado verifican con RedEnlace desde el servidor. El endpoint de cron anterior responde HTTP 410; la tienda debe retirar cualquier tarea cPanel previamente configurada. Los datos históricos se conservan.

Un pedido con generación incierta o sin referencia ATC requiere revisión. El panel RedEnlace en el pedido muestra el estado del último intento y permite consultar cuando existe referencia ATC y el empleado tiene permisos de edición de pedidos. No confirma pagos a partir del navegador. Un QR cancelado o vencido no cancela automáticamente un pedido del flujo con instantánea. Una factura previa al pago requiere revisión; no se registra automáticamente otro pago.

Sin cron, si se pierde un webhook y nadie vuelve a consultar el pago, puede quedar pendiente indefinidamente. No se incluye un sistema automático de reembolso ni una reserva paralela de inventario. La operación no crea otro QR automáticamente cuando no se puede determinar el resultado anterior.

## Comprobaciones de desarrollo

```sh
find modules/redenlace -type f -name '*.php' -exec php -l {} \;
for f in tests/test-*.php; do
  if [ "$f" != tests/test-oauth.php ]; then php "$f" || exit 1; fi
done
node tests/test-payment-ui.js
```

Las pruebas locales son simuladas; no prueban efectos reales de `validateOrder()`, impuestos, existencias, `OrderPayment`, factura o hooks de otros módulos. La prueba OAuth requiere configuración local independiente. Comprobar compatibilidad con el PHP del hosting antes de instalar.

## Verificaciones del cliente antes de habilitar pagos reales

Con PrestaShop 1.7.8.2 y credenciales Sandbox, verificar instalación y actualización desde 0.8.0, sin pérdida de historial; permisos y presencia del panel en Pedidos; checkout con cliente e invitado; creación de un solo pedido pendiente; rechazo de múltiples paquetes; QR e importe; stock, correos y facturas. Probar pago confirmado, webhook duplicado, consulta desde el pedido, webhook perdido y consulta desde la página, fallo de red, intento incierto sin referencia, pedido cancelado o editado y facturas previas. Comprobar que un solo pago se registra con la referencia y moneda correctas y que las incidencias permanecen visibles.

Una confirmación del proveedor que no pueda asociarse de forma inequívoca al pedido necesita revisión por la tienda. No modificar estados ni borrar intentos históricos para desbloquear pagos sin evidencia. Los resultados de estas comprobaciones aún no están disponibles en este repositorio; la versión no debe considerarse validada para producción hasta que se completen y autoricen.
