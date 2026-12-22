"use client";

import { createContext, type ReactNode, useCallback, useContext, useEffect, useLayoutEffect, useMemo, useState } from "react";

import { apiBaseUrl, currentTenantSlug } from "@/lib/api/client";
import { type Branding, brandPalette, isHexColor, NO_BRANDING } from "@/lib/branding";

const CACHE_PREFIX = "crm.branding:";

type BrandingState = {
  color: string | null;
  /** Address of the company's logo, or null to show the product's. */
  logoUrl: string | null;
  /** Shows a look just saved, without asking the API again. */
  update: (branding: Branding) => void;
};

const BrandingContext = createContext<BrandingState>({ color: null, logoUrl: null, update: () => undefined });

export function useBranding(): BrandingState {
  return useContext(BrandingContext);
}

/**
 * The company's look (color and logo) for every page of its front, the login
 * and the public forms included. Colors are applied by replacing the `brand`
 * and `accent` tokens of globals.css on the page. The last look is kept in
 * the browser, so it shows from the first paint. See docs/personalizacion.md.
 */
export function BrandingProvider({ children }: { children: ReactNode }) {
  // Mounts only in the browser (inside CustomDomainGate), so the host and the storage are available.
  const [slug] = useState(currentTenantSlug);
  const [branding, setBranding] = useState<Branding>(() => readCache(slug));

  const update = useCallback(
    (next: Branding) => {
      setBranding(next);
      writeCache(slug, next);
    },
    [slug],
  );

  useEffect(() => {
    if (slug === null) return;
    let cancelled = false;
    fetch(`${apiBaseUrl()}/tenant-branding/${slug}`, { headers: { Accept: "application/json" } })
      .then(async (response) => {
        if (!response.ok) return;
        const body = (await response.json()) as { data: Branding };
        if (!cancelled) update(body.data);
      })
      .catch(() => undefined); // The page works the same with the last known look.
    return () => {
      cancelled = true;
    };
  }, [slug, update]);

  useLayoutEffect(() => {
    if (branding.color === null || !isHexColor(branding.color)) return;
    const root = document.documentElement;
    const palette = Object.entries(brandPalette(branding.color));
    palette.forEach(([token, value]) => root.style.setProperty(token, value));
    return () => palette.forEach(([token]) => root.style.removeProperty(token));
  }, [branding.color]);

  const value = useMemo(
    () => ({
      color: branding.color,
      logoUrl: branding.logo_path === null ? null : `${apiBaseUrl()}${branding.logo_path}`,
      update,
    }),
    [branding, update],
  );

  return <BrandingContext.Provider value={value}>{children}</BrandingContext.Provider>;
}

function readCache(slug: string | null): Branding {
  try {
    const saved = slug === null ? null : window.localStorage.getItem(CACHE_PREFIX + slug);
    return saved === null ? NO_BRANDING : { ...NO_BRANDING, ...(JSON.parse(saved) as Partial<Branding>) };
  } catch {
    return NO_BRANDING;
  }
}

function writeCache(slug: string | null, branding: Branding): void {
  try {
    if (slug !== null) window.localStorage.setItem(CACHE_PREFIX + slug, JSON.stringify(branding));
  } catch {
    // Storage may be blocked: the look then arrives with the API's answer.
  }
}
