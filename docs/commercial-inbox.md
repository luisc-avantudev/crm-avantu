# Bandeja comercial (fase 5)

La bandeja sirve tareas de seguimiento a los asesores del tenant, ordenadas por el puntaje de prioridad de cada cuenta. El comando tenant-aware `commercial:generate-tasks` corre a diario a las 06:00 (también se lanza desde el botón "Actualizar bandeja") y llena cuatro bandejas configurables por tenant:

| Bandeja (`queue`) | Origen | Clave de deduplicación |
| --- | --- | --- |
| `upcoming_replenishment` | `account_product_cycles` con recordatorio dentro de `days_ahead` días | `replenishment-cycle:{cuenta}:{producto}:{última compra}` |
| `overdue_repurchase` | Ciclos cuya fecha estimada pasó hace más de `grace_days` y menos de `max_days_overdue` días | la misma tarea del ciclo cambia de bandeja |
| `lagging_segments` | Miembros de los segmentos elegidos sin comprar hace `days_without_purchase` días | `lagging-segment:{segmento}:{cuenta}:{última compra}` |
| `upsell` | Cuentas con al menos `min_orders` compras, riesgo de abandono ≤ `max_churn_risk` y ticket menor que `below_average_ratio` × ticket promedio del tenant | `upsell:{cuenta}:{año-mes}` |

Las tareas se insertan con `insertOrIgnore` sobre la clave, así que recalcular no las duplica. Si entra una compra nueva, la tarea abierta del ciclo se cierra como compra realizada. Canal y asesor por defecto vienen de los ajustes.

Los ajustes viven en `tenants.settings.commercial_inbox` (valores por defecto en `App\Domain\Accounts\Commercial\InboxSettings::DEFAULTS`). Las bandejas de segmentos atrasados y potencial de subir empiezan apagadas.

## API

- `GET /api/commercial/inbox`: filtros `queue`, `status` (`open`, `overdue`, `completed`, `all`), `assigned_to`, `channel`, `product_id` y `segment_id`. `meta.queues` trae el número de tareas abiertas por bandeja.
- `POST /api/commercial/inbox/generate`: genera las tareas de hoy (requiere `accounts.manage`).
- `POST /api/commercial/activities/{activity}/outcome`: registra `contacted`, `no_answer`, `purchase`, `bought_elsewhere` (compró en otro lugar), `postponed` (el cliente aplaza), `follow_up` o `not_interested`, nota, canal y asesor. `follow_up` y `postponed` exigen `follow_up_at` y crean una tarea nueva vinculada a la misma cuenta, producto y segmento (la de `postponed` se titula "Aplazado por el cliente: …"). `purchase` y `bought_elsewhere` cierran además los demás recordatorios abiertos del mismo producto; `bought_elsewhere` queda como venta perdida.
- `GET` y `PUT /api/commercial/inbox-settings`: reglas de las bandejas, canal (`phone`, `email`, `sms`, `whatsapp`) y asesor por defecto. El asesor debe pertenecer al tenant.

Todos los endpoints requieren el módulo `b2c` y permisos de cuentas. Pruebas: `backend/tests/Feature/Crm/CommercialInboxTest.php`.
