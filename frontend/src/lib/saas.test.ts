import { describe, expect, it } from "vitest";

import { billingNotice, daysUntil, invoiceBadge, packContents, plansForPack } from "./saas";

const now = new Date("2027-01-18T12:00:00Z");

describe("billingNotice", () => {
  it("warns about a past due subscription and when it is suspended", () => {
    expect(billingNotice({ status: "past_due", trial_ends_at: null, suspends_on: "2027-01-25" }, now)).toEqual({
      tone: "danger",
      text: "Tu suscripción tiene un pago vencido. La cuenta se suspende en 7 días si no se registra el pago.",
    });
    expect(billingNotice({ status: "past_due", trial_ends_at: null, suspends_on: "2027-01-19" }, now)?.text).toContain("se suspende mañana");
  });

  it("warns during the last week of a trial only", () => {
    expect(billingNotice({ status: "trialing", trial_ends_at: "2027-01-19T12:00:00Z", suspends_on: null }, now)?.text).toBe(
      "Tu prueba gratis termina en 1 día.",
    );
    expect(billingNotice({ status: "trialing", trial_ends_at: "2027-02-19T00:00:00Z", suspends_on: null }, now)).toBeNull();
    expect(billingNotice({ status: "active", trial_ends_at: null, suspends_on: null }, now)).toBeNull();
    expect(billingNotice(null, now)).toBeNull();
  });
});

describe("invoices and packs", () => {
  it("shows an open invoice past its due date as overdue", () => {
    expect(invoiceBadge({ status: "open", overdue: true }).label).toBe("Vencida");
    expect(invoiceBadge({ status: "open", overdue: false }).label).toBe("Pendiente");
    expect(invoiceBadge({ status: "void", overdue: false }).label).toBe("Anulada");
  });

  it("counts days and lists what a pack creates", () => {
    expect(daysUntil("2027-01-20T12:00:00Z", now)).toBe(2);
    expect(packContents({ account_fields: 3, custom_objects: 1, segments: 0, journeys: 2 })).toBe("3 campos · 1 objeto · 2 journeys");
  });

  it("keeps the plans that include the pack modules", () => {
    const plans = [
      { key: "starter", label: "Starter", modules: [], limits: {}, prices: {} },
      { key: "growth", label: "Growth", modules: ["b2c", "analytics"], limits: {}, prices: {} },
      { key: "enterprise", label: "Enterprise", modules: ["b2c", "b2b", "analytics"], limits: {}, prices: {} },
    ];
    expect(plansForPack({ requires_modules: ["b2c"] }, plans)).toEqual(["growth", "enterprise"]);
    expect(plansForPack({ requires_modules: ["b2b"] }, plans)).toEqual(["enterprise"]);
  });
});
