"use client";

import { ArrowRight, Blocks, ShieldAlert, ShieldCheck } from "lucide-react";
import Link from "next/link";
import type { ReactNode } from "react";

import { useTenantSession } from "@/components/session";
import { NAV_ICONS } from "@/components/ui/icons";
import { EmptyState, Panel } from "@/components/ui/PageHeader";
import { formatLongDate, formatMoney, formatNumber, formatTime, greeting } from "@/lib/format";
import { roleLabel } from "@/lib/labels";
import { can, TENANT_NAV, visibleNavItems } from "@/lib/navigation";

/** Modules whose screens are still a placeholder, with the plan phase that builds them. */
const PENDING_PHASES: Record<string, number> = { "/ventas": 8, "/analitica": 7 };

function Kpi({ label, value, caption }: { label: string; value: ReactNode; caption: ReactNode }) {
  return (
    <div className="card p-5">
      <p className="text-xs font-medium text-muted">{label}</p>
      <p className="mt-2 truncate font-display text-[1.75rem] leading-tight font-semibold text-ink">{value}</p>
      <p className="mt-1.5 truncate text-xs text-muted">{caption}</p>
    </div>
  );
}

export default function DashboardPage() {
  const { me, tenant } = useTenantSession();
  const now = new Date();
  const firstName = me.name.trim().split(/\s+/)[0] ?? me.name;
  const modules = visibleNavItems(TENANT_NAV, tenant).filter((item) => item.feature !== undefined);
  const primary = modules[0] ?? (can(tenant, "users.view") ? TENANT_NAV.find((item) => item.href === "/usuarios") : undefined);

  return (
    <div className="space-y-6">
      <section className="relative overflow-hidden rounded-2xl bg-gradient-to-r from-brand-900 via-brand-800 to-brand-700 px-7 py-8 text-white shadow-lg shadow-brand-900/20 sm:px-8">
        <div
          aria-hidden="true"
          className="pointer-events-none absolute inset-0 opacity-[0.08] [background-image:radial-gradient(circle_at_1px_1px,white_1px,transparent_0)] [background-size:18px_18px]"
        />
        <div className="relative flex flex-wrap items-end justify-between gap-6">
          <div>
            <p className="text-xs font-bold tracking-[0.16em] text-accent-300 uppercase">{formatLongDate(now, tenant)}</p>
            <h1 className="mt-2 font-display text-4xl font-semibold tracking-tight">
              {greeting(now, tenant)}, {firstName}
            </h1>
            <p className="mt-2 text-sm text-brand-100">
              {modules.length > 0
                ? `Tienes ${modules.length} ${modules.length === 1 ? "módulo activo" : "módulos activos"} en ${tenant.name}.`
                : `Bienvenido al CRM de ${tenant.name}.`}
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            <Link href="/seguridad" className="btn bg-white/10 text-white ring-1 ring-white/15 hover:bg-white/20">
              Mi seguridad
            </Link>
            {primary && (
              <Link href={primary.href} className="btn-accent">
                Ir a {primary.label.toLowerCase()}
                <ArrowRight className="size-4" aria-hidden="true" />
              </Link>
            )}
          </div>
        </div>
      </section>

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Kpi label="Hora de la empresa" value={formatTime(now, tenant)} caption={tenant.timezone} />
        <Kpi
          label="Formato de moneda"
          value={formatMoney(1250000, tenant)}
          caption={`${tenant.currency} · ${formatNumber(1234.5, tenant)}`}
        />
        <Kpi label="Plan" value={<span className="capitalize">{tenant.plan}</span>} caption={`${modules.length} módulos activos`} />
        <Kpi label="Tu rol" value={tenant.roles.map(roleLabel).join(", ") || "Soporte"} caption={me.email} />
      </div>

      <div className="grid gap-6 xl:grid-cols-[1.6fr_1fr]">
        <Panel title="Módulos activos" description="Lo que tu plan habilita para esta empresa.">
          {modules.length === 0 ? (
            <EmptyState icon={<Blocks className="size-6" aria-hidden="true" />} title="Solo CRM base">
              Tu plan no tiene módulos adicionales activos. Pide al administrador de la plataforma que los habilite.
            </EmptyState>
          ) : (
            <ul className="grid gap-3 sm:grid-cols-2">
              {modules.map((item) => {
                const Icon = NAV_ICONS[item.icon];
                return (
                  <li key={item.href}>
                    <Link
                      href={item.href}
                      className="group flex items-center gap-4 rounded-xl border border-line p-4 transition hover:border-brand-200 hover:bg-brand-50/50"
                    >
                      <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-brand-800 text-white">
                        <Icon className="size-5" aria-hidden="true" />
                      </span>
                      <span className="min-w-0 flex-1">
                        <span className="block font-semibold text-ink">{item.label}</span>
                        <span className="block text-xs text-muted">
                          {PENDING_PHASES[item.href] ? `Pantallas en la fase ${PENDING_PHASES[item.href]} del plan` : "Disponible"}
                        </span>
                      </span>
                      <ArrowRight className="size-4 text-muted transition group-hover:translate-x-0.5 group-hover:text-brand-600" />
                    </Link>
                  </li>
                );
              })}
            </ul>
          )}
        </Panel>

        <Panel title="Tu cuenta">
          <div className="flex items-start gap-4">
            <span
              className={`flex size-11 shrink-0 items-center justify-center rounded-xl ${
                me.two_factor_enabled ? "bg-emerald-50 text-emerald-700" : "bg-amber-50 text-amber-700"
              }`}
            >
              {me.two_factor_enabled ? <ShieldCheck className="size-5" /> : <ShieldAlert className="size-5" />}
            </span>
            <div className="flex-1">
              <p className="font-semibold text-ink">
                {me.two_factor_enabled ? "Verificación en dos pasos activa" : "Sin verificación en dos pasos"}
              </p>
              <p className="mt-1 text-sm text-muted">
                {me.two_factor_enabled
                  ? "Tu cuenta pide un código de tu aplicación de autenticación al ingresar."
                  : "Actívala para que nadie entre a tu cuenta solo con tu contraseña."}
              </p>
              <Link href="/seguridad" className="mt-3 inline-flex items-center gap-1 text-sm font-semibold text-brand-600 hover:text-brand-800">
                {me.two_factor_enabled ? "Administrar" : "Activar ahora"}
                <ArrowRight className="size-3.5" aria-hidden="true" />
              </Link>
            </div>
          </div>
        </Panel>
      </div>
    </div>
  );
}
