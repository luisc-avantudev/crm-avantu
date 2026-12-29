# Bridge (campañas por WhatsApp, correo y SMS)

Bridge (Avantu Integration Hub, `https://bridge.avantu.tech`, API v1) envía las campañas del CRM. Bridge es la fuente de verdad de campañas, plantillas de WhatsApp y remitentes SMTP; el CRM arma la población con sus datos y guarda una copia local que se sincroniza.

El plan completo, por fases, está en el documento "Plan: campañas en el CRM con Bridge". Este archivo describe lo construido.

## Fase 1: conexión y remitentes de correo (construida)

### Clave por empresa

- La clave API de Bridge (`ah_live_…`, enviada como `Authorization: Bearer`) **identifica al cliente**: Bridge solo devuelve y crea campañas, plantillas y perfiles SMTP de ese cliente. No hay otra cabecera ni parámetro de cliente.
- **Solo el superadministrador** configura la clave, en el panel de plataforma: Empresas → Configurar → Bridge. Dentro de la empresa la conexión solo se consulta (conectada o no, últimos 4 caracteres, líneas de WhatsApp); ni el propietario puede cambiarla.
- Cada empresa del CRM guarda su propia clave en `tenants.settings.bridge` (la columna `settings` está cifrada). No usa la tabla `integrations` porque esa tabla admite un solo conector por empresa y lo ocupa el ERP (eSuite).
- Antes de guardarla, el CRM la prueba con `GET /api/v1/numbers`. Si Bridge la rechaza, no se guarda.
- La clave nunca vuelve al navegador: la API solo muestra sus últimos 4 caracteres (`key_hint`).
- La URL base sale de `BRIDGE_BASE_URL` (por defecto `https://bridge.avantu.tech`) y el tiempo de espera de `BRIDGE_TIMEOUT` (20 s). Ninguna empresa puede cambiar la URL.

### Remitentes SMTP

- Se administran en Bridge; el CRM no guarda ninguno. La contraseña va directo a Bridge y nunca queda en el CRM.
- Bridge no tiene `DELETE` de perfiles: se desactivan con `active: false`. Al editar, una contraseña vacía conserva la guardada.
- Verificar (`POST /smtp-profiles/{id}/verify`) prueba TLS y usuario sin enviar correo. El resultado llega después en `verification_status`: `unverified`, `queued`, `checking`, `verified` o `failed` (con `verification_error`).
- Solo se aceptan los puertos 465 y 587.

### Canal de correo: SMTP o Mailrelay

Cada empresa elige su canal de correo preferido y un remitente por defecto en Comunicaciones → Configuración → Bridge y remitentes. Se guarda en `tenants.settings.email` (`provider`: `smtp` o `mailrelay`, y `profile_id`); sin elección es SMTP. Lo lee `EmailChannel`.

- Es solo el punto de partida: una campaña nueva empieza con ese remitente y cada campaña guarda el suyo, así que cambiar la preferencia no altera las campañas existentes. Los correos de los recorridos usan siempre este remitente (ver Correos de los recorridos).
- Al guardar, el CRM comprueba en Bridge que el remitente exista en ese canal, esté activo y, en Mailrelay, tenga habilitadas las campañas. Mailrelay exige elegir una cuenta.
- Si se cambia o se quita la clave de Bridge, se olvida el remitente por defecto (pertenece a esa clave) y se conserva el canal.
- **Cuenta de Mailrelay** (`/email-profiles` de Bridge): dominio `*.ipzmarketing.com`, API key y remitente. La API key va directo a Bridge y nunca queda en el CRM ni vuelve al navegador; al editar, vacía conserva la guardada. El dominio no se puede cambiar. No hay `DELETE`: se desactiva con `active: false`.
- Verificar responde de inmediato en `verification` (`key`, `marketing`, `transactional`, `send_permission`). Bridge no documenta sus valores: los conocidos se traducen y los demás se muestran tal cual. No garantiza el permiso de envío ni el cupo del plan.
- La clave de Bridge de la empresa necesita `email-profiles:read`, `email-profiles:write` y, para ver los grupos, `campaigns:write`. Si falta alguno, la pantalla lo dice y los remitentes SMTP siguen funcionando.

### Campañas por Mailrelay

En el paso Contenido de una campaña de correo, el remitente puede ser uno SMTP o una cuenta de Mailrelay activa y con campañas habilitadas. Con Mailrelay se elige además el grupo de contactos.

- **Qué se envía a Bridge:** `email_provider_profile_id` y `email_audience_id` en lugar de `smtp_profile_id`, nunca los dos. El CRM los guarda en la campaña junto con el nombre del grupo (`email_audience_name`).
- **Quién la recibe:** el CRM sube la población como siempre y Bridge la cruza con el grupo. Solo entran quienes ya estén activos en él. La vista previa trae cuántos entran y cuántos quedan por fuera (`email_audience`), o por qué no se pudo revisar (`email_audience_error`); se ve en el detalle y al confirmar. Si no entra nadie o no se pudo revisar, no se envía.
- **El CRM no agrega contactos al grupo:** Bridge no tiene una ruta para eso. Se cargan en Mailrelay.
- **Variables:** solo `{{nombre}}` y `{{correo}}` (este sale de la columna `email` del archivo). No admite formularios con enlace personal.
- **Imágenes:** Mailrelay las pide en una dirección HTTPS. La campaña las conserva incrustadas, para poder cambiar de remitente, y al enviarlas a Bridge `HostedImages` las guarda en el disco de la empresa (`email-images/`, con el hash del contenido como nombre) y las reemplaza por `{APP_URL}/api/email-images/{empresa}/{archivo}`. Esa ruta es pública y sin límite por IP, porque la piden los programas de correo. No se borran: los correos ya entregados las siguen pidiendo. Necesita `APP_URL` público con HTTPS; en local, una campaña de Mailrelay con imágenes se rechaza con un mensaje.
- **Cuenta en revisión:** Bridge pausa la campaña con `MAILRELAY_ACCOUNT_UNDER_REVIEW` y no reintenta. La pantalla lo explica. Lo que respondió Mailrelay (`provider_delivery.error`) queda en `campaigns.provider_error`.
- **Por confirmar con una cuenta real:** qué estado reciben los destinatarios excluidos. Mientras tanto cuentan como destinatarios en los resultados.

