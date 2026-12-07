/**
 * Helpers for the B2B sales screens (phase 8): labels, quote line math that
 * mirrors the backend (SaveQuote), report periods and board columns.
 */
import { currentMonth } from "./analytics";
import type { Option } from "./options";

export const LEAD_STATUSES: Option[] = [
  { value: "new", label: "Nuevo" },
  { value: "contacted", label: "Contactado" },
  { value: "qualified", label: "Calificado" },
  { value: "disqualified", label: "Descartado" },
  { value: "converted", label: "Convertido" },
];

export const LEAD_SOURCES: Option[] = [
  { value: "form", label: "Formulario web" },
  { value: "api", label: "API" },
  { value: "import", label: "Importación" },
  { value: "manual", label: "Manual" },
];

export const QUOTE_STATUSES: Option[] = [
  { value: "draft", label: "Borrador" },
  { value: "sent", label: "Enviada" },
  { value: "accepted", label: "Aceptada" },
  { value: "rejected", label: "Rechazada" },
  { value: "expired", label: "Vencida" },
];

export const OPPORTUNITY_SOURCES: Record<string, string> = {
  manual: "Manual",
  lead: "Desde lead",
  repurchase: "Recompra vencida",
  api: "API",
};

export const STAGE_KINDS: Option[] = [
  { value: "open", label: "Abierta" },
  { value: "won", label: "Ganada" },
  { value: "lost", label: "Perdida" },
];

export function labelOf(list: Option[], value: string | null | undefined): string {
  return list.find((item) => item.value === value)?.label ?? value ?? "";
}

/** Badge colors per status (Tailwind classes). */
export function statusTone(status: string): string {
  switch (status) {
    case "accepted":
    case "won":
    case "converted":
    case "qualified":
      return "bg-emerald-50 text-emerald-800 ring-emerald-200";
    case "rejected":
    case "lost":
    case "disqualified":
      return "bg-red-50 text-red-800 ring-red-200";
    case "expired":
      return "bg-amber-50 text-amber-800 ring-amber-200";
    case "sent":
    case "contacted":
      return "bg-brand-50 text-brand-900 ring-brand-200";
    default:
      return "bg-slate-100 text-slate-700 ring-slate-200";
  }
}

export type QuoteLineInput = { quantity: number; unit_price: number; discount_percent: number; tax_percent: number };
export type QuoteLineTotals = { subtotal: number; discount: number; tax: number; total: number };

const round2 = (value: number) => Math.round((value + Number.EPSILON) * 100) / 100;

/** Same math as the backend: discount over quantity × price, tax over what remains. */
export function quoteLineTotals(line: QuoteLineInput): QuoteLineTotals {
  const subtotal = round2(line.quantity * line.unit_price);
  const discount = round2((subtotal * line.discount_percent) / 100);
  const tax = round2(((subtotal - discount) * line.tax_percent) / 100);
  return { subtotal, discount, tax, total: round2(subtotal - discount + tax) };
}

export function quoteTotals(lines: QuoteLineInput[]): QuoteLineTotals {
  return lines.map(quoteLineTotals).reduce(
    (sum, line) => ({
      subtotal: round2(sum.subtotal + line.subtotal),
      discount: round2(sum.discount + line.discount),
      tax: round2(sum.tax + line.tax),
      total: round2(sum.total + line.total),
    }),
    { subtotal: 0, discount: 0, tax: 0, total: 0 },
  );
}

const pad = (value: number) => String(value).padStart(2, "0");

/** "YYYY-MM-DD" of a year, 0-based month (may overflow) and day; day 0 is the last day of the previous month. */
export function isoDate(year: number, month: number, day: number): string {
  const date = new Date(Date.UTC(year, month, day));
  return `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}-${pad(date.getUTCDate())}`;
}

export type SalesPeriod = { value: string; label: string; from: string; to: string };

/** Report periods in the tenant's time zone: this month, last month, the quarter, three months and the year. */
export function salesPeriods(now: Date, timezone: string): SalesPeriod[] {
  const { year, month } = currentMonth(now, timezone);
  const quarter = Math.floor(month / 3) * 3;
  const periods = [
    { label: "Este mes", from: isoDate(year, month, 1), to: isoDate(year, month + 1, 0) },
    { label: "Mes anterior", from: isoDate(year, month - 1, 1), to: isoDate(year, month, 0) },
    { label: "Este trimestre", from: isoDate(year, quarter, 1), to: isoDate(year, quarter + 3, 0) },
    { label: "Últimos 3 meses", from: isoDate(year, month - 2, 1), to: isoDate(year, month + 1, 0) },
    { label: "Este año", from: isoDate(year, 0, 1), to: isoDate(year, 12, 0) },
  ];
  return periods.map((period) => ({ ...period, value: `${period.from}|${period.to}` }));
}

/** "YYYY-MM" of the current month and the next two, for the forecast. */
export function forecastMonths(now: Date, timezone: string): Option[] {
  const { year, month } = currentMonth(now, timezone);
  const names = ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "septiembre", "octubre", "noviembre", "diciembre"];
  return [0, 1, 2].map((offset) => {
    const date = new Date(Date.UTC(year, month + offset, 1));
    return { value: `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}`, label: `${names[date.getUTCMonth()]} ${date.getUTCFullYear()}` };
  });
}

export type BoardCard = { id: number; stage_id: number; amount: number; position: number; status: string };

/** Count, amount and weighted amount of the cards in a column. */
export function columnTotals(cards: BoardCard[], probability: number): { count: number; amount: number; weighted: number } {
  const amount = round2(cards.reduce((sum, card) => sum + card.amount, 0));
  return { count: cards.length, amount, weighted: round2((amount * probability) / 100) };
}

/**
 * The board after dropping a card in a column at an index (optimistic
 * update): the card changes column, and positions in the target column
 * are renumbered in display order.
 */
export function moveCard<T extends BoardCard>(cards: T[], id: number, stageId: number, index: number): T[] {
  const card = cards.find((item) => item.id === id);
  if (!card) return cards;
  const target = cards.filter((item) => item.stage_id === stageId && item.id !== id).sort((a, b) => a.position - b.position);
  target.splice(Math.max(0, Math.min(index, target.length)), 0, { ...card, stage_id: stageId });
  const positions = new Map(target.map((item, position) => [item.id, position]));
  return cards.map((item) => {
    const position = positions.get(item.id);
    if (position === undefined) return item;
    return { ...item, stage_id: stageId, position };
  });
}
