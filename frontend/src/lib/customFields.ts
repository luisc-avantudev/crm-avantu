import { formatNumber, type RegionalSettings } from "@/lib/format";

/** A field of a custom object or an account custom field, as the API returns it. */
export type CustomField = {
  key: string;
  label: string;
  type: "text" | "number" | "date" | "email" | "boolean" | "select" | "calculated";
  required?: boolean;
  options?: string[];
  formula?: Record<string, unknown>;
};

/** "15 días", "5 meses", "1 año", "3 años y 2 meses". */
export function humanAge(days: number): string {
  if (!Number.isFinite(days) || days < 0) return "—";
  if (days < 60) return `${Math.floor(days)} ${Math.floor(days) === 1 ? "día" : "días"}`;
  const months = Math.floor(days / 30.4375);
  if (months < 24) return `${months} meses`;
  const years = Math.floor(months / 12);
  const rest = months % 12;
  const yearsText = `${years} ${years === 1 ? "año" : "años"}`;
  return rest === 0 ? yearsText : `${yearsText} y ${rest} ${rest === 1 ? "mes" : "meses"}`;
}

/** A date-only value (YYYY-MM-DD) shown in the tenant locale without shifting the day by time zone. */
function formatPlainDate(value: string, settings: Pick<RegionalSettings, "locale">): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value);
  if (!match) return value;
  const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));
  return new Intl.DateTimeFormat(settings.locale, { dateStyle: "medium", timeZone: "UTC" }).format(date);
}

/** How a stored value reads on screen: "Sí"/"No", dates in the locale, ages in years and months. */
export function formatFieldValue(field: CustomField, value: unknown, settings: Pick<RegionalSettings, "locale">): string {
  if (field.type === "boolean") return value === true ? "Sí" : value === false ? "No" : "—";
  if (value === null || value === undefined || value === "") return "—";
  if (field.type === "date") return formatPlainDate(String(value), settings);
  if (field.type === "number") return Number.isFinite(Number(value)) ? formatNumber(Number(value), settings) : String(value);
  if (field.type === "calculated") {
    const op = field.formula?.op;
    if (op === "days_since" && Number.isFinite(Number(value))) return humanAge(Number(value));
    if (op === "add_days") return formatPlainDate(String(value), settings);
    if (typeof value === "number") return formatNumber(Math.round(value * 100) / 100, settings);
  }
  return String(value);
}

/** The label of a calculated field shown as an age: "Edad (días)" reads "Edad". */
export function displayLabel(field: CustomField): string {
  return field.type === "calculated" && field.formula?.op === "days_since"
    ? field.label.replace(/\s*\(días\)\s*$/i, "")
    : field.label;
}
