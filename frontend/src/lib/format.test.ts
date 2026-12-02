import { describe, expect, it } from "vitest";

import { formatDate, formatDateTime, formatMoney, formatNumber } from "./format";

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
