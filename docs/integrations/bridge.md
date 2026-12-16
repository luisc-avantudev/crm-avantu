# Bridge (campañas por WhatsApp, correo y SMS)

Bridge (Avantu Integration Hub, `https://bridge.avantu.tech`, API v1) envía las campañas del CRM. Bridge es la fuente de verdad de campañas, plantillas de WhatsApp y remitentes SMTP; el CRM arma la población con sus datos y guarda una copia local que se sincroniza.

El plan completo, por fases, está en el documento "Plan: campañas en el CRM con Bridge". Este archivo describe lo construido.

## Fase 1: conexión y remitentes de correo (construida)

### Clave por empresa

- La clave API de Bridge (`ah_live_…`, enviada como `Authorization: Bearer`) **identifica al cliente**: Bridge solo devuelve y crea campañas, plantillas y perfiles SMTP de ese cliente. No hay otra cabecera ni parámetro de cliente.
- **Solo el superadministrador** configura la clave, en el panel de plataforma: Empresas → botón Bridge de cada empresa. Dentro de la empresa la conexión solo se consulta (conectada o no, últimos 4 caracteres, líneas de WhatsApp); ni el propietario puede cambiarla.
- Cada empresa del CRM guarda su propia clave en `tenants.settings.bridge` (la columna `settings` está cifrada). No usa la tabla `integrations` porque esa tabla admite un solo conector por empresa y lo ocupa el ERP (eSuite).
- Antes de guardarla, el CRM la prueba con `GET /api/v1/numbers`. Si Bridge la rechaza, no se guarda.
- La clave nunca vuelve al navegador: la API solo muestra sus últimos 4 caracteres (`key_hint`).
- La URL base sale de `BRIDGE_BASE_URL` (por defecto `https://bridge.avantu.tech`) y el tiempo de espera de `BRIDGE_TIMEOUT` (20 s). Ninguna empresa puede cambiar la URL.

### Remitentes SMTP

- Se administran en Bridge; el CRM no guarda ninguno. La contraseña va directo a Bridge y nunca queda en el CRM.
- Bridge no tiene `DELETE` de perfiles: se desactivan con `active: false`. Al editar, una contraseña vacía conserva la guardada.
- Verificar (`POST /smtp-profiles/{id}/verify`) prueba TLS y usuario sin enviar correo. El resultado llega después en `verification_status`: `unverified`, `queued`, `checking`, `verified` o `failed` (con `verification_error`).
- Solo se aceptan los puertos 465 y 587.

### Endpoints del CRM

Clave (solo superadministrador, sin contexto de empresa):

| Método | Ruta | Qué hace |
| --- | --- | --- |
| `GET` | `/api/admin/tenants/{tenant}/bridge` | Estado de la conexión de la empresa |
| `PUT` | `/api/admin/tenants/{tenant}/bridge` | Prueba y guarda la clave (`api_key`); devuelve las líneas de WhatsApp |
| `DELETE` | `/api/admin/tenants/{tenant}/bridge` | Borra la clave |

Dentro de la empresa, bajo el módulo B2C. Leer requiere `accounts.view`; cambiar remitentes, `accounts.manage`.

| Método | Ruta | Qué hace |
| --- | --- | --- |
| `GET` | `/api/communications/bridge` | Estado de la conexión (`configured`, `key_hint`, `connected_at`, `base_url`) |
| `GET` | `/api/communications/bridge/numbers` | Líneas de WhatsApp de la clave |
| `GET` | `/api/communications/bridge/smtp-profiles` | Lista de remitentes |
| `POST` | `/api/communications/bridge/smtp-profiles` | Crea un remitente |
| `PATCH` | `/api/communications/bridge/smtp-profiles/{id}` | Edita, activa o desactiva |
| `POST` | `/api/communications/bridge/smtp-profiles/{id}/verify` | Pide la verificación |

### Errores y reintentos

- `BridgeClient` reintenta las lecturas ante errores de conexión y 5xx (esperas de 1, 3 y 8 s) y cualquier petición ante 429, respetando `Retry-After`. Las escrituras no se reintentan, para no crear un remitente dos veces.
- Bridge responde los errores como `{"error": {"code", "message", "requestId"}}` (por ejemplo `API_CREDENTIAL_INVALID`, `NOT_FOUND`); el CRM muestra ese `message` junto al suyo.
- Las respuestas de Bridge se traducen a mensajes en español: 401 (clave rechazada) y 403 (la clave no tiene el permiso, por ejemplo `smtp-profiles:write`) llegan como 422; 422 trae los errores de campo de Bridge en `errors`; sin respuesta o 5xx llegan como 502.

### Pantalla

- Superadministrador: Empresas → botón Bridge (enchufe) de cada empresa: conectar, cambiar o quitar la clave.
- Empresa: Comunicaciones → pestaña **Bridge y remitentes** (`?tab=bridge`): ver si está conectada, ver las líneas de WhatsApp autorizadas y administrar los remitentes de correo, con la leyenda de los estados de verificación.

