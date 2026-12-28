"use client";

import { type FormEvent, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { InvoiceTable, SubscriptionFacts } from "@/components/saas/InvoiceTable";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate, formatMoney } from "@/lib/format";
import {
  type Billing,
  calendarDate,
  CYCLE_LABELS,
  type Invoice,
  MODULE_LABELS,
  type PackSummary,
  type PlanCatalogEntry,
  plansForPack,
} from "@/lib/saas";
import { useAction } from "@/lib/useAction";

import { REGIONAL, type Tenant } from "./data";

/** A panel of the company settings modal; it says when a request is running so the modal can't be closed. */
export type TenantPanelProps = {
  tenant: Tenant;
  onBusyChange: (busy: boolean) => void;
  onChanged: () => Promise<void>;
  onClose: () => void;
};

export function useReportBusy(busy: boolean, onBusyChange: (busy: boolean) => void) {
  useEffect(() => onBusyChange(busy), [busy, onBusyChange]);
}

/** A tenant's subscription: facts, price and cycle, invoices with payment and void actions. */
export function BillingPanel({ tenant, onBusyChange, onChanged }: Omit<TenantPanelProps, "onClose">) {
  const [billing, setBilling] = useState<Billing | null>(null);
  const [action, setAction] = useState<{ invoice: Invoice; kind: "pay" | "void" } | null>(null);
  const saving = useAction();
  const acting = useAction();
  const tenantId = tenant.id;
  useReportBusy(saving.pending || acting.pending, onBusyChange);

  const load = useCallback(async () => {
    try {
      setBilling((await requestApi<{ data: Billing }>(`/admin/tenants/${tenantId}/billing`)).data);
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo cargar la suscripción."));
    }
  }, [tenantId]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setBilling(null);
    setAction(null);
    void load();
  }, [load]);

  async function saveTerms(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const ok = await saving.run(
      async () => {
        await requestApi(`/admin/tenants/${tenant.id}/billing`, {
          method: "PATCH",
          body: JSON.stringify({ billing_cycle: String(form.get("billing_cycle")), price: Number(form.get("price")) }),
        });
      },
      { success: "Condiciones guardadas. Aplican desde la próxima factura.", fallback: "No se pudieron guardar las condiciones." },
    );
    if (ok) {
      await load();
      await onChanged();
    }
  }

  async function submitAction(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!action) return;
    const form = new FormData(event.currentTarget);
    const body =
      action.kind === "pay"
        ? { payment_method: String(form.get("payment_method") ?? ""), reference: String(form.get("reference") ?? "") || null }
        : { notes: String(form.get("notes") ?? "") };
    const ok = await acting.run(
      async () => {
        await requestApi(`/admin/tenants/${tenant.id}/invoices/${action.invoice.id}/${action.kind}`, { method: "POST", body: JSON.stringify(body) });
      },
      {
        success: action.kind === "pay" ? `Pago de ${action.invoice.number} registrado.` : `${action.invoice.number} anulada.`,
        fallback: "No se pudo actualizar la factura.",
      },
    );
    if (ok) {
      setAction(null);
      await load();
      await onChanged();
    }
  }

  const subscription = billing?.subscription;

  return (
    <div className="space-y-5">
      {subscription ? <SubscriptionFacts subscription={subscription} regional={REGIONAL} /> : <div className="h-20 animate-pulse rounded-xl bg-brand-100/50" />}

      {subscription && (
        <form className="grid items-end gap-3 rounded-xl border border-line p-4 sm:grid-cols-[1fr_1fr_auto]" onSubmit={saveTerms} key={`${subscription.price}-${subscription.billing_cycle}`}>
          <label className="field">
            Ciclo
            <Select name="billing_cycle" defaultValue={subscription.billing_cycle} options={Object.entries(CYCLE_LABELS).map(([value, label]) => ({ value, label }))} />
          </label>
          <label className="field">
            Precio por ciclo ({subscription.currency})
            <input className="input" name="price" type="number" min="0" step="1000" defaultValue={subscription.price} required />
            <FieldError message={saving.error?.field("price")} />
          </label>
          <ActionButton type="submit" className="btn-secondary" pending={saving.pending} pendingLabel="Guardando…">
            Guardar
          </ActionButton>
        </form>
      )}

      {subscription?.billing_email && (
        <p className="text-sm text-muted">
          Factura a <span className="font-medium text-ink">{subscription.billing_name}</span> · {subscription.billing_email}
          {subscription.billing_tax_id ? ` · ${subscription.billing_tax_id}` : ""}
        </p>
      )}

      <div className="overflow-x-auto rounded-xl border border-line">
        <InvoiceTable
          invoices={billing?.invoices ?? []}
          regional={REGIONAL}
          empty={billing ? "Aún no hay facturas." : "Cargando…"}
          actions={(invoice) =>
            invoice.status === "open" && (
              <span className="inline-flex gap-1.5">
                <button type="button" className="btn-primary px-2.5 py-1" onClick={() => setAction({ invoice, kind: "pay" })}>
                  Registrar pago
                </button>
                <button type="button" className="btn-ghost px-2.5 py-1 text-muted" onClick={() => setAction({ invoice, kind: "void" })}>
                  Anular
                </button>
              </span>
            )
          }
        />
      </div>

      {action && (
        <form className="space-y-3 rounded-xl border border-brand-200 bg-brand-50/50 p-4" onSubmit={submitAction}>
          <p className="text-sm font-semibold text-ink">
            {action.kind === "pay" ? "Registrar el pago de" : "Anular"} {action.invoice.number} ·{" "}
            {formatMoney(action.invoice.amount, { ...REGIONAL, currency: action.invoice.currency })} · vence el {formatDate(calendarDate(action.invoice.due_on), { ...REGIONAL, currency: "COP" })}
          </p>
          {action.kind === "pay" ? (
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="field">
                Medio de pago
                <input className="input" name="payment_method" defaultValue="Transferencia" required />
                <FieldError message={acting.error?.field("payment_method")} />
              </label>
              <label className="field">
                Referencia (opcional)
                <input className="input" name="reference" />
              </label>
            </div>
          ) : (
            <label className="field">
              Motivo
              <input className="input" name="notes" required placeholder="Error de facturación, cortesía…" />
              <FieldError message={acting.error?.field("notes")} />
            </label>
          )}
          <div className="flex flex-wrap items-center justify-end gap-2">
            {acting.error && Object.keys(acting.error.errors).length === 0 && <p className="error-text mr-auto">{acting.error.message}</p>}
            <button type="button" className="btn-secondary" disabled={acting.pending} onClick={() => setAction(null)}>
              Cancelar
            </button>
            <ActionButton type="submit" className={action.kind === "pay" ? "btn-primary" : "btn-danger"} pending={acting.pending} pendingLabel="Guardando…">
              {action.kind === "pay" ? "Confirmar pago" : "Anular factura"}
            </ActionButton>
          </div>
        </form>
      )}
    </div>
  );
}

