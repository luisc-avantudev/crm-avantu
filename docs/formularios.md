# Formularios con enlace personal ("enlaces mágicos")

Sirven para pedir a los clientes datos que el CRM no tiene y que ningún sistema
entrega, por ejemplo **las mascotas** (eSuite no las expone por API). El usuario
diseña el formulario en **Trabajo → Formularios**; cada cliente recibe **su propio
enlace** en una campaña, un recorrido o a mano, y lo que responde se guarda
directo en su cuenta.

## Cómo se identifica al cliente

No hay que "hacer matching". Cada enlace lleva un token aleatorio de 32
caracteres (`data_form_links.token`) atado a una cuenta (`account_id`). Si una
campaña va a 100 clientes, se crean 100 enlaces distintos; el cliente número 95
abre el suyo y el CRM ya sabe qué cuenta es.

- Un cliente tiene **un enlace abierto por formulario**: la campaña, el recorrido
  y el enlace manual le dan el mismo mientras le quede más de un día de vigencia.
  Si venció, se bloqueó o se desactivó, el siguiente envío crea uno nuevo.
- Dirección: `{FRONTEND_TENANT_URL}/f/{token}` (por ejemplo
  `https://holanda-pets.rayo.com/f/abc…`). `FRONTEND_TENANT_URL` lleva `{tenant}`
  en lugar del slug. Si la empresa tiene dominio propio verificado, el enlace sale
  con él (`https://crm.laholandapets.com/f/abc…`); ver `docs/dominio-propio.md`.

## Verificación

Antes de ver o cambiar algo, el cliente escribe un dato corto que solo él conoce:

| `verification` | Qué pide | Si la cuenta no lo tiene |
|---|---|---|
| `document_last4` (por defecto) | últimos 4 dígitos del documento | pide los del teléfono |
| `phone_last4` | últimos 4 dígitos del teléfono | pide los del documento |
| `none` | nada, basta el enlace | — |

Con ninguno de los dos datos, basta el enlace (es personal y no se puede adivinar,
como un enlace de restablecer contraseña).

- Antes de verificar, la página solo muestra el nombre de la empresa, el título y el
  texto de bienvenida: ningún dato de la cuenta.
- 5 intentos fallidos bloquean el enlace (`locked_at`). Además hay un límite de 30
  peticiones por minuto por IP (`throttle:data-forms`).
- Verificar abre una sesión de 30 minutos: el front la manda en `X-Form-Session`;
  en la base solo queda su hash.

## Qué puede pedir un formulario

- **Datos de la cuenta**: correo, teléfono, zona y los campos personalizados
  activos. El cliente ve el valor actual; un campo vacío no borra nada.
- **Registros de un objeto personalizado** (por ejemplo Mascotas): los campos
  elegidos más los obligatorios del objeto (siempre se piden, así un registro nuevo
  nunca queda incompleto). Los calculados (edad, etapa de vida) se calculan al
  guardar. Con `allow_multiple` puede registrar hasta 20. Tras verificar, el
  cliente ve sus registros y puede corregirlos o agregar más; nunca ve ni toca los
  de otra cuenta.

Al responder queda una actividad `form` en la línea de tiempo de la cuenta y el
enlace guarda `submitted_at` (primera respuesta) y `submissions`.

## Envío

- **Campañas (Bridge)**: en el paso 1 se elige el formulario. Cada destinatario
  lleva su enlace en la columna `enlace` del archivo de destinatarios
  (`value:enlace` en Bridge), así que el mensaje usa `{{enlace}}` (en WhatsApp, una
  plantilla aprobada con esa variable). Si el texto usa `{{enlace}}` sin formulario,
  la campaña no se guarda. Los enlaces se crean al guardar el borrador
  (`source = campaign`, `campaign_id`).
- **Recorridos**: cada formulario activo agrega la variable
  `{{ form.<clave>.link }}` al catálogo de plantillas (también se puede asociar a
  una variable de una plantilla de WhatsApp de Bridge). El enlace se crea al enviar
  el mensaje (`source = journey`, `message_id`).
- **Manual**: en Formularios → Enlaces se genera el enlace de una cuenta para
  copiarlo y enviarlo por otro medio.

## API

Usuario del tenant (`accounts.view` para leer, `accounts.manage` para cambiar):
`GET/POST /api/data-forms`, `GET /api/data-forms/options`,
`GET/PUT/DELETE /api/data-forms/{id}`, `GET /api/data-forms/{id}/links`
(`status=submitted|opened|pending|expired|locked`, `account_id`, `search`),
`POST /api/data-forms/{id}/links` (`account_id`) y
`POST /api/data-forms/{id}/links/{link}/revoke`.

Público (sin sesión): `GET /api/forms/data/{tenant}/{token}`,
`POST …/verify` (`code`) y `POST …/submit` (`account`, `records[]`, cabecera
`X-Form-Session`).

## Siguiente paso previsto: recorrido "sin mascotas"

Pendiente de definir cada cuántos días repetir y el tope. El diseño ya lo permite:
una población "cuentas sin registros del objeto Mascotas" + plantilla con
`{{ form.<clave>.link }}`; como el enlace se reutiliza, el cliente recibe siempre
el mismo mientras esté vigente, y el recorrido puede dejar de enviarle cuando la
cuenta ya tenga mascotas o su enlace tenga `submitted_at`.
