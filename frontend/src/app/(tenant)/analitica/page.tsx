"use client";

import { ChartColumn, Download, FlaskConical, Grid3x3, Lock, RefreshCw, Settings2, Users } from "lucide-react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { type FormEvent, type ReactNode, Suspense, useCallback, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError, FullScreenLoader } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { Tabs } from "@/components/ui/Tabs";
import { decodePeriod, monthLabel, percentChange, periodOptions, share } from "@/lib/analytics";
import { downloadApi, errorMessage, requestApi } from "@/lib/api/client";
import { formatDateTime, formatMoney, formatNumber, type RegionalSettings } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type Compared = {
  orders: number;
  revenue: number;
  active_customers: number;
  new_customers: number;
  returning_customers: number;
  repurchase_rate: number | null;
  avg_days_between_purchases: number | null;
  recurring_active_customers: number;
  recovered_accounts: number;
  estimate_mae_days: number | null;
  reminders_sent: number;
  reminders_converted: number;
};
type Month = Compared & {
  month: string;
  customers_to_date: number;
  repeat_customers_to_date: number;
  recovered_after_reminder: number;
  estimate_evaluated: number;
  estimate_within_tolerance: number | null;
  reminders_delivered: number;
  reminders_replied: number;
  previous_month: Compared | null;
  previous_year: Compared | null;
};
type Group = { units: number; delivered: number; replied: number; converted: number; conversion_rate: number; revenue: number; revenue_per_unit: number };
type Comparison = {
  treatment: Group;
  control: Group;
  lift_points: number | null;
  relative_lift: number | null;
  incremental_conversions: number | null;
  incremental_revenue: number | null;
  p_value: number | null;
  small_sample: boolean;
};
type JourneyResult = Comparison & { journey: { id: number; name: string; channel: string | null; holdout_percent: number | null; conversion_window_days: number | null } };
type Report = { period: { from: string; to: string }; total: Comparison; journeys: JourneyResult[] };
type Cohort = { cohort: string; size: number; months: { months_since: number; active_customers: number; retention: number; orders: number; revenue: number }[] };
type Matrix = { segments: { id: number | null; name: string }[]; cells: { from: number | null; to: number | null; accounts: number }[] };
type Settings = { inactive_days: number; active_window_days: number; accuracy_tolerance_days: number; attribution_days: number };

export default function AnalyticsPage() {
  const { tenant } = useTenantSession();
  if (!tenant.features.analytics) {
    return (
      <EmptyState icon={<Lock className="size-6" aria-hidden="true" />} title="Módulo no disponible">
        La analítica no está activa en el plan de tu empresa.
      </EmptyState>
    );
  }

  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <Analytics />
      </Suspense>
    </RequirePermission>
  );
}

const TABS = ["incremental", "recompra", "mensual", "cohortes", "segmentos"] as const;
type TabKey = (typeof TABS)[number];

