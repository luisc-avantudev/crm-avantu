import Link from "next/link";
import type { ReactNode } from "react";

/** A figure on the superadmin pages, optionally linking to its detail. */
export function StatCard({ label, value, caption, loading, href }: { label: string; value: ReactNode; caption: string; loading: boolean; href?: string }) {
  const body = (
    <>
      <p className="text-xs font-medium text-muted">{label}</p>
      {loading ? (
        <div className="mt-3 mb-1 h-7 w-12 animate-pulse rounded bg-brand-100/70" />
      ) : (
        <p className="mt-2 font-display text-[1.75rem] leading-tight font-semibold">{value}</p>
      )}
      <p className="mt-1.5 text-xs text-muted">{loading ? " " : caption}</p>
    </>
  );

  return href ? (
    <Link href={href} className="card block p-5 transition hover:border-brand-200 hover:shadow-md">
      {body}
    </Link>
  ) : (
    <div className="card p-5">{body}</div>
  );
}
