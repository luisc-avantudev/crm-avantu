/**
 * Phase 9 (SaaS product): subscription, invoices, industry packs and the
 * guided onboarding. Types mirror the API (docs/billing.md, docs/industry-packs.md).
 */

export type SubscriptionStatus = "trialing" | "active" | "past_due" | "suspended" | "canceled";
export type InvoiceStatus = "open" | "paid" | "void";
export type BillingCycle = "monthly" | "yearly";

export type Subscription = {
  plan: string;
  plan_label: string;
  status: SubscriptionStatus;
  billing_cycle: BillingCycle;
  price: number;
  currency: string;
  trial_ends_at: string | null;
  current_period_start: string | null;
  current_period_end: string | null;
  past_due_since: string | null;
  suspends_on: string | null;
  suspended_at: string | null;
  gateway: string;
  payment_instructions: string | null;
  billing_name: string | null;
  billing_email: string | null;
  billing_tax_id: string | null;
};

export type Invoice = {
  id: number;
  number: string;
  plan: string;
  period_start: string;
  period_end: string;
  amount: number;
  currency: string;
  status: InvoiceStatus;
  overdue: boolean;
  due_on: string;
  paid_at: string | null;
  payment_method: string | null;
  gateway_ref: string | null;
  notes: string | null;
  checkout_url: string | null;
};

export type Billing = { subscription: Subscription; invoices: Invoice[]; balance_due?: number };

export type PackSummary = {
  key: string;
  name: string;
  description: string;
  requires_modules: string[];
  optional_modules: string[];
  recommended_plan: string;
  highlights: string[];
  counts: Record<string, number>;
};

export type OnboardingStep = {
  key: string;
  title: string;
  description: string;
  href: string | null;
  done: boolean;
  skipped: boolean;
};

export type Onboarding = {
  steps: OnboardingStep[];
  done: number;
  total: number;
  percent: number;
  completed: boolean;
  completed_at: string | null;
  started_at: string;
  minutes_to_complete: number | null;
  industry_pack: string | null;
  available_packs: PackSummary[];
};

export type PlanCatalogEntry = {
  key: string;
  label: string;
  modules: string[];
  limits: Record<string, number | null>;
  prices: Record<string, number>;
};

export const SUBSCRIPTION_STATUS_LABELS: Record<SubscriptionStatus, string> = {
  trialing: "En prueba",
  active: "Al día",
  past_due: "En mora",
  suspended: "Suspendida",
  canceled: "Cancelada",
};

export const SUBSCRIPTION_STATUS_TONES: Record<SubscriptionStatus, string> = {
  trialing: "bg-sky-50 text-sky-800",
  active: "bg-emerald-50 text-emerald-700",
  past_due: "bg-amber-50 text-amber-800",
  suspended: "bg-red-50 text-red-700",
  canceled: "bg-slate-100 text-slate-600",
};

export const INVOICE_STATUS_LABELS: Record<InvoiceStatus, string> = { open: "Pendiente", paid: "Pagada", void: "Anulada" };

export const CYCLE_LABELS: Record<BillingCycle, string> = { monthly: "Mensual", yearly: "Anual" };

export const MODULE_LABELS: Record<string, string> = { b2c: "B2C", b2b: "B2B", analytics: "Analítica", mascotas: "Mascotas", loyalty: "Puntos" };

/** Label and tone of an invoice, where an open invoice past its due date shows as overdue. */
export function invoiceBadge(invoice: Pick<Invoice, "status" | "overdue">): { label: string; tone: string } {
  if (invoice.status === "open" && invoice.overdue) return { label: "Vencida", tone: "bg-red-50 text-red-700" };
  if (invoice.status === "open") return { label: "Pendiente", tone: "bg-amber-50 text-amber-800" };
  if (invoice.status === "paid") return { label: "Pagada", tone: "bg-emerald-50 text-emerald-700" };
  return { label: "Anulada", tone: "bg-slate-100 text-slate-600" };
}

/** A date-only value (2027-01-25) read at noon UTC, so no time zone moves it to another day. */
export function calendarDate(value: string): string {
  return /^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T12:00:00Z` : value;
}

/** Whole days from `now` until `date` (negative when it already passed). */
export function daysUntil(date: string | Date, now: Date = new Date()): number {
  const target = typeof date === "string" ? new Date(calendarDate(date)) : date;
  return Math.ceil((target.getTime() - now.getTime()) / 86_400_000);
}

export type BillingNotice = { tone: "info" | "warning" | "danger"; text: string };

/**
 * The banner the shell shows to administrators: trial about to end, a past
 * due subscription and when it will be suspended. Null when nothing to say.
 */
export function billingNotice(
  billing: { status: string; trial_ends_at: string | null; suspends_on: string | null } | null | undefined,
  now: Date = new Date(),
): BillingNotice | null {
  if (!billing) return null;
  if (billing.status === "past_due") {
    const days = billing.suspends_on ? daysUntil(billing.suspends_on, now) : null;
    return {
      tone: "danger",
      text:
        days !== null && days > 0
          ? `Tu suscripción tiene un pago vencido. La cuenta se suspende ${days === 1 ? "mañana" : `en ${days} días`} si no se registra el pago.`
          : "Tu suscripción tiene un pago vencido. La cuenta se suspenderá si no se registra el pago.",
    };
  }
  if (billing.status === "trialing" && billing.trial_ends_at) {
    const days = daysUntil(billing.trial_ends_at, now);
    if (days <= 7) {
      return {
        tone: "warning",
        text: days > 0 ? `Tu prueba gratis termina en ${days} ${days === 1 ? "día" : "días"}.` : "Tu prueba gratis terminó.",
      };
    }
  }
  return null;
}

/** Plans whose modules cover everything the pack requires. */
export function plansForPack(pack: Pick<PackSummary, "requires_modules">, plans: PlanCatalogEntry[]): string[] {
  return plans.filter((plan) => pack.requires_modules.every((module) => plan.modules.includes(module))).map((plan) => plan.key);
}

/** "3 campos · 1 objeto · 6 segmentos…": what a pack creates, skipping empty sections. */
export function packContents(counts: Record<string, number>): string {
  const labels: [string, string, string][] = [
    ["account_fields", "campo", "campos"],
    ["custom_objects", "objeto", "objetos"],
    ["price_lists", "lista de precio", "listas de precio"],
    ["pipelines", "pipeline", "pipelines"],
    ["segments", "segmento", "segmentos"],
    ["templates", "plantilla", "plantillas"],
    ["journeys", "journey", "journeys"],
    ["cross_sell_rules", "regla de venta cruzada", "reglas de venta cruzada"],
  ];
  return labels
    .filter(([key]) => (counts[key] ?? 0) > 0)
    .map(([key, one, many]) => `${counts[key]} ${counts[key] === 1 ? one : many}`)
    .join(" · ");
}
