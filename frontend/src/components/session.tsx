"use client";

import { createContext, useContext } from "react";

import type { Schemas } from "@/lib/api/client";
import { can as canAccess } from "@/lib/navigation";

export type Me = Schemas["MeResource"];
export type CurrentTenant = Schemas["CurrentTenantResource"];

type TenantSession = {
  me: Me;
  tenant: CurrentTenant;
  reload: () => Promise<void>;
  logout: () => Promise<void>;
};

export const TenantSessionContext = createContext<TenantSession | null>(null);

export function useTenantSession(): TenantSession {
  const session = useContext(TenantSessionContext);

  if (session === null) {
    throw new Error("useTenantSession must be used inside TenantShell");
  }

  return session;
}

export function useCan(permission: string): boolean {
  return canAccess(useTenantSession().tenant, permission);
}
