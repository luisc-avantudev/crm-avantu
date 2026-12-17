import { describe, expect, it } from "vitest";

import { toCampaignVariables } from "./campaignVariables";

describe("toCampaignVariables", () => {
  const catalog = [
    { key: "contact.first_name", alias: "nombre" },
    { key: "purchase.next_date", alias: "proxima_recompra" },
    { key: "product.price", alias: null },
  ];

  it("writes catalog variables as the campaign columns", () => {
    expect(toCampaignVariables("Hola {{ contact.first_name }}, te toca el {{purchase.next_date}}.", catalog)).toBe(
      "Hola {{nombre}}, te toca el {{proxima_recompra}}.",
    );
  });

  it("keeps variables without a column so the form can flag them", () => {
    expect(toCampaignVariables("Precio {{ product.price }} y {{nombre}}", catalog)).toBe("Precio {{product.price}} y {{nombre}}");
  });
});
