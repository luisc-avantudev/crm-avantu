# Conversaciones de WhatsApp (Chatwoot o Bridge)

Cada empresa puede atender sus conversaciones de WhatsApp con un proveedor distinto. Lo elige **solo el superadministrador**, en Empresas → Configurar → WhatsApp:

| Opción | Estado |
|---|---|
| Ninguno | La empresa no ve el menú Conversaciones |
| Chatwoot | Construido: el CRM se conecta a la cuenta de Chatwoot de la empresa |
| Bridge | Construido: usa la clave de Bridge de la empresa y guarda las conversaciones en el CRM. Ver [Conversaciones en Bridge](bridge.md#conversaciones-de-whatsapp) |
| WhatsApp propio | "Próximamente": conexión directa con Meta y bandeja propia. Se ve en el selector, pero no se puede elegir |

Las campañas y los recordatorios salen siempre por [Bridge](bridge.md), también si la empresa conversa con Chatwoot. El resto de este documento es sobre Chatwoot.

## Conectar una empresa

1. En Chatwoot, crea un usuario para el CRM y agrégalo como agente **solo** de la bandeja de WhatsApp. Las respuestas enviadas desde el CRM salen con su nombre.
2. Entra con ese usuario y copia su token en Configuración del perfil → Token de acceso.
3. En el CRM: Empresas → Configurar → WhatsApp → Chatwoot. Escribe la URL (`https://chatwoot.tudominio.com`, sin `/app`), el número de cuenta (el que sigue a `/accounts/` en la dirección) y el token.
4. "Probar y ver bandejas", elige la bandeja y guarda.

La coexistencia (el mismo número en el teléfono y en la plataforma) se configura en Meta y Chatwoot, no aquí. El CRM muestra lo que Chatwoot tenga.

## Qué hace

- **Conversaciones** (menú Trabajo): lista por estado y con pestañas Todas, Asignadas y Sin asignar, búsqueda en los mensajes, hilo con adjuntos y notas internas, y respuesta con texto. Leer necesita `accounts.view`; responder, `accounts.manage`.
- Relaciona cada conversación con su cuenta por el teléfono de la cuenta o de uno de sus contactos.
- Si pasaron las 24 horas de WhatsApp (`can_reply` de Chatwoot es falso), no deja responder: solo se puede con una plantilla aprobada, desde Chatwoot.
- Iniciar una conversación, asignar agentes y ver su desempeño se hace en Chatwoot (Informes): el CRM no guarda los mensajes, y allá todas las respuestas del CRM salen a nombre del usuario del token.
- Cada respuesta queda en Auditoría con el usuario del CRM que la escribió (sin el texto).

Abrir una conversación en el CRM no la marca como leída en Chatwoot.

## Cómo funciona

- La conexión se guarda en `tenants.settings.whatsapp` (columna cifrada). El token no vuelve al navegador; solo se ven sus últimos 4 caracteres.
- El CRM **no guarda mensajes**: los lee en vivo (`app/Domain/Communications/WhatsApp/ChatwootClient.php`). La pantalla pregunta por novedades cada 30 segundos (lista) y cada 10 (hilo abierto).
- El servidor reduce cada respuesta a los campos que usa: a un usuario administrador, Chatwoot le devuelve también las credenciales de sus canales.
- Una conversación solo se abre si pertenece a la bandeja elegida, aunque el token alcance otras.
- La URL debe ser HTTPS y pública (`SafeUrl`), y no se siguen redirecciones. Los envíos nunca se reintentan, para no duplicar mensajes.
- El token va en la cabecera `api-access-token`. Chatwoot la documenta con guiones bajos, pero Nginx descarta esas cabeceras si no tiene `underscores_in_headers on`; con guiones llega igual.

## API

- Superadministrador: `GET|PUT|DELETE /api/admin/tenants/{tenant}/whatsapp` y `POST …/whatsapp/inboxes` (prueba el acceso sin guardar).
- Empresa: `GET /api/conversations`, `GET|POST /api/conversations/{id}/messages`.
- `GET /api/tenant` trae `features.conversations`, que muestra u oculta el menú.

## Pendiente

- Enviar plantillas, archivos y notas de voz desde el CRM.
- El chat dentro de la ficha de la cuenta.
- Avisos en tiempo real con los webhooks de Chatwoot, en vez de preguntar cada pocos segundos.
- El proveedor propio con Meta (Embedded Signup, webhooks, bandeja y coexistencia).
