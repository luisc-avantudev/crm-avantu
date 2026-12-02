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

See the main [README](../README.md).
