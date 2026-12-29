# Ciclos de recompra

Cada cuánto compra una cuenta cada producto y cuándo debería volver. Se guarda en `account_product_cycles` (una fila por cuenta y producto) y lo usan la bandeja comercial, los recorridos, los filtros de campañas, el riesgo de abandono y las oportunidades B2B.

Se recalcula cada noche (02:00), al recibir órdenes y con el botón **Recalcular** de Inteligencia de compra.

## Cómo se calcula

1. **Compras que cuentan**: órdenes completadas, con cliente identificado y producto del catálogo. No cuentan las canceladas ni las ventas a consumidor final.
2. **Una compra por día**: varias facturas del mismo producto en el mismo día (hora de la empresa) son una sola compra.
3. **Promedio del cliente**: el promedio simple de los días entre una compra y la siguiente del **mismo producto**. Cada presentación (1,5 kg, 7 kg…) es un producto distinto y tiene su propio ciclo.
4. **Cuándo se usa ese promedio**: con 3 compras o más y si no es menor al **ciclo mínimo**. Un promedio menor queda a la vista como «descartado» y no mueve ninguna fecha.
5. **Si no se usa el promedio**, se toma el primero que exista:
   1. el ciclo del producto (Catálogo);
   2. el ciclo de su subcategoría más específica;
   3. el de la categoría que la contiene, y así hacia arriba.

   Si no hay ninguno, no hay fecha estimada ni recordatorio.
6. **Próxima compra estimada** = última compra + ciclo. **Recordatorio** = esa fecha menos los días de aviso (del producto o, si no tiene, de la categoría).

**Patrón**: *regular* si la desviación es de hasta el 25 % del promedio, *irregular* si es mayor, *pocos datos* con menos de 3 compras o con el promedio descartado.

La precisión de la estimación (Reglas de puntaje y Analítica) usa las mismas reglas.

### Qué no tiene en cuenta

- La cantidad comprada: llevar dos bultos no alarga el ciclo.
- El número, la especie o el tamaño de las mascotas.
- El historial que no se ha cargado. Con un solo mes de facturas, quien llega a 3 compras del mismo producto lo hizo por fuerza con intervalos de 15 días o menos: los promedios salen cortos hasta cargar más meses.

## Configuración

**Inteligencia de compra → Ciclos por categoría** (`accounts.manage` para editar). Se guarda en `tenants.settings.purchase_cycles`:

| Campo | Qué hace |
| --- | --- |
| `minimum_days` | Ciclo mínimo general. `0` = no se descarta ningún promedio |
| `categories[].path` | Ruta completa de la categoría (`ALIMENTOS > ALIMENTO SECO`), sin distinguir mayúsculas |
| `categories[].cycle_days` | Ciclo por defecto |
| `categories[].reminder_days` | Días de aviso |
| `categories[].minimum_days` | Mínimo propio de la categoría, en lugar del general |

Un valor vacío se hereda de la categoría que la contiene. El paquete Retail mascotas empieza con un mínimo de 10 días; las demás empresas, sin mínimo.

| Método | Ruta | Uso |
| --- | --- | --- |
| `GET` | `/api/insights/cycle-settings` | Mínimo y todas las categorías del catálogo con su valor |
| `PUT` | `/api/insights/cycle-settings` | Reemplaza el mínimo y todas las reglas |
| `POST` | `/api/insights/recalculate` | Aplica los cambios ya |
| `GET` | `/api/insights/cycles?source=category_default&discarded=1` | Ciclos por origen y con promedio descartado |

## Categorías de eSuite

`categoria_ruta` trae todos los niveles y se guarda como `products.attributes.category_path`, por ejemplo `ALIMENTOS > ALIMENTO SECO > ALIMENTO MANTENIMIENTO` o `MEDICAMENTOS > ANTIPARASITARIOS INTERNOS Y EXTERNOS`. `categoria` es solo el último nivel y `subcategoria` llega vacía en los productos revisados. Los productos sin ruta usan su `category`.