### Seguimiento de aperturas y clics

Bridge mide las aperturas (imagen invisible) y los clics (enlaces que pasan por Bridge) de las campañas de correo, igual por SMTP que por Mailrelay.

- **Preferencias por empresa:** Comunicaciones → Configuración → Bridge y remitentes → Seguimiento de correos. Qué se mide y durante cuántos días (7, 15, 30, 60 o 90). Viven en Bridge (`/email-tracking-settings`); el CRM no las guarda. Cada cambio envía la `revision` leída: si otra persona guardó antes, Bridge responde 409 y la pantalla muestra los valores actuales.
- La clave de Bridge necesita `email-tracking:read` y `email-tracking:write`. Si faltan, solo ese panel muestra el aviso.
- **Al enviar:** la vista previa trae `tracking_revision` y la confirmación devuelve la que la persona revisó. Si las preferencias cambiaron entre tanto, no se envía (409) y hay que confirmar de nuevo.
- **Enlaces personales:** una campaña HTML con formulario se crea con `tracking.clicks: false`, porque `{{enlace}}` es personal y Bridge pide no medir enlaces sensibles. Las aperturas siguen la preferencia de la empresa.
- **Totales:** `GET /campaigns/{id}/tracking` se guarda en `campaigns.tracking` y `tracking_policy`, y lo de cada destinatario (`include_tracking=true`) en `campaign_recipients.opens`, `clicks` y `read_at` (primera apertura). Se lee con la sincronización de siempre y, pasados 3 días, cada hora hasta que cierra la ventana de medición. Si la lectura falla, quedan los últimos totales.
- **`null` no es cero:** significa que la métrica está apagada o que Bridge no tiene cobertura. La pantalla dice "Sin dato" y el motivo. Por SMTP solo se miden los correos con diseño visual.
- **Automáticas y humanas:** los totales de Bridge incluyen señales automáticas. Se muestran aparte las posiblemente automáticas, las que Bridge no clasificó y, en clics, los probablemente humanos. Bridge no informa aperturas "probablemente humanas", así que el CRM no las calcula.
- El porcentaje se calcula sobre `tracked_sends`. Un servidor SMTP no confirma entregas: sin entregas confirmadas, la tasa de entrega dice "Sin dato".
- Los eventos `email.opened` y `email.clicked` no se piden en los avisos: la sincronización ya trae esos datos.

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
| `GET` | `/api/communications/bridge/email-channel` | Canal de correo y remitente por defecto |
| `PUT` | `/api/communications/bridge/email-channel` | Los cambia (`provider`, `profile_id`) |
| `GET` | `/api/communications/bridge/email-tracking` | Preferencias de seguimiento (`opens`, `clicks`, `window_days`, `revision`) |
| `PATCH` | `/api/communications/bridge/email-tracking` | Las cambia; exige la `revision` leída |
| `GET` | `/api/communications/bridge/email-profiles` | Cuentas de Mailrelay |
| `POST` | `/api/communications/bridge/email-profiles` | Conecta una cuenta |
| `PATCH` | `/api/communications/bridge/email-profiles/{id}` | Edita, activa o desactiva |
| `POST` | `/api/communications/bridge/email-profiles/{id}/verify` | Comprueba la API key |
| `GET` | `/api/communications/bridge/email-profiles/{id}/audiences?page=` | Grupos de contactos (`meta.next_page`) |

### Errores y reintentos

- `BridgeClient` reintenta las lecturas ante errores de conexión y 5xx (esperas de 1, 3 y 8 s) y cualquier petición ante 429, respetando `Retry-After`. Las escrituras no se reintentan, para no crear un remitente dos veces.
- Bridge responde los errores como `{"error": {"code", "message", "requestId"}}` (por ejemplo `API_CREDENTIAL_INVALID`, `NOT_FOUND`); el CRM muestra ese `message` junto al suyo.
- Las respuestas de Bridge se traducen a mensajes en español: 401 (clave rechazada) y 403 (la clave no tiene el permiso, por ejemplo `smtp-profiles:write`) llegan como 422; 422 trae los errores de campo de Bridge en `errors`; sin respuesta o 5xx llegan como 502.

### Pantalla

- Superadministrador: Empresas → Configurar → Bridge: conectar, cambiar o quitar la clave.
- La pantalla Comunicaciones tiene cuatro secciones: **Recorridos automáticos** (Recorridos, Historial de mensajes), **Campañas** (Campañas, Población), **Plantillas** (WhatsApp aprobadas (Meta), Mensajes de recorridos), una sola biblioteca para recorridos y campañas, y **Configuración** (Bridge y remitentes, Ajustes de envío). Los valores de `?tab=` no cambiaron, así que los enlaces viejos abren la pestaña en su nueva sección. El Historial de mensajes solo lista los recordatorios de los recorridos; lo enviado en una campaña se ve dentro de la campaña.
- Empresa: Comunicaciones → Configuración → pestaña **Bridge y remitentes** (`?tab=bridge`): ver si está conectada, ver las líneas de WhatsApp autorizadas y administrar los remitentes de correo, con la leyenda de los estados de verificación.

Pruebas: `backend/tests/Feature/Crm/BridgeTest.php` y `EmailChannelTest.php` (respuestas de Bridge simuladas con `Http::fake`).

