# Analítica y medición (fase 7)

Pantalla **Analítica** (`/analitica`), módulo `analytics` del plan (Growth y Enterprise), permiso `accounts.view` para ver y `accounts.manage` para recalcular y cambiar definiciones.

## Datos precalculados

PostgreSQL no aplica Row Level Security a las vistas materializadas, y con `FORCE RLS` un `REFRESH` solo vería las filas del tenant en contexto. Por eso las "vistas materializadas" son **tablas por tenant con RLS** que un job reconstruye completas en una transacción (`App\Domain\Analytics\Actions\RefreshAnalytics`):

| Tabla | Contenido |
|---|---|
| `analytics_monthly_metrics` | Una fila por mes (zona horaria del tenant, últimos 24 meses): órdenes, ventas, clientes activos/nuevos/que volvieron, tasa de recompra, días entre compras, activos recurrentes, cuentas recuperadas (y tras recordatorio), precisión de la fecha estimada y embudo de recordatorios |
| `analytics_cohorts` | Cohortes por mes de primera compra: tamaño y, por cada mes siguiente, clientes que compraron, órdenes y ventas |
| `analytics_segment_transitions` | Por mes: cuentas en el segmento A al inicio y en el B al final (`NULL` = sin segmento) |
| `analytics_journey_results` | Por mes, recorrido y grupo (`treatment` / `control`): recordatorios, entregados, respondidos, convertidos y ventas en la ventana |

Refresco: `tenants:run analytics:refresh` cada noche a las 02:30 (encola `RefreshAnalyticsJob` por tenant, después del recálculo de insights de las 02:00), o el botón **Actualizar ahora** (`POST /api/analytics/refresh`). `php artisan tenants:run "analytics:refresh --now"` lo ejecuta sin cola.

## Definiciones

- **Tasa de recompra**: clientes con 2 o más compras / clientes con al menos una, acumulado al cierre del mes.
- **Activos recurrentes**: clientes con 2+ compras cuya última compra está dentro de la ventana activa (90 días por defecto).
- **Cuenta recuperada**: compra después de más de N días sin comprar (90 por defecto); "tras recordatorio" si recibió uno en los N días previos (30 por defecto).
- **Precisión de la fecha estimada**: para cada recompra, diferencia entre el intervalo real y el estimado (media histórica con 2+ intervalos previos si no es menor al ciclo mínimo, o el ciclo del producto o de su categoría; ver ciclos-de-recompra.md); se informa el error medio y el % dentro de la tolerancia (7 días por defecto).
- Las cuatro se ajustan por tenant en **Definiciones** (`GET/PUT /api/analytics/settings`, en `tenants.settings.analytics`).

## Grupos de control por recorrido

Cada recorrido tiene `holdout_percent` (0–50 %) y `conversion_window_days` (1–90, por defecto 14) en `settings`. Al programar recordatorios (`MaterializeDueJourneys`), una cuenta alcanzable (con contacto que dio consentimiento y sin compra posterior) cae en control según un hash estable de recorrido y cuenta (`App\Domain\Analytics\Support\Holdout`): no recibe mensaje y queda un registro `suppressed` con motivo `holdout` en la fecha en que lo habría recibido.

Unidad de medida: recordatorio = recorrido × cuenta × producto × compra que ancla el ciclo. Es **tratamiento** si al menos un mensaje salió (`sent`, `delivered`, `replied`) y **control** si fue retenida. Convierte si la cuenta compra el producto (o un sustituto del mismo grupo) dentro de la ventana después de la fecha programada; las ventas son todo lo que compró en esa ventana.

El informe (`GET /api/analytics/report?from=YYYY-MM&to=YYYY-MM`) compara las tasas de conversión, calcula la diferencia en puntos, la mejora relativa, las conversiones y ventas incrementales (`(tasa tratamiento − tasa control) × recordatorios enviados`) y el valor p de una prueba de dos proporciones. Con menos de 30 unidades en algún grupo se marca como muestra pequeña. El total suma los incrementales de cada recorrido.

## Comparativos y exportación

- `GET /api/analytics/monthly`: cada mes con los valores del mes anterior y del mismo mes del año anterior.
- `GET /api/analytics/cohorts`, `GET /api/analytics/segment-transitions`.
- `GET /api/analytics/export/{monthly|cohorts|transitions|report}`: CSV UTF-8 con BOM separado por `;` (Excel en español). Los textos que empiezan por `=`, `+`, `-` o `@` se neutralizan.

Todos aceptan `from` y `to` (`YYYY-MM`, hasta 24 meses; por defecto los últimos 12).
