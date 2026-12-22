"use client";

import { type FormEvent, useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";

import { ActionButton, FieldError } from "@/components/ui/feedback";
import { ModalActions } from "@/components/ui/Modal";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate } from "@/lib/format";
import { useAction } from "@/lib/useAction";

import { REGIONAL } from "./data";
import { type TenantPanelProps, useReportBusy } from "./modals";

type Provider = "none" | "chatwoot" | "bridge" | "own";

type Connection = {
  provider: "chatwoot" | "bridge" | null;
  chatwoot: {
    base_url: string;
    account_id: number;
    token_hint: string;
    inbox_id: number;
    inbox_name: string;
    phone: string | null;
    connected_at: string;
  } | null;
  bridge: { phone_number_id: string; name: string; phone: string | null; connected_at: string; instant: boolean } | null;
};

type Inbox = { id: number; name: string; phone: string | null; is_whatsapp: boolean };
type Line = { id: string; name: string | null; phone: string | null };

const PROVIDERS: { value: Provider; label: string; description: string; soon?: boolean }[] = [
  { value: "none", label: "Ninguno", description: "La empresa no ve conversaciones de WhatsApp en el CRM." },
  { value: "chatwoot", label: "Chatwoot", description: "Usa la cuenta de Chatwoot de la empresa: varios agentes y el mismo número en el teléfono." },
  { value: "bridge", label: "Bridge", description: "Usa la misma clave de Bridge de las campañas. Las conversaciones se guardan y se responden en el CRM." },
  { value: "own", label: "WhatsApp propio", description: "Conexión directa con Meta, sin Chatwoot. Aún no está desarrollada.", soon: true },
];

const lineLabel = (line: Line) => [line.name, line.phone].filter(Boolean).join(" · ") || line.id;
const inboxLabel = (inbox: Inbox) => `${inbox.name}${inbox.phone ? ` · ${inbox.phone}` : ""}${inbox.is_whatsapp ? "" : " (canal API)"}`;

/**
 * Which service handles a company's WhatsApp conversations: only the platform
 * administrator chooses it. The CRM checks the access before saving; the token
 * is stored encrypted and never shown again. Bridge needs no access of its own:
 * it uses the key saved in the Bridge tab.
 */
