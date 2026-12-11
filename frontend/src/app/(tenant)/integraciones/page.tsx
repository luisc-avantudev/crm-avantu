"use client";

import { Activity, Ban, Copy, KeyRound, Loader2, Pencil, Plug, Plus, RotateCcw, Send, Trash2, Webhook } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { apiBaseUrl, errorMessage, requestApi } from "@/lib/api/client";
import { formatDateTime } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type Connector = {
  provider: "snapshot" | "http" | "esuite";
  status: "active" | "disabled";
  endpoint: string | null;
  token_configured: boolean;
  base_url: string | null;
  esuite_credentials_configured: boolean;
  price_list_id: number | null;
  warehouse_id: number | null;
  invoice_start_id: number | null;
  last_invoice_id: number | null;
  product_key: "sku" | "external_id";
  per_store: boolean;
  supports_reservations: boolean;
  supports_orders: boolean;
  supports_credit: boolean;
  last_synced_at: string | null;
  last_error: string | null;
};
type Run = {
  id: number;
  operation: string;
  source: string | null;
  started_at: string;
  finished_at: string | null;
  read: number;
  updated: number;
  created: number;
  failed: number;
  errors: { message?: string }[];
};

/** A run with no end time that started recently is still working (older ones were cut off). */
function isRunning(run: Run): boolean {
  return run.finished_at === null && Date.now() - new Date(run.started_at).getTime() < 35 * 60 * 1000;
}
type ApiKey = { id: number; name: string; prefix: string; abilities: string[]; last_used_at: string | null; expires_at: string | null; revoked_at: string | null; created_at: string };
type Endpoint = { id: number; url: string; description: string | null; events: string[]; is_active: boolean; consecutive_failures: number; last_delivery_at: string | null };
type Delivery = { id: number; event: string; status: string; attempts: number; response_status: number | null; error: string | null; created_at: string };
type EventOption = { key: string; label: string };

const OPERATIONS: Record<string, string> = {
  inventory_sync: "Carga de inventario",
  stock_check: "Revisión de agotados",
  esuite_products: "eSuite: productos",
  esuite_customers: "eSuite: clientes",
  esuite_invoices: "eSuite: facturas",
};
const PROVIDER_LABEL: Record<Connector["provider"], string> = { snapshot: "Inventario cargado al CRM", http: "Conector en vivo (HTTP)", esuite: "eSuite (lectura directa)" };

function optionalNumber(value: FormDataEntryValue | null): number | null {
  const text = String(value ?? "").trim();
  return text === "" ? null : Number(text);
}
const DELIVERY_TONE: Record<string, string> = { delivered: "bg-emerald-50 text-emerald-700", failed: "bg-red-50 text-red-700", pending: "bg-canvas text-muted" };
const DELIVERY_LABEL: Record<string, string> = { delivered: "Entregado", failed: "Fallido", pending: "Pendiente" };

export default function IntegrationsPage() {
  return (
    <RequirePermission permission="settings.manage">
      <Integrations />
    </RequirePermission>
  );
}

