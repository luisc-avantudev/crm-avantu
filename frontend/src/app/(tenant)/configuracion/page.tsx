"use client";

import { type FormEvent, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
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

  return (
    <>
      <h1>Configuración de la empresa</h1>
      <form className="stack" onSubmit={save}>
        <label>
          Nombre
          <input name="name" defaultValue={tenant.name} required />
        </label>
        <label>
          Moneda (ISO 4217)
          <input name="currency" defaultValue={tenant.currency} maxLength={3} required />
          {error?.field("currency") && <span className="error">{error.field("currency")}</span>}
        </label>
        <label>
          Zona horaria
          <input name="timezone" defaultValue={tenant.timezone} list="timezones" required />
          <datalist id="timezones">
            {["America/Bogota", "America/Lima", "America/Mexico_City", "America/Santiago", "America/New_York", "Europe/Madrid"].map(
              (zone) => (
                <option key={zone} value={zone} />
              ),
            )}
          </datalist>
          {error?.field("timezone") && <span className="error">{error.field("timezone")}</span>}
        </label>
        <label>
          Idioma y región
          <input name="locale" defaultValue={tenant.locale} placeholder="es-CO" required />
          {error?.field("locale") && <span className="error">{error.field("locale")}</span>}
        </label>
        {error && Object.keys(error.errors).length === 0 && <p className="error">{error.message}</p>}
        {saved && <p className="muted">Guardado.</p>}
        <button className="primary" type="submit">
          Guardar
        </button>
      </form>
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
