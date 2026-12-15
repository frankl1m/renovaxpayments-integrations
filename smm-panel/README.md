# RENOVAX Payments — Paneles SMM

Página de recarga para paneles SMM en PHP y MySQL. El cliente escribe su usuario y el importe, paga en RENOVAX Payments (cripto, tarjeta, PIX, PayPal y más) y el panel le suma el saldo automáticamente.

Cada panel SMM guarda sus clientes con nombres distintos, así que el kit no modifica el panel: solo necesita saber en qué tabla y columna está el saldo.

> Solo sirve si tienes acceso a los archivos y a la base de datos del panel. En un panel alquilado sin ese acceso no se puede instalar.

## Requisitos

- PHP 7.4 o superior con `pdo_mysql` y `curl`.
- MySQL 5.7+ o MariaDB 10.3+. La tabla de clientes debe ser InnoDB.
- HTTPS.

## Instalación

1. Haz una copia de seguridad de la base de datos.
2. Sube la carpeta `renovax/` a la raíz pública del panel.
3. Importa `renovax/renovax.sql` en la base de datos del panel.
4. Copia `renovax/config.example.php` como `renovax/config.php` y complétalo:
   - `db`: los mismos datos de conexión que usa el panel.
   - `users`: tabla y columnas de los clientes. Míralas en phpMyAdmin.
   - `renovax`: el Bearer Token y el Webhook Secret, en **Merchants → Editar** de [RENOVAX Payments](https://payments.renovax.net).
   - `currency`: la moneda del saldo del panel.
   - `public_url`: la dirección de esta carpeta.
5. En RENOVAX Payments pon como webhook `https://tu-panel.com/renovax/webhook.php`.
6. Añade en el menú del panel un enlace a `https://tu-panel.com/renovax/`. Con `?user=NOMBRE` el usuario aparece ya escrito.
7. Haz una recarga pequeña y comprueba el saldo.

En nginx no funciona `.htaccess`. Bloquea los archivos internos:

```nginx
location ~ ^/renovax/(lib/|config|bootstrap|.*\.sql$) { deny all; }
```

## Qué pasa con cada pago

| Evento | Resultado |
| --- | --- |
| Pagado | Suma al saldo el importe pedido |
| Pagado de más | Suma el importe pedido; la diferencia se revisa a mano |
| Parcial | No suma nada hasta que se complete o lo cierres |
| Parcial cerrado por ti | Suma lo recibido menos la comisión |
| Caducado o fallido | No suma nada |
| Reembolsado | Queda anotado, pero **el saldo no se descuenta**: hazlo tú en el panel |

Cada recarga queda en la tabla `renovax_topups`. Un aviso repetido no suma dos veces.

## Si el saldo no se actualiza

Revisa el registro de errores de PHP (líneas que empiezan por `[renovax]`) y el historial de webhooks en RENOVAX Payments:

| Respuesta | Causa |
| --- | --- |
| 401 | El Webhook Secret no coincide |
| 503 `temporary_error` | Datos de conexión, tabla o columnas incorrectos, o el cliente ya no existe |
| 503 `unknown_invoice` | Falta la recarga en `renovax_topups` |
