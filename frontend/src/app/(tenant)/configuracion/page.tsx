"use client";

import type { FormEvent } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { CurrencySelect, LocaleSelect, TimezoneSelect } from "@/components/ui/RegionalFields";
import { api, tenantParams, unwrap } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

function SettingsScreen() {
  const { tenant, reload } = useTenantSession();
  const saving = useAction();

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);

    await saving.run(
      async () => {
        unwrap(
          await api.PATCH("/tenant", {
            params: tenantParams(),
            body: {
              name: String(form.get("name")),
              currency: String(form.get("currency")),
              timezone: String(form.get("timezone")),
              locale: String(form.get("locale")),
            },
          }),
        );
        await reload();
      },
      { success: "Configuración guardada.", fallback: "No se pudo guardar." },
    );
  }

  const error = saving.error;
  const fieldError = (name: string) => <FieldError message={error?.field(name)} />;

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
            Moneda
            <CurrencySelect defaultValue={tenant.currency} />
            {fieldError("currency")}
          </label>
          <label className="field">
            Idioma y región
            <LocaleSelect defaultValue={tenant.locale} />
            {fieldError("locale")}
          </label>
          <label className="field sm:col-span-2">
            Zona horaria
            <TimezoneSelect defaultValue={tenant.timezone} />
            {fieldError("timezone")}
          </label>
          {error && Object.keys(error.errors).length === 0 && (
            <div className="sm:col-span-2">
              <Notice tone="error">{error.message}</Notice>
            </div>
          )}
          <div className="sm:col-span-2">
            <ActionButton type="submit" pending={saving.pending} pendingLabel="Guardando…">
              Guardar cambios
            </ActionButton>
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
