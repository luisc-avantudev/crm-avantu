import type { ReactNode } from "react";

import { BrandMark } from "./Brand";

/** Full-screen state (loading, wrong host, errors) shown before the shell is ready. */
export function ScreenMessage({ children, action }: { children: ReactNode; action?: ReactNode }) {
  return (
    <div className="flex min-h-dvh items-center justify-center bg-gradient-to-br from-brand-950 via-brand-900 to-brand-800 p-6">
      <div className="card flex w-full max-w-sm flex-col items-center gap-4 p-8 text-center">
        <div className="rounded-xl bg-brand-900 p-2.5">
          <BrandMark className="size-8" />
        </div>
        <div className="text-sm text-muted">{children}</div>
        {action}
      </div>
    </div>
  );
}
