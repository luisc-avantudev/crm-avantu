import { describe, expect, it } from "vitest";

import { audienceSummary, parseSender, pauseReason, senderFields, senderValue } from "@/lib/mailrelayCampaign";

describe("campaign sender", () => {
  it("tells SMTP senders from Mailrelay accounts", () => {
    expect(parseSender(senderValue("mailrelay", "abc"))).toEqual({ provider: "mailrelay", id: "abc" });
    expect(parseSender("")).toBeNull();
  });

  it("sends the group only with a Mailrelay account", () => {
    const group = { id: 42, name: "Clientes" };
    expect(senderFields("smtp:abc", group)).toEqual({ smtp_profile_id: "abc" });
    expect(senderFields("mailrelay:abc", group)).toEqual({
      email_provider_profile_id: "abc",
      email_audience_id: 42,
      email_audience_name: "Clientes",
    });
  });
});

describe("audienceSummary", () => {
  it("says who receives the email and who is left out", () => {
    expect(audienceSummary({ eligible: 1200, excluded: 0 })).toContain("Le llega a 1.200 personas. Todos");
    expect(audienceSummary({ eligible: 1, excluded: 1 })).toBe(
      "Le llega a 1 persona. 1 queda por fuera porque no está activa en el grupo de Mailrelay.",
    );
    expect(audienceSummary({ eligible: 5, excluded: 3 })).toContain("3 quedan por fuera");
    expect(audienceSummary({ eligible: 0, excluded: 3 })).toContain("Ninguno");
  });
});

it("explains the Mailrelay review and leaves other reasons as they come", () => {
  expect(pauseReason("MAILRELAY_ACCOUNT_UNDER_REVIEW")).toContain("en revisión");
  expect(pauseReason("Presupuesto agotado")).toBe("Presupuesto agotado");
});
