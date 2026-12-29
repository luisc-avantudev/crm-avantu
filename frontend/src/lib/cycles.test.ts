import { describe, expect, it } from "vitest";

import { type CategoryCycle, daysUntil, inheritedValue, patternDescription, patternLabel, variationLabel } from "./cycles";

describe("cycle labels", () => {
  it("translates the pattern codes and keeps unknown ones", () => {
    expect(patternLabel("regular")).toBe("Regular");
    expect(patternLabel("insufficient_data")).toBe("Pocos datos");
    expect(patternLabel("otro")).toBe("otro");
    expect(patternDescription("irregular")).toContain("25 %");
    expect(patternDescription("otro")).toBeUndefined();
  });

  it("inherits a category value from the closest parent that has one", () => {
    const row = (path: string, cycle: number | null): CategoryCycle => ({
      path,
      name: path,
      level: 1,
      products: 0,
      cycle_days: cycle,
      reminder_days: null,
      minimum_days: null,
    });
    const rows = [row("ALIMENTOS", 30), row("Alimentos > Seco", null), row("ALIMENTOS > SECO > ADULTO", 45)];
    expect(inheritedValue(rows, "ALIMENTOS > SECO > ADULTO", "cycle_days")).toBe(30);
    expect(inheritedValue(rows, "ALIMENTOS", "cycle_days")).toBeNull();
    expect(inheritedValue(rows, "ALIMENTOS > SECO", "minimum_days")).toBeNull();
  });

  it("formats the variation in days", () => {
    expect(variationLabel("4.237")).toBe("± 4.2 días");
    expect(variationLabel(0)).toBe("± 0.0 días");
    expect(variationLabel(null)).toBeNull();
    expect(variationLabel("abc")).toBeNull();
  });

  it("counts the days to the estimated purchase", () => {
    const today = new Date("2026-12-11T12:00:00Z");
    expect(daysUntil("2026-12-21T12:00:00Z", today)).toBe(10);
    expect(daysUntil("2026-12-01T12:00:00Z", today)).toBe(-10);
    expect(daysUntil(null, today)).toBeNull();
  });
});
