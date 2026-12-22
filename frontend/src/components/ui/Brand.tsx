"use client";

/* eslint-disable @next/next/no-img-element -- the logo comes from the API or from a local preview, not from this server. */

import { useBranding } from "@/components/BrandingProvider";
import { PRODUCT_NAME } from "@/lib/product";

/** Official Rayo CRM mark (a green speech bubble with a bolt), as on rayocrm.com. Same drawing as src/app/icon.svg. */
export function BrandMark({ className = "size-8" }: { className?: string }) {
  return (
    <svg viewBox="0 0 84 90" className={className} aria-hidden="true">
      <path
        d="M22 0 H62 C74.15 0 84 9.85 84 22 V56 C84 68.15 74.15 78 62 78 H26 L8 90 V68 C3.1 63.9 0 57.8 0 51 V22 C0 9.85 9.85 0 22 0 Z"
        fill="#10B981"
      />
      <polygon points="48,14 25,44 41,44 36,65 59,35 43,35" fill="#FFFFFF" />
    </svg>
  );
}

/** Product name as in the official logo: "CRM" in green. `onDark` picks the tones for the menu and the login. */
export function BrandName({ onDark = false, className = "text-xl" }: { onDark?: boolean; className?: string }) {
  const [first, ...rest] = PRODUCT_NAME.split(" ");
  return (
    <span className={`leading-none font-extrabold tracking-tight whitespace-nowrap ${onDark ? "text-white" : "text-ink"} ${className}`}>
      {first}
      <span className={onDark ? "text-emerald-400" : "text-emerald-600"}>{rest.join(" ")}</span>
    </span>
  );
}

/** A company's logo on a white tile, so dark and light logos both show on any menu color. */
export function CompanyLogo({ url, name = "", className = "h-11 max-w-36" }: { url: string; name?: string; className?: string }) {
  return (
    <span className={`inline-flex min-w-11 items-center justify-center overflow-hidden rounded-lg bg-white p-1 ${className}`}>
      <img src={url} alt={name} className="max-h-full max-w-full object-contain" />
    </span>
  );
}

/** The company's logo, or the product's mark when it has none: for light backgrounds. */
export function BrandTile() {
  const { logoUrl } = useBranding();
  return logoUrl ? (
    <CompanyLogo url={logoUrl} className="h-14 max-w-48 border border-line" />
  ) : (
    <BrandMark className="size-12 shrink-0" />
  );
}

/** Header of the menu. `logoUrl` is the company's logo; without one it shows the product's. */
export function Brand({ caption, compact = false, logoUrl = null }: { caption: string; compact?: boolean; logoUrl?: string | null }) {
  if (logoUrl) {
    return compact ? (
      <CompanyLogo url={logoUrl} name={caption} className="size-11" />
    ) : (
      <div className="flex min-w-0 items-center gap-3">
        <CompanyLogo url={logoUrl} className="h-11 max-w-32 shrink-0" />
        <span className="line-clamp-2 min-w-0 text-sm leading-tight font-semibold text-white">{caption}</span>
      </div>
    );
  }

  return (
    <div className="flex items-center gap-3">
      <BrandMark className="size-9 shrink-0" />
      {!compact && (
        <div className="min-w-0 leading-none">
          <BrandName onDark />
          <div className="mt-1 truncate text-[0.65rem] font-medium tracking-[0.3em] text-brand-200 uppercase">{caption}</div>
        </div>
      )}
    </div>
  );
}
