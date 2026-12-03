import { describe, expect, it } from "vitest";

import { filterOptions, withCurrent } from "./options";

const options = [
  { value: "America/Bogota", label: "America/Bogota", hint: "GMT-5" },
  { value: "America/New_York", label: "America/New York", hint: "GMT-4" },
  { value: "es-CO", label: "Español (Colombia)" },
];

describe("filterOptions", () => {
  it("matches label, value and hint, ignoring accents and punctuation", () => {
    expect(filterOptions(options, "bogotá").map((o) => o.value)).toEqual(["America/Bogota"]);
    expect(filterOptions(options, "new york").map((o) => o.value)).toEqual(["America/New_York"]);
    expect(filterOptions(options, "espanol colombia").map((o) => o.value)).toEqual(["es-CO"]);
    expect(filterOptions(options, "es-co").map((o) => o.value)).toEqual(["es-CO"]);
    expect(filterOptions(options, "gmt-5").map((o) => o.value)).toEqual(["America/Bogota"]);
  });

  it("keeps everything for an empty query", () => {
    expect(filterOptions(options, "  ")).toBe(options);
  });
});

describe("withCurrent", () => {
  it("keeps an unlisted current value visible", () => {
    expect(withCurrent(options, "JPY")[0]).toEqual({ value: "JPY", label: "JPY" });
    expect(withCurrent(options, "es-CO")).toBe(options);
  });
});
