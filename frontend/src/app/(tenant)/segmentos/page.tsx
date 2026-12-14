"use client";

import { Plus, RefreshCw, Trash2, Users } from "lucide-react";
import Link from "next/link";
import { type FormEvent, Suspense, useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, Spinner } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate } from "@/lib/format";
import { segmentKey } from "@/lib/segments";
import { useAction } from "@/lib/useAction";
import { useModalParam } from "@/lib/useModalParam";

type Condition = { field: string; operator: string; value: string };
type Segment = {
  id: number;
  key: string;
  name: string;
  description: string | null;
  rules: { operator: "and" | "or"; conditions: Condition[] };
  members_count: number;
  evaluated_at: string | null;
};
type Member = {
  id: number;
  account: { id: number; name: string; type: string; email: string | null; phone: string | null } | null;
};

const baseFields = [
  { value: "name", label: "Nombre de cuenta" },
  { value: "type", label: "Tipo de cuenta" },
  { value: "zone", label: "Zona" },
  { value: "score.priority", label: "Puntaje de prioridad" },
  { value: "score.churn_risk", label: "Riesgo de abandono" },
  { value: "score.second_purchase_probability", label: "Probabilidad de segunda compra" },
  { value: "score.promo_sensitivity", label: "Sensibilidad promocional" },
  { value: "score.total_orders", label: "Número de compras" },
  { value: "score.average_order_value", label: "Compra promedio" },
  { value: "score.days_since_last_order", label: "Días desde la última compra" },
];
const operators = [
  { value: "=", label: "es igual a" },
  { value: "!=", label: "es distinto de" },
  { value: ">", label: "mayor que" },
  { value: ">=", label: "mayor o igual que" },
  { value: "<", label: "menor que" },
  { value: "<=", label: "menor o igual que" },
  { value: "contains", label: "contiene" },
  { value: "is_set", label: "tiene valor" },
  { value: "is_not_set", label: "no tiene valor" },
];
const noValue = ["is_set", "is_not_set"];
const newCondition = (): Condition => ({ field: "score.priority", operator: ">=", value: "70" });

