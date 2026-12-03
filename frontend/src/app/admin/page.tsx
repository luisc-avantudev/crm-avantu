"use client";

import { Building2, Plus } from "lucide-react";
import { type FormEvent, Suspense, useCallback, useEffect, useState } from "react";

import { toast } from "sonner";

import { ActionButton, FieldError, SkeletonRows, Spinner } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { api, errorMessage, type Schemas, unwrap } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";
import { useModalParam } from "@/lib/useModalParam";

type Tenant = Schemas["AdminTenantResource"];
type Plan = Schemas["StoreTenantRequest"]["plan"];
type Plans = { plans: string[]; modules: string[]; default: string };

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
  const createModal = useModalParam();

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
      setPlans(unwrap(await api.GET("/admin/plans")));
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudieron cargar los planes."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
    void loadPlans();
  }, [load, loadPlans]);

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
              currency: text("currency").toUpperCase(),
              timezone: text("timezone"),
              locale: text("locale"),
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
      createModal.hide();
      await load();
    }
  }

  function closeCreate() {
    createModal.hide();
    creating.clearError();
  }

  const fieldError = (name: string) => <FieldError message={creating.error?.field(name)} />;
  const list = tenants ?? [];
  const active = list.filter((tenant) => tenant.status === "active").length;
  const users = list.reduce((total, tenant) => total + (tenant.users_count ?? 0), 0);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Empresas"
        description="Empresas cliente de la plataforma, su plan y su estado."
        actions={
          <button type="button" className="btn-primary" onClick={createModal.show}>
            <Plus className="size-4" aria-hidden="true" />
            Nueva empresa
          </button>
        }
      />

      <div className="grid gap-4 sm:grid-cols-3">
        {[
          ["Empresas", list.length, "registradas"],
          ["Activas", active, `${list.length - active} en prueba o suspendidas`],
          ["Usuarios", users, "en todas las empresas"],
        ].map(([label, value, caption]) => (
          <div key={label} className="card p-5">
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
              <th>Estado</th>
              <th>Usuarios</th>
              <th>Región</th>
            </tr>
          </thead>
          <tbody>
            {tenants === null && !loadFailed && <SkeletonRows columns={5} />}
            {tenants?.length === 0 && (
              <tr>
                <td colSpan={5} className="py-10 text-center text-muted">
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
                  <select
                    className="input w-auto py-1.5"
                    aria-label={`Plan de ${tenant.name}`}
                    value={tenant.plan}
                    disabled={updating === tenant.id}
                    onChange={(event) => void update(tenant, { plan: event.target.value as Plan })}
                  >
                    {(plans?.plans ?? [tenant.plan]).map((plan) => (
                      <option key={plan}>{plan}</option>
                    ))}
                  </select>
                </td>
                <td>
                  <select
                    aria-label={`Estado de ${tenant.name}`}
                    className={`rounded-full border-0 py-1 pr-7 pl-3 text-xs font-semibold ${STATUS_TONES[tenant.status] ?? ""}`}
                    value={tenant.status}
                    disabled={updating === tenant.id}
                    onChange={(event) => void update(tenant, { status: event.target.value as Tenant["status"] })}
                  >
                    {Object.entries(STATUS_LABELS).map(([value, label]) => (
                      <option key={value} value={value}>
                        {label}
                      </option>
                    ))}
                  </select>
                </td>
                <td>{tenant.users_count}</td>
                <td className="whitespace-nowrap text-muted">
                  {tenant.currency} · {tenant.locale} · {tenant.timezone}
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
          <label className="field">
            Plan
            <select className="input" name="plan" defaultValue={plans?.default} key={plans?.default}>
              {(plans?.plans ?? []).map((plan) => (
                <option key={plan}>{plan}</option>
              ))}
            </select>
            {fieldError("plan")}
          </label>
          <label className="field">
            Moneda
            <input className="input uppercase" name="currency" defaultValue="COP" maxLength={3} required />
            {fieldError("currency")}
          </label>
          <label className="field">
            Zona horaria
            <input className="input" name="timezone" defaultValue="America/Bogota" required />
            {fieldError("timezone")}
          </label>
          <label className="field">
            Idioma
            <input className="input" name="locale" defaultValue="es-CO" required />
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
