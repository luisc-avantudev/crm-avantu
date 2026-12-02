"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { type ReactNode, useCallback, useEffect, useMemo, useState } from "react";

import { api, ApiError, currentTenantSlug, tenantParams, tokenStore, unwrap } from "@/lib/api/client";
import { TENANT_NAV, visibleNavItems } from "@/lib/navigation";
import { isAdminHost, rootDomain } from "@/lib/tenant";

import { type CurrentTenant, type Me, TenantSessionContext } from "./session";
import styles from "./shell.module.css";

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
  const pathname = usePathname();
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
    return <p className={styles.center}>Cargando…</p>;
  }

  if (state.status === "no-tenant") {
    return <p className={styles.center}>Abre el CRM desde el subdominio de tu empresa.</p>;
  }

  if (state.status === "error" || session === null) {
    return (
      <div className={styles.center}>
        <p>{state.status === "error" ? state.message : ""}</p>
        <button type="button" onClick={() => void logout()}>
          Salir
        </button>
      </div>
    );
  }

  const nav = visibleNavItems(TENANT_NAV, session.tenant);

  return (
    <TenantSessionContext.Provider value={session}>
      <div className={styles.shell}>
        <aside className={styles.sidebar}>
          <div className={styles.brand}>{session.tenant.name}</div>
          <nav>
            <ul className={styles.nav}>
              {nav.map((item) => (
                <li key={item.href}>
                  <Link href={item.href} className={pathname === item.href ? styles.active : undefined}>
                    {item.label}
                  </Link>
                </li>
              ))}
            </ul>
          </nav>
        </aside>
        <div className={styles.main}>
          <header className={styles.header}>
            {session.tenant.support_access && <span className={styles.badge}>Acceso de soporte (auditado)</span>}
            <span className={styles.user}>{session.me.name}</span>
            <button type="button" onClick={() => void logout()}>
              Salir
            </button>
          </header>
          <main className={styles.content}>{children}</main>
        </div>
      </div>
    </TenantSessionContext.Provider>
  );
}
