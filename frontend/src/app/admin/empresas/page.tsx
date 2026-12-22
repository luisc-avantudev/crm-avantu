"use client";

import { Blocks, Building2, CreditCard, Globe, MessageCircle, PackagePlus, Plug, Plus, ShieldCheck, Trash2 } from "lucide-react";
import { type FormEvent, Suspense, useMemo, useState } from "react";
import { toast } from "sonner";

import { type Plan, REGIONAL, subscriptionOf, type Tenant, useAdminData } from "@/components/admin/data";
import { ApplyPackModal, BillingModal, BridgeModal, CustomDomainModal, EmailDomainsModal, ModulesModal, parseEmailDomains } from "@/components/admin/modals";
import { WhatsAppModal } from "@/components/admin/WhatsAppModal";
import { StatusBadge } from "@/components/saas/InvoiceTable";
import { ActionButton, FieldError, SkeletonRows, Spinner } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { CurrencySelect, LocaleSelect, TimezoneSelect } from "@/components/ui/RegionalFields";
import { Select } from "@/components/ui/Select";
import { api, errorMessage, requestApi, type Schemas, unwrap } from "@/lib/api/client";
import { formatMoney } from "@/lib/format";
import { CYCLE_LABELS, MODULE_LABELS, packContents, plansForPack } from "@/lib/saas";
import { useAction } from "@/lib/useAction";
import { useModalParam } from "@/lib/useModalParam";

const STATUS_LABELS: Record<string, string> = { trial: "Prueba", active: "Activa", suspended: "Suspendida" };
const STATUS_TONES: Record<string, string> = {
  trial: "bg-sky-50 text-sky-800",
  active: "bg-emerald-50 text-emerald-700",
  suspended: "bg-red-50 text-red-700",
};

