import { describe, expect, it } from "vitest";

import { type Movement, movementDetail, pointsFor, prettyPayload, signedPoints, webhookUrlWithToken } from "./loyalty";

describe("loyalty", () => {
  it("gives whole points only", () => {
    expect(pointsFor(83000, 5000)).toBe(16);
    expect(pointsFor(5000, 5000)).toBe(1);
    expect(pointsFor(4999, 5000)).toBe(0);
    expect(pointsFor(0.3, 0.1)).toBe(3);
    expect(pointsFor(Number.NaN, 5000)).toBe(0);
    expect(pointsFor(5000, 0)).toBe(0);
  });

  it("shows what a movement did", () => {
    expect(signedPoints(16, "es-CO")).toBe("+16");
    expect(signedPoints(-30, "es-CO")).toBe("-30");
    const movement = { reward_name: "Pouch", invoice_number: "FE1", note: null } as Movement;
    expect(movementDetail(movement)).toBe("Pouch · Factura FE1");
  });

  it("indents JSON and leaves the rest as it came", () => {
    expect(prettyPayload('{"a":1}')).toBe('{\n  "a": 1\n}');
    expect(prettyPayload("a=1")).toBe("a=1");
  });

  it("adds the token to the address only when there is one", () => {
    expect(webhookUrlWithToken({ webhook_url: "https://x/api", webhook_token: null })).toBe("https://x/api");
    expect(webhookUrlWithToken({ webhook_url: "https://x/api", webhook_token: "es_1" })).toBe("https://x/api?token=es_1");
  });
});
