# Frontend (Next.js)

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
- Exceptions: the login screen, and settings screens whose only content is one form (`/configuracion`, two-step verification in `/seguridad`). Quick inline changes in a table row (a role or status `<select>`) stay inline.

See the main [README](../README.md).
