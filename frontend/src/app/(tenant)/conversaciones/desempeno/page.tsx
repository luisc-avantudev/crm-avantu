"use client";

import { ArrowLeft, ChartColumn, MessageCircle, RefreshCw } from "lucide-react";
import Link from "next/link";
import { type ReactNode, useCallback, useEffect, useRef, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { LoadingOverlay } from "@/components/ui/feedback";
import { EmptyState, Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { type AgentRow, durationLabel, PERFORMANCE_PERIODS, type PerformancePeriod, type PerformanceValues, periodDays, waitingLabel } from "@/lib/agentPerformance";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate, formatNumber } from "@/lib/format";

type Report = { agents: AgentRow[]; totals: PerformanceValues; from: string; to: string; loadedAt: Date };

function AgentPerformance() {
  const { tenant } = useTenantSession();
  const [period, setPeriod] = useState<PerformancePeriod>("7");
  const [report, setReport] = useState<Report | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const request = useRef(0);

  const load = useCallback(async () => {
    const current = ++request.current;
    setLoading(true);
    const { from, to } = periodDays(period, new Date(), tenant.timezone);
    try {
      const result = await requestApi<{ data: AgentRow[]; meta: { totals: PerformanceValues } }>(`/conversations/performance?from=${from}&to=${to}`);
      if (current !== request.current) return;
      setReport({ agents: result.data, totals: result.meta.totals, from, to, loadedAt: new Date() });
      setError(null);
    } catch (caught) {
      if (current !== request.current) return;
      setReport(null);
      setError(errorMessage(caught, "No se pudo cargar el desempeño."));
    } finally {
      if (current === request.current) setLoading(false);
    }
  }, [period, tenant.timezone]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const count = (value: number) => formatNumber(value, tenant);
  const day = (value: string) => formatDate(`${value}T12:00:00Z`, { ...tenant, timezone: "UTC" });
  const totals = report?.totals;
  const unassigned = report?.agents.find((agent) => agent.id === null);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Desempeño del equipo"
        description={report ? `Conversaciones de WhatsApp por agente · ${report.from === report.to ? day(report.from) : `${day(report.from)} a ${day(report.to)}`}` : "Conversaciones de WhatsApp por agente."}
        actions={
          <>
            <Link className="btn-secondary" href="/conversaciones">
              <ArrowLeft className="size-4" aria-hidden="true" />
              Conversaciones
            </Link>
            <button type="button" className="btn-secondary" onClick={() => void load()} disabled={loading}>
              <RefreshCw className="size-4" aria-hidden="true" />
              Actualizar
            </button>
            <div className="w-48">
              <Select aria-label="Periodo" options={[...PERFORMANCE_PERIODS]} value={period} onChange={(value) => setPeriod(value as PerformancePeriod)} />
            </div>
          </>
        }
      />

      {error && <Notice tone="error">{error}</Notice>}

      <div className="relative space-y-6">
        <LoadingOverlay show={loading} />
        {!report && loading && <div className="min-h-60" />}
        {report && totals && (
          <>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <Stat label="Conversaciones atendidas" value={count(totals.conversations)} hint={`${count(totals.messages)} mensajes enviados en el periodo`} />
              <Stat
                label="Tiempo de respuesta"
                value={durationLabel(totals.median_reply_seconds)}
                hint={totals.replies === 0 ? "Sin respuestas en el periodo" : `La mitad de ${count(totals.replies)} respuestas tardó esto o menos`}
              />
              <Stat label="Resueltas" value={count(totals.resolved)} hint="En el periodo" />
              <Stat
                label="Esperan respuesta ahora"
                value={count(totals.waiting)}
                hint={
                  totals.waiting === 0
                    ? `De ${count(totals.open)} abiertas`
                    : `${count(unassigned?.waiting ?? 0)} sin asignar · la más antigua, hace ${waitingLabel(totals.oldest_waiting_at, report.loadedAt)}`
                }
                alert={totals.waiting > 0}
              />
            </div>

            <Panel title="Por agente" description="Abiertas y esperan respuesta muestran la situación de ahora. Lo demás es del periodo elegido.">
              {report.agents.length === 0 ? (
                <EmptyState icon={<ChartColumn className="size-5" aria-hidden="true" />} title="Sin actividad en este periodo">
                  Elige otro periodo o asigna conversaciones a tu equipo.
                </EmptyState>
              ) : (
                <div className="-mx-6 -my-6 overflow-x-auto">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Agente</th>
                        <th>Atendidas</th>
                        <th>Mensajes</th>
                        <th>Tiempo de respuesta</th>
                        <th className="whitespace-nowrap">Más de 24 h</th>
                        <th>Resueltas</th>
                        <th>Abiertas ahora</th>
                        <th>Esperan respuesta</th>
                      </tr>
                    </thead>
                    <tbody>
                      {report.agents.map((agent) => (
                        <tr key={agent.id ?? "none"}>
                          <td>
                            <span className="font-medium text-ink">{agent.id === null ? "Sin agente" : (agent.name ?? "Usuario eliminado")}</span>
                            {agent.id === null && <span className="block text-xs text-muted">Sin asignar, o respondidas desde el celular</span>}
                          </td>
                          <td>{count(agent.conversations)}</td>
                          <td>{count(agent.messages)}</td>
                          <td className="whitespace-nowrap">{durationLabel(agent.median_reply_seconds)}</td>
                          <td>{count(agent.late_replies)}</td>
                          <td>{count(agent.resolved)}</td>
                          <td>{count(agent.open)}</td>
                          <td className="whitespace-nowrap">
                            {agent.waiting === 0 ? (
                              "0"
                            ) : (
                              <span className="font-medium text-amber-700">
                                {count(agent.waiting)} · hace {waitingLabel(agent.oldest_waiting_at, report.loadedAt)}
                              </span>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </Panel>

            <p className="text-sm text-muted">
              El tiempo de respuesta va desde el primer mensaje sin contestar del cliente hasta la primera respuesta, e incluye noches y días de descanso. Cada
              respuesta cuenta para quien la escribió, aunque la conversación esté asignada a otra persona. Las campañas y los recordatorios no cuentan.
            </p>
          </>
        )}
      </div>
    </div>
  );
}

function Stat({ label, value, hint, alert = false }: { label: string; value: ReactNode; hint: string; alert?: boolean }) {
  return (
    <div className="rounded-xl border border-line bg-white px-4 py-3">
      <p className="text-xs font-medium text-muted">{label}</p>
      <p className={`mt-1 font-display text-2xl font-semibold ${alert ? "text-amber-700" : "text-ink"}`}>{value}</p>
      <p className="mt-0.5 text-xs text-muted">{hint}</p>
    </div>
  );
}

export default function AgentPerformancePage() {
  const { tenant } = useTenantSession();

  return (
    <RequirePermission permission="audit.view">
      {tenant.features.conversations ? (
        <AgentPerformance />
      ) : (
        <EmptyState icon={<MessageCircle className="size-6" aria-hidden="true" />} title="WhatsApp sin conectar">
          El administrador de la plataforma elige el servicio de WhatsApp de cada empresa.
        </EmptyState>
      )}
    </RequirePermission>
  );
}
