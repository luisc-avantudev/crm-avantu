"use client";

import { RefreshCw } from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, SkeletonRows } from "@/components/ui/feedback";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate, formatMoney } from "@/lib/format";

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
type Cycle = {
  id: number;
  purchase_count: number;
  average_days: string | null;
  pattern: string;
  cycle_source: string;
  next_estimated_at: string | null;
  habitual_brand: string | null;
  habitual_presentation: string | null;
  brand_changed: boolean;
  presentation_changed: boolean;
  substitute_changed: boolean;
  account: { id: number; name: string };
  product: { id: number; name: string; sku: string | null };
};
type Page<T> = { data: T[] };
type Rules = {
  priority_weights: { churn_risk: number; second_purchase_probability: number; promo_sensitivity: number };
  churn_risk_cycles: number;
  second_purchase_prior: number;
};
function InsightsScreen() {
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const [scores, setScores] = useState<Score[] | null>(null);
  const [cycles, setCycles] = useState<Cycle[] | null>(null);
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
      const [s, c, r, b] = await Promise.all([
        requestApi<Page<Score>>("/insights/scores?per_page=50"),
        requestApi<Page<Cycle>>("/insights/cycles?per_page=50"),
        requestApi<{ data: Rules }>("/insights/scoring-rules"),
        requestApi<{
          data: { evaluated_purchases: number; average_error_days: number | null; median_error_days: number | null };
        }>("/insights/backtest"),
      ]);
      setScores(s.data);
      setCycles(c.data);
      setRules(r.data);
      setBacktest(b.data);
      setError("");
    } catch (e) {
      setError(errorMessage(e, "No se pudieron cargar los indicadores."));
    }
  }, []);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);
  const recalculate = async () => {
    setBusy("recalculate");
    try {
      await requestApi("/insights/recalculate", { method: "POST" });
      await load();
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
      await load();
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
      <Panel
        title="Ciclos por producto"
        description="La estimación usa el ciclo configurado hasta contar con tres compras por cuenta y producto."
      >
        <div className="overflow-x-auto">
          <table className="table">
            <thead>
              <tr>
                <th>Cuenta</th>
                <th>Producto</th>
                <th>Compras</th>
                <th>Intervalo medio</th>
                <th>Patrón</th>
                <th>Próxima fecha estimada</th>
                <th>Marca / presentación</th>
                <th>Cambios</th>
              </tr>
            </thead>
            <tbody>
              {cycles === null && <SkeletonRows columns={8} />}
              {cycles?.map((c) => (
                <tr key={c.id}>
                  <td>{c.account?.name}</td>
                  <td>{c.product?.name}</td>
                  <td>{c.purchase_count}</td>
                  <td>
                    {c.average_days ? `${Number(c.average_days).toFixed(1)} días` : "—"}
                    {c.cycle_source === "product_default" && <small className="block text-muted">respaldo del producto</small>}
                  </td>
                  <td>{c.pattern}</td>
                  <td>{c.next_estimated_at ? formatDate(c.next_estimated_at, tenant) : "—"}</td>
                  <td>{[c.habitual_brand, c.habitual_presentation].filter(Boolean).join(" · ") || "—"}</td>
                  <td>
                    {[c.brand_changed && "marca", c.presentation_changed && "presentación", c.substitute_changed && "sustituto"]
                      .filter(Boolean)
                      .join(", ") || "—"}
                  </td>
                </tr>
              ))}
              {cycles?.length === 0 && (
                <tr>
                  <td colSpan={8} className="py-8 text-center text-muted">
                    No hay ciclos disponibles; sincroniza órdenes completadas.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </Panel>
    </div>
  );
}
export default function Page() {
  return (
    <RequirePermission permission="accounts.view">
      <InsightsScreen />
    </RequirePermission>
  );
}
