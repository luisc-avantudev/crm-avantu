# Personalización por empresa

Cada empresa puede elegir un **color principal** y subir su **logo**. Mientras no lo haga, ve el color y el logo de Rayo CRM. No hay código por cliente: son dos datos de la empresa.

## Cómo se usa

Configuración → **Personalización**. Se elige el color (con el selector o escribiendo `#rrggbb`), se sube el logo y la vista previa muestra cómo queda antes de guardar. "Usar el de Rayo CRM" y "Quitar logo" vuelven a los valores por defecto.

- **Quién puede cambiarlo:** solo usuarios con rol `owner` (propietario). Se revisa el rol, no un permiso, así que un administrador, un miembro o el superadministrador en acceso de soporte reciben 403.
- **Dónde se ve:** menú, ingreso, pantallas de carga y de cuenta suspendida, y los formularios con enlace personal que abren los clientes. Los correos y el ícono de la pestaña no cambian.
- **Logo:** PNG, JPG o WebP, hasta 1 MB, entre 32 y 4000 píxeles por lado. SVG no, porque puede llevar scripts y el logo es público. Se dibuja sobre un recuadro blanco para que se vea con cualquier color de menú.

## Cómo funciona

- **Datos:** columnas `tenants.brand_color` y `tenants.brand_logo_path`. El archivo va al disco del tenant (`{tenant_id}/branding/`), así que se borra con la empresa. Al cambiar el logo se borra el anterior. Cada cambio queda en la auditoría.
- **API:**
  - `GET /api/tenant-branding/{slug}` (público): `{ color, logo_path }`. Es público porque el ingreso y los formularios se ven sin sesión. Una empresa que no existe responde igual que una sin personalizar.
  - `GET /api/tenant-branding/{slug}/logo` (público): la imagen.
  - `POST /api/tenant/branding` (propietario): `color`, `logo` y `remove_logo`, en `multipart/form-data`.
- **Colores en el front:** `brandPalette()` (`frontend/src/lib/branding.ts`) saca del color elegido toda la escala `brand` y `accent`, y `BrandingProvider` reemplaza esas variables CSS de `globals.css` en la página. Por eso los componentes deben usar siempre las clases `brand-*` y `accent-*`, nunca un color fijo.
- **Legibilidad:** los tonos que llevan texto se oscurecen hasta cumplir un contraste de 4.5:1 (WCAG AA). Con un amarillo claro, por ejemplo, los botones usan un amarillo más oscuro y la pantalla lo avisa.
- **Primer pintado:** el último color y logo se guardan en el navegador para que no aparezca primero el de Rayo CRM en cada carga.

## Pruebas

`backend/tests/Feature/Tenancy/TenantBrandingTest.php` y `frontend/src/lib/branding.test.ts`.
