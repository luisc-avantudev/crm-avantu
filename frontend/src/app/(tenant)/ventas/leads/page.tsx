"use client";

import { ArrowRightLeft, Pencil, Plus, Upload, UserPlus } from "lucide-react";
import Link from "next/link";
import { type FormEvent, Suspense, useCallback, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

import { AccountSelect } from "@/components/sales/AccountSelect";
import { SalesGate, StatusBadge } from "@/components/sales/SalesGate";
import type { Lead, Named, Page } from "@/components/sales/types";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError, SkeletonRows } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate, formatMoney } from "@/lib/format";
import { LEAD_SOURCES, LEAD_STATUSES, labelOf, statusTone } from "@/lib/sales";
import { useAction } from "@/lib/useAction";
import { useModalParam } from "@/lib/useModalParam";

type ImportResult = { created: number; updated: number; skipped: number; errors: string[]; columns: Record<string, string> };

export default function LeadsPage() {
  return (
    <SalesGate>
      <Suspense>
        <Leads />
      </Suspense>
    </SalesGate>
  );
}

function Leads() {
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const create = useModalParam();
  const [leads, setLeads] = useState<Lead[] | null>(null);
  const [meta, setMeta] = useState<Page<Lead>["meta"]>();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("active");
  const [source, setSource] = useState("");
  const [search, setSearch] = useState("");
  const [users, setUsers] = useState<Named[]>([]);
  const [editing, setEditing] = useState<Lead | null>(null);
  const [converting, setConverting] = useState<Lead | null>(null);
  const [importOpen, setImportOpen] = useState(false);

  const load = useCallback(async () => {
    const params = new URLSearchParams({ page: String(page), per_page: "25" });
    if (status) params.set("status", status);
    if (source) params.set("source", source);
    if (search.trim()) params.set("search", search.trim());
    try {
      const result = await requestApi<Page<Lead>>(`/sales/leads?${params}`);
      setLeads(result.data);
      setMeta(result.meta);
    } catch (caught) {
      setLeads([]);
      toast.error(errorMessage(caught, "No se pudieron cargar los leads."));
    }
  }, [page, status, source, search]);

  useEffect(() => {
    const timer = window.setTimeout(() => void load(), search ? 300 : 0);
    return () => window.clearTimeout(timer);
  }, [load, search]);

  useEffect(() => {
    requestApi<{ data: Named[] }>("/users?per_page=100")
      .then((result) => setUsers(result.data))
      .catch(() => setUsers([]));
  }, []);

  const userOptions = useMemo(() => users.map((user) => ({ value: String(user.id), label: user.name })), [users]);
  const filter = (setter: (value: string) => void) => (value: string) => {
    setter(value);
    setPage(1);
  };

  return (
    <div className="screen-fit space-y-5">
      <PageHeader
        title="Leads"
        description="Prospectos del formulario web, la API, archivos o registrados a mano. Califícalos y conviértelos en cuenta, contacto y oportunidad."
        actions={
          canManage && (
            <>
              <button type="button" className="btn-secondary" onClick={() => setImportOpen(true)}>
                <Upload className="size-4" />
                Importar
              </button>
              <button type="button" className="btn-primary" onClick={create.show}>
                <Plus className="size-4" />
                Nuevo lead
              </button>
            </>
          )
        }
      />

      <div className="flex flex-wrap items-center gap-3">
        <div className="w-52">
          <Select aria-label="Estado" options={[{ value: "active", label: "En gestión" }, { value: "", label: "Todos los estados" }, ...LEAD_STATUSES]} value={status} onChange={filter(setStatus)} />
        </div>
        <div className="w-52">
          <Select aria-label="Origen" options={[{ value: "", label: "Todos los orígenes" }, ...LEAD_SOURCES]} value={source} onChange={filter(setSource)} />
        </div>
        <input className="input w-64" type="search" placeholder="Buscar nombre, empresa o email…" value={search} onChange={(event) => filter(setSearch)(event.target.value)} />
      </div>

      <Panel className="screen-fill" bodyClassName="screen-fill-body">
        {leads !== null && leads.length === 0 ? (
          <div className="p-6">
            <EmptyState icon={<UserPlus className="size-6" />} title="No hay leads con estos filtros">
              Activa el formulario web en Oportunidades → Ajustes de ventas, conecta la API pública o importa un archivo.
            </EmptyState>
          </div>
        ) : (
          <div className="table-scroll">
            <table className="table">
              <thead>
                <tr>
                  <th>Lead</th>
                  <th>Contacto</th>
                  <th>Origen</th>
                  <th>Estado</th>
                  <th>Valor estimado</th>
                  {canManage && <th className="w-0" />}
                </tr>
              </thead>
              <tbody>
                {leads === null ? (
                  <SkeletonRows columns={canManage ? 6 : 5} />
                ) : (
                  leads.map((lead) => (
                    <tr key={lead.id}>
                      <td className="min-w-48">
                        <span className="font-medium text-ink">{lead.name}</span>
                        <span className="block text-xs text-muted">{[lead.job_title, lead.company].filter(Boolean).join(" · ")}</span>
                        {lead.owner && <span className="block text-xs text-muted">Asesor: {lead.owner.name}</span>}
                      </td>
                      <td className="text-sm">
                        {lead.email && <span className="block">{lead.email}</span>}
                        {lead.phone && <span className="block text-muted">{lead.phone}</span>}
                      </td>
                      <td className="text-sm">
                        {labelOf(LEAD_SOURCES, lead.source)}
                        <span className="block max-w-44 truncate text-xs text-muted">
                          {formatDate(lead.created_at, tenant)}
                          {lead.source_detail && ` · ${lead.source_detail}`}
                        </span>
                      </td>
                      <td>
                        <StatusBadge tone={statusTone(lead.status)}>{labelOf(LEAD_STATUSES, lead.status)}</StatusBadge>
                        {lead.status === "disqualified" && lead.disqualified_reason && <span className="block text-xs text-muted">{lead.disqualified_reason}</span>}
                        {lead.status === "converted" && lead.account && <span className="block text-xs text-muted">{lead.account.name}</span>}
                      </td>
                      <td className="whitespace-nowrap">{lead.estimated_value === null ? "—" : formatMoney(lead.estimated_value, tenant)}</td>
                      {canManage && (
                        <td>
                          {lead.status === "converted" ? (
                            lead.opportunity_id && (
                              <Link className="btn-ghost px-2 py-1 text-xs" href="/ventas/oportunidades">
                                Ver oportunidad
                              </Link>
                            )
                          ) : (
                            <div className="flex justify-end gap-1">
                              <button type="button" className="btn-ghost px-2" aria-label={`Editar ${lead.name}`} onClick={() => setEditing(lead)}>
                                <Pencil className="size-4" />
                              </button>
                              {lead.status !== "disqualified" && (
                                <button type="button" className="btn-secondary px-3 py-1.5 text-xs" onClick={() => setConverting(lead)}>
                                  <ArrowRightLeft className="size-4" />
                                  Convertir
                                </button>
                              )}
                            </div>
                          )}
                        </td>
                      )}
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        )}
        {meta && meta.last_page > 1 && (
          <div className="flex items-center justify-between border-t border-line px-5 py-3 text-sm text-muted">
            <span>
              Página {meta.current_page} de {meta.last_page} · {meta.total} leads
            </span>
            <div className="flex gap-2">
              <button type="button" className="btn-secondary px-3 py-1.5" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                Anterior
              </button>
              <button type="button" className="btn-secondary px-3 py-1.5" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>
                Siguiente
              </button>
            </div>
          </div>
        )}
      </Panel>

      {canManage && (
        <>
          <LeadModal open={create.open} onClose={create.hide} users={userOptions} onSaved={async () => (create.hide(), await load())} />
          <LeadModal open={editing !== null} lead={editing} onClose={() => setEditing(null)} users={userOptions} onSaved={async () => (setEditing(null), await load())} />
          <ConvertModal lead={converting} users={userOptions} onClose={() => setConverting(null)} onSaved={async () => (setConverting(null), await load())} />
          <ImportModal open={importOpen} onClose={() => setImportOpen(false)} onDone={load} />
        </>
      )}
    </div>
  );
}

function LeadModal({ open, lead = null, users, onClose, onSaved }: { open: boolean; lead?: Lead | null; users: { value: string; label: string }[]; onClose: () => void; onSaved: () => Promise<void> }) {
  const action = useAction();
  const [status, setStatus] = useState("new");
  const editing = lead !== null;

  useEffect(() => {
    if (!open) return;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setStatus(lead?.status ?? "new");
    action.clearError();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, lead]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const text = (key: string) => String(form.get(key) ?? "").trim() || null;
    const value = text("estimated_value");
    const body = {
      name: text("name"),
      company: text("company"),
      job_title: text("job_title"),
      email: text("email"),
      phone: text("phone"),
      document_type: text("document_type"),
      document_number: text("document_number"),
      estimated_value: value === null ? null : Number(value),
      notes: text("notes"),
      owner_id: Number(form.get("owner_id")) || null,
      status,
      disqualified_reason: status === "disqualified" ? text("disqualified_reason") : null,
    };
    const ok = await action.run(() => requestApi(editing ? `/sales/leads/${lead.id}` : "/sales/leads", { method: editing ? "PATCH" : "POST", body: JSON.stringify(body) }), {
      success: editing ? "Lead actualizado." : "Lead creado.",
    });
    if (ok) await onSaved();
  }

  const error = (field: string) => action.error?.field(field);

  return (
    <Modal open={open} onClose={onClose} busy={action.pending} size="lg" title={editing ? lead.name : "Nuevo lead"} description="Datos del prospecto y de su empresa.">
      {open && (
        <form className="grid gap-4 sm:grid-cols-2" onSubmit={submit} key={lead?.id ?? "new"}>
          <Field name="name" label="Nombre" required value={lead?.name} error={error("name")} />
          <Field name="company" label="Empresa" value={lead?.company} error={error("company")} />
          <Field name="job_title" label="Cargo" value={lead?.job_title} error={error("job_title")} />
          <Field name="email" label="Email" type="email" value={lead?.email} error={error("email")} />
          <Field name="phone" label="Teléfono" value={lead?.phone} error={error("phone")} />
          <Field name="estimated_value" label="Valor estimado" type="number" value={lead?.estimated_value} error={error("estimated_value")} />
          <Field name="document_type" label="Tipo de documento" value={lead?.document_type} placeholder="nit, cc…" error={error("document_type")} />
          <Field name="document_number" label="Número de documento" value={lead?.document_number} error={error("document_number")} />
          <div className="field">
            Estado
            <Select options={LEAD_STATUSES.filter((item) => item.value !== "converted")} value={status} onChange={setStatus} />
          </div>
          <div className="field">
            Asesor
            <Select name="owner_id" options={[{ value: "", label: "Sin asesor" }, ...users]} defaultValue={lead ? String(lead.owner?.id ?? "") : ""} />
          </div>
          {status === "disqualified" && (
            <div className="sm:col-span-2">
              <Field name="disqualified_reason" label="Motivo del descarte" required value={lead?.disqualified_reason} error={error("disqualified_reason")} />
            </div>
          )}
          <label className="field sm:col-span-2">
            Notas
            <textarea className="input min-h-20" name="notes" maxLength={5000} defaultValue={lead?.notes ?? ""} />
          </label>
          <div className="sm:col-span-2">
            <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
              <button type="button" className="btn-secondary" onClick={onClose} disabled={action.pending}>
                Cancelar
              </button>
              <ActionButton pending={action.pending} pendingLabel="Guardando…">
                {editing ? "Guardar" : "Crear lead"}
              </ActionButton>
            </ModalActions>
          </div>
        </form>
      )}
    </Modal>
  );
}

function Field({ name, label, value, type = "text", required, placeholder, error }: { name: string; label: string; value?: string | number | null; type?: string; required?: boolean; placeholder?: string; error?: string }) {
  return (
    <label className="field">
      {label}
      <input className="input" name={name} type={type} required={required} placeholder={placeholder} defaultValue={value ?? ""} step={type === "number" ? "any" : undefined} min={type === "number" ? 0 : undefined} />
      <FieldError message={error} />
    </label>
  );
}

function ConvertModal({ lead, users, onClose, onSaved }: { lead: Lead | null; users: { value: string; label: string }[]; onClose: () => void; onSaved: () => Promise<void> }) {
  const { tenant } = useTenantSession();
  const action = useAction();
  const [mode, setMode] = useState("auto");
  const [account, setAccount] = useState("");
  const [withOpportunity, setWithOpportunity] = useState(true);

  useEffect(() => {
    if (!lead) return;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setMode("auto");
    setAccount("");
    setWithOpportunity(true);
    action.clearError();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [lead]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!lead) return;
    const form = new FormData(event.currentTarget);
    const amount = String(form.get("amount") ?? "");
    const body = {
      account_id: mode === "existing" ? Number(account) || null : null,
      create_opportunity: withOpportunity,
      opportunity_name: String(form.get("opportunity_name") ?? "") || null,
      amount: amount === "" ? null : Number(amount),
      expected_close_date: String(form.get("expected_close_date") ?? "") || null,
      owner_id: Number(form.get("owner_id")) || null,
    };
    const ok = await action.run(() => requestApi(`/sales/leads/${lead.id}/convert`, { method: "POST", body: JSON.stringify(body) }), {
      success: withOpportunity ? "Lead convertido: cuenta, contacto y oportunidad creados." : "Lead convertido en cuenta y contacto.",
    });
    if (ok) await onSaved();
  }

  return (
    <Modal open={lead !== null} onClose={onClose} busy={action.pending} size="md" title={`Convertir a ${lead?.name ?? ""}`} description="Crea la cuenta y el contacto, y abre una oportunidad en el pipeline.">
      {lead && (
        <form className="space-y-4" onSubmit={submit}>
          <div className="field">
            Cuenta
            <Select
              options={[
                { value: "auto", label: lead.company ? `Crear la empresa «${lead.company}» o usar la que coincida` : "Crear la cuenta o usar la que coincida" },
                { value: "existing", label: "Elegir una cuenta existente" },
              ]}
              value={mode}
              onChange={setMode}
            />
            <span className="text-xs font-normal text-muted">Si el documento, el email o el teléfono coinciden con una sola cuenta, se usa esa cuenta.</span>
          </div>
          {mode === "existing" && (
            <div className="field">
              Cuenta existente
              <AccountSelect value={account} onChange={setAccount} />
              <FieldError message={action.error?.field("account_id")} />
            </div>
          )}
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={withOpportunity} onChange={(event) => setWithOpportunity(event.target.checked)} />
            Crear una oportunidad
          </label>
          {withOpportunity && (
            <div className="grid gap-4 sm:grid-cols-2">
              <label className="field sm:col-span-2">
                Nombre de la oportunidad
                <input className="input" name="opportunity_name" maxLength={200} defaultValue={lead.company ?? lead.name} />
              </label>
              <label className="field">
                Valor ({tenant.currency})
                <input className="input" type="number" name="amount" min={0} step="any" defaultValue={lead.estimated_value ?? ""} />
              </label>
              <label className="field">
                Cierre estimado
                <input className="input" type="date" name="expected_close_date" />
              </label>
              <div className="field sm:col-span-2">
                Asesor
                <Select name="owner_id" options={[{ value: "", label: "El del lead (o yo)" }, ...users]} defaultValue="" />
              </div>
            </div>
          )}
          <ModalActions error={action.error ? action.error.message : undefined}>
            <button type="button" className="btn-secondary" onClick={onClose} disabled={action.pending}>
              Cancelar
            </button>
            <ActionButton pending={action.pending} pendingLabel="Convirtiendo…" disabled={mode === "existing" && !account}>
              Convertir
            </ActionButton>
          </ModalActions>
        </form>
      )}
    </Modal>
  );
}

function ImportModal({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: () => Promise<void> }) {
  const action = useAction();
  const [result, setResult] = useState<ImportResult | null>(null);

  useEffect(() => {
    if (!open) return;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setResult(null);
    action.clearError();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const body = new FormData(event.currentTarget);
    const ok = await action.run(async () => setResult((await requestApi<{ data: ImportResult }>("/sales/leads/import", { method: "POST", body })).data));
    if (ok) await onDone();
  }

  return (
    <Modal open={open} onClose={onClose} busy={action.pending} title="Importar leads" description="Archivo CSV o Excel con encabezados en la primera fila.">
      {result ? (
        <div className="space-y-3">
          <Notice tone={result.created + result.updated > 0 ? "success" : "info"}>
            {result.created} creados · {result.updated} actualizados · {result.skipped} omitidos
          </Notice>
          {result.errors.length > 0 && (
            <ul className="max-h-40 list-disc overflow-auto pl-5 text-sm text-red-700">
              {result.errors.map((line) => (
                <li key={line}>{line}</li>
              ))}
            </ul>
          )}
          <ModalActions>
            <button type="button" className="btn-primary" onClick={onClose}>
              Listo
            </button>
          </ModalActions>
        </div>
      ) : (
        <form className="space-y-4" onSubmit={submit}>
          <p className="text-sm text-muted">
            Columnas reconocidas: nombre, empresa, email, teléfono, cargo, tipo de documento, documento, valor, notas e id. Con la columna <strong>id</strong>, volver a importar actualiza el lead en vez de duplicarlo.
          </p>
          <label className="field">
            Archivo
            <input className="input" type="file" name="file" accept=".csv,.txt,.xlsx" required />
            <FieldError message={action.error?.field("file")} />
          </label>
          <ModalActions error={action.error && !action.error.field("file") ? action.error.message : undefined}>
            <button type="button" className="btn-secondary" onClick={onClose} disabled={action.pending}>
              Cancelar
            </button>
            <ActionButton pending={action.pending} pendingLabel="Importando…" icon={<Upload className="size-4" />}>
              Importar
            </ActionButton>
          </ModalActions>
        </form>
      )}
    </Modal>
  );
}
