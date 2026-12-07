"use client";

import { TrendingUp } from "lucide-react";
import { type ReactNode, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

import { SalesGate } from "@/components/sales/SalesGate";
import type { Named, Pipeline } from "@/components/sales/types";
import { useTenantSession } from "@/components/session";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatMoney, formatNumber } from "@/lib/format";
import { forecastMonths, LEAD_SOURCES, labelOf, salesPeriods } from "@/lib/sales";

type Forecast = { won: number; pipeline: number; weighted: number; expected: number };
type Report = {
  currency: string;
  pipeline: Named;
  funnel: { stage_id: number; name: string; kind: string; probability: number; count: number; amount: number; weighted: number }[];
  summary: {
    open_count: number;
    open_amount: number;
    weighted_amount: number;
    won_count: number;
    won_amount: number;
    lost_count: number;
    lost_amount: number;
    win_rate: number | null;
    average_deal: number | null;
    cycle: { average: number | null; median: number | null };
  };
  forecast: Forecast & { month: string; open_count: number };
  by_owner: {
    owner_id: number | null;
    owner: string;
    open_count: number;
    open_amount: number;
    won_count: number;
    won_amount: number;
    lost_count: number;
    win_rate: number | null;
    cycle_days: number | null;
    forecast: Forecast;
  }[];
  lost_reasons: { reason: string; count: number; amount: number }[];
  leads: { created: number; converted: number; disqualified: number; conversion_rate: number | null; by_source: Record<string, number> };
};

const percent = (value: number | null) => (value === null ? "—" : `${(value * 100).toFixed(1).replace(".", ",")} %`);
const days = (value: number | null) => (value === null ? "—" : `${value.toFixed(0)} días`);

export default function SalesReportsPage() {
  return (
    <SalesGate>
      <Reports />
    </SalesGate>
  );
}

