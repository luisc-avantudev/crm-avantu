# Instrucciones del proyecto

Estas reglas aplican a todo el repositorio. Antes de hacer cambios, revisa el README y las instrucciones del directorio donde vas a trabajar. El README contiene la arquitectura y el alcance detallados; `frontend/AGENTS.md` añade reglas específicas del frontend.

## Principios

- Mantén un solo producto multi-tenant: las diferencias entre clientes se resuelven con configuración, módulos o paquetes, nunca con lógica especial para un cliente.
- Protege el aislamiento de tenants en todas las consultas, operaciones, trabajos en cola y cambios de esquema.
- Las decisiones de arquitectura y modelo de datos deben seguir el README. Si una tarea parece contradecirlo, identifica la discrepancia antes de implementar.
- No dupliques lógica entre módulos; favorece componentes compartidos y límites claros entre dominios.

## Convenciones

- Código, nombres de tablas y campos, API e identificadores técnicos en inglés. Textos de interfaz en español y mediante el sistema de traducciones existente.
- En Laravel, organiza la lógica de negocio por dominio en `backend/app/Domain`; mantén controladores delgados, usa acciones reutilizables, Form Requests para validar y API Resources para respuestas.
- Las tablas de negocio deben incluir `tenant_id`, índices apropiados y políticas RLS. Los datos de clientes deben relacionarse con `account_id`, según el modelo descrito en el README.
- Consulta los feature flags del tenant antes de exponer módulos en menús, endpoints o trabajos.
- En frontend, reutiliza los componentes y patrones existentes. Sigue también `frontend/AGENTS.md` y `frontend/README.md` para formularios, selectores, estilos y reglas específicas de Next.js.
- Usa Conventional Commits (`feat:`, `fix:`, `chore:`, etc.) cuando prepares commits.

## Trabajo en el repositorio

- Antes de editar, revisa el estado de Git y los cambios existentes. No descartes, reviertas ni sobrescribas cambios ajenos a tu tarea.
- Mantén los cambios enfocados y coherentes con los patrones existentes; actualiza documentación cuando una decisión de comportamiento o arquitectura cambie.
- Añade o ajusta pruebas para el comportamiento que cambies, en especial pruebas de aislamiento entre tenants para endpoints. Ejecuta las verificaciones apropiadas cuando la tarea lo solicite y comunica qué se ejecutó y qué resultado tuvo.
- No marques tareas, fases o capacidades como completas sin evidencia en el código y la documentación.
