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