function Reports() {
  const { tenant } = useTenantSession();
  const periods = useMemo(() => salesPeriods(new Date(), tenant.timezone), [tenant.timezone]);
  const months = useMemo(() => forecastMonths(new Date(), tenant.timezone), [tenant.timezone]);
  const [period, setPeriod] = useState(periods[0].value);
  const [month, setMonth] = useState(months[0].value);
  const [pipelines, setPipelines] = useState<Pipeline[]>([]);
  const [pipelineId, setPipelineId] = useState("");
  const [owners, setOwners] = useState<Named[]>([]);
  const [owner, setOwner] = useState("");
  const [report, setReport] = useState<Report | null>(null);

  useEffect(() => {
    requestApi<{ data: Pipeline[] }>("/sales/pipelines")
      .then((result) => setPipelines(result.data))
      .catch(() => setPipelines([]));
    requestApi<{ data: Named[] }>("/users?per_page=100")
      .then((result) => setOwners(result.data))
      .catch(() => setOwners([]));
  }, []);

  useEffect(() => {
    const [from, to] = period.split("|");
    const params = new URLSearchParams({ from, to, month });
    if (pipelineId) params.set("pipeline_id", pipelineId);
    if (owner) params.set("owner_id", owner);
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setReport(null);
    requestApi<{ data: Report }>(`/sales/reports?${params}`)
      .then((result) => setReport(result.data))
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudo cargar el reporte.")));
  }, [period, month, pipelineId, owner]);

  const monthLabel = months.find((item) => item.value === month)?.label ?? month;
  const openStages = report?.funnel.filter((stage) => stage.kind === "open") ?? [];
  const maxAmount = Math.max(1, ...openStages.map((stage) => stage.amount));

  return (
    <div className="space-y-6">
      <PageHeader
        title="Reportes de ventas"
        description="Embudo, tasa de cierre, ciclo de venta y pronóstico del mes por asesor."
        actions={
          <>
            {pipelines.length > 1 && (
              <div className="w-48">
                <Select aria-label="Pipeline" options={[{ value: "", label: "Pipeline predeterminado" }, ...pipelines.map((item) => ({ value: String(item.id), label: item.name }))]} value={pipelineId} onChange={setPipelineId} />
              </div>
            )}
            <div className="w-48">
              <Select aria-label="Asesor" options={[{ value: "", label: "Todos los asesores" }, ...owners.map((item) => ({ value: String(item.id), label: item.name }))]} value={owner} onChange={setOwner} />
            </div>
            <div className="w-44">
              <Select aria-label="Periodo" options={periods} value={period} onChange={setPeriod} />
            </div>
          </>
        }
      />

      {report === null ? (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          {[0, 1, 2, 3].map((index) => (
            <div key={index} className="h-24 animate-pulse rounded-xl bg-brand-100/50" />
          ))}
        </div>
      ) : (
        <>
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Stat label="Pipeline abierto" value={formatMoney(report.summary.open_amount, tenant)} hint={`${formatNumber(report.summary.open_count, tenant)} oportunidades · ponderado ${formatMoney(report.summary.weighted_amount, tenant)}`} />
            <Stat label="Ganado en el periodo" value={formatMoney(report.summary.won_amount, tenant)} hint={`${report.summary.won_count} ganadas · ticket ${report.summary.average_deal === null ? "—" : formatMoney(report.summary.average_deal, tenant)}`} tone="good" />
            <Stat label="Tasa de cierre" value={percent(report.summary.win_rate)} hint={`${report.summary.won_count} ganadas de ${report.summary.won_count + report.summary.lost_count} cerradas`} />
            <Stat label="Ciclo de venta" value={days(report.summary.cycle.average)} hint={`Mediana ${days(report.summary.cycle.median)} · de creada a ganada`} />
          </div>

          <Panel
            title={`Pronóstico de ${monthLabel}`}
            description="Lo ganado en el mes más las oportunidades abiertas que esperan cerrar en él, ponderadas por la probabilidad de su etapa."
            actions={
              <div className="w-44">
                <Select aria-label="Mes del pronóstico" options={months} value={month} onChange={setMonth} />
              </div>
            }
            bodyClassName="p-0"
          >
            <div className="grid gap-3 border-b border-line p-6 sm:grid-cols-3">
              <Stat label="Pronóstico" value={formatMoney(report.forecast.expected, tenant)} tone="good" />
              <Stat label="Ganado en el mes" value={formatMoney(report.forecast.won, tenant)} />
              <Stat label="Ponderado por cerrar" value={formatMoney(report.forecast.weighted, tenant)} hint={`${report.forecast.open_count} oportunidades por ${formatMoney(report.forecast.pipeline, tenant)}`} />
            </div>
            {report.by_owner.length === 0 ? (
              <div className="p-6">
                <EmptyState icon={<TrendingUp className="size-5" />} title="Sin oportunidades en este periodo" />
              </div>
            ) : (
              <div className="overflow-x-auto">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Asesor</th>
                      <th className="text-right">Pronóstico</th>
                      <th className="text-right">Ganado (mes)</th>
                      <th className="text-right">Ponderado</th>
                      <th className="text-right">Abiertas</th>
                      <th className="text-right">Ganadas (periodo)</th>
                      <th className="text-right">Cierre</th>
                      <th className="text-right">Ciclo</th>
                    </tr>
                  </thead>
                  <tbody>
                    {report.by_owner.map((row) => (
                      <tr key={row.owner_id ?? "none"}>
                        <td className="font-medium text-ink">{row.owner}</td>
                        <td className="text-right font-semibold">{formatMoney(row.forecast.expected, tenant)}</td>
                        <td className="text-right">{formatMoney(row.forecast.won, tenant)}</td>
                        <td className="text-right">{formatMoney(row.forecast.weighted, tenant)}</td>
                        <td className="text-right">
                          {row.open_count}
                          <span className="block text-xs text-muted">{formatMoney(row.open_amount, tenant)}</span>
                        </td>
                        <td className="text-right">
                          {row.won_count}
                          <span className="block text-xs text-muted">{formatMoney(row.won_amount, tenant)}</span>
                        </td>
                        <td className="text-right">{percent(row.win_rate)}</td>
                        <td className="text-right">{days(row.cycle_days)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Panel>

          <div className="grid gap-6 xl:grid-cols-2">
            <Panel title="Embudo" description={`Oportunidades abiertas hoy en ${report.pipeline.name}, y cerradas en el periodo.`}>
              <div className="space-y-3">
                {openStages.map((stage) => (
                  <div key={stage.stage_id}>
                    <div className="flex items-baseline justify-between text-sm">
                      <span className="font-medium text-ink">
                        {stage.name} <span className="text-xs text-muted">· {stage.probability} %</span>
                      </span>
                      <span className="text-muted">
                        <span className="font-semibold text-ink">{stage.count}</span> · {formatMoney(stage.amount, tenant)}
                      </span>
                    </div>
                    <div className="mt-1 h-2.5 overflow-hidden rounded-full bg-brand-50">
                      <div className="h-full rounded-full bg-brand-600" style={{ width: `${(stage.amount / maxAmount) * 100}%` }} />
                    </div>
                  </div>
                ))}
                <div className="flex gap-6 border-t border-line pt-3 text-sm">
                  <span className="text-emerald-800">
                    Ganadas: <strong>{report.summary.won_count}</strong> · {formatMoney(report.summary.won_amount, tenant)}
                  </span>
                  <span className="text-red-800">
                    Perdidas: <strong>{report.summary.lost_count}</strong> · {formatMoney(report.summary.lost_amount, tenant)}
                  </span>
                </div>
              </div>
            </Panel>
            <div className="space-y-6">
              <Panel title="Motivos de pérdida" bodyClassName="p-0">
                {report.lost_reasons.length === 0 ? (
                  <p className="p-6 text-sm text-muted">Ninguna oportunidad perdida en el periodo.</p>
                ) : (
                  <table className="table">
                    <tbody>
                      {report.lost_reasons.map((row) => (
                        <tr key={row.reason}>
                          <td>{row.reason}</td>
                          <td className="text-right">{row.count}</td>
                          <td className="text-right">{formatMoney(row.amount, tenant)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                )}
              </Panel>
              <Panel title="Leads del periodo">
                <div className="grid gap-3 sm:grid-cols-3">
                  <Stat label="Recibidos" value={formatNumber(report.leads.created, tenant)} hint={Object.entries(report.leads.by_source).map(([source, count]) => `${labelOf(LEAD_SOURCES, source)}: ${count}`).join(" · ") || undefined} />
                  <Stat label="Convertidos" value={formatNumber(report.leads.converted, tenant)} hint={`${report.leads.disqualified} descartados`} />
                  <Stat label="Conversión" value={percent(report.leads.conversion_rate)} />
                </div>
              </Panel>
            </div>
          </div>
        </>
      )}
    </div>
  );
}

function Stat({ label, value, hint, tone = "default" }: { label: string; value: ReactNode; hint?: ReactNode; tone?: "default" | "good" }) {
  return (
    <div className="rounded-xl border border-line bg-white px-4 py-3">
      <p className="text-xs font-medium text-muted">{label}</p>
      <p className={`mt-1 font-display text-2xl font-semibold ${tone === "good" ? "text-emerald-700" : "text-ink"}`}>{value}</p>
      {hint && <p className="mt-0.5 text-xs text-muted">{hint}</p>}
    </div>
  );
}