/** The subscription on its own, for the billing page. */
export function BillingModal({ tenant, onClose, onChanged }: { tenant: Tenant | null; onClose: () => void; onChanged: () => Promise<void> }) {
  const [busy, setBusy] = useState(false);

  return (
    <Modal
      open={tenant !== null}
      onClose={onClose}
      busy={busy}
      size="xl"
      title={tenant ? `Suscripción de ${tenant.name}` : "Suscripción"}
      description="Plan, precio, facturas y pagos. Una factura vencida pasa a mora y, tras los días de gracia, suspende la empresa."
    >
      {tenant && <BillingPanel key={tenant.id} tenant={tenant} onBusyChange={setBusy} onChanged={onChanged} />}
    </Modal>
  );
}

/** Applies an industry pack to an existing tenant (only adds what it lacks). */
export function ApplyPackModal({
  tenant,
  packs,
  plans,
  onClose,
  onApplied,
}: {
  tenant: Tenant | null;
  packs: PackSummary[];
  plans: PlanCatalogEntry[];
  onClose: () => void;
  onApplied: () => Promise<void>;
}) {
  const [pack, setPack] = useState("");
  const applying = useAction();
  const fits = (candidate: PackSummary) => tenant !== null && plansForPack(candidate, plans).includes(tenant.plan);

  async function apply(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!tenant || !pack) return;
    const ok = await applying.run(
      async () => {
        await requestApi(`/admin/tenants/${tenant.id}/industry-pack`, { method: "POST", body: JSON.stringify({ industry_pack: pack }) });
      },
      { success: `Paquete aplicado a ${tenant.name}.`, fallback: "No se pudo aplicar el paquete." },
    );
    if (ok) {
      setPack("");
      onClose();
      await onApplied();
    }
  }

  return (
    <Modal
      open={tenant !== null}
      onClose={() => {
        onClose();
        applying.clearError();
      }}
      busy={applying.pending}
      title={tenant ? `Paquete para ${tenant.name}` : "Paquete"}
      description="Agrega la configuración inicial de una industria. Solo crea lo que la empresa aún no tiene."
    >
      <form className="space-y-4" onSubmit={apply}>
        <label className="field">
          Paquete
          <Select
            value={pack}
            onChange={setPack}
            placeholder="Elige un paquete…"
            options={packs.map((candidate) => ({
              value: candidate.key,
              label: fits(candidate) ? candidate.name : `${candidate.name} (requiere plan ${candidate.recommended_plan})`,
            }))}
          />
          <FieldError message={applying.error?.field("industry_pack")} />
        </label>
        {packs.find((candidate) => candidate.key === pack) && (
          <p className="text-sm text-muted">{packs.find((candidate) => candidate.key === pack)!.description}</p>
        )}
        <ModalActions error={applying.error && Object.keys(applying.error.errors).length === 0 ? applying.error.message : null}>
          <button type="button" className="btn-secondary" disabled={applying.pending} onClick={onClose}>
            Cancelar
          </button>
          <ActionButton type="submit" pending={applying.pending} pendingLabel="Aplicando…" disabled={!pack}>
            Aplicar paquete
          </ActionButton>
        </ModalActions>
      </form>
    </Modal>
  );
}

