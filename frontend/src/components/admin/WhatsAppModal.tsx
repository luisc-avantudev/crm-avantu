"use client";

import { type FormEvent, useEffect, useRef, useState } from "react";
import { toast } from "sonner";

import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate } from "@/lib/format";
import { useAction } from "@/lib/useAction";

import { REGIONAL, type Tenant } from "./data";

type Provider = "none" | "chatwoot" | "own";

type Connection = {
  provider: "chatwoot" | null;
  chatwoot: {
    base_url: string;
    account_id: number;
    token_hint: string;
    inbox_id: number;
    inbox_name: string;
    phone: string | null;
    connected_at: string;
  } | null;
};

type Inbox = { id: number; name: string; phone: string | null; is_whatsapp: boolean };

const PROVIDERS: { value: Provider; label: string; description: string; soon?: boolean }[] = [
  { value: "none", label: "Ninguno", description: "La empresa no ve conversaciones de WhatsApp en el CRM." },
  { value: "chatwoot", label: "Chatwoot", description: "Usa la cuenta de Chatwoot de la empresa: varios agentes y el mismo número en el teléfono." },
  { value: "own", label: "WhatsApp propio", description: "Conexión directa con Meta, sin Chatwoot. Aún no está desarrollada.", soon: true },
];

const inboxLabel = (inbox: Inbox) => `${inbox.name}${inbox.phone ? ` · ${inbox.phone}` : ""}${inbox.is_whatsapp ? "" : " (canal API)"}`;

/**
 * Which service handles a company's WhatsApp conversations: only the platform
 * administrator chooses it. The CRM checks the access before saving; the token
 * is stored encrypted and never shown again.
 */
