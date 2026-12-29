/**
 * Labels for the purchase cycle of an account with a product (B2C intelligence).
 * The API keeps the codes in English; the screens show them in Spanish.
 */
export const CYCLE_PATTERNS = [
  {
    value: "regular",
    label: "Regular",
    description: "3 compras o más y los días entre compras varían poco (hasta 25 % del promedio).",
  },
  {
    value: "irregular",
    label: "Irregular",
    description: "3 compras o más, pero los días entre compras varían más de 25 % del promedio.",
  },
  {
    value: "insufficient_data",
    label: "Pocos datos",
    description: "Menos de 3 compras, o un promedio menor al mínimo: se usa el ciclo del producto o de su categoría.",
  },
];

export function patternDescription(pattern: string): string | undefined {
  return CYCLE_PATTERNS.find((item) => item.value === pattern)?.description;
}

export const CYCLE_SOURCES = [
  { value: "history", label: "Historial del cliente" },
  { value: "product_default", label: "Ciclo del producto" },
  { value: "category_default", label: "Ciclo de la categoría" },
];

export function patternLabel(pattern: string): string {
  return CYCLE_PATTERNS.find((item) => item.value === pattern)?.label ?? pattern;
}

/** Default cycle of a product category (its full path, "ALIMENTOS > ALIMENTO SECO"); null inherits from its parent. */
export type CategoryCycle = {
  path: string;
  name: string;
  level: number;
  products: number;
  cycle_days: number | null;
  reminder_days: number | null;
  minimum_days: number | null;
};

/** The value a category gets from its closest parent that has one. */
export function inheritedValue(
  categories: CategoryCycle[],
  path: string,
  field: "cycle_days" | "reminder_days" | "minimum_days",
): number | null {
  const parts = path.toLowerCase().split(" > ");
  for (let depth = parts.length - 1; depth > 0; depth--) {
    const parent = parts.slice(0, depth).join(" > ");
    const value = categories.find((item) => item.path.toLowerCase() === parent)?.[field];
    if (value !== null && value !== undefined) return value;
  }
  return null;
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
