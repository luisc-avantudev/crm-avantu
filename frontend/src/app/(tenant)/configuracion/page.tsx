"use client";

import { type FormEvent, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { api, ApiError, tenantParams, unwrap } from "@/lib/api/client";

function SettingsScreen() {
  const { tenant, reload } = useTenantSession();
  const [error, setError] = useState<ApiError | null>(null);
  const [saved, setSaved] = useState(false);

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setError(null);
    setSaved(false);

    try {
      unwrap(
        await api.PATCH("/tenant", {
          params: tenantParams(),
          body: {
            name: String(form.get("name")),
            currency: String(form.get("currency")).toUpperCase(),
            timezone: String(form.get("timezone")),
            locale: String(form.get("locale")),
          },
        }),
      );
      setSaved(true);
      await reload();
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : new ApiError("No se pudo guardar.", 0));
    }
  }

  const fieldError = (name: string) => error?.field(name) && <span className="error-text font-normal">{error.field(name)}</span>;

  return (
    <>
      <PageHeader title="Configuración de la empresa" description="Nombre y formato regional con que se muestran fechas y montos." />
      <Panel>
        <form className="grid max-w-2xl gap-5 sm:grid-cols-2" onSubmit={save}>
          <label className="field sm:col-span-2">
            Nombre
            <input className="input" name="name" defaultValue={tenant.name} required />
          </label>
          <label className="field">
            Moneda (ISO 4217)
            <input className="input uppercase" name="currency" defaultValue={tenant.currency} maxLength={3} required />
            {fieldError("currency")}
          </label>
          <label className="field">
            Idioma y región
            <input className="input" name="locale" defaultValue={tenant.locale} placeholder="es-CO" required />
            {fieldError("locale")}
          </label>
          <label className="field sm:col-span-2">
            Zona horaria
            <input className="input" name="timezone" defaultValue={tenant.timezone} list="timezones" required />
            <datalist id="timezones">
              {["America/Bogota", "America/Lima", "America/Mexico_City", "America/Santiago", "America/New_York", "Europe/Madrid"].map(
                (zone) => (
                  <option key={zone} value={zone} />
                ),
              )}
            </datalist>
            {fieldError("timezone")}
          </label>
          {error && Object.keys(error.errors).length === 0 && (
            <div className="sm:col-span-2">
              <Notice tone="error">{error.message}</Notice>
            </div>
          )}
          {saved && (
            <div className="sm:col-span-2">
              <Notice tone="success">Guardado.</Notice>
            </div>
          )}
          <div className="sm:col-span-2">
            <button className="btn-primary" type="submit">
              Guardar cambios
            </button>
          </div>
        </form>
      </Panel>
    </>
  );
}

export default function SettingsPage() {
  return (
    <RequirePermission permission="settings.manage">
      <SettingsScreen />
    </RequirePermission>
  );
}
