import { describe, expect, it } from "vitest";

import { displayLabel, formatFieldValue, humanAge } from "./customFields";

const es = { locale: "es-CO" };

describe("humanAge", () => {
  it("reads days, months and years", () => {
    expect(humanAge(1)).toBe("1 día");
    expect(humanAge(45)).toBe("45 días");
    expect(humanAge(150)).toBe("4 meses");
    expect(humanAge(731)).toBe("2 años");
    expect(humanAge(1875)).toBe("5 años y 1 mes");
  });
});

describe("formatFieldValue", () => {
  it("formats booleans, dates and ages", () => {
    expect(formatFieldValue({ key: "a", label: "A", type: "boolean" }, true, es)).toBe("Sí");
    expect(formatFieldValue({ key: "a", label: "A", type: "boolean" }, false, es)).toBe("No");
    expect(formatFieldValue({ key: "d", label: "D", type: "date" }, "2021-10-23", es)).toContain("2021");
    expect(formatFieldValue({ key: "d", label: "D", type: "date" }, "2021-10-23", es)).toContain("23");
    const age = { key: "edad", label: "Edad (días)", type: "calculated" as const, formula: { op: "days_since" } };
    expect(formatFieldValue(age, 3670, es)).toBe("10 años");
    expect(displayLabel(age)).toBe("Edad");
    expect(formatFieldValue({ key: "t", label: "T", type: "text" }, null, es)).toBe("—");
  });
});
