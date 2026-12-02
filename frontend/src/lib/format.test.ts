import { describe, expect, it } from "vitest";

import { formatDate, formatDateTime, formatLongDate, formatMoney, formatNumber, greeting } from "./format";

// Exact Spanish output varies a little between ICU versions (browsers, Node),
// so those cases check the parts that matter; en-US output is stable.
const colombia = { currency: "COP", locale: "es-CO", timezone: "America/Bogota" };
const usa = { currency: "USD", locale: "en-US", timezone: "America/New_York" };

describe("formatMoney", () => {
  it("uses the tenant currency and locale", () => {
    const pesos = formatMoney(1234567.5, colombia);

    expect(pesos).toContain("$");
    expect(pesos).toContain("1.234.56");
    expect(formatMoney(1234567.5, usa)).toBe("$1,234,567.50");
  });
});

describe("formatNumber", () => {
  it("uses the tenant separators", () => {
    expect(formatNumber(12345.5, colombia)).toBe("12.345,5");
    expect(formatNumber(12345.5, usa)).toBe("12,345.5");
  });
});

describe("dates", () => {
  // 2026-01-15 03:30 UTC is still January 14 in Bogotá (UTC-5) and New York.
  const instant = "2026-01-15T03:30:00Z";

  it("shows the date in the tenant time zone", () => {
    const bogota = formatDate(instant, colombia);

    expect(bogota).toContain("14");
    expect(bogota).not.toContain("15");
    expect(formatDate(instant, usa)).toBe("Jan 14, 2026");
  });

  it("shows the time in the tenant time zone", () => {
    expect(formatDateTime(instant, colombia)).toContain("10:30");
    expect(formatDateTime(instant, { ...colombia, timezone: "Europe/Madrid" })).toContain("4:30");
    expect(formatDateTime(instant, usa).replace(/\s/g, " ")).toBe("Jan 14, 2026, 10:30 PM");
  });
});

describe("greeting", () => {
  // 2026-12-02 13:30 UTC is 08:30 in Bogotá and 14:30 in Madrid.
  const instant = new Date("2026-12-02T13:30:00Z");

  it("follows the hour in the tenant's time zone", () => {
    expect(greeting(instant, { timezone: "America/Bogota" })).toBe("Buenos días");
    expect(greeting(instant, { timezone: "Europe/Madrid" })).toBe("Buenas tardes");
    expect(greeting(new Date("2026-12-03T03:00:00Z"), { timezone: "America/Bogota" })).toBe("Buenas noches");
  });
});

describe("formatLongDate", () => {
  it("writes weekday, day and month in the tenant's language and time zone", () => {
    // 03:00 UTC on the 3rd is still the 2nd in Bogotá.
    const text = formatLongDate("2026-12-03T03:00:00Z", colombia);

    expect(text).toContain("miércoles");
    expect(text).toContain("2");
    expect(text).toContain("diciembre");
    expect(formatLongDate("2026-12-03T03:00:00Z", usa)).toBe("Wednesday, December 2");
  });
});
