# Implementación RedEnlace QR — Refactor v0.8.0

## Rol

Actúa como desarrollador senior especializado en PrestaShop 1.7.8.2, PHP 7.4, MySQL y pasarelas de pago.

Tu responsabilidad es analizar, refactorizar, implementar y probar el módulo existente `redenlace`, tomando como punto de partida la versión 0.7.0.

No debes desarrollar un módulo nuevo ni reemplazar la integración existente con RedEnlace QR Simple V2.

## 1. Contexto del problema

El módulo permite generar códigos QR de pago mediante RedEnlace.

Actualmente, el controlador `payment.php` ejecuta `PaymentModule::validateOrder()` antes de solicitar el QR.

El comportamiento actual es:

1. El cliente selecciona pagar con QR.
2. `payment.php` crea un pedido pendiente.
3. PrestaShop compromete el inventario.
4. Se registra la transacción.
5. Se solicita la generación del QR.
6. Si el cliente abandona el proceso, el pedido permanece pendiente.
7. El carrito deja de estar disponible como carrito activo.
8. Algunos estados personalizados de cancelación no liberan correctamente el stock.

El webhook actual no crea pedidos. Su sincronizador exige un `id_order` existente.

La infraestructura de intentos y migración preparada en 0.7.0 todavía no está integrada completamente al checkout y al sincronizador.

## 2. Diagnóstico comprobado

Entorno: PrestaShop 1.7.8.2 en Sandbox de Tasmita.

Configuración verificada:

- `PS_OS_CANCELED = 6`
- `PS_OS_ERROR = 8`
- `PS_OS_PAYMENT = 2`
- `PS_STOCK_MANAGEMENT = 1`

Estados personalizados existentes:

- 14: Pendiente de pago QR RedEnlace
- 15: Pago QR RedEnlace cancelado
- 16: Pago QR RedEnlace expirado
- 17: Error en pago QR RedEnlace
- 18: Pago QR RedEnlace requiere revisión

Diagnóstico del producto ID 2:

- Stock físico inicial: 125
- Stock disponible inicial: 78
- Stock reservado inicial: 47
- Pedidos RedEnlace pendientes QR: 17 pedidos, 30 unidades
- Pedidos RedEnlace antiguos con estado 10: 11 pedidos, 11 unidades

Prueba controlada:

Se cambió el pedido ID 32 desde el estado personalizado 15 hacia el estado nativo 6 mediante el Back Office.

Resultados:

- `quantity`: 78 → 79
- `physical_quantity`: 125 → 125
- `reserved_quantity`: 47 → 46

Conclusión comprobada: la transición hacia el estado nativo de cancelación liberó una unidad de inventario.

No asumir que todos los estados personalizados se comportan igual. Verificar las reglas reales en el código de PrestaShop 1.7.8.2.

## 3. Objetivo principal

Implementar una arquitectura donde la generación de un QR no cree un pedido en PrestaShop.

El pedido debe crearse únicamente después de verificar que RedEnlace confirmó el pago.

Los intentos QR pendientes, cancelados, expirados o fallidos deben registrarse en la persistencia del módulo sin generar pedidos innecesarios.

Evitar que los QR abandonados comprometan permanentemente el inventario.

## 4. Revisión obligatoria del código existente

Antes de modificar archivos, identificar:

- Estructura del módulo.
- Archivo principal y versión.
- Controlador `payment.php`.
- Controlador `webhook.php`.
- Controlador `cron.php`.
- Cliente HTTP de RedEnlace.
- Servicio de autenticación OAuth.
- Cliente de generación y verificación QR.
- Sincronizador de transacciones.
- Servicio de intentos preparado en 0.7.0.
- Migraciones existentes.
- Repositorios y modelos de persistencia.
- Plantillas de visualización del QR.
- Manejo de stock y estados de pedidos.
- Tests disponibles.

No inventar nombres de clases ni rutas del repositorio: localizar los archivos reales y adaptar los cambios a la arquitectura existente.

No reimplementar servicios que ya funcionan.

## 5. Estados de PrestaShop y RedEnlace

Separar los estados financieros de RedEnlace de los estados comerciales de PrestaShop.

Reglas:

**QR generado o pendiente:**
- No crear pedido.
- Mantener el estado financiero pendiente en la transacción.
- Conservar el carrito mientras sea válido.

**QR confirmado como PAGADO:**
- Verificar el pago en RedEnlace.
- Validar referencia, importe, moneda, comercio e integridad de la compra.
- Crear el pedido utilizando `validateOrder()` y el estado configurado en `PS_OS_PAYMENT`.
- Asociar `id_order` a la transacción.
- Garantizar idempotencia.

**QR cancelado o expirado sin pedido:**
- Cerrar la transacción.
- No crear pedido.
- Liberar cualquier reserva temporal que el módulo haya establecido, si existe.

**Pedido histórico cuyo pago fue definitivamente cancelado o expiró sin cobro:**
- Utilizar una transición de estado compatible con PrestaShop.
- Priorizar `PS_OS_CANCELED`.
- Preservar el motivo financiero en la tabla de transacciones.
- Verificar la liberación correcta de inventario.

