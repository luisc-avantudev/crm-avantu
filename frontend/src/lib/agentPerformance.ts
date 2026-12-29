/** Report of WhatsApp conversations by agent (GET /conversations/performance). */
export type PerformanceValues = {
  conversations: number;
  messages: number;
  replies: number;
  median_reply_seconds: number | null;
  late_replies: number;
  resolved: number;
  /** Situation now, whatever the period. */
  open: number;
  waiting: number;
  oldest_waiting_at: string | null;
};

/** Without id: unassigned conversations and messages the CRM cannot attribute (sent from the phone). */
export type AgentRow = PerformanceValues & { id: number | null; name: string | null };

export const PERFORMANCE_PERIODS = [
  { value: "today", label: "Hoy" },
  { value: "yesterday", label: "Ayer" },
  { value: "7", label: "Últimos 7 días" },
  { value: "30", label: "Últimos 30 días" },
  { value: "month", label: "Este mes" },
  { value: "last_month", label: "Mes pasado" },
] as const;

export type PerformancePeriod = (typeof PERFORMANCE_PERIODS)[number]["value"];

/** First and last day (YYYY-MM-DD) of a period, in the company's time zone. */
export function periodDays(period: PerformancePeriod, now: Date, timezone: string): { from: string; to: string } {
  const [year, month, day] = new Intl.DateTimeFormat("en-CA", { year: "numeric", month: "2-digit", day: "2-digit", timeZone: timezone })
    .format(now)
    .split("-")
    .map(Number) as [number, number, number];
  const key = (monthIndex: number, dayOfMonth: number) => new Date(Date.UTC(year, monthIndex, dayOfMonth)).toISOString().slice(0, 10);
  const today = key(month - 1, day);
  switch (period) {
    case "today":
      return { from: today, to: today };
    case "yesterday":
      return { from: key(month - 1, day - 1), to: key(month - 1, day - 1) };
    case "month":
      return { from: key(month - 1, 1), to: today };
    case "last_month":
      return { from: key(month - 2, 1), to: key(month - 1, 0) };
    default:
      return { from: key(month - 1, day - Number(period) + 1), to: today };
  }
}

/** "45 s", "12 min", "3 h 5 min" or "2 d 4 h". */
export function durationLabel(seconds: number | null): string {
  if (seconds === null) return "—";
  if (seconds < 60) return `${Math.max(0, Math.round(seconds))} s`;
  const minutes = Math.round(seconds / 60);
  if (minutes < 60) return `${minutes} min`;
  const [hours, restMinutes] = [Math.floor(minutes / 60), minutes % 60];
  if (hours < 24) return restMinutes ? `${hours} h ${restMinutes} min` : `${hours} h`;
  const [days, restHours] = [Math.floor(hours / 24), hours % 24];
  return restHours ? `${days} d ${restHours} h` : `${days} d`;
}

export function waitingLabel(since: string | null, now: Date): string {
  return since === null ? "" : durationLabel(Math.max(0, (now.getTime() - new Date(since).getTime()) / 1000));
}
