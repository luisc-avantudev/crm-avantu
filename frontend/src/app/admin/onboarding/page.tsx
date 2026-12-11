"use client";

import { useMemo } from "react";

import { platformSummary, REGIONAL, useAdminData } from "@/components/admin/data";
import { StatCard } from "@/components/admin/StatCard";
import { SkeletonRows } from "@/components/ui/feedback";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { formatDate } from "@/lib/format";

const day = (value: string | null) => (value ? formatDate(value, { ...REGIONAL, currency: "COP" }) : "—");

/** How fast each tenant got operational (phase 9 exit criterion: under 60 minutes). */
export default function AdminOnboardingPage() {
  const { tenants, packs, loadFailed, load } = useAdminData();
  const summary = useMemo(() => platformSummary(tenants ?? []), [tenants]);
  const loading = tenants === null;
  const packName = (key: string | null) => (key ? (packs.find((pack) => pack.key === key)?.name ?? key) : "Sin paquete");
  const rows = [...(tenants ?? [])].sort((a, b) => b.created_at.localeCompare(a.created_at));

  return (
    <div className="screen-fit space-y-6">
      <PageHeader title="Onboarding" description="Cuánto tarda cada empresa en quedar operativa desde que se crea. Meta: menos de 60 minutos." />

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Completaron" value={summary.onboarded} caption={`de ${summary.tenants} empresas`} loading={loading} />
        <StatCard label="En curso" value={summary.onboardingPending} caption="aún con pasos pendientes" loading={loading} />
        <StatCard label="Tiempo mediano" value={summary.medianMinutes === null ? "—" : `${summary.medianMinutes} min`} caption="de creación a operativa" loading={loading} />
        <StatCard
          label="En menos de 60 min"
          value={summary.onboarded === 0 ? "—" : `${Math.round((summary.underAnHour / summary.onboarded) * 100)} %`}
          caption={`${summary.underAnHour} de ${summary.onboarded} que completaron`}
          loading={loading}
        />
      </div>

      <Panel className="screen-fill"
        title="Por empresa"
        bodyClassName="table-scroll"
        actions={
          loadFailed && (
            <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load()}>
              Reintentar
            </button>
          )
        }
      >
        <table className="table">
          <thead>
            <tr>
              <th>Empresa</th>
              <th>Paquete</th>
              <th>Creada</th>
              <th>Operativa desde</th>
              <th>Tiempo</th>
            </tr>
          </thead>
          <tbody>
            {loading && !loadFailed && <SkeletonRows columns={5} />}
            {!loading && rows.length === 0 && (
              <tr>
                <td colSpan={5} className="py-10 text-center text-muted">
                  Aún no hay empresas.
                </td>
              </tr>
            )}
            {rows.map((tenant) => (
              <tr key={tenant.id}>
                <td>
                  <p className="font-medium">{tenant.name}</p>
                  <p className="text-xs text-muted">{tenant.slug}</p>
                </td>
                <td>{packName(tenant.industry_pack)}</td>
                <td className="whitespace-nowrap">{day(tenant.created_at)}</td>
                <td className="whitespace-nowrap">{tenant.onboarding_completed_at ? day(tenant.onboarding_completed_at) : <span className="badge bg-sky-50 text-sky-800">En curso</span>}</td>
                <td>
                  {tenant.onboarding_minutes === null ? (
                    "—"
                  ) : (
                    <span className={`badge ${tenant.onboarding_minutes < 60 ? "bg-emerald-50 text-emerald-700" : "bg-amber-50 text-amber-800"}`}>
                      {tenant.onboarding_minutes} min
                    </span>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </Panel>
    </div>
  );
}
