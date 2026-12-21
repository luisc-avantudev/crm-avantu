# Despliegue en un servidor con docker compose

Guía para subir Rayo CRM a un servidor Linux (Ubuntu/Debian) con Docker. Hoy se despliega la rama `develop` (staging); cuando `develop` pase a `main`, se cambia la rama y nada más.

```
Internet ──► Nginx del servidor (80/443, certificados de Let's Encrypt)
               ├─ api.rayocrm.com            ──► 127.0.0.1:8080  nginx (contenedor) ──► app (php-fpm)
               ├─ admin.rayocrm.com           ──► 127.0.0.1:3000  frontend (Next.js)
               ├─ {slug}.rayocrm.com          ──► 127.0.0.1:3000
               └─ crm.laholandapets.com       ──► 127.0.0.1:3000  (dominio propio, docs/dominio-propio.md)
Contenedores sin puertos públicos: postgres, redis, worker (Horizon), scheduler
```

Archivos: [`docker-compose.prod.yml`](../docker-compose.prod.yml), [`.env.prod.example`](../.env.prod.example), [`docker/nginx/servidor.conf.example`](../docker/nginx/servidor.conf.example).

## 1. DNS

Registros `A` hacia la IP del servidor: `api.rayocrm.com`, `admin.rayocrm.com` y uno por empresa (`laholandapets.rayocrm.com`), o un comodín `*.rayocrm.com`. Comprobar con `dig +short api.rayocrm.com`.

## 2. Docker y certbot

```bash
curl -fsSL https://get.docker.com | sh        # Docker Engine + plugin compose (repositorio oficial)
docker --version && docker compose version
apt-get install -y certbot python3-certbot-nginx git
```

## 3. Firewall

Docker publica puertos saltándose `ufw`; por eso `docker-compose.prod.yml` solo publica en `127.0.0.1` y Postgres/Redis no publican nada. Aun así, cerrar todo lo demás:

```bash
ufw allow OpenSSH && ufw allow 'Nginx Full' && ufw enable && ufw status
```

## 4. Clonar (llave de solo lectura)

El repositorio es privado. En el servidor se crea una llave SSH y se agrega en GitHub → repositorio → Settings → Deploy keys (sin permiso de escritura).

```bash
ssh-keygen -t ed25519 -C "rayo-crm-servidor" -f ~/.ssh/rayo_crm_deploy -N ""
cat ~/.ssh/rayo_crm_deploy.pub      # pegar en Deploy keys
cat >> ~/.ssh/config <<'CFG'
Host github-rayo
  HostName github.com
  User git
  IdentityFile ~/.ssh/rayo_crm_deploy
  IdentitiesOnly yes
CFG
git clone -b develop git@github-rayo:luisc-avantudev/crm-avantu.git /root/rayo-crm
```

## 5. Variables de entorno

Dos archivos, ninguno va a git:

- `/root/rayo-crm/.env` (desde `.env.prod.example`): `COMPOSE_FILE`, URLs públicas del front y contraseñas de Postgres.
- `/root/rayo-crm/backend/.env` (desde `backend/.env.example`): la configuración de Laravel.

Generar cada secreto con `openssl rand -hex 24`. En `backend/.env` cambiar:

| Variable | Valor en el servidor |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_KEY` | `docker compose run --rm --no-deps app php artisan key:generate --show` |
| `APP_URL` | `https://api.rayocrm.com` |
| `FRONTEND_URL` | `https://admin.rayocrm.com` |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stderr` / `info` (se leen con `docker compose logs`) |
| `DB_PASSWORD` | igual a `CRM_APP_PASSWORD` del `.env` raíz |
| `DB_MIGRATIONS_PASSWORD` | igual a `CRM_OWNER_PASSWORD` del `.env` raíz |
| `MAIL_*` | SMTP real; con `log` los correos no salen |
| `MAIL_FROM_NAME` | texto literal, `"Rayo CRM"` (no `${APP_NAME}`) |
| `BRIDGE_BASE_URL` | `https://sandbox.bridge.avantu.tech` en staging, `https://bridge.avantu.tech` en producción |
| `FRONTEND_ROOT_DOMAIN` | `rayocrm.com` |
| `FRONTEND_TENANT_URL` | `https://{tenant}.rayocrm.com` |

