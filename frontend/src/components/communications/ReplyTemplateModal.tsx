"use client";

import { SendHorizontal } from "lucide-react";
import { type FormEvent, useEffect, useState } from "react";

import { ActionButton, Spinner } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Notice } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { type ConversationMessage, fillTemplate, type ReplyTemplate } from "@/lib/conversations";
import { useAction } from "@/lib/useAction";

/** Writes to a customer with a template approved by Meta, the only way after 24 hours without a message from them. */
export function ReplyTemplateModal({
  conversationId,
  onClose,
  onSent,
}: {
  conversationId: number;
  onClose: () => void;
  onSent: (message: ConversationMessage) => void;
}) {
  const [templates, setTemplates] = useState<ReplyTemplate[] | null>(null);
  const [hidden, setHidden] = useState(0);
  const [error, setError] = useState<string | null>(null);
  const [chosen, setChosen] = useState<ReplyTemplate | null>(null);
  const [values, setValues] = useState<Record<string, string>>({});
  const sending = useAction();

  useEffect(() => {
    requestApi<{ data: ReplyTemplate[]; meta: { hidden: number } }>(`/conversations/${conversationId}/templates`)
      .then((result) => {
        setTemplates(result.data);
        setHidden(result.meta.hidden);
      })
      .catch((caught) => setError(errorMessage(caught, "No se pudieron cargar las plantillas aprobadas.")));
  }, [conversationId]);

  function choose(id: string) {
    const template = templates?.find((item) => item.id === id) ?? null;
    setChosen(template);
    setValues(Object.fromEntries((template?.variables ?? []).map((variable) => [variable.name, variable.value])));
  }

  async function send(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!chosen) return;
    await sending.run(
      async () => {
        const result = await requestApi<{ data: ConversationMessage }>(`/conversations/${conversationId}/template`, {
          method: "POST",
          body: JSON.stringify({ template_id: chosen.id, values }),
        });
        onSent(result.data);
      },
      { fallback: "No se pudo enviar la plantilla." },
    );
  }

  const incomplete = chosen?.variables.some((variable) => !values[variable.name]?.trim());

  return (
    <Modal
      open
      onClose={onClose}
      busy={sending.pending}
      title="Escribir con plantilla"
      description="Si el cliente no ha escrito en las últimas 24 horas, WhatsApp solo acepta plantillas aprobadas por Meta."
    >
      <form onSubmit={(event) => void send(event)} className="space-y-4">
        {error && <Notice tone="error">{error}</Notice>}
        {templates === null && !error && (
          <p className="flex items-center gap-2 text-sm text-muted">
            <Spinner /> Cargando plantillas…
          </p>
        )}
        {templates?.length === 0 && (
          <Notice>No hay plantillas aprobadas que se puedan enviar desde aquí. Créalas en Comunicaciones → WhatsApp aprobadas (Meta).</Notice>
        )}
        {templates !== null && templates.length > 0 && (
          <label className="field">
            Plantilla
            <Select
              options={templates.map((template) => ({ value: template.id, label: `${template.name} · ${template.language}` }))}
              value={chosen?.id ?? ""}
              placeholder="Elige la plantilla"
              disabled={sending.pending}
              onChange={choose}
            />
          </label>
        )}
        {hidden > 0 && (
          <p className="text-xs text-muted">
            {hidden === 1 ? "No se muestra 1 plantilla" : `No se muestran ${hidden} plantillas`} con archivo, enlace variable o variables numeradas: todavía no se
            envían desde aquí.
          </p>
        )}
        {chosen?.variables.map((variable) => (
          <label key={variable.name} className="field">
            {variable.name.replaceAll("_", " ")}
            <input
              className="input"
              maxLength={1024}
              value={values[variable.name] ?? ""}
              disabled={sending.pending}
              placeholder={variable.example ? `Ejemplo: ${variable.example}` : undefined}
              onChange={(event) => setValues({ ...values, [variable.name]: event.target.value })}
            />
          </label>
        ))}
        {chosen && (
          <div>
            <p className="text-sm font-medium text-ink">Así le llega</p>
            <p className="mt-1 whitespace-pre-wrap rounded-lg bg-canvas p-3 text-sm">{fillTemplate(chosen.text, values)}</p>
          </div>
        )}
        <ModalActions error={incomplete ? "Completa todos los datos: WhatsApp no acepta espacios vacíos." : undefined}>
          <button type="button" className="btn-secondary" onClick={onClose} disabled={sending.pending}>
            Cancelar
          </button>
          <ActionButton
            type="submit"
            pending={sending.pending}
            pendingLabel="Enviando…"
            disabled={!chosen || incomplete}
            icon={<SendHorizontal className="size-4" aria-hidden="true" />}
          >
            Enviar plantilla
          </ActionButton>
        </ModalActions>
      </form>
    </Modal>
  );
}
