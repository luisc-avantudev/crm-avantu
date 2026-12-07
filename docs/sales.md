# Ventas B2B (fase 8)

Módulo `b2b` del plan (Enterprise). Pantallas bajo **Ventas B2B**: Oportunidades (`/ventas/oportunidades`), Leads (`/ventas/leads`), Cotizaciones (`/ventas/cotizaciones`) y Reportes de ventas (`/ventas/reportes`). Permisos: `accounts.view` para ver, `accounts.manage` para crear y mover, `settings.manage` para **Ajustes de ventas** (token del formulario incluido). Código en `backend/app/Domain/Sales`.

## Pipelines y etapas

Cada tenant tiene al menos un pipeline (se crea solo con Prospección 10 %, Calificación 25 %, Propuesta 50 %, Negociación 75 %, Ganada 100 % y Perdida 0 %). Un pipeline necesita al menos una etapa abierta, exactamente una `won` y una `lost`. El estado de la oportunidad sigue el tipo de la etapa: pasar a la etapa perdida exige un motivo, y ganar o perder fija `closed_at`.

Valor ponderado = valor × probabilidad de la etapa.

## Leads

Orígenes: `form` (formulario web), `api`, `import` y `manual`. Estados: nuevo, contactado, calificado, descartado y convertido. Si llega `external_id`, el lead es idempotente por origen + `external_id`.

**Conversión** (`POST /api/sales/leads/{id}/convert`): usa la cuenta elegida, o una existente que coincida por documento, email o teléfono, o crea una cuenta organización (si tiene empresa) o persona. Agrega el contacto (o reutiliza el del mismo email) y, si se pide, una oportunidad en la primera etapa abierta.

**Importación** (`POST /api/sales/leads/import`, CSV o Excel): columnas en español o inglés (`nombre/name`, `empresa/company`, `cargo/job_title`, `email`, `telefono/phone`, `documento/document_number`, `valor/estimated_value`, `notas/notes`, `id/external_id`).

### Formulario web

Se activa en Ajustes de ventas, que muestra el fragmento HTML para el sitio del cliente.

```http
POST /api/forms/leads/{slug-del-tenant}
X-Form-Token: lf_…          (o el campo `token`)
Content-Type: application/json o application/x-www-form-urlencoded
```

Campos: `name` (obligatorio), `email` o `phone` (uno de los dos), `company`, `job_title`, `document_type`, `document_number`, `estimated_value`, `notes`, `source_detail`, `external_id`. El campo oculto `website` es una trampa para bots: si llega con valor, se responde 202 y no se guarda nada. Respuesta: 202. Límite: 10 por minuto por IP y 120 por minuto por tenant. El token se rota desde Ajustes de ventas.

### API pública

`POST /api/v1/leads` con una clave de escritura, mismos campos que el formulario. Ver [integrations/public-api.md](integrations/public-api.md).

## Oportunidades automáticas por recompra

Con la opción activa en Ajustes de ventas, `sales:generate-opportunities` (todos los días a las 06:15, o el botón **Recompras vencidas**) crea una oportunidad por cada cuenta **organización** con un producto cuya próxima compra estimada venció hace entre `grace_days` (7) y `max_days_overdue` (120) días. Clave única `repurchase:{cuenta}:{producto}:{fecha}`, así que no se repite. Valor = cantidad media de las últimas 3 compras × último precio. Cierre estimado: hoy + `close_in_days` (30).

## Cotizaciones

Número `{prefijo}{consecutivo}` por tenant (prefijo `COT-` por defecto). Cada línea: cantidad × precio, descuento %, impuesto %. El precio sale de la lista de precios de la cotización o del conector de precios. Vigencia por defecto 30 días; `sales:expire-quotes` (00:30) marca como vencidas las enviadas fuera de vigencia.

- **PDF**: `GET /api/sales/quotes/{id}/pdf` (generado sin dependencias externas).
- **Enviar**: email con el PDF adjunto, queda en la línea de tiempo de la cuenta.
- **Aceptar**: según `order_destination`:
  - `crm`: crea una orden (`source = quote`, `external_id` = número, canal `b2b`) que alimenta recompra e insights.
  - `erp`: la envía al conector (`OrderSink`) y guarda la referencia que devuelve.
  
  En los dos casos la oportunidad pasa a ganada con el total de la cotización. Eventos: `quote.accepted` y `orders.ingested`.

## Contrato del conector HTTP (opcional)

Se activan en **Integraciones** con "Recibe pedidos" (`supports_orders`) y "Entrega crédito" (`supports_credit`).

```http
POST {endpoint}/orders
{"number": "COT-0001", "account_ref": "<documento>", "currency": "COP", "notes": "…",
 "items": [{"key": "<sku o external_id>", "description": "…", "quantity": 2, "unit_price": 1000,
            "discount": 0, "tax": 380, "total": 2380}],
 "subtotal": 2000, "discount_total": 0, "tax_total": 380, "total": 2380}
→ {"order_id": "PED-123"}

POST {endpoint}/credit
{"account_ref": "<documento>"}
→ {"data": {"limit": 50000000, "available": 12000000, "overdue": 0, "term_days": 30, "blocked": false}}
```

El crédito se ve en la cotización (`GET /api/accounts/{id}/credit`) como aviso; no bloquea la venta.

## Reportes

`GET /api/sales/reports?from=&to=&month=` (fechas en la zona horaria del tenant):

- **Embudo**: oportunidades y valor por etapa.
- **Tasa de cierre**: ganadas / (ganadas + perdidas) cerradas en el periodo; ciclo de venta (días de creación a ganada, media y mediana) y ticket medio.
- **Pronóstico del mes**: ganado + ponderado de las abiertas con cierre estimado en el mes, total y por asesor.
- Motivos de pérdida y leads por origen y estado.

## Webhooks

Nuevos eventos: `lead.created`, `opportunity.won`, `opportunity.lost` y `quote.accepted`.
