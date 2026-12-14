"use client";

import { BriefcaseBusiness, CheckCircle2, RefreshCw, Settings2 } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useMemo, useRef, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError, FullScreenLoader } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type Queue = "upcoming_replenishment" | "overdue_repurchase" | "lagging_segments" | "upsell";

type Task = {
  id: number;
  account_id: number;
  account_name: string | null;
  priority: number | null;
  queue: Queue | null;
  title: string;
  description: string | null;
  due_at: string | null;
  completed_at: string | null;
  assigned_to: number | null;
  assignee: string | null;
  product_name: string | null;
  segment_name: string | null;
  channel: string | null;
  outcome: string | null;
  outcome_note: string | null;
};

type InboxSettings = {
  upcoming_replenishment: { enabled: boolean; days_ahead: number };
  overdue_repurchase: { enabled: boolean; grace_days: number; max_days_overdue: number };
  lagging_segments: { enabled: boolean; segment_ids: number[]; days_without_purchase: number };
  upsell: { enabled: boolean; min_orders: number; max_churn_risk: number; below_average_ratio: number };
  default_channel: string;
  default_assignee: number | null;
};

type Named = { id: number; name: string; sku?: string | null };

const QUEUES: { value: Queue; label: string; description: string }[] = [
  { value: "upcoming_replenishment", label: "Reposición próxima", description: "Clientes cuya fecha de recompra se acerca." },
  { value: "overdue_repurchase", label: "Recompra vencida", description: "La fecha estimada pasó sin una nueva compra." },
  { value: "lagging_segments", label: "Segmentos atrasados", description: "Miembros de segmentos elegidos que dejaron de comprar." },
  { value: "upsell", label: "Potencial de subir", description: "Compran seguido, pero con un ticket menor al promedio." },
];
const STATUSES = [
  { value: "open", label: "Pendientes" },
  { value: "overdue", label: "Vencidas" },
  { value: "completed", label: "Completadas" },
  { value: "all", label: "Todas" },
];
const CHANNELS = [
  { value: "phone", label: "Teléfono" },
  { value: "whatsapp", label: "WhatsApp" },
  { value: "email", label: "Email" },
  { value: "sms", label: "SMS" },
];
const OUTCOMES = [
  { value: "contacted", label: "Contactado", description: "Se habló con el cliente; la tarea se cierra." },
  { value: "no_answer", label: "Sin respuesta", description: "No contestó; la tarea se cierra." },
  {
    value: "purchase",
    label: "Ya compró",
    description: "Compró con nosotros; se cierran también los otros recordatorios de este producto.",
  },
  {
    value: "bought_elsewhere",
    label: "Compró en otro lugar",
    description: "Ya lo compró en otro lado (venta perdida); se cierran los otros recordatorios de este producto.",
  },
  {
    value: "postponed",
    label: "Aplaza",
    description: "El cliente pide que lo contacten más adelante; se abre una tarea nueva en la fecha que indique.",
  },
  { value: "follow_up", label: "Programar seguimiento", description: "El asesor decide volver a contactarlo; se abre una tarea nueva." },
  { value: "not_interested", label: "No interesado", description: "No quiere el producto; la tarea se cierra." },
];
const needsDate = (value: string) => value === "follow_up" || value === "postponed";
const label = (list: { value: string; label: string }[], value: string | null) => list.find((item) => item.value === value)?.label ?? value;

