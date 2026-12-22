# Conector eSuite (ERP de Holanda Pets)

eSuite GetData API es el ERP donde viven el catálogo, el inventario, los terceros y las facturas. El autopago ya la usa (allí se llama `eholding`). El CRM la usa **solo para leer**: el cliente HTTP (`EsuiteClient`) expone únicamente `GET`, más el inicio de sesión.

No es lógica especial de un cliente: es un tipo de conector (`provider = esuite`) que cualquier tenant con eSuite puede configurar en **Integraciones → Conector de inventario y precios**.

## Qué hace

| Parte | Endpoint de eSuite | Destino en el CRM | Frecuencia |
| --- | --- | --- | --- |
| Productos | `GET /api/v1/items?updated_since=…&listaprecio_id=…` (paginado, 500) | `products` (source `esuite`, `external_id` = `codigointerno`) | cada hora (`:40`) |
| Clientes | `GET /api/v1/providers?vinculocomercial=CLIENTE` (paginado; campos reales `tipodocumento`, `contactoemail`, `telefonocelular`) | `accounts`, por documento (índice en memoria, sin una consulta por cliente) | cada noche (01:30) |
| Facturas | `GET /api/v1/invoices/?id=N`, una por una | `orders` + `order_items` (source `esuite`) | cada hora (`:40`) |
| Stock en vivo | `GET /api/v1/inventory/stock?codigointerno=…&bodega_id=…` o `stock_total` de `/items/{codigo}` | revisión de stock antes de recordar una recompra | al enviar |
| Precio en vivo | `GET /api/v1/items/{codigo}?listaprecio_id=…` | precio del mensaje de recompra y de las cotizaciones | al enviar o cotizar |

Reglas que sigue (las mismas del autopago y de la guía de eSuite):

- Cada petición lleva `X-API-Key` y `Authorization: Bearer <token>`. El token sale de `POST /api/v1/auth/login` (formulario), se guarda en caché durante `expires_in` menos un minuto y, ante un `401`, se pide otro y se reintenta una vez.
- Timeout corto (8 s por defecto). Si eSuite falla, la corrida queda registrada con el error en **Sincronizaciones recientes** y en `last_error`; el CRM sigue funcionando.
- No se calcula nada contra eSuite en vivo: todo se copia a tablas propias del CRM y los ciclos, puntajes y segmentos se recalculan ahí (`RecalculateAccountInsightsJob`).
- Los campos que el CRM administra (tipo de recurrencia, ciclo, grupo de sustitutos) nunca se sobrescriben al sincronizar productos. En clientes solo se llenan los datos vacíos.
- `source_payload` de cada orden guarda solo ids de eSuite (id, prefijo, consecutivo), no datos personales.

## Mapeo

- **Producto**: `codigointerno` → `external_id` y `sku`; `nombre` → `name`; `categoria` → `category`; `marca` → `brand` (casi siempre viene vacía); la presentación se lee del final del nombre (`… X 1.5 KG` → `1.5 KG`). En `attributes`: código de barras, ruta de categoría, especie (etiquetas con `tipo = ESPECIE`), precio con y sin IVA y tasa de impuesto.
- **Cliente**: `identificacion` → `document_number` (la cuenta se busca solo por documento; si hay más de una, se deja para conciliar), `nombre`, `correo`, `celular`, `ciudad` → `zone`.
- **Factura**: `numero_factura` (o prefijo + consecutivo) → `external_id`; `recibo.fecha` → `occurred_at`; `recibo.tercero` → cliente; `recibo.lineas[]` → líneas (`codigo`, `descripcion`, `cantidad`, `valorunidad`, `valortotal`). Las ventas a consumidor final (documento `222222222222`, configurable en `final_consumer_ids`) quedan sin cliente. Si la factura trae `anulada` o un `estado` con "ANUL", queda como `cancelled`.

Para no duplicar, una carga manual del historial (Excel/CSV por `POST /api/integrations/orders/sync`) debe usar `source = esuite` y el mismo número de factura como `external_id`.

## Lista de precios

eSuite solo llena `listas_precio` cuando la petición lleva `listaprecio_id`, y no se conoce un endpoint que liste las listas. Cada entrada trae `listaprecio_id`, `nombre`, `valorventa`, `valorventa_con_impuestos` y `maxtasadesc` (verificado el 2026-12-22).

