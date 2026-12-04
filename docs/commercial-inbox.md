# Bandeja comercial (fase 5)

La bandeja sirve tareas de seguimiento de cuenta a asesores del tenant. Las tareas sugeridas nacen de `account_product_cycles` cuando su fecha de recordatorio cae en los próximos siete días. El comando tenant-aware `commercial:generate-tasks` corre diariamente a las 06:00 y usa una clave estable por cuenta, producto y última compra para no duplicar tareas al recalcular ciclos. Si entra una compra nueva, la tarea anterior se cierra automáticamente como compra realizada.

## API

- `GET /api/commercial/inbox`: filtros opcionales `status` (`open`, `overdue`, `completed`, `all`), `assigned_to`, `channel`, `product_id` y `segment_id`. Las tareas abiertas se ordenan por puntaje de prioridad y fecha de vencimiento.
- `POST /api/commercial/activities/{activity}/outcome`: registra `contacted`, `no_answer`, `purchase`, `follow_up` o `not_interested`, nota, canal y asesor. `follow_up` requiere `follow_up_at` y crea una nueva tarea vinculada a la misma cuenta/producto/segmento.

Todos los endpoints requieren `b2c` y permisos de cuentas. La asignación comprueba que el asesor pertenezca al tenant. Esta primera entrega cubre la bandeja y el registro de llamadas/seguimientos; los proveedores de email, SMS y WhatsApp se incorporan en el bloque de comunicaciones.
