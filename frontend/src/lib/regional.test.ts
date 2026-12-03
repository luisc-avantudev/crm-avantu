import { readFileSync } from "node:fs";

import { describe, expect, it } from "vitest";

import { CURRENCIES, DEFAULT_REGIONAL, LOCALES, timeZoneOptions, timeZones, utcOffset } from "./regional";

function backendList(key: string): string[] {
  const config = readFileSync(new URL("../../../backend/config/regional.php", import.meta.url), "utf8");
  const block = config.match(new RegExp(`'${key}' => \\[([^\\]]*)\\]`))?.[1] ?? "";
  return [...block.matchAll(/'([^']+)'/g)].map((match) => match[1]);
}

describe("regional options", () => {
  it("match the lists the backend validates against", () => {
    expect(CURRENCIES.map((option) => option.value)).toEqual(backendList("currencies"));
    expect(LOCALES.map((option) => option.value)).toEqual(backendList("locales"));
  });

  it("include the defaults", () => {
    expect(CURRENCIES.map((option) => option.value)).toContain(DEFAULT_REGIONAL.currency);
    expect(LOCALES.map((option) => option.value)).toContain(DEFAULT_REGIONAL.locale);
    expect(timeZones()).toContain(DEFAULT_REGIONAL.timezone);
  });

  it("are valid for Intl", () => {
    for (const { value } of CURRENCIES) {
      expect(() => new Intl.NumberFormat("es-CO", { style: "currency", currency: value })).not.toThrow();
    }
    for (const { value } of LOCALES) expect(Intl.getCanonicalLocales(value)).toEqual([value]);
  });
});

describe("time zones", () => {
  it("become options with a readable name and the offset", () => {
    const bogota = timeZoneOptions(new Date("2026-06-01T12:00:00Z")).find((o) => o.value === "America/New_York");
    expect(bogota).toEqual({ value: "America/New_York", label: "America/New York", hint: "GMT-4" });
  });

  it("shows the current UTC offset", () => {
    expect(utcOffset("America/Bogota", new Date("2026-06-01T12:00:00Z"))).toBe("GMT-5");
    expect(utcOffset("Not/AZone")).toBe("");
  });
});