Pruebas: `backend/tests/Feature/Crm/BridgeTest.php` (respuestas de Bridge simuladas con `Http::fake`).

## Fase 2: plantillas de WhatsApp (construida)

- Bridge es la fuente de verdad: el CRM no guarda plantillas de WhatsApp. Se listan por línea (`phone_number_id`), con filtros de nombre y estado. Por defecto se lee la caché de Bridge (`refresh=false`); el botón **Actualizar desde Meta** pide `refresh=true`.
- El CRM trabaja con un formulario plano (encabezado, cuerpo, pie, botones) y arma los componentes de Meta (`HEADER`, `BODY`, `FOOTER`, `BUTTONS`) en `WhatsAppTemplate::components()`. Las variables son con nombre (`{{nombre}}`, `parameter_format: NAMED`) y cada una necesita un ejemplo, que Meta pide para revisar.
- Validaciones previas (`BridgeTemplateRequest`): nombre en minúsculas con guion bajo, categoría MARKETING o UTILITY, encabezado de texto de máximo 60 caracteres y una variable, cuerpo de máximo 1024, pie de 60, hasta 10 botones de 25 caracteres, enlaces `https://`, teléfonos con indicativo y sin variables numeradas (`{{1}}`).
- Crear, editar y eliminar son trabajos en Bridge: el CRM responde 202 con el trabajo y la pantalla lo sigue con `GET /api/communications/bridge/jobs/{id}` durante unos 30 segundos. Al editar se conservan nombre e idioma. Al eliminar se envía `confirm=true` y se advierte que la cuenta de WhatsApp puede ser compartida.
- Encabezado con imagen, video o PDF: el archivo de muestra se sube con `POST /api/communications/bridge/templates/sample` (multipart, máximo 16 MB) y el `handle` que devuelve va en el componente.
- Pantalla: Comunicaciones → pestaña **Plantillas WhatsApp** (`?tab=whatsapp`), con vista previa tipo WhatsApp y leyenda de estados (aprobada, en revisión, rechazada con motivo, pausada, desactivada).

| Método | Ruta | Qué hace |
| --- | --- | --- |
| `GET` | `/api/communications/bridge/templates?phone_number_id=` | Lista (filtros `name`, `status`, `page`, `refresh`) |
| `GET` | `/api/communications/bridge/templates/{id}?phone_number_id=` | Una plantilla |
| `POST` | `/api/communications/bridge/templates` | Crea y envía a revisión |
| `PATCH` | `/api/communications/bridge/templates/{id}` | Edita (categoría y contenido) |
| `DELETE` | `/api/communications/bridge/templates/{id}?phone_number_id=` | Elimina en Meta |
| `POST` | `/api/communications/bridge/templates/sample` | Sube el archivo de muestra |
| `GET` | `/api/communications/bridge/jobs/{id}` | Estado de un trabajo |

La forma exacta de la lista y de los trabajos de Bridge no está documentada en su OpenAPI: el CRM la normaliza (`items`, `data` o lista) y debe confirmarse con una clave activa.

Pruebas: `backend/tests/Feature/Crm/BridgeTemplatesTest.php`.

## Sandbox y producción

- Hay dos servidores: producción `https://bridge.avantu.tech` y sandbox `https://sandbox.bridge.avantu.tech`. Las claves son de uno u otro: una clave del sandbox responde `401 API_CREDENTIAL_INVALID` en producción.
- Las claves de prueba se generan en el panel del sandbox (`https://sandbox.bridge.avantu.tech/#apiCredentials`).
- Para desarrollo local usa `BRIDGE_BASE_URL=https://sandbox.bridge.avantu.tech` en `backend/.env`. Por defecto el CRM apunta a producción.
- Probado contra el sandbox el 16 de diciembre de 2026, solo con lecturas: `/numbers`, `/smtp-profiles`, `/campaigns`, `/campaign-events`, `/meta-management-jobs` y `/templates` responden como se espera a través del CRM. Formas reales: las listas vienen en `items` con `page`, `pages`, `per_page` y `total`; las líneas traen su nombre en `label`; las plantillas traen `rejected_reason: "NONE"` cuando no hay rechazo y `sync` con el trabajo de sincronización. Los errores vienen como `{"error": {"code", "message", "requestId"}}`.
- Producción respondía 404 en `/smtp-profiles` y `/campaigns` ese mismo día: esas rutas aún no estaban publicadas allí.

## Pendiente

- Fase 3: población con filtros rápidos y CSV interno.
- Fase 4: campañas (listar, crear, editar, enviar). Los correos van en texto plano mientras se define si Bridge acepta HTML.
- Fase 5: resultados con copia local sincronizada (al consultar y cada pocos minutos; si Bridge no responde se muestra la copia con la hora de la última sincronización).
