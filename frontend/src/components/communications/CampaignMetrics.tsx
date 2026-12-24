"use client";

import { useEffect, useRef, useState } from "react";

import { EmailTrackingResults } from "@/components/communications/EmailTrackingResults";
import { useTenantSession } from "@/components/session";
import { Notice } from "@/components/ui/PageHeader";
import { errorMessage, requestApi } from "@/lib/api/client";
import { type CampaignTracking, missingReason } from "@/lib/emailTracking";

export type CampaignMetricsData = {
  funnel: { recipients: number; sent: number; delivered: number; read: number; clicked: number; replied: number; failed: number };
  reach: { accounts: number; reached: number; read: number };
  timeline: { unit: "hour" | "day"; timezone: string; buckets: { at: string; delivered: number; read: number }[] };
  failures: { reason: string; total: number }[];
};
type Payload = {
  delivery: { by_status: { status: string; label: string; total: number }[] };
  metrics: CampaignMetricsData | null;
  tracking: CampaignTracking | null;
  recipients_synced_at: string | null;
};

/** Series colours of the timeline (validated pair: blue and aqua, readable with colour-vision deficiencies). */
const DELIVERED_COLOR = "#257de0";
const READ_COLOR = "#00b894";

const number = (value: number) => value.toLocaleString("es-CO");
const share = (part: number, whole: number) =>
  whole > 0 ? `${((part / whole) * 100).toLocaleString("es-CO", { maximumFractionDigits: 1 })} %` : "—";

/**
 * What a sent campaign reached, drawn from the statuses Bridge reported: tiles
 * with reach and rates, the funnel from recipients to read messages, how
 * deliveries and reads came in over time, where each message ended up and why
 * the failed ones failed. Reads exist only where the channel reports them:
 * WhatsApp read receipts (a minimum: people can turn them off) and the email
 * opens that Bridge measures, whose detail is in EmailTrackingResults.
 */
