# Ingesta genérica de catálogo y órdenes

El CRM expone un contrato normalizado para conectores ERP/POS y cargas históricas. La integración envía páginas en orden ascendente de fecha y repite la última página con seguridad: cada registro usa una clave única `(tenant_id, source, external_id)`.

## Sincronización

- `POST /api/integrations/products/sync`: hasta 1.000 productos por página.
- `POST /api/integrations/orders/sync`: hasta 500 órdenes por página; las líneas de cada orden se reemplazan de forma atómica al volver a enviar la misma clave.
- `source` identifica de forma estable el sistema, por ejemplo `esuite`, `pos` o `webstore`.
- Autenticar con el token Sanctum del tenant y enviar el encabezado `X-Tenant`.
- El llamador conserva su cursor de fecha de modificación y puede importar los 12 meses históricos enviando páginas hasta alcanzar el cursor actual.

Ejemplo de orden:

```json
{
  "source": "esuite",
  "orders": [{
    "external_id": "FAC-10492",
    "occurred_at": "2026-11-30T18:20:00-05:00",
    "channel": "pos",
    "store": "Bogotá Norte",
    "currency": "COP",
    "customer": {
      "name": "Ana Pérez",
      "type": "person",
      "document_type": "cc",
      "document_number": "1.234.567.890",
      "email": "ana@example.com",
      "phone": "+57 300 000 0000"
    },
    "items": [{
      "external_id": "1",
      "product_external_id": "SKU-FOOD-01",
      "sku": "FOOD-01",
      "product_name": "Alimento adulto 2 kg",
      "category": "Alimento",
      "brand": "Marca",
      "presentation": "2 kg",
      "recurrence_type": "consumption",
      "cycle_days": 30,
      "reminder_days": 5,
      "quantity": 1,
      "list_price": 90000,
      "unit_price": 81000,
      "discount": 9000,
      "promotion": {"name": "Descuento de temporada"}
    }]
  }]
}
```

Las cuentas se asocian solo cuando documento, correo o teléfono identifican una cuenta sin ambigüedad. Si no existe y el envío incluye nombre e identificador, se crea una cuenta; si hay varios candidatos, la orden queda sin asociar para conciliación manual. La respuesta incluye contadores `created`, `updated` y `unmatched`.

## Estado del conector eSuite

La API del tenant todavía está pendiente de revisión con Holanda Pets. Este contrato permite empezar la integración y la carga histórica sin inventar rutas, autenticación ni campos propios de eSuite. Cuando el cliente confirme sus capacidades, se implementará y configurará el adaptador de extracción/cursor correspondiente. La meta de cobertura del 80 % se mide con las ventas reales del cliente después de esa carga.

## Inteligencia de recompra (fase 4)

Las órdenes completadas actualizan de forma incremental las recurrencias y puntajes. El proceso tenant-wide `insights:recalculate` también corre diariamente a las 02:00.

- `GET /api/insights/cycles` y `GET /api/insights/scores` consultan ciclos y puntajes.
- `GET /api/insights/backtest` entrega compras evaluadas y error absoluto medio/mediano en días; usa el ciclo del producto como respaldo cuando no hay tres compras previas.
- `GET/PUT /api/insights/scoring-rules` lee y configura los pesos de prioridad, el umbral de ciclos para riesgo de abandono y la probabilidad previa de segunda compra.
- `/api/segments` permite crear reglas AND/OR sobre propiedades de cuenta, puntajes y campos personalizados activos. Sus membresías conservan fecha de entrada y salida.

Los endpoints y el menú requieren la función `b2c`. La lógica está implementada; el resultado cuantitativo del backtest y la validación comercial de segmentos quedan pendientes hasta importar el histórico real y recibir la validación de Holanda Pets.
