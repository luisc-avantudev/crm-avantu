"use client";

import { type ReactNode, useEffect, useState } from "react";

import { apiBaseUrl, setCustomDomainSlug } from "@/lib/api/client";
import { isCustomDomainHost, rootDomain } from "@/lib/tenant";

import { BrandingProvider } from "./BrandingProvider";
import { ScreenMessage } from "./ui/ScreenMessage";

const CACHE_PREFIX = "crm.custom-domain:";

type State = "pending" | "resolving" | "ready" | "unknown" | "error";

/**
 * A company may open the CRM on its own domain (crm.laholandapets.com)
 * besides its subdomain. On such a host this asks the API, once per tab,
 * which company the domain belongs to before drawing any page, so every API
 * call carries that company in X-Tenant. On the platform's own hosts it
 * draws the page right away. See docs/dominio-propio.md.
 */
export function CustomDomainGate({ children }: { children: ReactNode }) {
  const [state, setState] = useState<State>("pending");

  useEffect(() => {
    const host = window.location.hostname.toLowerCase();
    if (!isCustomDomainHost(host, rootDomain())) {
      // The host is only known in the browser, after the first render.
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setState("ready");
      return;
    }

    const cached = readCache(host);
    if (cached) {
      setCustomDomainSlug(cached);
      setState("ready");
      return;
    }

    setState("resolving");
    let cancelled = false;
    fetch(`${apiBaseUrl()}/tenant-domains/${encodeURIComponent(host)}`, { headers: { Accept: "application/json" } })
      .then(async (response) => {
        if (cancelled) return;
        if (response.status === 404) {
          setState("unknown");
          return;
        }
        if (!response.ok) throw new Error(String(response.status));
        const body = (await response.json()) as { data: { slug: string } };
        writeCache(host, body.data.slug);
        setCustomDomainSlug(body.data.slug);
        setState("ready");
      })
      .catch(() => {
        if (!cancelled) setState("error");
      });

    return () => {
      cancelled = true;
    };
  }, []);

  if (state === "ready") return <BrandingProvider>{children}</BrandingProvider>;
  if (state === "pending") return null;
  if (state === "resolving") return <ScreenMessage loading>Cargando…</ScreenMessage>;
  if (state === "unknown") return <ScreenMessage>Este dominio no está asociado a ninguna empresa.</ScreenMessage>;

  return (
    <ScreenMessage
      action={
        <button type="button" className="btn-primary" onClick={() => window.location.reload()}>
          Reintentar
        </button>
      }
    >
      No pudimos conectar con el servidor.
    </ScreenMessage>
  );
}

function readCache(host: string): string | null {
  try {
    return window.sessionStorage.getItem(CACHE_PREFIX + host);
  } catch {
    return null;
  }
}

function writeCache(host: string, slug: string): void {
  try {
    window.sessionStorage.setItem(CACHE_PREFIX + host, slug);
  } catch {
    // Private mode: it asks again on the next load.
  }
}