export function WhatsAppPanel({ tenant, onBusyChange, onChanged, onClose }: TenantPanelProps) {
  const [connection, setConnection] = useState<Connection | null>(null);
  const [provider, setProvider] = useState<Provider>("none");
  const [inboxes, setInboxes] = useState<Inbox[] | null>(null);
  const [inbox, setInbox] = useState("");
  const [lines, setLines] = useState<Line[] | null>(null);
  const [linesError, setLinesError] = useState<string | null>(null);
  const [line, setLine] = useState("");
  const form = useRef<HTMLFormElement>(null);
  const testing = useAction();
  const saving = useAction();
  const tenantId = tenant.id;
  const busy = testing.pending || saving.pending;
  useReportBusy(busy, onBusyChange);
  const saved = connection?.chatwoot ?? null;
  const savedLine = connection?.bridge ?? null;

  const load = useCallback(async () => {
    setConnection(null);
    setInboxes(null);
    setInbox("");
    setLines(null);
    try {
      const result = (await requestApi<{ data: Connection }>(`/admin/tenants/${tenantId}/whatsapp`)).data;
      setConnection(result);
      setProvider(result.provider ?? "none");
      setLine(result.bridge?.phone_number_id ?? "");
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo cargar la conexión de WhatsApp."));
    }
  }, [tenantId]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  // The lines of the saved Bridge key, once that option is open.
  const needsLines = connection !== null && provider === "bridge" && lines === null;
  useEffect(() => {
    if (!needsLines) return;
    let current = true;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setLinesError(null);
    requestApi<{ data: Line[] }>(`/admin/tenants/${tenantId}/whatsapp/lines`)
      .then(({ data }) => {
        if (!current) return;
        setLines(data);
        setLine((chosen) => chosen || (data.length === 1 ? data[0]!.id : ""));
      })
      .catch((caught: unknown) => {
        if (current) setLinesError(errorMessage(caught, "No se pudieron cargar las líneas de Bridge."));
      });
    return () => {
      current = false;
    };
  }, [needsLines, tenantId]);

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
    if (!form.current?.reportValidity()) return;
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
            : provider === "bridge"
              ? { method: "PUT", body: JSON.stringify({ provider, phone_number_id: line }) }
              : { method: "DELETE" },
        );
      },
      {
        success:
          provider === "none"
            ? `${tenant.name} quedó sin proveedor de WhatsApp.`
            : `${tenant.name} quedó conectada con ${provider === "bridge" ? "Bridge" : "Chatwoot"}.`,
      },
    );
    if (ok) {
      await Promise.all([load(), onChanged()]);
    }
  }

  const fieldError = (name: string) => testing.error?.field(name) ?? saving.error?.field(name);
  const error = testing.error ?? saving.error;

  return connection === null ? (
    <p className="text-sm text-muted">Cargando…</p>
  ) : (
    <form ref={form} className="flex flex-1 flex-col gap-5" onSubmit={save}>
      <div className="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Proveedor de WhatsApp">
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
              <input
                className="input font-mono"
                name="account_id"
                inputMode="numeric"
                autoComplete="off"
                pattern="0*[1-9][0-9]*"
                title="Solo números, mayor que cero."
                required
                defaultValue={saved?.account_id}
                onChange={(event) => {
                  const digits = event.target.value.replace(/\D/g, "");
                  if (digits !== event.target.value) event.target.value = digits;
                }}
              />
            </label>
            {fieldError("account_id") && (
              <div className="-mt-2 sm:col-span-2">
                <FieldError message={fieldError("account_id")} />
              </div>
            )}
            <label className="field sm:col-span-2">
              Token de acceso
              <input className="input font-mono" name="token" required={!saved} autoComplete="off" placeholder={saved ? `Guardado (${saved.token_hint}). Escribe otro para cambiarlo.` : ""} />
              <span className="text-xs font-normal text-muted">
                En Chatwoot: Configuración del perfil → Token de acceso. El número de cuenta no es el teléfono: está en la dirección de Chatwoot, después de /accounts/ (por ejemplo, 1). Usa un usuario creado para el CRM: las respuestas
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

      {provider === "bridge" && (
        <>
          {savedLine && (
            <p className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
              Conectada a {lineLabel({ id: savedLine.phone_number_id, name: savedLine.name, phone: savedLine.phone })} desde el{" "}
              {formatDate(savedLine.connected_at, { ...REGIONAL, currency: "COP" })}.{" "}
              {savedLine.instant ? "Bridge avisa cada mensaje al instante." : "Los mensajes se consultan cada minuto, porque este CRM no tiene una dirección pública con HTTPS."}
            </p>
          )}
          {linesError ? (
            <p className="error-text">{linesError}</p>
          ) : lines === null ? (
            <p className="text-sm text-muted">Cargando las líneas de Bridge…</p>
          ) : lines.length === 0 ? (
            <p className="error-text">La clave de Bridge de la empresa no tiene líneas de WhatsApp autorizadas.</p>
          ) : (
            <label className="field">
              Línea de WhatsApp
              <Select value={line} onChange={setLine} placeholder="Elige una línea…" options={lines.map((item) => ({ value: item.id, label: lineLabel(item) }))} />
              <span className="text-xs font-normal text-muted">
                Se guardan los mensajes que lleguen desde que la conectas. El historial anterior y las conversaciones de Chatwoot no se copian.
              </span>
              <FieldError message={fieldError("phone_number_id")} />
            </label>
          )}
        </>
      )}

      {provider === "none" && savedLine && (
        <p className="text-sm text-muted">Al guardar, la empresa deja de ver y recibir conversaciones. Las campañas siguen saliendo por Bridge.</p>
      )}

      {provider === "none" && saved && (
        <p className="text-sm text-muted">Al guardar se borra el token y la empresa deja de ver Conversaciones. En Chatwoot no cambia nada.</p>
      )}

      <div className="mt-auto">
        <ModalActions error={error && Object.keys(error.errors).length === 0 ? error.message : null}>
          <button type="button" className="btn-secondary" onClick={onClose} disabled={busy}>
            Cerrar
          </button>
          {provider === "chatwoot" && !inboxes ? (
            <ActionButton type="submit" pending={testing.pending} pendingLabel="Probando…">
              Probar y ver bandejas
            </ActionButton>
          ) : (
            <ActionButton type="submit" pending={saving.pending} pendingLabel="Guardando…" disabled={provider === "chatwoot" ? !inbox : provider === "bridge" ? !line || !lines : connection.provider === null}>
              Guardar
            </ActionButton>
          )}
        </ModalActions>
      </div>
    </form>
  );
}
