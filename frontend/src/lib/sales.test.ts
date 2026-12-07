import { describe, expect, it } from "vitest";

import { columnTotals, forecastMonths, isoDate, moveCard, quoteLineTotals, quoteTotals, salesPeriods } from "./sales";

describe("quote math", () => {
  it("applies the discount to the line and the tax to what remains", () => {
    expect(quoteLineTotals({ quantity: 40, unit_price: 50000, discount_percent: 10, tax_percent: 19 })).toEqual({
      subtotal: 2000000,
      discount: 200000,
      tax: 342000,
      total: 2142000,
    });
  });

  it("adds up the lines like the backend", () => {
    const totals = quoteTotals([
      { quantity: 40, unit_price: 50000, discount_percent: 10, tax_percent: 19 },
      { quantity: 10, unit_price: 80000, discount_percent: 0, tax_percent: 19 },
      { quantity: 1, unit_price: 120000, discount_percent: 0, tax_percent: 0 },
    ]);
    expect(totals).toEqual({ subtotal: 2920000, discount: 200000, tax: 494000, total: 3214000 });
  });
});

describe("periods", () => {
  it("builds calendar ranges in the tenant's time zone", () => {
    // 1 March 03:00 UTC is still 28 February in Bogotá.
    const periods = salesPeriods(new Date("2027-03-01T03:00:00Z"), "America/Bogota");
    expect(periods[0]).toMatchObject({ label: "Este mes", from: "2027-02-01", to: "2027-02-28" });
    expect(periods[1]).toMatchObject({ from: "2027-01-01", to: "2027-01-31" });
    expect(periods[2]).toMatchObject({ label: "Este trimestre", from: "2027-01-01", to: "2027-03-31" });
    expect(periods[4]).toMatchObject({ from: "2027-01-01", to: "2027-12-31", value: "2027-01-01|2027-12-31" });
  });

  it("handles month overflow", () => {
    expect(isoDate(2027, -1, 1)).toBe("2026-12-01");
    expect(isoDate(2028, 2, 0)).toBe("2028-02-29");
    expect(forecastMonths(new Date("2027-11-15T12:00:00Z"), "America/Bogota").map((option) => option.value)).toEqual(["2027-11", "2027-12", "2028-01"]);
  });
});

describe("board", () => {
  const cards = [
    { id: 1, stage_id: 10, amount: 100, position: 0, status: "open" },
    { id: 2, stage_id: 10, amount: 200, position: 1, status: "open" },
    { id: 3, stage_id: 20, amount: 300, position: 0, status: "open" },
  ];

  it("moves a card to another column at the drop index", () => {
    const next = moveCard(cards, 2, 20, 0);
    expect(next.find((card) => card.id === 2)).toMatchObject({ stage_id: 20, position: 0 });
    expect(next.find((card) => card.id === 3)).toMatchObject({ stage_id: 20, position: 1 });
    expect(next.find((card) => card.id === 1)).toMatchObject({ stage_id: 10, position: 0 });
  });

  it("totals a column with its probability", () => {
    expect(columnTotals(cards.filter((card) => card.stage_id === 10), 25)).toEqual({ count: 2, amount: 300, weighted: 75 });
  });
});
