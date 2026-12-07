"use client";

import { Pencil, ReceiptText } from "lucide-react";
import { type FormEvent, Suspense, useCallback, useEffect, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { InvoiceTable, SubscriptionFacts } from "@/components/saas/InvoiceTable";
import { useTenantSession } from "@/components/session";
import { ActionButton, FieldError, SkeletonRows } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate, formatMoney } from "@/lib/format";
import { type Billing, calendarDate } from "@/lib/saas";
import { useAction } from "@/lib/useAction";
import { useModalParam } from "@/lib/useModalParam";

function SubscriptionScreen() {
  const { tenant } = useTenantSession();
  const [billing, setBilling] = useState<Billing | null>(null);
  const [failed, setFailed] = useState<string | null>(null);
  const editModal = useModalParam();
  const saving = useAction();

  const load = useCallback(async () => {
    try {
      setBilling((await requestApi<{ data: Billing }>("/billing")).data);
      setFailed(null);
    } catch (caught) {
      setFailed(errorMessage(caught, "No se pudo cargar la suscripción."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const saved = await saving.run(
      async () => {
        await requestApi("/billing", {
          method: "PUT",
          body: JSON.stringify({
            billing_name: String(form.get("billing_name") ?? ""),
            billing_email: String(form.get("billing_email") ?? ""),
            billing_tax_id: String(form.get("billing_tax_id") ?? "") || null,
          }),
        });
      },
      { success: "Datos de facturación guardados.", fallback: "No se pudieron guardar los datos." },
    );
    if (saved) {
      editModal.hide();
      await load();
    }
  }

  const subscription = billing?.subscription;
  const open = billing?.invoices.filter((invoice) => invoice.status === "open") ?? [];
  const regional = { locale: tenant.locale, timezone: tenant.timezone };

  return (
    <div className="space-y-6">
      <PageHeader title="Suscripción" description="Tu plan, tus facturas y cómo pagarlas." />

      {failed && <Notice tone="error">{failed}</Notice>}

      {subscription?.status === "suspended" && (
        <Notice tone="error">
          Tu empresa está suspendida por falta de pago. En cuanto se registre el pago de las facturas vencidas, todos los
          usuarios recuperan el acceso.
        </Notice>
      )}
      {subscription?.status === "past_due" && subscription.suspends_on && (
        <Notice tone="error">
          Tienes un pago vencido. Si no se registra antes del {formatDate(calendarDate(subscription.suspends_on), tenant)}, la
          empresa se suspende.
        </Notice>
      )}

      <Panel title="Tu plan">
        {subscription ? (
          <SubscriptionFacts subscription={subscription} regional={regional} />
        ) : (
          <div className="h-20 animate-pulse rounded-xl bg-brand-100/50" />
        )}
      </Panel>

      <div className="grid gap-6 xl:grid-cols-[1.6fr_1fr]">
        <Panel
          title="Facturas"
          description={
            billing && open.length > 0
              ? `Saldo pendiente: ${formatMoney(billing.balance_due ?? 0, { ...tenant, currency: subscription?.currency ?? tenant.currency })}`
              : "Cada factura paga un periodo por adelantado."
          }
          bodyClassName="overflow-x-auto"
        >
          {billing ? (
            <InvoiceTable invoices={billing.invoices} regional={regional} empty="Aún no hay facturas. La primera llega antes de que termine tu periodo actual." />
          ) : (
            <table className="table">
              <tbody>
                <SkeletonRows columns={6} />
              </tbody>
            </table>
          )}
        </Panel>

        <div className="space-y-6">
          <Panel title="Cómo pagar">
            <div className="flex gap-3">
              <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
                <ReceiptText className="size-5" aria-hidden="true" />
              </span>
              <p className="text-sm text-muted">
                {subscription?.payment_instructions ?? "Paga cada factura desde el botón «Pagar» de la lista."}
              </p>
            </div>
          </Panel>

          <Panel
            title="Datos de facturación"
            actions={
              <button type="button" className="btn-secondary px-3 py-1.5" onClick={editModal.show} disabled={!subscription}>
                <Pencil className="size-3.5" aria-hidden="true" />
                Editar
              </button>
            }
          >
            {subscription?.billing_email ? (
              <dl className="space-y-2 text-sm">
                <div>
                  <dt className="text-xs text-muted">Razón social</dt>
                  <dd className="font-medium">{subscription.billing_name}</dd>
                </div>
                <div>
                  <dt className="text-xs text-muted">Correo para facturas</dt>
                  <dd>{subscription.billing_email}</dd>
                </div>
                {subscription.billing_tax_id && (
                  <div>
                    <dt className="text-xs text-muted">NIT o documento</dt>
                    <dd>{subscription.billing_tax_id}</dd>
                  </div>
                )}
              </dl>
            ) : (
              <p className="text-sm text-muted">Aún no nos dices a quién facturar ni a qué correo enviar las facturas.</p>
            )}
          </Panel>
        </div>
      </div>

      <Modal
        open={editModal.open}
        onClose={() => {
          editModal.hide();
          saving.clearError();
        }}
        busy={saving.pending}
        title="Datos de facturación"
        description="A nombre de quién salen las facturas de tu suscripción."
      >
        <form className="space-y-4" onSubmit={save}>
          <label className="field">
            Razón social o nombre
            <input className="input" name="billing_name" defaultValue={subscription?.billing_name ?? tenant.name} required />
            <FieldError message={saving.error?.field("billing_name")} />
          </label>
          <label className="field">
            Correo para facturas
            <input className="input" name="billing_email" type="email" defaultValue={subscription?.billing_email ?? ""} required />
            <FieldError message={saving.error?.field("billing_email")} />
          </label>
          <label className="field">
            NIT o documento (opcional)
            <input className="input" name="billing_tax_id" defaultValue={subscription?.billing_tax_id ?? ""} />
            <FieldError message={saving.error?.field("billing_tax_id")} />
          </label>
          <ModalActions error={saving.error && Object.keys(saving.error.errors).length === 0 ? saving.error.message : null}>
            <button type="button" className="btn-secondary" disabled={saving.pending} onClick={editModal.hide}>
              Cancelar
            </button>
            <ActionButton type="submit" pending={saving.pending} pendingLabel="Guardando…">
              Guardar
            </ActionButton>
          </ModalActions>
        </form>
      </Modal>
    </div>
  );
}

export default function SubscriptionPage() {
  return (
    <RequirePermission permission="settings.manage">
      <Suspense>
        <SubscriptionScreen />
      </Suspense>
    </RequirePermission>
  );
}
