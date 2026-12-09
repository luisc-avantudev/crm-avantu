import { describe, expect, it } from "vitest";

import { segmentKey } from "./segments";

describe("segmentKey", () => {
  it("builds a lowercase key without accents", () => {
    expect(segmentKey("Sin compra hace 30 días")).toBe("sin-compra-hace-30-dias");
  });

  it("always starts with a letter, as the API requires", () => {
    expect(segmentKey("2026 clientes")).toBe("segmento-2026-clientes");
    expect(segmentKey("¡¡!!")).toMatch(/^segmento-\d+$/);
  });

  it("never ends with a dash after trimming long names", () => {
    expect(segmentKey(`${"a".repeat(69)} b`)).not.toMatch(/-$/);
  });
});
