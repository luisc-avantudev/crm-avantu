# Diseño: conector ERP configurable sin código

**Estado: solo diseño. No está construido.** Se construye cuando llegue un segundo cliente con un ERP real distinto de eSuite (decisión del 2026-12-09). Hasta entonces, el conector de eSuite ([esuite.md](esuite.md)) sigue como está.

## Problema

El conector de eSuite está escrito para un ERP. Si llega otra empresa con otro ERP, hoy alguien tendría que programar un adaptador. La meta es que se pueda configurar desde Integraciones, sin tocar código.

## Idea

Un solo tipo de conector, `rest`, descrito por una configuración guardada en la integración (JSON, validada). eSuite pasa a ser el primer **preset**: el mismo conector con su configuración ya llenada. Los presets son archivos JSON versionados en el repositorio; al elegir uno, la pantalla llena la configuración y el usuario la puede ajustar.

## Qué se configura

1. **Autenticación** (una o varias a la vez, en el orden en que se aplican):
   - API key en un header o parámetro;
   - token fijo (`Authorization: Bearer`);
   - login: ruta, formato del cuerpo (formulario o JSON), campo de usuario y contraseña, ruta del token en la respuesta y duración (campo `expires_in` o valor fijo); ante `401` se pide uno nuevo y se reintenta una vez;
   - usuario y contraseña básicos.
   Los secretos viven cifrados en `credentials` y nunca se devuelven.
2. **Paginación**: por página (`page`/`per_page`), por desplazamiento (`offset`/`limit`) o por cursor; nombre de cada parámetro, ruta de los datos y del indicador "hay más", tamaño máximo.
3. **Recursos** (`products`, `customers`, `orders`): ruta, filtros fijos, parámetro de cambios desde una fecha (sincronización incremental) y, para ventas, el modo de lectura: listado, o recorrido por id con detalle (el caso de eSuite hoy).
4. **Mapeo de campos**: tabla "campo del CRM ← ruta en el ERP" con rutas por puntos (`recibo.tercero.nombre`, `lineas[].codigo`) y transformaciones mínimas: texto, número, fecha con formato, minúsculas, valor por defecto, extraer con expresión regular (por ejemplo, la presentación desde el nombre).
5. **Stock y precio en vivo**: ruta y campos de cantidad y precio (con lista o bodega opcionales).
6. **Probar**: trae un registro real de cada recurso y muestra cómo quedaría mapeado, sin guardar nada. Es la defensa contra errores de mapeo.

El motor reutiliza lo que ya existe: `SyncProducts`, `IngestOrders`, las reglas de cuentas por documento, los cursores y `IntegrationRun`. Cambia solo de dónde salen las rutas y los campos.

## Qué no cubre

- ERPs con SOAP, OAuth interactivo o que exijan unir varios endpoints para armar una venta: siguen necesitando un adaptador escrito (el contrato `HttpConnector` y los `Provider` siguen disponibles).
- ERPs que pueden empujar datos: ya tienen vía sin código con la API pública (`/api/v1/*`, [public-api.md](public-api.md)) y la carga por archivo ([order-ingestion.md](order-ingestion.md)).
- Escritura al ERP (pedidos, crédito): se mantiene fuera; el contrato actual `supports_orders`/`supports_credit` del conector HTTP no cambia.

## Seguridad y multi-tenant

- La configuración es por tenant (`integrations`, con RLS). Un tenant nunca ve ni usa la de otro.
- Solo `GET` salvo el login; las URL pasan por `SafeUrl` (https, sin redes internas).
- Las rutas de mapeo son datos, nunca código evaluado: sin expresiones arbitrarias, solo la lista cerrada de transformaciones.
- Respuestas de ejemplo de la prueba se muestran en pantalla pero no se guardan; no se copian datos personales a logs ni al repositorio.

## Plan de construcción (cuando haya un segundo ERP)

1. Motor y esquema de la configuración (validado con JSON Schema), eSuite como preset, editor de JSON con **Probar**. Compatibilidad: las integraciones `esuite` existentes se migran a `rest` + preset sin perder cursores. Estimado: 2 a 3 días con pruebas.
2. Pantalla visual de mapeo (tabla de campos, selector de preset, vista previa).
3. Presets adicionales a medida que lleguen ERPs reales.

## Preguntas abiertas

- ¿El segundo ERP expone listado de ventas o también hay que recorrer por id?
- ¿Qué formas de autenticación usa realmente? Define cuáles se implementan primero.
- ¿Los campos de línea de venta vienen en la factura o en un detalle aparte?
