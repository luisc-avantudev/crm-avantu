# Rayo CRM: frontend (Next.js)

App Router + TypeScript. The tenant is resolved from the subdomain (`demo.localhost:3000`) and sent to the API in the `X-Tenant` header.

```bash
docker compose up -d frontend     # http://demo.localhost:3000
npm run lint                      # ESLint
npm run typecheck                 # tsc
npm test                          # Vitest
npm run build                     # production build (standalone)
```

Styles use Tailwind CSS v4 (`src/app/globals.css` holds the color, font and component tokens). Fonts (Plus Jakarta Sans, Fraunces) and icons (lucide-react) come from npm, so the build needs no external network.

## Forms open in modals

Every create or edit form opens in a modal over the screen it belongs to, never inline at the bottom of a page or on a separate page:

- Use `Modal` and `ModalActions` from `src/components/ui/Modal.tsx`. The screen shows a primary button in its `PageHeader` ("Nueva empresa", "Agregar persona") that opens it.
- Run the request with `useAction` (`src/lib/useAction.ts`): pass `busy={action.pending}` to the modal so it can't be closed mid-request, show field errors with `FieldError` next to each input, a general error in `ModalActions`, and a success toast. Close the modal and reload the list only when the action succeeds; clear the error (`clearError`) when it is cancelled.
- To open a screen's create modal from a link (the "Crear" menu, Ctrl K), use `createHref("/ruta")` from `src/lib/useModalParam.ts`, which adds `?nuevo=1`; the screen reads it with `useModalParam()` and must render inside `<Suspense>`.
- Exceptions: the login screen, and settings screens whose only content is one form (`/configuracion`, two-step verification in `/seguridad`). Quick inline changes in a table row (a role or status selector) stay inline.

## Selectors

Every dropdown uses `Select` from `src/components/ui/Select.tsx`, never a native `<select>`:

- It is searchable: typing filters by label, value and hint (accents and case ignored); ↑ ↓ and Enter pick, Esc closes the list without closing the modal around it.
- Pass `options` as `{ value, label, hint? }` (`Option` in `src/lib/options.ts`); `hint` shows on the right, like a time zone's offset. Use `name` + `defaultValue` inside a form (submitted through a hidden input), or `value` + `onChange` for a controlled field such as a role in a table row. `className` replaces the default `input` look (e.g. a status pill).
- The list is drawn in a floating layer over the page, so a modal's scroll area or a table never cuts it; it opens upwards when there is no room below.
- When a saved value might be missing from the list, wrap the options with `withCurrent(options, value)` so it still shows. Regional fields (currency, time zone, language) are ready-made in `src/components/ui/RegionalFields.tsx`.

## Dates and money

Show dates, times and amounts with the tenant's settings, never with `toLocaleString("es-CO")` or a raw number: use `formatDate`, `formatDateTime` and `formatMoney` from `src/lib/format.ts` with `tenant` from `useTenantSession()`. Dates then follow the tenant's time zone, not the browser's. For an amount in another currency (an order or a quote), pass `{ ...tenant, currency }`.

## Browser tab title

The tab shows the screen first and then the product ("Cuentas · Rayo CRM"). The text is the menu label in `src/lib/navigation.ts`. A new screen in the menu needs a `layout.tsx` next to its `page.tsx` that exports `metadata = moduleMetadata("/ruta")` (`src/lib/pageTitle.ts`), because client components can't export metadata; a test fails if it is missing.

## Loading and permissions

While a list loads, show `SkeletonRows` (tables) or a `Spinner` with a short text, then an `EmptyState` when it is empty. Buttons that run a request use `ActionButton` so they can't be pressed twice. Hide create, edit and run buttons from users without the `*.manage` permission (`useCan`), instead of letting the API answer 403.

See the main [README](../README.md).

The product name shown in the browser tab, the login and the sidebar lives in `src/lib/product.ts` (`PRODUCT_NAME`). The official mark is drawn in `src/components/ui/Brand.tsx` and used as the tab icon (`src/app/icon.svg`, `favicon.ico`).

Each company can replace the color and the logo ([docs/personalizacion.md](../docs/personalizacion.md)), so color new screens with the `brand-*` and `accent-*` classes, never with fixed hex values, and show the logo with `Brand`, `BrandTile` or `CompanyLogo`.
