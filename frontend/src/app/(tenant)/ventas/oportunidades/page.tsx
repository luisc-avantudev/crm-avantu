"use client";

import { ArrowDown, ArrowUp, CalendarDays, FileText, Plus, RefreshCw, Settings2, SlidersHorizontal, SquareKanban, Trash2, Trophy } from "lucide-react";
import Link from "next/link";
import { type DragEvent, type FormEvent, Suspense, useCallback, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

import { AccountSelect } from "@/components/sales/AccountSelect";
import { SalesGate, StatusBadge } from "@/components/sales/SalesGate";
import { SalesSettingsModal } from "@/components/sales/SalesSettingsModal";
import type { Named, Opportunity, Pipeline, Stage } from "@/components/sales/types";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, PageHeader } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate, formatMoney } from "@/lib/format";
import { columnTotals, moveCard, OPPORTUNITY_SOURCES, STAGE_KINDS, statusTone } from "@/lib/sales";
import { useAction } from "@/lib/useAction";
import { createHref, useModalParam } from "@/lib/useModalParam";

type Contact = { id: number; first_name: string; last_name: string | null };
type StageDraft = { id?: number; name: string; kind: Stage["kind"]; probability: number };

export default function OpportunitiesPage() {
  return (
    <SalesGate>
      <Suspense>
        <Board />
      </Suspense>
    </SalesGate>
  );
}

