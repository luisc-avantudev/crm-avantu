"use client";

import { AlertTriangle, ArrowRight, Building2, CheckCircle2 } from "lucide-react";
import Link from "next/link";
import { useMemo } from "react";

import { platformSummary, REGIONAL, useAdminData } from "@/components/admin/data";
import { StatCard } from "@/components/admin/StatCard";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { formatMoney } from "@/lib/format";

/** Superadmin home: platform figures and the tenants that need a follow-up. */
export default function AdminHomePage() {
  const { tenants, plans } = useAdminData();
  const summary = useMemo(() => platformSummary(tenants ?? []), [tenants]);
  const loading = tenants === null;
  const currency = plans?.currency ?? "COP";

  return (
    <div className="space-y-6">
      <PageHeader title="Resumen" description="Cómo va la plataforma: empresas, ingresos y lo que requiere seguimiento." />

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Empresas" value={summary.tenants} caption={`${summary.trials} en prueba`} loading={loading} href="/admin/empresas" />
        <StatCard label="Al día" value={summary.upToDate} caption="suscripciones activas" loading={loading} href="/admin/facturacion" />
        <StatCard
          label="En mora o suspendidas"
          value={summary.inArrears}
          caption={summary.inArrears === 1 ? "requiere seguimiento" : "requieren seguimiento"}
          loading={loading}
          href="/admin/facturacion"
        />
        <StatCard
          label="Ingreso mensual"
          value={formatMoney(summary.mrr, { ...REGIONAL, currency })}
          caption="recurrente, de suscripciones activas"
          loading={loading}
          href="/admin/facturacion"
        />
      </div>

      <div className="grid gap-6 xl:grid-cols-[2fr_1fr]">
        <Panel title="Requieren seguimiento" description="Empresas en mora, suspendidas o con la prueba por terminar." bodyClassName="p-0">
          {loading ? (
            <div className="space-y-2 p-6">
              {[0, 1, 2].map((row) => (
                <div key={row} className="h-10 animate-pulse rounded-lg bg-brand-100/50" />
              ))}
            </div>
          ) : summary.attention.length === 0 ? (
            <p className="flex items-center gap-2 px-6 py-8 text-sm text-muted">
              <CheckCircle2 className="size-4 text-emerald-600" aria-hidden="true" />
              Todo al día. Ninguna empresa requiere seguimiento.
            </p>
          ) : (
            <ul className="divide-y divide-line">
              {summary.attention.map(({ tenant, reason }) => (
                <li key={tenant.id} className="flex items-center gap-3 px-6 py-3">
                  <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-amber-50 text-amber-700">
                    <AlertTriangle className="size-4" aria-hidden="true" />
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-medium">{tenant.name}</p>
                    <p className="text-xs text-muted">{reason}</p>
                  </div>
                  <Link href="/admin/facturacion" className="btn-ghost px-2.5 py-1 text-xs">
                    Ver suscripción
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </Panel>

        <Panel title="Onboarding" description="Meta: empresas operativas en menos de 60 minutos.">
          <dl className="space-y-3 text-sm">
            {[
              ["Completaron los primeros pasos", summary.onboarded],
              ["Aún en curso", summary.onboardingPending],
              ["Tiempo mediano", summary.medianMinutes === null ? "—" : `${summary.medianMinutes} min`],
              ["En menos de 60 minutos", summary.underAnHour],
            ].map(([label, value]) => (
              <div key={String(label)} className="flex items-center justify-between gap-3">
                <dt className="text-muted">{label}</dt>
                <dd className="font-semibold text-ink">{loading ? "…" : value}</dd>
              </div>
            ))}
          </dl>
          <Link href="/admin/onboarding" className="mt-5 inline-flex items-center gap-1.5 text-sm font-medium text-brand-700 hover:text-brand-900">
            Ver detalle por empresa
            <ArrowRight className="size-4" aria-hidden="true" />
          </Link>
        </Panel>
      </div>

      {!loading && summary.tenants === 0 && (
        <Panel>
          <p className="flex items-center gap-2 text-sm text-muted">
            <Building2 className="size-4" aria-hidden="true" />
            Aún no hay empresas.{" "}
            <Link href="/admin/empresas?nuevo=1" className="font-medium text-brand-700 hover:text-brand-900">
              Crea la primera
            </Link>
          </p>
        </Panel>
      )}
    </div>
  );
}
