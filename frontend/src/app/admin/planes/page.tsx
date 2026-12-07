"use client";

import { Check, Package } from "lucide-react";

import { REGIONAL, useAdminData } from "@/components/admin/data";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { formatMoney } from "@/lib/format";
import { CYCLE_LABELS, MODULE_LABELS, packContents, plansForPack } from "@/lib/saas";

const LIMIT_LABELS: Record<string, string> = { users: "Usuarios", api_requests_per_minute: "Solicitudes a la API por minuto" };

/**
 * The plan catalog (backend config/plans.php + billing prices) and the
 * industry packs (backend/packs). Read-only: both are versioned with the code.
 */
export default function AdminPlansPage() {
  const { tenants, plans, packs } = useAdminData();
  const catalog = plans?.catalog ?? [];
  const currency = plans?.currency ?? "COP";
  const tenantsOnPlan = (key: string) => (tenants ?? []).filter((tenant) => tenant.plan === key).length;
  const tenantsWithPack = (key: string) => (tenants ?? []).filter((tenant) => tenant.industry_pack === key).length;

  return (
    <div className="space-y-6">
      <PageHeader
        title="Planes y paquetes"
        description="Lo que incluye cada plan y la configuración inicial de cada industria. Se definen en el código del producto."
      />

      <section className="space-y-3">
        <h2 className="text-base font-semibold text-ink">Planes</h2>
        <div className="grid gap-4 lg:grid-cols-3">
          {plans === null &&
            [0, 1, 2].map((card) => <div key={card} className="card h-56 animate-pulse bg-brand-50/50" />)}
          {catalog.map((plan) => (
            <article key={plan.key} className="card flex flex-col p-6">
              <div className="flex items-start justify-between gap-3">
                <h3 className="font-display text-xl font-semibold">{plan.label}</h3>
                {plans?.default === plan.key && <span className="badge bg-brand-50 text-brand-700">Por defecto</span>}
              </div>
              <div className="mt-3 space-y-0.5">
                {Object.entries(plan.prices).map(([cycle, price]) => (
                  <p key={cycle} className="text-sm">
                    <span className="font-semibold text-ink">{formatMoney(price, { ...REGIONAL, currency })}</span>{" "}
                    <span className="text-muted">/ {(CYCLE_LABELS[cycle as keyof typeof CYCLE_LABELS] ?? cycle).toLowerCase()}</span>
                  </p>
                ))}
              </div>
              <ul className="mt-4 space-y-1.5 text-sm">
                {plan.modules.map((module) => (
                  <li key={module} className="flex items-center gap-2">
                    <Check className="size-4 text-emerald-600" aria-hidden="true" />
                    Módulo {MODULE_LABELS[module] ?? module}
                  </li>
                ))}
                {Object.entries(plan.limits).map(([limit, value]) => (
                  <li key={limit} className="flex items-center gap-2">
                    <Check className="size-4 text-emerald-600" aria-hidden="true" />
                    {LIMIT_LABELS[limit] ?? limit}: {value === null ? "sin límite" : value}
                  </li>
                ))}
              </ul>
              <p className="mt-auto pt-5 text-xs text-muted">
                {tenants === null ? " " : `${tenantsOnPlan(plan.key)} ${tenantsOnPlan(plan.key) === 1 ? "empresa" : "empresas"} en este plan`}
              </p>
            </article>
          ))}
        </div>
      </section>

      <Panel title="Paquetes de industria" description="Campos, segmentos, pipelines y plantillas que se crean al aplicar un paquete a una empresa." bodyClassName="p-0">
        {plans !== null && packs.length === 0 && <p className="px-6 py-8 text-sm text-muted">No hay paquetes definidos.</p>}
        <ul className="divide-y divide-line">
          {packs.map((pack) => (
            <li key={pack.key} className="flex gap-4 px-6 py-5">
              <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700">
                <Package className="size-5" aria-hidden="true" />
              </span>
              <div className="min-w-0 flex-1 space-y-1.5">
                <div className="flex flex-wrap items-center gap-2">
                  <h3 className="font-semibold text-ink">{pack.name}</h3>
                  {pack.requires_modules.map((module) => (
                    <span key={module} className="badge bg-brand-50 text-brand-700">
                      {MODULE_LABELS[module] ?? module}
                    </span>
                  ))}
                </div>
                <p className="text-sm text-muted">{pack.description}</p>
                <p className="text-sm">{packContents(pack.counts)}</p>
                {pack.highlights.length > 0 && (
                  <ul className="list-disc space-y-0.5 pl-5 text-sm text-muted">
                    {pack.highlights.map((highlight) => (
                      <li key={highlight}>{highlight}</li>
                    ))}
                  </ul>
                )}
                <p className="text-xs text-muted">
                  Plan recomendado: {catalog.find((plan) => plan.key === pack.recommended_plan)?.label ?? pack.recommended_plan}
                  {catalog.length > 0 && ` · disponible en ${plansForPack(pack, catalog).length} de ${catalog.length} planes`}
                  {tenants !== null && ` · usado por ${tenantsWithPack(pack.key)} ${tenantsWithPack(pack.key) === 1 ? "empresa" : "empresas"}`}
                </p>
              </div>
            </li>
          ))}
        </ul>
      </Panel>
    </div>
  );
}
