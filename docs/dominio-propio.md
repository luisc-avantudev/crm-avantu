# Dominio propio por empresa

Cada empresa abre el CRM en su subdominio, `{slug}.rayocrm.com` (por ejemplo `laholandapets.rayocrm.com`). Además puede tener **su propio dominio**, por ejemplo `crm.laholandapets.com`. Los dos funcionan a la vez.

## Cómo funciona

```
Navegador ── https://crm.laholandapets.com ──► Nginx (servidor nuestro) ──► front (Next.js)
   │                                                       (server_name del dominio, Host $host)
   │  1. GET https://api.rayocrm.com/api/tenant-domains/crm.laholandapets.com  →  { slug: "laholandapets" }
   │  2. resto de llamadas a https://api.rayocrm.com/api/... con X-Tenant: laholandapets
   └─ el API acepta el origen https://crm.laholandapets.com por CORS porque el dominio está verificado
```

- **Dónde se guarda:** columnas `tenants.custom_domain`, `custom_domain_token` y `custom_domain_verified_at`. Un dominio solo puede estar en una empresa.
- **Quién lo configura:** solo el superadministrador, en Empresas → Configurar → Dominio propio (API `GET|PUT|DELETE /api/admin/tenants/{id}/domain` y `POST /api/admin/tenants/{id}/domain/verify`). La empresa no puede cambiarlo.
- **Verificación de propiedad:** el dominio no sirve a nadie hasta que el DNS demuestre que es de la empresa. Vale cualquiera de estos dos registros, que solo puede crear quien administra el DNS del dominio:
  - `CNAME` desde el dominio hacia el subdominio **de esa misma empresa** (`crm.laholandapets.com → laholandapets.rayocrm.com`). Es lo normal, porque además lleva el tráfico a nuestro servidor.
  - `TXT` en `_rayocrm.{dominio}` con el token que muestra la pantalla. Sirve cuando el dominio no admite CNAME (la raíz, `laholandapets.com`) o está detrás de un proxy como Cloudflare con la nube naranja, que oculta el CNAME.
  Si se cambia el dominio, se genera un token nuevo y hay que verificar otra vez.
- **Cómo el front sabe la empresa:** en un host que no es `*.rayocrm.com` ni `localhost`, `CustomDomainGate` (`frontend/src/components/CustomDomainGate.tsx`) pregunta una vez por pestaña `GET /api/tenant-domains/{host}` (público, limitado a 60 por minuto por IP) y desde ahí manda ese slug en `X-Tenant`, como en el subdominio. Si el dominio no está verificado, muestra "Este dominio no está asociado a ninguna empresa".
- **CORS:** `config/cors.php` acepta `*.{FRONTEND_ROOT_DOMAIN}`. Para los dominios propios, `AllowCustomDomainOrigins` agrega en cada petición el origen exacto si su host es un dominio verificado. La respuesta se guarda en caché 10 minutos y se borra al cambiar o verificar el dominio.
- **Enlaces:** los enlaces de formularios que se envían a los clientes (`{{enlace}}`) salen con el dominio propio cuando está verificado (`Tenant::frontUrl()`, `https://` por defecto, `CUSTOM_DOMAIN_SCHEME`). Si no, con el subdominio (`FRONTEND_TENANT_URL`).
- **Sesión:** cada dominio es un origen distinto, así que la sesión iniciada en el subdominio no pasa al dominio propio: el usuario inicia sesión una vez en cada uno.

### Lo que no hizo falta cambiar en Laravel, y por qué

- **Hosts de confianza:** el navegador nunca llama a Laravel con el dominio de la empresa. El front llama siempre a `api.rayocrm.com`, que es el único host del API. Si algún día el API se sirviera también bajo el dominio propio, habría que agregar `TrustHosts`.
- **Cookies de sesión y Sanctum stateful:** el API usa solo tokens Bearer guardados en el navegador, sin cookies, y `sanctum.stateful` está vacío. No hay dominio de cookie que ajustar.

## Pasos para activar un dominio