export function WhatsAppModal({ tenant, onClose, onChanged }: { tenant: Tenant | null; onClose: () => void; onChanged: () => Promise<void> }) {
  const [connection, setConnection] = useState<Connection | null>(null);
  const [provider, setProvider] = useState<Provider>("none");
  const [inboxes, setInboxes] = useState<Inbox[] | null>(null);
  const [inbox, setInbox] = useState("");
  const form = useRef<HTMLFormElement>(null);
  const testing = useAction();
  const saving = useAction();
  const tenantId = tenant?.id;
  const busy = testing.pending || saving.pending;
  const saved = connection?.chatwoot ?? null;

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setConnection(null);
    setInboxes(null);
    setInbox("");
    if (tenantId === undefined) return;
    requestApi<{ data: Connection }>(`/admin/tenants/${tenantId}/whatsapp`)
      .then((result) => {
        setConnection(result.data);
        setProvider(result.data.provider ?? "none");
      })
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudo cargar la conexión de WhatsApp.")));
  }, [tenantId]);

  function close() {
    onClose();
    testing.clearError();
    saving.clearError();
  }

  function access() {
    const data = new FormData(form.current!);
    const text = (name: string) => String(data.get(name) ?? "").trim();
    return { base_url: text("base_url"), account_id: Number(text("account_id")), token: text("token") || null };
  }

  /** The inboxes belong to the access they were read with. */
  function accessChanged() {
    setInboxes(null);
    setInbox("");
  }

  async function test() {
    if (!tenant || !form.current?.reportValidity()) return;
    saving.clearError();
    await testing.run(async () => {
      const found = (await requestApi<{ data: Inbox[] }>(`/admin/tenants/${tenant.id}/whatsapp/inboxes`, { method: "POST", body: JSON.stringify(access()) })).data;
      setInboxes(found);
      const whatsapp = found.filter((item) => item.is_whatsapp);
      const current = found.find((item) => item.id === saved?.inbox_id) ?? (whatsapp.length === 1 ? whatsapp[0] : undefined);
      setInbox(current ? String(current.id) : "");
    });
  }

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!tenant) return;
    if (provider === "chatwoot" && !inboxes) {
      await test();
      return;
    }
    const ok = await saving.run(
      async () => {
        await requestApi(
          `/admin/tenants/${tenant.id}/whatsapp`,
          provider === "chatwoot"
            ? { method: "PUT", body: JSON.stringify({ provider, ...access(), inbox_id: Number(inbox) }) }
            : { method: "DELETE" },
        );
      },
      { success: provider === "chatwoot" ? `${tenant.name} quedó conectada con Chatwoot.` : `${tenant.name} quedó sin proveedor de WhatsApp.` },
    );
    if (ok) {
      close();
      await onChanged();
    }
  }

  const fieldError = (name: string) => testing.error?.field(name) ?? saving.error?.field(name);
  const error = testing.error ?? saving.error;

  return (
    <Modal
      open={tenant !== null}
      onClose={close}
      busy={busy}
      size="lg"
      title={tenant ? `WhatsApp · ${tenant.name}` : "WhatsApp"}
      description="Elige con qué servicio atiende la empresa sus conversaciones de WhatsApp. Las campañas y los recordatorios siguen saliendo por Bridge."
    >
      {connection === null ? (
        <p className="text-sm text-muted">Cargando…</p>
      ) : (
        <form ref={form} className="space-y-5" onSubmit={save}>
          <div className="grid gap-3 sm:grid-cols-3" role="radiogroup" aria-label="Proveedor de WhatsApp">
            {PROVIDERS.map((option) => (
              <button
                key={option.value}
                type="button"
                role="radio"
                aria-checked={provider === option.value}
                disabled={option.soon || busy}
                onClick={() => setProvider(option.value)}
                className={`flex flex-col rounded-lg border p-3 text-left transition disabled:cursor-not-allowed ${
                  provider === option.value ? "border-brand-600 bg-brand-50 ring-1 ring-brand-600" : "border-line bg-white enabled:hover:border-brand-300"
                }`}
              >
                <span className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 font-medium text-ink">
                  {option.label}
                  {option.soon && <span className="badge bg-slate-100 text-slate-600">Próximamente</span>}
                </span>
                <span className="mt-1 block text-xs text-muted">{option.description}</span>
              </button>
            ))}
          </div>

          {provider === "chatwoot" && (
            <>
              {saved && (
                <p className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                  Conectada a {saved.inbox_name}
                  {saved.phone ? ` (${saved.phone})` : ""} desde el {formatDate(saved.connected_at, { ...REGIONAL, currency: "COP" })}.
                </p>
              )}
              <div className="grid gap-4 sm:grid-cols-[1fr_9rem]" onChange={accessChanged}>
                <label className="field">
                  URL de Chatwoot
                  <input className="input font-mono" name="base_url" type="url" required autoComplete="off" placeholder="https://app.chatwoot.com" defaultValue={saved?.base_url} />
                  <FieldError message={fieldError("base_url")} />
                </label>
                <label className="field">
                  Número de cuenta
                  <input className="input font-mono" name="account_id" type="number" min="1" required defaultValue={saved?.account_id} />
                  <FieldError message={fieldError("account_id")} />
                </label>
                <label className="field sm:col-span-2">
                  Token de acceso
                  <input className="input font-mono" name="token" required={!saved} autoComplete="off" placeholder={saved ? `Guardado (${saved.token_hint}). Escribe otro para cambiarlo.` : ""} />
                  <span className="text-xs font-normal text-muted">
                    En Chatwoot: Configuración del perfil → Token de acceso. El número de cuenta está en la dirección, después de /accounts/. Usa un usuario creado para el CRM: las respuestas
                    enviadas desde aquí salen con su nombre.
                  </span>
                  <FieldError message={fieldError("token")} />
                </label>
              </div>
              {inboxes && inboxes.length > 0 && (
                <label className="field">
                  Bandeja de WhatsApp
                  <Select value={inbox} onChange={setInbox} placeholder="Elige una bandeja…" options={inboxes.map((item) => ({ value: String(item.id), label: inboxLabel(item) }))} />
                  <span className="text-xs font-normal text-muted">La empresa solo verá las conversaciones de esta bandeja.</span>
                  <FieldError message={fieldError("inbox_id")} />
                </label>
              )}
              {inboxes?.length === 0 && (
                <p className="error-text">El acceso funciona, pero ese usuario no tiene bandejas de WhatsApp en Chatwoot. Agrégalo como agente de la bandeja y prueba de nuevo.</p>
              )}
            </>
          )}

          {provider === "none" && saved && (
            <p className="text-sm text-muted">Al guardar se borra el token y la empresa deja de ver Conversaciones. En Chatwoot no cambia nada.</p>
          )}

          <ModalActions error={error && Object.keys(error.errors).length === 0 ? error.message : null}>
            <button type="button" className="btn-secondary" onClick={close} disabled={busy}>
              Cancelar
            </button>
            {provider === "chatwoot" && !inboxes ? (
              <ActionButton type="submit" pending={testing.pending} pendingLabel="Probando…">
                Probar y ver bandejas
              </ActionButton>
            ) : (
              <ActionButton type="submit" pending={saving.pending} pendingLabel="Guardando…" disabled={provider === "chatwoot" ? !inbox : connection.provider === null}>
                Guardar
              </ActionButton>
            )}
          </ModalActions>
        </form>
      )}
    </Modal>
  );
}
