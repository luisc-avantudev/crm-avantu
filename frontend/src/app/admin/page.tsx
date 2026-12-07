"use client";

import { Building2, CreditCard, PackagePlus, Plus, RefreshCcw, Trash2 } from "lucide-react";
import { type FormEvent, Suspense, useCallback, useEffect, useMemo, useState } from "react";

import { toast } from "sonner";

import { InvoiceTable, StatusBadge, SubscriptionFacts } from "@/components/saas/InvoiceTable";
import { ActionButton, FieldError, SkeletonRows, Spinner } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { CurrencySelect, LocaleSelect, TimezoneSelect } from "@/components/ui/RegionalFields";
import { api, errorMessage, requestApi, type Schemas, unwrap } from "@/lib/api/client";
import { formatDate, formatMoney } from "@/lib/format";
import {
  type Billing,
  calendarDate,
  CYCLE_LABELS,
  type Invoice,
  MODULE_LABELS,
  type PackSummary,
  packContents,
  type PlanCatalogEntry,
  plansForPack,
  type Subscription,
} from "@/lib/saas";
import { useAction } from "@/lib/useAction";
import { useModalParam } from "@/lib/useModalParam";

type Tenant = Schemas["AdminTenantResource"];
type Plan = Schemas["StoreTenantRequest"]["plan"];
type Plans = { plans: string[]; modules: string[]; default: string; currency: string; catalog: PlanCatalogEntry[] };

const REGIONAL = { locale: "es-CO", timezone: "America/Bogota" };
const subscriptionOf = (tenant: Tenant) => (tenant.subscription ?? null) as Subscription | null;
/** Monthly equivalent of a subscription price, for the recurring revenue figure. */
const monthly = (subscription: Subscription) => (subscription.billing_cycle === "yearly" ? subscription.price / 12 : subscription.price);

const STATUS_LABELS: Record<string, string> = { trial: "Prueba", active: "Activa", suspended: "Suspendida" };
const STATUS_TONES: Record<string, string> = {
  trial: "bg-sky-50 text-sky-800",
  active: "bg-emerald-50 text-emerald-700",
  suspended: "bg-red-50 text-red-700",
};

