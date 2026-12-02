"use client";

import type { ReactNode } from "react";

import { useCan } from "./session";

export function RequirePermission({ permission, children }: { permission: string; children: ReactNode }) {
  return useCan(permission) ? children : <p className="muted">No tienes permiso para ver esta sección.</p>;
}