1. **Superadministrador:** Empresas → Configurar → Dominio propio → escribe `crm.laholandapets.com` → Guardar. La pantalla muestra los registros DNS.
2. **Cliente:** crea el registro en su proveedor de DNS (ver abajo) y avisa.
3. **Servidor:** crea el bloque de Nginx y el certificado (ver abajo). El certificado necesita que el CNAME ya exista.
4. **Superadministrador:** botón **Verificar ahora**. Si el DNS aún no se ha propagado, dice qué encontró. Al verificarse, el dominio abre el CRM de la empresa y los enlaces nuevos salen con él.

## Instrucciones de DNS para el cliente

Texto para enviarle (cambia los valores por los que muestra la pantalla):

> Para usar el CRM en `crm.laholandapets.com`, entra al panel de DNS de `laholandapets.com` (donde compraron el dominio, o Cloudflare si lo usan) y crea este registro:
>
> | Tipo | Nombre | Valor | TTL |
> |---|---|---|---|
> | CNAME | `crm` | `laholandapets.rayocrm.com` | Automático o 3600 |
>
> Algunos paneles piden el nombre completo (`crm.laholandapets.com`) y otros solo `crm`. Si usan Cloudflare, déjenlo en "Solo DNS" (nube gris). Avísennos cuando esté creado; puede tardar desde minutos hasta unas horas en propagarse.

Si el cliente quiere usar la raíz del dominio (`laholandapets.com`, sin `crm.`), no puede crear un CNAME ahí. En ese caso: un registro `A` hacia la IP del servidor para el tráfico, y el `TXT` `_rayocrm` con el token para la verificación. Se recomienda un subdominio: no choca con la página web de la empresa.

Para comprobarlo desde cualquier equipo:

```bash
dig +short CNAME crm.laholandapets.com          # debe responder laholandapets.rayocrm.com.
dig +short TXT _rayocrm.crm.laholandapets.com   # solo si se usó el TXT
```

## Nginx y certificado en el servidor

La plantilla está en [`docker/nginx/dominio-propio.conf.example`](../docker/nginx/dominio-propio.conf.example). Es para el Nginx del servidor que recibe el tráfico público (puertos 80 y 443) y lo pasa al front. Lo importante es `server_name` con el dominio de la empresa y `proxy_set_header Host $host`, para que el front vea el dominio real.

```bash
# 1. Copiar la plantilla con el dominio de la empresa
DOMINIO=crm.laholandapets.com
sudo sed "s/__DOMINIO__/$DOMINIO/g" docker/nginx/dominio-propio.conf.example \
  | sudo tee /etc/nginx/sites-available/$DOMINIO.conf
sudo ln -s /etc/nginx/sites-available/$DOMINIO.conf /etc/nginx/sites-enabled/

# 2. Solo el bloque del puerto 80 hasta tener el certificado: comprobar y recargar
sudo nginx -t && sudo systemctl reload nginx

# 3. Certificado de Let's Encrypt (el CNAME ya debe apuntar al servidor)
sudo certbot certonly --webroot -w /var/www/certbot -d $DOMINIO

# 4. Activar el bloque 443 de la plantilla (descomentarlo), comprobar y recargar
sudo nginx -t && sudo systemctl reload nginx
```

Certbot renueva solo (temporizador `certbot.timer`). Para que Nginx tome el certificado renovado:

```bash
echo 'deploy-hook = systemctl reload nginx' | sudo tee -a /etc/letsencrypt/cli.ini
```

Para quitar un dominio: botón **Quitar dominio** en la pantalla, luego `sudo rm /etc/nginx/sites-enabled/$DOMINIO.conf`, `sudo certbot delete --cert-name $DOMINIO` y recargar Nginx.

## Pruebas

En local, `next dev` solo acepta los hosts `*.localhost` (`allowedDevOrigins`), así que un dominio propio se ve en blanco. Para probarlo hay que usar el front compilado (`next build && next start`) y apuntar el dominio a `127.0.0.1` (archivo hosts).

`backend/tests/Feature/Tenancy/CustomDomainTest.php` (DNS simulado) y `frontend/src/lib/tenant.test.ts`.
