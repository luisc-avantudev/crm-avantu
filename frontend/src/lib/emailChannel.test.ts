import { describe, expect, it } from "vitest";

import { checkLabel, lacksJourneyEmails, senderProblem, usableSenders } from "./emailChannel";

const sender = (id: string, extra = {}) => ({ id, name: id, from_email: `${id}@example.com`, active: true, ...extra });

describe("email channel", () => {
  it("offers only senders that can send campaigns", () => {
    const senders = [sender("a"), sender("b", { active: false }), sender("c", { marketing_enabled: false })];
    expect(usableSenders("smtp", senders).map((item) => item.id)).toEqual(["a", "c"]);
    expect(usableSenders("mailrelay", senders).map((item) => item.id)).toEqual(["a"]);
    expect(usableSenders("smtp", null)).toEqual([]);
  });

  it("warns when the default sender stopped working, but not when senders are unknown", () => {
    const channel = { provider: "smtp", profile_id: "b" } as const;
    expect(senderProblem(channel, [sender("b")])).toBeNull();
    expect(senderProblem(channel, [sender("b", { active: false })])).toContain("inactivo");
    expect(senderProblem(channel, null)).toBeNull();
    expect(senderProblem({ provider: "smtp", profile_id: null }, [])).toBeNull();
    expect(senderProblem({ provider: "mailrelay", profile_id: null }, [])).toContain("Mailrelay");
  });

  it("warns when the Mailrelay account can't send journey emails", () => {
    const channel = { provider: "mailrelay", profile_id: "a" } as const;
    expect(lacksJourneyEmails(channel, [sender("a", { transactional_enabled: false })])).toBe(true);
    expect(lacksJourneyEmails(channel, [sender("a", { transactional_enabled: null })])).toBe(false);
    expect(lacksJourneyEmails({ provider: "smtp", profile_id: "a" }, [sender("a", { transactional_enabled: false })])).toBe(
      false,
    );
    expect(lacksJourneyEmails(channel, null)).toBe(false);
  });

  it("translates known checks and shows unknown ones as they come", () => {
    expect(checkLabel("ok")).toBe("correcto");
    expect(checkLabel("not_probed")).toBe("not_probed");
    expect(checkLabel(undefined)).toBe("sin verificar");
  });
});
