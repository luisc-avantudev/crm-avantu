"use client";

import { RefreshCcw } from "lucide-react";
import { useMemo, useState } from "react";
import { toast } from "sonner";

import { attentionReason, platformSummary, REGIONAL, subscriptionOf, type Tenant, useAdminData } from "@/components/admin/data";
import { BillingModal } from "@/components/admin/modals";
import { StatCard } from "@/components/admin/StatCard";
import { StatusBadge } from "@/components/saas/InvoiceTable";
import { ActionButton, SkeletonRows } from "@/components/ui/feedback";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { requestApi } from "@/lib/api/client";
import { formatDate, formatMoney } from "@/lib/format";
import { calendarDate, CYCLE_LABELS, SUBSCRIPTION_STATUS_LABELS } from "@/lib/saas";
import { useAction } from "@/lib/useAction";

const day = (value: string | null) => (value ? formatDate(calendarDate(value), { ...REGIONAL, currency: "COP" }) : "—");

/** Every tenant's subscription, with the billing run and each tenant's invoices. */
export default function AdminBillingPage() {
  const { tenants, plans, loadFailed, load } = useAdminData();
  const [status, setStatus] = useState("");
  const [billingTenant, setBillingTenant] = useState<Tenant | null>(null);
  const running = useAction();
  const summary = useMemo(() => platformSummary(tenants ?? []), [tenants]);
  const currency = plans?.currency ?? "COP";
  const loading = tenants === null;

  const rows = (tenants ?? []).filter((tenant) => {
    const subscription = subscriptionOf(tenant);
    return subscription !== null && (status === "" || subscription.status === status);
  });

  async function runBilling() {
    let reviewed = 0;
    const ok = await running.run(
      async () => {
        reviewed = (await requestApi<{ data: { subscriptions: number; started: number } }>("/admin/billing/run", { method: "POST" })).data.subscriptions;
      },
      { fallback: "No se pudo ejecutar la facturación." },
    );
    if (ok) {
      toast.success(`Facturación al día: ${reviewed} suscripciones revisadas.`);
      await load();
    }
  }

  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Suscripciones y facturación"
        description="Estado de pago de cada empresa, sus facturas y los pagos registrados."
        actions={
          <ActionButton
            type="button"
            className="btn-secondary"
            pending={running.pending}
            pendingLabel="Facturando…"
            onClick={() => void runBilling()}
            icon={<RefreshCcw className="size-4" aria-hidden="true" />}
          >
            Ejecutar facturación
          </ActionButton>
        }
      />

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Ingreso mensual" value={formatMoney(summary.mrr, { ...REGIONAL, currency })} caption="recurrente, de suscripciones activas" loading={loading} />
        <StatCard label="Al día" value={summary.upToDate} caption="suscripciones activas" loading={loading} />
        <StatCard label="En prueba" value={summary.trials} caption="aún sin facturar" loading={loading} />
        <StatCard label="En mora o suspendidas" value={summary.inArrears} caption="con pagos vencidos" loading={loading} />
      </div>

      <Panel className="screen-fill"
        title="Suscripciones"
        bodyClassName="table-scroll"
        actions={
          <div className="flex items-center gap-2">
            {loadFailed && (
              <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load()}>
                Reintentar
              </button>
            )}
            <Select
              className="input w-48 py-1.5"
              aria-label="Filtrar por estado"
              value={status}
              onChange={setStatus}
              options={[{ value: "", label: "Todos los estados" }, ...Object.entries(SUBSCRIPTION_STATUS_LABELS).map(([value, label]) => ({ value, label }))]}
            />
          </div>
        }
      >
        <table className="table">
          <thead>
            <tr>
              <th>Empresa</th>
              <th>Plan</th>
              <th>Estado</th>
              <th>Precio</th>
              <th>Periodo / prueba hasta</th>
              <th>Seguimiento</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {loading && !loadFailed && <SkeletonRows columns={7} />}
            {!loading && rows.length === 0 && (
              <tr>
                <td colSpan={7} className="py-10 text-center text-muted">
                  {status ? "Ninguna suscripción en este estado." : "Aún no hay suscripciones."}
                </td>
              </tr>
            )}
            {rows.map((tenant) => {
              const subscription = subscriptionOf(tenant)!;
              return (
                <tr key={tenant.id}>
                  <td>
                    <p className="font-medium">{tenant.name}</p>
                    <p className="text-xs text-muted">{tenant.slug}</p>
                  </td>
                  <td>{subscription.plan_label}</td>
                  <td>
                    <StatusBadge status={subscription.status} />
                  </td>
                  <td className="whitespace-nowrap">
                    {formatMoney(subscription.price, { ...REGIONAL, currency: subscription.currency })} /{" "}
                    {CYCLE_LABELS[subscription.billing_cycle].toLowerCase()}
                  </td>
                  <td className="whitespace-nowrap">
                    {subscription.status === "trialing" ? day(subscription.trial_ends_at) : day(subscription.current_period_end)}
                  </td>
                  <td className="text-xs text-muted">{attentionReason(tenant) ?? "—"}</td>
                  <td className="text-right">
                    <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => setBillingTenant(tenant)}>
                      Facturas y pagos
                    </button>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </Panel>

      <BillingModal tenant={billingTenant} onClose={() => setBillingTenant(null)} onChanged={load} />
    </div>
  );
}
