# API pública y webhooks salientes

## API pública (`/api/v1`)

Para sistemas (ERP, POS, tienda, BI) que no usan una cuenta de usuario. Un administrador crea la clave en **Integraciones y API**; se muestra una sola vez y solo se guarda su hash. La clave define el tenant: no se envía `X-Tenant`.

```http
Authorization: Bearer crm_xxxxxxxxxx_…
```

| Método | Ruta | Permiso |
|---|---|---|
| GET | `/api/v1/accounts` (`search`, `document_number`, `email`, `phone`, `updated_since`, `per_page`) | lectura |
| GET | `/api/v1/accounts/{id}` | lectura |
| GET | `/api/v1/accounts/{id}/next-best-actions` | lectura (módulo B2C) |
| GET | `/api/v1/stock-alerts` | lectura (módulo B2C) |
| POST | `/api/v1/products/sync`, `/api/v1/orders/sync` | escritura (mismo contrato que `order-ingestion.md`) |
| POST | `/api/v1/inventory/sync` | escritura |
| POST | `/api/v1/accounts/{id}/repurchase-links` | escritura (módulo B2C) |
| POST | `/api/v1/leads` | escritura (módulo B2B, ver [../sales.md](../sales.md)) |

La clave de escritura también puede leer. Límite: el `api_requests_per_minute` del plan del tenant. Una clave revocada, vencida o de un tenant suspendido recibe 401/403.

## Webhooks salientes

Cada destino es una URL `https` (no se aceptan direcciones internas) con sus eventos y su propio secreto.

| Evento | Cuándo |
|---|---|
| `orders.ingested` | Llega una página de órdenes |
| `communication.status_changed` | Un mensaje queda enviado, entregado, respondido o fallido |
| `repurchase_link.clicked` | Un cliente abre un enlace de recompra |
| `stock.alert_opened` / `stock.alert_resolved` | Se abre o resuelve una alerta de agotado |
| `reservation.created` | Se crea una reserva |
| `lead.created` | Llega o se crea un lead (módulo B2B) |
| `opportunity.won` / `opportunity.lost` | Una oportunidad se gana o se pierde |
| `quote.accepted` | Se acepta una cotización |

Cuerpo: `{"id": "<uuid del evento>", "event": "…", "created_at": "…", "tenant": "<slug>", "data": {…}}`.

Encabezados: `X-Webhook-Id`, `X-Webhook-Event`, `X-Webhook-Timestamp` y `X-Webhook-Signature: sha256=HMAC_SHA256("{timestamp}.{cuerpo}", secreto)`. El receptor debe validar la firma y rechazar timestamps viejos.

Una respuesta 2xx entrega el evento. Si no, se reintenta 5 veces (1 min, 5 min, 15 min, 1 h). Tras 20 entregas fallidas seguidas el destino se apaga. Las entregas se ven y se reintentan desde la pantalla.