type BridgeConnection = { configured: boolean; key_hint: string | null; connected_at: string | null; base_url: string };
type BridgeNumber = { id: string; phone: string | null; name: string | null };

/**
 * A company's Bridge API key: only the platform administrator sets it. The CRM
 * checks it against Bridge before saving; it is stored encrypted and never shown again.
 */
export function BridgePanel({ tenant, onBusyChange, onClose }: Omit<TenantPanelProps, "onChanged">) {
  const [connection, setConnection] = useState<BridgeConnection | null>(null);
  const [numbers, setNumbers] = useState<BridgeNumber[] | null>(null);
  const saving = useAction();
  const removing = useAction();
  const tenantId = tenant.id;
  useReportBusy(saving.pending || removing.pending, onBusyChange);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setConnection(null);
    setNumbers(null);
    requestApi<{ data: BridgeConnection }>(`/admin/tenants/${tenantId}/bridge`)
      .then((result) => setConnection(result.data))
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudo cargar la conexión con Bridge.")));
  }, [tenantId]);

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    const apiKey = String(new FormData(form).get("api_key") ?? "").trim();
    await saving.run(
      async () => {
        const result = (
          await requestApi<{ data: BridgeConnection & { numbers: BridgeNumber[] } }>(`/admin/tenants/${tenant.id}/bridge`, {
            method: "PUT",
            body: JSON.stringify({ api_key: apiKey }),
          })
        ).data;
        setConnection(result);
        setNumbers(result.numbers);
        form.reset();
      },
      { success: `${tenant.name} quedó conectada con Bridge.` },
    );
  }

  async function remove() {
    await removing.run(
      async () => {
        setConnection((await requestApi<{ data: BridgeConnection }>(`/admin/tenants/${tenant.id}/bridge`, { method: "DELETE" })).data);
        setNumbers(null);
      },
      { success: "Clave de Bridge eliminada." },
    );
  }

  return connection === null ? (
    <p className="text-sm text-muted">Cargando…</p>
  ) : (
    <div className="flex flex-1 flex-col gap-5">
      <dl className="grid gap-3 rounded-lg border border-line p-4 text-sm sm:grid-cols-2">
        <div>
          <dt className="text-muted">Estado</dt>
          <dd className="font-medium text-ink">{connection.configured ? `Conectada (clave ${connection.key_hint})` : "Sin conectar"}</dd>
        </div>
        <div>
          <dt className="text-muted">Desde</dt>
          <dd className="font-medium text-ink">{connection.connected_at ? formatDate(connection.connected_at, { ...REGIONAL, currency: "COP" }) : "—"}</dd>
        </div>
        {numbers && (
          <div className="sm:col-span-2">
            <dt className="text-muted">Líneas de WhatsApp de la clave</dt>
            <dd className="font-medium text-ink">
              {numbers.length === 0 ? "Ninguna (correo y SMS sí funcionan)" : numbers.map((item) => item.phone ?? item.id).join(", ")}
            </dd>
          </div>
        )}
      </dl>
      <form className="flex flex-1 flex-col gap-4" onSubmit={save}>
        <label className="field">
          {connection.configured ? "Nueva clave API" : "Clave API"}
          <input className="input font-mono" name="api_key" required autoComplete="off" placeholder="ah_live_…" />
          <FieldError message={saving.error?.field("api_key")} />
        </label>
        <div className="mt-auto">
          <ModalActions error={saving.error && Object.keys(saving.error.errors).length === 0 ? saving.error.message : null}>
            {connection.configured && (
              <button type="button" className="btn-danger" onClick={() => void remove()} disabled={removing.pending || saving.pending}>
                Quitar clave
              </button>
            )}
            <button type="button" className="btn-secondary" onClick={onClose} disabled={saving.pending}>
              Cerrar
            </button>
            <ActionButton pending={saving.pending} pendingLabel="Probando clave…">
              {connection.configured ? "Cambiar clave" : "Conectar"}
            </ActionButton>
          </ModalActions>
        </div>
      </form>
    </div>
  );
}