function Analytics() {
  const params = useSearchParams();
  const pathname = usePathname();
  const router = useRouter();
  const requestedTab = params.get("tab");
  const tab: TabKey = TABS.includes(requestedTab as TabKey) ? (requestedTab as TabKey) : "incremental";
  const showTab = (next: string) => router.replace(next === "incremental" ? pathname : `${pathname}?tab=${next}`, { scroll: false });
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const periods = useMemo(() => periodOptions(new Date(), tenant.timezone), [tenant.timezone]);
  const [period, setPeriod] = useState(periods[0].value);
  const [months, setMonths] = useState<Month[] | null>(null);
  const [report, setReport] = useState<Report | null>(null);
  const [cohorts, setCohorts] = useState<Cohort[] | null>(null);
  const [matrix, setMatrix] = useState<Matrix | null>(null);
  const [refreshedAt, setRefreshedAt] = useState<string | null>(null);
  const [settings, setSettings] = useState<Settings | null>(null);
  const [settingsOpen, setSettingsOpen] = useState(false);
  const refreshAction = useAction();
  const settingsAction = useAction();
  const exportAction = useAction();

  const load = useCallback(async (value: string) => {
    const { from, to } = decodePeriod(value);
    const query = `?from=${from}&to=${to}`;
    try {
      const [monthly, incremental, cohortList, transitions] = await Promise.all([
        requestApi<{ data: Month[]; refreshed_at: string | null }>(`/analytics/monthly${query}`),
        requestApi<{ data: Report }>(`/analytics/report${query}`),
        requestApi<{ data: Cohort[] }>(`/analytics/cohorts${query}`),
        requestApi<{ data: Matrix }>(`/analytics/segment-transitions${query}`),
      ]);
      setMonths(monthly.data);
      setRefreshedAt(monthly.refreshed_at);
      setReport(incremental.data);
      setCohorts(cohortList.data);
      setMatrix(transitions.data);
    } catch (caught) {
      setMonths([]);
      setCohorts([]);
      toast.error(errorMessage(caught, "No se pudo cargar la analítica."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load(period);
  }, [load, period]);

  useEffect(() => {
    requestApi<{ data: Settings }>("/analytics/settings")
      .then((result) => setSettings(result.data))
      .catch(() => setSettings(null));
  }, []);

  async function refresh() {
    const ok = await refreshAction.run(() => requestApi("/analytics/refresh", { method: "POST" }), { success: "Analítica actualizada." });
    if (ok) await load(period);
  }

  async function exportDataset(dataset: string) {
    const { from, to } = decodePeriod(period);
    await exportAction.run(() => downloadApi(`/analytics/export/${dataset}?from=${from}&to=${to}`, `analitica-${dataset}-${from}-a-${to}.csv`), {
      fallback: "No se pudo exportar.",
    });
  }

  async function saveSettings(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = Object.fromEntries(["inactive_days", "active_window_days", "accuracy_tolerance_days", "attribution_days"].map((key) => [key, Number(form.get(key))]));
    const ok = await settingsAction.run(
      async () => setSettings((await requestApi<{ data: Settings }>("/analytics/settings", { method: "PUT", body: JSON.stringify(body) })).data),
      { success: "Definiciones guardadas. Actualiza la analítica para recalcular." },
    );
    if (ok) setSettingsOpen(false);
  }

  const exportButton = (dataset: string) => (
    <button type="button" className="btn-secondary" disabled={exportAction.pending} onClick={() => void exportDataset(dataset)}>
      <Download className="size-4" />
      Exportar CSV
    </button>
  );

  return (
    <div className="space-y-6">
      <PageHeader
        title="Analítica"
        description="Recompra, recordatorios frente a su grupo de control, cohortes y migración entre segmentos."
        actions={
          <>
            <div className="w-60">
              <Select aria-label="Periodo" options={periods} value={period} onChange={setPeriod} />
            </div>
            {canManage && (
              <button type="button" className="btn-secondary" disabled={!settings} onClick={() => (settingsAction.clearError(), setSettingsOpen(true))}>
                <Settings2 className="size-4" />
                Definiciones
              </button>
            )}
            {canManage && (
              <ActionButton type="button" pending={refreshAction.pending} pendingLabel="Actualizando…" icon={<RefreshCw className="size-4" />} onClick={() => void refresh()}>
                Actualizar ahora
              </ActionButton>
            )}
          </>
        }
      />

      <Notice>
        {refreshedAt
          ? `Datos calculados: ${formatDateTime(refreshedAt, tenant)} · Se recalculan cada noche; las conversiones de los últimos días pueden subir mientras su ventana sigue abierta.`
          : "La analítica aún no se ha calculado. Se calcula cada noche, o usa «Actualizar ahora»."}
      </Notice>

      <Tabs
        label="Secciones de analítica"
        value={tab}
        onChange={showTab}
        tabs={[
          { value: "incremental", label: "Resultado incremental" },
          { value: "recompra", label: "Recompra y embudo" },
          { value: "mensual", label: "Comparativo mensual" },
          { value: "cohortes", label: "Cohortes" },
          { value: "segmentos", label: "Migración entre segmentos" },
        ]}
      />

      {tab === "incremental" && <IncrementalPanel report={report} tenant={tenant} actions={exportButton("report")} />}
      {tab === "recompra" && <SummaryPanel months={months} settings={settings} tenant={tenant} />}
      {tab === "mensual" && <MonthlyPanel months={months} tenant={tenant} actions={exportButton("monthly")} />}
      {tab === "cohortes" && <CohortPanel cohorts={cohorts} actions={exportButton("cohorts")} />}
      {tab === "segmentos" && <TransitionPanel matrix={matrix} actions={exportButton("transitions")} />}

      <FullScreenLoader show={exportAction.pending} label="Generando el CSV…" />

      <Modal open={settingsOpen} onClose={() => setSettingsOpen(false)} busy={settingsAction.pending} title="Definiciones de las métricas" description="Cambian cómo se cuentan las métricas en el próximo cálculo.">
        {settings && (
          <form className="grid gap-4 sm:grid-cols-2" onSubmit={saveSettings}>
            <NumberField name="inactive_days" label="Días sin comprar para «recuperada»" help="Una compra tras esta pausa cuenta como cuenta recuperada." min={15} max={730} value={settings.inactive_days} error={settingsAction.error?.field("inactive_days")} />
            <NumberField name="active_window_days" label="Ventana de cliente activo (días)" help="Un cliente con 2 o más compras sigue «activo recurrente» mientras su última compra esté en esta ventana." min={15} max={730} value={settings.active_window_days} error={settingsAction.error?.field("active_window_days")} />
            <NumberField name="accuracy_tolerance_days" label="Tolerancia de la fecha estimada (días)" help="Una fecha estimada a esta distancia de la real cuenta como acierto." min={1} max={60} value={settings.accuracy_tolerance_days} error={settingsAction.error?.field("accuracy_tolerance_days")} />
            <NumberField name="attribution_days" label="Atribución a recordatorio (días)" help="Una cuenta recuperada cuenta «tras recordatorio» si recibió uno en estos días previos." min={1} max={90} value={settings.attribution_days} error={settingsAction.error?.field("attribution_days")} />
            <div className="sm:col-span-2">
              <ModalActions error={settingsAction.error && !Object.keys(settingsAction.error.errors).length ? settingsAction.error.message : undefined}>
                <button type="button" className="btn-secondary" onClick={() => setSettingsOpen(false)} disabled={settingsAction.pending}>
                  Cancelar
                </button>
                <ActionButton pending={settingsAction.pending} pendingLabel="Guardando…">
                  Guardar
                </ActionButton>
              </ModalActions>
            </div>
          </form>
        )}
      </Modal>
    </div>
  );
}

function NumberField({ name, label, help, min, max, value, error }: { name: string; label: string; help: string; min: number; max: number; value: number; error?: string }) {
  return (
    <label className="field">
      {label}
      <input className="input" type="number" name={name} min={min} max={max} required defaultValue={value} />
      <span className="text-xs font-normal text-muted">{help}</span>
      <FieldError message={error} />
    </label>
  );
}

const percent = (value: number | null | undefined, digits = 1) => (value === null || value === undefined ? "—" : `${value.toFixed(digits).replace(".", ",")} %`);

function Stat({ label, value, hint, tone = "default" }: { label: string; value: ReactNode; hint?: ReactNode; tone?: "default" | "good" | "bad" }) {
  const tones = { default: "text-ink", good: "text-emerald-700", bad: "text-red-700" };
  return (
    <div className="rounded-xl border border-line bg-white px-4 py-3">
      <p className="text-xs font-medium text-muted">{label}</p>
      <p className={`mt-1 font-display text-2xl font-semibold ${tones[tone]}`}>{value}</p>
      {hint && <p className="mt-0.5 text-xs text-muted">{hint}</p>}
    </div>
  );
}

function IncrementalPanel({ report, tenant, actions }: { report: Report | null; tenant: RegionalSettings; actions: ReactNode }) {
  const total = report?.total;
  const measured = total && total.lift_points !== null;
  const verdict = (row: Comparison) => {
    if (row.lift_points === null) return <span className="text-muted">Sin grupo de control</span>;
    if (row.small_sample) return <span className="text-amber-700">Muestra pequeña</span>;
    if (row.p_value !== null && row.p_value < 0.05) return <span className={row.lift_points > 0 ? "text-emerald-700" : "text-red-700"}>Significativo</span>;
    return <span className="text-muted">No concluyente</span>;
  };

  return (
    <Panel
      title="Resultado incremental de los recordatorios"
      description="Clientes que recibieron el recordatorio frente a su grupo de control, que no lo recibió. La diferencia es lo que suman los recordatorios."
      actions={actions}
    >
      {report === null ? (
        <p className="text-sm text-muted">Cargando…</p>
      ) : report.journeys.length === 0 ? (
        <EmptyState icon={<FlaskConical className="size-5" />} title="Aún no hay recordatorios medidos en este periodo">
          Activa un grupo de control en cada recorrido (Comunicaciones → Editar recorrido) para comparar contra quienes no reciben el mensaje.
        </EmptyState>
      ) : (
        <div className="space-y-5">
          {total && (
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <Stat label="Conversión con recordatorio" value={percent(total.treatment.conversion_rate)} hint={`${formatNumber(total.treatment.converted, tenant)} de ${formatNumber(total.treatment.units, tenant)} recordatorios`} />
              <Stat label="Conversión del grupo de control" value={measured ? percent(total.control.conversion_rate) : "—"} hint={measured ? `${formatNumber(total.control.converted, tenant)} de ${formatNumber(total.control.units, tenant)} cuentas` : "Sin grupo de control"} />
              <Stat
                label="Conversiones incrementales"
                value={total.incremental_conversions === null ? "—" : formatNumber(total.incremental_conversions, tenant)}
                hint={total.lift_points === null ? undefined : `${total.lift_points > 0 ? "+" : ""}${total.lift_points.toFixed(1).replace(".", ",")} puntos frente al control`}
                tone={total.lift_points === null ? "default" : total.lift_points > 0 ? "good" : "bad"}
              />
              <Stat
                label="Ventas incrementales"
                value={total.incremental_revenue === null ? "—" : formatMoney(total.incremental_revenue, tenant)}
                hint="Sobre lo que habrían comprado sin recordatorio"
                tone={total.incremental_revenue === null ? "default" : total.incremental_revenue >= 0 ? "good" : "bad"}
              />
            </div>
          )}
          <div className="-mx-6 overflow-x-auto">
            <table className="table">
              <thead>
                <tr>
                  <th>Recorrido</th>
                  <th>Enviados</th>
                  <th>Conversión</th>
                  <th>Control</th>
                  <th>Conversión control</th>
                  <th>Diferencia</th>
                  <th>Incrementales</th>
                  <th>Ventas incrementales</th>
                  <th>Lectura</th>
                </tr>
              </thead>
              <tbody>
                {report.journeys.map((row) => (
                  <tr key={row.journey.id}>
                    <td>
                      <span className="font-medium text-ink">{row.journey.name}</span>
                      <span className="block text-xs text-muted">
                        {row.journey.holdout_percent !== null ? `Control ${row.journey.holdout_percent} % · ventana ${row.journey.conversion_window_days} días` : ""}
                      </span>
                    </td>
                    <td>{formatNumber(row.treatment.units, tenant)}</td>
                    <td>{percent(row.treatment.conversion_rate)}</td>
                    <td>{formatNumber(row.control.units, tenant)}</td>
                    <td>{row.control.units ? percent(row.control.conversion_rate) : "—"}</td>
                    <td>{row.lift_points === null ? "—" : `${row.lift_points > 0 ? "+" : ""}${row.lift_points.toFixed(1).replace(".", ",")} pts`}</td>
                    <td>{row.incremental_conversions === null ? "—" : formatNumber(row.incremental_conversions, tenant)}</td>
                    <td>{row.incremental_revenue === null ? "—" : formatMoney(row.incremental_revenue, tenant)}</td>
                    <td className="text-sm">{verdict(row)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <p className="text-xs text-muted">
            Una conversión es una compra del producto recordado (o un sustituto) dentro de la ventana del recorrido. «Significativo» usa una prueba de proporciones al 95 %; con menos de 30 cuentas por grupo el resultado es orientativo.
          </p>
        </div>
      )}
    </Panel>
  );
}

function SummaryPanel({ months, settings, tenant }: { months: Month[] | null; settings: Settings | null; tenant: RegionalSettings }) {
  if (months === null || months.length === 0) {
    return (
      <Panel title="Recompra y embudo de recordatorios">
        {months === null ? (
          <p className="text-sm text-muted">Cargando…</p>
        ) : (
          <EmptyState icon={<ChartColumn className="size-5" />} title="Sin datos en este periodo">
            Sincroniza órdenes completadas y actualiza la analítica para ver las métricas.
          </EmptyState>
        )}
      </Panel>
    );
  }

  const last = months[months.length - 1];
  const sum = (key: keyof Month) => months.reduce((total, month) => total + Number(month[key] ?? 0), 0);
  const evaluated = sum("estimate_evaluated");
  const weighted = (key: "estimate_mae_days" | "estimate_within_tolerance") =>
    evaluated > 0 ? months.reduce((total, month) => total + (month[key] ?? 0) * month.estimate_evaluated, 0) / evaluated : null;
  const funnel = [
    { label: "Enviados", value: sum("reminders_sent") },
    { label: "Entregados", value: sum("reminders_delivered") },
    { label: "Respondidos", value: sum("reminders_replied") },
    { label: "Convertidos", value: sum("reminders_converted") },
  ];
  const mae = weighted("estimate_mae_days");

  return (
    <div className="grid gap-6 xl:grid-cols-2">
      <Panel title="Recompra" description={`Al cierre de ${monthLabel(last.month)}, salvo los totales del periodo.`}>
        <div className="grid gap-3 sm:grid-cols-2">
          <Stat label="Tasa de recompra" value={percent(last.repurchase_rate)} hint={`${formatNumber(last.repeat_customers_to_date, tenant)} de ${formatNumber(last.customers_to_date, tenant)} clientes compraron 2 veces o más`} />
          <Stat label="Clientes activos recurrentes" value={formatNumber(last.recurring_active_customers, tenant)} hint={settings ? `Con 2+ compras y la última en ${settings.active_window_days} días` : undefined} />
          <Stat
            label="Tiempo entre compras"
            value={last.avg_days_between_purchases === null ? "—" : `${formatNumber(Math.round(last.avg_days_between_purchases), tenant)} días`}
            hint="Promedio entre compras seguidas del mismo cliente"
          />
          <Stat label="Cuentas recuperadas en el periodo" value={formatNumber(sum("recovered_accounts"), tenant)} hint={`${formatNumber(sum("recovered_after_reminder"), tenant)} tras un recordatorio${settings ? ` · volvieron tras ${settings.inactive_days}+ días` : ""}`} />
          <Stat
            label="Precisión de la fecha estimada"
            value={percent(weighted("estimate_within_tolerance"), 0)}
            hint={evaluated ? `Acertadas a ±${settings?.accuracy_tolerance_days ?? 7} días · error medio ${mae === null ? "—" : `${mae.toFixed(1).replace(".", ",")} días`} · ${formatNumber(evaluated, tenant)} compras` : "Sin compras evaluadas"}
          />
          <Stat label="Ventas del periodo" value={formatMoney(sum("revenue"), tenant)} hint={`${formatNumber(sum("orders"), tenant)} órdenes`} />
        </div>
      </Panel>
      <Panel title="Embudo de recordatorios" description="Recordatorios por cliente en el periodo, del envío a la compra.">
        <div className="space-y-3">
          {funnel.map((step, index) => {
            const width = share(step.value, funnel[0].value);
            return (
              <div key={step.label}>
                <div className="flex items-baseline justify-between text-sm">
                  <span className="font-medium text-ink">{step.label}</span>
                  <span className="text-muted">
                    <span className="font-semibold text-ink">{formatNumber(step.value, tenant)}</span>
                    {index > 0 && funnel[0].value > 0 && ` · ${percent(width)}`}
                  </span>
                </div>
                <div className="mt-1 h-3 rounded-full bg-canvas">
                  <div className="h-3 rounded-full bg-brand-600" style={{ width: `${Math.max(width, step.value > 0 ? 1 : 0)}%` }} />
                </div>
              </div>
            );
          })}
        </div>
      </Panel>
    </div>
  );
}

function Change({ current, previous }: { current: number | null; previous: number | null | undefined }) {
  const change = percentChange(current, previous);
  if (change === null) return <span className="text-xs text-muted">—</span>;
  return (
    <span className={`text-xs font-medium ${change >= 0 ? "text-emerald-700" : "text-red-700"}`}>
      {change >= 0 ? "▲" : "▼"} {Math.abs(change).toFixed(0)} %
    </span>
  );
}

function MonthlyPanel({ months, tenant, actions }: { months: Month[] | null; tenant: RegionalSettings; actions: ReactNode }) {
  if (!months || months.length === 0) return null;

  return (
    <Panel title="Comparativo mensual" description="Cada mes frente al anterior y frente al mismo mes del año pasado." bodyClassName="p-0" actions={actions}>
      <div className="overflow-x-auto">
        <table className="table">
          <thead>
            <tr>
              <th>Mes</th>
              <th>Ventas</th>
              <th>vs. mes anterior</th>
              <th>vs. año anterior</th>
              <th>Clientes activos</th>
              <th>Nuevos</th>
              <th>Volvieron</th>
              <th>Tasa de recompra</th>
              <th>Recuperadas</th>
              <th>Recordatorios</th>
              <th>Convertidos</th>
            </tr>
          </thead>
          <tbody>
            {[...months].reverse().map((month) => (
              <tr key={month.month}>
                <td className="font-medium whitespace-nowrap text-ink capitalize">{monthLabel(month.month)}</td>
                <td>{formatMoney(month.revenue, tenant)}</td>
                <td>
                  <Change current={month.revenue} previous={month.previous_month?.revenue} />
                </td>
                <td>
                  <Change current={month.revenue} previous={month.previous_year?.revenue} />
                </td>
                <td className="whitespace-nowrap">
                  {formatNumber(month.active_customers, tenant)} <Change current={month.active_customers} previous={month.previous_month?.active_customers} />
                </td>
                <td>{formatNumber(month.new_customers, tenant)}</td>
                <td>{formatNumber(month.returning_customers, tenant)}</td>
                <td>{percent(month.repurchase_rate)}</td>
                <td>{formatNumber(month.recovered_accounts, tenant)}</td>
                <td>{formatNumber(month.reminders_sent, tenant)}</td>
                <td>{formatNumber(month.reminders_converted, tenant)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Panel>
  );
}

function CohortPanel({ cohorts, actions }: { cohorts: Cohort[] | null; actions: ReactNode }) {
  if (!cohorts || cohorts.length === 0) return null;
  const span = Math.min(12, Math.max(...cohorts.map((cohort) => cohort.months.at(-1)?.months_since ?? 0)) + 1);

  return (
    <Panel title="Cohortes por mes de primera compra" description="Porcentaje de cada cohorte que volvió a comprar en los meses siguientes." bodyClassName="p-0" actions={actions}>
      <div className="overflow-x-auto">
        <table className="table">
          <thead>
            <tr>
              <th>Cohorte</th>
              <th>Clientes</th>
              {Array.from({ length: span - 1 }, (_, index) => (
                <th key={index} className="text-center">
                  Mes {index + 1}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {[...cohorts].reverse().map((cohort) => (
              <tr key={cohort.cohort}>
                <td className="font-medium text-ink capitalize">{monthLabel(cohort.cohort)}</td>
                <td>{cohort.size}</td>
                {Array.from({ length: span - 1 }, (_, index) => {
                  const cell = cohort.months.find((month) => month.months_since === index + 1);
                  return (
                    <td key={index} className="p-1 text-center">
                      {cell ? (
                        <span
                          className={`block rounded-md px-2 py-1.5 text-xs font-medium ${cell.retention >= 40 ? "text-white" : "text-ink"}`}
                          style={{ backgroundColor: `color-mix(in srgb, var(--color-brand-600) ${Math.round(Math.min(100, cell.retention * 1.5))}%, var(--color-brand-50))` }}
                          title={`${cell.active_customers} clientes · ${cell.orders} órdenes`}
                        >
                          {cell.retention.toFixed(0)} %
                        </span>
                      ) : (
                        <span className="text-xs text-muted">·</span>
                      )}
                    </td>
                  );
                })}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Panel>
  );
}

function TransitionPanel({ matrix, actions }: { matrix: Matrix | null; actions: ReactNode }) {
  if (!matrix) return null;
  const count = (from: number | null, to: number | null) => matrix.cells.filter((cell) => cell.from === from && cell.to === to).reduce((total, cell) => total + cell.accounts, 0);
  const max = Math.max(1, ...matrix.cells.map((cell) => cell.accounts));

  return (
    <Panel
      title="Migración entre segmentos"
      description="Cuentas según su segmento al inicio y al final de cada mes del periodo. Una cuenta en varios segmentos cuenta en cada uno."
      bodyClassName={matrix.cells.length ? "p-0" : "p-6"}
      actions={matrix.cells.length ? actions : undefined}
    >
      {matrix.cells.length === 0 ? (
        <EmptyState icon={<Grid3x3 className="size-5" />} title="Sin movimientos de segmento en el periodo">
          Las transiciones aparecen cuando los segmentos se evalúan (cada noche) y las cuentas entran o salen de ellos.
        </EmptyState>
      ) : (
        <div className="overflow-x-auto">
          <table className="table">
            <thead>
              <tr>
                <th>
                  <span className="inline-flex items-center gap-1">
                    <Users className="size-3.5" aria-hidden="true" />
                    Al inicio ↓ / al final →
                  </span>
                </th>
                {matrix.segments.map((segment) => (
                  <th key={segment.id ?? "none"} className="text-center">
                    {segment.name}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {matrix.segments.map((from) => (
                <tr key={from.id ?? "none"}>
                  <td className="font-medium text-ink">{from.name}</td>
                  {matrix.segments.map((to) => {
                    const value = count(from.id, to.id);
                    const same = from.id === to.id;
                    return (
                      <td key={to.id ?? "none"} className="p-1 text-center">
                        {value > 0 ? (
                          <span
                            className={`block rounded-md px-2 py-1.5 text-xs font-medium ${same ? "text-ink" : value / max > 0.5 ? "text-white" : "text-ink"}`}
                            style={{ backgroundColor: same ? "var(--color-canvas)" : `color-mix(in srgb, var(--color-brand-600) ${Math.round((value / max) * 100)}%, var(--color-brand-50))` }}
                          >
                            {value}
                          </span>
                        ) : (
                          <span className="text-xs text-muted">·</span>
                        )}
                      </td>
                    );
                  })}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Panel>
  );
}
