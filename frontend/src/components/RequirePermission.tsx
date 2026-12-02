"use client";

import { Lock } from "lucide-react";
import type { ReactNode } from "react";

import { useCan } from "./session";
import { EmptyState } from "./ui/PageHeader";

export function RequirePermission({ permission, children }: { permission: string; children: ReactNode }) {
  return useCan(permission) ? (
    children
  ) : (
    <EmptyState icon={<Lock className="size-6" aria-hidden="true" />} title="Sin acceso">
      No tienes permiso para ver esta sección.
    </EmptyState>
  );
}
