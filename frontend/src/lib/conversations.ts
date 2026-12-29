/** WhatsApp conversations of the company's provider (GET /conversations). */
export type Conversation = {
  id: number;
  status: string;
  contact_name: string | null;
  contact_phone: string | null;
  assignee: string | null;
  /** CRM user who answers it; null in Chatwoot, whose agents are not CRM users. */
  assignee_id: number | null;
  unread_count: number;
  can_reply: boolean;
  last_activity_at: string | null;
  last_message: { content: string; direction: string; has_attachments: boolean } | null;
  account: { id: number; name: string } | null;
};

export type ConversationMessage = {
  id: number;
  content: string | null;
  direction: "incoming" | "outgoing" | "activity";
  private: boolean;
  status: string | null;
  error: string | null;
  sender: string | null;
  created_at: string | null;
  /** Without an address the CRM only knows that a file came (Bridge cannot download them yet). */
  attachments: { type: string; url: string | null; name: string | null }[];
};

export const CONVERSATION_STATUSES = [
  { value: "open", label: "Abiertas" },
  { value: "pending", label: "Pendientes" },
  { value: "snoozed", label: "Pospuestas" },
  { value: "resolved", label: "Resueltas" },
  { value: "all", label: "Todas" },
];

/** Conversations kept in the CRM (Bridge) are only open or resolved. */
export const CRM_CONVERSATION_STATUSES = CONVERSATION_STATUSES.filter((status) => ["open", "resolved", "all"].includes(status.value));

export const ASSIGNED_FILTERS = [
  { value: "", label: "Todas", count: "all" },
  { value: "any", label: "Asignadas", count: "assigned" },
  { value: "none", label: "Sin asignar", count: "none" },
] as const;

/** A template approved by Meta with its variables filled for one customer (GET /conversations/{id}/templates). */
export type ReplyTemplate = {
  id: string;
  name: string;
  language: string;
  text: string;
  variables: { name: string; value: string; example: string | null }[];
};

/** The text the customer gets; a variable still empty stays visible. */
export function fillTemplate(text: string, values: Record<string, string>): string {
  return text.replace(/{{\s*([a-z][a-z0-9_]*)\s*}}/g, (placeholder, name: string) => values[name]?.trim() || placeholder);
}

/** What WhatsApp accepts; the API checks the content and the size again. */
export const SENDABLE_FILES: Record<string, { extensions: string[]; maxMb: number }> = {
  image: { extensions: ["jpg", "jpeg", "png"], maxMb: 5 },
  audio: { extensions: ["mp3", "m4a", "aac", "amr", "ogg"], maxMb: 16 },
  video: { extensions: ["mp4", "3gp"], maxMb: 16 },
  document: { extensions: ["pdf", "txt", "doc", "docx", "xls", "xlsx", "ppt", "pptx"], maxMb: 16 },
};

export const SENDABLE_EXTENSIONS = Object.values(SENDABLE_FILES)
  .flatMap((kind) => kind.extensions.map((extension) => `.${extension}`))
  .join(",");

/** The kind a file is sent as, or why it can't be sent. */
export function checkFile(file: { name: string; size: number }): { kind: string; error: null } | { kind: null; error: string } {
  const extension = file.name.split(".").pop()?.toLowerCase() ?? "";
  const found = Object.entries(SENDABLE_FILES).find(([, rule]) => rule.extensions.includes(extension));
  if (!found) return { kind: null, error: "WhatsApp no acepta este tipo de archivo. Usa JPG, PNG, PDF, Word, Excel, PowerPoint, TXT, MP3, M4A, OGG o MP4." };
  const [kind, rule] = found;
  if (file.size > rule.maxMb * 1024 * 1024) return { kind: null, error: `El archivo es muy pesado para WhatsApp: el máximo es ${rule.maxMb} MB.` };
  return { kind, error: null };
}

export const FILE_LABELS: Record<string, string> = { image: "Imagen", sticker: "Sticker", audio: "Audio", video: "Video", document: "Documento" };

export const DELIVERY_LABELS: Record<string, string> = { queued: "Enviando", sent: "Enviado", delivered: "Entregado", read: "Leído", failed: "No se entregó" };

export function contactLabel(conversation: Pick<Conversation, "contact_name" | "contact_phone">): string {
  return conversation.contact_name ?? conversation.contact_phone ?? "Contacto sin nombre";
}

/** One line with the last message for the list. */
export function previewText(conversation: Pick<Conversation, "last_message">): string {
  const last = conversation.last_message;
  if (last === null) return "Sin mensajes";
  const text = last.content || (last.has_attachments ? "Archivo adjunto" : "Mensaje sin texto");
  return last.direction === "outgoing" ? `Empresa: ${text}` : text;
}

/** Joins pages and refreshes by id (the newest copy wins, so delivery updates show), oldest first. */
export function mergeMessages(current: readonly ConversationMessage[], incoming: readonly ConversationMessage[]): ConversationMessage[] {
  const byId = new Map(current.map((message) => [message.id, message]));
  for (const message of incoming) byId.set(message.id, message);
  return [...byId.values()].sort((a, b) => a.id - b.id);
}

export type PhoneOwner = { phone: string | null; contacts?: { first_name: string; last_name?: string | null; phone: string | null }[] };

/** The different phones of a customer: their own first, then their contacts'. */
export function accountPhones(account: PhoneOwner): { value: string; label: string }[] {
  const all = [
    { phone: account.phone, owner: "Cuenta" },
    ...(account.contacts ?? []).map((contact) => ({ phone: contact.phone, owner: [contact.first_name, contact.last_name].filter(Boolean).join(" ") })),
  ];
  const seen = new Set<string>();
  return all.flatMap(({ phone, owner }) => {
    const key = phone?.replace(/\D/g, "").slice(-10) ?? "";
    if (!phone || !key || seen.has(key)) return [];
    seen.add(key);
    return [{ value: phone, label: `${phone} · ${owner}` }];
  });
}