## Fase 2: plantillas de WhatsApp (construida)

- Bridge es la fuente de verdad: el CRM no guarda plantillas de WhatsApp. Se listan por línea (`phone_number_id`), con filtros de nombre y estado. Por defecto se lee la caché de Bridge (`refresh=false`); el botón **Actualizar desde Meta** pide `refresh=true`.
- El CRM trabaja con un formulario plano (encabezado, cuerpo, pie, botones) y arma los componentes de Meta (`HEADER`, `BODY`, `FOOTER`, `BUTTONS`) en `WhatsAppTemplate::components()`. Las variables son con nombre (`{{nombre}}`, `parameter_format: NAMED`) y cada una necesita un ejemplo, que Meta pide para revisar.
- Validaciones previas (`BridgeTemplateRequest`): nombre en minúsculas con guion bajo, categoría MARKETING o UTILITY, encabezado de texto de máximo 60 caracteres y una variable, cuerpo de máximo 1024, pie de 60, hasta 10 botones de 25 caracteres, enlaces `https://`, teléfonos con indicativo y sin variables numeradas (`{{1}}`).
- Crear, editar y eliminar son trabajos en Bridge: el CRM responde 202 con el trabajo y la pantalla lo sigue con `GET /api/communications/bridge/jobs/{id}` durante unos 30 segundos. Al editar se conservan nombre e idioma. Al eliminar se envía `confirm=true` y se advierte que la cuenta de WhatsApp puede ser compartida.
- Encabezado con imagen, video o PDF: el archivo de muestra se sube con `POST /api/communications/bridge/templates/sample` (multipart, máximo 16 MB) y el `handle` que devuelve va en el componente.
- Pantalla: Comunicaciones → Plantillas → **WhatsApp aprobadas (Meta)** (`?tab=whatsapp`), con vista previa tipo WhatsApp y leyenda de estados (aprobada, en revisión, rechazada con motivo, pausada, desactivada).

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

## Fase 3: población, filtros rápidos y CSV (construida)

La población se arma con los datos del CRM y se convierte en el archivo de destinatarios que Bridge importa (`POST /campaigns/{id}/recipients/import`). Esta fase no envía nada: la fase 4 subirá el archivo a cada campaña.

### Filtros

- **Filtros rápidos** (`QuickFilters`): dueños de perro, dueños de gato, cachorros y gatitos, mascotas mayores, mayor probabilidad de compra, recompra próxima (7 días), recompra vencida, riesgo de abandono alto (60 o más), sin compra hace 60 o más días y una sola compra. Los del mismo grupo se suman con O (perro o gato, cachorro o senior, próxima o vencida); grupos distintos se cruzan con Y.
- **Especie**: el campo `especie_principal` de la cuenta (contiene el valor: "Perro y gato" cuenta para ambos), una mascota registrada con `especie` o un producto comprado con esa etiqueta en `products.attributes.species` (las etiquetas ESPECIE de eSuite). Sin distinguir mayúsculas.
- **Etapa de vida**: `etapa_vida` de las mascotas registradas.
- **Mayor probabilidad de compra**: el 20 % de las cuentas con compras, ordenadas por prioridad y luego por probabilidad de segunda compra; los empates se rompen por cuenta, así el tamaño es exacto.
- **Filtros personalizados**: categoría y marca compradas, pertenencia actual a un segmento, recompra en los próximos N días, rango de fecha de última compra y condiciones avanzadas con los mismos campos y operadores de los segmentos (`SegmentRules`, compartido con `EvaluateSegment`).

### Quién entra

`BuildAudience` toma cada cuenta que cumple los filtros y elige un contacto con consentimiento documentado para el canal (las mismas condiciones de `SendingRules`), primero el principal, con un dato válido: el del contacto o, si no tiene, el de la cuenta. Quedan fuera, y se cuentan por motivo: sin contactos, sin consentimiento, sin dato, dato inválido, tope semanal alcanzado (el de Ajustes de envío) y dato repetido en otra cuenta.

- Celulares en formato internacional: sin indicativo se antepone `BRIDGE_DEFAULT_COUNTRY_CODE` (57). En Colombia solo valen móviles (+57 3xx…), así que los fijos se excluyen como dato inválido. Correos en minúscula y validados.
- **Grupo de control**: de 0 a 50 %. Se decide por cuenta con un hash estable (semilla + id de cuenta), así la vista previa y el envío coinciden. El grupo de control no va en el archivo.

### CSV

UTF-8 separado por comas. Primera columna `phone_number` (WhatsApp y SMS) o `email`, luego una columna por valor personal: `nombre`, `apellido`, `cuenta`, `mascota`, `mascotas`, `producto_habitual`, `proxima_recompra` y `ultima_compra` (fechas en el formato largo del idioma de la empresa). En Bridge se asignan como `value:<columna>`. Las celdas que empiezan por `=`, `+`, `-` o `@` llevan un apóstrofo para que una hoja de cálculo no las ejecute.

El tope de destinatarios por campaña lo informa Bridge en `max_recipients` de `GET /campaigns` (permiso `campaigns:read`). El CRM lo recuerda 10 minutos (`RecipientLimit`) y la pantalla avisa cuando la población lo supera. Si Bridge no lo informa o no responde, se usa su valor por defecto, 1.000.

### Endpoints del CRM

| Método | Ruta | Permiso | Uso |
| --- | --- | --- | --- |
| GET | `/api/communications/audience/options` | ver cuentas | Filtros rápidos, especies, etapas, categorías, marcas, segmentos, motivos y columnas |
| POST | `/api/communications/audience/preview` | ver cuentas | Conteos, motivos de exclusión y una página de 25 destinatarios con sus valores |
| POST | `/api/communications/audience/csv` | gestionar cuentas | Descarga el CSV (datos personales) |

### Pantalla

