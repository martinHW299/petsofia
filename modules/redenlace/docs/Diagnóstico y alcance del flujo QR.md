# Diagnóstico y alcance del flujo de pagos QR RedEnlace

**Estado:** propuesta para revisión; no describe una funcionalidad ya implementada.  
**Versión analizada:** módulo RedEnlace 0.8.0, para PrestaShop 1.7.8.2.  
**Referencia del proveedor:** [ATC.API.QR.SIMPLE.V2](RedEnlace_QR_Simple_V2_Implementacion_PrestaShop.md).

Este documento presenta primero los problemas detectados y después las correcciones propuestas y sus motivos. La implementación deberá respetar la documentación de RedEnlace, sin asumir operaciones o estados que el proveedor no haya documentado.

**Decisión posterior para el rediseño:** el cron no es obligatorio. El webhook es la vía principal y se propone verificación bajo demanda desde Front Office y Back Office. Sin consultas posteriores, un webhook perdido puede dejar el pedido pendiente; la tienda deberá revisar las incidencias. Véase la [especificación de implementación](Especificación%20de%20implementación%20del%20rediseño%20QR.md).

El alcance inicial se limita a un módulo de pagos QR: no requiere un sistema avanzado de auditoría ni gestión independiente de inventario, facturación o reembolsos. Las soluciones aquí descritas deben interpretarse conforme a la especificación vigente.

## 1. Problemas del flujo actual

### 1.1. La compra no aparece como pedido mientras espera el pago

Al confirmar el método QR, el módulo registra un intento asociado al carrito y guarda una instantánea de su contenido. El pedido se crea mediante `validateOrder()` únicamente después de verificar el estado `PAGADO`. En consecuencia, un cliente que ya confirmó la compra puede estar frente a un QR pendiente sin que la tienda encuentre un pedido en **Pedidos > Pedidos**.

Este diseño es una decisión de la versión 0.8.0, no un incumplimiento automático de PrestaShop. Sin embargo, dificulta la operación que necesita Petsofia: consultar las compras confirmadas, distinguir las pendientes y atender incidencias desde el pedido. Los estados de pedido pendientes y de revisión ya instalados por el módulo no se utilizan para crear los pedidos nuevos de este flujo.

### 1.2. Un intento incierto bloquea el carrito sin una gestión clara

El intento 37 del carrito 110 quedó en `INITIALIZING`, sin referencia ATC guardada. El módulo impide otro intento para ese carrito. Esta protección evita generar otro QR cuando no se sabe si el primero fue creado, pero actualmente la tienda debe inspeccionar la base de datos para entender el bloqueo.

No se conoce la causa inicial de ese intento. La ausencia de referencia ATC local no prueba que RedEnlace no haya recibido la solicitud. La documentación disponible exige la referencia ATC para verificar y cancelar; la referencia originante no la sustituye. Un webhook autenticado y verificado puede permitir recuperar una referencia perdida, pero no se puede garantizar que llegue.

### 1.3. Puede haber un cobro confirmado sin pedido creado

Entre la generación del QR y la creación del pedido pueden cambiar el contenido del carrito, los descuentos, la dirección, el transporte o la disponibilidad de los productos. El módulo vuelve a comprobar la compra y el stock después de recibir la confirmación; si hay diferencias, deja la operación para revisión. No implementa una reserva de inventario ni un reembolso automático.

Esto evita crear un pedido que no coincida con la compra, pero puede dejar dinero cobrado sin pedido gestionable de forma normal. La documentación operativa ya identifica esta limitación y la necesidad de probar concurrencia y stock en una instalación real.

### 1.4. Las incidencias y la conciliación son difíciles de interpretar

Los registros compartidos muestran varios intentos anteriores en `PENDIENTE / REVIEW / RECONCILIATION_RETRY` y advertencias de fallo de conciliación. Esos registros no identifican por sí solos la causa ni demuestran que todos los fallos sean iguales. El diagnóstico anterior registraba solo la clase de excepción; se prepararon cambios locales para incluir archivo y línea, cuya instalación y resultado en el entorno deben confirmarse.

Tampoco existe actualmente una vista operativa de las transacciones QR dentro del pedido para distinguir, por ejemplo, un fallo de comunicación, una respuesta de generación incierta y una discrepancia verificada. Consultar la tabla interna no es un flujo de trabajo adecuado para la atención diaria.

### 1.5. El estado de la transacción y el estado comercial necesitan una relación más clara

El módulo mantiene estados de RedEnlace y estados de PrestaShop. En el flujo actual, una cancelación o expiración verificada de una transacción sin pedido se registra sin crear uno; en pedidos existentes, el sincronizador usa el estado nativo de cancelación para ambos resultados. También instala estados propios de cancelación y expiración, por lo que su finalidad debe aclararse antes del rediseño.

