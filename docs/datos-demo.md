# Datos demo de compras (ficticios)

Mientras llega el historial real de Holanda Pets, el comando `demo:purchases` carga **12 meses de compras ficticias** de una tienda de mascotas en una empresa aparte, `demo-mascotas`, para revisar recompra, analítica, segmentos, grupos de control, bandeja comercial y reportes con datos que se mueven.

Nada de esto es real: nombres, documentos (rango `99000000xx`), correos (`@example.com`), teléfonos, productos y marcas son inventados. No toca ninguna otra empresa.

## Cargar

Con los contenedores arriba (y las migraciones al día):

```bash
docker compose exec app php artisan demo:purchases
```

Tarda alrededor de un minuto. Al terminar entra en **http://demo-mascotas.localhost:3000** con `demo-mascotas@crm.local` / `password`.

Opciones:

- `--customers=240`: cuántos clientes ficticios (10 a 5.000).
- `--seed=2026`: semilla. La misma semilla el mismo día da exactamente los mismos datos.

Se puede correr las veces que quiera: actualiza los mismos registros (por código de producto, documento y número de factura) y rehace los recordatorios demo. Las fechas son relativas a hoy, así que al volver a correrlo otro día el historial "se mueve" hasta ayer.

## Borrar

```bash
docker compose exec app php artisan demo:purchases --delete
```

Borra la empresa `demo-mascotas` con todos sus datos (todas las tablas cuelgan de `tenants` en cascada) y su usuario. Solo borra una empresa que lleve la marca `demo_data` en su configuración: si alguien creara una empresa real con ese slug, el comando se niega a tocarla.

## Qué carga

| Qué | Cómo |
| --- | --- |
| Empresa | `demo-mascotas`, plan Growth, paquete **Retail mascotas** (campos, objeto Mascota, segmentos, plantillas, recorridos, venta cruzada). Sin cobro: precio 0 y la primera factura anulada. |
| Productos | 27 productos (alimento perro y gato, arena, antiparasitarios, higiene, snacks, accesorios) con ciclo, días de aviso y grupo de sustitutos configurados. |
| Clientes | 240 por defecto, con contacto principal, consentimiento de WhatsApp (85 %), especie principal y 1 a 3 mascotas (raza, tamaño, nacimiento, etapa de vida). |
| Facturas | ~12 meses, unas 2.000 con 240 clientes, más ventas a consumidor final y algunas anuladas. Subida de precios de 4 % hace cuatro meses. |
| Recordatorios | Desde hace 6 meses, los recorridos "Reposición 3 días antes" y "Recordatorio el día estimado" con su grupo de control (10 %). |
| Stock | Un stock ficticio por producto, como si lo reportara eSuite, con 4 agotados: `FELINOVA ADULTO X 1.5 KG` y `ARENA BIGOTES AGLOMERANTE` (tienen sustituto del mismo grupo, el recordatorio lo ofrece) y `NUTRICAN ADULTO RAZA PEQUEÑA X 3 KG` y `PIPETA ANTIPULGAS PERRO` (sin sustituto, el recordatorio se pospone). Activa la revisión de stock y abre las alertas de agotados. |

Perfiles de cliente, para que cada pantalla tenga algo: fieles (compran cada ciclo), regulares (un poco tarde), en riesgo (ya van 3 a 8 semanas tarde), perdidos (dejaron de comprar hace 3 a 8 meses), nuevos (últimos 3 meses), de una sola compra, ocasionales (solo snacks y accesorios) y prospectos sin compras. Un 15 % de los fieles cambia a un sustituto del mismo grupo.

Los clientes del grupo de tratamiento vuelven dentro de la ventana con más frecuencia que los de control, así que el informe incremental muestra una mejora positiva (es un supuesto de la demo, no un resultado).

Después de cargar recalcula ciclos, puntajes y segmentos, llena la bandeja comercial, revisa el stock y reconstruye la analítica, sin esperar a las tareas de la noche.

## Mismo camino que el historial real

Los datos pasan por el **mismo código del conector eSuite** (`SyncFromEsuite` → `EsuiteMapper` → `SyncProducts` / `IngestOrders`). Lo único simulado es la API de eSuite: responde en memoria, solo durante el comando, con las mismas rutas y formas (`/items`, `/providers`, `/invoices/?id=N`). Por eso las órdenes quedan con `source = esuite` y el número de factura como `external_id` (prefijo `DEMO`), igual que quedará el historial real.

La integración eSuite de la empresa demo queda **desactivada** y apunta a `https://esuite-demo.invalid`, así que la sincronización de cada hora no la toca. Las **Sincronizaciones recientes** de Integraciones muestran las corridas de la carga demo.

El historial real va a la empresa real (Holanda Pets), no a esta: cuando llegue, la demo se borra con `--delete` y no hay nada que migrar.

## Notas

- Las categorías de la demo (`Alimento`, `Snacks`, `Higiene`) coinciden con las reglas de venta cruzada del paquete. Las de eSuite real vienen en mayúsculas (`ALIMENTO SECO`); hay que revisar esas reglas cuando llegue el catálogo real.
- Los recorridos del paquete siguen **en pausa**: la demo crea el historial de recordatorios, no envía mensajes.
- Código: `backend/app/Domain/Demo` y el comando en `backend/routes/console.php`. Pruebas: `tests/Feature/Crm/PurchaseDemoTest.php`.