Comunicaciones › Población (`?tab=poblacion`): filtros a la izquierda, conteos, motivos, muestra paginada y botón Descargar CSV a la derecha, con leyenda. El mismo componente (`AudienceBuilder`) se usará dentro del asistente de campañas.

Pendiente de esta fase: guardar una población como segmento (los segmentos solo guardan condiciones avanzadas; los filtros rápidos y de compras necesitarían ampliar el motor de segmentos).

## Fase 4: campañas (construida)

Comunicaciones › Campañas (`?tab=campanas`): lista con filtros de canal, estado y nombre; asistente de tres pasos (canal y nombre › contenido › población) y detalle con costos, destinatarios, grupo de control y acciones.

### Modelo

- `campaigns`: copia local de la campaña de Bridge (`bridge_campaign_id`, estado, revisión, contenido, filtros de población, contadores, costos, CSV enviado, quién la creó y envió, `last_synced_at`).
- `campaign_recipients`: la foto de la población al guardar: destinatarios en el orden del archivo (`row_number`) y cuentas del grupo de control (`is_holdout`, estado `holdout`), con los valores enviados. Servirá para la atribución de la fase 5.
- Ambas con `tenant_id` y RLS.

### Secuencia con Bridge (`SaveCampaign`, `BridgeCampaigns`)

1. Se arma la población con los filtros (la semilla del grupo de control es la campaña, así la foto es estable). Si queda vacía o pasa del tope de destinatarios que informa Bridge, no se crea nada.
2. Nuevo: `POST /campaigns` (borrador). Edición: `PUT /campaigns/{id}/recipients` con lista vacía y `PATCH /campaigns/{id}` con el borrador completo, como pide Bridge para cambiar contenido o línea.
3. El CSV se guarda en el disco privado (`campaigns/{empresa}/campana-{id}.csv`) y se sube con `recipients/import`: `inspect` para conocer las columnas de la campaña, `validate` y `replace` con la revisión. La columna de contacto y cada `value:<variable>` se asignan a la columna del CRM del mismo nombre; si el mensaje usa una variable que el CRM no envía, se explica cuál.
4. `GET /preview`: destinatarios, segmentos (SMS), costo estimado y si se puede enviar; se guarda la revisión.
5. Enviar: `POST /send` con `confirm`, la revisión y, en SMS, el presupuesto en COP. Antes se pide la vista previa otra vez.

### Reglas

- Variables de los mensajes: `nombre`, `apellido`, `cuenta`, `mascota`, `mascotas`, `producto_habitual`, `proxima_recompra`, `ultima_compra`. En WhatsApp son las variables con nombre de la plantilla aprobada; en correo y SMS se escriben como `{{nombre}}` (por confirmar con Bridge, el CRM toma las columnas que devuelve `inspect`).
- Correo con diseño visual (`text_format: html`, ver abajo) o en texto plano (`plain`). SMS hasta 160 caracteres; la pantalla avisa si hay tildes u otros símbolos que el operador cobra como Unicode.
- Enviar exige escribir el nombre de la campaña, el permiso de gestión y que la empresa no esté en modo de prueba con los envíos encendidos. En modo de prueba nunca se llama a `send`.
- Activar los envíos (Ajustes de envío) ya no exige el gateway de mensajes si la empresa está conectada con Bridge.
- Solo se editan campañas en borrador o lista. Cancelar aplica a campañas listas, programadas (solo desde Bridge), enviándose o pausadas; reanudar, a SMS pausados (con nuevo presupuesto opcional).
- Al abrir una campaña que Bridge todavía mueve, el CRM la consulta y actualiza la copia local; si Bridge no responde, muestra la copia con la hora de la última sincronización.

### Endpoints del CRM

| Método | Ruta | Permiso |
| --- | --- | --- |
| GET | `/api/communications/campaigns` (filtros `channel`, `status`, `from`, `to`, `search`) | ver cuentas |
| POST | `/api/communications/campaigns` | gestionar cuentas |
| GET | `/api/communications/campaigns/{id}` (`meta.stale` si Bridge no respondió) | ver cuentas |
| PUT | `/api/communications/campaigns/{id}` | gestionar cuentas |
| GET | `/api/communications/campaigns/{id}/preview` | ver cuentas |
| GET | `/api/communications/campaigns/{id}/recipients` (`holdout=1` para el grupo de control) | ver cuentas |
| GET | `/api/communications/campaigns/{id}/csv` | gestionar cuentas |
| POST | `/api/communications/campaigns/{id}/send` (`confirm`, `name`, `budget` en SMS, `tracking_revision` en correo) | gestionar cuentas |
| POST | `/api/communications/campaigns/{id}/cancel` | gestionar cuentas |
| POST | `/api/communications/campaigns/{id}/resume` | gestionar cuentas |
| POST | `/api/communications/campaigns/{id}/retry` (`confirm`, `revision` y `count` de `email_retry`) | gestionar cuentas |
| GET | `/api/email-images/{empresa}/{archivo}` (imágenes de los correos por Mailrelay) | público |

## Fase 5: resultados y trazabilidad (construida)

Bridge es la fuente de los estados y resultados; el CRM guarda una copia local que se actualiza por tres vías y que se muestra (con la hora de la última sincronización) cuando Bridge no responde.

### Cómo se actualiza la copia local

