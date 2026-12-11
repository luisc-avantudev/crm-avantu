"use client";

import { Copy, Link2, PackageCheck, Sparkles } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

import { useCan } from "@/components/session";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

type NextAction = {
  key: string;
  label: string;
  signal: string;
  channel: string;
  score: number;
  reason: string;
  product_id: number | null;
  product: string | null;
  stock: "available" | "substitute" | "out_of_stock" | null;
};
type Suggestion = { product_id: number; name: string; because: string };
type Link = { id: number; mode: string; url: string; clicks: number; items: { name: string; quantity: number }[] };
type Named = { id: number; name: string };

const CHANNELS: Record<string, string> = { phone: "Llamada", whatsapp: "WhatsApp", email: "Email", sms: "SMS" };
const STOCK: Record<string, { label: string; tone: string }> = {
  available: { label: "Disponible", tone: "bg-emerald-50 text-emerald-700" },
  substitute: { label: "Sustituto", tone: "bg-amber-50 text-amber-800" },
  out_of_stock: { label: "Agotado", tone: "bg-red-50 text-red-700" },
};

/**
 * Account 360 (B2C): the next best actions, cross-sell suggestions, repurchase
 * links for the store cart and, if the source system allows it, reservations.
 */
export function AccountRepurchasePanel({ accountId, embedded = false }: { accountId: number; embedded?: boolean }) {
  const canManage = useCan("accounts.manage");
  const [actions, setActions] = useState<NextAction[] | null>(null);
  const [suggestions, setSuggestions] = useState<Suggestion[]>([]);
  const [links, setLinks] = useState<Link[]>([]);
  const [reservations, setReservations] = useState(false);
  const [reserveOpen, setReserveOpen] = useState(false);
  const [products, setProducts] = useState<Named[]>([]);
  const linkAction = useAction();
  const reserveAction = useAction();

  const load = useCallback(async () => {
    try {
      const [result, linkList, settings] = await Promise.all([
        requestApi<{ data: NextAction[]; cross_sell: Suggestion[] }>(`/accounts/${accountId}/next-best-actions`),
        requestApi<{ data: Link[] }>(`/accounts/${accountId}/repurchase-links`),
        requestApi<{ data: { reservations_supported: boolean } }>("/repurchase/settings"),
      ]);
      setActions(result.data);
      setSuggestions(result.cross_sell);
      setLinks(linkList.data);
      setReservations(settings.data.reservations_supported);
    } catch (caught) {
      setActions([]);
      toast.error(errorMessage(caught, "No se pudo cargar la siguiente mejor acción."));
    }
  }, [accountId]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  async function createLink(mode: "habitual" | "basket", productId?: number | null) {
    await linkAction.run(async () => {
      const result = await requestApi<{ data: Link }>(`/accounts/${accountId}/repurchase-links`, { method: "POST", body: JSON.stringify({ mode, product_id: productId ?? null }) });
      await navigator.clipboard?.writeText(result.data.url).catch(() => undefined);
      toast.success("Enlace creado y copiado.");
      await load();
    });
  }

  async function openReserve() {
    reserveAction.clearError();
    setReserveOpen(true);
    if (products.length === 0) {
      try {
        setProducts((await requestApi<{ data: Named[] }>("/products?per_page=100")).data);
      } catch (caught) {
        toast.error(errorMessage(caught, "No se pudieron cargar los productos."));
      }
    }
  }

  async function reserve(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = { product_id: Number(form.get("product_id")), quantity: Number(form.get("quantity")), days: Number(form.get("days")) };
    const ok = await reserveAction.run(() => requestApi(`/accounts/${accountId}/reservations`, { method: "POST", body: JSON.stringify(body) }), { success: "Reserva creada en el sistema de origen." });
    if (ok) setReserveOpen(false);
  }

  const productOptions = useMemo(() => products.map((item) => ({ value: String(item.id), label: item.name })), [products]);
  const habitual = actions?.find((item) => item.product_id !== null && item.stock !== "out_of_stock");

  return (
    <Panel
      embedded={embedded}
      title="Siguiente mejor acción"
      description="Qué conviene hacer hoy con este cliente, según su ciclo de compra, sus puntajes, sus segmentos y la venta cruzada."
      actions={
        canManage && (
          <div className="flex flex-wrap gap-2">
            <button type="button" className="btn-secondary" disabled={linkAction.pending} onClick={() => void createLink("basket")}>
              <Link2 className="size-4" />
              Enlace última canasta
            </button>
            {reservations && (
              <button type="button" className="btn-secondary" onClick={() => void openReserve()}>
                <PackageCheck className="size-4" />
                Reservar
              </button>
            )}
          </div>
        )
      }
    >
      {actions === null ? (
        <p className="text-sm text-muted">Cargando…</p>
      ) : actions.length === 0 ? (
        <p className="text-sm text-muted">Sin acciones sugeridas por ahora.</p>
      ) : (
        <ol className="space-y-3">
          {actions.map((item, index) => (
            <li key={item.key} className={`rounded-xl border p-4 ${index === 0 ? "border-brand-300 bg-brand-50/60" : "border-line"}`}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="font-semibold text-ink">
                  {index === 0 && <Sparkles className="mr-1 inline size-4 text-brand-700" aria-hidden="true" />}
                  {item.label}
                  {item.product && <span className="font-normal text-muted"> · {item.product}</span>}
                </p>
                <div className="flex items-center gap-2 text-xs">
                  {item.stock && <span className={`rounded-full px-2 py-0.5 ${STOCK[item.stock].tone}`}>{STOCK[item.stock].label}</span>}
                  <span className="rounded-full bg-canvas px-2 py-0.5 text-muted">{CHANNELS[item.channel] ?? item.channel}</span>
                </div>
              </div>
              <p className="mt-1 text-sm text-muted">{item.reason}</p>
              {canManage && item.product_id !== null && item.stock !== "out_of_stock" && item === habitual && (
                <button type="button" className="btn-secondary mt-3" disabled={linkAction.pending} onClick={() => void createLink("habitual", item.product_id)}>
                  <Link2 className="size-4" />
                  Enlace de recompra
                </button>
              )}
            </li>
          ))}
        </ol>
      )}

      {suggestions.length > 0 && (
        <div className="mt-5">
          <p className="text-sm font-medium text-ink">Venta cruzada</p>
          <ul className="mt-2 flex flex-wrap gap-2">
            {suggestions.map((item) => (
              <li key={item.product_id} className="rounded-full border border-line px-3 py-1 text-sm" title={item.because}>
                {item.name}
              </li>
            ))}
          </ul>
        </div>
      )}

      {links.length > 0 && (
        <div className="mt-5">
          <p className="text-sm font-medium text-ink">Enlaces de recompra</p>
          <ul className="mt-2 space-y-2">
            {links.slice(0, 5).map((link) => (
              <li key={link.id} className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span className="min-w-0 text-muted">
                  {link.mode === "basket" ? "Última canasta" : "Producto habitual"}: {link.items.map((item) => `${item.name} × ${item.quantity}`).join(", ")} · {link.clicks} {link.clicks === 1 ? "clic" : "clics"}
                </span>
                <button type="button" className="btn-secondary px-2.5 py-1" onClick={() => void navigator.clipboard?.writeText(link.url).then(() => toast.success("Enlace copiado."))} aria-label="Copiar enlace">
                  <Copy className="size-4" />
                </button>
              </li>
            ))}
          </ul>
        </div>
      )}

      <Modal open={reserveOpen} onClose={() => setReserveOpen(false)} busy={reserveAction.pending} title="Reservar producto" description="La reserva se hace en el sistema de origen.">
        <form className="grid gap-4 sm:grid-cols-2" onSubmit={reserve}>
          <label className="field sm:col-span-2">
            Producto
            <Select name="product_id" required options={productOptions} defaultValue={String(habitual?.product_id ?? productOptions[0]?.value ?? "")} />
            <FieldError message={reserveAction.error?.field("product_id")} />
          </label>
          <label className="field">
            Cantidad
            <input className="input" type="number" name="quantity" min={1} step="any" required defaultValue={1} />
          </label>
          <label className="field">
            Días de reserva
            <input className="input" type="number" name="days" min={1} max={30} required defaultValue={3} />
          </label>
          <div className="sm:col-span-2">
            <ModalActions error={reserveAction.error && !Object.keys(reserveAction.error.errors).length ? reserveAction.error.message : undefined}>
              <button type="button" className="btn-secondary" onClick={() => setReserveOpen(false)} disabled={reserveAction.pending}>
                Cancelar
              </button>
              <ActionButton pending={reserveAction.pending} pendingLabel="Reservando…">
                Reservar
              </ActionButton>
            </ModalActions>
          </div>
        </form>
      </Modal>
    </Panel>
  );
}
