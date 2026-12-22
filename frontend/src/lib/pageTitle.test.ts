import { existsSync, readFileSync } from "node:fs";
import { join } from "node:path";

import { describe, expect, it } from "vitest";

import { ADMIN_NAV, TENANT_NAV } from "./navigation";
import { moduleMetadata } from "./pageTitle";

const app = join(process.cwd(), "src/app");

describe("browser tab title", () => {
  it("uses the menu label", () => {
    expect(moduleMetadata("/conversaciones").title).toEqual({ default: "Conversaciones", template: "%s · Rayo CRM" });
  });

  it("rejects a route that is not in the menu", () => {
    expect(() => moduleMetadata("/no-existe")).toThrow("/no-existe");
  });

  it.each([
    ...TENANT_NAV.map(({ href }) => [href, join(app, "(tenant)", href, "layout.tsx")]),
    ...ADMIN_NAV.map(({ href }) => [href, join(app, href, "layout.tsx")]),
  ])("%s sets its own title", (href, layout) => {
    expect(existsSync(layout), `missing ${layout}`).toBe(true);
    expect(readFileSync(layout, "utf8")).toContain(`moduleMetadata("${href}")`);
  });
});