1. **Al abrir la campaña** (`GET /campaigns/{id}`): si sigue en curso o se envió hace menos de 3 días, se relee la campaña y, como mucho cada 2 minutos, el resultado de cada destinatario (`GET /campaigns/{id}/recipients`, 200 por página, hasta 2.000).
2. **Cada 5 minutos** (`tenants:run campaigns:sync`, `SyncCampaigns`): lo mismo para todas las campañas en curso o enviadas en los últimos 3 días. Es la fuente de verdad: lo que diga la lista de Bridge reemplaza lo local.
3. **Avisos de Bridge (webhook)**: `POST /api/webhooks/bridge/{slug}` recibe `campaign.status`, `campaign.recipient.status` y los eventos de correo (`email.*`, de campañas y de recorridos). Se verifica `X-Avantu-Signature` = `sha256=` + HMAC-SHA256 de `"{X-Avantu-Timestamp}.{cuerpo crudo}"` con el secreto de la suscripción, y que la marca de tiempo esté a menos de 5 minutos. Un evento solo hace avanzar el estado (un "entregado" tardío no deshace un "leído"); la sincronización periódica corrige cualquier evento perdido o desordenado. El cuerpo puede ser un evento, una lista o `{items: [...]}`.

La suscripción se crea desde la pestaña Bridge y remitentes (botón "Activar avisos", `POST /api/communications/bridge/webhook`): el CRM llama `POST /campaign-event-subscriptions` con la URL pública (`APP_URL`) y guarda el secreto, que Bridge muestra una sola vez, en `tenants.settings.bridge.webhook_secret` (nunca se devuelve por la API). Si Bridge ya tenía esa URL (409), se borra la anterior y se crea de nuevo. Solo funciona con `APP_URL` público en HTTPS; en local se rechaza con un mensaje y los resultados siguen llegando por la sincronización. Cambiar la clave de Bridge borra la suscripción guardada.

Los eventos de correo necesitan los permisos `email-tracking:read` y `transactional-emails:read`. Si Bridge los rechaza, el CRM registra solo los de campaña y la pantalla lo dice (`webhook_emails: false`). Las empresas que activaron los avisos antes de este cambio ven el botón "Incluir los de correo", que registra la suscripción de nuevo.

- `email.opened`, `email.clicked`, `email.delivered` y `email.bounced` de una campaña no cambian cifras por sí solos: hacen que la siguiente sincronización vuelva a leer los totales de Bridge.
- En un correo de recorrido, `email.transactional.status` y `email.delivered` actualizan el historial. Un rebote lo marca fallido solo si `data.severity` es `permanent` o `hard`; con otro valor o sin él no cambia nada, y el estado llega por la consulta periódica. Bridge no documenta esos valores: hay que confirmarlos.

### Bajas de correo

`EmailOptOuts` mantiene las bajas iguales en los dos sistemas:

- **De Bridge al CRM:** una baja retira el consentimiento de correo de todos los contactos con esa dirección y deja una nota en la actividad de la cuenta. Llega con el resultado de cada destinatario (`tracking.unsubscribed`) o al instante con el aviso `email.unsubscribed`. Un reporte de spam (`email.spam_reported`) se trata igual y solo llega por aviso. Cada baja se aplica una sola vez (`campaign_recipients.unsubscribed_at`), así que un consentimiento posterior no se vuelve a retirar.
- **Del CRM a Bridge:** `communications:bridge-sync` registra cada 5 minutos los retiros que Bridge no tiene con `POST /email-marketing-exclusions` (permiso `email-exclusions:write`), incluidos los anteriores a este cambio. `contact_communication_preferences.bridge_opt_out` guarda la huella de la dirección y la clave con que se registró; si cambia alguna, se registra de nuevo. Los pendientes se ven en Bridge y remitentes (`pending_opt_outs`).
- **Antes de enviar:** una campaña de cualquier canal no sale si alguien de la lista retiró su consentimiento después de crearla (409); al guardarla de nuevo sale de la lista.
- **Límites:** `GET /email-marketing-exclusions` no trae la dirección, así que las bajas hechas fuera de las campañas del CRM no se pueden importar. Las bajas de correos de recorridos solo llegan con los avisos activos. Bridge no tiene forma de deshacer una baja.

### Reintentar rechazos de correo

Cuando `GET /campaigns/{id}` trae `retry`, el detalle muestra "Reintentar rechazados". `POST /campaigns/{id}/retry` repite solo los rechazos confirmados, nunca los aceptados ni los inciertos. Si el número cambió desde que se abrió la campaña, Bridge responde 409 y se confirma de nuevo. Antes se registran las bajas pendientes; si Bridge no las recibe, el reintento no sale.

### Destinatarios

Cada destinatario local se empareja con el de Bridge por `bridge_recipient_id` y, la primera vez, por la dirección (dígitos del celular o correo en minúsculas). Se guardan `status`, `provider_status`, `error`, `charged_cost` y `status_at`. Bridge no documenta sus estados: los conocidos se traducen (`RecipientStatus::LABELS`) y los demás se muestran tal cual. Si `status` es un estado de entrega y `provider_status` trae uno posterior de lectura (`read`, `opened`, `clicked`, `replied`), se guarda el de `provider_status`, por si Bridge deja su propio estado en "entregado" y pone el "leído" de Meta solo en el del proveedor.

En la ficha del cliente (pestaña Actividad) cada campaña deja una actividad de tipo `campaign` (`source_key` `campaign:{id}:{destinatario}`) que se actualiza con el último estado; el grupo de control no deja actividad. La actividad trae `campaign_id` y muestra el enlace «Ver campaña», que abre `/comunicaciones?tab=campanas&campana={id}` con el detalle de esa campaña.

El detalle de una campaña es una pantalla propia, no un modal: `?tab=campanas&campana={id}` reemplaza la lista (como `?cuenta={id}` en Cuentas) y «Volver a campañas» o el botón atrás del navegador regresan a ella. Tiene dos vistas: Seguimiento (contenido, resultados, destinatarios y acciones) y, cuando ya se envió, Métricas y alcance (`&vista=metricas`). La edición sigue en el modal del asistente.

Cada destinatario guarda además `delivered_at` y `read_at`: la primera vez que Bridge informa un estado de entrega y uno de lectura o apertura. Son la base de la línea de tiempo de las métricas; las filas anteriores a este cambio toman `status_at` como mejor dato.

