import { describe, expect, it } from "vitest";

import { checkFile, contactLabel, CRM_CONVERSATION_STATUSES, type ConversationMessage, fillTemplate, mergeMessages, previewText } from "./conversations";

const message = (id: number, extra: Partial<ConversationMessage> = {}): ConversationMessage => ({
  id,
  content: `m${id}`,
  direction: "incoming",
  private: false,
  status: "sent",
  error: null,
  sender: null,
  created_at: null,
  attachments: [],
  ...extra,
});

describe("mergeMessages", () => {
  it("keeps order without duplicates and takes the newest delivery status", () => {
    const merged = mergeMessages([message(5), message(6)], [message(3), message(6, { status: "read" }), message(7)]);
    expect(merged.map((item) => item.id)).toEqual([3, 5, 6, 7]);
    expect(merged[2]!.status).toBe("read");
  });
});

describe("fillTemplate", () => {
  it("fills each variable and leaves the empty ones visible", () => {
    expect(fillTemplate("Hola {{nombre}}, tu pedido {{ pedido }}", { nombre: " Ana ", pedido: " " })).toBe("Hola Ana, tu pedido {{ pedido }}");
  });
});

describe("checkFile", () => {
  it("accepts what WhatsApp takes, with its size limits", () => {
    expect(checkFile({ name: "Catalogo.PDF", size: 1000 }).kind).toBe("document");
    expect(checkFile({ name: "foto.jpg", size: 6 * 1024 * 1024 }).error).toContain("5 MB");
    expect(checkFile({ name: "programa.exe", size: 10 }).error).toContain("no acepta");
  });
});

describe("statuses", () => {
  it("offers only the ones the CRM keeps when conversations go through Bridge", () => {
    expect(CRM_CONVERSATION_STATUSES.map((status) => status.value)).toEqual(["open", "resolved", "all"]);
  });
});

describe("labels", () => {
  it("falls back to the phone when the contact has no name", () => {
    expect(contactLabel({ contact_name: null, contact_phone: "+573001234567" })).toBe("+573001234567");
  });

  it("previews the last message", () => {
    expect(previewText({ last_message: null })).toBe("Sin mensajes");
    expect(previewText({ last_message: { content: "Hola", direction: "outgoing", has_attachments: false } })).toBe("Empresa: Hola");
    expect(previewText({ last_message: { content: "", direction: "incoming", has_attachments: true } })).toBe("Archivo adjunto");
  });
});
