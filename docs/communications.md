# Comunicaciones por tenant

La función B2C gestiona plantillas, journeys, mensajes, credenciales cifradas y webhooks. Un journey usa `next_estimated_at` o `reminder_at` y aplica un desplazamiento en días. El comando `communications:dispatch-due` corre diariamente a las 06:30; también puede ejecutarse manualmente desde la pantalla.

## Seguridad de envío

- El modo de prueba está activo por defecto. En este modo se crean registros `simulated` y las vistas previas usan únicamente datos ficticios.
- Los envíos reales requieren que un administrador del tenant desactive el modo de prueba, habilite envíos y configure el endpoint y token de su relay.
- Antes de materializar y justo antes de entregar se comprueban el consentimiento `granted`, `is_allowed`, fecha, fuente y base legal, la compra posterior del mismo producto y el límite semanal por contacto/canal. Al registrar una concesión se exige fuente y base legal; el retiro por canal se respeta inmediatamente.
- La cabecera `Idempotency-Key` y el campo `idempotency_key` deben ser respetados por el relay para que un timeout seguido de reintento no duplique el envío.
- Los secretos de gateway y firma quedan en `tenants.settings` (`encrypted:array`) y nunca se devuelven por GET. El secreto de webhook se revela una sola vez al rotarlo.

## Contrato del relay

El CRM envía un `POST` JSON al endpoint configurado, con `Authorization: Bearer <token>` y este cuerpo:

```json
{
  "channel": "email | sms | whatsapp",
  "to": "destinatario",
  "from": "remitente configurado",
  "subject": "asunto o cadena vacía",
  "body": "mensaje renderizado",
  "idempotency_key": "journey:...",
  "metadata": {"message_id": 123, "tenant_id": 7}
}
```

Una respuesta 2xx confirma recepción; opcionalmente incluye `message_id`. La ruta de retorno es `POST /api/webhooks/communications/{tenantSlug}`. Debe firmarse el cuerpo HTTP sin modificar con `X-Webhook-Signature: sha256=<HMAC-SHA256>` usando el secreto generado por el CRM. JSON: `message_id`, `provider_message_id`, `status` (`delivered`, `replied` o `failed`) y, para respuestas, `reply`.

## Variables

`account.name`, `account.email`, `account.phone`, `contact.first_name`, `contact.last_name`, `contact.email`, `contact.phone`, `product.name`, `product.presentation` y `next_purchase_date`. Las claves no permitidas se rechazan al guardar la plantilla.

El gateway es un contrato HTTP neutral. Cada tenant debe disponer y configurar un relay compatible con su proveedor; las credenciales reales y el piloto de entrega siguen pendientes.