### Resultados (`GET /api/communications/campaigns/{id}/results?days=14`)

- Entrega: destinatarios por estado, entregados (`delivered`, `read`, `opened`, `clicked`, `replied`), fallidos (`failed`, `undelivered`, `bounced`, `rejected`) y costo cobrado.
- Lectura: `read` cuenta `read`, `opened`, `clicked` y `replied`, y `read_rate` = leídos / entregados. En WhatsApp es un mínimo (Meta solo avisa si la persona tiene activadas las confirmaciones de lectura); en correo son las personas con apertura que midió Bridge sobre los correos medidos (`tracking`, ver Seguimiento de aperturas y clics); en SMS no existe.
- Conversión: cuentas que hicieron un pedido completado entre el envío y `days` días después (1 a 90), para quienes recibieron la campaña y para el grupo de control. Diferencia en puntos de conversión y venta incremental estimada = (venta por cuenta de quienes la recibieron − venta por cuenta del control) × cuentas que la recibieron. Mientras la ventana sigue abierta, `complete` es `false`.
- Métricas (`metrics`, `null` hasta el envío): embudo (`funnel`: destinatarios, enviados, entregados, leídos, clic o respuesta, fallidos), alcance (`reach`: cuentas del público, cuentas a las que llegó y cuentas que lo leyeron), `timeline` con entregas y lecturas por hora durante las primeras 72 horas o por día después (zona horaria del tenant, máximo 90 puntos) y `failures` con los cinco motivos de falla más comunes. La pantalla Métricas y alcance las dibuja: tarjetas, embudo, estado final de cada mensaje, curva acumulada de entregados y leídos (con tabla) y motivos de falla. En correo se suma el bloque Aperturas y clics. En SMS no hay lectura.
- En pantalla, las cifras de compras solo se muestran si la campaña tiene grupo de control: sin él no hay contra qué comparar y se muestra un aviso. Con grupo de control se destacan el efecto (puntos de diferencia) y la venta adicional estimada; el detalle por grupo queda plegado, y se avisa si alguno de los grupos tiene menos de 30 cuentas.

### Endpoints del CRM

| Método | Ruta | Permiso |
| --- | --- | --- |
| GET | `/api/communications/campaigns/{id}/results` (`days`, por defecto 14) | ver cuentas |
| POST | `/api/communications/bridge/webhook` (registra los avisos) | gestionar cuentas |
| DELETE | `/api/communications/bridge/webhook` | gestionar cuentas |
| POST | `/api/webhooks/bridge/{slug}` (público, firmado) | — |

## Correo con diseño visual (HTML)

Bridge acepta desde el 16 de diciembre de 2026 correos con `text_format: "html"` y el campo `html`. En el paso Contenido de una campaña de correo se elige **Diseño visual** (por defecto) o **Texto plano**.

- **Editor** (`frontend/src/components/communications/EmailEditor.tsx`, TipTap): títulos, negrita, cursiva, subrayado, color de texto y de fondo, alineación, listas, línea separadora, enlaces HTTPS, tablas e imágenes subidas desde el equipo. Las variables (`{{nombre}}`, etc.) se insertan con botones; Bridge solo las reemplaza en el asunto y en el texto visible, no dentro de enlaces.
- **Imágenes**: van incrustadas en el HTML como data URI (Bridge no descarga imágenes de internet; por Mailrelay se publican, ver Campañas por Mailrelay). El navegador reduce las que pasan de 300 KB (JPEG, máximo 1.200 px de ancho) para que quepan varias.
- **Límites de Bridge** (validados en el navegador y en `EmailHtml` del backend): 60.000 bytes de marcado sin contar imágenes, máximo 5 imágenes PNG, JPEG o WebP, 400 KB cada una y 960 KB en total. Un 413 de Bridge se muestra como "contenido demasiado grande".
- **Texto plano alternativo**: opcional. Si se deja vacío, Bridge lo genera desde el HTML.
- **Revisión**: el botón "Ver cómo queda en Bridge" llama `POST /api/communications/campaigns/email-content`, que reenvía a `POST /campaigns/email-content/preview` de Bridge (no crea nada) y muestra el HTML limpio en un marco aislado (`sandbox`), con las imágenes `cid:` resueltas y el número de imágenes descartadas.
- **Detalle de la campaña**: muestra el correo de ejemplo que arma Bridge con el primer destinatario (`sample.html` y `email_images` de la vista previa) o, si no hay vista previa, el diseño guardado.
- **Almacenamiento**: `campaigns.html` (longText) guarda el diseño con sus imágenes; solo se devuelve al consultar una campaña, no en el listado. Por SMTP, el CRM siempre envía a Bridge el HTML con data URI (los `cid:` de la limpieza solo valen para el mismo borrador).

## Fase 6: recordatorios de WhatsApp por Bridge (construida)

Los recordatorios de los recorridos con canal WhatsApp salen por Bridge cuando la empresa lo tiene conectado, uno por uno con `POST /api/v1/messages` (`dispatch_to_integrations: false`). Meta solo deja iniciar una conversación con una plantilla aprobada, así que el texto libre ya no sirve para WhatsApp:

