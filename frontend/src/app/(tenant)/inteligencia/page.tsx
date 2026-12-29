"use client";

import { RefreshCw } from "lucide-react";
import Link from "next/link";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { Suspense, useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";

import { CycleSettingsPanel } from "@/components/insights/CycleSettingsPanel";
import { type Cycle, CycleTable } from "@/components/insights/CycleTable";
import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, LoadingOverlay, SkeletonRows } from "@/components/ui/feedback";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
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
const TABS = ["ciclos", "categorias", "prioridad", "reglas"] as const;

/** What each score in the "Prioridad de cuentas" tab means, shown as a legend and header tooltips. */
const PRIORITY_LEGEND = [
  {
    label: "Prioridad",
    description: "0 a 100; a quién contactar primero. Combina las tres columnas siguientes según sus pesos.",
  },
  {
    label: "Riesgo de abandono",
    description: "Sube cuando la cuenta pasa su ciclo habitual sin comprar; 100 % es atraso máximo.",
  },
  { label: "Segunda compra", description: "Probabilidad de volver a comprar; 100 % si ya compró dos veces o más." },
  { label: "Sensibilidad promo", description: "Qué parte de lo que compra fue con descuento." },
];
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
  const [cyclesLoading, setCyclesLoading] = useState(false);
  const cycleBox = useRef<HTMLDivElement>(null);
  const [cycleSearch, setCycleSearch] = useState("");
  const [pattern, setPattern] = useState("");
  const [source, setSource] = useState("");
  const [due, setDue] = useState("");
  const [changed, setChanged] = useState("");
  const [discarded, setDiscarded] = useState("");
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
  const cycleFilters = Boolean(cycleSearch.trim() || pattern || source || due || changed || discarded);
  const loadCycles = useCallback(async () => {
    setCyclesLoading(true);
    const params = new URLSearchParams({ page: String(cyclePage), per_page: "50" });
    if (cycleSearch.trim()) params.set("search", cycleSearch.trim());
    if (pattern) params.set("pattern", pattern);
    if (source) params.set("source", source);
    if (due) params.set("due", due);
    if (changed) params.set("changed", "1");
    if (discarded) params.set("discarded", "1");
    try {
      const { data, ...meta } = await requestApi<CyclePage>(`/insights/cycles?${params}`);
      setCycles(data);
      setCycleMeta(meta);
      cycleBox.current?.querySelector(".table-scroll")?.scrollTo({ top: 0 });
    } catch (e) {
      setCycles([]);
      toast.error(errorMessage(e, "No se pudieron cargar los ciclos."));
    } finally {
      setCyclesLoading(false);
    }
  }, [cyclePage, cycleSearch, pattern, source, due, changed, discarded]);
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
    setDiscarded("");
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
  const weightSum =
    rules.priority_weights.churn_risk +
    rules.priority_weights.second_purchase_probability +
    rules.priority_weights.promo_sensitivity;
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
    <div className={`space-y-6 ${tab === "reglas" ? "" : "screen-fit"}`}>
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
          { value: "categorias", label: "Ciclos por categoría" },
          { value: "prioridad", label: "Prioridad de cuentas" },
          { value: "reglas", label: "Reglas de puntaje" },
        ]}
      />
      {tab === "ciclos" && (
        <>
          <Panel className="screen-fill" bodyClassName="screen-fill-body">
            <div className="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3">
              <input
                className="input w-52"
                type="search"
                aria-label="Buscar ciclo"
                placeholder="Buscar cliente, producto o SKU…"
                value={cycleSearch}
                onChange={(event) => filterCycles(setCycleSearch)(event.target.value)}
              />
              <div className="w-36">
                <Select
                  aria-label="Patrón"
                  options={[{ value: "", label: "Todo patrón" }, ...CYCLE_PATTERNS]}
                  value={pattern}
                  onChange={filterCycles(setPattern)}
                />
              </div>
              <div className="w-44">
                <Select
                  aria-label="Origen del ciclo"
                  options={[{ value: "", label: "Todo origen" }, ...CYCLE_SOURCES]}
                  value={source}
                  onChange={filterCycles(setSource)}
                />
              </div>
              <div className="w-40">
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
              <div className="w-48">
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
              <div className="w-48">
                <Select
                  aria-label="Promedios descartados"
                  options={[
                    { value: "", label: "Todos los promedios" },
                    { value: "1", label: "Promedio descartado" },
                  ]}
                  value={discarded}
                  onChange={filterCycles(setDiscarded)}
                />
              </div>
              {cycleFilters && (
                <button type="button" className="text-sm font-medium text-brand-700 underline" onClick={clearCycleFilters}>
                  Limpiar filtros
                </button>
              )}
            </div>
            <div ref={cycleBox} className="relative flex min-h-0 flex-1 flex-col">
              <CycleTable
                className="table-scroll"
                cycles={cycles}
                settings={tenant}
                emptyText={
                  cycleFilters ? "Ningún ciclo con estos filtros." : "No hay ciclos disponibles; sincroniza órdenes completadas."
                }
              />
              <LoadingOverlay show={cyclesLoading && cycles !== null} />
            </div>
            {cycleMeta && (
              <Pager
                page={cycleMeta.current_page}
                lastPage={cycleMeta.last_page}
                total={cycleMeta.total}
                noun="ciclos"
                loading={cyclesLoading}
                onPage={setCyclePage}
              />
            )}
          </Panel>
        </>
      )}
      {tab === "categorias" && <CycleSettingsPanel canManage={canManage} onSaved={() => Promise.all([load(), loadCycles()])} />}
      {tab === "prioridad" && (
        <>
          <Panel className="screen-fill" bodyClassName="screen-fill-body">
            <dl className="flex shrink-0 flex-wrap gap-x-5 gap-y-1 border-b border-line bg-canvas/60 px-5 py-2 text-xs text-muted">
              {PRIORITY_LEGEND.map((item) => (
                <div key={item.label} className="flex items-baseline gap-1.5">
                  <dt className="font-semibold text-ink">{item.label}:</dt>
                  <dd>{item.description}</dd>
                </div>
              ))}
              <div className="flex items-baseline gap-1.5">
                <dd>
                  Los pesos se ajustan en{" "}
                  <Link href="/inteligencia?tab=reglas" className="font-medium text-brand-700 underline">
                    Reglas de puntaje
                  </Link>
                  .
                </dd>
              </div>
            </dl>
            <div className="table-scroll">
              <table className="table">
                <thead>
                  <tr>
                    <th>Cuenta</th>
                    <th title={PRIORITY_LEGEND[0].description}>Prioridad</th>
                    <th title={PRIORITY_LEGEND[1].description}>Riesgo de abandono</th>
                    <th title={PRIORITY_LEGEND[2].description}>Segunda compra</th>
                    <th title={PRIORITY_LEGEND[3].description}>Sensibilidad promo</th>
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
            description="Cómo se calcula la prioridad de cada cuenta (0 a 100) en la pestaña Prioridad de cuentas."
          >
            <div className="mb-5 grid gap-3 text-sm md:grid-cols-2">
              <div className="rounded-xl border border-line bg-canvas/60 p-4">
                <p className="font-semibold text-ink">Prioridad = riesgo × peso + segunda compra × peso + promociones × peso</p>
                <p className="mt-1 text-muted">
                  Cada puntaje va de 0 a 100 y los tres pesos deben sumar 1. Un peso más alto hace que esa señal mande más en el
                  orden de la bandeja comercial.{" "}
                  <span className={Math.abs(weightSum - 1) > 0.001 ? "font-semibold text-red-700" : "text-emerald-700"}>
                    Suma actual: {weightSum.toFixed(2)}
                  </span>
                </p>
              </div>
              <div className="rounded-xl border border-line bg-canvas/60 p-4">
                <p className="font-semibold text-ink">Precisión de las fechas estimadas</p>
                <p className="mt-1 text-muted">
                  {backtest?.evaluated_purchases
                    ? `Se compararon ${backtest.evaluated_purchases} compras reales con la fecha que el sistema habría estimado: en promedio se equivoca por ${backtest.average_error_days ?? "—"} días${backtest.median_error_days == null ? "" : ` (la mitad de las veces, por ${backtest.median_error_days} días o menos)`}.`
                    : "Aún no hay compras suficientes para medir cuánto se equivoca la estimación."}
                </p>
              </div>
            </div>
            <div className="grid gap-x-3 gap-y-4 md:grid-cols-5">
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
                <span className="mt-1 block text-xs font-normal text-muted">
                  Cuánto pesa el riesgo de abandono: qué tan atrasada va la cuenta frente a su ciclo de compra.
                </span>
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
                <span className="mt-1 block text-xs font-normal text-muted">
                  Cuánto pesa la probabilidad de que una cuenta con una sola compra vuelva a comprar.
                </span>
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
                <span className="mt-1 block text-xs font-normal text-muted">
                  Cuánto pesa la sensibilidad a promociones: qué parte de lo que compra fue con descuento.
                </span>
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
                <span className="mt-1 block text-xs font-normal text-muted">
                  Ciclos de atraso para llegar a 100 % de riesgo. Con 1, una cuenta que lleva el doble de su ciclo sin comprar
                  queda en 100 %.
                </span>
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
                <span className="mt-1 block text-xs font-normal text-muted">
                  Probabilidad de segunda compra (0 a 100) que se usa mientras la tienda no tiene historial para calcular su tasa
                  de recompra.
                </span>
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
