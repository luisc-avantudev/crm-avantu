"use client";

import { ExternalLink } from "lucide-react";
import type { ReactNode } from "react";

import { formatDate, formatMoney, type RegionalSettings } from "@/lib/format";
import { calendarDate, CYCLE_LABELS, type Invoice, invoiceBadge, type Subscription, SUBSCRIPTION_STATUS_LABELS, SUBSCRIPTION_STATUS_TONES } from "@/lib/saas";

type Regional = Pick<RegionalSettings, "locale" | "timezone">;

const money = (amount: number, currency: string, regional: Regional) => formatMoney(amount, { ...regional, currency });
const day = (value: string, regional: Regional) => formatDate(calendarDate(value), { ...regional, currency: "COP" });

export function StatusBadge({ status }: { status: Subscription["status"] }) {
  return <span className={`badge ${SUBSCRIPTION_STATUS_TONES[status]}`}>{SUBSCRIPTION_STATUS_LABELS[status]}</span>;
}

/** Plan, price, period and status of a subscription, as a row of facts. */
export function SubscriptionFacts({ subscription, regional }: { subscription: Subscription; regional: Regional }) {
  const facts: [string, ReactNode][] = [
    ["Plan", <span key="plan" className="font-semibold">{subscription.plan_label}</span>],
    ["Estado", <StatusBadge key="status" status={subscription.status} />],
    [
      "Precio",
      `${money(subscription.price, subscription.currency, regional)} / ${CYCLE_LABELS[subscription.billing_cycle].toLowerCase()}`,
    ],
    subscription.status === "trialing" && subscription.trial_ends_at
      ? ["Prueba hasta", day(subscription.trial_ends_at, regional)]
      : ["Periodo actual", subscription.current_period_end ? `Hasta el ${day(subscription.current_period_end, regional)}` : "—"],
  ];

  return (
    <dl className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      {facts.map(([label, value]) => (
        <div key={label} className="rounded-xl border border-line px-4 py-3">
          <dt className="text-xs font-medium text-muted">{label}</dt>
          <dd className="mt-1 text-sm text-ink">{value}</dd>
        </div>
      ))}
    </dl>
  );
}

export function InvoiceTable({
  invoices,
  regional,
  actions,
  empty = "Aún no hay facturas.",
}: {
  invoices: Invoice[];
  regional: Regional;
  actions?: (invoice: Invoice) => ReactNode;
  empty?: string;
}) {
  return (
    <table className="table">
      <thead>
        <tr>
          <th>Factura</th>
          <th>Periodo</th>
          <th>Vence</th>
          <th className="text-right">Valor</th>
          <th>Estado</th>
          <th />
        </tr>
      </thead>
      <tbody>
        {invoices.length === 0 && (
          <tr>
            <td colSpan={6} className="py-8 text-center text-muted">
              {empty}
            </td>
          </tr>
        )}
        {invoices.map((invoice) => {
          const badge = invoiceBadge(invoice);
          return (
            <tr key={invoice.id}>
              <td>
                <p className="font-medium whitespace-nowrap">{invoice.number}</p>
                <p className="text-xs text-muted capitalize">{invoice.plan}</p>
              </td>
              <td className="whitespace-nowrap text-muted">
                {day(invoice.period_start, regional)} – {day(invoice.period_end, regional)}
              </td>
              <td className="whitespace-nowrap">{day(invoice.due_on, regional)}</td>
              <td className="text-right font-medium whitespace-nowrap">{money(invoice.amount, invoice.currency, regional)}</td>
              <td>
                <span className={`badge ${badge.tone}`}>{badge.label}</span>
                {invoice.paid_at && (
                  <p className="mt-1 text-xs text-muted">
                    {day(invoice.paid_at, regional)}
                    {invoice.payment_method ? ` · ${invoice.payment_method}` : ""}
                  </p>
                )}
                {invoice.status === "void" && invoice.notes && <p className="mt-1 text-xs text-muted">{invoice.notes}</p>}
              </td>
              <td className="text-right whitespace-nowrap">
                {invoice.checkout_url && (
                  <a className="btn-primary px-3 py-1.5" href={invoice.checkout_url} target="_blank" rel="noreferrer">
                    Pagar <ExternalLink className="size-3.5" aria-hidden="true" />
                  </a>
                )}
                {actions?.(invoice)}
              </td>
            </tr>
          );
        })}
      </tbody>
    </table>
  );
}