type ModuleChoice = "plan" | "on" | "off";

const MODULE_HELP: Record<string, string> = {
  b2c: "Recompra, inteligencia de compra, segmentos, comunicaciones y bandeja comercial.",
  b2b: "Ventas: oportunidades, leads, cotizaciones y listas de precio.",
  analytics: "Analítica, grupos de control y reporte incremental.",
  mascotas: "Filtros de especie y etapa de vida, filtros rápidos de perro, gato, cachorros y mayores, y la variable {{mascota}} en las campañas.",
  loyalty: "Puntos por compras: saldo e historial por cliente, premios, registro manual y webhook de facturas de eSuite.",
};

const CHOICES: { value: ModuleChoice; label: string }[] = [
  { value: "plan", label: "Según el plan" },
  { value: "on", label: "Activado" },
  { value: "off", label: "Desactivado" },
];

/**
 * A company's modules: each follows its plan unless the platform administrator
 * turns it on or off for this company (the `features` override).
 */
export function ModulesPanel({
  tenant,
  modules,
  plans,
  onBusyChange,
  onChanged,
  onClose,
}: TenantPanelProps & { modules: string[]; plans: PlanCatalogEntry[] }) {
  const saving = useAction();
  useReportBusy(saving.pending, onBusyChange);
  const [choices, setChoices] = useState<Record<string, ModuleChoice>>(() => {
    const features = tenant.features ?? {};
    return Object.fromEntries(modules.map((module) => [module, module in features ? (features[module] ? "on" : "off") : "plan"]));
  });
  const planModules = plans.find((plan) => plan.key === tenant.plan)?.modules ?? [];

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const features = Object.fromEntries(
      Object.entries(choices)
        .filter(([, choice]) => choice !== "plan")
        .map(([module, choice]) => [module, choice === "on"]),
    );
    const ok = await saving.run(
      async () => {
        await requestApi(`/admin/tenants/${tenant.id}`, {
          method: "PATCH",
          body: JSON.stringify({ features: Object.keys(features).length > 0 ? features : null }),
        });
      },
      { success: `Módulos de ${tenant.name} actualizados.`, fallback: "No se pudieron guardar los módulos." },
    );
    if (ok) {
      await onChanged();
    }
  }

  return (
    <form className="flex flex-1 flex-col gap-4" onSubmit={save}>
      <ul className="divide-y divide-line rounded-lg border border-line">
        {modules.map((module) => {
          const inPlan = planModules.includes(module);
          const choice = choices[module] ?? "plan";
          const active = choice === "plan" ? inPlan : choice === "on";
          return (
            <li key={module} className="space-y-2 p-4">
              <div className="flex items-start justify-between gap-3">
                <div>
                  <p className="font-medium text-ink">{MODULE_LABELS[module] ?? module}</p>
                  <p className="text-xs text-muted">{MODULE_HELP[module] ?? ""}</p>
                </div>
                <span className={`badge shrink-0 ${active ? "bg-emerald-50 text-emerald-700" : "bg-slate-100 text-slate-600"}`}>
                  {active ? "Activo" : "Inactivo"}
                </span>
              </div>
              <div className="flex flex-wrap gap-2" role="radiogroup" aria-label={`Módulo ${MODULE_LABELS[module] ?? module}`}>
                {CHOICES.map((option) => (
                  <button
                    key={option.value}
                    type="button"
                    role="radio"
                    aria-checked={choice === option.value}
                    disabled={saving.pending}
                    onClick={() => setChoices((current) => ({ ...current, [module]: option.value }))}
                    className={`rounded-full border px-3 py-1 text-sm transition ${
                      choice === option.value ? "border-brand-600 bg-brand-600 text-white" : "border-line bg-white text-ink hover:border-brand-300"
                    }`}
                  >
                    {option.value === "plan" ? `${option.label} (${inPlan ? "incluido" : "no incluido"})` : option.label}
                  </button>
                ))}
              </div>
            </li>
          );
        })}
      </ul>
      <div className="mt-auto">
        <ModalActions error={saving.error?.message ?? null}>
          <button type="button" className="btn-secondary" disabled={saving.pending} onClick={onClose}>
            Cerrar
          </button>
          <ActionButton type="submit" pending={saving.pending} pendingLabel="Guardando…">
            Guardar módulos
          </ActionButton>
        </ModalActions>
      </div>
    </form>
  );
}