- Cada plantilla de WhatsApp del CRM (Comunicaciones → Plantillas → Mensajes de recorridos) se vincula a una plantilla aprobada de Bridge: línea, nombre e idioma, y qué variable del CRM llena cada variable de Bridge (`communication_templates.bridge`). El texto del CRM se arma con el de Bridge, cambiando cada `{{variable}}` por la variable del CRM que la llena, para que la vista previa y el Historial de mensajes muestren lo que recibe el cliente.
- El envío arma los `components` de Meta con parámetros con nombre para el encabezado de texto y el cuerpo. Plantillas con imagen, video o documento en el encabezado no se pueden elegir todavía; los botones con enlace variable salen con el enlace base.
- Si al cliente le falta un dato de una variable, el mensaje queda **fallido** con el motivo (Meta no acepta parámetros vacíos). Si Bridge está conectado y la plantilla no está vinculada, también queda fallido con un mensaje claro, y no se usa el gateway genérico.
- Un error de Bridge deja el mensaje fallido sin reintento automático (Bridge pudo haberlo tomado y un segundo envío llegaría dos veces); se reintenta desde el Historial.
- Estado de entrega: `communications:bridge-sync` cada 5 minutos consulta `GET /messages/{id}` de los mensajes enviados en los últimos 3 días (`delivered` y `read` → entregado, y `read` guarda además `metadata.read_at`, que el historial muestra como "Leído"; los entregados sin `read_at` se siguen consultando hasta que llegue la lectura o pasen los 3 días; `failed`, `undelivered`, `rejected`, `error`, `expired` → fallido). Los nombres de estado de Bridge no están documentados: se leen de forma tolerante.
- Los correos salen por el canal de la empresa (sección siguiente). Los SMS siguen por el gateway genérico de Ajustes de envío.
- El modo de prueba, el consentimiento, el tope semanal y la supresión por compra aplican igual que antes.

## Correos de los recorridos

Si la empresa tiene clave de Bridge y remitente por defecto, los correos de los recorridos salen uno por uno con `POST /transactional-emails` por SMTP (`smtp_profile_id`) o Mailrelay (`profile_id`). Lo decide `EmailChannel::forJourneys` y lo envía `BridgeEmails`. Sin clave o sin remitente por defecto, siguen por el gateway genérico.

- **Sin duplicados:** cada solicitud lleva una `Idempotency-Key` propia y se guarda en `metadata.email_request` antes de salir. Si Bridge no responde (o responde 5xx), la cola repite exactamente la misma solicitud y Bridge devuelve el correo ya registrado. El cuerpo se guarda como texto porque Postgres reordena las llaves de un objeto JSON y Bridge rechaza la misma clave con otro cuerpo. Si Bridge rechaza la solicitud, el siguiente intento empieza con una clave nueva y datos frescos.
- **Estado:** `communications:bridge-sync` consulta `GET /transactional-emails/{id}` durante 3 días y guarda el estado de Bridge en `metadata.delivery`. `delivered` → entregado, `failed` → fallido con el motivo; `queued`, `sending` y `accepted` siguen como enviado. En SMTP `accepted` es el estado final: el servidor no confirma la entrega.
- **Resultado incierto (`uncertain`):** el historial lo muestra como "Sin confirmar" y no se puede reintentar, porque el cliente pudo haberlo recibido.
- **Plantilla:** el correo va en texto plano. Sin asunto o sin texto queda fallido con el motivo.
- **Mailrelay:** la cuenta necesita habilitado el correo individual (`transactional_enabled`); la pantalla avisa si no lo está.
- **Permisos de la clave:** `transactional-emails:send` y `transactional-emails:read`.
- Las aperturas y los clics de estos correos no se miden todavía. Falta la prueba con cuentas reales de SMTP y Mailrelay.

## Sandbox y producción

- Hay dos servidores: producción `https://bridge.avantu.tech` y sandbox `https://sandbox.bridge.avantu.tech`. Las claves son de uno u otro: una clave del sandbox responde `401 API_CREDENTIAL_INVALID` en producción.
- Las claves de prueba se generan en el panel del sandbox (`https://sandbox.bridge.avantu.tech/#apiCredentials`).
- Para desarrollo local usa `BRIDGE_BASE_URL=https://sandbox.bridge.avantu.tech` en `backend/.env`. Por defecto el CRM apunta a producción.
- Probado contra el sandbox el 16 de diciembre de 2026, solo con lecturas: `/numbers`, `/smtp-profiles`, `/campaigns`, `/campaign-events`, `/meta-management-jobs` y `/templates` responden como se espera a través del CRM. Formas reales: las listas vienen en `items` con `page`, `pages`, `per_page` y `total`; las líneas traen su nombre en `label`; las plantillas traen `rejected_reason: "NONE"` cuando no hay rechazo y `sync` con el trabajo de sincronización. Los errores vienen como `{"error": {"code", "message", "requestId"}}`.
- Producción respondía 404 en `/smtp-profiles` y `/campaigns` ese mismo día: esas rutas aún no estaban publicadas allí.

## Pendiente

- Confirmar con Bridge los nombres de los estados por destinatario y la forma de `data` en los eventos (se aplican de forma tolerante), y los estados de `GET /messages/{id}`.

## Conversaciones de WhatsApp

Bridge no trae una bandeja: entrega cada mensaje y envía las respuestas. El CRM guarda las conversaciones y las muestra en la misma pantalla **Conversaciones** que usa [Chatwoot](chatwoot.md) (`ConversationProvider` elige de dónde leer).

### Conectar una empresa

1. Empresas → Configurar → Bridge: guarda la clave (la misma de las campañas).
2. Empresas → Configurar → WhatsApp: elige **Bridge**, la línea y guarda.

La clave necesita `numbers:read`, `messages:send`, `events:read` y `events:subscribe`. Mientras la empresa converse por Bridge, la clave no se puede quitar; al cambiarla, la nueva debe tener la misma línea.

### Cómo llegan los mensajes

- **Al instante:** al conectar, el CRM crea en Bridge una suscripción (`POST /event-subscriptions`, eventos `message` y `status`) hacia `/api/webhooks/bridge/{empresa}/messages`. Solo si `APP_URL` es pública y HTTPS.
- **Consulta periódica:** `conversations:bridge-sync` lee `GET /events` cada minuto si no hay suscripción (por ejemplo, en un equipo local) y cada 5 minutos si la hay, para recuperar avisos perdidos.

