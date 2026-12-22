"use client";

import type { ReactNode } from "react";

import { useBranding } from "@/components/BrandingProvider";

import { AiCore } from "./AiCore";
import { BrandMark, BrandTile, CompanyLogo } from "./Brand";

/** Full-screen state (loading, wrong host, errors) shown before the shell is ready. */
export function ScreenMessage({ children, action, loading = false }: { children: ReactNode; action?: ReactNode; loading?: boolean }) {
  const { logoUrl } = useBranding();

  if (loading) {
    return (
      <div className="flex min-h-dvh flex-col items-center justify-center gap-6 bg-gradient-to-br from-brand-900 to-brand-950 p-6">
        <AiCore className="size-52">{logoUrl ? <CompanyLogo url={logoUrl} className="h-12 max-w-20" /> : <BrandMark className="size-14" />}</AiCore>
        <p className="text-sm text-brand-100" role="status">
          {children}
        </p>
      </div>
    );
  }

  return (
    <div className="flex min-h-dvh items-center justify-center bg-gradient-to-br from-brand-950 via-brand-900 to-brand-800 p-6">
      <div className="card flex w-full max-w-sm flex-col items-center gap-4 p-8 text-center">
        <BrandTile />
        <div className="text-sm text-muted">{children}</div>
        {action}
      </div>
    </div>
  );
}
