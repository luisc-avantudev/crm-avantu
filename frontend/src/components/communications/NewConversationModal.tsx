"use client";

import { MessageCirclePlus } from "lucide-react";
import { type FormEvent, useRef, useState } from "react";

import { AccountSelect } from "@/components/sales/AccountSelect";
import { ActionButton } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { accountPhones, type Conversation, type PhoneOwner } from "@/lib/conversations";
import { useAction } from "@/lib/useAction";

/** Opens the conversation with a customer who has not written. Nothing is sent until the agent chooses a template. */
export function NewConversationModal({ onClose, onStarted }: { onClose: () => void; onStarted: (conversation: Conversation) => void }) {
  const [account, setAccount] = useState("");
  const [phones, setPhones] = useState<{ value: string; label: string }[]>([]);
  const [phone, setPhone] = useState("");
  const [hint, setHint] = useState<string | null>(null);
  const latest = useRef("");
  const starting = useAction();

  async function choose(id: string) {
    latest.current = id;
    setAccount(id);
    setPhones([]);
    setPhone("");
    setHint(null);
    if (!id) return;
    try {
      const result = await requestApi<{ data: PhoneOwner }>(`/accounts/${id}`);
      if (latest.current !== id) return;
      const found = accountPhones(result.data);
      setPhones(found);
      setPhone(found[0]?.value ?? "");
      if (found.length === 0) setHint("Este cliente no tiene teléfono en el CRM. Escríbelo aquí.");
    } catch (caught) {
      if (latest.current === id) setHint(errorMessage(caught, "No se pudo leer el teléfono del cliente. Escríbelo aquí."));
    }
  }

  async function start(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    await starting.run(
      async () => {
        const result = await requestApi<{ data: Conversation }>("/conversations", { method: "POST", body: JSON.stringify({ phone: phone.trim() }) });
        onStarted(result.data);
      },
      { fallback: "No se pudo abrir la conversación." },
    );
  }

  return (
    <Modal
      open
      onClose={onClose}
      busy={starting.pending}
      title="Nueva conversación"
      description="Busca un cliente o escribe su celular. Después eliges la plantilla con la que le escribes."
    >
      <form onSubmit={(event) => void start(event)} className="space-y-4">
        <label className="field">
          Cliente (opcional)
          <AccountSelect value={account} onChange={(value) => void choose(value)} disabled={starting.pending} placeholder="Busca un cliente…" />
        </label>
        {phones.length > 1 && (
          <label className="field">
            Teléfonos del cliente
            <Select options={phones} value={phones.some((option) => option.value === phone) ? phone : ""} onChange={setPhone} disabled={starting.pending} />
          </label>
        )}
        <label className="field">
          Celular
          <input
            className="input"
            type="tel"
            required
            maxLength={40}
            value={phone}
            disabled={starting.pending}
            placeholder="300 123 4567"
            onChange={(event) => setPhone(event.target.value)}
          />
          <span className="text-xs font-normal text-muted">{hint ?? "Si es de otro país, empieza con + y el indicativo."}</span>
        </label>
        <ModalActions>
          <button type="button" className="btn-secondary" onClick={onClose} disabled={starting.pending}>
            Cancelar
          </button>
          <ActionButton
            type="submit"
            pending={starting.pending}
            pendingLabel="Abriendo…"
            disabled={!phone.trim()}
            icon={<MessageCirclePlus className="size-4" aria-hidden="true" />}
          >
            Abrir conversación
          </ActionButton>
        </ModalActions>
      </form>
    </Modal>
  );
}
