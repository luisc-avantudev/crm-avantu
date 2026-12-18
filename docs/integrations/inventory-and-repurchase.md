# Inventario, precios y recompra (fase 6)

El CRM no reemplaza al ERP: el stock, los precios y las reservas se consultan en el sistema de origen a través del **conector del tenant** (README §10). Todo se configura por tenant en **Integraciones y API** y **Recompra e inventario**; no hay código por cliente.

## Conector

| Tipo | Stock | Precios | Reservas |
|---|---|---|---|
| `snapshot` (por defecto) | Lo que el sistema de origen envía a `POST /api/v1/inventory/sync` (o `/api/integrations/inventory/sync`) | Listas de precio del CRM | No |
| `http` (en vivo) | `POST {endpoint}/availability` | `POST {endpoint}/prices` | `POST {endpoint}/reservations`, si se marca que el sistema las permite |

Los productos se identifican por `sku` o `external_id` (configurable). Con "stock por tienda", se consulta la tienda de la última compra del cliente.

Contrato del conector `http` (token Bearer, cifrado en `integrations.credentials`):

```http
POST {endpoint}/availability   {"keys": ["CROQ-A"], "store": null}
→ {"data": [{"key": "CROQ-A", "quantity": 12, "available": true}]}

POST {endpoint}/prices         {"keys": ["CROQ-A"], "account_ref": "1234"}
→ {"data": [{"key": "CROQ-A", "price": 81000, "list_price": 90000, "promotion": "Semana mascotera", "currency": "COP"}]}

POST {endpoint}/reservations   {"key": "CROQ-A", "quantity": 2, "store": null, "account_ref": "1234", "expires_at": "…"}
→ {"reservation_id": "RES-77"}
```

Carga de inventario (`snapshot`), idempotente por producto y tienda:

```json
{"source": "esuite", "items": [{"sku": "CROQ-A", "store": "Bogotá Norte", "quantity": 12, "reserved": 1}]}
```

Cada carga y cada revisión de agotados queda en `integration_runs`.

## Recordatorios ligados al stock

Con **Consultar el stock** activo (`tenants.settings.repurchase`), cada recordatorio con producto pasa por `StockGate` al programarse y otra vez justo antes de enviarse:

1. Hay stock (por encima del umbral): sale normal.
2. Agotado y la regla es "ofrecer sustituto": se ofrece el producto disponible del mismo `substitute_group` (primero la marca habitual, luego el de más stock). Las variables `product.*` y el enlace usan el sustituto; `{{ product.original_name }}` muestra el agotado.
3. Sin sustituto: el mensaje queda **pospuesto** (`postponed`) unos días y se vuelve a evaluar; pasado el máximo, se suprime con `out_of_stock`.
4. Si el conector no responde, el stock se considera desconocido y el mensaje se pospone (`stock_unknown`): nunca se envía a ciegas.

## Alertas de agotados

`integrations:check-stock` corre cada hora (y con "Revisar stock ahora"). Para los productos que los clientes deberían recomprar en el horizonte configurado (fecha estimada entre N días atrás y N días adelante) consulta el stock y abre una alerta con los clientes y las unidades habituales. Se resuelve cuando vuelve el stock o desaparece la demanda.

**Aviso por correo.** En Ajustes de recompra, "Enviar las alertas de agotados a" guarda hasta 10 correos del equipo de la tienda (compras o inventario) en `tenants.settings.repurchase.alert_emails`. Cada revisión que abre alertas nuevas manda un solo correo (`StockAlertsMail`) con esas alertas: producto, stock, clientes que lo necesitan y unidades estimadas. Una alerta que sigue abierta no se vuelve a enviar. Sin correos configurados, las alertas solo se ven en pantalla y en el webhook. Si el envío falla, la alerta queda abierta igual y el error se reporta. En local el correo no se envía: queda escrito en `backend/storage/logs/laravel.log`.

## Enlaces de recompra

`cart_url` con `{items}`, cada producto escrito con `item_format` (`{key}`, `{quantity}`) y unido con `item_separator`. Ejemplo: `https://tienda.example.com/cart/add?items={items}` → `…?items=CROQ-A:2,SNACK-1:3`.

- `{{ repurchase.link }}`: producto habitual (o su sustituto) con la cantidad de la última compra.
- `{{ repurchase.basket_link }}`: la última canasta; con revisión de stock, los agotados se cambian por su sustituto o se omiten.
- El cliente recibe un enlace corto `/r/{tenant}/{token}` que cuenta el clic y redirige al carrito. Vencido o desconocido, lleva a la página de la tienda.
- Los asesores generan enlaces desde la ficha de la cuenta (`POST /api/accounts/{id}/repurchase-links`).

## Precios y domicilio en los mensajes

`{{ product.price }}`, `{{ product.list_price }}` y `{{ product.promotion }}` salen del `PriceProvider`. Con el conector `snapshot`: precio de lista de la lista base y, si otra lista activa dentro de sus fechas tiene un precio menor, ese precio y su nombre como promoción. `{{ delivery.conditions }}` usa el texto por zona de la cuenta o el general.

## Venta cruzada y Next Best Action

- `cross_sell_rules`: si compró un producto o categoría (en una ventana de días, opcionalmente solo para un segmento), sugerir un producto o los más vendidos de una categoría que no haya comprado. Con revisión de stock solo se sugieren productos disponibles. Variable: `{{ cross_sell.product }}`.
- Next Best Action (`GET /api/accounts/{id}/next-best-actions`): reglas configurables por tenant con una señal (recompra vencida, reposición próxima, riesgo de abandono, segunda compra, venta cruzada, sensibilidad a promociones), un puntaje mínimo, un segmento, un canal y un peso. Las acciones se ordenan por peso + prioridad/10; una reposición sin stock ni sustituto baja a la mitad.