`chmod 600 .env backend/.env`. Si se cambia `NEXT_PUBLIC_*`, hay que reconstruir el front (`docker compose up -d --build frontend`): Next.js las copia al compilar.

## 6. Levantar, migrar y crear el superadministrador

```bash
cd /root/rayo-crm
docker compose up -d --build --wait
docker compose ps
docker compose exec app php artisan migrate --database=pgsql_migrations --force
```

No correr `--seed` en el servidor: crea usuarios de prueba con contraseña `password`. El superadministrador se crea con tinker (la contraseña la escribe quien despliega y no queda en ningún archivo):

```bash
docker compose exec app php artisan tinker
>>> App\Domain\Identity\Permissions::sync();
>>> $u = App\Models\User::create(['name' => 'Superadmin', 'email' => 'tu@correo', 'password' => 'CONTRASEÑA']);
>>> $u->forceFill(['is_superadmin' => true])->save();
```

Comprobar: `curl -s http://127.0.0.1:8080/up` y `curl -sI http://127.0.0.1:3000`.

## 7. Nginx del servidor y certificados

```bash
cp docker/nginx/servidor.conf.example /etc/nginx/sites-available/rayocrm.conf
ln -s /etc/nginx/sites-available/rayocrm.conf /etc/nginx/sites-enabled/
nginx -t && systemctl reload nginx
certbot --nginx -d api.rayocrm.com -d admin.rayocrm.com -d laholandapets.rayocrm.com
systemctl list-timers | grep certbot        # renovación automática
```

Cada empresa nueva: agregar `{slug}.rayocrm.com` al `server_name` del front y repetir certbot con todos los `-d` (`--expand`). Un certificado comodín `*.rayocrm.com` evita ese paso, pero Let's Encrypt lo emite solo por DNS (plugin del proveedor de DNS).

## 8. Dominio propio de una empresa

Seguir [docs/dominio-propio.md](dominio-propio.md) (pasos de superadministrador, DNS del cliente, Nginx y `certbot`). Antes: `mkdir -p /var/www/certbot`.

## 9. Actualizar a una versión nueva

```bash
cd /root/rayo-crm
git pull
docker compose up -d --build --wait
docker compose exec app php artisan migrate --database=pgsql_migrations --force
docker compose exec app php artisan horizon:terminate     # el worker toma el código nuevo
docker compose restart scheduler
```

## 10. Copias de seguridad

Postgres vive en el volumen `rayo-crm_postgres-data`. Copia diaria con cron (y llevarla fuera del servidor):

```bash
mkdir -p /root/backups
crontab -e
# 30 3 * * * cd /root/rayo-crm && docker compose exec -T postgres pg_dump -U postgres -Fc crm > /root/backups/crm-$(date +\%F).dump && find /root/backups -name 'crm-*.dump' -mtime +14 -delete
```

Restaurar: `docker compose exec -T postgres pg_restore -U postgres -d crm --clean < archivo.dump`. Los archivos subidos están en el volumen `rayo-crm_api-storage`.

## Riesgos

- **Puertos:** nunca publicar 5432/6379. El compose de desarrollo sí los publica: no usarlo en el servidor.
- **Seeder:** no correr `db:seed` en el servidor.
- **`APP_DEBUG=true`** en el servidor muestra secretos en los errores.
- **Base de datos en contenedor:** sirve para staging; para producción el README pide Postgres administrado o, al menos, copias diarias fuera del servidor.
- **Horizon:** el gate de `HorizonServiceProvider` tiene la lista vacía, así que `/horizon` queda cerrado en el servidor.
