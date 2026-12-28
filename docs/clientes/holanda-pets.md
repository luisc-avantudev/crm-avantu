# Cliente: Holanda Pets

Tienda de mascotas en Colombia con punto físico y tienda virtual. Es el primer cliente del CRM y usará el **módulo B2C** con el paquete **Retail mascotas**. Todo lo de este documento es **configuración del tenant**, no código.

Objetivo del cliente: pasar de una gestión transaccional a un modelo de inteligencia comercial, recurrencia, fidelización y desarrollo del valor de sus clientes. Quieren saber a quién contactar, cuándo, con qué propuesta y qué resultado generó la gestión.

---

## Sistemas del cliente

| Sistema | Uso | Estado |
|---|---|---|
| **eSuite** (ERP) | Ventas, clientes, productos, existencias y precios | API revisada y conector construido (solo lectura). **Pendiente:** primera corrida contra el servidor real |
| POS | Ventas del punto físico | Confirmar si las ventas quedan registradas en eSuite |
| Tienda virtual | Ventas online y destino de los enlaces de recompra | Confirmar si las ventas quedan registradas en eSuite |
| WhatsApp Business | Recordatorios y conversación | Holanda Pets debe tramitar su cuenta a su nombre (Meta Business verificado y número dedicado) |

Si todas las ventas quedan en eSuite, será la **única fuente de compras** y la fase 3 se simplifica.

### Qué revisar en la API de eSuite

Revisado con la guía de eSuite (consultada contra el ambiente de pruebas el 2026-11-24). El conector está en [docs/integrations/esuite.md](../integrations/esuite.md).

- [ ] Ventas del POS y de la tienda virtual, con canal, tienda o bodega: la factura no trae canal ni sede
- [x] Cliente identificado en cada venta: `recibo.tercero` con documento, teléfono y correo
- [ ] Líneas con precio de lista, precio final, descuento y promoción: hay cantidad, valor unitario y total por línea; promociones no
- [x] Productos con marca, presentación y categoría: categoría y especie sí; marca casi siempre vacía; presentación dentro del nombre
- [x] Existencias por bodega (`/inventory/stock`)
- [x] Precios vigentes por lista de precios; promociones no están en la API
- [x] Reservas: no existen en la API
- [ ] Consulta por fecha de modificación: sí para productos (`updated_since`); las facturas no tienen listado y se recorren por id
- [x] Autenticación: API key + token (usuario y contraseña). Límites de uso: por confirmar con eSuite

---

## Configuración del tenant

### Paquete

**Retail mascotas**, módulo B2C. El módulo B2B queda disponible si en el futuro venden al por mayor (por ejemplo, a veterinarias).

### Objeto personalizado: Mascota

| Campo | Tipo |
|---|---|
| Nombre | texto |
| Especie | lista (perro, gato, otro) |
| Raza | texto |
| Tamaño | lista (pequeño, mediano, grande) |
| Fecha de nacimiento | fecha |
| Etapa de vida | **calculado** desde la fecha de nacimiento y la especie (cachorro, adulto, senior) |
| Necesidades relevantes | texto / etiquetas |

Cada mascota se vincula a una cuenta persona. Las líneas de orden pueden asociarse a la mascota cuando aplique.

### Segmentos por frecuencia

Ventana móvil configurable, por defecto 12 meses, contando compras por cuenta:

| Segmento | Compras en la ventana |
|---|---|
| Esporádicos | 1 a 3 |
| Persas | 4 a 6 |
| Pixies | 7 a 9 |
| Creyentes | 10 o más |

Los segmentos guardan historial, así se ven avances y retrocesos.

### Variables de microsegmentación y dónde salen

| Variable | Origen en el CRM |
|---|---|
| Especie y etapa de vida | Objeto Mascota |
| Categorías, productos, marca y presentación | `order_items` + catálogo |
| Cadencia de compra | `account_product_cycles` |
| Canal y zona | `orders.channel`, `accounts.zone` |
| Ticket y margen | `orders.total`, `orders.margin` |
| Sensibilidad promocional | `account_scores.promo_sensitivity` (descuentos y promociones por línea) |
| Riesgo de abandono | `account_scores.churn_risk` |