function SegmentsScreen() {
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const createModal = useModalParam();
  const [segments, setSegments] = useState<Segment[] | null>(null);
  const [loadError, setLoadError] = useState("");
  const [selected, setSelected] = useState<Segment | null>(null);
  const [members, setMembers] = useState<Member[] | null>(null);
  const [memberMeta, setMemberMeta] = useState<{ page: number; lastPage: number; total: number } | null>(null);
  const [memberSearch, setMemberSearch] = useState("");
  const [membersLoading, setMembersLoading] = useState(false);
  const memberRequest = useRef(0);
  const searchTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const [name, setName] = useState("");
  const [ruleOp, setRuleOp] = useState<"and" | "or">("and");
  const [conditions, setConditions] = useState<Condition[]>([newCondition()]);
  const [fields, setFields] = useState(baseFields);
  const [evaluating, setEvaluating] = useState<number | null>(null);
  const creating = useAction();

  const load = useCallback(async () => {
    try {
      const [result, definitions] = await Promise.all([
        requestApi<{ data: Segment[] }>("/segments"),
        requestApi<{ data: { key: string; label: string; is_active: boolean }[] }>("/field-definitions"),
      ]);
      setSegments(result.data);
      setFields([
        ...baseFields,
        ...definitions.data
          .filter((field) => field.is_active)
          .map((field) => ({ value: `custom_fields.${field.key}`, label: `Campo: ${field.label}` })),
      ]);
      setLoadError("");
      return result.data;
    } catch (caught) {
      setLoadError(errorMessage(caught, "No se pudieron cargar los segmentos."));
      return null;
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const loadMembers = async (segment: Segment, page: number, search: string) => {
    const request = ++memberRequest.current;
    setMembersLoading(true);
    try {
      const query = new URLSearchParams({ page: String(page) });
      if (search.trim()) query.set("search", search.trim());
      const result = await requestApi<{ data: Member[]; current_page: number; last_page: number; total: number }>(
        `/segments/${segment.id}/members?${query}`,
      );
      if (request !== memberRequest.current) return;
      setMembers(result.data);
      setMemberMeta({ page: result.current_page, lastPage: result.last_page, total: result.total });
    } catch (caught) {
      if (request !== memberRequest.current) return;
      setMembers([]);
      setMemberMeta(null);
      toast.error(errorMessage(caught, "No se pudieron cargar las cuentas del segmento."));
    } finally {
      if (request === memberRequest.current) setMembersLoading(false);
    }
  };

  const choose = async (segment: Segment) => {
    setSelected(segment);
    setMembers(null);
    setMemberMeta(null);
    setMemberSearch("");
    await loadMembers(segment, 1, "");
  };

  const searchMembers = (value: string) => {
    setMemberSearch(value);
    if (searchTimer.current) clearTimeout(searchTimer.current);
    if (!selected) return;
    const segment = selected;
    searchTimer.current = setTimeout(() => void loadMembers(segment, 1, value), 300);
  };

  const closeCreate = () => {
    createModal.hide();
    creating.clearError();
  };

  const save = async (event: FormEvent) => {
    event.preventDefault();
    const ok = await creating.run(
      () =>
        requestApi("/segments", {
          method: "POST",
          body: JSON.stringify({
            name: name.trim(),
            key: segmentKey(name),
            rules: {
              operator: ruleOp,
              conditions: conditions.map((condition) => ({
                ...condition,
                value: noValue.includes(condition.operator) ? null : condition.value,
              })),
            },
          }),
        }),
      { success: "Segmento creado. Evalúalo para calcular sus cuentas.", fallback: "No se pudo guardar el segmento." },
    );
    if (ok) {
      setName("");
      setRuleOp("and");
      setConditions([newCondition()]);
      createModal.hide();
      await load();
    }
  };

  const evaluate = async (segment: Segment) => {
    setEvaluating(segment.id);
    try {
      const result = await requestApi<{ data: { members_count: number } }>(`/segments/${segment.id}/evaluate`, {
        method: "POST",
      });
      toast.success(`${segment.name}: ${result.data.members_count} cuentas.`);
      const updated = (await load())?.find((item) => item.id === segment.id);
      if (updated) await choose(updated);
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo evaluar el segmento."));
    } finally {
      setEvaluating(null);
    }
  };

  const remove = async (segment: Segment) => {
    if (!window.confirm(`¿Eliminar el segmento "${segment.name}"? Los recorridos que lo usen dejarán de tener audiencia.`)) {
      return;
    }
    try {
      await requestApi(`/segments/${segment.id}`, { method: "DELETE" });
      toast.success("Segmento eliminado.");
      if (selected?.id === segment.id) {
        setSelected(null);
        setMembers(null);
      }
      await load();
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo eliminar el segmento."));
    }
  };

  const updateCondition = (index: number, patch: Partial<Condition>) =>
    setConditions((previous) => previous.map((condition, i) => (i === index ? { ...condition, ...patch } : condition)));

  return (
    <div className="space-y-6">
      <PageHeader
        title="Segmentos"
        description="Define audiencias con datos de cuenta y puntajes de recompra."
        actions={
          canManage && (
            <button type="button" className="btn-primary" onClick={createModal.show}>
              <Plus className="size-4" aria-hidden="true" />
              Nuevo segmento
            </button>
          )
        }
      />
      {loadError && (
        <Notice tone="error">
          {loadError}{" "}
          <button type="button" className="underline" onClick={() => void load()}>
            Reintentar
          </button>
        </Notice>
      )}

      <Panel title="Segmentos guardados" description="Selecciona un segmento para ver sus cuentas actuales.">
        <div className="grid gap-6 lg:grid-cols-2">
          <div className="divide-y divide-line">
            {segments === null && !loadError && (
              <p className="flex items-center gap-2 py-6 text-sm text-muted">
                <Spinner /> Cargando segmentos…
              </p>
            )}
            {segments?.map((segment) => (
              <div
                key={segment.id}
                className={`flex items-center justify-between gap-3 py-3 ${selected?.id === segment.id ? "bg-brand-50/50" : ""}`}
              >
                <button type="button" className="min-w-0 text-left" onClick={() => void choose(segment)}>
                  <span className="block font-medium text-ink">{segment.name}</span>
                  <span className="text-sm text-muted">
                    {segment.members_count} cuentas ·{" "}
                    {segment.evaluated_at ? `evaluado ${formatDate(segment.evaluated_at, tenant)}` : "sin evaluar"}
                  </span>
                </button>
                {canManage && (
                  <div className="flex shrink-0 gap-2">
                    <ActionButton
                      type="button"
                      className="btn-secondary px-2.5 py-1.5"
                      pending={evaluating === segment.id}
                      disabled={evaluating !== null}
                      icon={<RefreshCw className="size-4" aria-hidden="true" />}
                      onClick={() => void evaluate(segment)}
                    >
                      Evaluar
                    </ActionButton>
                    <button
                      type="button"
                      className="btn-ghost px-2 py-1.5"
                      aria-label={`Eliminar ${segment.name}`}
                      onClick={() => void remove(segment)}
                    >
                      <Trash2 className="size-4" aria-hidden="true" />
                    </button>
                  </div>
                )}
              </div>
            ))}
            {segments?.length === 0 && (
              <EmptyState icon={<Users className="size-6" aria-hidden="true" />} title="Aún no hay segmentos">
                {canManage
                  ? "Crea uno con «Nuevo segmento», por ejemplo cuentas con más de 30 días sin comprar."
                  : "Un administrador puede crear segmentos para agrupar cuentas."}
              </EmptyState>
            )}
          </div>
          <div>
            {selected ? (
              <>
                <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                  <h3 className="font-semibold">
                    {selected.name} · cuentas actuales
                    {memberMeta && <span className="ml-2 text-sm font-normal text-muted">({memberMeta.total})</span>}
                  </h3>
                  <input
                    className="input w-72"
                    type="search"
                    aria-label="Buscar cuenta en el segmento"
                    placeholder="Buscar nombre, correo o documento…"
                    value={memberSearch}
                    onChange={(event) => searchMembers(event.target.value)}
                  />
                </div>
                {members === null && (
                  <p className="flex items-center gap-2 text-sm text-muted">
                    <Spinner /> Cargando cuentas…
                  </p>
                )}
                <div
                  className={`table-scroll-capped transition-opacity ${membersLoading && members !== null ? "opacity-60" : ""}`}
                >
                  {members?.map((member) => (
                    <div key={member.id} className="flex items-center gap-3 border-b border-line py-2">
                      <Users className="size-4 shrink-0 text-muted" aria-hidden="true" />
                      {member.account ? (
                        <Link href={`/cuentas?cuenta=${member.account.id}`} className="hover:text-brand-700 hover:underline">
                          {member.account.name}
                        </Link>
                      ) : (
                        <span>Cuenta eliminada</span>
                      )}
                      <span className="ml-auto truncate text-xs text-muted">
                        {member.account?.email || member.account?.phone || member.account?.type}
                      </span>
                    </div>
                  ))}
                </div>
                {members?.length === 0 && (
                  <p className="text-sm text-muted">
                    {memberSearch.trim()
                      ? "Ninguna cuenta del segmento coincide con la búsqueda."
                      : selected.evaluated_at
                        ? "El segmento no tiene cuentas actuales."
                        : "El segmento aún no se ha evaluado."}
                  </p>
                )}
                {memberMeta && (
                  <Pager
                    page={memberMeta.page}
                    lastPage={memberMeta.lastPage}
                    total={memberMeta.total}
                    noun="cuentas"
                    loading={membersLoading}
                    onPage={(page) => void loadMembers(selected, page, memberSearch)}
                  />
                )}
              </>
            ) : (
              <p className="py-6 text-sm text-muted">Selecciona un segmento para ver sus cuentas.</p>
            )}
          </div>
        </div>
      </Panel>

      <Modal
        open={createModal.open}
        onClose={closeCreate}
        busy={creating.pending}
        size="lg"
        title="Nuevo segmento"
        description="Combina condiciones sobre datos de la cuenta, puntajes y campos personalizados."
      >
        <form className="space-y-4" onSubmit={save}>
          <div className="grid gap-3 sm:grid-cols-[1fr_auto]">
            <label className="field">
              Nombre
              <input
                className="input"
                required
                maxLength={160}
                placeholder="Ej. Sin compra hace 30 días"
                value={name}
                onChange={(event) => setName(event.target.value)}
              />
            </label>
            <label className="field">
              Lógica
              <Select
                aria-label="Lógica de condiciones"
                options={[
                  { value: "and", label: "Todas (Y)" },
                  { value: "or", label: "Cualquiera (O)" },
                ]}
                value={ruleOp}
                onChange={(value) => setRuleOp(value as "and" | "or")}
              />
            </label>
          </div>
          {conditions.map((condition, index) => (
            <div key={index} className="grid gap-2 md:grid-cols-[1fr_1fr_1fr_auto]">
              <Select
                aria-label="Campo"
                options={fields}
                value={condition.field}
                onChange={(value) => updateCondition(index, { field: value })}
              />
              <Select
                aria-label="Operador"
                options={operators}
                value={condition.operator}
                onChange={(value) => updateCondition(index, { operator: value })}
              />
              <input
                className="input"
                aria-label="Valor"
                value={noValue.includes(condition.operator) ? "" : condition.value}
                disabled={noValue.includes(condition.operator)}
                onChange={(event) => updateCondition(index, { value: event.target.value })}
              />
              <button
                type="button"
                className="btn-secondary"
                aria-label="Quitar condición"
                disabled={conditions.length === 1}
                onClick={() => setConditions((previous) => previous.filter((_, i) => i !== index))}
              >
                <Trash2 className="size-4" aria-hidden="true" />
              </button>
            </div>
          ))}
          <button
            type="button"
            className="btn-secondary"
            disabled={conditions.length >= 30}
            onClick={() => setConditions((previous) => [...previous, newCondition()])}
          >
            <Plus className="size-4" aria-hidden="true" />
            Condición
          </button>
          <ModalActions error={creating.error?.message}>
            <button type="button" className="btn-secondary" disabled={creating.pending} onClick={closeCreate}>
              Cancelar
            </button>
            <ActionButton type="submit" pending={creating.pending} pendingLabel="Creando…" disabled={!name.trim()}>
              Crear segmento
            </ActionButton>
          </ModalActions>
        </form>
      </Modal>
    </div>
  );
}

export default function SegmentsPage() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <SegmentsScreen />
      </Suspense>
    </RequirePermission>
  );
}
