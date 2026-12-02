import { describe, expect, it } from "vitest";

import { ApiError, unwrap } from "./client";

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