function CommercialInbox() {
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const canSeeUsers = useCan("users.view");
  const [tasks, setTasks] = useState<Task[] | null>(null);
  const [counts, setCounts] = useState<Record<Queue, number> | null>(null);
  const [products, setProducts] = useState<Named[]>([]);
  const [segments, setSegments] = useState<Named[]>([]);
  const [advisors, setAdvisors] = useState<Named[]>([]);
  const [queue, setQueue] = useState<Queue | "">("");
  const [status, setStatus] = useState("open");
  const [channel, setChannel] = useState("");
  const [product, setProduct] = useState("");
  const [segment, setSegment] = useState("");
  const [advisor, setAdvisor] = useState("");
  const [current, setCurrent] = useState<Task | null>(null);
  const [outcome, setOutcome] = useState("contacted");
  const [settings, setSettings] = useState<InboxSettings | null>(null);
  const [settingsOpen, setSettingsOpen] = useState(false);
  const [generating, setGenerating] = useState(false);
  const [loading, setLoading] = useState(true);
  const request = useRef(0);
  const outcomeAction = useAction();
  const settingsAction = useAction();

  const load = useCallback(async () => {
    const params = new URLSearchParams({ status, per_page: "100" });
    if (queue) params.set("queue", queue);
    if (channel) params.set("channel", channel);
    if (product) params.set("product_id", product);
    if (segment) params.set("segment_id", segment);
    if (advisor) params.set("assigned_to", advisor);
    const current = ++request.current;
    setLoading(true);
    try {
      const result = await requestApi<{ data: Task[]; meta: { queues: Record<Queue, number> } }>(`/commercial/inbox?${params}`);
      if (current !== request.current) return;
      setTasks(result.data);
      setCounts(result.meta.queues);
    } catch (caught) {
      if (current !== request.current) return;
      setTasks([]);
      toast.error(errorMessage(caught, "No se pudo cargar la bandeja."));
    } finally {
      if (current === request.current) setLoading(false);
    }
  }, [status, queue, channel, product, segment, advisor]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  useEffect(() => {
    Promise.all([
      requestApi<{ data: Named[] }>("/products?per_page=100"),
      requestApi<{ data: Named[] }>("/segments"),
      canSeeUsers ? requestApi<{ data: Named[] }>("/users?per_page=100") : Promise.resolve({ data: [] as Named[] }),
      requestApi<{ data: InboxSettings }>("/commercial/inbox-settings"),
    ])
      .then(([productList, segmentList, userList, inboxSettings]) => {
        setProducts(productList.data);
        setSegments(segmentList.data);
        setAdvisors(userList.data);
        setSettings(inboxSettings.data);
      })
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudieron cargar los filtros.")));
  }, [canSeeUsers]);

  const advisorOptions = useMemo(() => advisors.map((user) => ({ value: String(user.id), label: user.name })), [advisors]);

  async function generate() {
    setGenerating(true);
    try {
      const result = await requestApi<{ data: { created: number } }>("/commercial/inbox/generate", { method: "POST" });
      toast.success(result.data.created === 1 ? "Se creó 1 tarea nueva." : `Se crearon ${result.data.created} tareas nuevas.`);
      await load();
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo actualizar la bandeja."));
    } finally {
      setGenerating(false);
    }
  }

  function openOutcome(task: Task) {
    outcomeAction.clearError();
    setOutcome("contacted");
    setCurrent(task);
  }

  async function saveOutcome(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!current) return;
    const form = new FormData(event.currentTarget);
    const assignee = String(form.get("assigned_to") ?? "");
    const body = {
      outcome,
      outcome_note: String(form.get("outcome_note") ?? "") || null,
      channel: String(form.get("channel") ?? "") || undefined,
      assigned_to: assignee ? Number(assignee) : undefined,
      follow_up_at: needsDate(outcome) ? String(form.get("follow_up_at") ?? "") : undefined,
    };
    const ok = await outcomeAction.run(() => requestApi(`/commercial/activities/${current.id}/outcome`, { method: "POST", body: JSON.stringify(body) }), {
      success: "Resultado registrado.",
    });
    if (ok) {
      setCurrent(null);
      await load();
    }
  }

  async function saveSettings(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!settings) return;
    const form = new FormData(event.currentTarget);
    const number = (name: string) => Number(form.get(name));
    const checked = (name: string) => form.get(name) === "on";
    const assignee = String(form.get("default_assignee") ?? "");
    const next: InboxSettings = {
      upcoming_replenishment: { enabled: checked("upcoming.enabled"), days_ahead: number("upcoming.days_ahead") },
      overdue_repurchase: { enabled: checked("overdue.enabled"), grace_days: number("overdue.grace_days"), max_days_overdue: number("overdue.max_days_overdue") },
      lagging_segments: {
        enabled: checked("lagging.enabled"),
        segment_ids: form.getAll("lagging.segment_ids").map(Number),
        days_without_purchase: number("lagging.days_without_purchase"),
      },
      upsell: { enabled: checked("upsell.enabled"), min_orders: number("upsell.min_orders"), max_churn_risk: number("upsell.max_churn_risk"), below_average_ratio: number("upsell.below_average_ratio") },
      default_channel: String(form.get("default_channel")),
      default_assignee: assignee ? Number(assignee) : null,
    };
    const ok = await settingsAction.run(
      async () => setSettings((await requestApi<{ data: InboxSettings }>("/commercial/inbox-settings", { method: "PUT", body: JSON.stringify(next) })).data),
      { success: "Reglas de la bandeja guardadas." },
    );
    if (ok) setSettingsOpen(false);
  }

  const activeQueue = QUEUES.find((item) => item.value === queue);

  return (
    <div className="space-y-6">
      <FullScreenLoader show={loading} label="Cargando seguimientos…" />
      <PageHeader
        title="Bandeja comercial"
        description="Seguimientos sugeridos para tus asesores, ordenados por la prioridad de cada cuenta."
        actions={
          canManage && (
            <>
              <button type="button" className="btn-secondary" onClick={() => setSettingsOpen(true)} disabled={!settings}>
                <Settings2 className="size-4" />
                Reglas
              </button>
              <ActionButton type="button" pending={generating} pendingLabel="Actualizando…" icon={<RefreshCw className="size-4" />} onClick={() => void generate()}>
                Actualizar bandeja
              </ActionButton>
            </>
          )
        }
      />

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        {QUEUES.map((item) => {
          const selected = queue === item.value;
          return (
            <button
              key={item.value}
              type="button"
              onClick={() => setQueue(selected ? "" : item.value)}
              disabled={loading}
              aria-pressed={selected}
              className={`card p-4 text-left transition ${selected ? "border-brand-800 bg-brand-800 shadow-md" : "hover:border-brand-300 hover:bg-brand-50"}`}
            >
              <span className={`block text-sm ${selected ? "text-accent-300" : "text-muted"}`}>{item.label}</span>
              <span className={`mt-1 block font-display text-3xl ${selected ? "text-white" : "text-ink"}`}>{counts ? counts[item.value] : "—"}</span>
              <span className={`mt-1 block text-xs ${selected ? "text-brand-100" : "text-muted"}`}>{item.description}</span>
            </button>
          );
        })}
      </div>

      <Panel title="Filtros" bodyClassName="p-4">
        <div className="grid gap-3 md:grid-cols-5">
          <Select aria-label="Estado" options={STATUSES} value={status} onChange={setStatus} />
          <Select aria-label="Canal" options={[{ value: "", label: "Todos los canales" }, ...CHANNELS]} value={channel} onChange={setChannel} />
          <Select
            aria-label="Producto"
            options={[{ value: "", label: "Todos los productos" }, ...products.map((item) => ({ value: String(item.id), label: item.name, hint: item.sku ?? undefined }))]}
            value={product}
            onChange={setProduct}
          />
          <Select aria-label="Segmento" options={[{ value: "", label: "Todos los segmentos" }, ...segments.map((item) => ({ value: String(item.id), label: item.name }))]} value={segment} onChange={setSegment} />
          <Select aria-label="Asesor" options={[{ value: "", label: "Todos los asesores" }, ...advisorOptions]} value={advisor} onChange={setAdvisor} />
        </div>
      </Panel>

      <Panel title={activeQueue ? activeQueue.label : "Seguimientos"} description={tasks ? `${tasks.length} tareas` : "Cargando…"}>
        {tasks !== null && tasks.length === 0 ? (
          <EmptyState icon={<BriefcaseBusiness className="size-6" />} title="No hay tareas para estos filtros">
            Las tareas nacen de los ciclos de compra, los segmentos y los puntajes. Se actualizan cada mañana o con “Actualizar bandeja”.
          </EmptyState>
        ) : (
          <ul className="-my-2 max-h-[65dvh] divide-y divide-line overflow-y-auto pr-1">
            {(tasks ?? []).map((task) => {
              const overdue = task.due_at !== null && !task.completed_at && new Date(task.due_at) < new Date();
              return (
                <li key={task.id} className="flex flex-col gap-3 py-4 lg:flex-row lg:items-center lg:justify-between">
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <h3 className="font-semibold text-ink">{task.title}</h3>
                      {task.queue && <span className="rounded-full bg-brand-50 px-2 py-0.5 text-xs text-brand-800">{label(QUEUES, task.queue)}</span>}
                      {task.due_at && (
                        <span className={`rounded-full px-2 py-0.5 text-xs ${overdue ? "bg-red-50 text-red-700" : "bg-canvas text-muted"}`}>
                          {overdue ? "Vencida · " : ""}
                          {formatDate(task.due_at, tenant)}
                        </span>
                      )}
                    </div>
                    <p className="mt-1 text-sm text-ink">
                      {task.account_name ?? `Cuenta #${task.account_id}`}
                      {task.priority !== null && <span className="text-muted"> · prioridad {task.priority.toFixed(0)}</span>}
                    </p>
                    <p className="mt-0.5 text-xs text-muted">
                      {[task.assignee ? `Asesor: ${task.assignee}` : "Sin asesor", label(CHANNELS, task.channel), task.product_name, task.segment_name].filter(Boolean).join(" · ")}
                    </p>
                    {task.description && <p className="mt-1 text-sm text-muted">{task.description}</p>}
                    {task.outcome && (
                      <p className="mt-1 text-sm">
                        Resultado: {label(OUTCOMES, task.outcome)}
                        {task.outcome_note ? ` — ${task.outcome_note}` : ""}
                      </p>
                    )}
                  </div>
                  {canManage && !task.completed_at && (
                    <button type="button" className="btn-secondary shrink-0" onClick={() => openOutcome(task)}>
                      <CheckCircle2 className="size-4" />
                      Registrar resultado
                    </button>
                  )}
                </li>
              );
            })}
          </ul>
        )}
      </Panel>

      <Modal open={current !== null} onClose={() => setCurrent(null)} busy={outcomeAction.pending} title="Registrar resultado" description={current ? `${current.account_name ?? ""} · ${current.title}` : undefined}>
        {current && (
          <form key={current.id} className="grid gap-4 sm:grid-cols-2" onSubmit={saveOutcome}>
            <label className="field sm:col-span-2">
              Resultado
              <Select aria-label="Resultado" options={OUTCOMES} value={outcome} onChange={setOutcome} />
              <span className="text-xs text-muted">{OUTCOMES.find((item) => item.value === outcome)?.description}</span>
              <FieldError message={outcomeAction.error?.field("outcome")} />
            </label>
            <label className="field">
              Canal
              <Select name="channel" options={CHANNELS} defaultValue={current.channel ?? "phone"} />
            </label>
            <label className="field">
              Asesor
              <Select name="assigned_to" options={[{ value: "", label: "Sin asignar" }, ...advisorOptions]} defaultValue={current.assigned_to ? String(current.assigned_to) : ""} />
              <FieldError message={outcomeAction.error?.field("assigned_to")} />
            </label>
            {needsDate(outcome) && (
              <label className="field sm:col-span-2">
                {outcome === "postponed" ? "Contactar de nuevo el" : "Fecha del seguimiento"}
                <input className="input" type="datetime-local" name="follow_up_at" required />
                <FieldError message={outcomeAction.error?.field("follow_up_at")} />
              </label>
            )}
            <label className="field sm:col-span-2">
              Nota
              <textarea className="input min-h-24" name="outcome_note" maxLength={5000} />
            </label>
            <div className="sm:col-span-2">
              <ModalActions error={outcomeAction.error && !Object.keys(outcomeAction.error.errors).length ? outcomeAction.error.message : undefined}>
                <button type="button" className="btn-secondary" onClick={() => setCurrent(null)} disabled={outcomeAction.pending}>
                  Cancelar
                </button>
                <ActionButton pending={outcomeAction.pending} pendingLabel="Guardando…">
                  Guardar
                </ActionButton>
              </ModalActions>
            </div>
          </form>
        )}
      </Modal>

      <Modal open={settingsOpen} onClose={() => setSettingsOpen(false)} busy={settingsAction.pending} size="lg" title="Reglas de la bandeja" description="Qué bandejas se llenan cada mañana y con qué umbrales.">
        {settings && (
          <form className="space-y-5" onSubmit={saveSettings}>
            <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-2">
              <label className="flex items-center gap-2 font-medium sm:col-span-2">
                <input type="checkbox" name="upcoming.enabled" defaultChecked={settings.upcoming_replenishment.enabled} /> Reposición próxima
              </label>
              <label className="field">
                Días de anticipación al recordatorio
                <input className="input" type="number" name="upcoming.days_ahead" min={0} max={60} defaultValue={settings.upcoming_replenishment.days_ahead} />
              </label>
            </fieldset>
            <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-2">
              <label className="flex items-center gap-2 font-medium sm:col-span-2">
                <input type="checkbox" name="overdue.enabled" defaultChecked={settings.overdue_repurchase.enabled} /> Recompra vencida
              </label>
              <label className="field">
                Días de gracia tras la fecha estimada
                <input className="input" type="number" name="overdue.grace_days" min={0} max={60} defaultValue={settings.overdue_repurchase.grace_days} />
              </label>
              <label className="field">
                Dejar de insistir tras (días)
                <input className="input" type="number" name="overdue.max_days_overdue" min={1} max={365} defaultValue={settings.overdue_repurchase.max_days_overdue} />
              </label>
            </fieldset>
            <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-2">
              <label className="flex items-center gap-2 font-medium sm:col-span-2">
                <input type="checkbox" name="lagging.enabled" defaultChecked={settings.lagging_segments.enabled} /> Segmentos atrasados
              </label>
              <label className="field">
                Días sin comprar
                <input className="input" type="number" name="lagging.days_without_purchase" min={1} max={730} defaultValue={settings.lagging_segments.days_without_purchase} />
              </label>
              <div className="field sm:col-span-2">
                Segmentos a vigilar
                <div className="mt-1 flex flex-wrap gap-3">
                  {segments.map((item) => (
                    <label key={item.id} className="flex items-center gap-2 text-sm">
                      <input type="checkbox" name="lagging.segment_ids" value={item.id} defaultChecked={settings.lagging_segments.segment_ids.includes(item.id)} />
                      {item.name}
                    </label>
                  ))}
                  {segments.length === 0 && <span className="text-sm text-muted">Aún no hay segmentos.</span>}
                </div>
                <FieldError message={settingsAction.error?.field("lagging_segments.segment_ids")} />
              </div>
            </fieldset>
            <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-3">
              <label className="flex items-center gap-2 font-medium sm:col-span-3">
                <input type="checkbox" name="upsell.enabled" defaultChecked={settings.upsell.enabled} /> Potencial de subir
              </label>
              <label className="field">
                Mínimo de compras
                <input className="input" type="number" name="upsell.min_orders" min={1} max={100} defaultValue={settings.upsell.min_orders} />
              </label>
              <label className="field">
                Riesgo de abandono máximo
                <input className="input" type="number" name="upsell.max_churn_risk" min={0} max={100} defaultValue={settings.upsell.max_churn_risk} />
              </label>
              <label className="field">
                Ticket bajo el promedio (proporción)
                <input className="input" type="number" name="upsell.below_average_ratio" min={0.1} max={1} step={0.05} defaultValue={settings.upsell.below_average_ratio} />
              </label>
            </fieldset>
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="field">
                Canal por defecto
                <Select name="default_channel" options={CHANNELS} defaultValue={settings.default_channel} />
              </label>
              <label className="field">
                Asesor por defecto
                <Select name="default_assignee" options={[{ value: "", label: "Sin asignar" }, ...advisorOptions]} defaultValue={settings.default_assignee ? String(settings.default_assignee) : ""} />
                <FieldError message={settingsAction.error?.field("default_assignee")} />
              </label>
            </div>
            <ModalActions>
              <button type="button" className="btn-secondary" onClick={() => setSettingsOpen(false)} disabled={settingsAction.pending}>
                Cancelar
              </button>
              <ActionButton pending={settingsAction.pending} pendingLabel="Guardando…">
                Guardar reglas
              </ActionButton>
            </ModalActions>
          </form>
        )}
      </Modal>
    </div>
  );
}

export default function Page() {
  return (
    <RequirePermission permission="accounts.view">
      <CommercialInbox />
    </RequirePermission>
  );
}
