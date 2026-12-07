"use client";

import { Lock } from "lucide-react";
import type { ReactNode } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { EmptyState } from "@/components/ui/PageHeader";

/** B2B sales screens: the b2b module must be on and the user able to see accounts. */
export function SalesGate({ children }: { children: ReactNode }) {
  const { tenant } = useTenantSession();
  if (!tenant.features.b2b) {
    return (
      <EmptyState icon={<Lock className="size-6" aria-hidden="true" />} title="Módulo no disponible">
        Ventas B2B no está activo en el plan de tu empresa.
      </EmptyState>
    );
  }

  return <RequirePermission permission="accounts.view">{children}</RequirePermission>;
}

/** Small colored pill for a status. */
export function StatusBadge({ tone, children }: { tone: string; children: ReactNode }) {
  return <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ${tone}`}>{children}</span>;
}
