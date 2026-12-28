# Comunicaciones por tenant

La función B2C gestiona plantillas, journeys, mensajes, credenciales cifradas y webhooks. Un journey usa `next_estimated_at` o `reminder_at` y aplica un desplazamiento en días. El comando `communications:dispatch-due` corre diariamente a las 06:30; también puede ejecutarse manualmente desde la pantalla.

## Pantalla

`/comunicaciones` tiene tres secciones, cada una con sus pestañas (`?tab=`):

- **Recorridos automáticos:** Recorridos, Plantillas e Historial de mensajes.
- **Campañas:** Campañas, Población y Plantillas de WhatsApp (por Bridge, ver [integrations/bridge.md](integrations/bridge.md)).
- **Configuración:** conexión con Bridge (y remitentes de correo) y Ajustes de envío.

Los recordatorios de WhatsApp de los recorridos salen por Bridge con una plantilla aprobada. Los correos salen por Bridge (SMTP o Mailrelay) cuando la empresa tiene remitente por defecto (ver [Correos de los recorridos](integrations/bridge.md#correos-de-los-recorridos)); si no, siguen el contrato del relay de abajo, igual que los SMS.

## Seguridad de envío

- El modo de prueba está activo por defecto. En este modo se crean registros `simulated` y las vistas previas usan únicamente datos ficticios.
- Los envíos reales requieren que un administrador del tenant desactive el modo de prueba, habilite envíos y configure el endpoint y token de su relay.
- Antes de materializar y justo antes de entregar se comprueban el consentimiento `granted`, `is_allowed`, fecha, fuente y base legal, la compra posterior del mismo producto y el límite semanal por contacto/canal. Al registrar una concesión se exige fuente y base legal; el retiro por canal se respeta inmediatamente. El consentimiento se guarda en una fila por contacto y canal, pero se puede registrar en varios canales a la vez: `PUT /api/accounts/{account}/contacts/{contact}/preferences` acepta `channels` (lista) en lugar de `channel`, aplica el mismo estado, fuente y base legal a todos en una sola transacción (si uno falla no se guarda ninguno) y responde la lista actualizada. El modal "Preferencias y consentimiento" de la cuenta usa esta forma.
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

Una respuesta 2xx confirma recepción; opcionalmente incluye `message_id`. La ruta de retorno es `POST /api/webhooks/communications/{tenantSlug}`. Debe firmarse el cuerpo HTTP sin modificar con `X-Webhook-Signature: sha256=<HMAC-SHA256>` usando el secreto generado por el CRM. JSON: `message_id`, `provider_message_id`, `status` (`delivered`, `replied`, `failed` u `opted_out`) y, para respuestas, `reply`. Sin secreto configurado o con firma inválida el webhook responde 401. Un estado nunca retrocede (un `delivered` tardío no pisa un `replied`). `opted_out` retira el consentimiento del contacto en ese canal, y los mensajes pendientes se suprimen en la siguiente verificación.

## Ajustes

- `GET /api/communications/settings`: estado (`enabled`, `test_mode`, `weekly_frequency_cap`, `gateway_configured`, `gateway_endpoint`, `from`, `webhook_configured`, `journey_email_provider`: `smtp`, `mailrelay` o `null` si los correos salen por el gateway). Nunca devuelve el token ni el secreto.
- `PUT /api/communications/settings`: un token vacío conserva el guardado. No se pueden activar envíos reales sin endpoint y token.
- `POST /api/communications/settings/rotate-webhook-secret`: genera el secreto y lo muestra una sola vez.

Un journey puede limitarse a un segmento (`segment_id`). Solo considera fechas ancla de los últimos 30 días, y un mensaje simulado que quedó desactualizado por una compra nueva se suprime.

## Variables

El catálogo por tenant está en `GET /api/communications/variables` y la pantalla lo ofrece como selector. Se escriben como `{{ clave }}`:

- Cuenta: `account.name`, `account.email`, `account.phone`, `account.zone` y `account.fields.<campo>` para cada campo personalizado activo.
- Contacto: `contact.first_name`, `contact.last_name`, `contact.email`, `contact.phone`.
- Producto: `product.name`, `product.brand`, `product.presentation`, `product.category`.
- Compra: `purchase.last_date`, `purchase.next_date` (alias heredado `next_purchase_date`), `purchase.habitual_brand`, `purchase.habitual_presentation`. Las fechas salen en el idioma y zona horaria del tenant.
- Objetos vinculados: `object.<tipo>.<campo>`. Se usa el registro vinculado al ítem de la orden y, si no hay, el más reciente de la cuenta.

- Mascota (solo con el módulo `mascotas`): `pet.name`, la mascota del ítem de la orden o, si no hay, la más reciente de la cuenta; `pets.names`, los nombres de todas las mascotas de la cuenta en orden de registro ("Luna", "Luna y Max", "Luna, Max y Toby").

### Un solo catálogo para recorridos y campañas

Las campañas mandan los datos a Bridge como columnas del CSV con nombres cortos. Cada nombre corto es un alias de una variable del catálogo (`TemplateVariables::SHORT_NAMES`), así que los dos nombres sirven en recorridos y en campañas:

| Nombre corto | Variable del catálogo |
| --- | --- |
| `nombre` | `contact.first_name` |
| `apellido` | `contact.last_name` |
| `cuenta` | `account.name` |
| `mascota` | `pet.name` |
| `mascotas` | `pets.names` |
| `producto_habitual` | `product.name` |
| `proxima_recompra` | `purchase.next_date` |
| `ultima_compra` | `purchase.last_date` |

- En recorridos, `{{nombre}}` se llena igual que `{{ contact.first_name }}`. El catálogo (`GET /api/communications/variables`) trae el nombre corto de cada variable en `alias`.
- En campañas, el CRM guarda el mensaje con los nombres cortos (las columnas que recibe Bridge), y `form.<formulario>.link` del formulario de la campaña pasa a `{{enlace}}`. Una variable que ninguna columna llena se rechaza al guardar.
- Al vincular una plantilla de WhatsApp a Bridge, una variable de Meta con nombre corto (`{{nombre}}`) se llena sola con su variable del catálogo si no se elige otra.
- Una campaña de correo o SMS puede **usar una plantilla** de Plantillas → Mensajes de recorridos del mismo canal: el editor copia asunto y texto con las variables como columnas, y la campaña guarda de cuál partió en `campaigns.message_template_id` (se vacía si se borra la plantilla). El texto copiado es de la campaña: cambiar la plantilla después no lo cambia.
- **Variables de WhatsApp, una vez por plantilla de Meta** (`whatsapp_template_variables`, por id de plantilla de Bridge): qué variable del CRM llena cada variable de Meta. Se guarda al vincular una plantilla en un recorrido o al elegir el dato en una campaña, y se lee/guarda con `GET|PUT /api/communications/bridge/templates/{id}/variables`. Un recorrido que vincula la misma plantilla parte de lo guardado; una campaña llena una variable de Meta con otro nombre (`{{cliente}}`) desde la columna de la variable guardada (`cuenta`).
- Diferencia conocida: en campañas `nombre` usa el nombre de la cuenta cuando el contacto no tiene nombre; en recorridos queda vacío.

Las claves que no existen para el tenant se rechazan al guardar la plantilla. Un dato faltante se renderiza vacío.

El gateway es un contrato HTTP neutral. Cada tenant debe disponer y configurar un relay compatible con su proveedor; las credenciales reales y el piloto de entrega siguen pendientes.

Pruebas: `backend/tests/Feature/Crm/CommunicationsTest.php`.
