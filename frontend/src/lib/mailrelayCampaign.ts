import type { EmailProvider } from "@/lib/emailChannel";

/** The only variables Mailrelay replaces; {{correo}} exists only there. */
export const MAILRELAY_VARIABLES = ["nombre", "correo"];

export type MailrelayGroup = { id: number; name: string };
/** How many recipients are active contacts of the Mailrelay group, and how many stay out. */
export type EmailAudience = { eligible: number; excluded: number };

/** SMTP senders and Mailrelay accounts share one list, so each value says which one it is. */
export const senderValue = (provider: EmailProvider, id: string) => `${provider}:${id}`;

export function parseSender(value: string): { provider: EmailProvider; id: string } | null {
  const match = /^(smtp|mailrelay):(.+)$/.exec(value);
  return match ? { provider: match[1] as EmailProvider, id: match[2] } : null;
}

/** The sender fields of the campaign request: an SMTP sender, or a Mailrelay account and its group. */
export function senderFields(sender: string, group: MailrelayGroup | null) {
  const chosen = parseSender(sender);
  return chosen?.provider === "mailrelay"
    ? { email_provider_profile_id: chosen.id, email_audience_id: group?.id ?? null, email_audience_name: group?.name ?? null }
    : { smtp_profile_id: chosen?.id ?? null };
}

/** What the group check means for the send, in one sentence. */
export function audienceSummary({ eligible, excluded }: EmailAudience): string {
  if (eligible === 0)
    return "Ninguno de los destinatarios está activo en el grupo de Mailrelay: la campaña no le llegaría a nadie.";
  const reached = `Le llega a ${eligible.toLocaleString("es-CO")} ${eligible === 1 ? "persona" : "personas"}.`;
  if (excluded === 0) return `${reached} Todos los destinatarios están activos en el grupo de Mailrelay.`;
  return excluded === 1
    ? `${reached} 1 queda por fuera porque no está activa en el grupo de Mailrelay.`
    : `${reached} ${excluded.toLocaleString("es-CO")} quedan por fuera porque no están activas en el grupo de Mailrelay.`;
}

/** Bridge's pause codes in plain words; the rest are shown as they come. */
export function pauseReason(reason: string): string {
  return reason.includes("MAILRELAY_ACCOUNT_UNDER_REVIEW")
    ? "Mailrelay tiene la cuenta en revisión y no envió la campaña. Bridge no la reintenta sola: cuando Mailrelay apruebe la cuenta, crea la campaña de nuevo."
    : reason;
}
