import { readFileSync } from "node:fs";

import { describe, expect, it } from "vitest";

import { CURRENCIES, DEFAULT_REGIONAL, filterTimeZones, LOCALES, timeZones, utcOffset, withCurrent } from "./regional";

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

  it("keeps an unlisted current value visible", () => {
    expect(withCurrent(CURRENCIES, "JPY")[0]).toEqual({ value: "JPY", label: "JPY" });
    expect(withCurrent(CURRENCIES, "COP")).toBe(CURRENCIES);
  });
});

describe("time zones", () => {
  it("filters by any part of the name", () => {
    const zones = ["America/Bogota", "America/New_York", "Europe/Madrid"];
    expect(filterTimeZones(zones, "bogotá")).toEqual(["America/Bogota"]);
    expect(filterTimeZones(zones, "new york")).toEqual(["America/New_York"]);
    expect(filterTimeZones(zones, "america")).toHaveLength(2);
    expect(filterTimeZones(zones, "  ")).toEqual(zones);
  });

  it("shows the current UTC offset", () => {
    expect(utcOffset("America/Bogota", new Date("2026-06-01T12:00:00Z"))).toBe("GMT-5");
    expect(utcOffset("Not/AZone")).toBe("");
  });
});
