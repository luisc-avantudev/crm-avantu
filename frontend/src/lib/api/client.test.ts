import { describe, expect, it } from "vitest";

import { ApiError, errorMessage, unwrap } from "./client";

const response = (status: number) => new Response(null, { status });

describe("unwrap", () => {
  it("returns the data", () => {
    expect(unwrap({ data: { ok: true }, response: response(200) })).toEqual({ ok: true });
  });

  it("throws the API message and field errors", () => {
    try {
      unwrap({ error: { message: "Datos inválidos", errors: { email: ["Requerido"] } }, response: response(422) });
      expect.unreachable();
    } catch (error) {
      expect(error).toBeInstanceOf(ApiError);
      expect((error as ApiError).status).toBe(422);
      expect((error as ApiError).field("email")).toBe("Requerido");
    }
  });
});

describe("errorMessage", () => {
  it("prefers the first field error, then the API message", () => {
    expect(errorMessage(new ApiError("Datos inválidos", 422, { slug: ["Ya existe"] }))).toBe("Ya existe");
    expect(errorMessage(new ApiError("Prohibido", 403))).toBe("Prohibido");
  });

  it("explains network failures", () => {
    expect(errorMessage(new TypeError("Failed to fetch"))).toContain("No se pudo conectar");
  });

  it("falls back to a generic sentence", () => {
    expect(errorMessage(new Error("x"))).toBe("Algo falló. Intenta de nuevo.");
    expect(errorMessage("x", "No se pudo guardar.")).toBe("No se pudo guardar.");
  });
});
