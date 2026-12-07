"use client";

import { Copy, RefreshCw } from "lucide-react";
import { type FormEvent, useEffect, useState } from "react";
import { toast } from "sonner";

import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Notice } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

import type { SalesSettings } from "./types";

/** B2B settings: repurchase opportunities, quotes, where accepted quotes go and the web form. */
export function SalesSettingsModal({ open, onClose }: { open: boolean; onClose: () => void }) {
  const [settings, setSettings] = useState<SalesSettings | null>(null);
  const action = useAction();
  const rotateAction = useAction();

  useEffect(() => {
    if (!open) return;
    action.clearError();
    requestApi<{ data: SalesSettings }>("/sales/settings")
      .then((result) => setSettings(result.data))
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudieron cargar los ajustes de ventas.")));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = {
      repurchase_opportunities: form.get("repurchase_opportunities") === "on",
      grace_days: Number(form.get("grace_days")),
      max_days_overdue: Number(form.get("max_days_overdue")),
      close_in_days: Number(form.get("close_in_days")),
      quote_prefix: String(form.get("quote_prefix") ?? ""),
      quote_validity_days: Number(form.get("quote_validity_days")),
      default_tax_percent: Number(form.get("default_tax_percent")),
      quote_terms: String(form.get("quote_terms") ?? "") || null,
      order_destination: String(form.get("order_destination")),
      lead_form_enabled: form.get("lead_form_enabled") === "on",
    };
    const ok = await action.run(async () => setSettings((await requestApi<{ data: SalesSettings }>("/sales/settings", { method: "PUT", body: JSON.stringify(body) })).data), {
      success: "Ajustes de ventas guardados.",
    });
    if (ok && !body.lead_form_enabled) onClose();
  }

  async function rotate() {
    await rotateAction.run(async () => setSettings((await requestApi<{ data: SalesSettings }>("/sales/settings/rotate-form-token", { method: "POST" })).data), {
      success: "Token del formulario cambiado. Actualiza el formulario de tu sitio web.",
    });
  }

  const error = (field: string) => action.error?.field(field);
  const snippet = settings?.lead_form_token
    ? `<form action="${settings.lead_form_url}" method="post">\n  <input type="hidden" name="token" value="${settings.lead_form_token}">\n  <input name="name" required placeholder="Nombre">\n  <input name="company" placeholder="Empresa">\n  <input name="email" type="email" placeholder="Email">\n  <input name="phone" placeholder="Teléfono">\n  <textarea name="notes"></textarea>\n  <input name="website" style="display:none" tabindex="-1" autocomplete="off">\n  <button>Enviar</button>\n</form>`
    : "";

  return (
    <Modal open={open} onClose={onClose} busy={action.pending} size="lg" title="Ajustes de ventas B2B" description="Oportunidades automáticas, cotizaciones, destino de los pedidos y formulario web de leads.">
      {settings === null ? (
        <p className="text-sm text-muted">Cargando…</p>
      ) : (
        <form className="space-y-6" onSubmit={submit}>
          <fieldset className="grid gap-4 sm:grid-cols-3">
            <legend className="mb-2 text-sm font-semibold text-ink sm:col-span-3">Oportunidades por recompra vencida</legend>
            <label className="flex items-center gap-2 text-sm sm:col-span-3">
              <input type="checkbox" name="repurchase_opportunities" defaultChecked={settings.repurchase_opportunities} />
              Crear una oportunidad cuando una cuenta empresa pasa su fecha estimada de recompra
            </label>
            <NumberField name="grace_days" label="Días de gracia" value={settings.grace_days} min={0} max={90} error={error("grace_days")} />
            <NumberField name="max_days_overdue" label="Máximo de días vencida" value={settings.max_days_overdue} min={1} max={730} error={error("max_days_overdue")} />
            <NumberField name="close_in_days" label="Cierre estimado en (días)" value={settings.close_in_days} min={1} max={180} error={error("close_in_days")} />
          </fieldset>

          <fieldset className="grid gap-4 sm:grid-cols-3">
            <legend className="mb-2 text-sm font-semibold text-ink sm:col-span-3">Cotizaciones y pedidos</legend>
            <label className="field">
              Prefijo del número
              <input className="input" name="quote_prefix" required maxLength={12} defaultValue={settings.quote_prefix} />
              <FieldError message={error("quote_prefix")} />
            </label>
            <NumberField name="quote_validity_days" label="Vigencia (días)" value={settings.quote_validity_days} min={1} max={365} error={error("quote_validity_days")} />
            <label className="field">
              Impuesto por defecto (%)
              <input className="input" type="number" name="default_tax_percent" min={0} max={100} step="any" required defaultValue={settings.default_tax_percent} />
              <FieldError message={error("default_tax_percent")} />
            </label>
            <label className="field sm:col-span-3">
              Condiciones comerciales (salen en el PDF)
              <textarea className="input min-h-20" name="quote_terms" maxLength={10000} defaultValue={settings.quote_terms ?? ""} placeholder="Forma de pago, tiempos de entrega, garantía…" />
            </label>
            <div className="field sm:col-span-3">
              Al aceptar una cotización
              <Select
                name="order_destination"
                defaultValue={settings.order_destination}
                options={[
                  { value: "crm", label: "Crear el pedido en el CRM" },
                  { value: "erp", label: "Enviar el pedido al ERP por el conector", hint: settings.erp_orders_supported ? "" : "El conector no lo admite" },
                ]}
              />
              <span className="text-xs font-normal text-muted">
                El pedido en el CRM alimenta el historial, los ciclos y la analítica. Enviado al ERP, vuelve con la sincronización de órdenes. Actívalo en Integraciones y API.
              </span>
              <FieldError message={error("order_destination")} />
            </div>
          </fieldset>

          <fieldset className="space-y-3">
            <legend className="mb-2 text-sm font-semibold text-ink">Formulario web de leads</legend>
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" name="lead_form_enabled" defaultChecked={settings.lead_form_enabled} />
              Recibir leads del formulario de contacto de tu sitio web
            </label>
            {settings.lead_form_enabled && settings.lead_form_token && (
              <div className="space-y-2">
                <Notice>
                  El sitio envía el formulario a <code className="break-all">{settings.lead_form_url}</code> con el token (campo <code>token</code> o encabezado <code>X-Form-Token</code>). El campo oculto
                  <code> website</code> atrapa bots.
                </Notice>
                <pre className="max-h-48 overflow-auto rounded-lg bg-brand-950 p-3 text-xs text-brand-50">{snippet}</pre>
                <div className="flex gap-2">
                  <button type="button" className="btn-secondary" onClick={() => void navigator.clipboard.writeText(snippet).then(() => toast.success("Código copiado."))}>
                    <Copy className="size-4" />
                    Copiar código
                  </button>
                  <ActionButton type="button" className="btn-ghost" pending={rotateAction.pending} icon={<RefreshCw className="size-4" />} onClick={() => void rotate()}>
                    Cambiar token
                  </ActionButton>
                </div>
              </div>
            )}
          </fieldset>

          <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
            <button type="button" className="btn-secondary" onClick={onClose} disabled={action.pending}>
              Cerrar
            </button>
            <ActionButton pending={action.pending} pendingLabel="Guardando…">
              Guardar
            </ActionButton>
          </ModalActions>
        </form>
      )}
    </Modal>
  );
}

function NumberField({ name, label, value, min, max, error }: { name: string; label: string; value: number; min: number; max: number; error?: string }) {
  return (
    <label className="field">
      {label}
      <input className="input" type="number" name={name} min={min} max={max} required defaultValue={value} />
      <FieldError message={error} />
    </label>
  );
}
