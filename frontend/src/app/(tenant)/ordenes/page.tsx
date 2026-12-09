"use client";

import { Fragment, Suspense, useCallback, useEffect, useState } from "react";
import { ReceiptText } from "lucide-react";

import { RequirePermission } from "@/components/RequirePermission";
import { SkeletonRows } from "@/components/ui/feedback";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";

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
  const [orders, setOrders] = useState<Order[] | null>(null);
  const [channel, setChannel] = useState("");
  const [queryChannel, setQueryChannel] = useState("");
  const [expanded, setExpanded] = useState<number | null>(null);
  const [error, setError] = useState("");
  const load = useCallback(async () => {
    try {
      const params = new URLSearchParams({ per_page: "100" });
      if (queryChannel) params.set("channel", queryChannel);
      const result = await requestApi<Page>(`/orders?${params.toString()}`);
      setOrders(result.data);
      setError("");
    } catch (caught) {
      setError(errorMessage(caught, "No se pudieron cargar las órdenes."));
    }
  }, [queryChannel]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);
  const channels = [...new Set((orders ?? []).map((order) => order.channel).filter((value): value is string => Boolean(value)))];
  return (
    <div className="space-y-6">
      <PageHeader title="Órdenes" description="Ventas por canal, cuenta, productos, descuentos y promociones." />
      <Panel
        title="Historial de ventas"
        description={orders === null ? "Cargando…" : `${orders.length} de ${orders.length ? "las últimas ventas" : "0 ventas"}`}
      >
        <form
          className="mb-4 flex gap-2"
          onSubmit={(event) => {
            event.preventDefault();
            setQueryChannel(channel);
          }}
        >
          <label className="relative flex-1">
            <Select
              aria-label="Filtrar por canal"
              options={[{ value: "", label: "Todos los canales" }, ...channels.map((value) => ({ value, label: value }))]}
              value={channel}
              onChange={setChannel}
            />
          </label>
          <button type="submit" className="btn-secondary">
            Filtrar
          </button>
        </form>
        {error && (
          <p className="error-text mb-3" role="alert">
            {error}{" "}
            <button type="button" className="underline" onClick={() => void load()}>
              Reintentar
            </button>
          </p>
        )}
        <div className="overflow-x-auto">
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
                    <td>{new Date(order.occurred_at).toLocaleDateString("es-CO")}</td>
                    <td>{order.account_name ?? <span className="text-amber-700">Sin identificar</span>}</td>
                    <td>{[order.channel, order.store].filter(Boolean).join(" · ") || "—"}</td>
                    <td>{order.source}</td>
                    <td>{order.items.length}</td>
                    <td>
                      {order.currency} {order.discount_total}
                    </td>
                    <td className="font-semibold">
                      {order.currency} {order.total}
                    </td>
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
                                Lista {item.list_price} · Final {item.unit_price} · Descuento {item.discount} · Total {item.total}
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
