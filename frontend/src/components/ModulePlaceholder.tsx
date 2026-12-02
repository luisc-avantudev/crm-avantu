"use client";

import { useTenantSession } from "./session";

/**
 * Module screens arrive in later phases; the route already respects the flag.
 */
export function ModulePlaceholder({ feature, title, phase }: { feature: string; title: string; phase: number }) {
  const { tenant } = useTenantSession();

  if (!tenant.features[feature]) {
    return <p className="muted">Este módulo no está activo para tu empresa.</p>;
  }

  return (
    <>
      <h1>{title}</h1>
      <p className="muted">Módulo activo. Sus pantallas llegan en la fase {phase} del plan.</p>
    </>
  );
}