export function CampaignMetrics({
  id,
  channel,
  sentAt,
  synced,
}: {
  id: number;
  channel: "whatsapp" | "email" | "sms";
  sentAt: string;
  synced: number;
}) {
  const { tenant } = useTenantSession();
  const [data, setData] = useState<Payload | null>(null);
  const [error, setError] = useState("");

  useEffect(() => {
    let cancelled = false;
    requestApi<{ data: Payload }>(`/communications/campaigns/${id}/results`)
      .then((value) => {
        if (!cancelled) {
          setData(value.data);
          setError("");
        }
      })
      .catch((caught) => !cancelled && setError(errorMessage(caught, "No se pudieron calcular las métricas.")));
    return () => {
      cancelled = true;
    };
  }, [id, synced]);

  if (error) return <Notice tone="error">{error}</Notice>;
  if (!data) return <p className="text-sm text-muted">Calculando métricas…</p>;
  const metrics = data.metrics;
  if (!metrics) return <Notice>La campaña todavía no se ha enviado: las métricas aparecen después del envío.</Notice>;

  const { funnel, reach } = metrics;
  const readName = channel === "email" ? "Abiertos" : "Leídos";
  // SMS has no read receipts; an email may go out without measuring opens.
  const tracksReads = channel !== "sms";
  const tracking = data.tracking;
  const noOpens = tracking ? missingReason(tracking, "opens") : null;
  const readsPending = noOpens !== null && funnel.read === 0;
  const readBase = tracking?.totals?.tracked_sends ?? funnel.delivered;
  // SMTP servers accept the email without confirming that it arrived.
  const unconfirmed = channel === "email" && funnel.delivered === 0 && funnel.sent > 0;
  const steps = [
    { label: "Destinatarios", value: funnel.recipients, help: "Personas a las que iba la campaña" },
    { label: "Enviados", value: funnel.sent, help: "Mensajes que Bridge entregó al proveedor" },
    ...(unconfirmed ? [] : [{ label: "Entregados", value: funnel.delivered, help: "Llegaron al teléfono o al buzón" }]),
    ...(tracksReads && !readsPending
      ? [
          {
            label: readName,
            value: funnel.read,
            help: channel === "email" ? "Abrieron el correo" : "Con confirmación de lectura",
          },
        ]
      : []),
    ...(funnel.clicked > 0
      ? [{ label: "Clic o respuesta", value: funnel.clicked, help: "Abrieron un enlace o respondieron" }]
      : []),
  ];

  return (
    <div className="space-y-5">
      <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Tile
          label="Alcance"
          value={unconfirmed ? "Sin dato" : number(reach.reached)}
          detail={
            unconfirmed
              ? `La campaña iba a ${number(reach.accounts)} cuentas`
              : `de ${number(reach.accounts)} cuentas (${share(reach.reached, reach.accounts)}) recibieron el mensaje`
          }
        />
        <Tile
          label="Tasa de entrega"
          value={unconfirmed ? "Sin dato" : share(funnel.delivered, funnel.sent)}
          detail={
            unconfirmed
              ? `${number(funnel.sent)} enviados; Bridge no ha confirmado entregas`
              : `${number(funnel.delivered)} entregados de ${number(funnel.sent)} enviados`
          }
        />
        <Tile
          label={`Tasa de ${channel === "email" ? "apertura" : "lectura"}`}
          value={!tracksReads ? "No aplica" : readsPending ? "Sin dato" : share(funnel.read, readBase)}
          detail={
            !tracksReads
              ? "Los SMS no tienen confirmación de lectura."
              : readsPending
                ? noOpens
                : channel === "email"
                  ? `${number(funnel.read)} de ${number(readBase)} correos (estimado)`
                  : `${number(funnel.read)} de ${number(readBase)} entregados${channel === "whatsapp" ? " (mínimo real)" : ""}`
          }
        />
        <Tile
          label="Fallidos"
          value={number(funnel.failed)}
          detail={funnel.sent > 0 ? `${share(funnel.failed, funnel.sent)} de los enviados` : "Sin envíos todavía"}
        />
      </dl>

      {channel === "whatsapp" && (
        <p className="text-xs text-muted">
          WhatsApp solo avisa la lectura si la persona tiene activadas las confirmaciones de lectura: los leídos son un mínimo, la
          cifra real puede ser mayor.
        </p>
      )}
      {tracking && <EmailTrackingResults tracking={tracking} />}

      <div className="grid gap-5 lg:grid-cols-2">
        <Card title="Embudo del envío" description="Cuántos mensajes llegaron a cada paso, frente a los destinatarios.">
          <Funnel steps={steps} />
        </Card>
        <Card title="Dónde terminó cada mensaje" description="El último estado que Bridge informó por destinatario.">
          <StatusBars rows={data.delivery.by_status} total={funnel.recipients} />
        </Card>
      </div>

      <Card
        title={
          unconfirmed
            ? `${readName} en el tiempo`
            : `Entregas${tracksReads && !readsPending ? ` y ${readName.toLowerCase()}` : ""} en el tiempo`
        }
        description={`Acumulado desde el envío, por ${metrics.timeline.unit === "hour" ? "hora" : "día"} (hora de ${tenant.timezone}).`}
      >
        <Timeline
          timeline={metrics.timeline}
          showReads={tracksReads && !readsPending}
          readName={readName}
          sentAt={sentAt}
          timezone={tenant.timezone}
        />
      </Card>

      {metrics.failures.length > 0 && (
        <Card title="Motivos de falla" description="Los más comunes entre los mensajes que no llegaron.">
          <table className="table">
            <thead>
              <tr>
                <th>Motivo</th>
                <th className="text-right">Mensajes</th>
              </tr>
            </thead>
            <tbody>
              {metrics.failures.map((row) => (
                <tr key={row.reason}>
                  <td>{row.reason}</td>
                  <td className="text-right">{number(row.total)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </Card>
      )}
    </div>
  );
}

function Tile({ label, value, detail }: { label: string; value: string; detail: string }) {
  return (
    <div className="rounded-xl border border-line p-4">
      <dt className="text-xs text-muted">{label}</dt>
      <dd className="font-serif text-2xl text-ink">{value}</dd>
      <dd className="mt-1 text-xs text-muted">{detail}</dd>
    </div>
  );
}

function Card({ title, description, children }: { title: string; description: string; children: React.ReactNode }) {
  return (
    <section className="rounded-xl border border-line p-4">
      <h3 className="text-sm font-semibold text-ink">{title}</h3>
      <p className="mb-4 text-xs text-muted">{description}</p>
      {children}
    </section>
  );
}

/** Horizontal bars, one per step, as long as its share of the recipients. */
function Funnel({ steps }: { steps: { label: string; value: number; help: string }[] }) {
  const max = Math.max(1, steps[0]?.value ?? 1);
  return (
    <ul className="space-y-3">
      {steps.map((step) => (
        <li key={step.label} title={step.help}>
          <div className="mb-1 flex items-baseline justify-between gap-3 text-sm">
            <span className="text-ink">{step.label}</span>
            <span className="text-ink">
              {number(step.value)} <span className="text-xs text-muted">{share(step.value, max)}</span>
            </span>
          </div>
          <div className="h-3 rounded-full bg-canvas">
            <div
              className="h-3 rounded-full bg-brand-500"
              style={{ width: `${Math.max(step.value > 0 ? 1 : 0, (step.value / max) * 100)}%` }}
            />
          </div>
        </li>
      ))}
    </ul>
  );
}

const STATUS_BAR: Record<string, string> = {
  delivered: "bg-emerald-600",
  read: "bg-emerald-600",
  opened: "bg-emerald-600",
  clicked: "bg-emerald-600",
  replied: "bg-emerald-600",
  failed: "bg-red-600",
  undelivered: "bg-red-600",
  bounced: "bg-red-600",
  rejected: "bg-red-600",
};

/** Messages per final status, each bar named, so colour never carries the meaning alone. */
function StatusBars({ rows, total }: { rows: { status: string; label: string; total: number }[]; total: number }) {
  if (rows.length === 0) return <p className="text-sm text-muted">Bridge todavía no informa estados.</p>;
  const max = Math.max(1, ...rows.map((row) => row.total));
  return (
    <ul className="space-y-3">
      {rows.map((row) => (
        <li key={row.status}>
          <div className="mb-1 flex items-baseline justify-between gap-3 text-sm">
            <span className="text-ink">{row.label}</span>
            <span className="text-ink">
              {number(row.total)} <span className="text-xs text-muted">{share(row.total, total)}</span>
            </span>
          </div>
          <div className="h-3 rounded-full bg-canvas">
            <div
              className={`h-3 rounded-full ${STATUS_BAR[row.status] ?? "bg-slate-400"}`}
              style={{ width: `${Math.max(row.total > 0 ? 1 : 0, (row.total / max) * 100)}%` }}
            />
          </div>
        </li>
      ))}
    </ul>
  );
}

function useWidth<T extends HTMLElement>() {
  const ref = useRef<T>(null);
  const [width, setWidth] = useState(0);
  useEffect(() => {
    const node = ref.current;
    if (!node) return;
    const observer = new ResizeObserver(([entry]) => setWidth(entry.contentRect.width));
    observer.observe(node);
    return () => observer.disconnect();
  }, []);
  return [ref, width] as const;
}

/** Round axis maximum: 1, 2 or 5 times a power of ten. */
function niceMax(value: number) {
  if (value <= 4) return 4;
  const power = 10 ** Math.floor(Math.log10(value));
  const step = [1, 2, 5, 10].find((factor) => factor * power >= value / 4) ?? 10;
  return Math.ceil(value / (step * power)) * step * power;
}

/**
 * Cumulative deliveries and reads since the send: two 2px lines on one axis, a
 * crosshair with the values of the hovered hour or day, and the same numbers as
 * a table under "Ver tabla".
 */
function Timeline({
  timeline,
  showReads,
  readName,
  sentAt,
  timezone,
}: {
  timeline: CampaignMetricsData["timeline"];
  showReads: boolean;
  readName: string;
  sentAt: string;
  timezone: string;
}) {
  const [ref, width] = useWidth<HTMLDivElement>();
  const [hover, setHover] = useState<number | null>(null);
  const hourly = timeline.unit === "hour";
  const label = (iso: string, long = false) =>
    new Intl.DateTimeFormat("es-CO", {
      timeZone: timezone,
      ...(hourly
        ? long
          ? { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" }
          : { hour: "numeric", minute: "2-digit" }
        : { day: "numeric", month: "short" }),
    }).format(new Date(iso));

  const points = timeline.buckets.reduce<
    { at: string; delivered: number; read: number; totalDelivered: number; totalRead: number }[]
  >((list, bucket) => {
    const previous = list.at(-1);
    list.push({
      ...bucket,
      totalDelivered: (previous?.totalDelivered ?? 0) + bucket.delivered,
      totalRead: (previous?.totalRead ?? 0) + bucket.read,
    });
    return list;
  }, []);
  const delivered = points.at(-1)?.totalDelivered ?? 0;
  const read = points.at(-1)?.totalRead ?? 0;
  if (points.length === 0 || (delivered === 0 && read === 0)) {
    return (
      <p className="text-sm text-muted">
        Todavía no hay entregas{showReads ? ` ni ${readName.toLowerCase()}` : ""} con fecha desde el envío ({label(sentAt, true)}
        ). Pulsa Actualizar en unos minutos.
      </p>
    );
  }

  const height = 220;
  const pad = { top: 12, right: 16, bottom: 28, left: 48 };
  const plotWidth = Math.max(0, width - pad.left - pad.right);
  const plotHeight = height - pad.top - pad.bottom;
  const top = niceMax(Math.max(delivered, read));
  const x = (index: number) => pad.left + (points.length === 1 ? plotWidth / 2 : (index / (points.length - 1)) * plotWidth);
  const y = (value: number) => pad.top + plotHeight - (value / top) * plotHeight;
  const path = (key: "totalDelivered" | "totalRead") =>
    points.map((point, index) => `${index === 0 ? "M" : "L"}${x(index).toFixed(1)},${y(point[key]).toFixed(1)}`).join(" ");
  const ticks = [0, 1, 2, 3, 4].map((step) => (top / 4) * step);
  const labelEvery = Math.max(1, Math.ceil(points.length / Math.max(2, Math.floor(plotWidth / 90))));
  const active = hover !== null ? points[hover] : null;
  const series = [
    ...(delivered > 0 ? [{ name: "Entregados", color: DELIVERED_COLOR, key: "totalDelivered" as const }] : []),
    ...(showReads ? [{ name: readName, color: READ_COLOR, key: "totalRead" as const }] : []),
  ];

  return (
    <div className="space-y-3">
      {series.length > 1 && (
        <div className="flex flex-wrap gap-4 text-xs text-muted">
          {series.map((item) => (
            <span key={item.name} className="inline-flex items-center gap-1.5">
              <span className="inline-block h-0.5 w-4 rounded-full" style={{ background: item.color }} aria-hidden="true" />
              {item.name}
            </span>
          ))}
        </div>
      )}
      <div ref={ref} className="relative" style={{ height }}>
        {width > 0 && (
          <svg
            width={width}
            height={height}
            role="img"
            aria-label={`Entregados acumulados: ${number(delivered)}${showReads ? `, ${readName.toLowerCase()}: ${number(read)}` : ""}`}
            onMouseLeave={() => setHover(null)}
            onMouseMove={(event) => {
              const box = event.currentTarget.getBoundingClientRect();
              const ratio = (event.clientX - box.left - pad.left) / Math.max(1, plotWidth);
              setHover(Math.min(points.length - 1, Math.max(0, Math.round(ratio * (points.length - 1)))));
            }}
          >
            {ticks.map((tick) => (
              <g key={tick}>
                <line x1={pad.left} x2={width - pad.right} y1={y(tick)} y2={y(tick)} stroke="var(--color-line)" strokeWidth={1} />
                <text x={pad.left - 8} y={y(tick)} dy="0.32em" textAnchor="end" fontSize={11} fill="var(--color-muted)">
                  {number(Math.round(tick))}
                </text>
              </g>
            ))}
            {points.map(
              (point, index) =>
                index % labelEvery === 0 && (
                  <text
                    key={point.at}
                    x={x(index)}
                    y={height - 8}
                    textAnchor={
                      points.length === 1
                        ? "middle"
                        : index === 0
                          ? "start"
                          : index + labelEvery > points.length - 1 && index > 0
                            ? "end"
                            : "middle"
                    }
                    fontSize={11}
                    fill="var(--color-muted)"
                  >
                    {label(point.at)}
                  </text>
                ),
            )}
            {active && hover !== null && (
              <line
                x1={x(hover)}
                x2={x(hover)}
                y1={pad.top}
                y2={pad.top + plotHeight}
                stroke="var(--color-muted)"
                strokeWidth={1}
              />
            )}
            {series.map((item) => (
              <g key={item.name}>
                <path d={path(item.key)} fill="none" stroke={item.color} strokeWidth={2} strokeLinejoin="round" />
                {(points.length <= 2 || hover !== null) &&
                  points.map(
                    (point, index) =>
                      (points.length <= 2 || index === hover) && (
                        <circle
                          key={point.at}
                          cx={x(index)}
                          cy={y(point[item.key])}
                          r={4}
                          fill={item.color}
                          stroke="white"
                          strokeWidth={2}
                        />
                      ),
                  )}
              </g>
            ))}
          </svg>
        )}
        {active && hover !== null && (
          <div
            className="pointer-events-none absolute top-2 z-10 min-w-44 rounded-lg border border-line bg-white px-3 py-2 text-xs shadow-lg"
            style={x(hover) > width / 2 ? { right: width - x(hover) + 12 } : { left: x(hover) + 12 }}
          >
            <p className="mb-1 font-medium text-ink">{label(active.at, true)}</p>
            <p className="flex items-center gap-1.5 text-ink">
              <span className="inline-block size-2 rounded-full" style={{ background: DELIVERED_COLOR }} aria-hidden="true" />
              Entregados: {number(active.totalDelivered)}
              <span className="text-muted">(+{number(active.delivered)})</span>
            </p>
            {showReads && (
              <p className="flex items-center gap-1.5 text-ink">
                <span className="inline-block size-2 rounded-full" style={{ background: READ_COLOR }} aria-hidden="true" />
                {readName}: {number(active.totalRead)}
                <span className="text-muted">(+{number(active.read)})</span>
              </p>
            )}
          </div>
        )}
      </div>
      <details className="text-sm">
        <summary className="cursor-pointer text-brand-700">Ver tabla</summary>
        <div className="mt-2 max-h-64 overflow-auto">
          <table className="table">
            <thead>
              <tr>
                <th>{hourly ? "Hora" : "Día"}</th>
                <th className="text-right">Entregados</th>
                <th className="text-right">Acumulado</th>
                {showReads && <th className="text-right">{readName}</th>}
                {showReads && <th className="text-right">Acumulado</th>}
              </tr>
            </thead>
            <tbody>
              {points.map((point) => (
                <tr key={point.at}>
                  <td>{label(point.at, true)}</td>
                  <td className="text-right">{number(point.delivered)}</td>
                  <td className="text-right">{number(point.totalDelivered)}</td>
                  {showReads && <td className="text-right">{number(point.read)}</td>}
                  {showReads && <td className="text-right">{number(point.totalRead)}</td>}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </details>
    </div>
  );
}