- Si en Integraciones hay una lista configurada, se usa esa.
- Si está vacía, se prueban los ids 1 a 20 en orden y se usa la primera que traiga precios. El resultado se recuerda un día.
- Si el producto no está en la lista (o su precio es 0), se usa `precio_venta_con_impuestos`.

Vale igual para la sincronización de productos y para el precio en vivo. Cuando cambia la lista usada, la siguiente sincronización vuelve a leer todo el catálogo (`config.cursors.items_price_list`).

## Recorrido de facturas

eSuite todavía no tiene un listado de facturas, así que se recorren los ids en orden: desde `invoice_start_id` (la primera vez) o desde el último id leído (`config.cursors.last_invoice_id`). La corrida para tras `max_misses_in_a_row` ids seguidos que no existen (50 por defecto) o tras `max_invoices_per_run` intentos (2.000), con una pausa de `delay_ms` (250 ms) entre llamadas. eSuite limita las peticiones (responde `429`, verificado el 2026-12-09 a partir de unas 900 facturas seguidas con 100 ms): el cliente espera lo que indique `Retry-After` (o 2, 5, 15, 30 y 60 s) y reintenta; si sigue rechazando, la corrida termina con el error, conserva lo leído y la siguiente continúa desde ahí. Tras un `429`, el resto de la corrida va más despacio. El cursor se guarda cada 100 facturas, así que una corrida cortada continúa donde quedó.

Carga inicial, desde el servidor:

```bash
php artisan tenants:run "esuite:sync --only=products" --tenant=holanda-pets
php artisan tenants:run "esuite:sync --only=customers" --tenant=holanda-pets
php artisan tenants:run "esuite:sync --only=invoices --from-id=1 --max=50000" --tenant=holanda-pets
```

También hay un botón **Sincronizar ahora** en Integraciones (`POST /api/integrations/esuite/sync`, encola `SyncFromEsuiteJob`).

## Configuración

En Integraciones, tipo **eSuite**: URL de la API, API key, usuario, contraseña (se guardan cifrados y nunca se devuelven), lista de precios, bodega y el id de factura desde el cual empezar. Las credenciales de pruebas y de producción son distintas y las entrega el responsable del proyecto. **Nunca van al repositorio.**

El servidor de pruebas de eSuite usa `http://` sin TLS, por eso este conector acepta `http` (los demás conectores exigen `https`). En producción debe usarse `https`. La URL tampoco puede apuntar a una red interna, salvo con `INTEGRATIONS_ALLOW_PRIVATE_NETWORKS=true` en local.

## Por verificar contra el servidor real

La guía de eSuite (verificada el 2026-11-24) deja abiertos puntos que este conector lee de forma defensiva. Hay que confirmarlos en la primera corrida real:

1. Que los ids de factura sean consecutivos y cuál es el último (define `invoice_start_id` y `max_misses_in_a_row`).
2. Cómo se marca una factura anulada y si aparecen otros tipos de documento.
3. ~~El formato que acepta `updated_since`~~ Verificado el 2026-12-09: acepta `2026-12-09T09:50:00` y `2026-12-09 09:50:00`; responde 422 a una fecha sola y 500 si lleva zona (`Z` o `+00:00`). El conector envía la hora local del tenant sin zona, con 10 minutos de solape.
4. Los nombres de campos del listado de `/providers` (se leen `nombre`, `identificacion`, `correo`, `celular`, `ciudad`) y del saldo en `/inventory/stock` (`saldo`).
5. ~~La forma de `listas_precio` en `/items/{codigo}`~~ Verificada el 2026-12-22 (ver «Lista de precios»). Falta confirmar si cambiar un precio de lista actualiza el `updated_at` del producto; si no, la sincronización no lo vería hasta que el producto cambie.
6. El límite exacto de peticiones por minuto (hoy se sabe que existe y que 100 ms entre llamadas lo supera).

Pendiente del lado de eSuite (pedido sugerido): un `GET /invoices` con listado y filtros por fecha, cliente y `updated_since`, que reemplazaría el recorrido id por id.
