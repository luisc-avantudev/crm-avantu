# Clientes duplicados por documento

El número de documento (cédula, NIT…) identifica al cliente dentro de cada empresa. Se compara sin puntos, guiones ni espacios: `1.020.300` y `1020300` son el mismo. La comparación nunca cruza empresas.

La base calcula esa versión limpia en la columna generada `accounts.document_key`, con índice por empresa. No es única a propósito: las bases que llegan ya traen repetidos, y se muestran para fusionarlos en vez de bloquear la operación.

| Dónde | Qué pasa si el documento ya existe |
| --- | --- |
| Crear una cuenta | Avisa con el enlace a la cuenta existente. Se puede guardar de todas formas (`allow_duplicate_document`). |
| Editar una cuenta | Igual, solo si cambia el documento. |
| Importar CSV o Excel | La fila no se importa y queda en «Filas con error» con el nombre de la cuenta. También detecta repetidos dentro del archivo. |
| Sincronizar clientes de eSuite | Actualiza la cuenta existente (solo lo vacío). Si ya hay varias con ese documento, no toca ninguna y lo registra como error. |
| Recibir órdenes (eSuite, API) | Usa la cuenta existente. Si hay varias, la orden queda sin cliente hasta fusionarlas. |

## Revisar y fusionar

En **Cuentas** aparece un aviso con cuántos documentos están repetidos, y en la ficha de un cliente, las otras cuentas con su documento. **Revisar duplicados** (`/cuentas/duplicados`) muestra cada documento con sus cuentas; se elige cuál se conserva (viene marcada la que tiene más compras) y se fusiona. Nada se fusiona solo.

Al fusionar pasan a la cuenta que queda las compras, contactos, actividades, mensajes, puntos, objetos vinculados, campañas, enlaces de formularios y de recompra, reservas, leads, oportunidades y cotizaciones. No se puede deshacer. Una tabla nueva con `account_id` debe agregarse a `MergeAccounts`; hay una prueba que falla si se olvida.

## Límites

- Los clientes sin documento no se comparan.
- `222222222222` (consumidor final) no cuenta como duplicado.
- Un NIT con dígito de verificación (`900123456-7`) y sin él (`900123456`) se consideran distintos.

## API

- `GET /api/accounts/duplicates`: documentos repetidos con sus cuentas, paginado.
- `GET /api/accounts/duplicates/check?document_number=…&except=…`: cuentas que ya tienen un documento.
- `POST /api/accounts/{id}/merge`: fusiona `duplicate_account_id` en la cuenta.
