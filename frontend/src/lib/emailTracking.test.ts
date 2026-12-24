import { describe, expect, it } from "vitest";

import { type CampaignTracking, metricState, missingReason, origins, policySummary, type TrackingTotals } from "./emailTracking";

const totals = (values: Partial<TrackingTotals> = {}): TrackingTotals => ({
  last_sync_at: null,
  tracked_sends: 10,
  opens: null,
  unique_opens: null,
  automated_opens: null,
  unknown_opens: null,
  clicks: null,
  unique_clicks: null,
  automated_clicks: null,
  likely_human_clicks: null,
  unknown_clicks: null,
  unsubscribed: null,
  bounced: null,
  temporary_bounces: null,
  permanent_bounces: null,
  spam: null,
  ...values,
});
const tracking = (values: Partial<CampaignTracking> = {}): CampaignTracking => ({
  measurable: true,
  policy: { opens: true, clicks: false, window_days: 30, revision: 1 },
  totals: totals(),
  ...values,
});

describe("email tracking", () => {
  it("tells a zero from a metric that was not measured", () => {
    expect(metricState(tracking({ totals: totals({ opens: 0 }) }), "opens")).toBe("measured");
    expect(metricState(tracking(), "opens")).toBe("no_coverage");
    expect(metricState(tracking(), "clicks")).toBe("off");
    expect(metricState(tracking({ totals: null }), "opens")).toBe("waiting");
    expect(metricState(tracking({ measurable: false }), "opens")).toBe("plain_text");
    expect(missingReason(tracking({ totals: totals({ opens: 0 }) }), "opens")).toBeNull();
  });

  it("separates automatic signals from likely human ones and leaves out what Bridge did not classify", () => {
    const data = totals({ automated_opens: 2, unknown_opens: 0, automated_clicks: 1, likely_human_clicks: 4 });
    expect(origins(data, "opens").map((item) => [item.label, item.total])).toEqual([
      ["Posiblemente automáticas", 2],
      ["Sin clasificar", 0],
    ]);
    expect(origins(data, "clicks").map((item) => [item.label, item.total])).toEqual([
      ["Probablemente humanos", 4],
      ["Posiblemente automáticos", 1],
    ]);
  });

  it("says what the campaign is about to measure", () => {
    const policy = { opens: true, clicks: true, window_days: 60, revision: 1 };
    expect(policySummary(policy)).toBe("Se medirán aperturas y clics durante 60 días.");
    expect(policySummary({ ...policy, opens: false })).toBe("Se medirán clics durante 60 días.");
    expect(policySummary({ ...policy, opens: false, clicks: false })).toBe("No se medirán aperturas ni clics.");
  });
});
