"use client";

import { Check, Copy, CreditCard, FileDown, FileText, Pencil, Plus, Send, Trash2, X } from "lucide-react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { type FormEvent, Suspense, useCallback, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

import { AccountSelect } from "@/components/sales/AccountSelect";
import { SalesGate, StatusBadge } from "@/components/sales/SalesGate";
import type { Credit, Opportunity, Page, Quote, QuoteItem } from "@/components/sales/types";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError, SkeletonRows } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { downloadApi, errorMessage, requestApi } from "@/lib/api/client";
import { formatDate, formatDateTime, formatMoney, type RegionalSettings } from "@/lib/format";
import { labelOf, QUOTE_STATUSES, quoteLineTotals, quoteTotals, statusTone } from "@/lib/sales";
import { useAction } from "@/lib/useAction";
import { useModalParam } from "@/lib/useModalParam";

type Product = { id: number; name: string; sku: string | null; presentation: string | null };
type PriceList = { id: number; name: string; currency: string };
type Contact = { id: number; first_name: string; last_name: string | null; email: string | null };
type Line = { key: number; product_id: string; description: string; quantity: string; unit_price: string; discount_percent: string; tax_percent: string };

export default function QuotesPage() {
  return (
    <SalesGate>
      <Suspense>
        <Quotes />
      </Suspense>
    </SalesGate>
  );
}

