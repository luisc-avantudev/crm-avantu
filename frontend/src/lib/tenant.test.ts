import { describe, expect, it } from "vitest";

import { isAdminHost, isCustomDomainHost, tenantSlugFromHost } from "./tenant";

describe("tenantSlugFromHost", () => {
  it("reads the slug from a production subdomain", () => {
    expect(tenantSlugFromHost("holanda-pets.crm.com", "crm.com")).toBe("holanda-pets");
  });

  it("ignores the port in local development", () => {
    expect(tenantSlugFromHost("demo.localhost:3000", "localhost")).toBe("demo");
  });

  it("is case insensitive", () => {
    expect(tenantSlugFromHost("Demo.Localhost:3000", "localhost")).toBe("demo");
  });

  it.each([
    ["crm.com", "crm.com"],
    ["localhost:3000", "localhost"],
    ["www.crm.com", "crm.com"],
    ["api.crm.com", "crm.com"],
    ["a.b.crm.com", "crm.com"],
    ["evil.com", "crm.com"],
    ["notcrm.com", "crm.com"],
    ["-bad.crm.com", "crm.com"],
  ])("returns null for %s", (host, root) => {
    expect(tenantSlugFromHost(host, root)).toBeNull();
  });

  it("returns null without a host", () => {
    expect(tenantSlugFromHost(null, "crm.com")).toBeNull();
    expect(tenantSlugFromHost(undefined, "crm.com")).toBeNull();
  });
});

describe("isAdminHost", () => {
  it("recognizes the superadmin subdomain", () => {
    expect(isAdminHost("admin.localhost:3000", "localhost")).toBe(true);
    expect(isAdminHost("admin.crm.com", "crm.com")).toBe(true);
  });

  it("rejects other hosts", () => {
    expect(isAdminHost("demo.crm.com", "crm.com")).toBe(false);
    expect(isAdminHost("admin.evil.com", "crm.com")).toBe(false);
    expect(isAdminHost(null, "crm.com")).toBe(false);
  });
});

describe("isCustomDomainHost", () => {
  it.each(["crm.laholandapets.com", "CRM.LaHolandaPets.com:443", "laholandapets.com"])("accepts %s", (host) => {
    expect(isCustomDomainHost(host, "rayocrm.com")).toBe(true);
  });

  it.each([
    ["rayocrm.com", "rayocrm.com"],
    ["laholandapets.rayocrm.com", "rayocrm.com"],
    ["admin.rayocrm.com", "rayocrm.com"],
    ["localhost:3000", "localhost"],
    ["demo.localhost:3000", "localhost"],
    ["127.0.0.1:3000", "localhost"],
    [null, "rayocrm.com"],
  ])("rejects %s", (host, root) => {
    expect(isCustomDomainHost(host, root)).toBe(false);
  });
});
