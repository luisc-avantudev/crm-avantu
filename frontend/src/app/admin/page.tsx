"use client";

import { type FormEvent, useCallback, useEffect, useState } from "react";

import { api, ApiError, type Schemas, unwrap } from "@/lib/api/client";

type Tenant = Schemas["AdminTenantResource"];
type Plan = Schemas["StoreTenantRequest"]["plan"];
type Plans = { plans: string[]; modules: string[]; default: string };

const STATUS_LABELS: Record<string, string> = { trial: "Prueba", active: "Activa", suspended: "Suspendida" };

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

  return (
    <>
      <h1>Empresas</h1>

      <table>
        <thead>
          <tr>
            <th>Empresa</th>
            <th>Subdominio</th>
            <th>Plan</th>
            <th>Estado</th>
            <th>Usuarios</th>
            <th>Región</th>
          </tr>
        </thead>
        <tbody>
          {tenants.map((tenant) => (
            <tr key={tenant.id}>
              <td>{tenant.name}</td>
              <td>{tenant.slug}</td>
              <td>
                <select value={tenant.plan} onChange={(event) => void update(tenant, { plan: event.target.value as Plan })}>
                  {(plans?.plans ?? [tenant.plan]).map((plan) => (
                    <option key={plan}>{plan}</option>
                  ))}
                </select>
              </td>
              <td>
                <select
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
              <td className="muted">
                {tenant.currency} · {tenant.locale} · {tenant.timezone}
              </td>
            </tr>
          ))}
        </tbody>
      </table>

      {error && <p className="error">{error}</p>}

      <h2>Nueva empresa</h2>
      <form className="inline" onSubmit={create}>
        <label>
          Nombre
          <input name="name" required />
        </label>
        <label>
          Subdominio
          <input name="slug" pattern="[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?" required />
        </label>
        <label>
          Plan
          <select name="plan" defaultValue={plans?.default}>
            {(plans?.plans ?? []).map((plan) => (
              <option key={plan}>{plan}</option>
            ))}
          </select>
        </label>
        <label>
          Moneda
          <input name="currency" defaultValue="COP" maxLength={3} required />
        </label>
        <label>
          Zona horaria
          <input name="timezone" defaultValue="America/Bogota" required />
        </label>
        <label>
          Idioma
          <input name="locale" defaultValue="es-CO" required />
        </label>
        <label>
          Correo del propietario
          <input name="owner_email" type="email" required />
        </label>
        <label>
          Nombre (si es nuevo)
          <input name="owner_name" />
        </label>
        <label>
          Contraseña (si es nuevo)
          <input name="owner_password" type="password" autoComplete="new-password" />
        </label>
        <button className="primary" type="submit">
          Crear
        </button>
      </form>
    </>
  );
}