**Errores o resultados financieros inciertos:**
- No tratarlos automáticamente como cancelación definitiva.
- Registrar incidencia y permitir conciliación posterior.

Utilizar `Configuration::get()` para los identificadores de estados nativos. No fijar los IDs 2, 6 u 8 en el código.

Conservar los estados personalizados históricos por compatibilidad, sin utilizarlos automáticamente para los nuevos intentos QR.

## 6. Refactor de payment.php

Eliminar la ejecución de `validateOrder()` previa a la generación del QR.

Implementar:

1. Validar carrito, cliente, sesión y disponibilidad.
2. Recuperar un intento compatible que siga vigente, si existe.
3. Si no existe, preparar una transacción local.
4. Generar el QR utilizando el cliente RedEnlace existente.
5. Guardar la referencia ATC, vencimiento, importe y demás datos de respuesta.
6. Mostrar el QR al cliente.
7. Mantener el carrito sin convertirlo todavía en pedido.

La recarga de la página no debe crear otro QR ni un pedido adicional.

Verificar el comportamiento de reenvío POST y aplicar un patrón de redirección GET cuando corresponda.

Guardar una instantánea verificable de la compra: productos, combinaciones, cantidades, importe, impuestos, descuentos, direcciones, transporte, moneda y contexto de tienda.

No reutilizar un QR si el contenido o importe del carrito cambió.

Gestionar de forma segura el caso en que RedEnlace genere un QR pero falle la persistencia local de su respuesta.

## 7. Persistencia

Adaptar `ps_redenlace_transaction` para soportar transacciones anteriores a la creación del pedido.

Requisitos:

- Permitir `id_order = NULL`.
- Preservar los registros históricos.
- Mantener `id_cart`.
- Registrar referencias de la operación.
- Registrar importe y moneda.
- Registrar estado financiero de RedEnlace.
- Registrar estado de procesamiento interno.
- Registrar fecha de creación, vencimiento y última verificación.
- Registrar errores e incidencias.
- Guardar los datos necesarios para reconciliación y auditoría.

Diseñar restricciones e índices para evitar referencias duplicadas y facilitar la conciliación.

Permitir múltiples intentos históricos por carrito, pero impedir la creación de pedidos duplicados por una misma transacción pagada.

Revisar las migraciones ya implementadas en 0.7.0 y reutilizarlas cuando sea posible.

No alterar directamente tablas nativas de PrestaShop para manipular estados o stock.

## 8. Refactor del sincronizador

Implementar un servicio central que procese resultados financieros verificados y pueda ser invocado por webhook y cron.

Secuencia:

1. Identificar la transacción.
2. Establecer protección contra procesamiento concurrente.
3. Consultar RedEnlace mediante el endpoint de verificación documentado.
4. Validar el resultado financiero.
5. Verificar importe, moneda, referencia, comercio y carrito.
6. Identificar si ya existe un pedido asociado.
7. Si existe, reconciliarlo sin crear otro.
8. Si no existe y el pago está confirmado, validar las condiciones para materializar el pedido.
9. Ejecutar `validateOrder()` una sola vez.
10. Vincular el pedido con la transacción.
11. Registrar el procesamiento definitivo.

Diseñar recuperación para fallos parciales, especialmente cuando PrestaShop crea el pedido pero falla el guardado posterior de `id_order`.

No asumir que una transacción SQL engloba atómicamente todos los efectos secundarios de `validateOrder()`.

No mantener bloqueos de base de datos innecesariamente durante solicitudes HTTP externas.

Revisar la implementación de PHP y MySQL utilizada para definir un mecanismo realista de exclusión mutua e idempotencia.

## 9. Webhook

Mantener el endpoint existente `/module/redenlace/webhook`.

No crear un webhook nuevo si el actual cumple los requisitos.

Validar las notificaciones entrantes según el contrato disponible de RedEnlace.

No confiar únicamente en el contenido recibido por HTTP para determinar que un pedido está pagado.

Delegar la verificación y conciliación al servicio central.

Aceptar notificaciones duplicadas sin duplicar pedidos.

No exigir que la transacción tenga `id_order` desde el inicio.

Registrar de forma segura notificaciones incorrectas, tardías y repetidas.

No exponer credenciales, tokens ni datos financieros sensibles en los logs.

## 10. Cron

Mantener el endpoint existente `/module/redenlace/cron`.

Conservar la protección mediante `REDENLACE_CRON_TOKEN`.

Reutilizar el sincronizador central para:

- Verificar transacciones pendientes.
- Recuperar notificaciones perdidas.
- Procesar pagos confirmados.
- Detectar QRs vencidos.
- Conciliar cancelaciones.
- Identificar operaciones incompletas.
- Registrar casos que requieren revisión.

El cron debe funcionar con transacciones cuyo `id_order` todavía sea NULL.

Prevenir ejecuciones concurrentes y limitar reintentos.

No cancelar operaciones únicamente por errores de comunicación o resultados desconocidos.

## 11. Inventario

No modificar directamente:

