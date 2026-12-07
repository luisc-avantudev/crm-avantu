import { describe, expect, it } from "vitest";

import { attentionReason, platformSummary, type Tenant } from "./data";

const now = new Date("2026-12-07T15:00:00Z");

function tenant(id: number, subscription: Partial<NonNullable<Tenant["subscription"]>> | null, extra: Partial<Tenant> = {}): Tenant {
  return {
    id,
    slug: `t${id}`,
    name: `Empresa ${id}`,
    plan: "pro",
    status: "active",
    currency: "COP",
    timezone: "America/Bogota",
    locale: "es-CO",
    limits: null,
    features: null,
    modules: {},
    industry_pack: null,
    pack_applied_at: null,
    trial_ends_at: null,
    onboarding_completed_at: null,
    onboarding_minutes: null,
    created_at: "2026-12-01T00:00:00Z",
    subscription:
      subscription === null
        ? null
        : ({ status: "active", billing_cycle: "monthly", price: 100_000, currency: "COP", suspends_on: null, trial_ends_at: null, ...subscription } as Tenant["subscription"]),
    ...extra,
  } as Tenant;
}

describe("platformSummary", () => {
  it("counts subscriptions, recurring revenue and onboarding", () => {
    const summary = platformSummary(
      [
        tenant(1, { status: "active", price: 120_000 }, { onboarding_completed_at: "2026-12-01T00:30:00Z", onboarding_minutes: 30 }),
        tenant(2, { status: "active", billing_cycle: "yearly", price: 1_200_000 }, { onboarding_completed_at: "2026-12-01T02:00:00Z", onboarding_minutes: 90 }),
        tenant(3, { status: "past_due", price: 50_000 }),
        tenant(4, { status: "trialing", trial_ends_at: "2026-12-30" }),
        tenant(5, null),
      ],
      now,
    );

    expect(summary).toMatchObject({ tenants: 5, upToDate: 2, trials: 1, inArrears: 1, mrr: 270_000, onboarded: 2, onboardingPending: 3, medianMinutes: 60, underAnHour: 1 });
    expect(summary.attention.map((entry) => entry.tenant.id)).toEqual([3]);
  });
});

describe("attentionReason", () => {
  it("explains why a tenant needs a follow-up", () => {
    expect(attentionReason(tenant(1, { status: "past_due", suspends_on: "2026-12-10" }), now)).toBe("En mora · se suspende en 3 días");
    expect(attentionReason(tenant(1, { status: "suspended" }), now)).toBe("Suspendida");
    expect(attentionReason(tenant(1, { status: "trialing", trial_ends_at: "2026-12-08" }), now)).toBe("La prueba termina en 1 día");
    expect(attentionReason(tenant(1, { status: "trialing", trial_ends_at: "2027-01-08" }), now)).toBeNull();
    expect(attentionReason(tenant(1, { status: "active" }), now)).toBeNull();
  });
});
