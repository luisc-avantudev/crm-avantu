import { describe, expect, it } from "vitest";

import { ADMIN_NAV, groupNavItems, isActive, TENANT_NAV, visibleNavItems } from "./navigation";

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
    expect(labels([], { b2c: false, b2b: true })).toEqual(["Inicio", "Mi seguridad"]);
    expect(labels(["accounts.view"], { b2b: true })).toEqual(expect.arrayContaining(["Oportunidades", "Leads", "Cotizaciones", "Reportes de ventas"]));
    expect(labels(["accounts.view"], { b2b: false })).not.toContain("Oportunidades");
    expect(labels(["accounts.view"], { b2c: true })).toContain("Bandeja comercial");
    expect(labels(["accounts.view"], { b2c: false })).not.toContain("Bandeja comercial");
    expect(labels(["accounts.view"], { conversations: true })).toContain("Conversaciones");
    expect(labels(["accounts.view"], {})).not.toContain("Conversaciones");
  });
});

describe("groupNavItems", () => {
  it("groups visible entries by section in menu order", () => {
    const sections = groupNavItems(visibleNavItems(TENANT_NAV, { permissions: ["users.view", "accounts.view"], features: { b2b: true } }));

    expect(sections.map((section) => [section.title, section.items.map((item) => item.label)])).toEqual([
      ["Trabajo", ["Inicio", "Cuentas", "Objetos y catálogos", "Catálogo y precios", "Órdenes", "Formularios"]],
      ["Ventas B2B", ["Oportunidades", "Leads", "Cotizaciones", "Reportes de ventas"]],
      ["Administración", ["Usuarios"]],
      ["Mi cuenta", ["Mi seguridad"]],
    ]);
  });

  it("drops sections with no visible entries", () => {
    expect(groupNavItems(visibleNavItems(TENANT_NAV, { permissions: [], features: {} })).map((section) => section.title)).toEqual([
      "Trabajo",
      "Mi cuenta",
    ]);
  });
});

describe("isActive", () => {
  it("matches the home entry only on the home page", () => {
    expect(isActive("/", "/")).toBe(true);
    expect(isActive("/", "/usuarios")).toBe(false);
  });

  it("matches nested routes of a section", () => {
    expect(isActive("/usuarios", "/usuarios/42")).toBe(true);
    expect(isActive("/usuarios", "/usuarios-otros")).toBe(false);
  });
});

describe("ADMIN_NAV", () => {
  it("gives the superadmin a menu with every platform page", () => {
    expect(groupNavItems(ADMIN_NAV).map((section) => [section.title, section.items.map((item) => item.href)])).toEqual([
      ["Plataforma", ["/admin", "/admin/empresas", "/admin/usuarios"]],
      ["Ingresos", ["/admin/facturacion", "/admin/planes"]],
      ["Crecimiento", ["/admin/onboarding"]],
      ["Mi cuenta", ["/admin/seguridad"]],
    ]);
  });

  it("marks the summary active only on its own page", () => {
    expect(isActive("/admin", "/admin")).toBe(true);
    expect(isActive("/admin", "/admin/empresas")).toBe(false);
    expect(isActive("/admin/empresas", "/admin/empresas")).toBe(true);
  });
});
