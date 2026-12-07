import { describe, expect, it } from "vitest";

import { decodePeriod, monthKey, monthLabel, percentChange, periodOptions, share } from "./analytics";

describe("analytics periods", () => {
  it("builds month keys across year boundaries", () => {
    expect(monthKey(2027, -1)).toBe("2026-12");
    expect(monthKey(2027, 12)).toBe("2028-01");
    expect(monthLabel("2027-03")).toBe("mar 2027");
  });

  it("offers rolling ranges, quarters and years in the tenant's time zone", () => {
    // 2027-04-01 03:00 UTC is still March 31 in Bogotá.
    const options = periodOptions(new Date("2027-04-01T03:00:00Z"), "America/Bogota");
    expect(decodePeriod(options[0].value)).toEqual({ from: "2026-04", to: "2027-03" });
    expect(options[2]).toEqual({ value: "2027-01|2027-03", label: "T1 2027 (ene–mar) · en curso" });
    expect(options[3]).toEqual({ value: "2026-10|2026-12", label: "T4 2026 (oct–dic)" });
    expect(options.at(-1)).toEqual({ value: "2026-01|2026-12", label: "Año 2026" });
  });
});

describe("analytics comparisons", () => {
  it("computes relative changes only when there is a base", () => {
    expect(percentChange(120, 100)).toBe(20);
    expect(percentChange(50, 0)).toBeNull();
    expect(percentChange(50, null)).toBeNull();
    expect(share(15, 30)).toBe(50);
    expect(share(1, 0)).toBe(0);
  });
});