function TenantsAdmin() {
  const { tenants, plans, packs, loadFailed, load } = useAdminData();
  const [updating, setUpdating] = useState<number | null>(null);
  const creating = useAction();
  const removing = useAction();
  const [tenantToDelete, setTenantToDelete] = useState<Tenant | null>(null);
  const createModal = useModalParam();
  const [newPack, setNewPack] = useState("");
  const [newPlan, setNewPlan] = useState<string | null>(null);
  const [billingTenant, setBillingTenant] = useState<Tenant | null>(null);
  const [packTenant, setPackTenant] = useState<Tenant | null>(null);
  const [bridgeTenant, setBridgeTenant] = useState<Tenant | null>(null);
  const [whatsAppTenant, setWhatsAppTenant] = useState<Tenant | null>(null);
  const [modulesTenant, setModulesTenant] = useState<Tenant | null>(null);
  const [domainsTenant, setDomainsTenant] = useState<Tenant | null>(null);
  const [customDomainTenant, setCustomDomainTenant] = useState<Tenant | null>(null);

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
              allowed_email_domains: parseEmailDomains(text("allowed_email_domains")).length > 0 ? parseEmailDomains(text("allowed_email_domains")) : null,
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
  const currency = plans?.currency ?? "COP";
  const packName = (key: string | null) => packs.find((pack) => pack.key === key)?.name ?? key;

  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Empresas"
        description="Empresas cliente de la plataforma, su plan y su estado."
        actions={
          <>
            <button type="button" className="btn-primary" onClick={createModal.show}>
              <Plus className="size-4" aria-hidden="true" />
              Nueva empresa
            </button>
          </>
        }
      />

      <Panel className="screen-fill"
        title="Todas las empresas"
        bodyClassName="table-scroll"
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
                  <button type="button" className="btn-secondary mr-1 px-2 py-1.5" onClick={() => setBillingTenant(tenant)} aria-label={`Suscripción de ${tenant.name}`}>
                    <CreditCard className="size-4" aria-hidden="true" />
                  </button>
                  <button
                    type="button"
                    className="btn-secondary mr-1 px-2 py-1.5"
                    onClick={() => setModulesTenant(tenant)}
                    aria-label={`Módulos de ${tenant.name}`}
                    title="Módulos"
                  >
                    <Blocks className="size-4" aria-hidden="true" />
                  </button>
                  <button
                    type="button"
                    className={`btn-secondary mr-1 px-2 py-1.5 ${tenant.allowed_email_domains ? "text-emerald-700" : ""}`}
                    onClick={() => setDomainsTenant(tenant)}
                    aria-label={`Dominios de correo de ${tenant.name}`}
                    title={tenant.allowed_email_domains ? `Solo correos ${tenant.allowed_email_domains.map((domain) => `@${domain}`).join(", ")}` : "Dominios de correo: cualquiera"}
                  >
                    <ShieldCheck className="size-4" aria-hidden="true" />
                  </button>
                  <button
                    type="button"
                    className={`btn-secondary mr-1 px-2 py-1.5 ${tenant.custom_domain_verified ? "text-emerald-700" : tenant.custom_domain ? "text-amber-700" : ""}`}
                    onClick={() => setCustomDomainTenant(tenant)}
                    aria-label={`Dominio propio de ${tenant.name}`}
                    title={tenant.custom_domain ? `Dominio propio: ${tenant.custom_domain}${tenant.custom_domain_verified ? "" : " (sin verificar)"}` : "Dominio propio: no tiene"}
                  >
                    <Globe className="size-4" aria-hidden="true" />
                  </button>
                  <button
                    type="button"
                    className={`btn-secondary mr-1 px-2 py-1.5 ${tenant.whatsapp_provider ? "text-emerald-700" : ""}`}
                    onClick={() => setWhatsAppTenant(tenant)}
                    aria-label={`WhatsApp de ${tenant.name}`}
                    title={tenant.whatsapp_provider === "chatwoot" ? "WhatsApp: Chatwoot" : "WhatsApp: sin proveedor"}
                  >
                    <MessageCircle className="size-4" aria-hidden="true" />
                  </button>
                  <button type="button" className="btn-secondary mr-1 px-2 py-1.5" onClick={() => setBridgeTenant(tenant)} aria-label={`Bridge de ${tenant.name}`} title="Conexión con Bridge">
                    <Plug className="size-4" aria-hidden="true" />
                  </button>
                  <button type="button" className="btn-danger px-2 py-1.5" onClick={() => setTenantToDelete(tenant)} aria-label={`Eliminar ${tenant.name}`}>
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
          <label className="field sm:col-span-2 lg:col-span-3">
            Dominios de correo permitidos (opcional)
            <input className="input font-mono" name="allowed_email_domains" autoComplete="off" placeholder="laholandapets.com" />
            <span className="text-xs font-normal text-muted">
              Solo se podrán crear usuarios con correo de estos dominios, separados por comas. Vacío: cualquier dominio.
            </span>
            <FieldError message={creating.error?.field("allowed_email_domains") ?? creating.error?.field("allowed_email_domains.0")} />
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

      <BridgeModal tenant={bridgeTenant} onClose={() => setBridgeTenant(null)} />
      <WhatsAppModal tenant={whatsAppTenant} onClose={() => setWhatsAppTenant(null)} onChanged={load} />
      <CustomDomainModal tenant={customDomainTenant} onClose={() => setCustomDomainTenant(null)} onChanged={load} />
      <EmailDomainsModal
        tenant={domainsTenant}
        onClose={() => setDomainsTenant(null)}
        onSaved={async (updated) => {
          setDomainsTenant(updated.users_outside_email_domains.length > 0 ? updated : null);
          await load();
        }}
      />
      <ModulesModal
        tenant={modulesTenant}
        modules={plans?.modules ?? []}
        plans={plans?.catalog ?? []}
        onClose={() => setModulesTenant(null)}
        onSaved={load}
      />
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

export default function TenantsAdminPage() {
  return (
    <Suspense>
      <TenantsAdmin />
    </Suspense>
  );
}
