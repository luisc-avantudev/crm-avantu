export type TrackingPolicy = { opens: boolean; clicks: boolean; window_days: number; revision: number };
export const TRACKING_WINDOWS = [7, 15, 30, 60, 90];

type Counter =
  | "tracked_sends"
  | "opens"
  | "unique_opens"
  | "automated_opens"
  | "unknown_opens"
  | "clicks"
  | "unique_clicks"
  | "automated_clicks"
  | "likely_human_clicks"
  | "unknown_clicks"
  | "unsubscribed"
  | "bounced"
  | "temporary_bounces"
  | "permanent_bounces"
  | "spam";
/** Bridge's totals: null means not measured or without coverage, never zero. */
export type TrackingTotals = Record<Counter, number | null> & { last_sync_at: string | null };
/** Tracking of a sent email campaign (`tracking` of its results); null in other channels. */
export type CampaignTracking = { measurable: boolean; policy: TrackingPolicy | null; totals: TrackingTotals | null };

export type Metric = "opens" | "clicks";
export type MetricState = "measured" | "plain_text" | "off" | "waiting" | "no_coverage";

/** Whether a metric has a number and, when it does not, why. */
export function metricState(tracking: CampaignTracking, metric: Metric): MetricState {
  const totals = tracking.totals;
  if (totals && (totals[metric] !== null || totals[`unique_${metric}`] !== null)) return "measured";
  if (!tracking.measurable) return "plain_text";
  if (tracking.policy?.[metric] === false) return "off";
  return totals ? "no_coverage" : "waiting";
}

const REASONS: Record<Exclude<MetricState, "measured">, string> = {
  plain_text: "Los correos en texto plano no se pueden medir: usa el diseño visual.",
  off: "Esta campaña salió sin esta medición.",
  waiting: "Bridge todavía no informa datos de esta campaña.",
  no_coverage: "Bridge no tiene datos de esta medición para esta campaña.",
};

/** Why there is no number for the metric, or null when there is one. */
export function missingReason(tracking: CampaignTracking, metric: Metric): string | null {
  const state = metricState(tracking, metric);
  return state === "measured" ? null : REASONS[state];
}

/** Where the opens or clicks came from. Parts Bridge did not classify (null) are left out. */
export function origins(totals: TrackingTotals, metric: Metric): { label: string; help: string; total: number }[] {
  const parts: { label: string; help: string; total: number | null }[] = [
    ...(metric === "clicks"
      ? [
          {
            label: "Probablemente humanos",
            help: "Parecen de una persona que abrió el enlace en su navegador.",
            total: totals.likely_human_clicks,
          },
        ]
      : []),
    {
      label: metric === "opens" ? "Posiblemente automáticas" : "Posiblemente automáticos",
      help: "Parecen de un filtro de seguridad o de una precarga del buzón.",
      total: totals[`automated_${metric}`],
    },
    {
      label: "Sin clasificar",
      help: "Bridge no tiene señales para saber si fue una persona.",
      total: totals[`unknown_${metric}`],
    },
  ];
  return parts.filter((part): part is { label: string; help: string; total: number } => part.total !== null);
}

/** What a campaign is about to measure, for the send confirmation. */
export function policySummary(policy: TrackingPolicy): string {
  if (!policy.opens && !policy.clicks) return "No se medirán aperturas ni clics.";
  const what = [policy.opens && "aperturas", policy.clicks && "clics"].filter(Boolean).join(" y ");
  return `Se medirán ${what} durante ${policy.window_days} días.`;
}
