# Cron CLI de RedEnlace

El archivo `redenlace-cron-cli.php` es la fuente del ejecutor. Copiarlo fuera de
`public_html`, por ejemplo a `/home/tasmita/.redenlace/cron.php`, y comprobar que
la ruta de PrestaShop indicada en el archivo coincide con la instalación. Usa el
conciliador existente y las credenciales guardadas por el módulo; no necesita el
token del endpoint HTTP. Proteger el directorio con permisos 0700 y el archivo y
el registro con 0600, para el usuario que ejecuta el cron.

Primero verificar sintaxis y arranque, sin conciliar transacciones:

```sh
/opt/cpanel/ea-php74/root/usr/bin/php -l /home/tasmita/.redenlace/cron.php
/opt/cpanel/ea-php74/root/usr/bin/php /home/tasmita/.redenlace/cron.php --check
```

`--check` carga PrestaShop y construye el servicio, pero no verifica pagos ni
demuestra que el contexto CLI permita crear pedidos. Validar una conciliación
controlada en staging con Sandbox, incluyendo pago, pedido, reintentos y
concurrencia con el webhook, antes de programar la ejecución. La ejecución sin
argumentos procesa transacciones reales del entorno configurado.

Después de validar, configurar en cPanel cada cinco minutos:

```sh
/opt/cpanel/ea-php74/root/usr/bin/php /home/tasmita/.redenlace/cron.php >> /home/tasmita/redenlace-cron.log 2>&1
```

El resultado informa `processed`, `failed` y `review`; `processed` no equivale
a pagos confirmados. Una ejecución con `failed` devuelve código 1. Revisar las
incidencias y los registros de PrestaShop; no registrar credenciales. Mantener
deshabilitada la tarea HTTP anterior si se adopta esta ejecución CLI.