function TenantsAdmin() {
  const [tenants, setTenants] = useState<Tenant[] | null>(null);
  const [plans, setPlans] = useState<Plans | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [updating, setUpdating] = useState<number | null>(null);
  const creating = useAction();
  const removing = useAction();
  const [tenantToDelete, setTenantToDelete] = useState<Tenant | null>(null);
  const createModal = useModalParam();
  const [packs, setPacks] = useState<PackSummary[]>([]);
  const [newPack, setNewPack] = useState("");
  const [newPlan, setNewPlan] = useState<string | null>(null);
  const [billingTenant, setBillingTenant] = useState<Tenant | null>(null);
  const [packTenant, setPackTenant] = useState<Tenant | null>(null);
  const runningBilling = useAction();

  const load = useCallback(async () => {
    try {
      const result = unwrap(await api.GET("/admin/tenants", { params: { query: { per_page: 100 } } }));
      setTenants(result.data);
      setLoadFailed(false);
    } catch (caught) {
      setLoadFailed(true);
      toast.error(errorMessage(caught, "No se pudieron cargar las empresas."));
    }
  }, []);

  const loadPlans = useCallback(async () => {
    try {
      setPlans(await requestApi<Plans>("/admin/plans"));
      setPacks((await requestApi<{ data: PackSummary[] }>("/admin/industry-packs")).data);
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudieron cargar los planes y paquetes."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
    void loadPlans();
  }, [load, loadPlans]);

  async function runBilling() {
    let result: { subscriptions: number; started: number } | null = null;
    const ok = await runningBilling.run(
      async () => {
        result = (await requestApi<{ data: { subscriptions: number; started: number } }>("/admin/billing/run", { method: "POST" })).data;
      },
      { fallback: "No se pudo ejecutar la facturación." },
    );
    if (ok && result) {
      toast.success(`Facturación al día: ${(result as { subscriptions: number }).subscriptions} suscripciones revisadas.`);
      await load();
    }
  }

  function choosePack(key: string) {
    setNewPack(key);
    const pack = packs.find((candidate) => candidate.key === key);
    const current = newPlan ?? plans?.default ?? "";
    if (pack && plans && !plansForPack(pack, plans.catalog).includes(current)) {
      setNewPlan(pack.recommended_plan);
    }
  }

  async function update(tenant: Tenant, body: Schemas["UpdateTenantRequest"]) {
    setUpdating(tenant.id);
    try {
      unwrap(await api.PATCH("/admin/tenants/{tenant}", { params: { path: { tenant: tenant.id } }, body }));
      await load();
      toast.success(`${tenant.name} actualizada.`);
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo actualizar la empresa."));
    } finally {
      setUpdating(null);
    }
  }

  async function create(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const formElement = event.currentTarget;
    const form = new FormData(formElement);
    const text = (name: string) => String(form.get(name) ?? "");

    const created = await creating.run(
      async () => {
        unwrap(
          await api.POST("/admin/tenants", {
            body: {
              slug: text("slug"),
              name: text("name"),
              plan: text("plan") as Plan,
              currency: text("currency") as Schemas["StoreTenantRequest"]["currency"],
              timezone: text("timezone"),
              locale: text("locale") as Schemas["StoreTenantRequest"]["locale"],
              status: text("status") as Schemas["StoreTenantRequest"]["status"],
              industry_pack: (text("industry_pack") || null) as Schemas["StoreTenantRequest"]["industry_pack"],
              billing_cycle: text("billing_cycle") as Schemas["StoreTenantRequest"]["billing_cycle"],
              owner_email: text("owner_email"),
              owner_name: text("owner_name") || null,
              owner_password: text("owner_password") || null,
            },
          }),
        );
      },
      { success: `Empresa “${text("name")}” creada.`, fallback: "No se pudo crear la empresa." },
    );

    if (created) {
      formElement.reset();
      setNewPack("");
      setNewPlan(null);
      createModal.hide();
      await load();
    }
  }

  async function removeTenant(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!tenantToDelete) return;
    const form = new FormData(event.currentTarget);
    const deleted = await removing.run(async () => {
      await requestApi<void>(`/admin/tenants/${tenantToDelete.id}`, {
        method: "DELETE",
        body: JSON.stringify({ confirm_slug: String(form.get("confirm_slug") ?? "") }),
      });
    }, { success: `${tenantToDelete.name} y sus datos fueron eliminados.`, fallback: "No se pudo eliminar la empresa." });
    if (deleted) {
      setTenantToDelete(null);
      await load();
    }
  }

  function closeCreate() {
    createModal.hide();
    creating.clearError();
  }

  const fieldError = (name: string) => <FieldError message={creating.error?.field(name)} />;
  const list = useMemo(() => tenants ?? [], [tenants]);
  const subscriptions = list.map(subscriptionOf).filter((subscription): subscription is Subscription => subscription !== null);
  const upToDate = subscriptions.filter((subscription) => subscription.status === "active").length;
  const trials = subscriptions.filter((subscription) => subscription.status === "trialing").length;
  const inArrears = subscriptions.filter((subscription) => subscription.status === "past_due" || subscription.status === "suspended").length;
  const mrr = subscriptions.filter((subscription) => subscription.status === "active" || subscription.status === "past_due").reduce((total, subscription) => total + monthly(subscription), 0);
  const currency = plans?.currency ?? "COP";
  const packName = (key: string | null) => packs.find((pack) => pack.key === key)?.name ?? key;

  return (
    <div className="space-y-6">
      <PageHeader
        title="Empresas"
        description="Empresas cliente de la plataforma, su plan y su estado."
        actions={
          <>
            <ActionButton
              type="button"
              className="btn-secondary"
              pending={runningBilling.pending}
              pendingLabel="Facturando…"
              onClick={() => void runBilling()}
              icon={<RefreshCcw className="size-4" aria-hidden="true" />}
            >
              Ejecutar facturación
            </ActionButton>
            <button type="button" className="btn-primary" onClick={createModal.show}>
              <Plus className="size-4" aria-hidden="true" />
              Nueva empresa
            </button>
          </>
        }
      />

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {[
          ["Empresas", list.length, `${trials} en prueba`],
          ["Al día", upToDate, "suscripciones activas"],
          ["En mora o suspendidas", inArrears, inArrears === 1 ? "requiere seguimiento" : "requieren seguimiento"],
          ["Ingreso mensual", formatMoney(mrr, { ...REGIONAL, currency }), "recurrente, de suscripciones activas"],
        ].map(([label, value, caption]) => (
          <div key={String(label)} className="card p-5">
            <p className="text-xs font-medium text-muted">{label}</p>
            {tenants === null ? (
              <div className="mt-3 mb-1 h-7 w-12 animate-pulse rounded bg-brand-100/70" />
            ) : (
              <p className="mt-2 font-display text-[1.75rem] leading-tight font-semibold">{value}</p>
            )}
            <p className="mt-1.5 text-xs text-muted">{tenants === null ? "\u00a0" : caption}</p>
          </div>
        ))}
      </div>

      <Panel
        title="Todas las empresas"
        bodyClassName="overflow-x-auto"
        actions={
          loadFailed && (
            <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load()}>
              Reintentar
            </button>
          )
        }
      >
        <table className="table">
          <thead>
            <tr>
              <th>Empresa</th>
              <th>Plan</th>
              <th>Paquete</th>
              <th>Suscripción</th>
              <th>Acceso</th>
              <th>Usuarios</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {tenants === null && !loadFailed && <SkeletonRows columns={7} />}
            {tenants?.length === 0 && (
              <tr>
                <td colSpan={7} className="py-10 text-center text-muted">
                  Aún no hay empresas. Crea la primera con “Nueva empresa”.
                </td>
              </tr>
            )}
            {list.map((tenant) => (
              <tr key={tenant.id} className={updating === tenant.id ? "opacity-60" : undefined}>
                <td>
                  <div className="flex items-center gap-3">
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700">
                      <Building2 className="size-4" aria-hidden="true" />
                    </span>
                    <div>
                      <p className="flex items-center gap-2 font-medium">
                        {tenant.name}
                        {updating === tenant.id && <Spinner className="size-3.5 text-brand-600" />}
                      </p>
                      <p className="text-xs text-muted">{tenant.slug}</p>
                    </div>
                  </div>
                </td>
                <td>
                  <Select
                    className="input w-36 py-1.5"
                    aria-label={`Plan de ${tenant.name}`}
                    value={tenant.plan}
                    disabled={updating === tenant.id}
                    options={(plans?.catalog ?? [{ key: tenant.plan, label: tenant.plan }]).map((plan) => ({ value: plan.key, label: plan.label }))}
                    onChange={(plan) => void update(tenant, { plan: plan as Plan })}
                  />
                </td>
                <td>
                  {tenant.industry_pack ? (
                    <p className="text-sm font-medium whitespace-nowrap">{packName(tenant.industry_pack)}</p>
                  ) : (
                    <button type="button" className="btn-ghost px-2 py-1 text-xs" onClick={() => setPackTenant(tenant)}>
                      <PackagePlus className="size-3.5" aria-hidden="true" />
                      Aplicar
                    </button>
                  )}
                  <p className="text-xs whitespace-nowrap text-muted">
                    {tenant.onboarding_minutes !== null
                      ? `Operativa en ${tenant.onboarding_minutes} min`
                      : tenant.onboarding_completed_at === null
                        ? "Onboarding en curso"
                        : ""}
                  </p>
                </td>
                <td>
                  {subscriptionOf(tenant) ? (
                    <button type="button" className="group text-left" onClick={() => setBillingTenant(tenant)}>
                      <StatusBadge status={subscriptionOf(tenant)!.status} />
                      <p className="mt-1 text-xs whitespace-nowrap text-muted group-hover:text-brand-700">
                        {formatMoney(subscriptionOf(tenant)!.price, { ...REGIONAL, currency: subscriptionOf(tenant)!.currency })} /{" "}
                        {CYCLE_LABELS[subscriptionOf(tenant)!.billing_cycle].toLowerCase()}
                      </p>
                    </button>
                  ) : (
                    <span className="text-xs text-muted">Sin suscripción</span>
                  )}
                </td>
                <td>
                  <Select
                    aria-label={`Estado de ${tenant.name}`}
                    className={`w-32 rounded-full border-0 py-1 pl-3 text-xs font-semibold ${STATUS_TONES[tenant.status] ?? ""}`}
                    value={tenant.status}
                    disabled={updating === tenant.id}
                    options={Object.entries(STATUS_LABELS).map(([value, label]) => ({ value, label }))}
                    onChange={(status) => void update(tenant, { status: status as Tenant["status"] })}
                  />
                </td>
                <td>{tenant.users_count}</td>
                <td className="text-right whitespace-nowrap">
                  <button type="button" className="btn-secondary mr-2 px-2.5 py-1.5" onClick={() => setBillingTenant(tenant)} aria-label={`Suscripción de ${tenant.name}`}>
                    <CreditCard className="size-4" aria-hidden="true" />
                  </button>
                  <button type="button" className="btn-danger px-2.5 py-1.5" onClick={() => setTenantToDelete(tenant)} aria-label={`Eliminar ${tenant.name}`}>
                    <Trash2 className="size-4" aria-hidden="true" />
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </Panel>

      <Modal
        open={createModal.open}
        onClose={closeCreate}
        busy={creating.pending}
        size="lg"
        title="Nueva empresa"
        description="Crea la empresa y su propietario. Si el correo ya tiene cuenta, se reutiliza."
      >
        <form className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" onSubmit={create}>
          <label className="field">
            Nombre
            <input className="input" name="name" required />
            {fieldError("name")}
          </label>
          <label className="field">
            Subdominio
            <input className="input" name="slug" pattern="[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?" required />
            {fieldError("slug")}
          </label>
          <label className="field sm:col-span-2">
            Paquete de industria
            <Select
              name="industry_pack"
              value={newPack}
              onChange={choosePack}
              options={[{ value: "", label: "Sin paquete (lo elige la empresa en sus primeros pasos)" }, ...packs.map((pack) => ({ value: pack.key, label: pack.name }))]}
            />
            <span className="text-xs font-normal text-muted">
              {packs.find((pack) => pack.key === newPack)
                ? `${packContents(packs.find((pack) => pack.key === newPack)!.counts)}. Requiere ${packs
                    .find((pack) => pack.key === newPack)!
                    .requires_modules.map((module) => MODULE_LABELS[module] ?? module)
                    .join(" y ")}.`
                : "Campos, segmentos, pipelines y plantillas iniciales según la industria."}
            </span>
            {fieldError("industry_pack")}
          </label>
          <label className="field">
            Plan
            <Select
              name="plan"
              value={newPlan ?? plans?.default ?? ""}
              onChange={setNewPlan}
              options={(plans?.catalog ?? []).map((plan) => ({
                value: plan.key,
                label: `${plan.label} · ${formatMoney(plan.prices.monthly ?? 0, { ...REGIONAL, currency })}/mes`,
              }))}
            />
            {fieldError("plan")}
          </label>
          <label className="field">
            Inicio
            <Select
              name="status"
              defaultValue="trial"
              options={[
                { value: "trial", label: "Prueba gratis" },
                { value: "active", label: "Activa (factura desde hoy)" },
              ]}
            />
            {fieldError("status")}
          </label>
          <label className="field">
            Ciclo de facturación
            <Select name="billing_cycle" defaultValue="monthly" options={Object.entries(CYCLE_LABELS).map(([value, label]) => ({ value, label }))} />
            {fieldError("billing_cycle")}
          </label>
          <label className="field">
            Moneda
            <CurrencySelect />
            {fieldError("currency")}
          </label>
          <label className="field">
            Zona horaria
            <TimezoneSelect />
            {fieldError("timezone")}
          </label>
          <label className="field">
            Idioma
            <LocaleSelect />
            {fieldError("locale")}
          </label>
          <label className="field">
            Correo del propietario
            <input className="input" name="owner_email" type="email" required />
            {fieldError("owner_email")}
          </label>
          <label className="field">
            Nombre (si es nuevo)
            <input className="input" name="owner_name" />
            {fieldError("owner_name")}
          </label>
          <label className="field">
            Contraseña (si es nuevo)
            <input className="input" name="owner_password" type="password" autoComplete="new-password" />
            {fieldError("owner_password")}
          </label>
          <div className="sm:col-span-2 lg:col-span-3">
            <ModalActions
              error={creating.error && Object.keys(creating.error.errors).length === 0 ? creating.error.message : null}
            >
              <button type="button" className="btn-secondary" disabled={creating.pending} onClick={closeCreate}>
                Cancelar
              </button>
              <ActionButton type="submit" pending={creating.pending} pendingLabel="Creando empresa…">
                Crear empresa
              </ActionButton>
            </ModalActions>
          </div>
        </form>
      </Modal>

      <BillingModal tenant={billingTenant} onClose={() => setBillingTenant(null)} onChanged={load} />
      <ApplyPackModal tenant={packTenant} packs={packs} plans={plans?.catalog ?? []} onClose={() => setPackTenant(null)} onApplied={load} />

      <Modal open={tenantToDelete !== null} onClose={() => { setTenantToDelete(null); removing.clearError(); }} busy={removing.pending} title="Eliminar empresa y todos sus datos" description={tenantToDelete ? `Esta acción elimina permanentemente ${tenantToDelete.name}, sus cuentas, archivos y registros.` : undefined}>
        <form className="space-y-4" onSubmit={removeTenant}>
          <label className="field">Escribe <code className="rounded bg-canvas px-1.5 py-0.5">{tenantToDelete?.slug}</code> para confirmar<input className="input" name="confirm_slug" required autoComplete="off" /><FieldError message={removing.error?.field("confirm_slug")} /></label>
          <ModalActions error={removing.error && Object.keys(removing.error.errors).length === 0 ? removing.error.message : null}>
            <button type="button" className="btn-secondary" disabled={removing.pending} onClick={() => { setTenantToDelete(null); removing.clearError(); }}>Cancelar</button>
            <ActionButton type="submit" pending={removing.pending} pendingLabel="Eliminando…" icon={<Trash2 className="size-4" aria-hidden="true" />}>Eliminar empresa</ActionButton>
          </ModalActions>
        </form>
      </Modal>
    </div>
  );
}

/** A tenant's subscription: facts, price and cycle, invoices with payment and void actions. */
function BillingModal({ tenant, onClose, onChanged }: { tenant: Tenant | null; onClose: () => void; onChanged: () => Promise<void> }) {
  const [billing, setBilling] = useState<Billing | null>(null);
  const [action, setAction] = useState<{ invoice: Invoice; kind: "pay" | "void" } | null>(null);
  const saving = useAction();
  const acting = useAction();
  const tenantId = tenant?.id;

  const load = useCallback(async () => {
    if (tenantId === undefined) return;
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
    if (!tenant) return;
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
    if (!tenant || !action) return;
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
    <Modal
      open={tenant !== null}
      onClose={onClose}
      busy={saving.pending || acting.pending}
      size="xl"
      title={tenant ? `Suscripción de ${tenant.name}` : "Suscripción"}
      description="Plan, precio, facturas y pagos. Una factura vencida pasa a mora y, tras los días de gracia, suspende la empresa."
    >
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
    </Modal>
  );
}

/** Applies an industry pack to an existing tenant (only adds what it lacks). */
function ApplyPackModal({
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

export default function TenantsAdminPage() {
  return (
    <Suspense>
      <TenantsAdmin />
    </Suspense>
  );
}
