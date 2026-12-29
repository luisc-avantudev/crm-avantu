# Rayo CRM

**Rayo CRM** es un CRM multi-tenant (B2B + B2C) desarrollado por Avantu Tech que combina **venta consultiva B2B** (leads, pipelines, oportunidades, cotizaciones) con **retail B2C de recurrencia** (historial de compras, ciclos de recompra, segmentos, journeys). Un solo código, un solo despliegue y una sola base de datos para todas las empresas cliente. Cada empresa (tenant) se diferencia por **configuración**, nunca por código.

> Lo específico de cada cliente vive en `docs/clientes/`. Primer cliente: [Holanda Pets](docs/clientes/holanda-pets.md).

---

## Índice

1. [Principios](#1-principios)
2. [Stack](#2-stack)
3. [Arquitectura](#3-arquitectura)
4. [Estructura del repositorio](#4-estructura-del-repositorio)
5. [Entorno local con Docker](#5-entorno-local-con-docker)
6. [Multi-tenancy: reglas e implementación](#6-multi-tenancy-reglas-e-implementación)
7. [Modelo de clientes: cuentas y contactos](#7-modelo-de-clientes-cuentas-y-contactos)
8. [Módulos](#8-módulos)
9. [Modelo de datos](#9-modelo-de-datos)
10. [Integraciones por tenant](#10-integraciones-por-tenant)
11. [Paquetes por industria](#11-paquetes-por-industria)
12. [Plan de implementación por fases](#12-plan-de-implementación-por-fases)
13. [Riesgos](#13-riesgos)
14. [Convenciones de desarrollo](#14-convenciones-de-desarrollo)
15. [Próximos pasos](#15-próximos-pasos)

---

## 1. Principios

- **Un código, un despliegue, una base de datos.** Nada de instalaciones por cliente.
- **Si un cliente pide algo, se generaliza o no se hace.** Prohibido `if ($tenant->slug === 'cliente-x')`.
- **Todo cliente es una cuenta.** Una empresa o una persona: órdenes, ciclos, segmentos y oportunidades cuelgan siempre de `account_id`.
- **B2B y B2C son módulos que conviven**, activables por tenant con feature flags.
- **Aislamiento en dos capas:** global scope en Laravel y Row Level Security (RLS) en PostgreSQL.
- **El CRM no reemplaza al ERP ni al POS.** Inventario, precios, crédito y reservas se consultan por conectores.
- **El cliente configura sin depender del proveedor:** campos, objetos, pipelines, segmentos, automatizaciones, plantillas e integraciones.

---

## 2. Stack

| Capa | Tecnología |
|---|---|
| Backend / API | Laravel (PHP 8.4) |
| Base de datos | PostgreSQL 17 (RLS, JSONB, funciones de ventana) |
| Colas y caché | Redis + Laravel Horizon |
| Front | Next.js (TypeScript) |
| Autenticación | Laravel Sanctum + 2FA |
| Permisos | spatie/laravel-permission (modo `teams` = tenant) |
| Auditoría | spatie/laravel-activitylog |
| Feature flags | Laravel Pennant (scope = tenant) |
| Documentación API | dedoc/scramble (OpenAPI) → `openapi-typescript` en el front |
| Importación Excel/CSV | maatwebsite/excel |
| Monitoreo de errores | Sentry (o equivalente) |
| Tests | Pest |
| Calidad | Pint, PHPStan (Larastan), ESLint |
| Contenedores | Docker + Docker Compose |
| Correo en desarrollo | Driver `log` de Laravel (los correos quedan en `storage/logs/laravel.log`) |

Las versiones son de referencia: confirmar las últimas estables al arrancar.

---

## 3. Arquitectura

```
                  ┌──────────────────────────┐
  empresa.crm.com │   Front (Next.js)        │
 ───────────────► │   tenant por subdominio  │
                  └────────────┬─────────────┘
                               │ API REST (Sanctum)
┌──────────────────────────────▼──────────────────────────────┐      ┌──────────────────────────┐
│ Laravel: UNA sola imagen Docker                              │ ◄──► │ ERP / POS / e-commerce   │
│                                                              │      │ (conector por tenant)    │
│  ┌────────────┐   ┌──────────────────┐   ┌───────────────┐   │      └──────────────────────────┘
│  │ app (API)  │   │ worker (Horizon) │   │ scheduler     │   │ ───► ┌──────────────────────────┐
│  │ Sanctum    │   │ ingesta, envíos, │   │ journeys,     │   │      │ WhatsApp, SMS, email     │
│  │ RLS        │   │ recálculos       │   │ recálculos    │   │      │ (cuenta de cada tenant)  │
│  └─────┬──────┘   └────────┬─────────┘   └──────┬────────┘   │      └──────────────────────────┘
└────────┼───────────────────┼────────────────────┼────────────┘
         ▼                   ▼                    ▼
┌──────────────────┐   ┌──────────────────────────┐
│ PostgreSQL       │   │ Redis                    │
│ RLS por tenant_id│   │ colas y caché por tenant │
└──────────────────┘   └──────────────────────────┘
```

- `app`, `worker` y `scheduler` salen de **la misma imagen**; solo cambia el comando.
- En producción, PostgreSQL (y de ser posible Redis) va **administrado**, no en contenedor.

---

## 4. Estructura del repositorio

Estructura real de `develop` (diciembre de 2026):

```
crm-avantu/
├── AGENTS.md                    # reglas para agentes de código y trabajo en equipo
├── backend/                     # Laravel
│   ├── app/
│   │   ├── Domain/              # un dominio por carpeta
│   │   │   ├── Tenancy/         # tenants, contexto, RLS (Database/TenantRls.php), planes, comandos tenants:*
│   │   │   ├── Identity/        # usuarios, roles, permisos, 2FA
│   │   │   ├── Admin/           # endpoints del panel superadmin
│   │   │   ├── Billing/         # suscripciones de los tenants y pasarelas
│   │   │   ├── Onboarding/      # primeros pasos de un tenant nuevo
│   │   │   ├── IndustryPacks/   # aplicación de paquetes por industria
│   │   │   ├── Accounts/        # cuentas, contactos, actividades, campos y objetos personalizados,
│   │   │   │                    # catálogo, listas de precio, órdenes, importación/exportación, bandeja comercial
│   │   │   ├── Insights/        # ciclos de recompra, puntajes, prioridad y segmentos
│   │   │   ├── Repurchase/      # inventario, agotados, venta cruzada y siguiente mejor acción
│   │   │   ├── Communications/  # plantillas, recorridos, campañas y conexión con Bridge
│   │   │   ├── Forms/           # formularios con enlace personal ("enlaces mágicos")
│   │   │   ├── Sales/           # B2B: leads, pipelines, oportunidades, cotizaciones
│   │   │   ├── Integrations/    # contratos, conectores (HTTP, eSuite), API pública y webhooks
│   │   │   ├── Analytics/       # tablas de analítica por tenant y reportes
│   │   │   ├── Audit/           # registro de auditoría
│   │   │   └── Demo/            # datos ficticios (demo:purchases)
│   │   ├── Http/ Models/ Providers/
│   ├── config/                  # plans.php (módulos por plan), regional.php, integrations.php, billing.php…
│   ├── database/migrations/     # cada tabla de negocio activa su RLS desde la migración
│   ├── packs/                   # paquetes por industria (JSON)
│   ├── routes/                  # api.php (rutas), console.php (tareas programadas)
│   └── tests/                   # Pest: Feature/{Admin,Crm,Identity,Infrastructure,Saas,Tenancy} y Unit
├── frontend/                    # Next.js (App Router, TypeScript, Tailwind v4)
│   └── src/
│       ├── app/(tenant)/        # pantallas de la empresa (cuentas, comunicaciones, recompra, ventas…)
│       ├── app/admin/           # panel del superadmin
│       ├── app/f/[token]/       # formulario público con enlace personal
│       ├── components/          # ui/ (Modal, Select, Pager…) y componentes por módulo
│       └── lib/                 # navigation.ts (menús), format.ts, product.ts, regional.ts…
├── docker/                      # Dockerfiles (php, node), nginx y scripts de postgres
├── docs/                        # documentación por función (ver abajo)
├── docker-compose.yml
├── .github/workflows/ci.yml
└── README.md
```

### Documentación por función

| Documento | Tema |
|---|---|
| [docs/clientes/holanda-pets.md](docs/clientes/holanda-pets.md) | Primer cliente: requerimientos y configuración |
| [docs/commercial-inbox.md](docs/commercial-inbox.md) | Bandeja comercial de asesores |
| [docs/communications.md](docs/communications.md) | Plantillas, recorridos, consentimiento y envíos |
| [docs/integrations/chatwoot.md](docs/integrations/chatwoot.md) | Conversaciones de WhatsApp con Chatwoot y selector de proveedor por empresa |
| [docs/integrations/bridge.md](docs/integrations/bridge.md) | Campañas por Bridge (WhatsApp, correo, SMS) |
| [docs/formularios.md](docs/formularios.md) | Formularios con enlace personal |
| [docs/puntos.md](docs/puntos.md) | Puntos por cliente y webhook de facturas de eSuite |
| [docs/dominio-propio.md](docs/dominio-propio.md) | Dominio propio por empresa (DNS, Nginx, certificado) |
| [docs/personalizacion.md](docs/personalizacion.md) | Color principal y logo por empresa |
| [docs/integrations/esuite.md](docs/integrations/esuite.md) | Conector de eSuite |
| [docs/integrations/order-ingestion.md](docs/integrations/order-ingestion.md) | Ingesta de órdenes y productos |
| [docs/integrations/inventory-and-repurchase.md](docs/integrations/inventory-and-repurchase.md) | Inventario y recompra |
| [docs/integrations/public-api.md](docs/integrations/public-api.md) | API pública v1 y webhooks |
| [docs/integrations/conector-erp-configurable.md](docs/integrations/conector-erp-configurable.md) | Diseño (sin construir) del conector ERP configurable |
| [docs/analytics.md](docs/analytics.md) | Analítica y grupos de control |
| [docs/sales.md](docs/sales.md) | Ventas B2B |
| [docs/billing.md](docs/billing.md) | Facturación de suscripciones |
| [docs/industry-packs.md](docs/industry-packs.md) | Paquetes por industria |
| [docs/datos-demo.md](docs/datos-demo.md) | Datos ficticios para revisar la app |

---

## 5. Entorno local con Docker

### Servicios

| Servicio | Imagen | Comando | Solo en desarrollo |
|---|---|---|---|
| `app` | imagen propia de Laravel (`php:8.4.28-fpm-alpine`) | `php-fpm` | |
| `worker` | **misma imagen** | `php artisan horizon` | |
| `scheduler` | **misma imagen** | `php artisan schedule:work` | |
| `nginx` | `nginx:1.30.8-alpine` | proxy | |
| `frontend` | `node:22.23.5-alpine` | `next dev` | |
| `postgres` | `postgres:17.12-alpine` | | ✅ |
| `redis` | `redis:7.4.12-alpine` | | ✅ (prod: administrado si es posible) |

Versiones de las librerías al arrancar (diciembre de 2026): Laravel 13, Horizon 5, Pest 4, Larastan 3 (PHPStan nivel 8), Next.js 16, React 19, ESLint 10 y Vitest 5.

### Reglas

- **Versiones fijas** en todas las imágenes. Nunca `latest`.
- **Healthchecks** en `postgres` y `redis`, con `depends_on: condition: service_healthy`.
- **Dockerfile multi-stage:** una etapa con Composer y las herramientas de build, y una imagen final liviana.
- **Variables de entorno**, nunca un `.env` copiado dentro de la imagen.
- **Windows:** Docker Desktop con WSL2 y el proyecto **dentro del sistema de archivos de WSL** (`~/proyectos/crm`), no en `D:\`.

### Dos usuarios de base de datos

`docker/postgres/init/01-users.sh` corre una sola vez, con el volumen vacío, y crea:

- `crm_owner`: dueño del esquema, solo para migraciones.
- `crm_app`: usuario de la aplicación, `NOSUPERUSER NOBYPASSRLS`, sujeto a RLS. No puede crear tablas.
- Las bases `crm` (desarrollo) y `crm_test` (pruebas), con `crm_owner` como dueño y privilegios por defecto para que `crm_app` lea y escriba lo que cree `crm_owner`.

Las contraseñas llegan por variables de entorno (`CRM_OWNER_PASSWORD`, `CRM_APP_PASSWORD`, ver `docker-compose.yml`) y deben coincidir con `backend/.env`.

Laravel usa dos conexiones: `pgsql` (usuario `crm_app`) para la app y `pgsql_migrations` (usuario `crm_owner`) para `php artisan migrate --database=pgsql_migrations`. Las pruebas hacen lo mismo: migran como `crm_owner` y corren como `crm_app`.

### Arranque

Requisitos: Docker y Docker Compose. Nada más.

```bash
git clone https://github.com/luisc-avantudev/crm-avantu.git && cd crm-avantu
docker compose up -d --wait
docker compose exec app php artisan migrate --database=pgsql_migrations --seed
# Front: http://demo.localhost:3000   API: http://api.localhost
```

El seeder crea datos de desarrollo: el superadmin `admin@crm.local` (panel en `http://admin.localhost:3000`) y el tenant `demo` con su propietario `owner@demo.local`, ambos con la contraseña `password`.

Para revisar recompra, analítica y grupos de control con historial de compras ficticio (12 meses, empresa aparte `demo-mascotas`): `docker compose exec app php artisan demo:purchases`, y para borrarlo `--delete`. Ver [docs/datos-demo.md](docs/datos-demo.md).

Al primer arranque, el contenedor `app` crea `backend/.env` desde `.env.example`, instala las dependencias de Composer y genera `APP_KEY`. El front instala sus dependencias con `npm ci`.

En Linux/WSL, si tu usuario no tiene UID 1000, exporta `HOST_UID=$(id -u)` y `HOST_GID=$(id -g)` antes del primer `docker compose build`.

### Variables de entorno útiles en desarrollo

`backend/.env` se crea solo desde `backend/.env.example`. Las que más se tocan:

| Variable | Para qué |
|---|---|
| `FRONTEND_ROOT_DOMAIN` | Dominio raíz del front (`localhost`): cada empresa entra por `{slug}.localhost:3000` |
| `FRONTEND_TENANT_URL` | URL del front de una empresa, con `{tenant}`; arma los enlaces personales de los formularios (`/f/{token}`) |
| `BRIDGE_BASE_URL` | Servidor de Bridge para campañas. En desarrollo usa `https://sandbox.bridge.avantu.tech`; por defecto apunta a producción |
| `BILLING_GATEWAY`, `BILLING_TRIAL_DAYS`, `BILLING_GRACE_DAYS` | Pasarela de suscripciones (`manual` por ahora) y plazos |

Los puertos de Docker se cambian en un `.env` en la raíz (ver `.env.example`). Las claves de Bridge, eSuite y pasarelas se guardan por empresa desde la app, nunca en el repositorio.

### Tareas programadas

`backend/routes/console.php` define las tareas del `scheduler` (todas por empresa con `tenants:run`): recálculo de objetos personalizados (01:50), ciclos y puntajes (02:00), analítica (02:30), tareas de la bandeja (06:00), oportunidades B2B (06:15), recordatorios de recorridos (06:30), stock cada hora, sincronización de eSuite, campañas y Bridge cada 5 minutos, conversaciones por Bridge cada minuto, y `billing:run` (05:00). Después de cambiar código PHP reinicia `worker` y `scheduler`.

### Pruebas y calidad

```bash
# Backend: un clon nuevo corre esto en verde sin pasos manuales
docker compose run --rm app php artisan test
docker compose run --rm app composer lint      # Pint
docker compose run --rm app composer analyse   # PHPStan

# Frontend
docker compose run --rm frontend sh -c "npm ci && npm run lint && npm run typecheck && npm test"
```

La CI (`.github/workflows/ci.yml`) corre en cada push a `main` y `develop` y en cada pull request:

| Job | Qué hace |
|---|---|
| Backend · Pint + PHPStan | Estilo y análisis estático |
| Backend · Pest | `docker compose run --rm app php artisan test` sobre un clon limpio: valida el criterio de salida de la fase 0 |
| Frontend | ESLint, typecheck, Vitest y `next build` |
| Images | Construye las imágenes de producción del API (app/worker/scheduler) y del front |

---

## 6. Multi-tenancy: reglas e implementación

### Estrategia

Una base de datos compartida, columna `tenant_id` en **todas** las tablas de negocio y **RLS** como segunda barrera. Si un cliente grande necesita base de datos propia, se mueve sin tocar el código.

### Resolución del tenant

1. El front lee el subdominio (`cliente.crm.com`) y lo envía al API en el header `X-Tenant`.
2. El middleware `ResolveTenant` busca el tenant, verifica que el usuario pertenezca a él y fija el contexto.

```php
// app/Domain/Tenancy/Http/Middleware/ResolveTenant.php
public function handle(Request $request, Closure $next)
{
    $tenant = Tenant::where('slug', $request->header('X-Tenant'))->firstOrFail();
    abort_unless($request->user()?->belongsToTenant($tenant), 403);

    app(TenantContext::class)->set($tenant);
    DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $tenant->id]);

    return $next($request);
}
```

### Trait para los modelos

```php
// app/Domain/Tenancy/Concerns/BelongsToTenant.php
trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $q) {
            $q->where($q->getModel()->getTable().'.tenant_id', app(TenantContext::class)->id());
        });

        static::creating(function (Model $m) {
            $m->tenant_id ??= app(TenantContext::class)->id();
        });
    }
}
```

### Política RLS (una por tabla de negocio)

```sql
ALTER TABLE accounts ENABLE ROW LEVEL SECURITY;
ALTER TABLE accounts FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON accounts
  USING (tenant_id = current_setting('app.tenant_id', true)::bigint)
  WITH CHECK (tenant_id = current_setting('app.tenant_id', true)::bigint);
```

El helper de migración evita repetir el SQL: `TenantRls::enable('accounts')` (`app/Domain/Tenancy/Database/TenantRls.php`). Las políticas usan `NULLIF(current_setting('app.tenant_id', true), '')::bigint`, así que sin contexto no se ve ninguna fila.

### Cómo se usa (implementado en la fase 1)

| Necesidad | Cómo |
|---|---|
| Tabla de negocio nueva | `foreignId('tenant_id')->constrained()->cascadeOnDelete()`, índices compuestos, `TenantRls::enable('tabla')` y el trait `BelongsToTenant` en el modelo. Una prueba revisa que **toda** tabla con `tenant_id` tenga RLS forzado. |
| Código fuera de una petición | `app(TenantContext::class)->run($tenant, fn () => ...)` |
| Jobs, listeners, correos en cola | Automático: el `tenant_id` viaja en el payload y el worker restaura el contexto (`RestoreTenantForJobs`). |
| Comandos y scheduler | `php artisan tenants:run comando [--tenant=slug]` recorre los tenants activos fijando el contexto (ver `routes/console.php`). |
| Caché | `Cache::store('tenant')`: prefijo `t:{tenant_id}:`; sin contexto lanza excepción. |
| Archivos | `Storage::disk('tenant')`: guarda en `/{tenant_id}/...` del disco configurado (`TENANT_FILESYSTEM_DISK`). |
| Módulos | `Feature::active('b2c')` (Pennant, alcance = tenant). Valor del plan (`config/plans.php`) salvo override en `tenants.features`. |
| Permisos | spatie/laravel-permission con `teams` = tenant actual (`TenantTeamResolver`). Roles por tenant: `owner`, `admin`, `member`. |
| Límites | `$tenant->limit('users')`, `throttle:tenant` (peticiones por minuto del plan) y cuota de usuarios. |
| Superadmin | Puede entrar a cualquier tenant para soporte; queda registrado en la auditoría de ese tenant. |

### Reglas obligatorias

- [x] Toda tabla de negocio tiene `tenant_id`, el trait `BelongsToTenant` y su política RLS.
- [ ] Índices únicos **compuestos**: `UNIQUE (tenant_id, email)`, nunca `UNIQUE (email)`.
- [x] Los **jobs** guardan el `tenant_id` en el payload y el worker restaura el contexto (sin código en cada job).
- [x] Los **comandos y tareas programadas** recorren los tenants y fijan el contexto en cada iteración.
- [x] La **caché** usa claves con prefijo `t:{tenant_id}:`.
- [x] Los **archivos** se guardan en `/{tenant_id}/...`.
- [ ] Con **PgBouncer** en modo transacción, `set_config` local a la transacción (`true`), o modo sesión.
- [x] El usuario de base de datos de la app **no** es superusuario ni dueño de las tablas.
- [x] **Límites de uso por tenant** (rate limiting en el API y cuotas de plan).
- [ ] **Exportación y borrado completo de un tenant** (protección de datos).
- [x] En CI hay una prueba que intenta leer y escribir datos de otro tenant, con y sin global scope, y debe fallar.

---

## 7. Modelo de clientes: cuentas y contactos

Esta es la decisión de diseño más importante del proyecto y se toma en las fases 1 y 2. Cambiarla después obliga a reescribir casi todo.

**Todo cliente es una cuenta** (patrón *Person Accounts*):

- **`accounts`** es siempre quien compra, con `type = organization | person`.
  - **B2B:** la cuenta es la empresa y tiene varios contactos (compras, gerencia, pagos).
  - **B2C:** la cuenta es la persona y tiene un solo contacto, que es ella misma (`is_primary = true`). La interfaz los muestra como una sola ficha.
- **`contacts`** son las personas con quienes se habla: teléfono, email, consentimiento, canal preferido.
- **Órdenes, ciclos de recompra, puntajes, segmentos, oportunidades y cotizaciones cuelgan siempre de `account_id`.** El `contact_id` de una orden u oportunidad indica quién la hizo, no a quién pertenece.

Con eso, cada motor se escribe una sola vez y sirve para ambos modelos:

| Motor | B2C | B2B |
|---|---|---|
| Recurrencia | La persona compra alimento cada 32 días | El distribuidor repone cada 15 días |
| Segmentos | Por frecuencia, especie, ticket… | Por volumen, frecuencia, margen, sector… |
| Journeys | WhatsApp a la persona | Email al contacto de compras |
| Pipeline | Poco uso | Venta consultiva completa |

**Los módulos se alimentan entre sí:** una cuenta B2B que pasa su fecha de recompra genera una oportunidad en el pipeline de su asesor; una cotización aceptada genera una orden (o se envía al ERP).

---

## 8. Módulos

Cada módulo se activa por plan o por tenant con Pennant. El superadmin puede activar o desactivar cualquier módulo para una empresa en **Empresas → Configurar → Módulos** («Según el plan», «Activado» o «Desactivado»; queda en `tenants.features`). El módulo **Mascotas** (`mascotas`) no está en ningún plan: lo prende el paquete Retail mascotas y trae los filtros de especie y etapa de vida, los filtros rápidos de perro, gato, cachorros y mayores y la variable `{{mascota}}` de Comunicaciones. Apagar un módulo oculta sus funciones, no borra datos.

### Plataforma (siempre activa)
- **Tenants:** plan, estado (activo, suspendido, prueba), límites, configuración regional (moneda, zona horaria, idioma).
- **Facturación de suscripciones** de los tenants (pasarela por definir).
- **Usuarios, roles y permisos:** por módulo y acción; alcance propio, de equipo o total; 2FA.
- **Editar usuarios:** quien tiene `users.manage` (propietario y administrador) edita en Usuarios el nombre, el correo, el rol y el acceso de cada persona a su empresa. Solo un propietario agrega, edita o quita a otro propietario, y siempre queda al menos uno con acceso. El nombre y el correo son de la cuenta, que es una sola para todas las empresas: si la persona usa la cuenta en más de una, solo ella (si tiene `users.manage`) o el superadministrador los cambian. El superadministrador edita cualquier cuenta desde Usuarios, con su rol y acceso en cada empresa, y puede desactivarla por completo (`users.deactivated_at`; se cierran sus sesiones). Las mismas reglas valen para ponerle a alguien una contraseña nueva desde Editar. Cada persona cambia la suya en Mi seguridad (`PUT /api/me/password`, pide la actual). Cambiarla cierra las demás sesiones. No hay recuperación por correo. Quitar el acceso a una empresa (`tenant_user.deactivated_at`) no borra a la persona ni libera su cupo del plan.
- **Dominios de correo por empresa:** el superadministrador puede limitar una empresa a sus correos corporativos (p. ej. `laholandapets.com`; columna `tenants.allowed_email_domains`). Solo se agregan usuarios con esos dominios (también el propietario al crear la empresa) y los miembros con otro dominio dejan de poder entrar, sin borrarse. La empresa no puede cambiarlo; los superadministradores en soporte no se ven afectados. Se configura en Empresas, botón del escudo.
- **Dominio propio por empresa:** además de su subdominio, una empresa puede abrir el CRM en su propio dominio (p. ej. `crm.laholandapets.com`). Solo el superadministrador lo configura (Empresas → Configurar → Dominio propio) y solo funciona cuando un registro DNS (CNAME a su subdominio o TXT con su token) demuestra que el dominio es de la empresa. Los enlaces de formularios salen con ese dominio. Ver [docs/dominio-propio.md](docs/dominio-propio.md).
- **Superadmin:** alta de tenants, aplicación de paquetes y acceso de soporte con registro en la auditoría.
  El panel (`admin.{dominio}`) tiene su menú lateral: Resumen (`/admin`), Empresas, Usuarios (de todas las empresas; se editan ahí), Facturación, Planes y paquetes, Onboarding y Mi seguridad (`ADMIN_NAV` en `frontend/src/lib/navigation.ts`).
- **Feature flags, auditoría y notificaciones.**
- **Operación:** backups, monitoreo de errores, límites de uso.

### CRM base (siempre activo)
- Cuentas (persona u organización) y contactos.
- Actividades: tareas, llamadas, notas y línea de tiempo.
- Catálogos configurables.
- Importación y exportación CSV/Excel.

### Extensibilidad (siempre activa)
- **Campos personalizados**, incluidos **campos calculados** (por ejemplo, etapa de vida a partir de la fecha de nacimiento).
- **Objetos personalizados** (Mascota, Vehículo, Paciente…).
- **Automatizaciones y journeys** con reglas.
- **Plantillas** de mensajes.
- **Formularios con enlace personal** ("enlaces mágicos"): el cliente completa los datos que faltan (por ejemplo sus mascotas) y se guardan en su cuenta. Ver `docs/formularios.md`.
- **API pública y webhooks.**

### Módulo B2C / Retail y recurrencia
- Catálogo con atributos de recurrencia.
- Órdenes con descuentos y promociones por línea, y resolución de identidad.
- Motor de recurrencia por cuenta y producto.
- Puntajes: riesgo de abandono, probabilidad de segunda compra, sensibilidad promocional, prioridad.
- Segmentos dinámicos con historial.
- Venta cruzada por reglas de afinidad y Next Best Action.
- Bandejas de asesores y journeys de recompra.

### Módulo Puntos (`loyalty`)
- Saldo e historial de puntos por cuenta, registro manual y premios.
- Webhook por empresa que recibe las facturas de eSuite y acumula o redime puntos.
- No está en ningún plan: el superadmin lo activa por empresa. Ver `docs/puntos.md`.

### Módulo B2B / Ventas
- Leads con conversión a cuenta, contacto y oportunidad.
- Pipelines configurables (varios por tenant), con etapas y probabilidades.
- Oportunidades con valor, fecha estimada de cierre y motivo de pérdida.
- Cotizaciones con productos, descuentos y PDF; conversión a orden o envío al ERP.
- Listas de precio por cuenta y condiciones de crédito leídas del ERP.
- Pronóstico de ventas por pipeline y asesor.

### Analítica (siempre activa, con reportes según los módulos)
- Recurrencia, cohortes, migración entre segmentos y grupos de control (B2C).
- Embudo del pipeline, tasa de cierre, ciclo de venta y pronóstico (B2B).

---

## 9. Modelo de datos

Todas las tablas llevan `tenant_id`, `created_at` y `updated_at` (se omiten abajo).

### Plataforma y extensibilidad

| Tabla | Campos clave |
|---|---|
| `tenants` | `slug`, `name`, `plan`, `status`, `limits JSONB`, `currency`, `timezone`, `locale`, `settings` (cifrado) |
| `tenant_user` | `tenant_id`, `user_id` (un usuario puede pertenecer a varios tenants) |
| `subscriptions` | `tenant_id`, `plan`, `status`, `current_period_end`, `gateway_ref` |
| `field_definitions` | `entity`, `key`, `type` (incluye `computed`), `options JSONB`, `formula JSONB`, `required` |
| `custom_object_types` | `key`, `label`, `plural_label`, `is_catalog`, `fields JSONB` (incluye cálculos) |
| `custom_records` | `object_type_id`, `account_id`, `data JSONB` |

### Cuentas y contactos

| Tabla | Campos clave |
|---|---|
| `accounts` | `type` (`organization`/`person`), `name`, `document`, `zone`, `owner_user_id`, `price_list_id`, `custom_fields JSONB` |
| `contacts` | `account_id`, `is_primary`, `first_name`, `last_name`, `role`, `phone`, `email`, `preferred_channel`, `custom_fields JSONB` |
| `account_activities` | `account_id`, `actor_id`, `type`, `title`, `description`, `occurred_at`, `due_at`, `completed_at` |
| `account_identities` | `account_id`, `source`, `external_id` (para unificar canales y sistemas) |
| `contact_consents` | `contact_id`, `channel`, `status`, `granted_at`, `source` |

### Catálogo y órdenes

| Tabla | Campos clave |
|---|---|
| `products` | `sku`, `brand`, `presentation`, `category`, `recurrence_type`, `cycle_days`, `reminder_lead_days`, `substitute_group` |
| `price_lists` / `price_list_items` | `name`, `currency` / `price_list_id`, `product_id`, `price` |
| `orders` | `account_id`, `contact_id`, `source`, `external_id`, `channel`, `purchased_at`, `total`, `margin` |
| `order_items` | `order_id`, `product_id`, `qty`, `list_price`, `price`, `discount`, `promo_code`, `custom_record_id` |

Índice único de idempotencia: `UNIQUE (tenant_id, source, external_id)` en `orders`.

`recurrence_type`: `consumo`, `reposicion`, `administracion_periodica`, `seguimiento`, `ocasional`.

### Recurrencia, puntajes y segmentos

| Tabla | Campos clave |
|---|---|
| `account_product_cycles` | `account_id`, `product_id` o `substitute_group`, `purchases`, `avg_days`, `stddev_days`, `pattern` (regular/irregular), `last_purchase_at`, `next_expected_at` |
| `account_scores` | `account_id`, `churn_risk`, `second_purchase_prob`, `promo_sensitivity`, `priority`, `computed_at` |
| `cross_sell_rules` | `if_category`/`if_product`, `suggest_category`/`suggest_product`, `conditions JSONB` |
| `segments` | `name`, `rules JSONB`, `window_days` |
| `segment_memberships` | `account_id`, `segment_id`, `valid_from`, `valid_to` |

Intervalos entre compras con PostgreSQL:

```sql
SELECT account_id, product_id,
       purchased_at - LAG(purchased_at) OVER (
         PARTITION BY account_id, product_id ORDER BY purchased_at
       ) AS gap
FROM order_lines_view;
```

- Con menos de 3 compras, o si el promedio es menor al ciclo mínimo, se usa el ciclo del producto o el de su categoría (docs/ciclos-de-recompra.md).
- Patrón irregular si el coeficiente de variación (desviación / promedio) supera un umbral configurable.
- Recálculo incremental con el evento `OrderIngested` y recálculo completo cada noche.

Puntajes, primera versión por reglas (configurables por tenant):

| Puntaje | Cálculo inicial |
|---|---|
| Riesgo de abandono | Días de atraso frente a su ciclo habitual, ponderado por la regularidad del patrón |
| Probabilidad de segunda compra | Cuentas con una sola compra: días desde la compra frente al ciclo del producto comprado |
| Sensibilidad promocional | Proporción de líneas compradas con descuento o promoción |
| Prioridad | Combinación configurable de probabilidad, margen y riesgo |

### Ventas B2B

| Tabla | Campos clave |
|---|---|
| `leads` | `name`, `company`, `email`, `phone`, `source`, `status`, `converted_account_id` |
| `pipelines` / `pipeline_stages` | `name` / `pipeline_id`, `name`, `position`, `probability`, `is_won`, `is_lost` |
| `opportunities` | `account_id`, `contact_id`, `pipeline_id`, `stage_id`, `amount`, `expected_close_at`, `owner_user_id`, `lost_reason`, `source` (manual, recurrencia, lead) |
| `quotes` / `quote_items` | `opportunity_id`, `account_id`, `status`, `valid_until`, `total` / `product_id`, `qty`, `price`, `discount` |

### Comunicaciones y gestión

| Tabla | Campos clave |
|---|---|
| `message_templates` | `channel`, `name`, `body`, `variables`, `external_template_id` |
| `journeys` | `name`, `trigger JSONB`, `steps JSONB`, `status`, `holdout_pct` (implementado como `communication_journeys.settings.holdout_percent`) |
| `journey_enrollments` | `journey_id`, `account_id`, `contact_id`, `state`, `next_run_at` |
| `message_log` | `contact_id`, `channel`, `template_id`, `status`, `sent_at`, `delivered_at`, `replied_at` |
| `engagement_outcomes` | `account_id`, `user_id`, `result` (compró, aplazó, compró en otro lugar, no lo necesita, rechazó), `notes` |
| `data_forms` | `key`, `name`, `title`, `account_fields JSONB`, `object_type_id`, `object_fields JSONB`, `verification`, `link_days`, `is_active` |
| `data_form_links` | `form_id`, `account_id`, `token`, `source`, `campaign_id`, `message_id`, `expires_at`, `opened_at`, `submitted_at`, `failed_attempts`, `locked_at`, `revoked_at` |

### Puntos

| Tabla | Campos clave |
|---|---|
| `loyalty_movements` | `account_id`, `type`, `points` (con signo), `source`, `invoice_number`, `purchase_amount`, `reward_id`, `event_id`, `actor_id`, `note`, `occurred_at` |
| `loyalty_rewards` | `name`, `points`, `value`, `product_code`, `is_active` |
| `loyalty_events` | `invoice_number`, `payload` (tal como llegó), `status`, `detail`, `processed_at` |

### Integraciones

| Tabla | Campos clave |
|---|---|
| `integrations` | `provider`, `credentials` (cifrado), `config JSONB`, `status`, `last_synced_at` |
| `integration_runs` | `integration_id`, `started_at`, `finished_at`, `read`, `created`, `updated`, `failed`, `errors JSONB` |

---

## 10. Integraciones por tenant

Cada integración es **configuración del tenant**, no código hecho para un cliente.

### Contratos por capacidad

```php
interface OrderSource       { public function fetchOrders(CarbonInterface $since): iterable; }
interface CustomerSource    { public function fetchCustomers(CarbonInterface $since): iterable; }
interface ProductSource     { public function fetchProducts(CarbonInterface $since): iterable; }
interface InventoryProvider { public function availability(array $skus, ?string $store = null): array; }
interface PriceProvider     { public function prices(array $skus, ?string $accountRef = null): array; }
interface CreditProvider    { public function creditStatus(string $accountRef): CreditStatus; }
interface OrderSink         { public function pushOrder(Quote $quote): string; } // cotización → pedido en el ERP
interface MessagingChannel  { public function send(OutboundMessage $msg): SendResult; }
```

- Cada conector implementa solo los contratos que su sistema soporta.
- Se elige con el **patrón Manager** de Laravel según `integrations.provider`.
- **Mapeo configurable:** códigos de producto, bodegas o tiendas hacia canal y zona, y campos extra hacia `custom_fields`.
- Cada sincronización queda en `integration_runs`, con reintentos con backoff y alerta si falla.
- **Conectores genéricos de respaldo:** CSV/SFTP y API de entrada, para clientes sin conector.
- Conectores previstos: **eSuite** (primer cliente). Los demás se agregan según los clientes.

### Mensajería por tenant

- **WhatsApp:** cada empresa tiene **su propia** cuenta de WhatsApp Business en su Meta Business verificado, con su número, sus plantillas aprobadas y su facturación con Meta. El trámite lo hace cada cliente a su nombre.
  - Primera versión: el tenant registra sus credenciales de la Cloud API (ID del número, ID de la cuenta y un token permanente). Las plantillas se sincronizan desde Meta para cada tenant.
  - Endpoint de webhook por tenant: `/webhooks/whatsapp/{tenant}`, con su propio verify token y validación de firma.
  - Más adelante: registrarse como Tech Provider de Meta y ofrecer Embedded Signup.
- **SMS:** proveedor y remitente por tenant.
- **Email:** dominio propio por tenant con SPF y DKIM.
- **Conversaciones de WhatsApp (diciembre de 2026):** el superadministrador elige por empresa quién atiende sus conversaciones: ninguno, Chatwoot, Bridge o, más adelante, un desarrollo propio con Meta. Con Chatwoot el CRM las lee en vivo y no las guarda; con Bridge las guarda y usa la misma clave de las campañas. Detalle en [docs/integrations/chatwoot.md](docs/integrations/chatwoot.md) y [docs/integrations/bridge.md](docs/integrations/bridge.md).
- **Campañas por Bridge (diciembre de 2026):** las campañas masivas de WhatsApp, correo y SMS se envían por Bridge (Avantu Integration Hub). Cada empresa guarda su propia clave API, que la identifica en Bridge; el CRM arma la población y guarda una copia sincronizada de los resultados. Detalle y avance por fases en [docs/integrations/bridge.md](docs/integrations/bridge.md).

---

## 11. Paquetes por industria

Un paquete es una **configuración inicial** que se aplica al crear un tenant. Son datos (JSON/YAML en `backend/packs/`), no código, y el tenant puede modificar todo después.

Un paquete puede traer:
- Módulos activos (B2C, B2B o ambos).
- Objetos y campos personalizados (incluidos campos calculados).
- Pipelines y etapas.
- Segmentos y reglas de puntajes.
- Reglas de venta cruzada.
- Plantillas de mensajes y journeys de ejemplo.
- Reportes y dashboards por defecto.

Paquetes iniciales:

| Paquete | Módulos | Incluye |
|---|---|---|
| Retail mascotas | B2C (+ B2B opcional) | Objeto Mascota (especie, raza, tamaño, fecha de nacimiento → etapa de vida), segmentos por frecuencia, journeys de reposición |
| Retail general | B2C | Segmentos por frecuencia y valor, journeys de recompra |
| Distribución B2B | B2B + recurrencia | Pipeline de ventas, listas de precio, oportunidades por recompra vencida |
| Servicios B2B | B2B | Pipeline consultivo, cotizaciones, seguimiento de actividades |

---

## 12. Plan de implementación por fases

> **Estado al 17 de diciembre de 2026:** las fases 0 a 9 están construidas y fusionadas en `develop`. Después se sumaron, sobre la misma base: módulo Mascotas por empresa (activable desde Empresas → Configurar → Módulos), campañas por Bridge (WhatsApp, correo HTML, SMS, con resultados y grupo de control), Comunicaciones en tres secciones (Recorridos automáticos, Campañas, Configuración), formularios con enlace personal, canal preferido y dígito de verificación en cuentas, y el conector de eSuite de solo lectura. Lo pendiente está en [Próximos pasos](#15-próximos-pasos). La base está congelada: lo nuevo entra como módulo o paquete, nunca como cambio especial para un cliente.

Estimación orientativa con **dos desarrolladores de tiempo completo**. Las fases 8 y 9 pueden moverse según el siguiente cliente.

| Fase | Objetivo | Semanas |
|---|---|---|
| 0. Entorno | Base técnica reproducible | 1 |
| 1. Núcleo multi-tenant | Aislamiento, usuarios, permisos y operación | 3–4 |
| 2. Extensibilidad y CRM base | Cuentas, contactos y configuración sin código | 3–4 |
| 3. Catálogo y transacciones | Historial de compras unificado | 3–4 |
| 4. Recurrencia, puntajes y segmentación | Saber quién debe comprar y cuándo | 3–4 |
| 5. Gestión y comunicaciones | Actuar sobre las oportunidades | 4–5 |
| 6. Integraciones y recompra | Acciones ligadas al stock real | 2–3 |
| 7. Analítica y medición | Medir el impacto | 3–4 |
| 8. Ventas B2B | Pipeline, oportunidades y cotizaciones | 3–4 |
| 9. Producto SaaS | Paquetes por industria y facturación de suscripciones | 2–3 |

**Total:** unas 27 a 36 semanas. Si el siguiente cliente es B2B, la fase 8 puede ir justo después de la fase 2.

### Fase 0: Entorno, Docker y CI

- [x] Repositorio con `backend/` (Laravel), `frontend/` (Next.js) y `docs/`
- [x] Dockerfile multi-stage: una imagen para `app`, `worker` y `scheduler`
- [x] Compose de desarrollo con PostgreSQL y Redis; versiones fijas y healthchecks
- [x] Script de inicio de PostgreSQL con los dos usuarios
- [ ] Proyecto dentro de WSL2
- [x] CI: Pest, Pint, PHPStan, ESLint y construcción de imágenes
- [ ] Staging con PostgreSQL administrado

**Criterio de salida:** un clon nuevo del repositorio corre los tests en verde sin pasos manuales.

### Fase 1: Núcleo multi-tenant

**Backend**
- [x] Tabla `tenants` (con moneda, zona horaria e idioma) y relación `tenant_user`
- [x] Middleware `ResolveTenant` con `set_config('app.tenant_id', …)`
- [x] Trait `BelongsToTenant` y helper de migración para RLS
- [x] Políticas RLS con `FORCE ROW LEVEL SECURITY`
- [x] Contexto de tenant en jobs, comandos y scheduler; caché y archivos con prefijo
- [x] Sanctum y 2FA
- [x] spatie/laravel-permission con `teams`
- [x] Auditoría con laravel-activitylog
- [x] Pennant por plan y por tenant
- [x] Panel de superadmin
- [x] Rate limiting por tenant y monitoreo de errores (Sentry, se activa con `SENTRY_LARAVEL_DSN`)
- [ ] Backups: snapshots del PostgreSQL administrado (se define con el staging de la fase 0)

**Front**
- [x] Detección del subdominio, login (con 2FA), layout y menú según permisos y flags; panel de superadmin en `admin.{dominio}`
- [x] Tipos generados desde OpenAPI (`php artisan scramble:export` y luego `npm run api:types`; `npm run api:check` verifica que estén al día)
- [x] Formato de moneda, fecha y hora según el tenant (`src/lib/format.ts`)

**Criterio de salida:** la prueba de aislamiento entre tenants falla en todos los intentos de acceso cruzado.

### Fase 2: Extensibilidad y CRM base

- [x] **Modelo de cuentas:** `accounts` (persona u organización) y `contacts`, con ficha unificada para cuentas persona
- [x] `field_definitions` y `custom_fields JSONB` con índice GIN
- [x] Campos calculados (fórmulas o reglas sobre otros campos y fechas)
- [x] Validación del backend generada desde las definiciones
- [x] Objetos personalizados vinculados a cuentas
- [x] Catálogos configurables
- [x] Actividades y línea de tiempo
- [x] Importación CSV/Excel con mapeo de columnas, en segundo plano
- [x] Exportación y borrado completo de un tenant
- [x] Front: formularios y tablas dibujados desde metadatos

**Criterio de salida:** un usuario crea una cuenta persona y una cuenta empresa con varios contactos, crea un objeto personalizado con un campo calculado, lo vincula y filtra por él, sin tocar código.

### Fase 3: Catálogo y transacciones

- [x] Catálogo con atributos de recurrencia, marca, presentación y grupos de sustitutos
- [x] Listas de precio
- [x] `orders` y `order_items` con precio de lista, descuento y promoción por línea
- [ ] Primer conector eSuite: construido y probado con respuestas simuladas ([docs/integrations/esuite.md](docs/integrations/esuite.md)); pendiente la primera corrida contra el servidor real
- [x] API genérica de sincronización y upsert idempotente sobre `(tenant_id, source, external_id)`
- [x] Resolución de identidad por documento, teléfono o email, con fusión manual de duplicados
- [x] Aviso de clientes duplicados por documento al crear, editar e importar, y lista para fusionarlos ([docs/clientes-duplicados.md](docs/clientes-duplicados.md))
- [x] Vista 360 de la cuenta: objetos vinculados, historial de compras/canales y contactos
- [x] Preferencias de comunicación y consentimiento por contacto
- [ ] Carga histórica (12 meses) del primer cliente, pendiente de datos/acceso eSuite

**Criterio de salida:** al menos el 80 % de las ventas reales del primer cliente queda asociado a una cuenta identificada. La meta se valida con el cliente.

### Fase 4: Recurrencia, puntajes y segmentación

- [x] Intervalos entre compras con `LAG()`
- [x] `account_product_cycles`: promedio, desviación, patrón y próxima fecha estimada
- [x] Respaldo con el ciclo del producto cuando hay menos de 3 compras
- [x] Marca y presentación habituales; detección de cambios y sustitutos
- [x] Recálculo incremental y nocturno
- [x] `account_scores`: riesgo de abandono, probabilidad de segunda compra, sensibilidad promocional y prioridad (por reglas configurables)
- [x] Motor de reglas de segmentos (JSON → query builder), que puede usar puntajes y campos personalizados
- [x] `segment_memberships` con historial
- [x] Constructor visual de reglas en el front

**Criterio de salida:** la medición retrospectiva está implementada en `GET /api/insights/backtest`; su resultado sobre datos reales y la validación de segmentos por el cliente quedan pendientes de importar el histórico de Holanda Pets.

### Fase 5: Gestión comercial y comunicaciones

**Asesores**
- [x] Bandejas configurables por tenant: reposición próxima, recompra vencida, segmentos atrasados y potencial de subir (`docs/commercial-inbox.md`)
- [x] Ordenamiento por el puntaje de prioridad
- [x] Registro del resultado del contacto y creación de seguimientos
- [x] Filtros por asesor, canal, producto y segmento

**Comunicaciones**
- [x] Canales email, SMS y WhatsApp a través de un relay HTTP con credenciales cifradas por tenant
- [x] Plantillas con variables de cuenta, contacto, objetos vinculados, producto y presentación (catálogo en `GET /api/communications/variables`)
- [x] Journeys relativos a una fecha (antes, el mismo día o después)
- [x] Supresión automática si la cuenta ya compró el mismo producto
- [x] Límite de frecuencia y deduplicación con `communication_messages`
- [x] Verificación de consentimiento concedido y retiro por canal
- [x] Webhooks de entrada firmados para estados y respuestas
- [x] Modo de prueba, vista previa ficticia, bitácora y reintento de errores
- [x] Tareas automáticas para asesores a partir del ciclo de recompra

**Criterio de salida:** un piloto con un grupo pequeño de clientes reales recibe recordatorios, sin envíos duplicados ni a contactos sin consentimiento.

> Estado: funcionalidad completa y probada (`tests/Feature/Crm/CommercialInboxTest.php`, `CommunicationsTest.php`). El criterio de salida sigue pendiente: falta el piloto con clientes reales y un gateway de envío configurado.

### Fase 6: Integraciones y recompra

- [x] `InventoryProvider` y `PriceProvider` en el conector (`app/Domain/Integrations`): conector `snapshot` (el sistema de origen envía el stock a `POST /api/v1/inventory/sync`; precios desde las listas de precio) y conector `http` en vivo, elegidos con un Manager según `integrations.provider`
- [x] Consulta de disponibilidad antes de programar y antes de enviar cada recordatorio; posponer o sugerir un sustituto del mismo grupo (`StockGate`)
- [x] Alertas de agotados con demanda estimada (`stock_alerts`, cada hora con `integrations:check-stock`)
- [x] Enlaces de recompra (producto habitual o última canasta) con enlace corto y conteo de clics (`/r/{tenant}/{token}`)
- [x] Precios, promociones y condiciones de domicilio en los mensajes (`{{ product.price }}`, `{{ product.promotion }}`, `{{ delivery.conditions }}`)
- [x] Reservas, solo si el sistema de origen las permite (contrato `ReservationProvider`; el conector `snapshot` no reserva)
- [x] Reglas de venta cruzada (`cross_sell_rules`)
- [x] Next Best Action por reglas: segmento + estado del ciclo + puntajes + venta cruzada, configurable por tenant
- [x] API pública (`/api/v1`, claves por tenant con permiso de lectura o escritura) y webhooks salientes firmados

**Criterio de salida:** ningún recordatorio sale para un producto agotado y el enlace lleva al carrito con el producto correcto.

> Estado: funcionalidad completa y probada (`tests/Feature/Crm/IntegrationsAndRepurchaseTest.php`); detalle en `docs/integrations/inventory-and-repurchase.md` y `docs/integrations/public-api.md`. El criterio de salida queda pendiente de validar con el inventario real de Holanda Pets: falta la primera corrida del adaptador de eSuite contra el servidor real y la URL del carrito de su tienda virtual.

### Fase 7: Analítica y medición

- [x] Vistas materializadas refrescadas con jobs
- [x] Tasa de recompra, tiempo entre compras, clientes activos recurrentes y precisión de la fecha estimada
- [x] Embudo de recordatorios: enviados, entregados, respondidos y convertidos
- [x] Cuentas recuperadas
- [x] Matriz de migración entre segmentos
- [x] Cohortes por mes de primera compra
- [x] Grupos de control (holdout) por journey
- [x] Comparativos mensuales y exportación

Detalle en [docs/analytics.md](docs/analytics.md). Las vistas materializadas son tablas por tenant con RLS reconstruidas por un job, porque PostgreSQL no aplica RLS a las vistas materializadas.

**Criterio de salida:** el informe del primer trimestre muestra el resultado incremental de los recordatorios frente al grupo de control.

### Fase 8: Ventas B2B

- [x] Leads con captura (formulario, API, importación) y conversión a cuenta, contacto y oportunidad
- [x] Pipelines y etapas configurables, con probabilidades
- [x] Oportunidades: tablero kanban, valor, fecha estimada de cierre, motivo de pérdida
- [x] Oportunidades automáticas desde recompra vencida en cuentas organización
- [x] Cotizaciones con productos, listas de precio y descuentos; PDF y envío por email
- [x] Conversión de cotización aceptada en orden, o envío al ERP (`OrderSink`)
- [x] Condiciones de crédito leídas del ERP (`CreditProvider`), si el conector lo soporta
- [x] Reportes: embudo, tasa de cierre, ciclo de venta y pronóstico por asesor

Detalle en [docs/sales.md](docs/sales.md). El conector HTTP implementa `OrderSink` (`POST /orders`) y `CreditProvider` (`POST /credit`); falta el adaptador real del ERP de un cliente B2B.

**Criterio de salida:** un tenant B2B lleva un lead hasta una cotización aceptada y un pedido, y ve su pronóstico del mes.

### Fase 9: Producto SaaS

- [x] Formato de paquetes por industria y su aplicación al crear un tenant (JSON en `backend/packs/`, ver [docs/industry-packs.md](docs/industry-packs.md))
- [x] Paquetes iniciales: Retail mascotas, Retail general, Distribución B2B, Servicios B2B
- [x] Facturación de suscripciones (pasarela por definir) con suspensión por falta de pago: pasarela `manual` y webhook firmado mientras se elige la pasarela ([docs/billing.md](docs/billing.md))
- [x] Onboarding guiado para tenants nuevos (pantalla Primeros pasos)

**Criterio de salida:** un tenant nuevo queda operativo con un paquete en menos de una hora, sin intervención técnica. El panel del superadmin muestra los minutos que tardó cada empresa en completar sus primeros pasos; pendiente medirlo con el primer cliente nuevo.

---

## 13. Riesgos

| Riesgo | Impacto | Mitigación |
|---|---|---|
| Modelo de cuentas mal decidido al inicio | Reescribir órdenes, ciclos, segmentos y reportes | Cerrar el modelo `accounts` + `contacts` en la fase 2, antes de cualquier transacción |
| El POS no identifica al cliente en cada venta | Sin cliente no hay recurrencia | Medir cobertura en la fase 3 y pedir que se capture documento o teléfono en caja |
| Ingesta de compras lenta | Recordatorios a quien ya compró | Sincronización cada pocos minutos antes de activar la fase 5 |
| Trámite y costos de WhatsApp | Espera de aprobación y gasto por mensaje | Cada cliente tramita su cuenta durante la fase 3 |
| Pocos datos por cuenta | Predicciones y puntajes poco confiables | Ciclo del producto como respaldo; mínimo 3 compras |
| No se aceptan grupos de control | No se puede medir el incremental | Acordarlo antes de la fase 5 |
| Pedidos de un solo cliente | Se rompe el modelo multi-tenant | Generalizar como configuración o paquete, o resolver por API |
| RLS con pool de conexiones | Fuga de contexto entre tenants | `set_config` local o PgBouncer en modo sesión; prueba en CI |
| API del ERP limitada | Datos incompletos o tardíos | Revisarla antes de la fase 3; CSV/SFTP como respaldo |
| Alcance B2B + B2C demasiado grande | Retrasos en la primera entrega | Priorizar los módulos del primer cliente; el resto se activa por fases |

---

## 14. Convenciones de desarrollo

- **Código y base de datos en inglés**; textos de interfaz en español con archivos de traducción.
- **Un dominio por carpeta** en `app/Domain`; nada de lógica de negocio en los controladores.
- **Acciones** (`CreateAccount`, `IngestOrder`, `ConvertLead`) para la lógica, reutilizables desde controladores, jobs y comandos.
- **Form Requests** para validación y **API Resources** para las respuestas.
- **Eventos de dominio** (`OrderIngested`, `SegmentChanged`, `QuoteAccepted`) para desacoplar módulos.
- **Toda migración nueva de tabla de negocio** incluye `tenant_id`, índices compuestos y su política RLS.
- **Todo lo que pertenece a un cliente cuelga de `account_id`**, nunca solo de `contact_id`.
- **Los módulos se consultan con Pennant** antes de mostrar menús, endpoints o jobs.
- **Tests:** cada endpoint tiene al menos una prueba de aislamiento entre tenants.
- **Commits:** Conventional Commits (`feat:`, `fix:`, `chore:`…).
- **Ramas:** `main` (producción), `develop` (staging) y ramas `feature/*`.
- **Formularios en modales (frontend):** todo formulario de crear o editar se abre en un modal (`Modal` en `frontend/src/components/ui/Modal.tsx`), con estado de carga, errores por campo y toast, nunca al final de la página ni en una página aparte. Solo el login y las pantallas de configuración de un único formulario quedan en página. Detalle en [`frontend/README.md`](frontend/README.md).
- **Selectores (frontend):** todo desplegable usa `Select` (`frontend/src/components/ui/Select.tsx`), con buscador, teclado y lista flotante que no se corta dentro de modales ni tablas; nunca un `<select>` nativo. Detalle en [`frontend/README.md`](frontend/README.md).
- **Nombre del producto:** «Rayo CRM». En el frontend vive en `frontend/src/lib/product.ts`; en el backend es `APP_NAME` (correos y emisor del 2FA). Los prefijos de sesión, caché, Redis y Horizon están fijos en `crm` y no dependen de `APP_NAME`, para que un cambio de nombre no cierre sesiones ni deje trabajos en cola huérfanos.
- **Nada específico de un cliente en el código.** Lo de cada cliente va en `docs/clientes/` y en su configuración o paquete.

---

## 15. Próximos pasos

- [x] Front definido: Next.js
- [x] Modelo B2B + B2C con cuentas persona y organización
- [x] Revisar la API de eSuite (ver [docs/clientes/holanda-pets.md](docs/clientes/holanda-pets.md) y [docs/integrations/esuite.md](docs/integrations/esuite.md))
- [ ] Acordar con Holanda Pets que la primera entrega llega al cierre de la fase 4
- [ ] Definir la pasarela para la facturación de suscripciones (el contrato y el webhook ya existen, ver [docs/billing.md](docs/billing.md)) y los precios reales de los planes
- [x] Arrancar la fase 0: repositorio, Docker y CI
- [x] Último ciclo de mejora de la base (9 dic 2026): desde aquí la base queda congelada y el desarrollo se enfoca en montar Holanda Pets sobre ella (entrega estimada 12–13 dic)
- [x] Holanda Pets sobre la base: módulo Mascotas, conector eSuite de solo lectura, campañas por Bridge y formularios con enlace personal
- [ ] Primera corrida del conector de eSuite contra el servidor real (no se alcanza desde la nube; corre desde un equipo con acceso) y endpoint para listar facturas y listas de precio
- [ ] Conector nativo de WhatsApp (Meta Cloud API) para los recorridos; mientras tanto los recordatorios de WhatsApp salen por Bridge con plantillas aprobadas
- [ ] Confirmar con eSuite el JSON del webhook de facturas y si recibe redenciones como saldo a favor (ver [docs/puntos.md](docs/puntos.md))
- [ ] Enlace de carrito de la tienda virtual para recompra (la tienda la maneja una agencia externa)
- [ ] Pasar `develop` a `main` y desplegar en el servidor de producción
- [ ] Nuevo módulo de compras y reciclaje (en desarrollo en una rama `feature/*`, siguiendo `AGENTS.md`)

**Fuera del alcance de la primera versión multi-tenant** (acordado el 7 dic 2026, se retoma en versiones futuras):

- Botón de importación automática de migraciones desde Zoho o Monday: mientras tanto se asiste a cada cliente de forma manual con la importación CSV/XLSX existente.
- Agente de creación de módulos a partir de notas de voz o texto.
- Alianzas (por ejemplo con Redeban para pagos físicos y virtuales) se trabajan como integraciones por tenant, no como lógica especial en el código.