/** Splits what the administrator typed ("@laholandapets.com, otra.com") into domains. */
export function parseEmailDomains(text: string): string[] {
  return [...new Set(text.split(/[\s,;]+/).map((domain) => domain.trim().toLowerCase().replace(/^@+/, "")).filter(Boolean))];
}

/**
 * A company's allowed email domains: only the platform administrator sets
 * them. New users must have one of them, and members with another domain can
 * no longer enter (they are not removed, so going back restores their access).
 */
export function EmailDomainsPanel({ tenant, onBusyChange, onChanged, onClose }: TenantPanelProps) {
  const saving = useAction();
  useReportBusy(saving.pending, onBusyChange);

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const domains = parseEmailDomains(String(new FormData(event.currentTarget).get("domains") ?? ""));
    const ok = await saving.run(
      async () => {
        await requestApi(`/admin/tenants/${tenant.id}`, {
          method: "PATCH",
          body: JSON.stringify({ allowed_email_domains: domains.length > 0 ? domains : null }),
        });
      },
      {
        success: domains.length > 0 ? `${tenant.name} solo acepta correos ${domains.map((domain) => `@${domain}`).join(", ")}.` : `${tenant.name} acepta correos de cualquier dominio.`,
        fallback: "No se pudieron guardar los dominios.",
      },
    );
    if (ok) {
      // The reloaded company brings the members left outside, so the warning shows.
      await onChanged();
    }
  }

  const outside = tenant.users_outside_email_domains;
  const domainError = saving.error ? Object.entries(saving.error.errors).find(([field]) => field.startsWith("allowed_email_domains"))?.[1]?.[0] : undefined;

  return (
    <form className="flex flex-1 flex-col gap-4" onSubmit={save} key={`${tenant.id}-${(tenant.allowed_email_domains ?? []).join(",")}`}>
      <label className="field">
        Dominios permitidos
        <input
          className="input font-mono"
          name="domains"
          autoComplete="off"
          placeholder="laholandapets.com"
          defaultValue={(tenant.allowed_email_domains ?? []).join(", ")}
        />
        <span className="text-xs font-normal text-muted">Sepáralos con comas. Vacío: se acepta cualquier dominio.</span>
        <FieldError message={domainError} />
      </label>
      <ul className="list-disc space-y-1 rounded-lg border border-line bg-canvas/60 p-4 pl-8 text-sm text-muted">
        <li>Solo se pueden agregar usuarios con correo de esos dominios.</li>
        <li>Quien ya pertenece a la empresa con otro dominio deja de poder entrar. No se borra: si quitas la restricción, recupera el acceso.</li>
        <li>El dominio debe coincidir exacto: ventas.laholandapets.com no es laholandapets.com.</li>
      </ul>
      {outside.length > 0 && (
        <div className="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
          <p className="font-medium">
            {outside.length === 1 ? "1 usuario no puede entrar" : `${outside.length} usuarios no pueden entrar`} con los dominios actuales:
          </p>
          <p className="mt-1 break-words">{outside.join(", ")}</p>
          <p className="mt-1 text-xs">La empresa puede quitarlos en Usuarios, o puedes agregar su dominio aquí.</p>
        </div>
      )}
      <div className="mt-auto">
        <ModalActions error={saving.error && Object.keys(saving.error.errors).length === 0 ? saving.error.message : null}>
          <button type="button" className="btn-secondary" disabled={saving.pending} onClick={onClose}>
            Cerrar
          </button>
          <ActionButton type="submit" pending={saving.pending} pendingLabel="Guardando…">
            Guardar dominios
          </ActionButton>
        </ModalActions>
      </div>
    </form>
  );
}

