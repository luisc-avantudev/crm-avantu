import type { ReactNode } from "react";

/** Title row at the top of each screen. */
export function PageHeader({ title, description, actions }: { title: string; description?: ReactNode; actions?: ReactNode }) {
  return (
    <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 className="font-display text-3xl font-semibold tracking-tight text-ink">{title}</h1>
        {description && <p className="mt-1 text-sm text-muted">{description}</p>}
      </div>
      {actions && <div className="flex items-center gap-2">{actions}</div>}
    </div>
  );
}

/** White card with an optional titled header. */
export function Panel({
  title,
  description,
  actions,
  children,
  bodyClassName = "p-6",
  className = "",
  embedded = false,
}: {
  title?: string;
  description?: ReactNode;
  actions?: ReactNode;
  children: ReactNode;
  bodyClassName?: string;
  /** Extra classes for the card, e.g. `screen-fill` in a `screen-fit` screen. */
  className?: string;
  /** Inside another card (e.g. a tab of the account): no border, rounding or shadow of its own. */
  embedded?: boolean;
}) {
  return (
    <section className={`${embedded ? "" : "card"} overflow-hidden ${className}`.trim()}>
      {title && (
        <header className="flex flex-wrap items-center justify-between gap-3 border-b border-line px-6 py-4">
          <div>
            <h2 className="text-base font-semibold text-ink">{title}</h2>
            {description && <p className="mt-0.5 text-sm text-muted">{description}</p>}
          </div>
          {actions}
        </header>
      )}
      <div className={bodyClassName}>{children}</div>
    </section>
  );
}

/** Dashed placeholder used when a list or module has nothing to show yet. */
export function EmptyState({ icon, title, children }: { icon: ReactNode; title: string; children?: ReactNode }) {
  return (
    <div className="flex flex-col items-center rounded-xl border border-dashed border-line bg-gradient-to-b from-brand-50/60 to-white px-6 py-12 text-center">
      <div className="mb-4 flex size-14 items-center justify-center rounded-xl bg-brand-800 text-white shadow-sm">{icon}</div>
      <p className="font-semibold text-ink">{title}</p>
      {children && <p className="mt-1.5 max-w-sm text-sm text-muted">{children}</p>}
    </div>
  );
}

export function Notice({ tone = "info", children }: { tone?: "info" | "success" | "error"; children: ReactNode }) {
  const tones = {
    info: "border-brand-200 bg-brand-50 text-brand-900",
    success: "border-emerald-200 bg-emerald-50 text-emerald-800",
    error: "border-red-200 bg-red-50 text-red-800",
  };

  return (
    <p role={tone === "error" ? "alert" : "status"} className={`rounded-lg border px-4 py-3 text-sm ${tones[tone]}`}>
      {children}
    </p>
  );
}
