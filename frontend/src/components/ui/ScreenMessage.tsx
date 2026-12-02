import type { ReactNode } from "react";

import { BrandMark } from "./Brand";
import { Spinner } from "./feedback";

/** Full-screen state (loading, wrong host, errors) shown before the shell is ready. */
export function ScreenMessage({ children, action, loading = false }: { children: ReactNode; action?: ReactNode; loading?: boolean }) {
  return (
    <div className="flex min-h-dvh items-center justify-center bg-gradient-to-br from-brand-950 via-brand-900 to-brand-800 p-6">
      <div className="card flex w-full max-w-sm flex-col items-center gap-4 p-8 text-center">
        <div className="rounded-xl bg-brand-900 p-2.5">
          <BrandMark className="size-8" />
        </div>
        <div className="flex items-center gap-2 text-sm text-muted" role={loading ? "status" : undefined}>
          {loading && <Spinner className="size-4 text-brand-600" />}
          {children}
        </div>
        {action}
      </div>
    </div>
  );
}
