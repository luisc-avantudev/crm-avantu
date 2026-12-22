"use client";

import { Download, FileArchive } from "lucide-react";
import { type FormEvent, useEffect, useState } from "react";

import { BrandingSettings } from "@/components/BrandingSettings";
import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { CurrencySelect, LocaleSelect, TimezoneSelect } from "@/components/ui/RegionalFields";
import { api, downloadApi, errorMessage, requestApi, tenantParams, unwrap, type Schemas } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

type ExportJob = { id: number; status: "queued" | "processing" | "completed" | "failed"; error: string | null };
type Resource<T> = { data: T };

function SettingsScreen() {
  const { tenant, reload } = useTenantSession();
  const saving = useAction();
  const exporting = useAction();
  const downloading = useAction();
  const [exportJob, setExportJob] = useState<ExportJob | null>(null);
  const exportId = exportJob?.id;
  const exportStatus = exportJob?.status;

  useEffect(() => {
    if (exportId === undefined || exportStatus === "completed" || exportStatus === "failed") return;
    let active = true;
    const poll = async () => {
      try {
        const result = await requestApi<Resource<ExportJob>>(`/exports/${exportId}`);
        if (active) setExportJob(result.data);
      } catch (caught) {
        if (active) setExportJob((current) => current ? { ...current, status: "failed", error: errorMessage(caught, "No se pudo revisar la exportación.") } : current);
      }
    };
    const timer = window.setInterval(() => void poll(), 2000);
    void poll();
    return () => { active = false; window.clearInterval(timer); };
  }, [exportId, exportStatus]);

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
              currency: String(form.get("currency")) as Schemas["UpdateTenantSettingsRequest"]["currency"],
              timezone: String(form.get("timezone")),
              locale: String(form.get("locale")) as Schemas["UpdateTenantSettingsRequest"]["locale"],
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
      <BrandingSettings />
      <Panel className="mt-6" title="Exportación de datos" description="Descarga una copia de las cuentas, contactos, objetos, actividades, configuraciones y datos del tenant.">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
          <div className="text-sm text-muted">
            {exportJob === null && "El archivo se prepara en segundo plano y queda disponible aquí para descargar."}
            {exportJob?.status === "queued" && "Exportación en cola…"}
            {exportJob?.status === "processing" && "Preparando el archivo…"}
            {exportJob?.status === "completed" && "La exportación está lista."}
            {exportJob?.status === "failed" && (exportJob.error ?? "La exportación falló.")}
          </div>
          <div className="flex gap-2">
            <ActionButton type="button" pending={exporting.pending} pendingLabel="Solicitando…" icon={<FileArchive className="size-4" aria-hidden="true" />} onClick={async () => {
              let created: ExportJob | null = null;
              const started = await exporting.run(async () => { created = (await requestApi<Resource<ExportJob>>("/exports", { method: "POST" })).data; }, { success: "La exportación se inició.", fallback: "No se pudo iniciar la exportación." });
              if (started && created) setExportJob(created);
            }}>Preparar exportación</ActionButton>
            {exportJob?.status === "completed" && <ActionButton type="button" pending={downloading.pending} pendingLabel="Descargando…" icon={<Download className="size-4" aria-hidden="true" />} onClick={() => downloading.run(() => downloadApi(`/exports/${exportJob.id}/download`, `crm-${tenant.slug}-export.zip`), { fallback: "No se pudo descargar el archivo." })}>Descargar ZIP</ActionButton>}
          </div>
        </div>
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
