/**
 * Regional formatting with the tenant's settings (currency, locale, time zone).
 * Dates are always shown in the tenant's time zone, not the browser's.
 */
export type RegionalSettings = {
  currency: string;
  locale: string;
  timezone: string;
};

export function formatMoney(amount: number, settings: RegionalSettings): string {
  return new Intl.NumberFormat(settings.locale, {
    style: "currency",
    currency: settings.currency,
  }).format(amount);
}

export function formatNumber(value: number, settings: Pick<RegionalSettings, "locale">): string {
  return new Intl.NumberFormat(settings.locale).format(value);
}

function toDate(value: Date | string | number): Date {
  return value instanceof Date ? value : new Date(value);
}

export function formatDate(value: Date | string | number, settings: RegionalSettings): string {
  return new Intl.DateTimeFormat(settings.locale, {
    dateStyle: "medium",
    timeZone: settings.timezone,
  }).format(toDate(value));
}

export function formatDateTime(value: Date | string | number, settings: RegionalSettings): string {
  return new Intl.DateTimeFormat(settings.locale, {
    dateStyle: "medium",
    timeStyle: "short",
    timeZone: settings.timezone,
  }).format(toDate(value));
}

/** Hour of the day (0-23) in the tenant's time zone. */
function hourIn(value: Date, timezone: string): number {
  const hour = new Intl.DateTimeFormat("en-US", { hour: "numeric", hourCycle: "h23", timeZone: timezone }).format(value);
  return Number(hour) % 24;
}

/** "Buenos días" / "Buenas tardes" / "Buenas noches" by the tenant's local time. */
export function greeting(value: Date, settings: Pick<RegionalSettings, "timezone">): string {
  const hour = hourIn(value, settings.timezone);
  if (hour >= 5 && hour < 12) return "Buenos días";
  if (hour >= 12 && hour < 19) return "Buenas tardes";
  return "Buenas noches";
}

/** Long date for headers, e.g. "miércoles, 2 de diciembre". */
export function formatLongDate(value: Date | string | number, settings: RegionalSettings): string {
  return new Intl.DateTimeFormat(settings.locale, {
    weekday: "long",
    day: "numeric",
    month: "long",
    timeZone: settings.timezone,
  }).format(toDate(value));
}

export function formatTime(value: Date | string | number, settings: RegionalSettings): string {
  return new Intl.DateTimeFormat(settings.locale, { timeStyle: "short", timeZone: settings.timezone }).format(toDate(value));
}
