# Paquetes por industria y primeros pasos (fase 9)

## Paquetes

Un paquete es la **configuración inicial** de una industria. Son datos, no código: un archivo JSON por paquete en `backend/packs/`. Código en `backend/app/Domain/IndustryPacks`.

| Paquete | Requiere | Plan recomendado | Trae |
|---|---|---|---|
| `retail-mascotas` | B2C | Growth | Objeto Mascota (especie, raza, tamaño, nacimiento, edad calculada, etapa de vida), campos de especie principal, 6 segmentos, 3 plantillas y journeys de reposición por WhatsApp, venta cruzada alimento → snacks e higiene, ajustes de bandeja comercial y analítica |
| `retail-general` | B2C | Growth | 7 segmentos por frecuencia, valor, sensibilidad a promociones, riesgo e inactividad; journeys de recompra por WhatsApp y email |
| `distribucion-b2b` | B2B | Enterprise | Pipelines «Distribución» (por defecto) y «Clientes nuevos», listas de precio mayorista, minorista e institucional, campos de canal, ruta y día de visita, objeto Sucursales, oportunidades por recompra vencida |
| `servicios-b2b` | B2B | Enterprise | Pipeline «Venta consultiva», campos de sector y tamaño, objeto Proyectos con duración calculada, cotizaciones con términos y validez de 30 días |

### Cómo se aplica

- **Al crear la empresa** (panel del superadmin, campo «Paquete de industria»), o
- **después**: el superadmin con «Aplicar» en la lista de empresas, o el propio administrador de la empresa en **Primeros pasos** si todavía no tiene paquete.

Reglas:

- El plan debe incluir los módulos que el paquete requiere; si no, se rechaza y se indica el plan recomendado. Al elegir un paquete en «Nueva empresa», el plan cambia solo al recomendado si el actual no sirve.
- **Solo agrega**: lo que la empresa ya tiene con la misma clave (o el pipeline con el mismo nombre, o la sección de ajustes ya configurada) no se toca. Aplicar un paquete dos veces no cambia nada. Excepción en los objetos: si el paquete trae campos nuevos se agregan, y si ahora calcula un campo que antes se llenaba a mano (por ejemplo la etapa de vida de la mascota) ese campo pasa a calculado y se recalculan los registros. Los demás campos propios de la empresa se conservan.
- **Campos calculados con fecha**: la edad (`days_since`) y la etapa por edad (`age_stage`: rangos en meses por valor de otro campo, con `*` como respaldo) se recalculan cada noche a la 01:50 con `custom-objects:recalculate`.
- **Módulos que prende** (`enables_modules`): Retail mascotas prende el módulo `mascotas` (filtros de especie y etapa de vida, filtros rápidos de mascotas y variable `{{mascota}}` en Comunicaciones). Queda como ajuste propio de la empresa, que el superadmin cambia en Empresas → Configurar → Módulos; si el superadmin ya lo había apagado a propósito, el paquete no lo prende.
- Los **journeys quedan en pausa** hasta que la empresa configure su canal y los active.
- Todo queda en la auditoría de la empresa (`industry_pack_applied`, con lo que se creó).

### Formato

Validado al cargar (`IndustryPacks::rules()`): un paquete que no cumple el formato no se aplica nunca, y las pruebas aplican los cuatro paquetes contra las pantallas reales.

```jsonc
{
  "key": "retail-mascotas",              // a-z, 0-9 y guiones
  "name": "Retail mascotas",
  "description": "…",
  "version": 1,
  "requires_modules": ["b2c"],           // b2c, b2b, analytics
  "optional_modules": ["b2b"],
  "enables_modules": ["mascotas"],        // módulos que el paquete prende en la empresa, fuera del plan
  "recommended_plan": "growth",
  "highlights": ["…"],                    // lo que se muestra al elegirlo
  "account_fields": [{ "key", "label", "type": "text|number|date|boolean|email|select", "options": [] }],
  "custom_objects": [{ "key", "label", "plural_label", "is_catalog", "fields": [/* como en Objetos y catálogos, con campos calculados */] }],
  "price_lists": [{ "key", "name" }],     // en la moneda de la empresa
  "pipelines": [{ "name", "is_default", "stages": [{ "name", "kind": "open|won|lost", "probability" }] }],
  "segments": [{ "key", "name", "description", "rules": { "operator": "and|or", "conditions": [{ "field", "operator", "value" }] } }],
  "templates": [{ "key", "name", "channel": "email|sms|whatsapp", "subject", "body" }],   // variables {{ … }} del catálogo
  "journeys": [{ "key", "name", "template": "<clave de plantilla>", "anchor", "offset_days", "segment": "<clave de segmento>", "holdout_percent", "conversion_window_days" }],
  "cross_sell_rules": [{ "name", "if_category", "suggest_category", "conditions": { "within_days", "min_days_since" }, "priority" }],
  "settings": { "sales": {}, "repurchase": {}, "analytics": {}, "scoring_rules": {}, "commercial_inbox": {} }
}
```

Para un paquete nuevo basta con agregar su archivo: aparece en el panel y en Primeros pasos sin cambiar código.

## Primeros pasos (onboarding guiado)

Pantalla `/primeros-pasos` (permiso `settings.manage`), con una tarjeta de progreso en Inicio mientras no esté completa. Pasos:

1. Confirmar los datos de la empresa (nombre y formato regional).
2. Elegir la configuración de la industria (si el superadmin no aplicó un paquete).
3. Invitar al equipo (más de un usuario).
4. Cargar clientes (hay cuentas).
5. Cargar el catálogo (hay productos o un conector) — con B2C o B2B.
6. Conectar el canal de mensajes y 7. activar journeys — con B2C.
8. Crear la primera oportunidad — con B2B.
9. Activar la verificación en dos pasos.
10. Completar los datos de facturación.

Casi todos los pasos se detectan con los datos reales: hacerlos desde su propia pantalla cuenta sin volver a la guía. Cualquiera se puede omitir y retomar. Cuando todos están hechos u omitidos (o el administrador cierra la guía) se guarda `onboarding_completed_at`; el panel del superadmin muestra los minutos que tardó cada empresa en quedar operativa, que es el **criterio de salida** de la fase 9 (menos de una hora, sin intervención técnica).

API: `GET /api/onboarding`, `POST /api/onboarding/steps/{paso}/skip` (`skipped: false` para retomar), `POST /api/onboarding/steps/company/confirm`, `POST /api/onboarding/industry-pack`, `POST /api/onboarding/finish`.
