# Facturación de suscripciones (fase 9)

Cada empresa (tenant) tiene **una suscripción** con su plan, ciclo (mensual o anual), precio y estado. Código en `backend/app/Domain/Billing`; configuración en `backend/config/billing.php` y precios por plan en `backend/config/plans.php` (son valores de ejemplo hasta definir la tarifa comercial).

`subscriptions` y `subscription_invoices` son tablas de plataforma, como `tenants`: no tienen RLS porque las leen la facturación diaria y el superadmin, sin contexto de tenant. Los endpoints del tenant siempre filtran por el tenant actual.

## Ciclo de vida

| Estado | Qué significa |
|---|---|
| `trialing` | Prueba gratis hasta `trial_ends_at` (`BILLING_TRIAL_DAYS`, 14 por defecto). La empresa se crea con estado «Prueba». |
| `active` | Al día. |
| `past_due` | Hay una factura vencida. El CRM sigue funcionando y los administradores ven un aviso con el día de la suspensión. |
| `suspended` | Pasaron `BILLING_GRACE_DAYS` (7) desde el vencimiento: la empresa queda suspendida. Sus usuarios solo ven la pantalla de cuenta suspendida; los administradores ven las facturas y cómo pagar. |
| `canceled` | Sin facturación. |

Cada factura paga **un periodo por adelantado**. Se emite `BILLING_ISSUE_DAYS_BEFORE` (7) días antes de que empiece el periodo y vence el día en que empieza. Una empresa creada como «Activa» recibe su primera factura el mismo día, con vencimiento a 7 días.

La tarea `billing:run` (todos los días a las 05:00, y con el botón **Ejecutar facturación** del superadmin):

1. Da suscripción a las empresas que no la tienen (las que existían antes de la fase 9 empiezan al día y sin factura retroactiva).
2. Pasa al siguiente periodo cuando el actual terminó y el siguiente está pagado. Una prueba con su primer periodo pagado queda activa (y la empresa pasa de «Prueba» a «Activa»).
3. Emite la factura del siguiente periodo cuando toca.
4. Marca en mora las suscripciones con facturas vencidas y suspende las que superan los días de gracia.

Al registrar un pago o anular una factura la suscripción se revisa en el acto: si ya no hay nada vencido, la empresa se reactiva sin esperar a la tarea diaria. Si un superadmin reactiva a mano una empresa suspendida, esa decisión se respeta hasta la siguiente factura vencida.

Cambiar el plan de una empresa (panel del superadmin) actualiza el plan y el precio de su suscripción; el nuevo precio aplica desde la próxima factura. El superadmin también puede negociar un precio propio o cambiar el ciclo.

## Pasarela de pago

La pasarela está por definir. Mientras tanto se usa la pasarela `manual`: la empresa paga por transferencia siguiendo `BILLING_PAYMENT_INSTRUCTIONS` y el superadmin registra el pago desde **Empresas → Configurar → Suscripción → Registrar pago**.

Para conectar una pasarela real:

1. Crear un adaptador que implemente `App\Domain\Billing\Gateways\BillingGateway` (enlace de pago por factura e instrucciones) y registrarlo en `BillingGateways`; elegirlo con `BILLING_GATEWAY`.
2. Confirmar los pagos con el webhook firmado:

```http
POST /api/webhooks/billing
X-Billing-Signature: <hex HMAC-SHA256 del cuerpo con BILLING_WEBHOOK_SECRET>
Content-Type: application/json

{"invoice": "AVT-000001", "status": "paid", "reference": "PSE-123", "method": "PSE", "paid_at": "2027-01-24T10:00:00-05:00"}
```

`status` es `paid` o `failed`. Es idempotente: repetir la notificación no cambia nada. Sin `BILLING_WEBHOOK_SECRET` el endpoint responde 404.

## API

| Ruta | Quién | Qué |
|---|---|---|
| `GET /api/billing` | `settings.manage` (también con la empresa suspendida) | Suscripción, últimas facturas, saldo e instrucciones de pago |
| `PUT /api/billing` | `settings.manage` | Datos de facturación: razón social, correo y NIT |
| `GET /api/admin/tenants/{id}/billing` | superadmin | Suscripción y facturas de una empresa |
| `PATCH /api/admin/tenants/{id}/billing` | superadmin | Ciclo, precio, fin de la prueba, datos de facturación |
| `POST /api/admin/tenants/{id}/invoices/{invoice}/pay` | superadmin | Registrar un pago (`payment_method`, `reference`, `paid_at`) |
| `POST /api/admin/tenants/{id}/invoices/{invoice}/void` | superadmin | Anular una factura pendiente (`notes`) |
| `POST /api/admin/billing/run` | superadmin | Ejecutar la facturación ahora |
