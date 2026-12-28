"use client";

import { useState } from "react";

import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Notice, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { requestApi } from "@/lib/api/client";
import {
  type EmailChannel,
  type EmailProvider,
  lacksJourneyEmails,
  senderProblem,
  type SenderProfile,
  usableSenders,
} from "@/lib/emailChannel";
import { useAction } from "@/lib/useAction";

const OPTIONS: { value: EmailProvider; title: string; help: string }[] = [
  {
    value: "smtp",
    title: "SMTP",
    help: "Tu propio servidor de correo. Llega a toda la población y admite todos los datos del cliente.",
  },
  {
    value: "mailrelay",
    title: "Mailrelay",
    help: "Tu cuenta de Mailrelay. Llega a un grupo de contactos de esa cuenta y solo admite nombre y correo.",
  },
];

/** The company's preferred email channel and its default sender. */
export function EmailChannelPanel({
  channel,
  senders,
  canManage,
  onSaved,
}: {
  channel: EmailChannel;
  /** Senders of each channel; null when they could not be read. */
  senders: Record<EmailProvider, SenderProfile[] | null>;
  canManage: boolean;
  onSaved: (channel: EmailChannel) => void;
}) {
  const [draft, setDraft] = useState(channel);
  const saving = useAction();
  const list = senders[draft.provider];
  const usable = usableSenders(draft.provider, list);
  const problem = senderProblem(channel, senders[channel.provider]);
  const changed = draft.provider !== channel.provider || draft.profile_id !== channel.profile_id;

  async function save() {
    await saving.run(
      async () => {
        const result = await requestApi<{ data: EmailChannel }>("/communications/bridge/email-channel", {
          method: "PUT",
          body: JSON.stringify(draft),
        });
        onSaved(result.data);
      },
      { success: "Canal de correo guardado." },
    );
  }

  return (
    <Panel
      title="Canal de correo"
      description="Por dónde envía la empresa sus correos y con qué remitente. Los recorridos siempre usan el remitente por defecto; cada campaña puede cambiarlo."
    >
      <div className="space-y-4 text-sm">
        <div className="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Canal de correo">
          {OPTIONS.map((option) => (
            <label
              key={option.value}
              className={`flex cursor-pointer gap-3 rounded-xl border p-4 ${draft.provider === option.value ? "border-brand-500 bg-brand-50" : "border-line"}`}
            >
              <input
                type="radio"
                name="email_provider"
                className="mt-1"
                value={option.value}
                checked={draft.provider === option.value}
                disabled={!canManage || saving.pending}
                onChange={() => {
                  saving.clearError();
                  setDraft(
                    option.value === channel.provider
                      ? channel
                      : { provider: option.value, profile_id: usableSenders(option.value, senders[option.value])[0]?.id ?? null },
                  );
                }}
              />
              <span>
                <span className="block font-semibold text-ink">{option.title}</span>
                <span className="text-muted">{option.help}</span>
              </span>
            </label>
          ))}
        </div>
        {problem && !changed && <Notice tone="error">{problem}</Notice>}
        {draft.provider === "mailrelay" && (
          <Notice>
            Las campañas nuevas empiezan con esta cuenta y piden el grupo de contactos. Para usar datos como la mascota, o un
            enlace de formulario, elige un remitente SMTP en esa campaña.
          </Notice>
        )}
        {lacksJourneyEmails(draft, list) && (
          <Notice tone="error">
            Esta cuenta de Mailrelay no tiene habilitado el correo individual: las campañas salen, pero los correos de los
            recorridos fallarán. Actívalo en Mailrelay y vuelve a verificar la cuenta.
          </Notice>
        )}
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div className="field w-full sm:w-96">
            Remitente por defecto
            <Select
              key={draft.provider}
              aria-label="Remitente por defecto"
              disabled={!canManage || saving.pending || usable.length === 0}
              options={usable.map((item) => ({ value: item.id, label: `${item.name} · ${item.from_email}` }))}
              value={draft.profile_id ?? ""}
              placeholder={
                usable.length > 0
                  ? "Elige el remitente"
                  : draft.provider === "mailrelay"
                    ? "Conecta primero una cuenta de Mailrelay"
                    : "Crea primero un remitente SMTP"
              }
              onChange={(value) => setDraft({ ...draft, profile_id: value || null })}
            />
            <FieldError message={saving.error?.field("profile_id")} />
          </div>
          {canManage && (
            <ActionButton
              type="button"
              pending={saving.pending}
              pendingLabel="Guardando…"
              disabled={!changed || (draft.provider === "mailrelay" && !draft.profile_id)}
              onClick={() => void save()}
            >
              Guardar canal
            </ActionButton>
          )}
        </div>
      </div>
    </Panel>
  );
}