type DomainRecord = { type: string; name: string; value: string };

type CustomDomainState = {
  domain: string | null;
  verified: boolean;
  verified_at: string | null;
  subdomain: string;
  front_url: string;
  records: DomainRecord[];
};

/**
 * A company's own domain (crm.laholandapets.com) besides its subdomain. Only
 * the platform administrator sets it; it serves the company once a DNS record
 * proves the company owns it (a CNAME to its subdomain, or the TXT token).
 * The server also needs its Nginx block and certificate: docs/dominio-propio.md.
 */
export function CustomDomainPanel({ tenant, onBusyChange, onChanged }: Omit<TenantPanelProps, "onClose">) {
  const [state, setState] = useState<CustomDomainState | null>(null);
  const saving = useAction();
  const verifying = useAction();
  const removing = useAction();
  const tenantId = tenant.id;
  const busy = saving.pending || verifying.pending || removing.pending;
  useReportBusy(busy, onBusyChange);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setState(null);
    requestApi<{ data: CustomDomainState }>(`/admin/tenants/${tenantId}/domain`)
      .then((result) => setState(result.data))
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudo cargar el dominio.")));
  }, [tenantId]);

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const domain = String(new FormData(event.currentTarget).get("domain") ?? "").trim();
    await saving.run(
      async () => {
        setState((await requestApi<{ data: CustomDomainState }>(`/admin/tenants/${tenant.id}/domain`, { method: "PUT", body: JSON.stringify({ domain }) })).data);
        verifying.clearError();
        await onChanged();
      },
      { success: "Dominio guardado. Falta verificarlo.", fallback: "No se pudo guardar el dominio." },
    );
  }

  async function verify() {
    await verifying.run(
      async () => {
        setState((await requestApi<{ data: CustomDomainState }>(`/admin/tenants/${tenant.id}/domain/verify`, { method: "POST" })).data);
        await onChanged();
      },
      { success: "Dominio verificado: ya abre el CRM de la empresa.", fallback: "No se pudo verificar el dominio." },
    );
  }

  async function remove() {
    await removing.run(
      async () => {
        setState((await requestApi<{ data: CustomDomainState }>(`/admin/tenants/${tenant.id}/domain`, { method: "DELETE" })).data);
        verifying.clearError();
        await onChanged();
      },
      { success: "Dominio quitado: la empresa sigue en su subdominio.", fallback: "No se pudo quitar el dominio." },
    );
  }

  const verifyError = verifying.error ? (verifying.error.field("domain") ?? verifying.error.message) : null;

  return state === null ? (
    <p className="text-sm text-muted">Cargando…</p>
  ) : (
    <div className="space-y-5">
      <dl className="grid gap-3 rounded-lg border border-line p-4 text-sm sm:grid-cols-2">
        <div>
          <dt className="text-muted">Subdominio</dt>
          <dd className="font-mono font-medium text-ink">{state.subdomain}</dd>
        </div>
        <div>
          <dt className="text-muted">Estado</dt>
          <dd className={`font-medium ${state.verified ? "text-emerald-700" : "text-ink"}`}>
            {state.domain === null ? "Sin dominio propio" : state.verified ? `Verificado (${state.domain})` : "Pendiente de verificar"}
          </dd>
        </div>
        <div className="sm:col-span-2">
          <dt className="text-muted">Enlaces de formularios y correos</dt>
          <dd className="font-mono font-medium break-all text-ink">{state.front_url}</dd>
        </div>
      </dl>

      <form className="space-y-4" onSubmit={save} key={state.domain ?? "none"}>
        <label className="field">
          Dominio
          <input className="input font-mono" name="domain" required autoComplete="off" placeholder="crm.laholandapets.com" defaultValue={state.domain ?? ""} />
          <span className="text-xs font-normal text-muted">Recomendado: un subdominio de la empresa, como crm.empresa.com. Si lo cambias, hay que verificarlo de nuevo.</span>
          <FieldError message={saving.error?.field("domain")} />
        </label>
        <div className="flex flex-wrap items-center justify-end gap-2">
            {saving.error && Object.keys(saving.error.errors).length === 0 && <p className="error-text mr-auto">{saving.error.message}</p>}
          {state.domain !== null && (
            <button type="button" className="btn-danger" onClick={() => void remove()} disabled={busy}>
              Quitar dominio
            </button>
          )}
          <ActionButton type="submit" pending={saving.pending} pendingLabel="Guardando…" disabled={busy}>
            Guardar dominio
          </ActionButton>
        </div>
      </form>

      {state.domain !== null && (
        <div className="space-y-3 rounded-lg border border-line bg-canvas/60 p-4 text-sm">
          <p className="font-medium text-ink">Registro DNS que debe crear la empresa (basta uno de los dos)</p>
          <div className="overflow-x-auto">
            <table className="w-full text-left text-xs">
              <thead className="text-muted">
                <tr>
                  <th className="py-1 pr-3 font-medium">Tipo</th>
                  <th className="py-1 pr-3 font-medium">Nombre</th>
                  <th className="py-1 font-medium">Valor</th>
                </tr>
              </thead>
              <tbody className="font-mono text-ink">
                {state.records.map((record) => (
                  <tr key={record.type} className="border-t border-line align-top">
                    <td className="py-1.5 pr-3">{record.type}</td>
                    <td className="py-1.5 pr-3 break-all">{record.name}</td>
                    <td className="py-1.5 break-all">{record.value}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <p className="text-xs text-muted">
            El CNAME es lo normal, y además lleva el tráfico al servidor. El TXT sirve cuando el dominio no admite CNAME (la raíz del dominio) o está detrás de
            un proxy. Antes de que la empresa lo use, en el servidor hay que crear el bloque de Nginx y el certificado (docs/dominio-propio.md).
          </p>
          {verifyError && <p className="rounded-md border border-amber-200 bg-amber-50 p-3 text-amber-900">{verifyError}</p>}
          {!state.verified && (
            <div className="flex justify-end">
              <ActionButton type="button" pending={verifying.pending} pendingLabel="Consultando el DNS…" disabled={busy} onClick={() => void verify()}>
                Verificar ahora
              </ActionButton>
            </div>
          )}
        </div>
      )}
    </div>
  );
}