Cada mensaje se guarda una sola vez (`whatsapp_messages.provider_message_id`). Solo hay mensajes desde que se conecta la línea.

### Qué hace

- Lista, búsqueda (nombre, teléfono y texto), hilo, no leídos y cuenta del CRM por teléfono. Abrir el hilo lo marca como leído.
- Responder con texto dentro de las 24 horas (`POST /messages`), con estado: enviando, enviado, entregado, leído o no entregado. Si Bridge no contesta, el mensaje queda como no entregado y nunca se reintenta solo.
- Pasadas las 24 horas, **Responder con plantilla**: lista las plantillas aprobadas de la línea con sus variables llenas con los datos del cliente (los elegidos en Comunicaciones → Plantillas; si no hay, por el nombre corto de la variable). El agente puede cambiarlas y el hilo guarda el texto final. No se ofrecen plantillas con archivo en el encabezado, enlace variable en un botón o variables numeradas (`{{1}}`). Tampoco se le puede escribir así a quien retiró su consentimiento de WhatsApp.
- Asignar un agente (cualquier usuario de la empresa), filtrar con las pestañas Todas, Asignadas (con "Solo las asignadas a mí") y Sin asignar, y resolver o reabrir. Un mensaje nuevo del cliente reabre la conversación con el mismo agente. Al retirar un usuario de la empresa, sus conversaciones quedan sin asignar.
- **Nueva conversación**: se busca un cliente o se escribe un celular, y se le escribe con una plantilla aprobada (WhatsApp no deja iniciar con texto libre). La conversación aparece en la lista cuando sale el primer mensaje y queda asignada a quien lo escribió. En los demás casos la asignación es manual.
- Todo lo anterior necesita el permiso `accounts.manage` y queda en la auditoría. Con solo `accounts.view` se leen las conversaciones.
- Enviar un archivo dentro de las 24 horas, con texto opcional (el audio va sin texto): JPG y PNG hasta 5 MB; PDF, Word, Excel, PowerPoint, TXT, MP3, M4A, AAC, AMR, OGG, MP4 y 3GP hasta 16 MB. Bridge lo carga en Meta en segundo plano (`POST /media`) y `SendWhatsAppFile` lo envía cuando termina; si pasan unos 3 minutos, queda como no entregado. El CRM guarda el nombre, no el archivo.
- Un mensaje entrante con archivo se muestra como "Imagen", "Audio", etc., sin poder abrirlo.
- Lo que envían las campañas y los recordatorios no aparece en el hilo.

### Desempeño por agente

Conversaciones → **Desempeño** (`/conversaciones/desempeno`) necesita `audit.view` (propietario y administrador). `AgentPerformance` lo calcula en el momento con los mensajes de la línea conectada; no hay tablas nuevas.

| Dato | Cómo se cuenta |
|---|---|
| Atendidas | Conversaciones donde el agente envió al menos un mensaje en el periodo. En el total, una conversación con dos agentes cuenta una vez |
| Tiempo de respuesta | Mediana entre el primer mensaje sin contestar del cliente y la primera respuesta. Es tiempo corrido: incluye noches y días de descanso |
| Más de 24 h | Respuestas que tardaron más de un día. También entra una plantilla enviada mucho después de un "gracias" sin contestar |
| Resueltas | Conversaciones que el agente marcó como resueltas en el periodo, según la auditoría (se conserva 365 días) |
| Abiertas ahora | Conversaciones abiertas asignadas al agente, sin importar el periodo |
| Esperan respuesta | De las abiertas, las que tienen un mensaje del cliente sin contestar. Resolver la conversación la saca de aquí |

Cada respuesta cuenta para quien la escribió, no para el asignado. Los mensajes no entregados, las reacciones, las campañas y los recordatorios no cuentan. "Sin agente" reúne las conversaciones sin asignar y los mensajes que el CRM no puede atribuir (enviados desde el celular).

### Por confirmar con Bridge

El equipo de Bridge pasó ejemplos de `message` y `status`, y el sandbox devolvió un `notification` real; los tres están en `BridgeEventSamplesTest.php`. El `status` solo trae el id de WhatsApp (`wamid…`). El CRM conoce ese id por el evento `notification`, que no llega a la suscripción y se lee de `GET /events`; por eso, después de una respuesta, la consulta corre cada minuto hasta tenerlo.

Falta confirmar:

- La firma: HMAC-SHA256 del cuerpo, sin marca de tiempo (la de campañas sí la lleva; se aceptan las dos).
- Si con coexistencia llegan los mensajes enviados desde el celular. Si llegan con `direction: outbound` o desde el número de la línea, se guardan como enviados por la empresa.

### Pendiente

- Abrir los archivos que manda el cliente (Bridge no documenta cómo descargarlos), grabar notas de voz e historial de coexistencia.

### API

- Superadministrador: `GET /api/admin/tenants/{tenant}/whatsapp/lines` y `PUT …/whatsapp` con `provider: bridge` y `phone_number_id`.
- Empresa: los mismos `GET /api/conversations` y `GET|POST /api/conversations/{id}/messages`. La lista acepta `assigned=any|none` y devuelve `meta.counts`. Solo con Bridge: `assigned=me` en la lista, `POST /api/conversations` (`phone`; abre la conversación sin enviar nada), `GET /api/conversations/performance?from=&to=` (días de la zona horaria de la empresa), `PATCH /api/conversations/{id}` (`status`: open o resolved, `assigned_to`), `POST …/{id}/files` (`file`, `caption`), `GET …/{id}/templates` y `POST …/{id}/template` (`template_id`, `values`).

Pruebas: `backend/tests/Feature/Crm/BridgeConversationsTest.php`, `BridgeConversationActionsTest.php` y `AgentPerformanceTest.php` (Bridge simulado con `Http::fake`).
