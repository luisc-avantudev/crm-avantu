"use client";

import { Fragment, Suspense, useCallback, useEffect, useState } from "react";
import { ReceiptText } from "lucide-react";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { SkeletonRows } from "@/components/ui/feedback";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate, formatMoney } from "@/lib/format";

type Item = {
  id: number;
  product_name: string;
  sku: string | null;
  quantity: string;
  list_price: string;
  unit_price: string;
  discount: string;
  total: string;
  promotion: unknown;
};
type Order = {
  id: number;
  external_id: string | null;
  source: string;
  account_id: number | null;
  account_name: string | null;
  channel: string | null;
  store: string | null;
  status: string;
  currency: string;
  occurred_at: string;
  subtotal: string;
  discount_total: string;
  total: string;
  margin: string | null;
  items: Item[];
};
type Page = { data: Order[]; meta: { total: number } };

function OrdersScreen() {
  const { tenant } = useTenantSession();
  const [orders, setOrders] = useState<Order[] | null>(null);
  const [total, setTotal] = useState(0);
  const [queryChannel, setQueryChannel] = useState("");
  // Channels seen so far, so filtering by one channel doesn't hide the others from the list.
  const [channels, setChannels] = useState<string[]>([]);
  const [expanded, setExpanded] = useState<number | null>(null);
  const [error, setError] = useState("");
  const load = useCallback(async () => {
    try {
      const params = new URLSearchParams({ per_page: "100" });
      if (queryChannel) params.set("channel", queryChannel);
      const result = await requestApi<Page>(`/orders?${params.toString()}`);
      setOrders(result.data);
      setTotal(result.meta.total);
      setChannels((previous) => {
        const seen = new Set(previous);
        result.data.forEach((order) => order.channel && seen.add(order.channel));
        return [...seen].sort();
      });
      setError("");
    } catch (caught) {
      setError(errorMessage(caught, "No se pudieron cargar las órdenes."));
    }
  }, [queryChannel]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);
  const money = (amount: string, currency: string) => formatMoney(Number(amount), { ...tenant, currency });
  return (
    <div className="screen-fit space-y-6">
      <PageHeader title="Órdenes" description="Ventas por canal, cuenta, productos, descuentos y promociones." />
      <Panel
        className="screen-fill"
        bodyClassName="screen-fill-body p-6"
        title="Historial de ventas"
        description={
          orders === null
            ? "Cargando…"
            : total > orders.length
              ? `Mostrando las ${orders.length} ventas más recientes de ${total}.`
              : `${total} ${total === 1 ? "venta" : "ventas"}.`
        }
      >
        <div className="mb-4 max-w-sm">
          <Select
            aria-label="Filtrar por canal"
            options={[{ value: "", label: "Todos los canales" }, ...channels.map((value) => ({ value, label: value }))]}
            value={queryChannel}
            onChange={setQueryChannel}
          />
        </div>
        {error && (
          <p className="error-text mb-3" role="alert">
            {error}{" "}
            <button type="button" className="underline" onClick={() => void load()}>
              Reintentar
            </button>
          </p>
        )}
        <div className="table-scroll">
          <table className="table">
            <thead>
              <tr>
                <th>Fecha</th>
                <th>Cuenta</th>
                <th>Canal / tienda</th>
                <th>Fuente</th>
                <th>Productos</th>
                <th>Descuento</th>
                <th>Total</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {orders === null && <SkeletonRows columns={8} />}
              {orders?.map((order) => (
                <Fragment key={order.id}>
                  <tr className={expanded === order.id ? "bg-brand-50/50" : undefined}>
                    <td>{formatDate(order.occurred_at, tenant)}</td>
                    <td>{order.account_name ?? <span className="text-amber-700">Sin identificar</span>}</td>
                    <td>{[order.channel, order.store].filter(Boolean).join(" · ") || "—"}</td>
                    <td>{order.source}</td>
                    <td>{order.items.length}</td>
                    <td>{money(order.discount_total, order.currency)}</td>
                    <td className="font-semibold">{money(order.total, order.currency)}</td>
                    <td>
                      <button
                        type="button"
                        className="btn-secondary px-2.5 py-1.5"
                        onClick={() => setExpanded(expanded === order.id ? null : order.id)}
                      >
                        {expanded === order.id ? "Cerrar" : "Ver líneas"}
                      </button>
                    </td>
                  </tr>
                  {expanded === order.id && (
                    <tr>
                      <td colSpan={8}>
                        <div className="space-y-2 py-2">
                          {order.items.map((item) => (
                            <div key={item.id} className="flex flex-wrap justify-between gap-3 text-sm">
                              <span>
                                {item.product_name}
                                {item.sku ? ` · ${item.sku}` : ""} × {item.quantity}
                              </span>
                              <span>
                                Lista {money(item.list_price, order.currency)} · Final {money(item.unit_price, order.currency)} ·
                                Descuento {money(item.discount, order.currency)} · Total {money(item.total, order.currency)}
                              </span>
                            </div>
                          ))}
                        </div>
                      </td>
                    </tr>
                  )}
                </Fragment>
              ))}
              {orders?.length === 0 && (
                <tr>
                  <td colSpan={8} className="py-10">
                    <EmptyState icon={<ReceiptText className="size-6" aria-hidden="true" />} title="Sin órdenes">
                      Las ventas aparecerán aquí cuando se sincronicen desde eSuite u otra fuente.
                    </EmptyState>
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </Panel>
    </div>
  );
}

export default function OrdersPage() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <OrdersScreen />
      </Suspense>
    </RequirePermission>
  );
}
