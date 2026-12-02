"use client";

import { useRouter } from "next/navigation";
import { type ReactNode, useCallback, useEffect, useState } from "react";

import { api, tokenStore, unwrap } from "@/lib/api/client";
import { isAdminHost, rootDomain } from "@/lib/tenant";

import type { Me } from "./session";
import styles from "./shell.module.css";
import { TwoFactorSettings } from "./TwoFactorSettings";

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

  async function logout() {
    await api.POST("/auth/logout").catch(() => undefined);
    tokenStore.clear();
    router.replace("/login");
  }

  if (message) {
    return (
      <div className={styles.center}>
        <p>{message}</p>
        <button type="button" onClick={() => void logout()}>
          Salir
        </button>
      </div>
    );
  }

  if (me === null) {
    return <p className={styles.center}>Cargando…</p>;
  }

  return (
    <div className={styles.shell}>
      <aside className={styles.sidebar}>
        <div className={styles.brand}>Superadmin</div>
        <ul className={styles.nav}>
          <li>
            <span className={styles.active}>Empresas</span>
          </li>
        </ul>
      </aside>
      <div className={styles.main}>
        <header className={styles.header}>
          <span className={styles.user}>{me.name}</span>
          <button type="button" onClick={() => void logout()}>
            Salir
          </button>
        </header>
        <main className={styles.content}>
          {children}
          <TwoFactorSettings enabled={me.two_factor_enabled} onChange={load} />
        </main>
      </div>
    </div>
  );
}
