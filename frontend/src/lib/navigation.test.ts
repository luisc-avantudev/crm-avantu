import { describe, expect, it } from "vitest";

import { TENANT_NAV, visibleNavItems } from "./navigation";

const labels = (permissions: string[], features: Record<string, boolean>) =>
  visibleNavItems(TENANT_NAV, { permissions, features }).map((item) => item.label);

describe("visibleNavItems", () => {
  it("shows only the always-on entries to a user without permissions", () => {
    expect(labels([], {})).toEqual(["Inicio", "Mi seguridad"]);
  });

  it("adds entries for each permission", () => {
    expect(labels(["users.view", "audit.view"], {})).toEqual(["Inicio", "Usuarios", "Auditoría", "Mi seguridad"]);
  });

  it("adds module entries only when the flag is on", () => {
    expect(labels([], { b2c: true, b2b: false })).toEqual(["Inicio", "Retail y recurrencia", "Mi seguridad"]);
  });
});
