import { describe, expect, it } from "vitest";

import { daysUntil, patternDescription, patternLabel, variationLabel } from "./cycles";

describe("cycle labels", () => {
  it("translates the pattern codes and keeps unknown ones", () => {
    expect(patternLabel("regular")).toBe("Regular");
    expect(patternLabel("insufficient_data")).toBe("Pocos datos");
    expect(patternLabel("otro")).toBe("otro");
    expect(patternDescription("irregular")).toContain("25 %");
    expect(patternDescription("otro")).toBeUndefined();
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
