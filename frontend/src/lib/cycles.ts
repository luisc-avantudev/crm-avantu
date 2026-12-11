/**
 * Labels for the purchase cycle of an account with a product (B2C intelligence).
 * The API keeps the codes in English; the screens show them in Spanish.
 */
export const CYCLE_PATTERNS = [
  { value: "regular", label: "Regular" },
  { value: "irregular", label: "Irregular" },
  { value: "insufficient_data", label: "Pocos datos" },
];

export const CYCLE_SOURCES = [
  { value: "history", label: "Historial del cliente" },
  { value: "product_default", label: "Ciclo del producto" },
];

export function patternLabel(pattern: string): string {
  return CYCLE_PATTERNS.find((item) => item.value === pattern)?.label ?? pattern;
}

/** "± 4.2 días": how much the days between purchases vary (standard deviation). */
export function variationLabel(standardDeviation: string | number | null | undefined): string | null {
  if (standardDeviation === null || standardDeviation === undefined || standardDeviation === "") return null;
  const value = Number(standardDeviation);
  if (!Number.isFinite(value)) return null;
  return `± ${value.toFixed(1)} días`;
}

/** Days from today to the estimated purchase: negative when it is overdue. */
export function daysUntil(date: string | null, today: Date = new Date()): number | null {
  if (!date) return null;
  const target = new Date(date);
  if (Number.isNaN(target.getTime())) return null;
  return Math.round((target.getTime() - today.getTime()) / 86_400_000);
}
