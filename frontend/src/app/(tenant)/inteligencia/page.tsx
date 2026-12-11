"use client";

import { RefreshCw } from "lucide-react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { Suspense, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { type Cycle, CycleTable } from "@/components/insights/CycleTable";
import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, SkeletonRows } from "@/components/ui/feedback";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { Tabs } from "@/components/ui/Tabs";
import { errorMessage, requestApi } from "@/lib/api/client";
import { CYCLE_PATTERNS, CYCLE_SOURCES } from "@/lib/cycles";
import { formatMoney } from "@/lib/format";

type Score = {
  id: number;
  priority: string;
  churn_risk: string;
  second_purchase_probability: string;
  promo_sensitivity: string;
  total_orders: number;
  average_order_value: string;
  account: { id: number; name: string; type: string };
};
type Page<T> = { data: T[] };
/** The cycles endpoint returns a plain Laravel paginator: the counters are at the top level. */
type CyclePage = { data: Cycle[]; total: number; current_page: number; last_page: number };
type Rules = {
  priority_weights: { churn_risk: number; second_purchase_probability: number; promo_sensitivity: number };
  churn_risk_cycles: number;
  second_purchase_prior: number;
};
const TABS = ["ciclos", "prioridad", "reglas"] as const;
type TabKey = (typeof TABS)[number];

