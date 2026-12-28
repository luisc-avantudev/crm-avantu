# Puntos por cliente

Módulo `loyalty` («Puntos»). No está en ningún plan: el superadministrador lo activa en **Empresas → Configurar → Módulos**. Código en `backend/app/Domain/Loyalty`.

## Regla

| Ajuste | Por defecto |
|---|---|
| Pesos en compras por cada punto | 5.000 |
| Mínimo de puntos para redimir | 30 |

- Se cuentan puntos completos por factura: una compra de $83.000 da 16 puntos.
- La base es el total de la factura, con impuestos y descuentos.
- Cambiar la regla no modifica los puntos ya registrados.
- Los puntos no vencen.

La regla se cambia en **Puntos → Ajustes de puntos** (permiso `settings.manage`) y se guarda en `tenants.settings.loyalty`.

## Saldo e historial

El saldo es la suma de `loyalty_movements`; no se guarda aparte. Los movimientos no se editan ni se borran:

| Tipo | Efecto |
|---|---|
| `earn` (acumulación) | Suma puntos |
| `redeem` (redención) | Resta puntos, a cambio de un premio o de una cantidad escrita |
| `adjust` (corrección) | Suma o resta para arreglar un error; exige motivo |

Ningún movimiento deja el saldo en negativo. La cuenta se bloquea mientras se registra, así que dos redenciones a la vez no gastan los mismos puntos. Al fusionar dos cuentas, la que queda conserva los puntos de ambas.

Los movimientos a mano se registran en la pestaña **Puntos** de la ficha del cliente (permiso `accounts.manage`). El menú **Puntos** muestra los de toda la empresa, los premios y los eventos de eSuite.

## Webhook de eSuite

```
POST {API}/api/webhooks/esuite/{empresa}
X-Webhook-Token: es_…
```

La dirección y el token se crean en **Ajustes de puntos**. El token también se acepta como `Authorization: Bearer` o en la URL (`?token=`), por si eSuite solo permite configurar una dirección. En la URL queda escrito en los registros del servidor: es preferible el encabezado.

| Respuesta | Significado |
|---|---|
| 202 | Recibido y guardado; `status` dice qué pasó |
| 401 | Token equivocado o empresa inexistente |
| 404 | La empresa no tiene el módulo |
| 413 / 422 | Más de 512 KB / cuerpo vacío |

Cada evento se guarda completo en `loyalty_events` antes de leerlo. Estados:

| Estado | Qué significa |
|---|---|
| `processed` | Se registraron los puntos |
| `duplicate` | La factura ya estaba registrada |
| `unmatched` | Ninguna cuenta tiene ese documento. Crea la cuenta y reintenta |
| `ignored` | Consumidor final, factura anulada o compra que no llega a un punto |
| `review` | Formato desconocido, total negativo, documento en varias cuentas, saldo insuficiente para el premio o anulada después de registrar puntos |
| `failed` | Error al procesar |

Los que no quedaron registrados se pueden reintentar en **Puntos → Eventos de eSuite**.

### Supuestos por confirmar con eSuite

eSuite no ha confirmado el JSON. Se asume la misma factura que devuelve `GET /invoices` (sola o dentro de `data`):

| Dato | Campo |
|---|---|
| Número | `numero_factura`, o `prefijo` + `consecutivo`, o `esuite_invoice_id` |
| Cliente | `recibo.tercero.identificacion` |
| Total | `recibo.total` |
| Fecha | `recibo.fecha`, hora local de la empresa si no trae zona |
| Productos | `recibo.lineas[]`: `codigo`, `cantidad`, `valortotal` |

Todo esto vive en `Loyalty/Esuite/InvoiceEventParser.php`. Cuando llegue un evento real se ajusta solo esa clase y se reintentan los eventos guardados.

### Redención desde una factura

Un premio puede llevar el código del producto en eSuite. Si la factura trae ese código **con valor $0**, se descuentan sus puntos. Los puntos de esa misma compra no alcanzan para pagarlo: primero se redime y luego se acumula. Si el saldo no alcanza, la compra acumula y el evento queda por revisar.

Usa el código solo si las redenciones se hacen en eSuite. Si se registran a mano en el CRM y además salen en una factura, se descontarían dos veces, salvo que el registro manual lleve el número de la factura.

### Una factura cuenta una sola vez

Se identifica por su número, sin importar si llegó por el webhook o se escribió a mano.

## Pendiente

- Tabla oficial de premios de Holanda Pets.
- Enviar las redenciones a eSuite como saldo a favor: falta saber si lo permite. Hoy quedan solo en el CRM.
- La sincronización de facturas (`esuite:sync`) no acumula puntos; solo lo hacen el webhook y el registro manual.