### Recurrencia por tipo de producto

Cada producto se clasifica con `recurrence_type`: consumo, reposición, administración periódica, seguimiento u ocasional. Holanda Pets define el ciclo en días y la anticipación del recordatorio por producto o categoría, y puede modificarlos a mano.

---

## Requerimientos y fase en que se cubren

| # | Requerimiento | Fase principal | Complementa |
|---|---|---|---|
| 1 | Recurrencia por tipología de producto | 3 | 4 |
| 2 | Recurrencia personalizada por cliente | 4 | — |
| 3 | Información integral de clientes y mascotas | 2 y 3 | — |
| 4 | Automatizaciones y comunicaciones | 5 | 6 |
| 5 | Inventario y facilidad de recompra | 6 | — |
| 6 | Segmentación y oportunidades comerciales | 4 | 6 (venta cruzada y Next Best Action) |
| 7 | Alertas y gestión comercial | 5 | 4 |
| 8 | Reportes e indicadores | 7 | 4 y 5 |
| 9 | Administración y configuración | 1 | 2 y 5 |

### Detalle de puntos específicos

| Lo que piden | Cómo se cubre |
|---|---|
| Promedio y variación de días entre compras; patrón regular o irregular | Motor de recurrencia (fase 4) |
| Marcas, presentaciones habituales y sustitutos | Grupos de sustitutos en el catálogo + detección de cambios (fases 3 y 4) |
| Alta probabilidad de segunda compra | `second_purchase_prob` sobre Esporádicos con una compra (fase 4) |
| Persas con potencial de pasar a Pixies | Bandeja configurable por segmento + puntaje (fases 4 y 5) |
| Pixies y Creyentes atrasados | Bandeja de recompra vencida filtrada por segmento (fase 5) |
| Venta cruzada | `cross_sell_rules`, por ejemplo: compra alimento y no antipulgas (fase 6) |
| Registro de respuestas: necesita, compró en otro lugar, aplaza | `engagement_outcomes` y respuestas de WhatsApp (fase 5) |
| Suspender recordatorios si ya compró por cualquier canal | Supresión en journeys + sincronización frecuente con eSuite (fase 5) |
| Consultar disponibilidad y alertar agotados | `InventoryProvider` del conector de eSuite (fase 6) |
| Reservas para clientes recurrentes | Solo si eSuite las permite (fase 6) |
| Precisión de las fechas estimadas | Reporte de error en días (fase 7) |
| Clientes Activos Recurrentes (CAR) | Reporte de recurrencia (fase 7) |
| Ventas y margen incremental con grupos de comparación | Holdout por journey (fase 7) |
| Probar automatizaciones antes de activarlas | Modo de prueba de journeys (fase 5) |

### Puntos

Acordado en la reunión del 8 de octubre de 2026, tomando el modelo de Leal: **1 punto por cada $5.000** en compras y premios **desde 30 puntos** (por ejemplo, un pouch de $3.000). Es la regla por defecto del módulo Puntos; ver [docs/puntos.md](../puntos.md).

Pendiente: la tabla oficial de premios (la comparte la gerencia de La Holanda) y si eSuite recibe las redenciones como saldo a favor.

---

## Hitos con el cliente

1. **Cierre de la fase 3:** sus ventas históricas cargadas y asociadas a cuentas; medición de cobertura de cliente identificado (meta propuesta: 80 %).
2. **Cierre de la fase 4 (primera entrega):** segmentos Esporádicos a Creyentes y fechas estimadas de recompra con sus propios datos.
3. **Cierre de la fase 5:** piloto de recordatorios por WhatsApp con un grupo pequeño de clientes.
4. **Cierre de la fase 7:** primer informe de impacto frente al grupo de control.

## Acuerdos pendientes

- [ ] Confirmar qué expone la API de eSuite y si centraliza las ventas de todos los canales
- [ ] Acordar la primera entrega al cierre de la fase 4
- [ ] Inicio del trámite de WhatsApp Business a su nombre
- [ ] Aceptar el uso de grupos de control para medir el incremental
- [ ] Captura del documento o teléfono del cliente en caja
- [ ] Definir los ciclos iniciales por categoría de producto
