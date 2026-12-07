/**
 * Helpers for the analytics screen: periods (ranges of calendar months) and
 * month-over-month changes.
 */
export type Period = { from: string; to: string };
export type PeriodOption = { value: string; label: string };

const MONTHS = ["ene", "feb", "mar", "abr", "may", "jun", "jul", "ago", "sep", "oct", "nov", "dic"];

/** "YYYY-MM" of a year and a 0-based month (which may overflow either way). */
export function monthKey(year: number, month: number): string {
  const date = new Date(Date.UTC(year, month, 1));
  return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, "0")}`;
}

/** Current year and 0-based month in the tenant's time zone. */
export function currentMonth(now: Date, timezone: string): { year: number; month: number } {
  const parts = new Intl.DateTimeFormat("en-US", { year: "numeric", month: "numeric", timeZone: timezone }).formatToParts(now);
  const year = Number(parts.find((part) => part.type === "year")?.value);
  const month = Number(parts.find((part) => part.type === "month")?.value) - 1;
  return { year, month };
}

export function encodePeriod(period: Period): string {
  return `${period.from}|${period.to}`;
}

export function decodePeriod(value: string): Period {
  const [from, to] = value.split("|");
  return { from, to };
}

/** "mar 2027" from "2027-03". */
export function monthLabel(key: string): string {
  const [year, month] = key.split("-").map(Number);
  return `${MONTHS[month - 1]} ${year}`;
}

/** Last 12 and 6 months, the last 8 quarters and the last 2 calendar years. */
export function periodOptions(now: Date, timezone: string): PeriodOption[] {
  const { year, month } = currentMonth(now, timezone);
  const options: PeriodOption[] = [
    { value: encodePeriod({ from: monthKey(year, month - 11), to: monthKey(year, month) }), label: "Últimos 12 meses" },
    { value: encodePeriod({ from: monthKey(year, month - 5), to: monthKey(year, month) }), label: "Últimos 6 meses" },
  ];
  const quarter = Math.floor(month / 3);
  for (let index = 0; index < 8; index++) {
    const start = quarter * 3 - index * 3;
    const from = monthKey(year, start);
    const to = monthKey(year, start + 2);
    const [quarterYear, quarterMonth] = from.split("-").map(Number);
    const number = Math.floor((quarterMonth - 1) / 3) + 1;
    options.push({
      value: encodePeriod({ from, to }),
      label: `T${number} ${quarterYear} (${MONTHS[quarterMonth - 1]}–${MONTHS[quarterMonth + 1]})${index === 0 ? " · en curso" : ""}`,
    });
  }
  for (const calendarYear of [year, year - 1]) {
    options.push({ value: encodePeriod({ from: `${calendarYear}-01`, to: calendarYear === year ? monthKey(year, month) : `${calendarYear}-12` }), label: `Año ${calendarYear}` });
  }
  return options;
}

/** Relative change in percent, or null when there is nothing to compare with. */
export function percentChange(current: number | null | undefined, previous: number | null | undefined): number | null {
  if (current === null || current === undefined || previous === null || previous === undefined || previous === 0) return null;
  return ((current - previous) / Math.abs(previous)) * 100;
}

/** Share in percent, 0 when the base is empty. */
export function share(part: number, total: number): number {
  return total > 0 ? (part / total) * 100 : 0;
}
