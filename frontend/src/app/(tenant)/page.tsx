"use client";

import { useTenantSession } from "@/components/session";
import { formatDateTime, formatMoney, formatNumber } from "@/lib/format";
import { roleLabel } from "@/lib/labels";

const MODULE_LABELS: Record<string, string> = { b2c: "Retail y recurrencia", b2b: "Ventas B2B", analytics: "Analítica" };

export default function DashboardPage() {
  const { me, tenant } = useTenantSession();
  const modules = Object.entries(tenant.features).filter(([, on]) => on).map(([key]) => MODULE_LABELS[key] ?? key);

  return (
    <>
      <h1>Hola, {me.name}</h1>
      <div className="cards">
        <div className="card">
          <span className="muted">Fecha y hora de la empresa</span>
          <strong>{formatDateTime(new Date(), tenant)}</strong>
          <span className="muted">{tenant.timezone}</span>
        </div>
        <div className="card">
          <span className="muted">Formato de moneda</span>
          <strong>{formatMoney(1250000, tenant)}</strong>
          <span className="muted">
            {tenant.currency} · {formatNumber(1234.5, tenant)}
          </span>
        </div>
        <div className="card">
          <span className="muted">Plan</span>
          <strong>{tenant.plan}</strong>
          <span className="muted">{modules.length > 0 ? modules.join(", ") : "Solo CRM base"}</span>
        </div>
        <div className="card">
          <span className="muted">Tu rol</span>
          <strong>{tenant.roles.map(roleLabel).join(", ") || "Soporte"}</strong>
          <span className="muted">{me.two_factor_enabled ? "Verificación en dos pasos activa" : "Sin verificación en dos pasos"}</span>
        </div>
      </div>
    </>
  );
}
