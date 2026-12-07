"use client";

import { LogOut } from "lucide-react";
import { useEffect, useState } from "react";

import type { CurrentTenant } from "@/components/session";
import { BrandMark } from "@/components/ui/Brand";
import { Notice } from "@/components/ui/PageHeader";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatMoney } from "@/lib/format";
import type { Billing } from "@/lib/saas";

import { InvoiceTable } from "./InvoiceTable";

/**
 * Shown instead of the CRM while the tenant is suspended. Administrators see
 * the invoices to pay and how; everyone else is told to contact them.
 */
export function SuspendedScreen({ tenant, onLogout }: { tenant: CurrentTenant; onLogout: () => void }) {
  const canSeeBilling = tenant.permissions.includes("settings.manage");
  const [billing, setBilling] = useState<Billing | null>(null);
  const [failed, setFailed] = useState<string | null>(null);

  useEffect(() => {
    if (!canSeeBilling) return;
    requestApi<{ data: Billing }>("/billing")
      .then((result) => setBilling(result.data))
      .catch((caught) => setFailed(errorMessage(caught, "No se pudo cargar la suscripción.")));
  }, [canSeeBilling]);

  const pending = billing?.invoices.filter((invoice) => invoice.status === "open") ?? [];
  const regional = { locale: tenant.locale, timezone: tenant.timezone };

  return (
    <div className="min-h-dvh bg-gradient-to-br from-brand-950 via-brand-900 to-brand-800 px-4 py-10 sm:px-8">
      <div className="card mx-auto w-full max-w-3xl overflow-hidden">
        <div className="flex items-center gap-4 border-b border-line px-6 py-5">
          <div className="rounded-xl bg-brand-900 p-2.5">
            <BrandMark className="size-7" />
          </div>
          <div className="min-w-0 flex-1">
            <p className="text-xs font-semibold tracking-wide text-red-700 uppercase">Cuenta suspendida</p>
            <h1 className="font-display text-2xl font-semibold text-ink">{tenant.name}</h1>
          </div>
          <button type="button" className="btn-secondary px-3 py-1.5" onClick={onLogout}>
            <LogOut className="size-4" aria-hidden="true" />
            Salir
          </button>
        </div>
        <div className="space-y-5 p-6">
          {canSeeBilling ? (
            <>
              <p className="text-sm text-ink">
                El acceso al CRM está suspendido porque hay facturas de la suscripción sin pagar. Tus datos están intactos: en
                cuanto se registre el pago, todos los usuarios vuelven a entrar.
              </p>
              {failed && <Notice tone="error">{failed}</Notice>}
              {billing && pending.length > 0 && (
                <p className="text-sm font-semibold text-ink">
                  Saldo pendiente: {formatMoney(billing.balance_due ?? 0, { ...regional, currency: billing.subscription.currency })}
                </p>
              )}
              <div className="overflow-x-auto rounded-xl border border-line">
                <InvoiceTable invoices={pending} regional={regional} empty={billing ? "No hay facturas pendientes." : "Cargando…"} />
              </div>
              {billing?.subscription.payment_instructions && <Notice>{billing.subscription.payment_instructions}</Notice>}
            </>
          ) : (
            <p className="text-sm text-ink">
              El acceso al CRM de {tenant.name} está suspendido temporalmente. Pide al administrador de tu empresa que revise la
              suscripción.
            </p>
          )}
        </div>
      </div>
    </div>
  );
}
