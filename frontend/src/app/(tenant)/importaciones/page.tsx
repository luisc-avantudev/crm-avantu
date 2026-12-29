"use client";

import { FileSpreadsheet, Upload } from "lucide-react";
import { Suspense, useEffect, useRef, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { ActionButton, FieldError, Spinner } from "@/components/ui/feedback";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

type ImportRecord = {
  id: number;
  original_name: string;
  headers: string[];
  status: string;
  total_rows: number;
  imported_rows: number;
  failed_rows: number;
  errors: { row: number; message: string }[] | null;
};
type Field = { key: string; label: string; type: string; is_active: boolean };
type Resource<T> = { data: T };

const statusLabels: Record<string, string> = {
  awaiting_mapping: "Esperando asignación de columnas",
  queued: "En cola",
  processing: "Importando…",
  completed: "Completada",
  completed_with_errors: "Completada con errores",
  failed: "Falló",
};

const emptyAccount = { name: "", type: "", document_type: "", document_number: "", email: "", phone: "" };
const emptyContact = { first_name: "", last_name: "", email: "", phone: "" };

function ImportsScreen() {
  const [file, setFile] = useState<File | null>(null);
  const fileInput = useRef<HTMLInputElement>(null);
  const [job, setJob] = useState<ImportRecord | null>(null);
  const [fields, setFields] = useState<Field[]>([]);
  const [accountMap, setAccountMap] = useState(emptyAccount);
  const [contactMap, setContactMap] = useState(emptyContact);
  const [customMap, setCustomMap] = useState<Record<string, string>>({});
  const previewing = useAction();
  const importing = useAction();
  const importId = job?.id;
  const importStatus = job?.status;

  useEffect(() => {
    requestApi<Resource<Field[]>>("/field-definitions")
      .then((result) => setFields(result.data.filter((field) => field.is_active)))
      .catch(() => undefined);
  }, []);

  useEffect(() => {
    if (
      importId === undefined ||
      importStatus === "completed" ||
      importStatus === "completed_with_errors" ||
      importStatus === "failed" ||
      importStatus === "awaiting_mapping"
    )
      return;
    let active = true;
    const poll = async () => {
      try {
        const result = await requestApi<Resource<ImportRecord>>(`/imports/${importId}`);
        if (active) setJob(result.data);
      } catch (caught) {
        if (active)
          setJob((current) =>
            current
              ? {
                  ...current,
                  status: "failed",
                  errors: [{ row: 0, message: errorMessage(caught, "No se pudo consultar la importación.") }],
                }
              : current,
          );
      }
    };
    const timer = window.setInterval(() => void poll(), 2000);
    void poll();
    return () => {
      active = false;
      window.clearInterval(timer);
    };
  }, [importId, importStatus]);

  async function upload() {
    if (!file) return;
    const body = new FormData();
    body.append("file", file);
    const result = await previewing.run(
      async () => {
        const response = await requestApi<Resource<ImportRecord>>("/imports/preview", { method: "POST", body });
        setJob(response.data);
        setAccountMap(emptyAccount);
        setContactMap(emptyContact);
        setCustomMap({});
      },
      { fallback: "No se pudo leer el archivo." },
    );
    if (result) {
      setFile(null);
      if (fileInput.current) fileInput.current.value = "";
    }
  }

  async function startImport() {
    if (!job) return;
    const compact = (value: Record<string, string>) =>
      Object.fromEntries(Object.entries(value).filter(([, column]) => column !== ""));
    const mapping = {
      account: compact(accountMap),
      contact: compact(contactMap),
      custom_fields: compact(customMap),
    };
    await importing.run(
      async () => {
        const response = await requestApi<Resource<ImportRecord>>(`/imports/${job.id}/process`, {
          method: "POST",
          body: JSON.stringify({ mapping }),
        });
        setJob(response.data);
      },
      { success: "La importación se agregó a la cola.", fallback: "No se pudo iniciar la importación." },
    );
  }

  const columnOptions = [
    { value: "", label: "Sin asignar" },
    ...(job?.headers ?? []).map((header) => ({ value: header, label: header })),
  ];
  const mapSelect = (value: string, onChange: (value: string) => void, aria: string) => (
    <Select options={columnOptions} value={value} onChange={onChange} aria-label={aria} />
  );
  const canMap = job?.status === "awaiting_mapping";

  return (
    <div className="space-y-6">
      <PageHeader
        title="Importar datos"
        description="Carga cuentas y contactos desde CSV o Excel; la importación corre en segundo plano."
      />
      <Panel
        title="1. Sube un archivo"
        description="CSV o XLSX de hasta 10 MB. La primera fila debe contener encabezados únicos."
      >
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
          <input
            className="input"
            ref={fileInput}
            type="file"
            accept=".csv,.txt,.xlsx"
            onChange={(event) => setFile(event.target.files?.[0] ?? null)}
          />
          <ActionButton
            type="button"
            pending={previewing.pending}
            pendingLabel="Leyendo…"
            disabled={!file}
            icon={<Upload className="size-4" aria-hidden="true" />}
            onClick={upload}
          >
            Leer encabezados
          </ActionButton>
        </div>
        {previewing.error && <FieldError message={previewing.error.message} />}
      </Panel>
      {job && (
        <>
          <Panel title="2. Asigna columnas" description={job.original_name}>
            {canMap ? (
              <div className="space-y-6">
                <section className="grid gap-3 sm:grid-cols-2">
                  <h2 className="font-semibold sm:col-span-2">Cuenta</h2>
                  <label className="field">
                    Nombre (requerido)
                    {mapSelect(
                      accountMap.name,
                      (value) => setAccountMap({ ...accountMap, name: value }),
                      "Columna para nombre de cuenta",
                    )}
                  </label>
                  <label className="field">
                    Tipo de cuenta
                    {mapSelect(
                      accountMap.type,
                      (value) => setAccountMap({ ...accountMap, type: value }),
                      "Columna para tipo de cuenta",
                    )}
                  </label>
                  <label className="field">
                    Tipo de documento
                    {mapSelect(
                      accountMap.document_type,
                      (value) => setAccountMap({ ...accountMap, document_type: value }),
                      "Columna para tipo de documento",
                    )}
                  </label>
                  <label className="field">
                    Número de documento
                    {mapSelect(
                      accountMap.document_number,
                      (value) => setAccountMap({ ...accountMap, document_number: value }),
                      "Columna para número de documento",
                    )}
                    <span className="text-xs font-normal text-muted">
                      Si ya existe una cuenta con el mismo documento, la fila no se importa y aparece entre las filas con error.
                    </span>
                  </label>
                  <label className="field">
                    Correo
                    {mapSelect(
                      accountMap.email,
                      (value) => setAccountMap({ ...accountMap, email: value }),
                      "Columna para correo de cuenta",
                    )}
                  </label>
                  <label className="field">
                    Teléfono
                    {mapSelect(
                      accountMap.phone,
                      (value) => setAccountMap({ ...accountMap, phone: value }),
                      "Columna para teléfono de cuenta",
                    )}
                  </label>
                </section>
                <section className="grid gap-3 border-t border-line pt-5 sm:grid-cols-2">
                  <h2 className="font-semibold sm:col-span-2">Contacto opcional</h2>
                  <label className="field">
                    Nombre
                    {mapSelect(
                      contactMap.first_name,
                      (value) => setContactMap({ ...contactMap, first_name: value }),
                      "Columna para nombre de contacto",
                    )}
                  </label>
                  <label className="field">
                    Apellido
                    {mapSelect(
                      contactMap.last_name,
                      (value) => setContactMap({ ...contactMap, last_name: value }),
                      "Columna para apellido de contacto",
                    )}
                  </label>
                  <label className="field">
                    Correo
                    {mapSelect(
                      contactMap.email,
                      (value) => setContactMap({ ...contactMap, email: value }),
                      "Columna para correo de contacto",
                    )}
                  </label>
                  <label className="field">
                    Teléfono
                    {mapSelect(
                      contactMap.phone,
                      (value) => setContactMap({ ...contactMap, phone: value }),
                      "Columna para teléfono de contacto",
                    )}
                  </label>
                </section>
                {fields.length > 0 && (
                  <section className="grid gap-3 border-t border-line pt-5 sm:grid-cols-2">
                    <h2 className="font-semibold sm:col-span-2">Campos personalizados</h2>
                    {fields.map((field) => (
                      <label key={field.key} className="field">
                        {field.label}
                        {mapSelect(
                          customMap[field.key] ?? "",
                          (value) => setCustomMap({ ...customMap, [field.key]: value }),
                          `Columna para ${field.label}`,
                        )}
                      </label>
                    ))}
                  </section>
                )}
                <ActionButton
                  type="button"
                  pending={importing.pending}
                  pendingLabel="Enviando…"
                  disabled={!accountMap.name}
                  onClick={startImport}
                >
                  Iniciar importación
                </ActionButton>
              </div>
            ) : (
              <div className="flex items-center gap-3 text-sm text-muted">
                {job.status === "queued" || job.status === "processing" ? (
                  <Spinner className="size-5" />
                ) : (
                  <FileSpreadsheet className="size-5" aria-hidden="true" />
                )}
                <span>
                  {job.status === "queued" || job.status === "processing"
                    ? "Importación en proceso…"
                    : job.status === "completed" || job.status === "completed_with_errors"
                      ? `${job.imported_rows} filas importadas de ${job.total_rows}; ${job.failed_rows} con error.`
                      : (statusLabels[job.status] ?? job.status)}
                </span>
                {job.status !== "queued" && job.status !== "processing" && (
                  <button type="button" className="btn-secondary ml-auto" onClick={() => setJob(null)}>
                    Importar otro archivo
                  </button>
                )}
              </div>
            )}
          </Panel>
          {(job.status === "completed_with_errors" || job.status === "failed") && job.errors && job.errors.length > 0 && (
            <Panel title="Filas con error" description={`Mostrando ${job.errors.length} errores.`}>
              <div className="max-h-72 space-y-2 overflow-y-auto">
                {job.errors.map((error, index) => (
                  <p key={`${error.row}-${index}`} className="text-sm">
                    <span className="font-semibold">Fila {error.row}:</span> {error.message}
                  </p>
                ))}
              </div>
            </Panel>
          )}
        </>
      )}
    </div>
  );
}

export default function ImportsPage() {
  return (
    <RequirePermission permission="accounts.manage">
      <Suspense>
        <ImportsScreen />
      </Suspense>
    </RequirePermission>
  );
}
