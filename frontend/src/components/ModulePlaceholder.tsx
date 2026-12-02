"use client";

import { Construction, Lock } from "lucide-react";

import { useTenantSession } from "./session";
import { EmptyState, PageHeader, Panel } from "./ui/PageHeader";

/**
 * Module screens arrive in later phases; the route already respects the flag.
 */
export function ModulePlaceholder({ feature, title, phase }: { feature: string; title: string; phase: number }) {
  const { tenant } = useTenantSession();

  if (!tenant.features[feature]) {
    return (
      <EmptyState icon={<Lock className="size-6" aria-hidden="true" />} title="Módulo no disponible">
        Este módulo no está activo para tu empresa.
      </EmptyState>
    );
  }

  return (
    <>
      <PageHeader title={title} description="Módulo activo para tu empresa." />
      <Panel>
        <EmptyState icon={<Construction className="size-6" aria-hidden="true" />} title="Pantallas en construcción">
          Sus pantallas llegan en la fase {phase} del plan.
        </EmptyState>
      </Panel>
    </>
  );
}
