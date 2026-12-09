"use client";
import { useCallback, useEffect, useState } from "react";
import { Plus, Trash2, Users } from "lucide-react";
import { RequirePermission } from "@/components/RequirePermission";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";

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
type Account = { id: number; name: string; type: string; email: string | null; phone: string | null };
const baseFields = [
  { value: "name", label: "Nombre de cuenta" },
  { value: "type", label: "Tipo de cuenta" },
  { value: "zone", label: "Zona" },
  { value: "score.priority", label: "Puntaje de prioridad" },
  { value: "score.churn_risk", label: "Riesgo de abandono" },
  { value: "score.second_purchase_probability", label: "Probabilidad de segunda compra" },
  { value: "score.promo_sensitivity", label: "Sensibilidad promocional" },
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
function SegmentsScreen() {
  const [segments, setSegments] = useState<Segment[]>([]);
  const [selected, setSelected] = useState<Segment | null>(null);
  const [members, setMembers] = useState<Account[]>([]);
  const [name, setName] = useState("");
  const [ruleOp, setRuleOp] = useState<"and" | "or">("and");
  const [conditions, setConditions] = useState<Condition[]>([{ field: "score.priority", operator: ">=", value: "70" }]);
  const [fields, setFields] = useState(baseFields);
  const [error, setError] = useState("");
  const load = useCallback(async () => {
    try {
      const [r, defs] = await Promise.all([
        requestApi<{ data: Segment[] }>("/segments"),
        requestApi<{ data: { key: string; label: string; is_active: boolean }[] }>("/field-definitions"),
      ]);
      setSegments(r.data);
      setFields([
        ...baseFields,
        ...defs.data.filter((f) => f.is_active).map((f) => ({ value: `custom_fields.${f.key}`, label: `Campo: ${f.label}` })),
      ]);
    } catch (e) {
      setError(errorMessage(e, "No se pudieron cargar los segmentos o campos."));
    }
  }, []);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);
  const choose = async (s: Segment) => {
    setSelected(s);
    try {
      const r = await requestApi<{ data: Account[] }>(`/segments/${s.id}/members`);
      setMembers(r.data);
    } catch (e) {
      setError(errorMessage(e, "No se pudieron cargar las cuentas."));
    }
  };
  const save = async () => {
    setError("");
    try {
      const key = name
        .toLocaleLowerCase()
        .normalize("NFD")
        .replace(/[\u0300-\u036f]/g, "")
        .replace(/[^a-z0-9]+/g, "-")
        .replace(/^-|-$/g, "");
      await requestApi("/segments", {
        method: "POST",
        body: JSON.stringify({
          name,
          key,
          rules: {
            operator: ruleOp,
            conditions: conditions.map((c) => ({
              ...c,
              value: ["is_set", "is_not_set"].includes(c.operator) ? null : c.value,
            })),
          },
        }),
      });
      setName("");
      await load();
    } catch (e) {
      setError(errorMessage(e, "No se pudo guardar el segmento."));
    }
  };
  const evaluate = async (s: Segment) => {
    try {
      await requestApi(`/segments/${s.id}/evaluate`, { method: "POST" });
      await load();
      const updated = (await requestApi<{ data: Segment[] }>("/segments")).data.find((x) => x.id === s.id);
      if (updated) await choose(updated);
    } catch (e) {
      setError(errorMessage(e, "No se pudo evaluar el segmento."));
    }
  };
  return (
    <div className="space-y-6">
      <PageHeader title="Segmentos" description="Define audiencias con datos de cuenta y puntajes de recompra." />
      {error && (
        <p className="error-text" role="alert">
          {error}
        </p>
      )}
      <Panel
        title="Constructor de reglas"
        description="Todas las condiciones aplican con AND; cambia a OR para aceptar cualquiera."
      >
        <div className="space-y-4">
          <div className="flex flex-wrap gap-3">
            <input
              className="input max-w-sm"
              placeholder="Nombre del segmento"
              value={name}
              onChange={(e) => setName(e.target.value)}
            />
            <Select
              aria-label="Lógica de condiciones"
              options={[
                { value: "and", label: "Todas (AND)" },
                { value: "or", label: "Cualquiera (OR)" },
              ]}
              value={ruleOp}
              onChange={(v) => setRuleOp(v as "and" | "or")}
            />
          </div>
          {conditions.map((c, i) => (
            <div key={i} className="grid gap-2 md:grid-cols-[1fr_1fr_1fr_auto]">
              <Select
                aria-label="Campo"
                options={fields}
                value={c.field}
                onChange={(v) => setConditions((prev) => prev.map((x, j) => (j === i ? { ...x, field: v } : x)))}
              />
              <Select
                aria-label="Operador"
                options={operators}
                value={c.operator}
                onChange={(v) => setConditions((prev) => prev.map((x, j) => (j === i ? { ...x, operator: v } : x)))}
              />
              <input
                className="input"
                aria-label="Valor"
                value={c.value}
                disabled={["is_set", "is_not_set"].includes(c.operator)}
                onChange={(e) => setConditions((prev) => prev.map((x, j) => (j === i ? { ...x, value: e.target.value } : x)))}
              />
              <button
                className="btn-secondary"
                aria-label="Quitar condición"
                onClick={() => setConditions((prev) => prev.filter((_, j) => j !== i))}
              >
                <Trash2 className="size-4" />
              </button>
            </div>
          ))}
          <div className="flex gap-2">
            <button
              className="btn-secondary"
              onClick={() =>
                setConditions((prev) =>
                  prev.length < 30 ? [...prev, { field: "score.priority", operator: ">=", value: "70" }] : prev,
                )
              }
            >
              <Plus className="mr-1 inline size-4" />
              Condición
            </button>
            <button className="btn-primary" disabled={!name.trim() || conditions.length === 0} onClick={() => void save()}>
              Crear segmento
            </button>
          </div>
        </div>
      </Panel>
      <Panel title="Segmentos guardados">
        <div className="grid gap-6 lg:grid-cols-2">
          <div className="divide-y divide-line">
            {segments.map((s) => (
              <div key={s.id} className="flex items-center justify-between gap-3 py-3">
                <button className="text-left" onClick={() => void choose(s)}>
                  <span className="block font-medium">{s.name}</span>
                  <span className="text-sm text-muted">
                    {s.members_count} cuentas ·{" "}
                    {s.evaluated_at ? `evaluado ${new Date(s.evaluated_at).toLocaleDateString("es-CO")}` : "sin evaluar"}
                  </span>
                </button>
                <button className="btn-secondary" onClick={() => void evaluate(s)}>
                  Evaluar
                </button>
              </div>
            ))}
            {segments.length === 0 && <p className="py-6 text-sm text-muted">Aún no hay segmentos guardados.</p>}
          </div>
          <div>
            {selected ? (
              <>
                <h3 className="mb-3 font-semibold">{selected.name} · miembros actuales</h3>
                {members.map((a) => (
                  <div key={a.id} className="flex items-center gap-3 border-b border-line py-2">
                    <Users className="size-4 text-muted" />
                    <span>{a.name}</span>
                    <span className="ml-auto text-xs text-muted">{a.email || a.phone || a.type}</span>
                  </div>
                ))}
                {members.length === 0 && <p className="text-sm text-muted">El segmento no tiene miembros actuales.</p>}
              </>
            ) : (
              <p className="py-6 text-sm text-muted">Selecciona un segmento para ver sus miembros.</p>
            )}
          </div>
        </div>
      </Panel>
    </div>
  );
}
export default function Page() {
  return (
    <RequirePermission permission="accounts.view">
      <SegmentsScreen />
    </RequirePermission>
  );
}
