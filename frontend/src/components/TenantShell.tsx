"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { type ReactNode, useCallback, useEffect, useMemo, useState } from "react";

import { api, ApiError, currentTenantSlug, tenantParams, tokenStore, unwrap } from "@/lib/api/client";
import { roleLabel } from "@/lib/labels";
import { groupNavItems, TENANT_NAV, visibleNavItems } from "@/lib/navigation";
import { isAdminHost, rootDomain } from "@/lib/tenant";
import { createHref } from "@/lib/useModalParam";

import { billingNotice } from "@/lib/saas";

import { SuspendedScreen } from "./saas/SuspendedScreen";
import { type CurrentTenant, type Me, TenantSessionContext } from "./session";
import { AppShell } from "./ui/AppShell";
import { ScreenMessage } from "./ui/ScreenMessage";

type State =
  | { status: "loading" }
  | { status: "ready"; me: Me; tenant: CurrentTenant }
  | { status: "no-tenant" }
  | { status: "error"; message: string };

/**
 * Layout of the tenant front: loads the user and the tenant (from the
 * subdomain), then draws the menu according to permissions and modules.
 */
export function TenantShell({ children }: { children: ReactNode }) {
  const router = useRouter();
  const [state, setState] = useState<State>({ status: "loading" });

  const load = useCallback(async () => {
    if (currentTenantSlug() === null) {
      if (isAdminHost(window.location.host, rootDomain())) {
        router.replace("/admin");
      } else {
        setState({ status: "no-tenant" });
      }
      return;
    }

    if (!tokenStore.get()) {
      router.replace("/login");
      return;
    }

    try {
      const [me, tenant] = await Promise.all([
        api.GET("/me").then(unwrap),
        api.GET("/tenant", { params: tenantParams() }).then(unwrap),
      ]);
      setState({ status: "ready", me: me.data, tenant: tenant.data });
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        router.replace("/login");
        return;
      }

      setState({ status: "error", message: error instanceof Error ? error.message : "No se pudo cargar el CRM." });
    }
  }, [router]);

  const logout = useCallback(async () => {
    await api.POST("/auth/logout").catch(() => undefined);
    tokenStore.clear();
    router.replace("/login");
  }, [router]);

  useEffect(() => {
    // Loading data from the API on mount is the purpose of this effect.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const session = useMemo(
    () => (state.status === "ready" ? { me: state.me, tenant: state.tenant, reload: load, logout } : null),
    [state, load, logout],
  );

  if (state.status === "loading") {
    return <ScreenMessage loading>Cargando…</ScreenMessage>;
  }

  if (state.status === "no-tenant") {
    return <ScreenMessage>Abre el CRM desde el subdominio o el dominio de tu empresa.</ScreenMessage>;
  }

  if (state.status === "error" || session === null) {
    return (
      <ScreenMessage
        action={
          <button type="button" className="btn-secondary" onClick={() => void logout()}>
            Salir
          </button>
        }
      >
        {state.status === "error" ? state.message : ""}
      </ScreenMessage>
    );
  }

  if (session.tenant.status === "suspended" && !session.tenant.support_access) {
    return <SuspendedScreen tenant={session.tenant} onLogout={() => void logout()} />;
  }

  const sections = groupNavItems(visibleNavItems(TENANT_NAV, session.tenant));
  const billing = billingNotice(session.tenant.billing);
  const role = session.tenant.roles.map(roleLabel).join(", ") || "Soporte";

  return (
    <TenantSessionContext.Provider value={session}>
      <AppShell
        caption={session.tenant.name}
        sections={sections}
        user={{ name: session.me.name, detail: role }}
        createActions={[
          ...(session.tenant.permissions.includes("accounts.manage") ? [{ label: "Nueva cuenta", href: createHref("/cuentas") }] : []),
          ...(session.tenant.permissions.includes("users.manage") ? [{ label: "Nuevo usuario", href: createHref("/usuarios") }] : []),
          ...(session.tenant.features.b2b && session.tenant.permissions.includes("accounts.manage")
            ? [
                { label: "Nueva oportunidad", href: createHref("/ventas/oportunidades") },
                { label: "Nuevo lead", href: createHref("/ventas/leads") },
                { label: "Nueva cotización", href: createHref("/ventas/cotizaciones") },
              ]
            : []),
        ]}
        banner={
          billing && (
            <div
              role="status"
              className={`flex flex-wrap items-center justify-center gap-x-3 gap-y-1 px-4 py-2 text-center text-sm font-medium ${
                billing.tone === "danger" ? "bg-red-600 text-white" : billing.tone === "warning" ? "bg-amber-100 text-amber-900" : "bg-brand-50 text-brand-900"
              }`}
            >
              {billing.text}
              <Link href="/suscripcion" className="underline underline-offset-2">
                Ver suscripción
              </Link>
            </div>
          )
        }
        securityHref="/seguridad"
        onLogout={logout}
        notice={
          session.tenant.support_access && (
            <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-900">
              Acceso de soporte (auditado)
            </span>
          )
        }
      >
        {children}
      </AppShell>
    </TenantSessionContext.Provider>
  );
}