function Integrations() {
  const { tenant } = useTenantSession();
  const [connector, setConnector] = useState<Connector | null>(null);
  const [runs, setRuns] = useState<Run[]>([]);
  const [keys, setKeys] = useState<ApiKey[] | null>(null);
  const [endpoints, setEndpoints] = useState<Endpoint[] | null>(null);
  const [events, setEvents] = useState<EventOption[]>([]);
  const [connectorOpen, setConnectorOpen] = useState(false);
  const [provider, setProvider] = useState<string>("snapshot");
  const [testResult, setTestResult] = useState<string | null>(null);
  const [keyOpen, setKeyOpen] = useState(false);
  const [plainKey, setPlainKey] = useState<string | null>(null);
  const [endpoint, setEndpoint] = useState<Endpoint | "new" | null>(null);
  const [secret, setSecret] = useState<string | null>(null);
  const [deliveries, setDeliveries] = useState<{ endpoint: Endpoint; items: Delivery[] } | null>(null);
  const connectorAction = useAction();
  const keyAction = useAction();
  const endpointAction = useAction();
  const rowAction = useAction();

  const load = useCallback(async () => {
    try {
      const [connectorResult, runList, keyList, endpointList] = await Promise.all([
        requestApi<{ data: Connector }>("/integrations/connector"),
        requestApi<{ data: Run[] }>("/integrations/runs"),
        requestApi<{ data: ApiKey[] }>("/api-keys"),
        requestApi<{ data: Endpoint[]; events: EventOption[] }>("/webhook-endpoints"),
      ]);
      setConnector(connectorResult.data);
      setRuns(runList.data);
      setKeys(keyList.data);
      setEndpoints(endpointList.data);
      setEvents(endpointList.events);
    } catch (caught) {
      setKeys([]);
      setEndpoints([]);
      toast.error(errorMessage(caught, "No se pudieron cargar las integraciones."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  // While a sync is working (or just queued), refresh the table every few seconds.
  const [watchUntil, setWatchUntil] = useState(0);
  const working = runs.some(isRunning);
  useEffect(() => {
    if (!working && Date.now() > watchUntil) return;
    const timer = setInterval(() => {
      requestApi<{ data: Run[] }>("/integrations/runs")
        .then((result) => setRuns(result.data))
        .catch(() => undefined);
      if (Date.now() > watchUntil) setWatchUntil(0);
    }, 3000);
    return () => clearInterval(timer);
  }, [working, watchUntil]);

  function openConnector() {
    connectorAction.clearError();
    setTestResult(null);
    setProvider(connector?.provider ?? "snapshot");
    setConnectorOpen(true);
  }

  async function saveConnector(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = {
      provider,
      status: form.get("active") === "on" ? "active" : "disabled",
      endpoint: provider === "http" ? String(form.get("endpoint") ?? "") || null : null,
      token: String(form.get("token") ?? "") || null,
      base_url: provider === "esuite" ? String(form.get("base_url") ?? "") || null : null,
      api_key: String(form.get("api_key") ?? "") || null,
      username: String(form.get("username") ?? "") || null,
      password: String(form.get("password") ?? "") || null,
      price_list_id: provider === "esuite" ? optionalNumber(form.get("price_list_id")) : null,
      warehouse_id: provider === "esuite" ? optionalNumber(form.get("warehouse_id")) : null,
      invoice_start_id: provider === "esuite" ? optionalNumber(form.get("invoice_start_id")) : null,
      product_key: provider === "esuite" ? "external_id" : String(form.get("product_key")),
      per_store: form.get("per_store") === "on",
      supports_reservations: form.get("supports_reservations") === "on",
      supports_orders: form.get("supports_orders") === "on",
      supports_credit: form.get("supports_credit") === "on",
    };
    const ok = await connectorAction.run(async () => setConnector((await requestApi<{ data: Connector }>("/integrations/connector", { method: "PUT", body: JSON.stringify(body) })).data), {
      success: "Conector guardado.",
    });
    if (ok) setConnectorOpen(false);
  }

  async function syncEsuite() {
    setWatchUntil(Date.now() + 60_000);
    await rowAction.run(() => requestApi("/integrations/esuite/sync", { method: "POST", body: JSON.stringify({}) }), {
      success: "Sincronización con eSuite en curso. Verás el resultado en Sincronizaciones recientes.",
    });
  }

  async function testConnector(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const key = String(new FormData(event.currentTarget).get("key") ?? "");
    await rowAction.run(async () => {
      const result = (await requestApi<{ data: { ok: boolean; message?: string; found?: boolean; quantity?: number | null; price?: number | null; promotion?: string | null } }>("/integrations/connector/test", { method: "POST", body: JSON.stringify({ key }) })).data;
      setTestResult(
        !result.ok
          ? `Sin respuesta: ${result.message}`
          : !result.found
            ? `El conector respondió, pero no conoce el producto ${key}.`
            : `Stock: ${result.quantity}${result.price != null ? ` · Precio: ${result.price}` : ""}${result.promotion ? ` · ${result.promotion}` : ""}`,
      );
    });
  }

  async function createKey(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = {
      name: String(form.get("name") ?? ""),
      abilities: [String(form.get("ability"))],
      expires_at: String(form.get("expires_at") ?? "") || null,
    };
    await keyAction.run(async () => {
      const result = await requestApi<{ plain_key: string }>("/api-keys", { method: "POST", body: JSON.stringify(body) });
      setPlainKey(result.plain_key);
      await load();
    });
  }

  async function revokeKey(key: ApiKey) {
    const ok = await rowAction.run(() => requestApi(`/api-keys/${key.id}`, { method: "DELETE" }), { success: "Clave revocada." });
    if (ok) await load();
  }

  async function saveEndpoint(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const chosen = form.getAll("events").map(String);
    const body = { url: String(form.get("url") ?? ""), description: String(form.get("description") ?? "") || null, events: chosen.includes("*") ? ["*"] : chosen };
    const editing = endpoint !== "new" && endpoint !== null;
    await endpointAction.run(async () => {
      const result = await requestApi<{ secret?: string }>(editing ? `/webhook-endpoints/${endpoint.id}` : "/webhook-endpoints", { method: editing ? "PATCH" : "POST", body: JSON.stringify(body) });
      if (result.secret) {
        setSecret(result.secret);
      } else {
        setEndpoint(null);
        toast.success("Destino actualizado.");
      }
      await load();
    });
  }

  async function endpointRow(item: Endpoint, path: string, success: string, method = "POST", body?: object) {
    const ok = await rowAction.run(() => requestApi(`/webhook-endpoints/${item.id}${path}`, { method, body: body ? JSON.stringify(body) : undefined }), { success });
    if (ok) await load();
  }

  async function rotate(item: Endpoint) {
    await rowAction.run(async () => {
      const result = await requestApi<{ data: { secret: string } }>(`/webhook-endpoints/${item.id}/rotate-secret`, { method: "POST" });
      setEndpoint(item);
      setSecret(result.data.secret);
    });
  }

  async function showDeliveries(item: Endpoint) {
    await rowAction.run(async () => setDeliveries({ endpoint: item, items: (await requestApi<{ data: Delivery[] }>(`/webhook-endpoints/${item.id}/deliveries`)).data }));
  }

  async function retryDelivery(item: Delivery) {
    if (!deliveries) return;
    const ok = await rowAction.run(() => requestApi(`/webhook-deliveries/${item.id}/retry`, { method: "POST" }), { success: "Entrega reintentada." });
    if (ok) await showDeliveries(deliveries.endpoint);
  }

  function copy(text: string) {
    void navigator.clipboard?.writeText(text).then(() => toast.success("Copiado."));
  }

  const eventLabel = (key: string) => (key === "*" ? "Todos los eventos" : (events.find((item) => item.key === key)?.label ?? key));
  const editingEndpoint = endpoint !== "new" && endpoint !== null ? endpoint : null;

  return (
    <div className="space-y-6">
      <PageHeader title="Integraciones y API" description="De dónde salen el stock y los precios, las claves de la API pública y los webhooks que avisan a tus sistemas." />

      <Panel
        title="Conector de inventario y precios"
        description="El CRM no reemplaza al ERP: consulta el stock, los precios y las reservas en el sistema de origen."
        actions={
          <div className="flex gap-2">
            {connector?.provider === "esuite" && connector.status === "active" && (
              <button type="button" className="btn-secondary" onClick={() => void syncEsuite()} disabled={rowAction.pending}>
                <RotateCcw className="size-4" />
                Sincronizar ahora
              </button>
            )}
            <button type="button" className="btn-secondary" onClick={openConnector} disabled={!connector}>
              <Plug className="size-4" />
              Configurar
            </button>
          </div>
        }
      >
        {connector === null ? (
          <p className="text-sm text-muted">Cargando…</p>
        ) : (
          <div className="space-y-3">
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
              <p className="text-sm">
                <span className="text-muted">Tipo</span>
                <br />
                {PROVIDER_LABEL[connector.provider]}
                {connector.status === "disabled" && <span className="ml-2 rounded-full bg-canvas px-2 py-0.5 text-xs text-muted">Apagado</span>}
              </p>
              <p className="text-sm">
                <span className="text-muted">Productos por</span>
                <br />
                {connector.product_key === "sku" ? "SKU" : "ID externo"}
                {connector.per_store ? " · por tienda" : ""}
              </p>
              <p className="text-sm">
                <span className="text-muted">Reservas</span>
                <br />
                {connector.supports_reservations ? "Permitidas por el sistema de origen" : "No disponibles"}
              </p>
              <p className="text-sm">
                <span className="text-muted">Ventas B2B</span>
                <br />
                {[connector.supports_orders && "Recibe pedidos", connector.supports_credit && "Informa crédito"].filter(Boolean).join(" · ") || "Sin pedidos ni crédito"}
              </p>
            </div>
            {connector.last_error && <Notice tone="error">Último error: {connector.last_error}</Notice>}
            {connector.provider === "esuite" && (
              <p className="text-sm text-muted">
                El CRM lee de eSuite cada hora el catálogo y las facturas nuevas, y cada noche los clientes. Solo consulta, nunca escribe en eSuite.
                {connector.last_invoice_id != null && ` Última factura leída: id ${connector.last_invoice_id}.`}
                {connector.last_synced_at && ` Última sincronización completa: ${formatDateTime(connector.last_synced_at, tenant)}.`}
              </p>
            )}
            {connector.provider === "snapshot" && (
              <p className="text-sm text-muted">
                El sistema de origen envía el stock a <code className="rounded bg-canvas px-1 text-xs">{apiBaseUrl()}/v1/inventory/sync</code> con una clave de API de escritura. Los precios salen de las listas de precios del catálogo.
              </p>
            )}
          </div>
        )}
      </Panel>

      <Panel title="Sincronizaciones recientes" description="Cargas de inventario, lecturas de eSuite y revisiones de agotados." bodyClassName="p-0">
        {runs.length === 0 ? (
          <p className="p-6 text-sm text-muted">Aún no hay sincronizaciones.</p>
        ) : (
          <div className="table-scroll-capped">
            <table className="table">
              <thead>
                <tr>
                  <th>Operación</th>
                  <th>Fecha</th>
                  <th>Leídos</th>
                  <th>Actualizados</th>
                  <th>Fallidos</th>
                </tr>
              </thead>
              <tbody>
                {runs.map((run) => (
                  <tr key={run.id} className={isRunning(run) ? "row-running" : undefined}>
                    <td>
                      {OPERATIONS[run.operation] ?? run.operation}
                      {run.source && <span className="block text-xs text-muted">{run.source}</span>}
                      {!isRunning(run) && run.errors?.[0]?.message && <span className="block max-w-xs text-xs text-red-700">{run.errors[0].message}</span>}
                    </td>
                    <td className="whitespace-nowrap text-muted">{formatDateTime(run.started_at, tenant)}</td>
                    <td>
                      {run.read}
                      {isRunning(run) && (
                        <span className="ml-2 inline-flex items-center gap-1 rounded-full bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-700">
                          <Loader2 className="size-3 animate-spin" />
                          En curso…
                        </span>
                      )}
                    </td>
                    <td>{run.updated + run.created}</td>
                    <td className={run.failed ? "font-semibold text-red-700" : undefined}>{run.failed}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Panel>

      <Panel
        title="Claves de la API pública"
        description="Para que el ERP, el POS, la tienda o un BI lean y envíen datos a /api/v1 sin usar una cuenta de usuario."
        bodyClassName="p-0"
        actions={
          <button type="button" className="btn-secondary" onClick={() => (keyAction.clearError(), setPlainKey(null), setKeyOpen(true))}>
            <Plus className="size-4" />
            Nueva clave
          </button>
        }
      >
        {keys === null ? (
          <p className="p-6 text-sm text-muted">Cargando…</p>
        ) : keys.length === 0 ? (
          <div className="p-6">
            <EmptyState icon={<KeyRound className="size-5" />} title="Aún no hay claves">
              Crea una clave de escritura para que el sistema de origen envíe ventas, productos e inventario.
            </EmptyState>
          </div>
        ) : (
          <ul className="divide-y divide-line">
            {keys.map((key) => (
              <li key={key.id} className="flex flex-col gap-2 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0">
                  <p className="font-semibold text-ink">
                    {key.name} <code className="ml-1 text-xs font-normal text-muted">{key.prefix}</code>
                    {key.revoked_at && <span className="ml-2 rounded-full bg-red-50 px-2 py-0.5 text-xs text-red-700">Revocada</span>}
                  </p>
                  <p className="mt-0.5 text-sm text-muted">
                    {[
                      key.abilities.includes("write") ? "Lectura y escritura" : "Solo lectura",
                      key.last_used_at ? `Último uso ${formatDateTime(key.last_used_at, tenant)}` : "Sin uso",
                      key.expires_at ? `Vence ${formatDateTime(key.expires_at, tenant)}` : null,
                    ]
                      .filter(Boolean)
                      .join(" · ")}
                  </p>
                </div>
                {!key.revoked_at && (
                  <button type="button" className="btn-secondary shrink-0" disabled={rowAction.pending} onClick={() => void revokeKey(key)}>
                    <Ban className="size-4" />
                    Revocar
                  </button>
                )}
              </li>
            ))}
          </ul>
        )}
      </Panel>

      <Panel
        title="Webhooks salientes"
        description="El CRM avisa a tus sistemas cuando pasa algo, con una firma que pueden verificar."
        bodyClassName="p-0"
        actions={
          <button type="button" className="btn-secondary" onClick={() => (endpointAction.clearError(), setSecret(null), setEndpoint("new"))}>
            <Plus className="size-4" />
            Nuevo destino
          </button>
        }
      >
        {endpoints === null ? (
          <p className="p-6 text-sm text-muted">Cargando…</p>
        ) : endpoints.length === 0 ? (
          <div className="p-6">
            <EmptyState icon={<Webhook className="size-5" />} title="Aún no hay destinos">
              Agrega la URL https de tu sistema y elige los eventos que quiere recibir.
            </EmptyState>
          </div>
        ) : (
          <ul className="divide-y divide-line">
            {endpoints.map((item) => (
              <li key={item.id} className="flex flex-col gap-2 px-6 py-4 lg:flex-row lg:items-center lg:justify-between">
                <div className="min-w-0">
                  <p className="break-all font-semibold text-ink">
                    {item.url}
                    {!item.is_active && <span className="ml-2 rounded-full bg-canvas px-2 py-0.5 text-xs text-muted">Apagado</span>}
                  </p>
                  <p className="mt-0.5 text-sm text-muted">
                    {[item.description, item.events.map(eventLabel).join(", "), item.consecutive_failures ? `${item.consecutive_failures} fallos seguidos` : null].filter(Boolean).join(" · ")}
                  </p>
                </div>
                <div className="flex shrink-0 flex-wrap gap-2">
                  <button type="button" className="btn-secondary" disabled={rowAction.pending || !item.is_active} onClick={() => void endpointRow(item, "/test", "Prueba enviada.")}>
                    <Send className="size-4" />
                    Probar
                  </button>
                  <button type="button" className="btn-secondary" disabled={rowAction.pending} onClick={() => void showDeliveries(item)}>
                    <Activity className="size-4" />
                    Entregas
                  </button>
                  <button type="button" className="btn-secondary" onClick={() => (endpointAction.clearError(), setSecret(null), setEndpoint(item))}>
                    <Pencil className="size-4" />
                    Editar
                  </button>
                  <button type="button" className="btn-secondary" disabled={rowAction.pending} onClick={() => void endpointRow(item, "", item.is_active ? "Destino apagado." : "Destino encendido.", "PATCH", { is_active: !item.is_active })}>
                    {item.is_active ? "Apagar" : "Encender"}
                  </button>
                  <button type="button" className="btn-secondary" disabled={rowAction.pending} onClick={() => void rotate(item)}>
                    <KeyRound className="size-4" />
                    Nuevo secreto
                  </button>
                  <button type="button" className="btn-secondary px-2.5" disabled={rowAction.pending} onClick={() => void endpointRow(item, "", "Destino eliminado.", "DELETE")} aria-label="Eliminar destino">
                    <Trash2 className="size-4" />
                  </button>
                </div>
              </li>
            ))}
          </ul>
        )}
      </Panel>

      <Modal open={connectorOpen} onClose={() => setConnectorOpen(false)} busy={connectorAction.pending} size="lg" title="Conector de inventario y precios">
        {connector && (
          <div className="space-y-5">
            <form className="space-y-4" onSubmit={saveConnector}>
              <div className="grid gap-4 sm:grid-cols-2">
                <label className="field sm:col-span-2">
                  Tipo de conector
                  <Select
                    options={[
                      { value: "snapshot", label: "Inventario cargado al CRM (el ERP lo envía por la API)" },
                      { value: "http", label: "Conector en vivo (el CRM consulta un servicio HTTP)" },
                      { value: "esuite", label: "eSuite (el CRM lee productos, clientes, facturas, stock y precios)" },
                    ]}
                    value={provider}
                    onChange={setProvider}
                  />
                </label>
                {provider === "http" && (
                  <>
                    <label className="field sm:col-span-2">
                      URL del servicio (https)
                      <input className="input" type="url" name="endpoint" required defaultValue={connector.endpoint ?? ""} placeholder="https://" />
                      <FieldError message={connectorAction.error?.field("endpoint")} />
                    </label>
                    <label className="field sm:col-span-2">
                      Token
                      <input className="input" type="password" name="token" autoComplete="off" placeholder={connector.token_configured ? "Guardado. Déjalo vacío para conservarlo." : ""} />
                    </label>
                  </>
                )}
                {provider === "esuite" && (
                  <>
                    <label className="field sm:col-span-2">
                      URL de la API de eSuite
                      <input className="input" type="url" name="base_url" required defaultValue={connector.base_url ?? ""} placeholder="https://" />
                      <FieldError message={connectorAction.error?.field("base_url")} />
                    </label>
                    <label className="field sm:col-span-2">
                      API key
                      <input className="input" type="password" name="api_key" autoComplete="off" placeholder={connector.esuite_credentials_configured ? "Guardada. Déjala vacía para conservarla." : ""} />
                      <FieldError message={connectorAction.error?.field("api_key")} />
                    </label>
                    <label className="field">
                      Usuario
                      <input className="input" type="text" name="username" autoComplete="off" placeholder={connector.esuite_credentials_configured ? "Guardado. Déjalo vacío para conservarlo." : ""} />
                    </label>
                    <label className="field">
                      Contraseña
                      <input className="input" type="password" name="password" autoComplete="new-password" placeholder={connector.esuite_credentials_configured ? "Guardada. Déjala vacía para conservarla." : ""} />
                    </label>
                    <label className="field">
                      Lista de precios (id en eSuite, opcional)
                      <input className="input" type="number" min={1} name="price_list_id" defaultValue={connector.price_list_id ?? ""} />
                      <FieldError message={connectorAction.error?.field("price_list_id")} />
                    </label>
                    <label className="field">
                      Bodega para el stock (id en eSuite, opcional)
                      <input className="input" type="number" min={1} name="warehouse_id" defaultValue={connector.warehouse_id ?? ""} />
                      <FieldError message={connectorAction.error?.field("warehouse_id")} />
                    </label>
                    <label className="field sm:col-span-2">
                      Leer facturas desde el id (solo la primera vez)
                      <input className="input" type="number" min={1} name="invoice_start_id" defaultValue={connector.invoice_start_id ?? ""} placeholder="1" />
                      <FieldError message={connectorAction.error?.field("invoice_start_id")} />
                    </label>
                  </>
                )}
                <label className={provider === "esuite" ? "hidden" : "field"}>
                  El sistema identifica los productos por
                  <Select
                    name="product_key"
                    options={[
                      { value: "sku", label: "SKU" },
                      { value: "external_id", label: "ID externo" },
                    ]}
                    defaultValue={connector.product_key}
                  />
                </label>
                <div className="space-y-2 pt-6">
                  <label className="flex items-center gap-2 text-sm font-medium">
                    <input type="checkbox" name="active" defaultChecked={connector.status === "active"} /> Conector encendido
                  </label>
                  <label className="flex items-center gap-2 text-sm font-medium">
                    <input type="checkbox" name="per_store" defaultChecked={connector.per_store} /> Stock por tienda (la de la última compra)
                  </label>
                  {provider === "http" && (
                    <label className="flex items-center gap-2 text-sm font-medium">
                      <input type="checkbox" name="supports_reservations" defaultChecked={connector.supports_reservations} /> El sistema permite reservas
                    </label>
                  )}
                  {provider === "http" && (
                    <label className="flex items-center gap-2 text-sm font-medium">
                      <input type="checkbox" name="supports_orders" defaultChecked={connector.supports_orders} /> Recibe pedidos de cotizaciones aceptadas (B2B)
                    </label>
                  )}
                  {provider === "http" && (
                    <label className="flex items-center gap-2 text-sm font-medium">
                      <input type="checkbox" name="supports_credit" defaultChecked={connector.supports_credit} /> Informa condiciones de crédito (B2B)
                    </label>
                  )}
                </div>
              </div>
              <ModalActions error={connectorAction.error && !Object.keys(connectorAction.error.errors).length ? connectorAction.error.message : undefined}>
                <button type="button" className="btn-secondary" onClick={() => setConnectorOpen(false)} disabled={connectorAction.pending}>
                  Cancelar
                </button>
                <ActionButton pending={connectorAction.pending} pendingLabel="Guardando…">
                  Guardar
                </ActionButton>
              </ModalActions>
            </form>
            <form className="space-y-2 rounded-lg border border-line p-4" onSubmit={testConnector}>
              <p className="text-sm font-medium text-ink">Probar el conector guardado</p>
              <div className="flex gap-2">
                <input className="input flex-1" name="key" required maxLength={160} placeholder="Código de un producto" aria-label="Código de producto" />
                <ActionButton className="btn-secondary" pending={rowAction.pending} pendingLabel="Consultando…">
                  Consultar
                </ActionButton>
              </div>
              {testResult && <p className="text-sm text-muted">{testResult}</p>}
            </form>
          </div>
        )}
      </Modal>

      <Modal open={keyOpen} onClose={() => setKeyOpen(false)} busy={keyAction.pending} title="Nueva clave de API">
        {plainKey ? (
          <div className="space-y-4">
            <Notice tone="success">Copia la clave ahora: no se vuelve a mostrar.</Notice>
            <code className="block break-all rounded bg-canvas px-3 py-2 text-xs">{plainKey}</code>
            <p className="text-sm text-muted">
              Envíala en cada llamada como <code className="text-xs">Authorization: Bearer …</code> a <code className="text-xs">{apiBaseUrl()}/v1</code>.
            </p>
            <ModalActions>
              <button type="button" className="btn-secondary" onClick={() => copy(plainKey)}>
                <Copy className="size-4" />
                Copiar
              </button>
              <button type="button" className="btn-primary" onClick={() => setKeyOpen(false)}>
                Listo
              </button>
            </ModalActions>
          </div>
        ) : (
          <form className="grid gap-4 sm:grid-cols-2" onSubmit={createKey}>
            <label className="field sm:col-span-2">
              Nombre
              <input className="input" name="name" required maxLength={120} placeholder="eSuite producción" />
              <FieldError message={keyAction.error?.field("name")} />
            </label>
            <label className="field">
              Permiso
              <Select
                name="ability"
                options={[
                  { value: "write", label: "Lectura y escritura" },
                  { value: "read", label: "Solo lectura" },
                ]}
                defaultValue="write"
              />
            </label>
            <label className="field">
              Vence (opcional)
              <input className="input" type="date" name="expires_at" />
              <FieldError message={keyAction.error?.field("expires_at")} />
            </label>
            <div className="sm:col-span-2">
              <ModalActions error={keyAction.error && !Object.keys(keyAction.error.errors).length ? keyAction.error.message : undefined}>
                <button type="button" className="btn-secondary" onClick={() => setKeyOpen(false)} disabled={keyAction.pending}>
                  Cancelar
                </button>
                <ActionButton pending={keyAction.pending} pendingLabel="Creando…">
                  Crear clave
                </ActionButton>
              </ModalActions>
            </div>
          </form>
        )}
      </Modal>

      <Modal open={endpoint !== null} onClose={() => setEndpoint(null)} busy={endpointAction.pending} size="lg" title={editingEndpoint ? "Destino de webhooks" : "Nuevo destino de webhooks"}>
        {secret ? (
          <div className="space-y-4">
            <Notice tone="success">Copia este secreto en tu sistema, no se vuelve a mostrar.</Notice>
            <code className="block break-all rounded bg-canvas px-3 py-2 text-xs">{secret}</code>
            <p className="text-sm text-muted">
              Cada envío trae <code className="text-xs">X-Webhook-Signature: sha256=HMAC(timestamp + &quot;.&quot; + cuerpo)</code> con este secreto y el encabezado <code className="text-xs">X-Webhook-Timestamp</code>.
            </p>
            <ModalActions>
              <button type="button" className="btn-secondary" onClick={() => copy(secret)}>
                <Copy className="size-4" />
                Copiar
              </button>
              <button type="button" className="btn-primary" onClick={() => (setEndpoint(null), setSecret(null))}>
                Listo
              </button>
            </ModalActions>
          </div>
        ) : (
          endpoint !== null && (
            <form key={editingEndpoint?.id ?? "new"} className="space-y-4" onSubmit={saveEndpoint}>
              <label className="field">
                URL (https)
                <input className="input" type="url" name="url" required maxLength={2048} defaultValue={editingEndpoint?.url ?? ""} placeholder="https://" />
                <FieldError message={endpointAction.error?.field("url")} />
              </label>
              <label className="field">
                Descripción
                <input className="input" name="description" maxLength={255} defaultValue={editingEndpoint?.description ?? ""} />
              </label>
              <fieldset className="grid gap-2 rounded-lg border border-line p-4 sm:grid-cols-2">
                <legend className="px-1 text-sm font-medium text-ink">Eventos</legend>
                {[{ key: "*", label: "Todos los eventos" }, ...events].map((item) => (
                  <label key={item.key} className="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="events" value={item.key} defaultChecked={editingEndpoint ? editingEndpoint.events.includes(item.key) : item.key === "*"} />
                    {item.label}
                  </label>
                ))}
                <div className="sm:col-span-2">
                  <FieldError message={endpointAction.error?.field("events")} />
                </div>
              </fieldset>
              <ModalActions error={endpointAction.error && !Object.keys(endpointAction.error.errors).length ? endpointAction.error.message : undefined}>
                <button type="button" className="btn-secondary" onClick={() => setEndpoint(null)} disabled={endpointAction.pending}>
                  Cancelar
                </button>
                <ActionButton pending={endpointAction.pending} pendingLabel="Guardando…">
                  Guardar
                </ActionButton>
              </ModalActions>
            </form>
          )
        )}
      </Modal>

      <Modal open={deliveries !== null} onClose={() => setDeliveries(null)} size="lg" title="Entregas recientes" description={deliveries?.endpoint.url}>
        {deliveries &&
          (deliveries.items.length === 0 ? (
            <p className="text-sm text-muted">Aún no hay entregas.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="table">
                <thead>
                  <tr>
                    <th>Evento</th>
                    <th>Fecha</th>
                    <th>Estado</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {deliveries.items.map((item) => (
                    <tr key={item.id}>
                      <td>{item.event === "ping" ? "Prueba" : eventLabel(item.event)}</td>
                      <td className="whitespace-nowrap text-muted">{formatDateTime(item.created_at, tenant)}</td>
                      <td>
                        <span className={`rounded-full px-2 py-0.5 text-xs ${DELIVERY_TONE[item.status] ?? "bg-canvas text-muted"}`}>{DELIVERY_LABEL[item.status] ?? item.status}</span>
                        <span className="mt-1 block text-xs text-muted">
                          {item.attempts} {item.attempts === 1 ? "intento" : "intentos"}
                          {item.error ? ` · ${item.error}` : ""}
                        </span>
                      </td>
                      <td className="text-right">
                        {item.status === "failed" && deliveries.endpoint.is_active && (
                          <button type="button" className="btn-secondary" disabled={rowAction.pending} onClick={() => void retryDelivery(item)}>
                            <RotateCcw className="size-4" />
                            Reintentar
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))}
      </Modal>
    </div>
  );
}
