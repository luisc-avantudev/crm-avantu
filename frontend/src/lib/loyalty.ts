/** Loyalty points: shapes of the API and small rules shared by the screens. See docs/puntos.md. */
export type MovementType = "earn" | "redeem" | "adjust";

export type Movement = {
  id: number;
  account_id: number;
  account_name?: string | null;
  type: MovementType;
  points: number;
  source: string;
  invoice_number: string | null;
  purchase_amount: string | null;
  reward_name: string | null;
  actor?: string | null;
  note: string | null;
  occurred_at: string;
};

export type Reward = { id: number; name: string; points: number; value: string | null; product_code: string | null; is_active: boolean };

export type PointsRule = { amount_per_point: number; min_redeem_points: number };

export type LoyaltySettings = PointsRule & { webhook_url: string; webhook_token: string | null };

export type LoyaltyEvent = {
  id: number;
  invoice_number: string | null;
  status: string;
  detail: string | null;
  can_retry: boolean;
  payload: string;
  received_at: string;
  movements?: Movement[];
};

export type Page<T> = { data: T[]; meta: { current_page: number; last_page: number; total: number } };

export const MOVEMENT_LABELS: Record<MovementType, string> = { earn: "Acumulación", redeem: "Redención", adjust: "Corrección" };

export const MOVEMENT_TONES: Record<MovementType, string> = {
  earn: "bg-emerald-50 text-emerald-700",
  redeem: "bg-brand-50 text-brand-700",
  adjust: "bg-amber-50 text-amber-800",
};

export const EVENT_STATUS: Record<string, { label: string; className: string }> = {
  received: { label: "Recibido", className: "bg-slate-100 text-slate-600" },
  processed: { label: "Registrado", className: "bg-emerald-50 text-emerald-700" },
  duplicate: { label: "Repetido", className: "bg-slate-100 text-slate-600" },
  unmatched: { label: "Sin cliente", className: "bg-amber-50 text-amber-800" },
  ignored: { label: "Sin puntos", className: "bg-slate-100 text-slate-600" },
  review: { label: "Por revisar", className: "bg-amber-50 text-amber-800" },
  failed: { label: "Falló", className: "bg-red-50 text-red-700" },
};

/** Whole points a purchase earns: 83,000 at one per 5,000 is 16. Same rounding as the API. */
export function pointsFor(amount: number, amountPerPoint: number): number {
  if (!(amount > 0) || !(amountPerPoint > 0)) return 0;
  return Math.floor(Number((amount / amountPerPoint).toFixed(6)));
}

/** "+16" / "-30": the sign tells what the movement did to the balance. */
export function signedPoints(points: number, locale: string): string {
  return new Intl.NumberFormat(locale, { signDisplay: "exceptZero" }).format(points);
}

/** Where a movement comes from, for the history: the invoice, the reward and the note. */
export function movementDetail(movement: Movement): string {
  return [movement.reward_name, movement.invoice_number && `Factura ${movement.invoice_number}`, movement.note].filter(Boolean).join(" · ");
}

/** The stored body, indented when it is JSON. */
export function prettyPayload(payload: string): string {
  try {
    return JSON.stringify(JSON.parse(payload), null, 2);
  } catch {
    return payload;
  }
}

/** The webhook address with the token in it, for systems that only take a URL. */
export function webhookUrlWithToken(settings: Pick<LoyaltySettings, "webhook_url" | "webhook_token">): string {
  return settings.webhook_token ? `${settings.webhook_url}?token=${encodeURIComponent(settings.webhook_token)}` : settings.webhook_url;
}
