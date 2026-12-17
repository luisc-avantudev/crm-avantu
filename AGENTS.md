# Instrucciones del proyecto

Estas reglas aplican a todo el repositorio. Antes de hacer cambios, revisa el README y las instrucciones del directorio donde vas a trabajar. El README contiene la arquitectura y el alcance detallados; `frontend/AGENTS.md` añade reglas específicas del frontend.

Mapa rápido: README §4 tiene la estructura real del repositorio y la tabla de documentación por función (`docs/`); §5 el entorno Docker, variables y tareas programadas; §12 el estado actual; §15 lo pendiente. Lee el documento de `docs/` del módulo que vas a tocar antes de cambiarlo.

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

## Trabajo en equipo (varias personas y agentes en el mismo repositorio)

Varias personas trabajan en paralelo, cada una con su agente de código (Claude Code, Cursor, Codex…). Estas reglas evitan que un cambio pise el de otra persona.

### Ramas y pull requests

- Crea tu rama desde `develop` actualizado: `git fetch origin && git switch -c feature/<tema> origin/develop`.
- Nunca hagas push directo a `develop` ni a `main`. Todo entra por pull request hacia `develop`.
- Trae `develop` a tu rama con frecuencia (`git fetch origin && git merge origin/develop`) y resuelve los conflictos en tu rama, no en `develop`.
- Un pull request por tema, pequeño y enfocado. No reformatees archivos que no tocas.

### Base de datos y migraciones

- Corre las migraciones como dueño del esquema: `docker compose exec app php artisan migrate --database=pgsql_migrations`. La conexión por defecto (`crm_app`) no puede crear tablas.
- Nunca edites una migración que ya está en `develop`: crea una nueva.
- Para que dos personas no generen migraciones con el mismo nombre u orden el mismo día, usa `php artisan make:migration` (marca de tiempo real) o un sufijo propio por persona en lugar de los consecutivos `0001xx`.
- Toda tabla de negocio nueva lleva `tenant_id`, índices compuestos y su política RLS (ver README §6).

### Después de un pull o de cambiar ramas

- Si llegaron páginas nuevas del front: `docker compose restart frontend`.
- Si cambió código PHP: `docker compose restart worker scheduler`. Si se recreó `app`, reinicia también `nginx`.
- Si llegaron migraciones, córrelas como se indica arriba.

### Verificaciones antes de abrir el pull request

```bash
docker compose run --rm app php artisan test
docker compose run --rm app composer lint      # Pint
docker compose run --rm app composer analyse   # PHPStan
docker compose run --rm frontend sh -c "npm run lint && npm run typecheck && npm test"
```

Indica en el pull request qué corriste y su resultado.

### Archivos compartidos (cámbialos con cuidado)

Estos archivos los tocan casi todos los módulos. Agrega tus líneas en un bloque propio y comentado, sin reordenar ni reformatear lo existente:

- `backend/routes/api.php` y `backend/routes/console.php` (rutas y tareas programadas).
- `backend/config/plans.php` (módulos por plan).
- `frontend/src/lib/navigation.ts` y `frontend/src/components/TenantShell.tsx` (menú).
- `backend/packs/*.json`: crea tu propio paquete; no edites los paquetes de otras industrias.
- `docs/openapi.json`: agrega solo tus rutas y esquemas; no lo regeneres completo.

### Módulos nuevos

- Un módulo nuevo (por ejemplo, compras y reciclaje) es un módulo activable, no lógica para un cliente: su clave en `config/plans.php`, consultada con Pennant; su dominio en `backend/app/Domain/<Dominio>`; sus rutas bajo su propio prefijo; su paquete en `backend/packs/` si trae objetos o configuración por industria; y su documento en `docs/`.
- Lo específico de un cliente va en `docs/clientes/` y en su configuración, nunca en el código.

### Entorno local

- Cada persona usa su propio Docker, base de datos y archivos `.env`; no compartas bases ni credenciales.
- Si un puerto ya está ocupado en tu máquina, cámbialo en un `.env` en la raíz (ver `.env.example`), nunca en `docker-compose.yml`.
- No subas `.env`, `docker-compose.override.yml`, `dump.rdb` ni credenciales.
