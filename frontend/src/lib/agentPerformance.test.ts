import { describe, expect, it } from "vitest";

import { durationLabel, periodDays, waitingLabel } from "./agentPerformance";
import { accountPhones } from "./conversations";

describe("periodDays", () => {
  // Still December 31 in Bogotá.
  const now = new Date("2027-01-01T03:00:00Z");
  const days = (period: Parameters<typeof periodDays>[0], at = now) => periodDays(period, at, "America/Bogota");

  it("uses the company's day, not the browser's or UTC's", () => {
    expect(days("today")).toEqual({ from: "2026-12-31", to: "2026-12-31" });
    expect(days("yesterday")).toEqual({ from: "2026-12-30", to: "2026-12-30" });
    expect(days("7")).toEqual({ from: "2026-12-25", to: "2026-12-31" });
    expect(days("month")).toEqual({ from: "2026-12-01", to: "2026-12-31" });
  });

  it("crosses months and years", () => {
    const january = new Date("2027-01-05T15:00:00Z");
    expect(days("last_month", january)).toEqual({ from: "2026-12-01", to: "2026-12-31" });
    expect(days("30", january)).toEqual({ from: "2026-12-07", to: "2027-01-05" });
  });
});

it("writes durations people read at a glance", () => {
  expect([null, 0, 45, 90, 3570, 3600, 11100, 86400, 187200].map(durationLabel)).toEqual(["—", "0 s", "45 s", "2 min", "1 h", "1 h", "3 h 5 min", "1 d", "2 d 4 h"]);
  expect(waitingLabel("2026-12-29T14:00:00Z", new Date("2026-12-29T14:20:00Z"))).toBe("20 min");
  expect(waitingLabel(null, new Date())).toBe("");
});

it("lists each phone of a customer once", () => {
  expect(
    accountPhones({
      phone: "300 123 4567",
      contacts: [
        { first_name: "Ana", phone: "+57 3001234567" },
        { first_name: "Luis", last_name: "Ruiz", phone: "3110000000" },
        { first_name: "Eva", phone: null },
      ],
    }),
  ).toEqual([
    { value: "300 123 4567", label: "300 123 4567 · Cuenta" },
    { value: "3110000000", label: "3110000000 · Luis Ruiz" },
  ]);
});
