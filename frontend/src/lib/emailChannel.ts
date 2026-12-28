export type EmailProvider = "smtp" | "mailrelay";
export type EmailChannel = { provider: EmailProvider; profile_id: string | null };
export type SenderProfile = {
  id: string;
  name: string;
  from_email: string;
  active: boolean;
  marketing_enabled?: boolean | null;
  transactional_enabled?: boolean | null;
};
export type MailrelayProfile = SenderProfile & {
  account_host: string | null;
  from_name: string | null;
  transactional_enabled: boolean | null;
  verification: Partial<Record<"key" | "marketing" | "transactional" | "send_permission", string>> | null;
};

/** Senders a channel may use for campaigns: active and, in Mailrelay, enabled for marketing. */
export function usableSenders(provider: EmailProvider, senders: SenderProfile[] | null): SenderProfile[] {
  return (senders ?? []).filter((item) => item.active && (provider === "smtp" || item.marketing_enabled !== false));
}

/** Why the saved default sender no longer works, or null. Says nothing when the senders could not be read. */
export function senderProblem(channel: EmailChannel, senders: SenderProfile[] | null): string | null {
  if (senders === null) return null;
  if (channel.profile_id === null) {
    return channel.provider === "mailrelay" ? "Elige la cuenta de Mailrelay que se usará como remitente." : null;
  }
  return usableSenders(channel.provider, senders).some((item) => item.id === channel.profile_id)
    ? null
    : "El remitente por defecto está inactivo o ya no existe. Elige otro.";
}

/** Whether the journeys can't use this sender: a Mailrelay account without individual emails enabled. */
export function lacksJourneyEmails(channel: EmailChannel, senders: SenderProfile[] | null): boolean {
  return (
    channel.provider === "mailrelay" &&
    (senders ?? []).some((item) => item.id === channel.profile_id && item.transactional_enabled === false)
  );
}

/** Bridge does not document these values: the known ones are translated, the rest are shown as they come. */
const CHECKS: Record<string, string> = {
  ok: "correcto",
  valid: "correcto",
  verified: "correcto",
  available: "disponible",
  enabled: "disponible",
  disabled: "desactivado",
  unverified: "sin verificar",
  unknown: "sin confirmar",
  pending: "pendiente",
  failed: "falló",
  invalid: "no válida",
  denied: "sin permiso",
  forbidden: "sin permiso",
};

export function checkLabel(value: string | undefined): string {
  return value ? (CHECKS[value.toLowerCase()] ?? value) : "sin verificar";
}
