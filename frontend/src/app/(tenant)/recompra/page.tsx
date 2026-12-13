"use client";

import { PackageX, Pencil, Plus, RefreshCw, Settings2, Shuffle, Trash2 } from "lucide-react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { type FormEvent, Suspense, useCallback, useEffect, useMemo, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { Tabs } from "@/components/ui/Tabs";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate, formatNumber } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type Settings = {
  stock_check: boolean;
  out_of_stock_action: "substitute" | "postpone";
  postpone_days: number;
  max_postpone_days: number;
  low_stock_threshold: number;
  demand_horizon_days: number;
  cart_url: string | null;
  item_format: string;
  item_separator: string;
  store_url: string | null;
  link_days: number;
  price_list_key: string | null;
  delivery_conditions: string | null;
  delivery_by_zone: Record<string, string>;
  alert_emails: string[];
  connector: string;
  reservations_supported: boolean;
};
type Alert = {
  id: number;
  product: {
    id: number;
    name: string;
    sku: string | null;
    brand: string | null;
    presentation: string | null;
    substitute_group: string | null;
  };
  quantity: number | null;
  demand_accounts: number;
  demand_units: number;
  horizon_days: number;
  opened_at: string;
};
type Named = { id: number; name: string };
type Rule = {
  id: number;
  name: string;
  if_product: Named | null;
  if_category: string | null;
  suggest_product: Named | null;
  suggest_category: string | null;
  conditions: { within_days?: number; min_days_since?: number; segment_id?: number | null };
  priority: number;
  is_active: boolean;
};
type ActionRule = {
  key: string;
  label: string;
  signal: string;
  enabled: boolean;
  weight: number;
  min_score: number | null;
  segment_id: number | null;
  channel: string;
};
type Option = { value: string; label: string };

const SIGNALS: Option[] = [
  { value: "cycle_overdue", label: "Recompra vencida" },
  { value: "cycle_upcoming", label: "Reposición próxima (7 días)" },
  { value: "churn_risk", label: "Riesgo de abandono" },
  { value: "second_purchase", label: "Probabilidad de segunda compra" },
  { value: "cross_sell", label: "Venta cruzada" },
  { value: "promo_sensitive", label: "Sensibilidad a promociones" },
];
const SCORED = ["churn_risk", "second_purchase", "promo_sensitive"];
const CHANNELS: Option[] = [
  { value: "phone", label: "Llamada" },
  { value: "whatsapp", label: "WhatsApp" },
  { value: "email", label: "Email" },
  { value: "sms", label: "SMS" },
];
const label = (list: Option[], value: string | null | undefined) =>
  list.find((item) => item.value === value)?.label ?? value ?? "";

export default function RepurchasePage() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <Repurchase />
      </Suspense>
    </RequirePermission>
  );
}

const TABS = ["agotados", "venta-cruzada", "siguiente-accion"] as const;
type TabKey = (typeof TABS)[number];

const RULE_STATES = [
  { value: "", label: "Todas" },
  { value: "active", label: "Activas" },
  { value: "paused", label: "Pausadas" },
];

/** Lowercase without accents, so "nutrican" finds "NUTRICÁN". */
const normalize = (value: string) =>
  value
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase();