Un error de comunicación no demuestra que una transacción esté cancelada. Del mismo modo, la expiración de un QR y la cancelación definitiva de un pedido son decisiones distintas que requieren una política explícita.

### 1.6. Los efectos sobre documentos y stock requieren validación real

El módulo no administra directamente facturas, abonos ni albaranes. Al crear o cambiar un pedido, PrestaShop puede ejecutar efectos según el estado y la configuración de la tienda. No se ha demostrado en el entorno objetivo cómo se comportarán el stock, los correos y los documentos con un nuevo flujo de pedido pendiente.

Las pruebas simuladas no sustituyen las pruebas completas en PrestaShop 1.7.8.2, con su versión real de PHP y base de datos, ni las pruebas con credenciales Sandbox.

## 2. Soluciones propuestas y motivo

### 2.1. Crear un pedido pendiente al confirmar la compra

Después de validar el checkout, crear el pedido con las API nativas de PrestaShop y el estado **Pendiente de pago QR RedEnlace**, antes de generar el QR. Vincular cada intento de RedEnlace al pedido, al carrito y al cliente. Mantener el estado pendiente como no pagado y sin activación de factura o albarán por parte de ese estado.

**Motivo:** la tienda podrá localizar la compra en **Pedidos > Pedidos** desde que el cliente la confirma y atenderla sin depender de consultas SQL. También se conserva en el pedido una referencia comercial estable para el seguimiento del pago.

La creación debe ser idempotente y cubrir interrupciones entre crear el pedido, registrar el intento y solicitar el QR. Debe validarse el comportamiento con invitados, varios paquetes, descuentos, impuestos, transporte y múltiples tiendas. La existencia de pedido no acredita el pago.

### 2.2. Delimitar la responsabilidad de cada apartado

| Apartado | Responsabilidad propuesta |
| --- | --- |
| **Pedidos > Carritos de compra** | PrestaShop gestiona los carritos previos a la confirmación. El módulo valida el carrito y conserva su relación con el pedido; no necesita administrar ni borrar carritos. |
| **Pedidos > Pedidos** | PrestaShop conserva el pedido y su historial. El módulo vincula y muestra la información necesaria del pago QR y sincroniza el estado tras verificación. |
| **Pedidos > Facturas** | PrestaShop gestiona los documentos según la configuración y los estados. El módulo no crea facturas propias ni activa la facturación por un pago pendiente. |
| **Pedidos > Facturas por abono** | PrestaShop y la tienda gestionan los abonos y devoluciones comerciales. Un abono no demuestra un reembolso bancario. No implementar reembolsos por QR sin contrato confirmado. |
| **Pedidos > Albaranes de entrega** | PrestaShop y la tienda gestionan preparación y entrega. RedEnlace no debe emitir albaranes ni marcar envíos. |
| **Catálogo** | PrestaShop administra productos y existencias. El módulo debe respetar sus validaciones y el efecto real de los estados sobre stock; no debe implementar ajustes paralelos sin diseño y pruebas. |
| **Clientes** | PrestaShop administra clientes, invitados y direcciones. El módulo valida la relación entre cliente, carrito y pedido y no mantiene un registro paralelo de clientes. |
| **Pago** | PrestaShop administra la disponibilidad y restricciones del método; la configuración específica de RedEnlace permanece en el módulo, con secretos protegidos. |

**Motivo:** conservar una sola fuente de verdad para pedidos, documentos, stock y clientes, y limitar el módulo a la integración del pago.

### 2.3. Separar los estados financieros de los estados del pedido

Mantener el estado recibido y verificado del proveedor separado del estado de PrestaShop y del estado interno de procesamiento. La siguiente tabla es una propuesta, no una equivalencia automática ya implementada:

| Situación | Tratamiento propuesto | Motivo |
| --- | --- | --- |
| Solicitud en curso o QR pendiente | Pedido pendiente; mostrar QR solo cuando esté disponible y validado. | Una solicitud o un QR no son prueba de cobro. |
| `PAGADO` verificado y datos coincidentes | Registrar el pago y pasar una sola vez al estado pagado configurado, usando las API nativas. | Reflejar el cobro real sin duplicar pagos ni historial. |
| `CANCELADO` o `EXPIRADO` verificado | Registrar el resultado del intento; aplicar al pedido la política acordada de reintento o cierre. | El resultado de un QR no determina por sí solo si la compra completa debe cancelarse. |
| `ERROR`, estado desconocido, timeout o respuesta perdida | Mantener una incidencia visible y conciliar; no asumir cancelación ni pago. | Evitar perder un cobro o generar uno duplicado. |
| Pago confirmado después de una modificación o cancelación del pedido | Registrar la incidencia y requerir revisión según un procedimiento acordado. | Evitar cambios automáticos incompatibles con el estado comercial o una posible devolución. |