- `ps_stock_available.quantity`
- `ps_stock_available.physical_quantity`
- `ps_stock_available.reserved_quantity`

Utilizar el ciclo de pedidos y servicios de PrestaShop.

Comprobar el inventario al iniciar el pago y al recibir la confirmación.

Implementar un mecanismo de incidencia para el caso de pago confirmado sin stock suficiente.

No cancelar ni reembolsar automáticamente un pago sin confirmar que RedEnlace soporte la operación correspondiente y sin una política de negocio definida.

No crear un sistema personalizado de reservas temporales en esta fase, salvo que resulte técnicamente imprescindible y se documente la justificación.

## 12. Compatibilidad histórica

Distinguir entre:

- Pedidos del flujo anterior que ya tienen `id_order`.
- Transacciones nuevas que todavía no tienen pedido.
- Pedidos confirmados.
- Pedidos pendientes.
- Pedidos cancelados.
- Transacciones sin referencia ATC.
- Operaciones con resultado desconocido.

El sincronizador debe manejar ambos modelos sin romper el historial.

No borrar automáticamente pedidos antiguos.

No cambiar masivamente estados históricos durante la migración.

No modificar pagos aceptados previamente.

Crear, si corresponde, un diagnóstico de registros históricos potencialmente inconsistentes, sin aplicar correcciones destructivas automáticamente.

## 13. Pruebas obligatorias

Validar como mínimo:

1. Generación exitosa de QR sin pedido.
2. Carrito conservado mientras el pago permanece pendiente.
3. Abandono del checkout sin creación de pedido.
4. Recarga sin duplicar QR.
5. Regreso a la tienda sin perder indebidamente el carrito.
6. QR vencido.
7. QR cancelado.
8. Confirmación financiera correcta.
9. Creación de un único pedido con `PS_OS_PAYMENT`.
10. Webhook duplicado.
11. Webhook y cron simultáneos.
12. Error de RedEnlace durante generación.
13. Respuesta incierta sin referencia ATC.
14. Pago confirmado con stock insuficiente.
15. Fallo después de crear el pedido y antes de vincularlo.
16. Actualización desde 0.7.0 conservando configuración.
17. Compatibilidad con pedidos y transacciones anteriores.
18. Verificación del stock antes y después del pago.
19. Cancelación nativa de pedidos históricos sin liberar stock dos veces.
20. Compatibilidad con PHP 7.4 y PrestaShop 1.7.8.2.

Usar pruebas automatizadas cuando sea posible y documentar aquellas que requieran Sandbox real.

No afirmar que una prueba de integración pasó si solo se ejecutó con mocks.

## 14. Restricciones

- Trabajar únicamente en el módulo existente.
- Mantener separación entre Sandbox de Tasmita y producción `petsofia.bo`.
- No utilizar producción para pruebas ni webhooks de Sandbox.
- No exponer credenciales.
- No modificar valores de configuración persistidos sin necesidad.
- No ejecutar commits.
- No ejecutar push.
- No crear, cambiar ni fusionar ramas.
- No realizar otras operaciones Git o GitHub.
- No modificar registros reales de producción.
- No eliminar pedidos ni transacciones existentes.
- No ejecutar cambios destructivos de base de datos.
- No modificar el núcleo de PrestaShop.
- No inventar contratos, endpoints ni respuestas de RedEnlace.

## 15. Entregables

Al finalizar, proporcionar:

1. Resumen de los archivos analizados.
2. Diagnóstico de las dependencias y decisiones de implementación.
3. Código implementado.
4. Migraciones realizadas.
5. Descripción del nuevo flujo de checkout.
6. Descripción del nuevo sincronizador.
7. Matriz de estados financieros y comerciales.
8. Resultados de pruebas automatizadas.
9. Pruebas manuales pendientes en Sandbox.
10. Riesgos conocidos y condiciones para producción.

Actualizar la versión del módulo a `0.8.0` una vez implementados los cambios correspondientes.

## 16. Criterios de aceptación

La implementación será satisfactoria cuando:

- Generar un QR no cree un pedido.
- Un QR abandonado no comprometa inventario de manera permanente.
- Un QR expirado sin pago no genere pedido.
- Un pago confirmado genere exactamente un pedido.
- Los pagos confirmados utilicen el estado nativo configurado de pago aceptado.
- Las cancelaciones de pedidos existentes liberen inventario correctamente.
- El webhook y el cron sean idempotentes.
- La persistencia admita transacciones sin `id_order`.
- Los pedidos históricos permanezcan intactos.
- La instalación y actualización del módulo no pierdan credenciales.
- El checkout pueda completar el flujo de pago desde el Front Office.

## Instrucción final

Comienza auditando el código real de la versión 0.7.0 y las migraciones existentes.

Implementa el refactor aprovechando la arquitectura disponible, evitando duplicación de servicios y preservando compatibilidad histórica.

Documenta las decisiones técnicas que no puedan validarse sin credenciales o integración real de Sandbox.

No ejecutes operaciones Git o GitHub; el control de versiones lo realiza exclusivamente el usuario.