function Board() {
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const canSettings = useCan("settings.manage");
  const create = useModalParam();
  const [pipelines, setPipelines] = useState<Pipeline[] | null>(null);
  const [pipelineId, setPipelineId] = useState("");
  const [cards, setCards] = useState<Opportunity[] | null>(null);
  const [owner, setOwner] = useState("");
  const [search, setSearch] = useState("");
  const [users, setUsers] = useState<Named[]>([]);
  const [editing, setEditing] = useState<Opportunity | null>(null);
  const [losing, setLosing] = useState<{ card: Opportunity; stage: Stage; index: number } | null>(null);
  const [pipelineOpen, setPipelineOpen] = useState(false);
  const [settingsOpen, setSettingsOpen] = useState(false);
  const [dragged, setDragged] = useState<number | null>(null);
  const [over, setOver] = useState<number | null>(null);
  const moveAction = useAction();
  const generateAction = useAction();

  const pipeline = pipelines?.find((item) => String(item.id) === pipelineId) ?? null;

  const loadPipelines = useCallback(async () => {
    try {
      const list = (await requestApi<{ data: Pipeline[] }>("/sales/pipelines")).data;
      setPipelines(list);
      setPipelineId((current) => (list.some((item) => String(item.id) === current) ? current : String(list.find((item) => item.is_default)?.id ?? list[0]?.id ?? "")));
    } catch (caught) {
      setPipelines([]);
      toast.error(errorMessage(caught, "No se pudieron cargar los pipelines."));
    }
  }, []);

  const loadCards = useCallback(async () => {
    if (!pipelineId) return;
    const params = new URLSearchParams({ pipeline_id: pipelineId });
    if (owner) params.set("owner_id", owner);
    if (search.trim()) params.set("search", search.trim());
    try {
      setCards((await requestApi<{ data: Opportunity[] }>(`/sales/opportunities?${params}`)).data);
    } catch (caught) {
      setCards([]);
      toast.error(errorMessage(caught, "No se pudieron cargar las oportunidades."));
    }
  }, [pipelineId, owner, search]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadPipelines();
    requestApi<{ data: Named[] }>("/users?per_page=100")
      .then((result) => setUsers(result.data))
      .catch(() => setUsers([]));
  }, [loadPipelines]);

  useEffect(() => {
    const timer = window.setTimeout(() => void loadCards(), search ? 300 : 0);
    return () => window.clearTimeout(timer);
  }, [loadCards, search]);

  const userOptions = useMemo(() => users.map((user) => ({ value: String(user.id), label: user.name })), [users]);

  async function drop(card: Opportunity, stage: Stage, index: number, lostReason?: string) {
    if (stage.kind === "lost" && !lostReason) {
      setLosing({ card, stage, index });
      return;
    }
    const before = cards;
    setCards((current) => (current ? moveCard(current, card.id, stage.id, index) : current));
    const ok = await moveAction.run(
      () => requestApi(`/sales/opportunities/${card.id}/move`, { method: "POST", body: JSON.stringify({ stage_id: stage.id, position: index, lost_reason: lostReason ?? null }) }),
      { success: stage.kind === "won" ? `¡Oportunidad ganada: ${card.name}!` : stage.kind === "lost" ? "Oportunidad marcada como perdida." : undefined },
    );
    if (!ok) setCards(before);
    await loadCards();
  }

  function onDrop(event: DragEvent, stage: Stage, index: number) {
    event.preventDefault();
    event.stopPropagation();
    setOver(null);
    const card = cards?.find((item) => item.id === dragged);
    setDragged(null);
    if (!card || !canManage) return;
    if (card.stage_id === stage.id && card.position === index) return;
    void drop(card, stage, index);
  }

  async function generate() {
    let created = 0;
    const ok = await generateAction.run(async () => {
      created = (await requestApi<{ data: { created: number } }>("/sales/opportunities/generate", { method: "POST" })).data.created;
    });
    if (ok) {
      toast.success(created ? `${created} ${created === 1 ? "oportunidad nueva" : "oportunidades nuevas"} por recompra vencida.` : "No hay recompras vencidas nuevas en cuentas empresa.");
      await loadCards();
    }
  }

  const stages = pipeline?.stages ?? [];
  const openCards = (cards ?? []).filter((card) => card.status === "open");
  const totals = columnTotals(openCards, 100);
  const weighted = openCards.reduce((sum, card) => sum + card.weighted_amount, 0);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Oportunidades"
        description="Arrastra cada oportunidad por las etapas del pipeline. Ganada y perdida muestran los cierres de los últimos 30 días."
        actions={
          <>
            {canSettings && (
              <button type="button" className="btn-secondary" onClick={() => setSettingsOpen(true)}>
                <Settings2 className="size-4" />
                Ajustes de ventas
              </button>
            )}
            {canManage && (
              <button type="button" className="btn-secondary" disabled={!pipeline} onClick={() => setPipelineOpen(true)}>
                <SlidersHorizontal className="size-4" />
                Etapas
              </button>
            )}
            {canManage && (
              <button type="button" className="btn-primary" onClick={create.show}>
                <Plus className="size-4" />
                Nueva oportunidad
              </button>
            )}
          </>
        }
      />

      <div className="flex flex-wrap items-center gap-3">
        {pipelines && pipelines.length > 1 && (
          <div className="w-56">
            <Select aria-label="Pipeline" options={pipelines.map((item) => ({ value: String(item.id), label: item.name }))} value={pipelineId} onChange={setPipelineId} />
          </div>
        )}
        <div className="w-56">
          <Select aria-label="Asesor" options={[{ value: "", label: "Todos los asesores" }, ...userOptions]} value={owner} onChange={setOwner} />
        </div>
        <input className="input w-64" type="search" placeholder="Buscar oportunidad o cuenta…" value={search} onChange={(event) => setSearch(event.target.value)} />
        <p className="ml-auto text-sm text-muted">
          <span className="font-semibold text-ink">{totals.count}</span> abiertas · <span className="font-semibold text-ink">{formatMoney(totals.amount, tenant)}</span> en pipeline ·{" "}
          <span className="font-semibold text-ink">{formatMoney(weighted, tenant)}</span> ponderado
        </p>
        {canManage && (
          <ActionButton className="btn-ghost" pending={generateAction.pending} pendingLabel="Revisando…" icon={<RefreshCw className="size-4" />} onClick={() => void generate()}>
            Recompras vencidas
          </ActionButton>
        )}
      </div>

      {cards === null || pipelines === null ? (
        <div className="flex gap-4 overflow-hidden">
          {[0, 1, 2, 3].map((column) => (
            <div key={column} className="h-80 w-72 shrink-0 animate-pulse rounded-2xl bg-brand-100/50" />
          ))}
        </div>
      ) : stages.length === 0 ? (
        <EmptyState icon={<SquareKanban className="size-6" />} title="El pipeline no tiene etapas" />
      ) : (
        <div className="-mx-4 overflow-x-auto px-4 pb-4 sm:-mx-8 sm:px-8">
          <div className="flex min-w-max gap-4">
            {stages.map((stage) => {
              const column = cards.filter((card) => card.stage_id === stage.id).sort((a, b) => a.position - b.position || b.amount - a.amount);
              const sums = columnTotals(column, stage.probability);
              const closed = stage.kind !== "open";
              return (
                <section
                  key={stage.id}
                  aria-label={stage.name}
                  className={`flex w-72 shrink-0 flex-col rounded-2xl border p-3 transition ${
                    over === stage.id ? "border-brand-400 bg-brand-50" : closed ? (stage.kind === "won" ? "border-emerald-200 bg-emerald-50/40" : "border-red-200 bg-red-50/40") : "border-line bg-white/60"
                  }`}
                  onDragOver={(event) => {
                    if (dragged === null || !canManage) return;
                    event.preventDefault();
                    setOver(stage.id);
                  }}
                  onDragLeave={() => setOver((current) => (current === stage.id ? null : current))}
                  onDrop={(event) => onDrop(event, stage, column.length)}
                >
                  <header className="mb-3 px-1">
                    <div className="flex items-center justify-between gap-2">
                      <h2 className="flex items-center gap-1.5 text-sm font-semibold text-ink">
                        {stage.kind === "won" && <Trophy className="size-4 text-emerald-700" />}
                        {stage.name}
                      </h2>
                      <span className="rounded-full bg-white px-2 py-0.5 text-xs font-semibold text-muted ring-1 ring-line">{sums.count}</span>
                    </div>
                    <p className="mt-0.5 text-xs text-muted">
                      {formatMoney(sums.amount, tenant)}
                      {stage.kind === "open" && ` · ${stage.probability} % → ${formatMoney(sums.weighted, tenant)}`}
                    </p>
                  </header>
                  <div className="flex min-h-24 flex-1 flex-col gap-2">
                    {column.map((card, index) => (
                      <article
                        key={card.id}
                        draggable={canManage}
                        onDragStart={(event) => {
                          setDragged(card.id);
                          event.dataTransfer.effectAllowed = "move";
                        }}
                        onDragEnd={() => {
                          setDragged(null);
                          setOver(null);
                        }}
                        onDragOver={(event) => {
                          if (dragged === null || !canManage) return;
                          event.preventDefault();
                          setOver(stage.id);
                        }}
                        onDrop={(event) => onDrop(event, stage, index)}
                        className={`card cursor-pointer p-3 text-left transition hover:border-brand-300 hover:shadow-sm ${dragged === card.id ? "opacity-50" : ""}`}
                      >
                        <button type="button" className="block w-full text-left" onClick={() => setEditing(card)}>
                          <p className="text-sm font-semibold text-ink">{card.name}</p>
                          <p className="mt-0.5 truncate text-xs text-muted">{card.account?.name}</p>
                          <div className="mt-2 flex items-center justify-between gap-2">
                            <span className="text-sm font-semibold text-brand-800">{formatMoney(card.amount, tenant)}</span>
                            {card.expected_close_date && card.status === "open" && (
                              <span className={`inline-flex items-center gap-1 text-xs ${card.expected_close_date < today(tenant.timezone) ? "text-red-700" : "text-muted"}`}>
                                <CalendarDays className="size-3.5" />
                                {formatDate(`${card.expected_close_date}T12:00:00Z`, tenant)}
                              </span>
                            )}
                          </div>
                          <div className="mt-2 flex flex-wrap items-center gap-1.5">
                            {card.source === "repurchase" && <StatusBadge tone="bg-accent-300/30 text-brand-900 ring-accent-400/40">{OPPORTUNITY_SOURCES.repurchase}</StatusBadge>}
                            {card.status === "lost" && card.lost_reason && <StatusBadge tone={statusTone("lost")}>{card.lost_reason}</StatusBadge>}
                            {card.owner && <span className="ml-auto truncate text-xs text-muted">{card.owner.name}</span>}
                          </div>
                        </button>
                      </article>
                    ))}
                    {column.length === 0 && <p className="rounded-xl border border-dashed border-line px-3 py-6 text-center text-xs text-muted">{canManage ? "Arrastra aquí" : "Sin oportunidades"}</p>}
                  </div>
                </section>
              );
            })}
          </div>
        </div>
      )}

      {canManage && pipeline && (
        <OpportunityModal
          open={create.open}
          onClose={create.hide}
          pipeline={pipeline}
          users={userOptions}
          onSaved={async () => {
            create.hide();
            await loadCards();
          }}
        />
      )}
      {pipeline && (
        <OpportunityModal
          open={editing !== null}
          opportunity={editing}
          onClose={() => setEditing(null)}
          pipeline={pipeline}
          users={userOptions}
          readOnly={!canManage}
          onSaved={async () => {
            setEditing(null);
            await loadCards();
          }}
        />
      )}
      <LostReasonModal
        target={losing}
        onClose={() => setLosing(null)}
        onConfirm={async (reason) => {
          if (!losing) return;
          const { card, stage, index } = losing;
          setLosing(null);
          await drop(card, stage, index, reason);
        }}
      />
      {pipeline && (
        <PipelineModal
          open={pipelineOpen}
          pipeline={pipeline}
          onClose={() => setPipelineOpen(false)}
          onSaved={async () => {
            setPipelineOpen(false);
            await loadPipelines();
            await loadCards();
          }}
        />
      )}
      {canSettings && <SalesSettingsModal open={settingsOpen} onClose={() => setSettingsOpen(false)} />}
    </div>
  );
}