function InsightsScreen() {
  const params = useSearchParams();
  const pathname = usePathname();
  const router = useRouter();
  const requestedTab = params.get("tab");
  const tab: TabKey = TABS.includes(requestedTab as TabKey) ? (requestedTab as TabKey) : "ciclos";
  const showTab = (next: string) => router.replace(next === "ciclos" ? pathname : `${pathname}?tab=${next}`, { scroll: false });
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const [scores, setScores] = useState<Score[] | null>(null);
  const [cycles, setCycles] = useState<Cycle[] | null>(null);
  const [cycleMeta, setCycleMeta] = useState<Omit<CyclePage, "data">>();
  const [cyclePage, setCyclePage] = useState(1);
  const [cycleSearch, setCycleSearch] = useState("");
  const [pattern, setPattern] = useState("");
  const [source, setSource] = useState("");
  const [due, setDue] = useState("");
  const [changed, setChanged] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState<"recalculate" | "rules" | null>(null);
  const [rules, setRules] = useState<Rules>({
    priority_weights: { churn_risk: 0.5, second_purchase_probability: 0.3, promo_sensitivity: 0.2 },
    churn_risk_cycles: 1,
    second_purchase_prior: 0,
  });
  const [backtest, setBacktest] = useState<{
    evaluated_purchases: number;
    average_error_days: number | null;
    median_error_days: number | null;
  } | null>(null);
  const load = useCallback(async () => {
    try {
      const [s, r, b] = await Promise.all([
        requestApi<Page<Score>>("/insights/scores?per_page=50"),
        requestApi<{ data: Rules }>("/insights/scoring-rules"),
        requestApi<{
          data: { evaluated_purchases: number; average_error_days: number | null; median_error_days: number | null };
        }>("/insights/backtest"),
      ]);
      setScores(s.data);
      setRules(r.data);
      setBacktest(b.data);
      setError("");
    } catch (e) {
      setError(errorMessage(e, "No se pudieron cargar los indicadores."));
    }
  }, []);
  const cycleFilters = Boolean(cycleSearch.trim() || pattern || source || due || changed);
  const loadCycles = useCallback(async () => {
    const params = new URLSearchParams({ page: String(cyclePage), per_page: "50" });
    if (cycleSearch.trim()) params.set("search", cycleSearch.trim());
    if (pattern) params.set("pattern", pattern);
    if (source) params.set("source", source);
    if (due) params.set("due", due);
    if (changed) params.set("changed", "1");
    try {
      const { data, ...meta } = await requestApi<CyclePage>(`/insights/cycles?${params}`);
      setCycles(data);
      setCycleMeta(meta);
    } catch (e) {
      setCycles([]);
      toast.error(errorMessage(e, "No se pudieron cargar los ciclos."));
    }
  }, [cyclePage, cycleSearch, pattern, source, due, changed]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);
  useEffect(() => {
    const timer = window.setTimeout(() => void loadCycles(), cycleSearch ? 300 : 0);
    return () => window.clearTimeout(timer);
  }, [loadCycles, cycleSearch]);
  const filterCycles = (setter: (value: string) => void) => (value: string) => {
    setter(value);
    setCyclePage(1);
  };
  const clearCycleFilters = () => {
    setCycleSearch("");
    setPattern("");
    setSource("");
    setDue("");
    setChanged("");
    setCyclePage(1);
  };
  const recalculate = async () => {
    setBusy("recalculate");
    try {
      await requestApi("/insights/recalculate", { method: "POST" });
      await Promise.all([load(), loadCycles()]);
      toast.success("Puntajes y ciclos recalculados.");
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo recalcular."));
    } finally {
      setBusy(null);
    }
  };
  const saveRules = async () => {
    if (Math.abs(Object.values(rules.priority_weights).reduce((a, b) => a + Number(b), 0) - 1) > 0.001) {
      toast.error("Los pesos de prioridad deben sumar 1.");
      return;
    }
    setBusy("rules");
    try {
      await requestApi("/insights/scoring-rules", { method: "PUT", body: JSON.stringify(rules) });
      await requestApi("/insights/recalculate", { method: "POST" });
      await Promise.all([load(), loadCycles()]);
      toast.success("Reglas guardadas y puntajes recalculados.");
    } catch (caught) {
      toast.error(errorMessage(caught, "No se guardaron las reglas."));
    } finally {
      setBusy(null);
    }
  };
  return (
    <div className="space-y-6">
      <PageHeader
        title="Inteligencia de compra"
        description="Recurrencia observada, señales de recompra y prioridad comercial."
        actions={
          canManage && (
            <ActionButton
              type="button"
              pending={busy === "recalculate"}
              pendingLabel="Recalculando…"
              disabled={busy !== null}
              icon={<RefreshCw className="size-4" aria-hidden="true" />}
              onClick={() => void recalculate()}
            >
              Recalcular
            </ActionButton>
          )
        }
      />
      {error && (
        <Notice tone="error">
          {error}{" "}
          <button type="button" className="underline" onClick={() => void load()}>
            Reintentar
          </button>
        </Notice>
      )}
      <Tabs
        label="Secciones de inteligencia de compra"
        value={tab}
        onChange={showTab}
        tabs={[
          { value: "ciclos", label: "Ciclos por cliente", count: cycleMeta?.total ?? null },
          { value: "prioridad", label: "Prioridad de cuentas" },
          { value: "reglas", label: "Reglas de puntaje" },
        ]}
      />
      {tab === "ciclos" && (
        <>
          <Panel
            title="Ciclos por cliente y producto"
            description={
              cycleMeta === undefined
                ? "Cargando…"
                : `${cycleMeta.total} ciclos${cycleFilters ? " con estos filtros" : ""}. Con tres compras o más se usa el promedio del cliente; antes, el ciclo del producto.`
            }
            bodyClassName="p-0"
          >
            <div className="flex flex-wrap items-center gap-3 border-b border-line px-5 py-4">
              <input
                className="input w-64"
                type="search"
                aria-label="Buscar ciclo"
                placeholder="Buscar cliente, producto o SKU…"
                value={cycleSearch}
                onChange={(event) => filterCycles(setCycleSearch)(event.target.value)}
              />
              <div className="w-44">
                <Select
                  aria-label="Patrón"
                  options={[{ value: "", label: "Todo patrón" }, ...CYCLE_PATTERNS]}
                  value={pattern}
                  onChange={filterCycles(setPattern)}
                />
              </div>
              <div className="w-52">
                <Select
                  aria-label="Origen del ciclo"
                  options={[{ value: "", label: "Todo origen" }, ...CYCLE_SOURCES]}
                  value={source}
                  onChange={filterCycles(setSource)}
                />
              </div>
              <div className="w-52">
                <Select
                  aria-label="Próxima compra"
                  options={[
                    { value: "", label: "Cualquier fecha" },
                    { value: "overdue", label: "Vencidas" },
                    { value: "next_30", label: "Próximos 30 días" },
                  ]}
                  value={due}
                  onChange={filterCycles(setDue)}
                />
              </div>
              <div className="w-52">
                <Select
                  aria-label="Cambios"
                  options={[
                    { value: "", label: "Con y sin cambios" },
                    { value: "1", label: "Cambió marca o producto" },
                  ]}
                  value={changed}
                  onChange={filterCycles(setChanged)}
                />
              </div>
              {cycleFilters && (
                <button type="button" className="text-sm font-medium text-brand-700 underline" onClick={clearCycleFilters}>
                  Limpiar filtros
                </button>
              )}
            </div>
            <CycleTable
              cycles={cycles}
              settings={tenant}
              emptyText={
                cycleFilters ? "Ningún ciclo con estos filtros." : "No hay ciclos disponibles; sincroniza órdenes completadas."
              }
            />
            {cycleMeta && cycleMeta.last_page > 1 && (
              <div className="flex items-center justify-between border-t border-line px-5 py-3 text-sm text-muted">
                <span>
                  Página {cycleMeta.current_page} de {cycleMeta.last_page} · {cycleMeta.total} ciclos
                </span>
                <div className="flex gap-2">
                  <button
                    type="button"
                    className="btn-secondary px-3 py-1.5"
                    disabled={cyclePage <= 1}
                    onClick={() => setCyclePage(cyclePage - 1)}
                  >
                    Anterior
                  </button>
                  <button
                    type="button"
                    className="btn-secondary px-3 py-1.5"
                    disabled={cyclePage >= cycleMeta.last_page}
                    onClick={() => setCyclePage(cyclePage + 1)}
                  >
                    Siguiente
                  </button>
                </div>
              </div>
            )}
          </Panel>
        </>
      )}
      {tab === "prioridad" && (
        <>
          <Panel
            title="Prioridad de cuentas"
            description="Puntajes de 0 a 100; la prioridad combina riesgo, recompra y respuesta a promociones."
          >
            <div className="overflow-x-auto">
              <table className="table">
                <thead>
                  <tr>
                    <th>Cuenta</th>
                    <th>Prioridad</th>
                    <th>Riesgo de abandono</th>
                    <th>Segunda compra</th>
                    <th>Sensibilidad promo</th>
                    <th>Órdenes</th>
                    <th>Compra media</th>
                  </tr>
                </thead>
                <tbody>
                  {scores === null && <SkeletonRows columns={7} />}
                  {scores?.map((s) => (
                    <tr key={s.id}>
                      <td className="font-medium">{s.account?.name}</td>
                      <td>{Number(s.priority).toFixed(1)}</td>
                      <td>{Number(s.churn_risk).toFixed(1)}%</td>
                      <td>{Number(s.second_purchase_probability).toFixed(1)}%</td>
                      <td>{Number(s.promo_sensitivity).toFixed(1)}%</td>
                      <td>{s.total_orders}</td>
                      <td>{formatMoney(Number(s.average_order_value), tenant)}</td>
                    </tr>
                  ))}
                  {scores?.length === 0 && (
                    <tr>
                      <td colSpan={7} className="py-8 text-center text-muted">
                        Aún no hay puntajes calculados.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          </Panel>
        </>
      )}
      {tab === "reglas" && (
        <>
          <Panel
            title="Reglas de puntaje"
            description={`Backtest: ${backtest?.evaluated_purchases ?? 0} compras evaluadas · error absoluto promedio ${backtest?.average_error_days == null ? "—" : `${backtest.average_error_days} días`}${backtest?.median_error_days == null ? "" : ` · mediana ${backtest.median_error_days} días`}`}
          >
            <div className="grid gap-3 md:grid-cols-5">
              <label className="text-sm">
                Peso riesgo
                <input
                  className="input mt-1"
                  disabled={!canManage}
                  type="number"
                  min="0"
                  max="1"
                  step="0.05"
                  value={rules.priority_weights.churn_risk}
                  onChange={(e) =>
                    setRules({
                      ...rules,
                      priority_weights: { ...rules.priority_weights, churn_risk: Number(e.target.value) },
                    })
                  }
                />
              </label>
              <label className="text-sm">
                Peso segunda compra
                <input
                  className="input mt-1"
                  disabled={!canManage}
                  type="number"
                  min="0"
                  max="1"
                  step="0.05"
                  value={rules.priority_weights.second_purchase_probability}
                  onChange={(e) =>
                    setRules({
                      ...rules,
                      priority_weights: {
                        ...rules.priority_weights,
                        second_purchase_probability: Number(e.target.value),
                      },
                    })
                  }
                />
              </label>
              <label className="text-sm">
                Peso promociones
                <input
                  className="input mt-1"
                  disabled={!canManage}
                  type="number"
                  min="0"
                  max="1"
                  step="0.05"
                  value={rules.priority_weights.promo_sensitivity}
                  onChange={(e) =>
                    setRules({
                      ...rules,
                      priority_weights: { ...rules.priority_weights, promo_sensitivity: Number(e.target.value) },
                    })
                  }
                />
              </label>
              <label className="text-sm">
                Ciclos para abandono
                <input
                  className="input mt-1"
                  disabled={!canManage}
                  type="number"
                  min="0.1"
                  max="20"
                  step="0.1"
                  value={rules.churn_risk_cycles}
                  onChange={(e) => setRules({ ...rules, churn_risk_cycles: Number(e.target.value) })}
                />
              </label>
              <label className="text-sm">
                Prior segunda compra
                <input
                  className="input mt-1"
                  disabled={!canManage}
                  type="number"
                  min="0"
                  max="100"
                  value={rules.second_purchase_prior}
                  onChange={(e) => setRules({ ...rules, second_purchase_prior: Number(e.target.value) })}
                />
              </label>
            </div>
            {canManage && (
              <ActionButton
                type="button"
                className="btn-secondary mt-4"
                pending={busy === "rules"}
                pendingLabel="Guardando…"
                disabled={busy !== null}
                onClick={() => void saveRules()}
              >
                Guardar reglas y recalcular
              </ActionButton>
            )}
          </Panel>
        </>
      )}
    </div>
  );
}
export default function Page() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <InsightsScreen />
      </Suspense>
    </RequirePermission>
  );
}
