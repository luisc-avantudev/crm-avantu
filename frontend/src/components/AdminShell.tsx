"use client";

import { useRouter } from "next/navigation";
import { type ReactNode, useCallback, useEffect, useState } from "react";

import { api, tokenStore, unwrap } from "@/lib/api/client";
import { ADMIN_NAV, groupNavItems } from "@/lib/navigation";
import { isAdminHost, rootDomain } from "@/lib/tenant";
import { createHref } from "@/lib/useModalParam";

import { AdminSessionContext } from "./admin/data";
import type { Me } from "./session";
import { AppShell } from "./ui/AppShell";
import { ScreenMessage } from "./ui/ScreenMessage";

/**
 * Superadmin panel, served on admin.{root domain}.
 */
export function AdminShell({ children }: { children: ReactNode }) {
  const router = useRouter();
  const [me, setMe] = useState<Me | null>(null);
  const [message, setMessage] = useState<string | null>(null);

  const load = useCallback(async () => {
    if (!isAdminHost(window.location.host, rootDomain())) {
      setMessage("El panel de superadmin se abre desde el subdominio admin.");
      return;
    }

    if (!tokenStore.get()) {
      router.replace("/login");
      return;
    }

    try {
      const result = unwrap(await api.GET("/me"));
      if (!result.data.is_superadmin) {
        setMessage("Tu cuenta no es de superadministrador.");
        return;
      }
      setMe(result.data);
    } catch {
      router.replace("/login");
    }
  }, [router]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const logout = useCallback(async () => {
    await api.POST("/auth/logout").catch(() => undefined);
    tokenStore.clear();
    router.replace("/login");
  }, [router]);

  if (message) {
    return (
      <ScreenMessage
        action={
          <button type="button" className="btn-secondary" onClick={() => void logout()}>
            Salir
          </button>
        }
      >
        {message}
      </ScreenMessage>
    );
  }

  if (me === null) {
    return <ScreenMessage loading>Cargando…</ScreenMessage>;
  }

  return (
    <AppShell
      caption="Superadmin"
      sections={groupNavItems(ADMIN_NAV)}
      user={{ name: me.name, detail: "Superadministrador" }}
      createActions={[{ label: "Nueva empresa", href: createHref("/admin/empresas") }]}
      securityHref="/admin/seguridad"
      onLogout={logout}
    >
      <AdminSessionContext.Provider value={{ me, reload: load }}>{children}</AdminSessionContext.Provider>
    </AppShell>
  );
}
