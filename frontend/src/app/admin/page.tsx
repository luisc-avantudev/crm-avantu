"use client";

import { Building2 } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useState } from "react";

import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";

import { api, ApiError, type Schemas, unwrap } from "@/lib/api/client";

type Tenant = Schemas["AdminTenantResource"];
type Plan = Schemas["StoreTenantRequest"]["plan"];
type Plans = { plans: string[]; modules: string[]; default: string };

const STATUS_LABELS: Record<string, string> = { trial: "Prueba", active: "Activa", suspended: "Suspendida" };
const STATUS_TONES: Record<string, string> = {
  trial: "bg-sky-50 text-sky-800",
  active: "bg-emerald-50 text-emerald-700",
  suspended: "bg-red-50 text-red-700",
};

function errorText(error: unknown): string {
  return error instanceof ApiError ? (Object.values(error.errors)[0]?.[0] ?? error.message) : "Algo falló.";
}

export default function TenantsAdminPage() {
  const [tenants, setTenants] = useState<Tenant[]>([]);
  const [plans, setPlans] = useState<Plans | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    const result = unwrap(await api.GET("/admin/tenants", { params: { query: { per_page: 100 } } }));
    setTenants(result.data);
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
    void api.GET("/admin/plans").then(unwrap).then(setPlans);
  }, [load]);

  async function update(tenant: Tenant, body: Schemas["UpdateTenantRequest"]) {
    setError(null);
    try {
      unwrap(await api.PATCH("/admin/tenants/{tenant}", { params: { path: { tenant: tenant.id } }, body }));
      await load();
    } catch (caught) {
      setError(errorText(caught));
    }
  }

  async function create(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const formElement = event.currentTarget;
    const form = new FormData(formElement);
    const text = (name: string) => String(form.get(name) ?? "");
    setError(null);

    try {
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
      formElement.reset();
      await load();
    } catch (caught) {
      setError(errorText(caught));
    }
  }

  const active = tenants.filter((tenant) => tenant.status === "active").length;
  const users = tenants.reduce((total, tenant) => total + (tenant.users_count ?? 0), 0);

  return (
    <div className="space-y-6">
      <PageHeader title="Empresas" description="Empresas cliente de la plataforma, su plan y su estado." />

      <div className="grid gap-4 sm:grid-cols-3">
        {[
          ["Empresas", tenants.length, "registradas"],
          ["Activas", active, `${tenants.length - active} en prueba o suspendidas`],
          ["Usuarios", users, "en todas las empresas"],
        ].map(([label, value, caption]) => (
          <div key={label} className="card p-5">
            <p className="text-xs font-medium text-muted">{label}</p>
            <p className="mt-2 font-display text-[1.75rem] leading-tight font-semibold">{value}</p>
            <p className="mt-1.5 text-xs text-muted">{caption}</p>
          </div>
        ))}
      </div>

      {error && <Notice tone="error">{error}</Notice>}

      <Panel title="Todas las empresas" bodyClassName="overflow-x-auto">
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
            {tenants.map((tenant) => (
              <tr key={tenant.id}>
                <td>
                  <div className="flex items-center gap-3">
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700">
                      <Building2 className="size-4" aria-hidden="true" />
                    </span>
                    <div>
                      <p className="font-medium">{tenant.name}</p>
                      <p className="text-xs text-muted">{tenant.slug}</p>
                    </div>
                  </div>
                </td>
                <td>
                  <select
                    className="input w-auto py-1.5"
                    aria-label={`Plan de ${tenant.name}`}
                    value={tenant.plan}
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

      <div id="nueva-empresa" className="scroll-mt-24">
        <Panel title="Nueva empresa" description="Crea la empresa y su propietario. Si el correo ya tiene cuenta, se reutiliza.">
          <form className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" onSubmit={create}>
            <label className="field">
              Nombre
              <input className="input" name="name" required />
            </label>
            <label className="field">
              Subdominio
              <input className="input" name="slug" pattern="[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?" required />
            </label>
            <label className="field">
              Plan
              <select className="input" name="plan" defaultValue={plans?.default} key={plans?.default}>
                {(plans?.plans ?? []).map((plan) => (
                  <option key={plan}>{plan}</option>
                ))}
              </select>
            </label>
            <label className="field">
              Moneda
              <input className="input uppercase" name="currency" defaultValue="COP" maxLength={3} required />
            </label>
            <label className="field">
              Zona horaria
              <input className="input" name="timezone" defaultValue="America/Bogota" required />
            </label>
            <label className="field">
              Idioma
              <input className="input" name="locale" defaultValue="es-CO" required />
            </label>
            <label className="field">
              Correo del propietario
              <input className="input" name="owner_email" type="email" required />
            </label>
            <label className="field">
              Nombre (si es nuevo)
              <input className="input" name="owner_name" />
            </label>
            <label className="field">
              Contraseña (si es nuevo)
              <input className="input" name="owner_password" type="password" autoComplete="new-password" />
            </label>
            <div className="sm:col-span-2 lg:col-span-3">
              <button className="btn-primary" type="submit">
                Crear empresa
              </button>
            </div>
          </form>
        </Panel>
      </div>
    </div>
  );
}