function Quotes() {
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const create = useModalParam();
  const params = useSearchParams();
  const router = useRouter();
  const pathname = usePathname();
  const [quotes, setQuotes] = useState<Quote[] | null>(null);
  const [meta, setMeta] = useState<Page<Quote>["meta"]>();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("");
  const [search, setSearch] = useState("");
  const [fromOpportunity, setFromOpportunity] = useState<string | null>(null);
  const [editing, setEditing] = useState<Quote | null>(null);
  const [viewing, setViewing] = useState<number | null>(null);

  const load = useCallback(async () => {
    const query = new URLSearchParams({ page: String(page), per_page: "25" });
    if (status) query.set("status", status);
    if (search.trim()) query.set("search", search.trim());
    try {
      const result = await requestApi<Page<Quote>>(`/sales/quotes?${query}`);
      setQuotes(result.data);
      setMeta(result.meta);
    } catch (caught) {
      setQuotes([]);
      toast.error(errorMessage(caught, "No se pudieron cargar las cotizaciones."));
    }
  }, [page, status, search]);

  useEffect(() => {
    const timer = window.setTimeout(() => void load(), search ? 300 : 0);
    return () => window.clearTimeout(timer);
  }, [load, search]);

  // Links from an opportunity: ?nuevo=1&oportunidad=ID opens a quote for it, ?cotizacion=ID opens a quote.
  useEffect(() => {
    const opportunity = params.get("oportunidad");
    const quote = params.get("cotizacion");
    if (opportunity) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setFromOpportunity(opportunity);
    }
    if (quote) {
      setViewing(Number(quote));
      router.replace(pathname, { scroll: false });
    }
  }, [params, router, pathname]);

  const filter = (setter: (value: string) => void) => (value: string) => {
    setter(value);
    setPage(1);
  };

  return (
    <div className="screen-fit space-y-5">
      <PageHeader
        title="Cotizaciones"
        description="Productos con la lista de precio de la cuenta, descuentos e impuestos. Descarga el PDF, envíalo por email y, al aceptarla, se crea el pedido."
        actions={
          canManage && (
            <button type="button" className="btn-primary" onClick={create.show}>
              <Plus className="size-4" />
              Nueva cotización
            </button>
          )
        }
      />

      <div className="flex flex-wrap items-center gap-3">
        <div className="w-52">
          <Select aria-label="Estado" options={[{ value: "", label: "Todos los estados" }, { value: "open", label: "Abiertas" }, ...QUOTE_STATUSES]} value={status} onChange={filter(setStatus)} />
        </div>
        <input className="input w-64" type="search" placeholder="Buscar número o cuenta…" value={search} onChange={(event) => filter(setSearch)(event.target.value)} />
      </div>

      <Panel className="screen-fill" bodyClassName="screen-fill-body">
        {quotes !== null && quotes.length === 0 ? (
          <div className="p-6">
            <EmptyState icon={<FileText className="size-6" />} title="No hay cotizaciones">
              Crea una desde aquí o desde una oportunidad.
            </EmptyState>
          </div>
        ) : (
          <div className="table-scroll">
            <table className="table">
              <thead>
                <tr>
                  <th>Número</th>
                  <th>Cuenta</th>
                  <th>Oportunidad</th>
                  <th>Estado</th>
                  <th>Fecha</th>
                  <th>Vigencia</th>
                  <th className="text-right">Total</th>
                </tr>
              </thead>
              <tbody>
                {quotes === null ? (
                  <SkeletonRows columns={7} />
                ) : (
                  quotes.map((quote) => (
                    <tr key={quote.id} className="cursor-pointer" onClick={() => setViewing(quote.id)}>
                      <td>
                        <button type="button" className="font-semibold text-brand-700 hover:underline">
                          {quote.number}
                        </button>
                      </td>
                      <td>{quote.account?.name}</td>
                      <td className="text-sm text-muted">{quote.opportunity?.name ?? "—"}</td>
                      <td>
                        <StatusBadge tone={statusTone(quote.status)}>{labelOf(QUOTE_STATUSES, quote.status)}</StatusBadge>
                      </td>
                      <td className="text-sm whitespace-nowrap">{formatDate(`${quote.issued_on}T12:00:00Z`, tenant)}</td>
                      <td className="text-sm whitespace-nowrap">{quote.valid_until ? formatDate(`${quote.valid_until}T12:00:00Z`, tenant) : "—"}</td>
                      <td className="text-right font-semibold">{formatMoney(quote.total, tenant)}</td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        )}
        {meta && meta.last_page > 1 && (
          <div className="flex items-center justify-between border-t border-line px-5 py-3 text-sm text-muted">
            <span>
              Página {meta.current_page} de {meta.last_page}
            </span>
            <div className="flex gap-2">
              <button type="button" className="btn-secondary px-3 py-1.5" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                Anterior
              </button>
              <button type="button" className="btn-secondary px-3 py-1.5" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>
                Siguiente
              </button>
            </div>
          </div>
        )}
      </Panel>

      {canManage && (
        <QuoteEditor
          open={create.open || editing !== null}
          quote={editing}
          opportunityId={editing ? null : fromOpportunity}
          onClose={() => {
            create.hide();
            setEditing(null);
            setFromOpportunity(null);
          }}
          onSaved={async (saved) => {
            create.hide();
            setEditing(null);
            setFromOpportunity(null);
            setViewing(saved.id);
            await load();
          }}
        />
      )}
      <QuoteDetail
        id={viewing}
        canManage={canManage}
        onClose={() => setViewing(null)}
        onEdit={(quote) => {
          setViewing(null);
          setEditing(quote);
        }}
        onChanged={load}
        onOpen={setViewing}
      />
    </div>
  );
}

let lineKey = 0;
const emptyLine = (): Line => ({ key: ++lineKey, product_id: "", description: "", quantity: "1", unit_price: "", discount_percent: "0", tax_percent: "" });

function QuoteEditor({
  open,
  quote,
  opportunityId,
  onClose,
  onSaved,
}: {
  open: boolean;
  quote: Quote | null;
  opportunityId: string | null;
  onClose: () => void;
  onSaved: (quote: Quote) => Promise<void>;
}) {
  const { tenant } = useTenantSession();
  const action = useAction();
  const [account, setAccount] = useState("");
  const [accountName, setAccountName] = useState<{ id: number; name: string } | null>(null);
  const [opportunity, setOpportunity] = useState("");
  const [contact, setContact] = useState("");
  const [priceList, setPriceList] = useState("");
  const [lines, setLines] = useState<Line[]>([emptyLine()]);
  const [products, setProducts] = useState<Product[]>([]);
  const [priceLists, setPriceLists] = useState<PriceList[]>([]);
  const [contacts, setContacts] = useState<Contact[]>([]);
  const [opportunities, setOpportunities] = useState<Opportunity[]>([]);
  const [defaultTax, setDefaultTax] = useState(0);
  const [credit, setCredit] = useState<Credit | null>(null);

  useEffect(() => {
    if (!open) return;
    action.clearError();
    Promise.all([
      requestApi<{ data: Product[] }>("/products?per_page=100"),
      requestApi<{ data: PriceList[] }>("/price-lists"),
      requestApi<{ data: { default_tax_percent: number } }>("/sales/settings"),
    ])
      .then(([productList, lists, settings]) => {
        setProducts(productList.data);
        setPriceLists(lists.data);
        setDefaultTax(settings.data.default_tax_percent);
      })
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudieron cargar los productos.")));

    // eslint-disable-next-line react-hooks/set-state-in-effect
    setAccount(quote?.account ? String(quote.account.id) : "");
    setAccountName(quote?.account ?? null);
    setOpportunity(quote?.opportunity ? String(quote.opportunity.id) : (opportunityId ?? ""));
    setContact(quote?.contact ? String(quote.contact.id) : "");
    setPriceList(quote?.price_list_id ? String(quote.price_list_id) : "");
    setLines(
      quote?.items?.length
        ? quote.items.map((item) => ({
            key: ++lineKey,
            product_id: item.product_id ? String(item.product_id) : "",
            description: item.description,
            quantity: String(item.quantity),
            unit_price: String(item.unit_price),
            discount_percent: String(item.discount_percent),
            tax_percent: String(item.tax_percent),
          }))
        : [emptyLine()],
    );
    if (!quote && opportunityId) {
      requestApi<{ data: Opportunity }>(`/sales/opportunities/${opportunityId}`)
        .then((result) => {
          if (result.data.account) {
            setAccount(String(result.data.account.id));
            setAccountName(result.data.account);
          }
          if (result.data.contact) setContact(String(result.data.contact.id));
        })
        .catch(() => undefined);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, quote, opportunityId]);

  useEffect(() => {
    if (!open || !account) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setContacts([]);
      setOpportunities([]);
      setCredit(null);
      return;
    }
    requestApi<{ data: Contact[] }>(`/accounts/${account}/contacts`).then((result) => setContacts(result.data)).catch(() => setContacts([]));
    requestApi<{ data: Opportunity[] }>(`/sales/opportunities?account_id=${account}&status=open`).then((result) => setOpportunities(result.data)).catch(() => setOpportunities([]));
    requestApi<{ data: Credit }>(`/accounts/${account}/credit`).then((result) => setCredit(result.data)).catch(() => setCredit(null));
  }, [open, account]);

  const productOptions = useMemo(() => [{ value: "", label: "Línea libre (sin producto)" }, ...products.map((product) => ({ value: String(product.id), label: product.name, hint: product.sku ?? "" }))], [products]);
  const number = (value: string, fallback = 0) => (value.trim() === "" || Number.isNaN(Number(value)) ? fallback : Number(value));
  const preview = lines.map((line) => ({ quantity: number(line.quantity), unit_price: number(line.unit_price), discount_percent: number(line.discount_percent), tax_percent: number(line.tax_percent, defaultTax) }));
  const totals = quoteTotals(preview);
  const missingPrices = lines.some((line) => line.product_id && line.unit_price.trim() === "");
  const update = (key: number, change: Partial<Line>) => setLines((current) => current.map((line) => (line.key === key ? { ...line, ...change } : line)));

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = {
      account_id: Number(account) || null,
      opportunity_id: Number(opportunity) || null,
      contact_id: Number(contact) || null,
      price_list_id: Number(priceList) || null,
      valid_until: String(form.get("valid_until") ?? "") || undefined,
      notes: String(form.get("notes") ?? "") || null,
      terms: String(form.get("terms") ?? "") || null,
      items: lines.map((line) => ({
        product_id: Number(line.product_id) || null,
        description: line.description.trim() || null,
        quantity: number(line.quantity),
        unit_price: line.unit_price.trim() === "" ? null : number(line.unit_price),
        discount_percent: number(line.discount_percent),
        tax_percent: line.tax_percent.trim() === "" ? null : number(line.tax_percent),
      })),
    };
    let saved: Quote | null = null;
    const ok = await action.run(
      async () => {
        saved = (await requestApi<{ data: Quote }>(quote ? `/sales/quotes/${quote.id}` : "/sales/quotes", { method: quote ? "PATCH" : "POST", body: JSON.stringify(body) })).data;
      },
      { success: quote ? "Cotización actualizada." : "Cotización creada." },
    );
    if (ok && saved) await onSaved(saved);
  }

  const lineError = (index: number) =>
    ["product_id", "quantity", "unit_price", "discount_percent", "tax_percent", "description"].map((field) => action.error?.field(`items.${index}.${field}`)).find(Boolean);

  return (
    <Modal open={open} onClose={onClose} busy={action.pending} size="lg" title={quote ? `Editar ${quote.number}` : "Nueva cotización"} description="Deja el precio vacío para usar el de la lista de precio (o el del conector).">
      {open && (
        <form className="space-y-5" onSubmit={submit}>
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="field">
              Cuenta
              <AccountSelect
                value={account}
                initial={accountName}
                onChange={(value, picked) => {
                  setAccount(value);
                  setAccountName(picked ? { id: picked.id, name: picked.name } : null);
                  setContact("");
                  setOpportunity("");
                }}
                disabled={quote !== null}
              />
              <FieldError message={action.error?.field("account_id")} />
            </div>
            <div className="field">
              Oportunidad
              <Select
                key={`${account}-${opportunities.length}`}
                options={[{ value: "", label: "Sin oportunidad" }, ...opportunities.map((item) => ({ value: String(item.id), label: item.name })), ...(quote?.opportunity && !opportunities.some((item) => item.id === quote.opportunity?.id) ? [{ value: String(quote.opportunity.id), label: quote.opportunity.name }] : [])]}
                value={opportunity}
                onChange={setOpportunity}
                disabled={!account}
              />
              <FieldError message={action.error?.field("opportunity_id")} />
            </div>
            <div className="field">
              Contacto
              <Select key={`${account}-c-${contacts.length}`} options={[{ value: "", label: "Sin contacto" }, ...contacts.map((item) => ({ value: String(item.id), label: `${item.first_name} ${item.last_name ?? ""}`.trim(), hint: item.email ?? "" }))]} value={contact} onChange={setContact} disabled={!account} />
              <FieldError message={action.error?.field("contact_id")} />
            </div>
            <div className="field">
              Lista de precio
              <Select options={[{ value: "", label: "Precio del conector / lista base" }, ...priceLists.map((item) => ({ value: String(item.id), label: item.name, hint: item.currency }))]} value={priceList} onChange={setPriceList} />
            </div>
            {quote && (
              <label className="field">
                Válida hasta
                <input className="input" type="date" name="valid_until" defaultValue={quote.valid_until ?? ""} />
              </label>
            )}
          </div>

          <CreditNotice credit={credit} total={totals.total} tenant={tenant} />

          <div>
            <div className="mb-2 hidden grid-cols-[1fr_5rem_7rem_4.5rem_4.5rem_7rem_2rem] gap-2 px-1 text-xs font-semibold tracking-wide text-muted uppercase lg:grid">
              <span>Producto</span>
              <span>Cant.</span>
              <span>Precio unit.</span>
              <span>Desc. %</span>
              <span>Imp. %</span>
              <span className="text-right">Total</span>
              <span />
            </div>
            <div className="space-y-3">
              {lines.map((line, index) => (
                <div key={line.key} className="rounded-xl border border-line p-3 lg:border-0 lg:p-0">
                  <div className="grid grid-cols-2 gap-2 lg:grid-cols-[1fr_5rem_7rem_4.5rem_4.5rem_7rem_2rem] lg:items-start">
                    <div className="col-span-2 space-y-1 lg:col-span-1">
                      <Select aria-label="Producto" options={productOptions} value={line.product_id} onChange={(value) => update(line.key, { product_id: value })} />
                      {!line.product_id && <input className="input" aria-label="Descripción" placeholder="Descripción" value={line.description} onChange={(event) => update(line.key, { description: event.target.value })} />}
                    </div>
                    <input className="input" aria-label="Cantidad" type="number" min={0} step="any" required value={line.quantity} onChange={(event) => update(line.key, { quantity: event.target.value })} />
                    <input className="input" aria-label="Precio unitario" type="number" min={0} step="any" placeholder={line.product_id ? "De la lista" : "0"} value={line.unit_price} onChange={(event) => update(line.key, { unit_price: event.target.value })} />
                    <input className="input" aria-label="Descuento %" type="number" min={0} max={100} step="any" value={line.discount_percent} onChange={(event) => update(line.key, { discount_percent: event.target.value })} />
                    <input className="input" aria-label="Impuesto %" type="number" min={0} max={100} step="any" placeholder={String(defaultTax)} value={line.tax_percent} onChange={(event) => update(line.key, { tax_percent: event.target.value })} />
                    <p className="self-center text-right text-sm font-semibold">{line.product_id && line.unit_price.trim() === "" ? "—" : formatMoney(quoteLineTotals(preview[index]).total, tenant)}</p>
                    <button type="button" className="btn-ghost self-center px-1 text-red-700" aria-label="Quitar línea" disabled={lines.length === 1} onClick={() => setLines((current) => current.filter((item) => item.key !== line.key))}>
                      <Trash2 className="size-4" />
                    </button>
                  </div>
                  <FieldError message={lineError(index)} />
                </div>
              ))}
            </div>
            <button type="button" className="btn-ghost mt-2" onClick={() => setLines((current) => [...current, emptyLine()])}>
              <Plus className="size-4" />
              Agregar línea
            </button>
            <FieldError message={action.error?.field("items")} />
          </div>

          <dl className="ml-auto grid max-w-xs grid-cols-2 gap-1 text-sm">
            <dt className="text-muted">Subtotal</dt>
            <dd className="text-right">{formatMoney(totals.subtotal, tenant)}</dd>
            <dt className="text-muted">Descuentos</dt>
            <dd className="text-right">−{formatMoney(totals.discount, tenant)}</dd>
            <dt className="text-muted">Impuestos</dt>
            <dd className="text-right">{formatMoney(totals.tax, tenant)}</dd>
            <dt className="font-semibold">Total{missingPrices ? " (sin precios de lista)" : ""}</dt>
            <dd className="text-right font-display text-lg font-semibold">{formatMoney(totals.total, tenant)}</dd>
          </dl>

          <div className="grid gap-4 sm:grid-cols-2">
            <label className="field">
              Notas para el cliente
              <textarea className="input min-h-20" name="notes" maxLength={5000} defaultValue={quote?.notes ?? ""} />
            </label>
            <label className="field">
              Condiciones
              <textarea className="input min-h-20" name="terms" maxLength={10000} defaultValue={quote?.terms ?? ""} placeholder="Si lo dejas vacío en una cotización nueva, se usan las de los ajustes." />
            </label>
          </div>

          <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
            <button type="button" className="btn-secondary" onClick={onClose} disabled={action.pending}>
              Cancelar
            </button>
            <ActionButton pending={action.pending} pendingLabel="Guardando…" disabled={!account}>
              {quote ? "Guardar" : "Crear cotización"}
            </ActionButton>
          </ModalActions>
        </form>
      )}
    </Modal>
  );
}

function CreditNotice({ credit, total, tenant }: { credit: Credit | null; total: number; tenant: RegionalSettings }) {
  if (!credit?.supported) return null;
  if (!credit.available || !credit.credit) return <Notice>{credit.message ?? "Sin condiciones de crédito para esta cuenta."}</Notice>;
  const terms = credit.credit;
  const exceeds = terms.blocked || (terms.available !== null && total > terms.available);
  return (
    <p className={`flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border px-4 py-3 text-sm ${exceeds ? "border-red-200 bg-red-50 text-red-800" : "border-emerald-200 bg-emerald-50 text-emerald-800"}`}>
      <CreditCard className="size-4" />
      {terms.blocked ? <strong>Crédito bloqueado en el ERP</strong> : <span>Crédito disponible: <strong>{terms.available === null ? "—" : formatMoney(terms.available, tenant)}</strong></span>}
      {terms.limit !== null && <span>Cupo {formatMoney(terms.limit, tenant)}</span>}
      {terms.term_days !== null && <span>Plazo {terms.term_days} días</span>}
      {terms.overdue ? <span>Vencido {formatMoney(terms.overdue, tenant)}</span> : null}
      {exceeds && !terms.blocked && <strong>La cotización supera el crédito disponible.</strong>}
    </p>
  );
}

function QuoteDetail({
  id,
  canManage,
  onClose,
  onEdit,
  onChanged,
  onOpen,
}: {
  id: number | null;
  canManage: boolean;
  onClose: () => void;
  onEdit: (quote: Quote) => void;
  onChanged: () => Promise<void>;
  onOpen: (id: number) => void;
}) {
  const { tenant } = useTenantSession();
  const [quote, setQuote] = useState<Quote | null>(null);
  const [mode, setMode] = useState<"view" | "send" | "reject">("view");
  const action = useAction();
  const pdfAction = useAction();

  useEffect(() => {
    if (id === null) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setQuote(null);
      return;
    }
    setMode("view");
    action.clearError();
    requestApi<{ data: Quote }>(`/sales/quotes/${id}`)
      .then((result) => setQuote(result.data))
      .catch((caught: unknown) => {
        toast.error(errorMessage(caught, "No se pudo abrir la cotización."));
        onClose();
      });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  async function run(path: string, body: object | null, success: string, after?: (result: Quote) => void) {
    let result: Quote | null = null;
    const ok = await action.run(
      async () => {
        result = (await requestApi<{ data: Quote }>(`/sales/quotes/${quote?.id}${path}`, { method: "POST", body: body ? JSON.stringify(body) : undefined })).data;
      },
      { success },
    );
    if (ok && result) {
      setMode("view");
      if (after) after(result);
      else setQuote(result);
      await onChanged();
    }
  }

  async function remove() {
    if (!quote) return;
    const ok = await action.run(() => requestApi(`/sales/quotes/${quote.id}`, { method: "DELETE" }), { success: "Cotización eliminada." });
    if (ok) {
      onClose();
      await onChanged();
    }
  }

  const open = quote !== null && ["draft", "sent"].includes(quote.status);

  return (
    <Modal
      open={id !== null}
      onClose={onClose}
      busy={action.pending}
      size="lg"
      title={quote ? `Cotización ${quote.number}` : "Cotización"}
      description={
        quote && (
          <span className="flex flex-wrap items-center gap-2">
            <StatusBadge tone={statusTone(quote.status)}>{labelOf(QUOTE_STATUSES, quote.status)}</StatusBadge>
            <span>{quote.account?.name}</span>
            {quote.opportunity && <span>· {quote.opportunity.name}</span>}
          </span>
        )
      }
    >
      {quote === null ? (
        <p className="text-sm text-muted">Cargando…</p>
      ) : mode === "send" ? (
        <form
          className="space-y-4"
          onSubmit={(event) => {
            event.preventDefault();
            const form = new FormData(event.currentTarget);
            void run("/send", { to: String(form.get("to") ?? "") || null, message: String(form.get("message") ?? "") || null }, "Cotización enviada.");
          }}
        >
          <label className="field">
            Enviar a
            <input className="input" type="email" name="to" defaultValue={quote.contact?.email ?? ""} placeholder="email@cliente.com" />
            <FieldError message={action.error?.field("to")} />
          </label>
          <label className="field">
            Mensaje
            <textarea className="input min-h-24" name="message" maxLength={5000} defaultValue={`Te enviamos la cotización ${quote.number}. La encuentras adjunta en PDF.`} />
          </label>
          <ModalActions error={action.error && !action.error.field("to") ? action.error.message : undefined}>
            <button type="button" className="btn-secondary" onClick={() => setMode("view")}>
              Volver
            </button>
            <ActionButton pending={action.pending} pendingLabel="Enviando…" icon={<Send className="size-4" />}>
              Enviar con PDF
            </ActionButton>
          </ModalActions>
        </form>
      ) : mode === "reject" ? (
        <form
          className="space-y-4"
          onSubmit={(event) => {
            event.preventDefault();
            void run("/reject", { reason: String(new FormData(event.currentTarget).get("reason") ?? "") }, "Cotización marcada como rechazada.");
          }}
        >
          <label className="field">
            ¿Por qué la rechazó el cliente?
            <input className="input" name="reason" required maxLength={255} placeholder="Ej. Precio, plazo de entrega" />
            <FieldError message={action.error?.field("reason")} />
          </label>
          <ModalActions>
            <button type="button" className="btn-secondary" onClick={() => setMode("view")}>
              Volver
            </button>
            <ActionButton className="btn-danger" pending={action.pending}>
              Marcar como rechazada
            </ActionButton>
          </ModalActions>
        </form>
      ) : (
        <div className="space-y-5">
          <div className="-mx-6 overflow-x-auto">
            <table className="table">
              <thead>
                <tr>
                  <th>Producto</th>
                  <th className="text-right">Cant.</th>
                  <th className="text-right">Precio</th>
                  <th className="text-right">Desc.</th>
                  <th className="text-right">Imp.</th>
                  <th className="text-right">Total</th>
                </tr>
              </thead>
              <tbody>
                {(quote.items ?? []).map((item: QuoteItem) => (
                  <tr key={item.id}>
                    <td>
                      {item.description}
                      {item.sku && <span className="block text-xs text-muted">{item.sku}</span>}
                    </td>
                    <td className="text-right">{item.quantity}</td>
                    <td className="text-right whitespace-nowrap">{formatMoney(item.unit_price, tenant)}</td>
                    <td className="text-right">{item.discount_percent ? `${item.discount_percent} %` : "—"}</td>
                    <td className="text-right">{item.tax_percent ? `${item.tax_percent} %` : "—"}</td>
                    <td className="text-right font-medium whitespace-nowrap">{formatMoney(item.total ?? 0, tenant)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <dl className="ml-auto grid max-w-xs grid-cols-2 gap-1 text-sm">
            <dt className="text-muted">Subtotal</dt>
            <dd className="text-right">{formatMoney(quote.subtotal, tenant)}</dd>
            <dt className="text-muted">Descuentos</dt>
            <dd className="text-right">−{formatMoney(quote.discount_total, tenant)}</dd>
            <dt className="text-muted">Impuestos</dt>
            <dd className="text-right">{formatMoney(quote.tax_total, tenant)}</dd>
            <dt className="font-semibold">Total</dt>
            <dd className="text-right font-display text-lg font-semibold">{formatMoney(quote.total, tenant)}</dd>
          </dl>
          <ul className="space-y-1 text-sm text-muted">
            <li>
              Emitida el {formatDate(`${quote.issued_on}T12:00:00Z`, tenant)}
              {quote.valid_until && `, válida hasta el ${formatDate(`${quote.valid_until}T12:00:00Z`, tenant)}`}
              {quote.created_by && ` · ${quote.created_by.name}`}
            </li>
            {quote.sent_at && <li>Enviada a {quote.sent_to} el {formatDateTime(quote.sent_at, tenant)}</li>}
            {quote.accepted_at && (
              <li className="text-emerald-800">
                Aceptada el {formatDateTime(quote.accepted_at, tenant)} · {quote.erp_reference ? `Pedido en el ERP: ${quote.erp_reference}` : quote.order_id ? `Pedido #${quote.order_id} creado en Órdenes` : ""}
              </li>
            )}
            {quote.rejected_at && <li className="text-red-800">Rechazada: {quote.rejection_reason}</li>}
          </ul>
          <ModalActions error={action.error?.message}>
            {canManage && quote.status === "draft" && (
              <ActionButton type="button" className="btn-danger sm:mr-auto" pending={false} icon={<Trash2 className="size-4" />} onClick={() => void remove()}>
                Eliminar
              </ActionButton>
            )}
            <ActionButton type="button" className="btn-secondary" pending={pdfAction.pending} icon={<FileDown className="size-4" />} onClick={() => void pdfAction.run(() => downloadApi(`/sales/quotes/${quote.id}/pdf`, `${quote.number}.pdf`), { fallback: "No se pudo descargar el PDF." })}>
              PDF
            </ActionButton>
            {canManage && (
              <ActionButton type="button" className="btn-secondary" pending={false} icon={<Copy className="size-4" />} onClick={() => void run("/duplicate", null, "Cotización duplicada como borrador.", (copy) => onOpen(copy.id))}>
                Duplicar
              </ActionButton>
            )}
            {canManage && quote.status === "draft" && (
              <button type="button" className="btn-secondary" onClick={() => onEdit(quote)}>
                <Pencil className="size-4" />
                Editar
              </button>
            )}
            {canManage && open && (
              <>
                <button type="button" className="btn-secondary" onClick={() => setMode("reject")}>
                  <X className="size-4" />
                  Rechazada
                </button>
                <button type="button" className="btn-secondary" onClick={() => (action.clearError(), setMode("send"))}>
                  <Send className="size-4" />
                  Enviar
                </button>
                <ActionButton type="button" pending={action.pending} pendingLabel="Procesando…" icon={<Check className="size-4" />} onClick={() => void run("/accept", null, "Cotización aceptada: pedido creado.")}>
                  Aceptada
                </ActionButton>
              </>
            )}
          </ModalActions>
        </div>
      )}
    </Modal>
  );
}