function Repurchase() {
  const params = useSearchParams();
  const pathname = usePathname();
  const router = useRouter();
  const requestedTab = params.get("tab");
  const tab: TabKey = TABS.includes(requestedTab as TabKey) ? (requestedTab as TabKey) : "agotados";
  const showTab = (next: string) => router.replace(next === "agotados" ? pathname : `${pathname}?tab=${next}`, { scroll: false });
  const [alertSearch, setAlertSearch] = useState("");
  const [ruleSearch, setRuleSearch] = useState("");
  const [ruleState, setRuleState] = useState("");
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const [settings, setSettings] = useState<Settings | null>(null);
  const [alerts, setAlerts] = useState<Alert[] | null>(null);
  const [rules, setRules] = useState<Rule[] | null>(null);
  const [actionRules, setActionRules] = useState<ActionRule[] | null>(null);
  const [products, setProducts] = useState<Named[]>([]);
  const [segments, setSegments] = useState<Named[]>([]);
  const [settingsOpen, setSettingsOpen] = useState(false);
  const [rule, setRule] = useState<Rule | "new" | null>(null);
  const [actionRule, setActionRule] = useState<number | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const settingsAction = useAction();
  const ruleAction = useAction();
  const actionRuleAction = useAction();
  const rowAction = useAction();

  const loadAlerts = useCallback(async () => {
    try {
      setAlerts((await requestApi<{ data: Alert[] }>("/stock-alerts")).data);
    } catch (caught) {
      setAlerts([]);
      toast.error(errorMessage(caught, "No se pudieron cargar las alertas de agotados."));
    }
  }, []);

  const loadConfig = useCallback(async () => {
    try {
      const [settingsResult, ruleList, actionList] = await Promise.all([
        requestApi<{ data: Settings }>("/repurchase/settings"),
        requestApi<{ data: Rule[] }>("/cross-sell-rules"),
        requestApi<{ data: ActionRule[] }>("/next-best-action/rules"),
      ]);
      setSettings(settingsResult.data);
      setRules(ruleList.data);
      setActionRules(actionList.data);
    } catch (caught) {
      setRules([]);
      setActionRules([]);
      toast.error(errorMessage(caught, "No se pudo cargar la configuración de recompra."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadAlerts();
    void loadConfig();
  }, [loadAlerts, loadConfig]);

  useEffect(() => {
    Promise.all([requestApi<{ data: Named[] }>("/products?per_page=100"), requestApi<{ data: Named[] }>("/segments")])
      .then(([productList, segmentList]) => {
        setProducts(productList.data);
        setSegments(segmentList.data);
      })
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudieron cargar los productos.")));
  }, []);

  const visibleAlerts = useMemo(() => {
    const query = normalize(alertSearch.trim());
    if (alerts === null || query === "") return alerts;
    return alerts.filter((alert) =>
      normalize([alert.product.name, alert.product.sku ?? "", alert.product.substitute_group ?? ""].join(" ")).includes(query),
    );
  }, [alerts, alertSearch]);

  const visibleRules = useMemo(() => {
    if (rules === null) return null;
    const query = normalize(ruleSearch.trim());
    return rules.filter((item) => {
      if (ruleState === "active" && !item.is_active) return false;
      if (ruleState === "paused" && item.is_active) return false;
      if (query === "") return true;
      const text = [item.name, item.if_product?.name, item.if_category, item.suggest_product?.name, item.suggest_category]
        .filter(Boolean)
        .join(" ");
      return normalize(text).includes(query);
    });
  }, [rules, ruleSearch, ruleState]);

  const productOptions = useMemo(() => products.map((item) => ({ value: String(item.id), label: item.name })), [products]);
  const segmentOptions = useMemo(
    () => [{ value: "", label: "Todas las cuentas" }, ...segments.map((item) => ({ value: String(item.id), label: item.name }))],
    [segments],
  );

  async function refreshAlerts() {
    setRefreshing(true);
    try {
      const result = await requestApi<{ data: { opened: number; resolved: number; open: number } }>("/stock-alerts/refresh", {
        method: "POST",
      });
      toast.success(`Stock revisado: ${result.data.open} ${result.data.open === 1 ? "alerta abierta" : "alertas abiertas"}.`);
      await loadAlerts();
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo revisar el stock."));
    } finally {
      setRefreshing(false);
    }
  }

  async function saveSettings(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const zones: Record<string, string> = {};
    for (const line of String(form.get("delivery_by_zone") ?? "").split("\n")) {
      const [zone, ...text] = line.split(":");
      if (zone.trim() && text.join(":").trim()) zones[zone.trim()] = text.join(":").trim();
    }
    const body = {
      stock_check: form.get("stock_check") === "on",
      out_of_stock_action: String(form.get("out_of_stock_action")),
      postpone_days: Number(form.get("postpone_days")),
      max_postpone_days: Number(form.get("max_postpone_days")),
      low_stock_threshold: Number(form.get("low_stock_threshold")),
      demand_horizon_days: Number(form.get("demand_horizon_days")),
      cart_url: String(form.get("cart_url") ?? "") || null,
      item_format: String(form.get("item_format") ?? ""),
      item_separator: String(form.get("item_separator") ?? ""),
      store_url: String(form.get("store_url") ?? "") || null,
      link_days: Number(form.get("link_days")),
      price_list_key: String(form.get("price_list_key") ?? "") || null,
      delivery_conditions: String(form.get("delivery_conditions") ?? "") || null,
      delivery_by_zone: zones,
      alert_emails: String(form.get("alert_emails") ?? "")
        .split(/[\s,;]+/)
        .map((email) => email.trim())
        .filter(Boolean),
    };
    const ok = await settingsAction.run(
      async () =>
        setSettings(
          (await requestApi<{ data: Settings }>("/repurchase/settings", { method: "PUT", body: JSON.stringify(body) })).data,
        ),
      {
        success: "Ajustes de recompra guardados.",
      },
    );
    if (ok) setSettingsOpen(false);
  }

  async function saveRule(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const ifProduct = form.get("if_type") === "product";
    const suggestProduct = form.get("suggest_type") === "product";
    const segment = String(form.get("segment_id") ?? "");
    const body = {
      name: String(form.get("name") ?? ""),
      if_product_id: ifProduct ? Number(form.get("if_product_id")) || null : null,
      if_category: ifProduct ? null : String(form.get("if_category") ?? "") || null,
      suggest_product_id: suggestProduct ? Number(form.get("suggest_product_id")) || null : null,
      suggest_category: suggestProduct ? null : String(form.get("suggest_category") ?? "") || null,
      priority: Number(form.get("priority") ?? 0),
      conditions: {
        within_days: Number(form.get("within_days")),
        min_days_since: Number(form.get("min_days_since")),
        segment_id: segment ? Number(segment) : null,
      },
    };
    const editing = rule !== "new" && rule !== null;
    const ok = await ruleAction.run(
      () =>
        requestApi(editing ? `/cross-sell-rules/${rule.id}` : "/cross-sell-rules", {
          method: editing ? "PATCH" : "POST",
          body: JSON.stringify(body),
        }),
      { success: editing ? "Regla actualizada." : "Regla creada." },
    );
    if (ok) {
      setRule(null);
      await loadConfig();
    }
  }

  async function toggleRule(item: Rule) {
    const ok = await rowAction.run(
      () => requestApi(`/cross-sell-rules/${item.id}`, { method: "PATCH", body: JSON.stringify({ is_active: !item.is_active }) }),
      {
        success: item.is_active ? "Regla pausada." : "Regla activada.",
      },
    );
    if (ok) await loadConfig();
  }

  async function deleteRule(item: Rule) {
    const ok = await rowAction.run(() => requestApi(`/cross-sell-rules/${item.id}`, { method: "DELETE" }), {
      success: "Regla eliminada.",
    });
    if (ok) await loadConfig();
  }

  async function saveActionRules(next: ActionRule[], success: string) {
    const ok = await actionRuleAction.run(
      async () =>
        setActionRules(
          (
            await requestApi<{ data: ActionRule[] }>("/next-best-action/rules", {
              method: "PUT",
              body: JSON.stringify({ rules: next }),
            })
          ).data,
        ),
      { success },
    );
    return ok;
  }

  async function saveActionRule(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (actionRule === null || !actionRules) return;
    const form = new FormData(event.currentTarget);
    const segment = String(form.get("segment_id") ?? "");
    const minScore = String(form.get("min_score") ?? "");
    const next = actionRules.map((item, index) =>
      index === actionRule
        ? {
            ...item,
            label: String(form.get("label") ?? item.label),
            weight: Number(form.get("weight")),
            channel: String(form.get("channel")),
            min_score: minScore === "" ? null : Number(minScore),
            segment_id: segment ? Number(segment) : null,
          }
        : item,
    );
    if (await saveActionRules(next, "Regla actualizada.")) setActionRule(null);
  }

  const editingRule = rule !== "new" && rule !== null ? rule : null;
  const editingAction = actionRule !== null && actionRules ? actionRules[actionRule] : null;
  const segmentName = (id: number | null | undefined) => segments.find((item) => item.id === id)?.name;

  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Recompra e inventario"
        description="Recordatorios ligados al stock real, enlaces al carrito, venta cruzada y la siguiente mejor acción por cliente."
        actions={
          canManage && (
            <button
              type="button"
              className="btn-secondary"
              onClick={() => (settingsAction.clearError(), setSettingsOpen(true))}
              disabled={!settings}
            >
              <Settings2 className="size-4" />
              Ajustes de recompra
            </button>
          )
        }
      />

      {settings && (
        <Notice tone={settings.stock_check ? "success" : "info"}>
          {settings.stock_check
            ? `Cada recordatorio consulta el stock antes de programarse y antes de enviarse. Si el producto está agotado, ${settings.out_of_stock_action === "substitute" ? "se ofrece un sustituto disponible o " : ""}se pospone ${settings.postpone_days} días, hasta ${settings.max_postpone_days} días.`
            : "La revisión de stock está apagada: los recordatorios salen sin consultar el inventario. Actívala en los ajustes de recompra."}
          {settings.cart_url ? "" : " Falta la URL del carrito para armar los enlaces de recompra."}
        </Notice>
      )}

      <Tabs
        label="Secciones de recompra e inventario"
        value={tab}
        onChange={showTab}
        tabs={[
          { value: "agotados", label: "Alertas de agotados", count: alerts?.length ?? null },
          { value: "venta-cruzada", label: "Venta cruzada", count: rules?.length ?? null },
          { value: "siguiente-accion", label: "Siguiente mejor acción", count: actionRules?.length ?? null },
        ]}
      />

      {tab === "agotados" && (
        <Panel
          className="screen-fill"
          title="Alertas de agotados"
          description={
            settings
              ? `Productos sin stock que los clientes deberían recomprar en los próximos ${settings.demand_horizon_days} días.`
              : "Productos sin stock con demanda esperada."
          }
          bodyClassName="screen-fill-body"
          actions={
            canManage && (
              <ActionButton
                type="button"
                className="btn-secondary"
                pending={refreshing}
                pendingLabel="Revisando…"
                icon={<RefreshCw className="size-4" />}
                onClick={() => void refreshAlerts()}
              >
                Revisar stock ahora
              </ActionButton>
            )
          }
        >
          {alerts !== null && alerts.length > 0 && (
            <div className="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3">
              <input
                className="input w-64"
                type="search"
                aria-label="Buscar producto agotado"
                placeholder="Buscar producto, SKU o grupo…"
                value={alertSearch}
                onChange={(event) => setAlertSearch(event.target.value)}
              />
            </div>
          )}
          {alerts === null || visibleAlerts === null ? (
            <p className="p-6 text-sm text-muted">Cargando…</p>
          ) : visibleAlerts.length === 0 && alerts.length > 0 ? (
            <p className="p-6 text-sm text-muted">Ningún producto agotado coincide con la búsqueda.</p>
          ) : alerts.length === 0 ? (
            <div className="p-6">
              <EmptyState icon={<PackageX className="size-5" />} title="Sin agotados con demanda">
                Ningún producto que tus clientes estén por recomprar está agotado.
              </EmptyState>
            </div>
          ) : (
            <div className="table-scroll">
              <table className="table">
                <thead>
                  <tr>
                    <th>Producto</th>
                    <th>Stock</th>
                    <th>Clientes que lo necesitan</th>
                    <th>Unidades estimadas</th>
                    <th>Agotado desde</th>
                  </tr>
                </thead>
                <tbody>
                  {visibleAlerts.map((alert) => (
                    <tr key={alert.id}>
                      <td>
                        <span className="font-medium text-ink">{alert.product.name}</span>
                        <span className="block text-xs text-muted">
                          {[alert.product.sku, alert.product.substitute_group && `Sustitutos: ${alert.product.substitute_group}`]
                            .filter(Boolean)
                            .join(" · ")}
                        </span>
                      </td>
                      <td>{alert.quantity === null ? "—" : formatNumber(alert.quantity, tenant)}</td>
                      <td className="font-semibold text-ink">{alert.demand_accounts}</td>
                      <td>{formatNumber(alert.demand_units, tenant)}</td>
                      <td className="whitespace-nowrap text-muted">{formatDate(alert.opened_at, tenant)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Panel>
      )}

      {tab === "venta-cruzada" && (
        <Panel
          className="screen-fill"
          title="Venta cruzada"
          description="Quien compró un producto o categoría recibe la sugerencia de otro. Se usa en la siguiente mejor acción y en la variable {{ cross_sell.product }}."
          bodyClassName="screen-fill-body"
          actions={
            canManage && (
              <button type="button" className="btn-secondary" onClick={() => (ruleAction.clearError(), setRule("new"))}>
                <Plus className="size-4" />
                Nueva regla
              </button>
            )
          }
        >
          {rules !== null && rules.length > 0 && (
            <div className="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3">
              <input
                className="input w-64"
                type="search"
                aria-label="Buscar regla"
                placeholder="Buscar regla o producto…"
                value={ruleSearch}
                onChange={(event) => setRuleSearch(event.target.value)}
              />
              <div className="w-36">
                <Select
                  aria-label="Estado de la regla"
                  className="input"
                  options={RULE_STATES}
                  value={ruleState}
                  onChange={setRuleState}
                />
              </div>
            </div>
          )}
          {rules === null || visibleRules === null ? (
            <p className="p-6 text-sm text-muted">Cargando…</p>
          ) : visibleRules.length === 0 && rules.length > 0 ? (
            <p className="p-6 text-sm text-muted">Ninguna regla coincide con los filtros.</p>
          ) : rules.length === 0 ? (
            <div className="p-6">
              <EmptyState icon={<Shuffle className="size-5" />} title="Aún no hay reglas de venta cruzada">
                Por ejemplo: quien compra alimento recibe la sugerencia de snacks.
              </EmptyState>
            </div>
          ) : (
            <ul className="table-scroll divide-y divide-line">
              {visibleRules.map((item) => (
                <li key={item.id} className="flex flex-col gap-2 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                  <div className="min-w-0">
                    <p className="font-semibold text-ink">
                      {item.name}
                      {!item.is_active && (
                        <span className="ml-2 rounded-full bg-canvas px-2 py-0.5 text-xs text-muted">Pausada</span>
                      )}
                    </p>
                    <p className="mt-0.5 text-sm text-muted">
                      {[
                        `Si compró ${item.if_product?.name ?? `la categoría ${item.if_category}`}`,
                        `sugerir ${item.suggest_product?.name ?? `la categoría ${item.suggest_category}`}`,
                        `en los últimos ${item.conditions.within_days ?? 180} días`,
                        segmentName(item.conditions.segment_id) ? `Segmento: ${segmentName(item.conditions.segment_id)}` : null,
                        `Prioridad ${item.priority}`,
                      ]
                        .filter(Boolean)
                        .join(" · ")}
                    </p>
                  </div>
                  {canManage && (
                    <div className="flex shrink-0 gap-2">
                      <button type="button" className="btn-secondary" onClick={() => (ruleAction.clearError(), setRule(item))}>
                        <Pencil className="size-4" />
                        Editar
                      </button>
                      <button
                        type="button"
                        className="btn-secondary"
                        disabled={rowAction.pending}
                        onClick={() => void toggleRule(item)}
                      >
                        {item.is_active ? "Pausar" : "Activar"}
                      </button>
                      <button
                        type="button"
                        className="btn-secondary px-2.5"
                        disabled={rowAction.pending}
                        onClick={() => void deleteRule(item)}
                        aria-label={`Eliminar ${item.name}`}
                      >
                        <Trash2 className="size-4" />
                      </button>
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}
        </Panel>
      )}

      {tab === "siguiente-accion" && (
        <Panel
          className="screen-fill"
          title="Siguiente mejor acción"
          description="Reglas que combinan segmento, estado del ciclo de compra, puntajes y venta cruzada. Las acciones de cada cliente se ordenan por peso más una décima de su prioridad."
          bodyClassName="screen-fill-body"
        >
          {actionRules === null ? (
            <p className="p-6 text-sm text-muted">Cargando…</p>
          ) : (
            <ul className="table-scroll divide-y divide-line">
              {actionRules.map((item, index) => (
                <li key={item.key} className="flex flex-col gap-2 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                  <div className="min-w-0">
                    <p className="font-semibold text-ink">
                      {item.label}
                      {!item.enabled && (
                        <span className="ml-2 rounded-full bg-canvas px-2 py-0.5 text-xs text-muted">Apagada</span>
                      )}
                    </p>
                    <p className="mt-0.5 text-sm text-muted">
                      {[
                        label(SIGNALS, item.signal),
                        SCORED.includes(item.signal) && item.min_score !== null ? `desde ${item.min_score} puntos` : null,
                        label(CHANNELS, item.channel),
                        `Peso ${item.weight}`,
                        segmentName(item.segment_id) ? `Segmento: ${segmentName(item.segment_id)}` : null,
                      ]
                        .filter(Boolean)
                        .join(" · ")}
                    </p>
                  </div>
                  {canManage && (
                    <div className="flex shrink-0 gap-2">
                      <button
                        type="button"
                        className="btn-secondary"
                        onClick={() => (actionRuleAction.clearError(), setActionRule(index))}
                      >
                        <Pencil className="size-4" />
                        Editar
                      </button>
                      <button
                        type="button"
                        className="btn-secondary"
                        disabled={actionRuleAction.pending}
                        onClick={() =>
                          void saveActionRules(
                            actionRules.map((rule, position) =>
                              position === index ? { ...rule, enabled: !rule.enabled } : rule,
                            ),
                            item.enabled ? "Regla apagada." : "Regla encendida.",
                          )
                        }
                      >
                        {item.enabled ? "Apagar" : "Encender"}
                      </button>
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}
        </Panel>
      )}

      <Modal
        open={rule !== null}
        onClose={() => setRule(null)}
        busy={ruleAction.pending}
        title={editingRule ? "Editar regla" : "Nueva regla de venta cruzada"}
      >
        {rule !== null && (
          <RuleForm
            key={editingRule?.id ?? "new"}
            rule={editingRule}
            productOptions={productOptions}
            segmentOptions={segmentOptions}
            action={ruleAction}
            onSubmit={saveRule}
            onCancel={() => setRule(null)}
          />
        )}
      </Modal>

      <Modal
        open={editingAction !== null}
        onClose={() => setActionRule(null)}
        busy={actionRuleAction.pending}
        title="Editar regla de acción"
        description={editingAction ? label(SIGNALS, editingAction.signal) : undefined}
      >
        {editingAction && (
          <form key={editingAction.key} className="grid gap-4 sm:grid-cols-2" onSubmit={saveActionRule}>
            <label className="field sm:col-span-2">
              Acción sugerida
              <input className="input" name="label" required maxLength={160} defaultValue={editingAction.label} />
            </label>
            <label className="field">
              Peso
              <input
                className="input"
                type="number"
                name="weight"
                min={0}
                max={1000}
                required
                defaultValue={editingAction.weight}
              />
              <span className="text-xs text-muted">Más peso, más arriba en la lista.</span>
            </label>
            <label className="field">
              Canal
              <Select name="channel" options={CHANNELS} defaultValue={editingAction.channel} />
            </label>
            {SCORED.includes(editingAction.signal) && (
              <label className="field">
                Puntaje mínimo (0 a 100)
                <input
                  className="input"
                  type="number"
                  name="min_score"
                  min={0}
                  max={100}
                  step="1"
                  defaultValue={editingAction.min_score ?? ""}
                />
              </label>
            )}
            <label className={`field ${SCORED.includes(editingAction.signal) ? "" : "sm:col-span-2"}`}>
              Solo para el segmento
              <Select name="segment_id" options={segmentOptions} defaultValue={String(editingAction.segment_id ?? "")} />
            </label>
            <div className="sm:col-span-2">
              <ModalActions
                error={
                  actionRuleAction.error && !Object.keys(actionRuleAction.error.errors).length
                    ? actionRuleAction.error.message
                    : undefined
                }
              >
                <button
                  type="button"
                  className="btn-secondary"
                  onClick={() => setActionRule(null)}
                  disabled={actionRuleAction.pending}
                >
                  Cancelar
                </button>
                <ActionButton pending={actionRuleAction.pending} pendingLabel="Guardando…">
                  Guardar
                </ActionButton>
              </ModalActions>
            </div>
          </form>
        )}
      </Modal>

      <Modal
        open={settingsOpen}
        onClose={() => setSettingsOpen(false)}
        busy={settingsAction.pending}
        size="lg"
        title="Ajustes de recompra"
        description="Cómo se cuida el stock en los recordatorios y cómo se arma el enlace al carrito."
      >
        {settings && (
          <form className="space-y-5" onSubmit={saveSettings}>
            <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-2">
              <legend className="px-1 text-sm font-medium text-ink">Stock</legend>
              <div className="sm:col-span-2">
                <label className="flex items-center gap-2 font-medium">
                  <input type="checkbox" name="stock_check" defaultChecked={settings.stock_check} /> Consultar el stock antes de
                  cada recordatorio
                </label>
                <p className="mt-1 text-xs text-muted">
                  El CRM revisa el inventario al programar cada recordatorio y otra vez justo antes de enviarlo. Apagado, los
                  recordatorios salen sin mirar el stock.
                </p>
              </div>
              <label className="field sm:col-span-2">
                Si el producto está agotado
                <Select
                  name="out_of_stock_action"
                  options={[
                    { value: "substitute", label: "Ofrecer un sustituto disponible; si no hay, posponer" },
                    { value: "postpone", label: "Posponer siempre" },
                  ]}
                  defaultValue={settings.out_of_stock_action}
                />
                <span className="text-xs text-muted">
                  Sustituto: se ofrece otro producto disponible del mismo grupo de sustitutos (primero la misma marca). Posponer:
                  el recordatorio espera a que vuelva el stock.
                </span>
              </label>
              <label className="field">
                Posponer cada vez (días)
                <input
                  className="input"
                  type="number"
                  name="postpone_days"
                  min={1}
                  max={30}
                  required
                  defaultValue={settings.postpone_days}
                />
                <span className="text-xs text-muted">
                  Cada cuántos días se vuelve a revisar un recordatorio pospuesto por falta de stock.
                </span>
              </label>
              <label className="field">
                Suprimir después de (días)
                <input
                  className="input"
                  type="number"
                  name="max_postpone_days"
                  min={1}
                  max={60}
                  required
                  defaultValue={settings.max_postpone_days}
                />
                <span className="text-xs text-muted">
                  Si pasado este tiempo el producto sigue agotado, el recordatorio se cancela para no llegar tarde.
                </span>
                <FieldError message={settingsAction.error?.field("max_postpone_days")} />
              </label>
              <label className="field">
                Se considera agotado con stock de
                <input
                  className="input"
                  type="number"
                  name="low_stock_threshold"
                  min={0}
                  step="any"
                  required
                  defaultValue={settings.low_stock_threshold}
                />
                <span className="text-xs text-muted">
                  Con este stock o menos el producto cuenta como agotado. 0: solo cuando no queda nada; súbelo para avisar antes.
                </span>
              </label>
              <label className="field">
                Demanda de los próximos (días)
                <input
                  className="input"
                  type="number"
                  name="demand_horizon_days"
                  min={1}
                  max={90}
                  required
                  defaultValue={settings.demand_horizon_days}
                />
                <span className="text-xs text-muted">
                  Para las alertas: clientes cuya fecha estimada de recompra cae entre estos días atrás y estos días adelante.
                </span>
              </label>
              <label className="field sm:col-span-2">
                Enviar las alertas de agotados a
                <textarea
                  className="input min-h-20"
                  name="alert_emails"
                  placeholder={"compras@tutienda.com\ninventario@tutienda.com"}
                  defaultValue={settings.alert_emails.join("\n")}
                />
                <span className="text-xs text-muted">
                  Uno por línea, hasta 10. Cuando un producto se agota y hay clientes por recomprarlo, les llega un correo con el
                  producto, los clientes y las unidades. Cada alerta se envía una sola vez. Vacío: las alertas solo se ven aquí.
                </span>
                <FieldError
                  message={
                    settingsAction.error?.field("alert_emails") ??
                    Object.entries(settingsAction.error?.errors ?? {}).find(([key]) => key.startsWith("alert_emails."))?.[1][0]
                  }
                />
              </label>
            </fieldset>
            <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-2">
              <legend className="px-1 text-sm font-medium text-ink">Enlaces de recompra</legend>
              <label className="field sm:col-span-2">
                URL del carrito
                <input
                  className="input"
                  name="cart_url"
                  maxLength={2048}
                  placeholder="https://tienda.com/cart/add?items={items}"
                  defaultValue={settings.cart_url ?? ""}
                />
                <span className="text-xs text-muted">{"{items}"} se reemplaza por los productos de la recompra.</span>
                <FieldError message={settingsAction.error?.field("cart_url")} />
              </label>
              <label className="field">
                Formato de cada producto
                <input
                  className="input font-mono text-sm"
                  name="item_format"
                  required
                  maxLength={120}
                  defaultValue={settings.item_format}
                />
                <span className="text-xs text-muted">
                  {"{key}"}: código del producto. {"{quantity}"}: cantidad habitual.
                </span>
                <FieldError message={settingsAction.error?.field("item_format")} />
              </label>
              <label className="field">
                Separador
                <input
                  className="input font-mono text-sm"
                  name="item_separator"
                  required
                  maxLength={5}
                  defaultValue={settings.item_separator}
                />
                <span className="text-xs text-muted">Qué va entre un producto y otro en el enlace, por ejemplo una coma.</span>
              </label>
              <label className="field">
                Página de la tienda (enlaces vencidos)
                <input
                  className="input"
                  name="store_url"
                  maxLength={2048}
                  placeholder="https://"
                  defaultValue={settings.store_url ?? ""}
                />
                <span className="text-xs text-muted">A dónde lleva un enlace de recompra que ya venció.</span>
                <FieldError message={settingsAction.error?.field("store_url")} />
              </label>
              <label className="field">
                Vigencia de los enlaces (días)
                <input
                  className="input"
                  type="number"
                  name="link_days"
                  min={1}
                  max={365}
                  required
                  defaultValue={settings.link_days}
                />
                <span className="text-xs text-muted">
                  Cuántos días funciona el enlace que recibe el cliente; después lleva a la página de la tienda.
                </span>
              </label>
            </fieldset>
            <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-2">
              <legend className="px-1 text-sm font-medium text-ink">Precios y domicilio en los mensajes</legend>
              <label className="field">
                Lista de precios base (clave)
                <input
                  className="input"
                  name="price_list_key"
                  maxLength={80}
                  placeholder="La más antigua activa"
                  defaultValue={settings.price_list_key ?? ""}
                />
                <span className="text-xs text-muted">
                  De qué lista sale el precio normal de los mensajes; una lista activa con precio menor se muestra como promoción.
                  Solo aplica cuando los precios están cargados en el CRM.
                </span>
              </label>
              <label className="field">
                Condiciones de domicilio
                <input
                  className="input"
                  name="delivery_conditions"
                  maxLength={500}
                  placeholder="Domicilio gratis desde $100.000"
                  defaultValue={settings.delivery_conditions ?? ""}
                />
                <span className="text-xs text-muted">
                  Texto general para la variable {"{{ delivery.conditions }}"} de las plantillas.
                </span>
              </label>
              <label className="field sm:col-span-2">
                Condiciones por zona (una por línea, Zona: texto)
                <textarea
                  className="input min-h-24 text-sm"
                  name="delivery_by_zone"
                  defaultValue={Object.entries(settings.delivery_by_zone ?? {})
                    .map(([zone, text]) => `${zone}: ${text}`)
                    .join("\n")}
                />
                <span className="text-xs text-muted">
                  Reemplaza el texto general según la zona de la cuenta, por ejemplo «Chía: domicilio gratis desde $150.000».
                </span>
              </label>
            </fieldset>
            <ModalActions
              error={
                settingsAction.error && !Object.keys(settingsAction.error.errors).length
                  ? settingsAction.error.message
                  : undefined
              }
            >
              <button
                type="button"
                className="btn-secondary"
                onClick={() => setSettingsOpen(false)}
                disabled={settingsAction.pending}
              >
                Cancelar
              </button>
              <ActionButton pending={settingsAction.pending} pendingLabel="Guardando…">
                Guardar
              </ActionButton>
            </ModalActions>
          </form>
        )}
      </Modal>
    </div>
  );
}

function RuleForm({
  rule,
  productOptions,
  segmentOptions,
  action,
  onSubmit,
  onCancel,
}: {
  rule: Rule | null;
  productOptions: Option[];
  segmentOptions: Option[];
  action: ReturnType<typeof useAction>;
  onSubmit: (event: FormEvent<HTMLFormElement>) => void;
  onCancel: () => void;
}) {
  const [ifType, setIfType] = useState(rule?.if_product ? "product" : "category");
  const [suggestType, setSuggestType] = useState(rule?.suggest_product ? "product" : "category");
  const types = [
    { value: "category", label: "Una categoría" },
    { value: "product", label: "Un producto" },
  ];

  return (
    <form className="grid gap-4 sm:grid-cols-2" onSubmit={onSubmit}>
      <label className="field sm:col-span-2">
        Nombre
        <input
          className="input"
          name="name"
          required
          maxLength={160}
          defaultValue={rule?.name ?? ""}
          placeholder="Alimento → snacks"
        />
        <FieldError message={action.error?.field("name")} />
      </label>
      <label className="field">
        Si compró
        <Select name="if_type" options={types} value={ifType} onChange={setIfType} />
      </label>
      {ifType === "product" ? (
        <label className="field">
          Producto
          <Select
            name="if_product_id"
            required
            options={productOptions}
            defaultValue={String(rule?.if_product?.id ?? productOptions[0]?.value ?? "")}
          />
          <FieldError message={action.error?.field("if_product_id")} />
        </label>
      ) : (
        <label className="field">
          Categoría
          <input className="input" name="if_category" required maxLength={160} defaultValue={rule?.if_category ?? ""} />
          <FieldError message={action.error?.field("if_category")} />
        </label>
      )}
      <label className="field">
        Sugerir
        <Select name="suggest_type" options={types} value={suggestType} onChange={setSuggestType} />
      </label>
      {suggestType === "product" ? (
        <label className="field">
          Producto
          <Select
            name="suggest_product_id"
            required
            options={productOptions}
            defaultValue={String(rule?.suggest_product?.id ?? productOptions[0]?.value ?? "")}
          />
          <FieldError message={action.error?.field("suggest_product_id")} />
        </label>
      ) : (
        <label className="field">
          Categoría
          <input className="input" name="suggest_category" required maxLength={160} defaultValue={rule?.suggest_category ?? ""} />
          <span className="text-xs text-muted">Se sugieren sus productos más vendidos.</span>
          <FieldError message={action.error?.field("suggest_category")} />
        </label>
      )}
      <label className="field">
        Compra en los últimos (días)
        <input
          className="input"
          type="number"
          name="within_days"
          min={1}
          max={730}
          required
          defaultValue={rule?.conditions.within_days ?? 180}
        />
      </label>
      <label className="field">
        Y hace al menos (días)
        <input
          className="input"
          type="number"
          name="min_days_since"
          min={0}
          max={730}
          required
          defaultValue={rule?.conditions.min_days_since ?? 0}
        />
      </label>
      <label className="field">
        Solo para el segmento
        <Select name="segment_id" options={segmentOptions} defaultValue={String(rule?.conditions.segment_id ?? "")} />
      </label>
      <label className="field">
        Prioridad
        <input className="input" type="number" name="priority" min={-100} max={100} required defaultValue={rule?.priority ?? 0} />
      </label>
      <div className="sm:col-span-2">
        <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
          <button type="button" className="btn-secondary" onClick={onCancel} disabled={action.pending}>
            Cancelar
          </button>
          <ActionButton pending={action.pending} pendingLabel="Guardando…">
            Guardar
          </ActionButton>
        </ModalActions>
      </div>
    </form>
  );
}