function today(timezone: string): string {
  return new Intl.DateTimeFormat("en-CA", { timeZone: timezone }).format(new Date());
}

function OpportunityModal({
  open,
  opportunity = null,
  onClose,
  pipeline,
  users,
  readOnly = false,
  onSaved,
}: {
  open: boolean;
  opportunity?: Opportunity | null;
  onClose: () => void;
  pipeline: Pipeline;
  users: { value: string; label: string }[];
  readOnly?: boolean;
  onSaved: () => Promise<void>;
}) {
  const { tenant } = useTenantSession();
  const action = useAction();
  const deleteAction = useAction();
  const [account, setAccount] = useState("");
  const [contacts, setContacts] = useState<Contact[]>([]);
  const [stageId, setStageId] = useState("");
  const [detail, setDetail] = useState<Opportunity | null>(null);
  const editing = opportunity !== null;

  useEffect(() => {
    if (!open) return;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setAccount(opportunity?.account ? String(opportunity.account.id) : "");
    setStageId(String(opportunity?.stage_id ?? pipeline.stages.find((stage) => stage.kind === "open")?.id ?? ""));
    setDetail(null);
    action.clearError();
    if (opportunity) {
      requestApi<{ data: Opportunity }>(`/sales/opportunities/${opportunity.id}`)
        .then((result) => setDetail(result.data))
        .catch(() => setDetail(null));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, opportunity, pipeline]);

  useEffect(() => {
    if (!account) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setContacts([]);
      return;
    }
    requestApi<{ data: Contact[] }>(`/accounts/${account}/contacts`)
      .then((result) => setContacts(result.data))
      .catch(() => setContacts([]));
  }, [account]);

  const stage = pipeline.stages.find((item) => String(item.id) === stageId);
  const stageOptions = pipeline.stages
    .filter((item) => editing || item.kind === "open")
    .map((item) => ({ value: String(item.id), label: item.name, hint: item.kind === "open" ? `${item.probability} %` : item.kind === "won" ? "Ganada" : "Perdida" }));

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = {
      name: String(form.get("name") ?? ""),
      account_id: Number(account) || null,
      contact_id: Number(form.get("contact_id")) || null,
      stage_id: Number(stageId),
      owner_id: Number(form.get("owner_id")) || null,
      amount: Number(form.get("amount") || 0),
      expected_close_date: String(form.get("expected_close_date") ?? "") || null,
      notes: String(form.get("notes") ?? "") || null,
      ...(stage?.kind === "lost" ? { lost_reason: String(form.get("lost_reason") ?? "") } : {}),
    };
    const ok = await action.run(
      () => requestApi(editing ? `/sales/opportunities/${opportunity.id}` : "/sales/opportunities", { method: editing ? "PATCH" : "POST", body: JSON.stringify(body) }),
      { success: editing ? "Oportunidad actualizada." : "Oportunidad creada." },
    );
    if (ok) await onSaved();
  }

  async function remove() {
    if (!opportunity) return;
    const ok = await deleteAction.run(() => requestApi(`/sales/opportunities/${opportunity.id}`, { method: "DELETE" }), { success: "Oportunidad eliminada." });
    if (ok) await onSaved();
  }

  const error = (field: string) => action.error?.field(field);

  return (
    <Modal
      open={open}
      onClose={onClose}
      busy={action.pending || deleteAction.pending}
      size="lg"
      title={editing ? opportunity.name : "Nueva oportunidad"}
      description={
        editing ? (
          <span className="flex flex-wrap items-center gap-2">
            <StatusBadge tone={statusTone(opportunity.status)}>{opportunity.stage?.name}</StatusBadge>
            <span>{OPPORTUNITY_SOURCES[opportunity.source] ?? opportunity.source}</span>
            {opportunity.account && <span>· {opportunity.account.name}</span>}
          </span>
        ) : (
          "Una venta en curso con una cuenta: valor, etapa y fecha estimada de cierre."
        )
      }
    >
      {open && (
        <form className="grid gap-4 sm:grid-cols-2" onSubmit={submit} key={opportunity?.id ?? "new"}>
          <fieldset disabled={readOnly} className="contents">
            <label className="field sm:col-span-2">
              Nombre
              <input className="input" name="name" required maxLength={200} defaultValue={opportunity?.name ?? ""} placeholder="Ej. Dotación anual 2027" />
              <FieldError message={error("name")} />
            </label>
            <div className="field">
              Cuenta
              <AccountSelect value={account} initial={opportunity?.account} onChange={(value) => setAccount(value)} disabled={readOnly} />
              <FieldError message={error("account_id")} />
            </div>
            <div className="field">
              Contacto
              <Select
                name="contact_id"
                key={`${account}-${contacts.length}`}
                options={[{ value: "", label: "Sin contacto" }, ...contacts.map((contact) => ({ value: String(contact.id), label: `${contact.first_name} ${contact.last_name ?? ""}`.trim() }))]}
                defaultValue={opportunity?.contact ? String(opportunity.contact.id) : ""}
                disabled={readOnly || !account}
              />
              <FieldError message={error("contact_id")} />
            </div>
            <label className="field">
              Valor ({tenant.currency})
              <input className="input" type="number" name="amount" min={0} step="any" required defaultValue={opportunity?.amount ?? ""} />
              <FieldError message={error("amount")} />
            </label>
            <label className="field">
              Fecha estimada de cierre
              <input className="input" type="date" name="expected_close_date" defaultValue={opportunity?.expected_close_date ?? ""} />
              <FieldError message={error("expected_close_date")} />
            </label>
            <div className="field">
              Etapa
              <Select options={stageOptions} value={stageId} onChange={setStageId} disabled={readOnly} />
              <FieldError message={error("stage_id")} />
            </div>
            <div className="field">
              Asesor
              <Select name="owner_id" options={[{ value: "", label: "Sin asesor" }, ...users]} defaultValue={opportunity ? String(opportunity.owner?.id ?? "") : ""} disabled={readOnly} />
              <FieldError message={error("owner_id")} />
            </div>
            {stage?.kind === "lost" && (
              <label className="field sm:col-span-2">
                Motivo de pérdida
                <input className="input" name="lost_reason" required maxLength={255} defaultValue={opportunity?.lost_reason ?? ""} placeholder="Ej. Precio, eligió a la competencia, sin presupuesto" />
                <FieldError message={error("lost_reason")} />
              </label>
            )}
            <label className="field sm:col-span-2">
              Notas
              <textarea className="input min-h-20" name="notes" maxLength={5000} defaultValue={opportunity?.notes ?? ""} />
            </label>
          </fieldset>

          {editing && (
            <div className="sm:col-span-2">
              <div className="mb-2 flex items-center justify-between">
                <h3 className="text-sm font-semibold text-ink">Cotizaciones</h3>
                {!readOnly && (
                  <Link className="btn-ghost px-2 py-1 text-xs" href={`${createHref("/ventas/cotizaciones")}&oportunidad=${opportunity.id}`}>
                    <FileText className="size-4" />
                    Nueva cotización
                  </Link>
                )}
              </div>
              {detail?.quotes?.length ? (
                <ul className="divide-y divide-line rounded-lg border border-line">
                  {detail.quotes.map((quote) => (
                    <li key={quote.id} className="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                      <Link className="font-medium text-brand-700 hover:underline" href={`/ventas/cotizaciones?cotizacion=${quote.id}`}>
                        {quote.number}
                      </Link>
                      <StatusBadge tone={statusTone(quote.status)}>{quoteStatus(quote.status)}</StatusBadge>
                      <span className="ml-auto font-medium">{formatMoney(quote.total, tenant)}</span>
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="text-sm text-muted">{detail ? "Aún no tiene cotizaciones." : "Cargando…"}</p>
              )}
            </div>
          )}

          <div className="sm:col-span-2">
            <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
              {editing && !readOnly && (
                <ActionButton type="button" className="btn-danger sm:mr-auto" pending={deleteAction.pending} icon={<Trash2 className="size-4" />} onClick={() => void remove()}>
                  Eliminar
                </ActionButton>
              )}
              <button type="button" className="btn-secondary" onClick={onClose} disabled={action.pending}>
                {readOnly ? "Cerrar" : "Cancelar"}
              </button>
              {!readOnly && (
                <ActionButton pending={action.pending} pendingLabel="Guardando…">
                  {editing ? "Guardar" : "Crear oportunidad"}
                </ActionButton>
              )}
            </ModalActions>
          </div>
        </form>
      )}
    </Modal>
  );
}

function quoteStatus(status: string): string {
  return { draft: "Borrador", sent: "Enviada", accepted: "Aceptada", rejected: "Rechazada", expired: "Vencida" }[status] ?? status;
}

function LostReasonModal({ target, onClose, onConfirm }: { target: { card: Opportunity } | null; onClose: () => void; onConfirm: (reason: string) => Promise<void> }) {
  return (
    <Modal open={target !== null} onClose={onClose} size="sm" title="¿Por qué se perdió?" description={target?.card.name}>
      <form
        onSubmit={(event) => {
          event.preventDefault();
          const reason = String(new FormData(event.currentTarget).get("reason") ?? "").trim();
          if (reason) void onConfirm(reason);
        }}
      >
        <label className="field">
          Motivo de pérdida
          <input className="input" name="reason" required maxLength={255} placeholder="Ej. Precio, eligió a la competencia" list="lost-reasons" />
          <datalist id="lost-reasons">
            {["Precio", "Eligió a la competencia", "Sin presupuesto", "Sin respuesta", "Proyecto cancelado"].map((reason) => (
              <option key={reason} value={reason} />
            ))}
          </datalist>
        </label>
        <ModalActions>
          <button type="button" className="btn-secondary" onClick={onClose}>
            Cancelar
          </button>
          <button className="btn-danger">Marcar como perdida</button>
        </ModalActions>
      </form>
    </Modal>
  );
}

function PipelineModal({ open, pipeline, onClose, onSaved }: { open: boolean; pipeline: Pipeline; onClose: () => void; onSaved: () => Promise<void> }) {
  const action = useAction();
  const [name, setName] = useState(pipeline.name);
  const [stages, setStages] = useState<StageDraft[]>([]);

  useEffect(() => {
    if (!open) return;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setName(pipeline.name);
    setStages(pipeline.stages.map(({ id, name: stageName, kind, probability }) => ({ id, name: stageName, kind, probability })));
    action.clearError();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, pipeline]);

  const update = (index: number, change: Partial<StageDraft>) => setStages((current) => current.map((stage, position) => (position === index ? { ...stage, ...change } : stage)));
  const shift = (index: number, step: number) =>
    setStages((current) => {
      const next = [...current];
      const [stage] = next.splice(index, 1);
      next.splice(Math.max(0, Math.min(next.length, index + step)), 0, stage);
      return next;
    });

  async function submit(event: FormEvent) {
    event.preventDefault();
    const ok = await action.run(() => requestApi(`/sales/pipelines/${pipeline.id}`, { method: "PATCH", body: JSON.stringify({ name, stages }) }), { success: "Etapas guardadas." });
    if (ok) await onSaved();
  }

  return (
    <Modal open={open} onClose={onClose} busy={action.pending} size="lg" title="Etapas del pipeline" description="Ordena las etapas y define la probabilidad de cierre de cada una; el pronóstico pondera el valor con ella.">
      <form onSubmit={submit} className="space-y-4">
        <label className="field">
          Nombre del pipeline
          <input className="input" value={name} onChange={(event) => setName(event.target.value)} required maxLength={120} />
        </label>
        <div className="space-y-2">
          {stages.map((stage, index) => (
            <div key={stage.id ?? `new-${index}`} className="grid grid-cols-[auto_1fr_8rem_6rem_auto] items-center gap-2">
              <div className="flex flex-col">
                <button type="button" className="text-muted hover:text-ink disabled:opacity-30" aria-label="Subir" disabled={index === 0} onClick={() => shift(index, -1)}>
                  <ArrowUp className="size-4" />
                </button>
                <button type="button" className="text-muted hover:text-ink disabled:opacity-30" aria-label="Bajar" disabled={index === stages.length - 1} onClick={() => shift(index, 1)}>
                  <ArrowDown className="size-4" />
                </button>
              </div>
              <input className="input" aria-label="Nombre de la etapa" value={stage.name} required maxLength={120} onChange={(event) => update(index, { name: event.target.value })} />
              <Select aria-label="Tipo" options={STAGE_KINDS} value={stage.kind} onChange={(kind) => update(index, { kind: kind as Stage["kind"], probability: kind === "won" ? 100 : kind === "lost" ? 0 : stage.probability })} />
              <div className="relative">
                <input className="input pr-7" type="number" aria-label="Probabilidad" min={0} max={100} value={stage.probability} disabled={stage.kind !== "open"} onChange={(event) => update(index, { probability: Number(event.target.value) })} />
                <span className="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-xs text-muted">%</span>
              </div>
              <button type="button" className="btn-ghost px-2 text-red-700" aria-label="Quitar etapa" onClick={() => setStages((current) => current.filter((_, position) => position !== index))}>
                <Trash2 className="size-4" />
              </button>
            </div>
          ))}
        </div>
        <button type="button" className="btn-ghost" onClick={() => setStages((current) => [...current.filter((stage) => stage.kind === "open"), { name: "", kind: "open", probability: 50 }, ...current.filter((stage) => stage.kind !== "open")])}>
          <Plus className="size-4" />
          Agregar etapa
        </button>
        <FieldError message={action.error?.field("stages")} />
        <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
          <button type="button" className="btn-secondary" onClick={onClose} disabled={action.pending}>
            Cancelar
          </button>
          <ActionButton pending={action.pending} pendingLabel="Guardando…">
            Guardar etapas
          </ActionButton>
        </ModalActions>
      </form>
    </Modal>
  );
}