El mapeo definitivo debe usar únicamente estados y respuestas documentados para RedEnlace. La transición de pedido deberá respetar cambios manuales, eventos duplicados y notificaciones tardías.

### 2.4. Permitir revisión y recuperación operativa

Incorporar una vista autorizada en el back office, preferiblemente junto al pedido, con estado del intento, fechas, referencias necesarias, resultado de la última verificación y motivo de revisión expresado en términos útiles. No mostrar secretos, tokens, imágenes QR privadas ni respuestas completas del proveedor en los registros.

Ofrecer acciones solo cuando exista un procedimiento seguro: consultar al proveedor cuando se disponga de referencia ATC, registrar el resultado verificado y permitir un nuevo intento únicamente después de resolver el anterior conforme al contrato. Para generación incierta sin referencia ATC, mantener el bloqueo y la revisión; una búsqueda externa o un webhook verificado podrían aportar la referencia, pero no se debe inventar un endpoint de búsqueda.

**Motivo:** resolver incidencias desde la operación habitual sin recurrir a modificaciones manuales de base de datos y sin transformar incertidumbre en una cancelación ficticia.

### 2.5. Revisar inventario, documentos y experiencia del cliente

Definir y ensayar el ciclo completo de un pedido pendiente: efecto sobre stock al crearlo; plazo y condiciones de cancelación; liberación de existencias; correos; disponibilidad de factura; recuperación del QR y visualización para invitados y clientes registrados. No afirmar que el pedido pendiente reserva stock hasta comprobar el comportamiento real de la instalación.

**Motivo:** crear el pedido antes cambia el momento en que PrestaShop y otros módulos pueden ejecutar efectos. La experiencia debe explicar al cliente si el pago sigue pendiente, si se está verificando o si requiere atención.

### 2.6. Conservar seguridad, idempotencia y compatibilidad histórica

Mantener verificación servidor a servidor del webhook, importe, moneda y referencias; usar HTTPS; proteger credenciales y evitar acreditar el pago por redirección del navegador. Serializar las operaciones que puedan competir y comprobar su comportamiento con el motor de base de datos real.

Diseñar una actualización que conserve pedidos y transacciones previos, incluidos intentos sin pedido y pagos históricos. No convertir ni cancelar registros masivamente por su antigüedad. Cada caso incierto debe conservar evidencia y seguir un procedimiento de revisión.

**Motivo:** el cambio de arquitectura no debe perder cobros, duplicar pedidos o alterar el historial existente.

## 3. Decisiones pendientes antes de implementar

1. Confirmar la creación del pedido pendiente al pulsar la confirmación de compra con QR.
2. Definir si un QR vencido deja el pedido pendiente para un nuevo intento o si se cancela el pedido, y bajo qué condiciones verificadas.
3. Definir plazo de espera, política de stock y tratamiento de pagos tardíos, cancelaciones manuales y cambios de importe del pedido.
4. Decidir qué información y acciones estarán disponibles para los empleados autorizados en el pedido y cómo se atiende un intento sin referencia ATC.
5. Confirmar en Sandbox los contratos y límites pendientes de RedEnlace, la recepción real del webhook y los escenarios de respuesta perdida. No asumir que existe búsqueda por referencia originante ni devolución automática.
6. Revisar la configuración real de estados, facturas, correos, monedas, restricciones de pago y versiones de PHP y base de datos de la tienda.

## 4. Validación requerida antes de producción

- Probar instalación y actualización de una copia con transacciones históricas, sin pérdida de datos.
- Verificar visibilidad del método y checkout completo de clientes e invitados en PrestaShop 1.7.8.2.
- Comprobar que una compra confirmada crea un solo pedido pendiente, vinculado al carrito y a un único intento activo; revisar el efecto real en stock y documentos.
- Generar, recuperar y vencer un QR; comprobar la política acordada de reintentos y cancelación.
- Confirmar un pago Sandbox y verificar importe, moneda, referencias, un solo registro de pago y una sola transición de pedido.
- Probar webhook inválido, duplicado, tardío y fuera de orden; ejecución concurrente de webhook y consultas FO/BO; fallo de red, pérdida del webhook y respuesta de generación perdida. Probar cualquier cron opcional por separado.
- Probar pago confirmado con pedido modificado o cancelado, stock insuficiente y diferencias de importe o moneda; validar que se genera una incidencia atendible.
- Revisar correos, facturas, abonos y albaranes según la configuración de la tienda, sin interpretar un documento comercial como prueba de pago o reembolso.
- Validar el procedimiento de revisión y el acceso del personal, sin registrar credenciales o payloads privados.

Estas pruebas deben realizarse en staging aislado con credenciales Sandbox. La puesta en producción requiere validación satisfactoria y autorización del responsable.
