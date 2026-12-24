"use client";

import { useTenantSession } from "@/components/session";
import { type CampaignTracking, type Metric, missingReason, origins, type TrackingTotals } from "@/lib/emailTracking";
import { formatDateTime } from "@/lib/format";

const number = (value: number) => value.toLocaleString("es-CO");
const percent = (part: number, whole: number) =>
  `${((part / whole) * 100).toLocaleString("es-CO", { maximumFractionDigits: 1 })} %`;

const OTHERS: { key: "unsubscribed" | "bounced" | "spam"; label: string }[] = [
  { key: "unsubscribed", label: "Se dieron de baja" },
  { key: "bounced", label: "Rebotaron" },
  { key: "spam", label: "Marcaron como spam" },
];

/**
 * Opens and clicks of an email campaign as Bridge measured them, with the
 * automatic signals apart from the likely human ones. What Bridge did not
 * measure says why instead of showing a zero.
 */
export function EmailTrackingResults({ tracking }: { tracking: CampaignTracking }) {
  const { tenant } = useTenantSession();
  const { policy, totals } = tracking;

  return (
    <section className="space-y-4 rounded-xl border border-line p-4">
      <div>
        <h3 className="text-sm font-semibold text-ink">Aperturas y clics</h3>
        <p className="text-xs text-muted">
          Una apertura es una estimación, no una prueba de lectura: algunos buzones abren los correos y revisan los enlaces solos.
        </p>
      </div>
      <div className="grid gap-5 lg:grid-cols-2">
        <MetricBlock title="Aperturas" metric="opens" tracking={tracking} />
        <MetricBlock title="Clics" metric="clicks" tracking={tracking} />
      </div>
      {totals && (
        <dl className="grid gap-3 border-t border-line pt-4 sm:grid-cols-3">
          {OTHERS.map(({ key, label }) => (
            <div key={key}>
              <dt className="text-xs text-muted">{label}</dt>
              <dd className="text-ink">{totals[key] === null ? "Sin dato" : number(totals[key])}</dd>
              {key === "bounced" && <BounceDetail totals={totals} />}
            </div>
          ))}
        </dl>
      )}
      {(policy || totals?.last_sync_at) && (
        <p className="text-xs text-muted">
          {policy && (policy.opens || policy.clicks) && `Se mide durante ${policy.window_days} días después del envío. `}
          {totals?.last_sync_at && `Último dato de Bridge: ${formatDateTime(totals.last_sync_at, tenant)}`}
        </p>
      )}
    </section>
  );
}

function BounceDetail({ totals }: { totals: TrackingTotals }) {
  const parts = [
    totals.permanent_bounces !== null && `permanentes ${number(totals.permanent_bounces)}`,
    totals.temporary_bounces !== null && `temporales ${number(totals.temporary_bounces)}`,
  ].filter(Boolean);
  return parts.length > 0 ? <dd className="text-xs text-muted">Avisos: {parts.join(", ")}</dd> : null;
}

function MetricBlock({ title, metric, tracking }: { title: string; metric: Metric; tracking: CampaignTracking }) {
  const reason = missingReason(tracking, metric);
  const totals = tracking.totals;
  if (reason !== null || totals === null) {
    return (
      <div>
        <p className="text-xs text-muted">{title}</p>
        <p className="font-serif text-2xl text-ink">Sin dato</p>
        <p className="mt-1 text-xs text-muted">{reason}</p>
      </div>
    );
  }
  const people = totals[`unique_${metric}`];
  const total = totals[metric];
  const base = totals.tracked_sends;
  const parts = origins(totals, metric);
  const max = Math.max(1, total ?? 0, ...parts.map((part) => part.total));

  return (
    <div className="space-y-3">
      <div>
        <p className="text-xs text-muted">{metric === "opens" ? "Personas con apertura" : "Personas con clic"}</p>
        <p className="font-serif text-2xl text-ink">
          {people === null ? "Sin dato" : number(people)}
          {people !== null && base !== null && base > 0 && (
            <span className="ml-2 text-sm text-muted">
              {percent(people, base)} de {number(base)} correos medidos
            </span>
          )}
        </p>
        {total !== null && (
          <p className="text-xs text-muted">
            {number(total)} {title.toLowerCase()} en total, contando repeticiones y señales automáticas
          </p>
        )}
      </div>
      {(total ?? 0) > 0 && parts.length > 0 && (
        <ul className="space-y-3">
          {parts.map((part) => (
            <li key={part.label}>
              <div className="mb-1 flex items-baseline justify-between gap-3 text-sm text-ink">
                <span>{part.label}</span>
                <span>{number(part.total)}</span>
              </div>
              <div className="h-2 rounded-full bg-canvas">
                <div
                  className={`h-2 rounded-full ${part.label === "Probablemente humanos" ? "bg-brand-500" : "bg-slate-400"}`}
                  style={{ width: `${Math.max(part.total > 0 ? 1 : 0, (part.total / max) * 100)}%` }}
                />
              </div>
              <p className="mt-1 text-xs text-muted">{part.help}</p>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
