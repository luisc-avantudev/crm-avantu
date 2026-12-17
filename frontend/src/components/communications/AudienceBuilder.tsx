"use client";

import { Download, Plus, Trash2, Users, X } from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";

import { ActionButton, LoadingOverlay } from "@/components/ui/feedback";
import { EmptyState, Notice, Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
import { Select } from "@/components/ui/Select";
import { downloadApi, errorMessage, requestApi } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

export type AudienceChannel = "whatsapp" | "email" | "sms";
type Condition = { field: string; operator: string; value: string };
export type AudienceFilters = {
  channel: AudienceChannel;
  quick: string[];
  species: string[];
  life_stages: string[];
  categories: string[];
  brands: string[];
  segment_ids: number[];
  repurchase_within_days: number | null;
  last_purchase_from: string | null;
  last_purchase_to: string | null;
  rules: { operator: "and" | "or"; conditions: Condition[] };
  holdout_percent: number;
};
type QuickFilter = { key: string; label: string; description: string; group: string };
type Options = {
  /** The company has the Mascotas module: species, life stage and {{mascota}}. */
  pets: boolean;
  quick: QuickFilter[];
  species: string[];
  life_stages: string[];
  categories: string[];
  brands: string[];
  segments: { id: number; name: string }[];
  reasons: Record<string, string>;
  columns: { key: string; label: string }[];
  bridge_limit: number;
};
type Recipient = {
  account_id: number;
  account_name: string;
  contact_name: string;
  address: string;
  values: Record<string, string>;
};
type Preview = {
  matched: number;
  recipients: number;
  holdout: number;
  excluded: Record<string, number>;
  excluded_total: number;
  bridge_limit: number;
  sample: Recipient[];
};
type Meta = { page: number; last_page: number; total: number };

export const EMPTY_AUDIENCE: AudienceFilters = {
  channel: "whatsapp",
  quick: [],
  species: [],
  life_stages: [],
  categories: [],
  brands: [],
  segment_ids: [],
  repurchase_within_days: null,
  last_purchase_from: null,
  last_purchase_to: null,
  rules: { operator: "and", conditions: [] },
  holdout_percent: 0,
};

const CHANNELS = [
  { value: "whatsapp", label: "WhatsApp" },
  { value: "email", label: "Correo" },
  { value: "sms", label: "SMS" },
];
const RULE_FIELDS = [
  { value: "zone", label: "Zona" },
  { value: "type", label: "Tipo de cuenta" },
  { value: "score.priority", label: "Puntaje de prioridad" },
  { value: "score.churn_risk", label: "Riesgo de abandono" },
  { value: "score.second_purchase_probability", label: "Probabilidad de segunda compra" },
  { value: "score.total_orders", label: "Número de compras" },
  { value: "score.average_order_value", label: "Compra promedio" },
  { value: "score.days_since_last_order", label: "Días desde la última compra" },
];
const OPERATORS = [
  { value: "=", label: "es igual a" },
  { value: "!=", label: "es distinto de" },
  { value: ">", label: "mayor que" },
  { value: ">=", label: "mayor o igual que" },
  { value: "<", label: "menor que" },
  { value: "<=", label: "menor o igual que" },
  { value: "contains", label: "contiene" },
  { value: "is_set", label: "tiene valor" },
  { value: "is_not_set", label: "no tiene valor" },
];
const NO_VALUE = ["is_set", "is_not_set"];

/** Values picked from a list, shown as removable chips. */
function MultiPick({
  label,
  options,
  values,
  onChange,
  empty,
}: {
  label: string;
  options: { value: string; label: string }[];
  values: string[];
  onChange: (values: string[]) => void;
  empty: string;
}) {
  const available = options.filter((option) => !values.includes(option.value));
  const labelOf = (value: string) => options.find((option) => option.value === value)?.label ?? value;
  return (
    <div className="field">
      {label}
      <Select
        aria-label={label}
        options={available}
        value=""
        placeholder={options.length === 0 ? empty : "Agregar…"}
        disabled={available.length === 0}
        onChange={(value) => value && onChange([...values, value])}
      />
      {values.length > 0 && (
        <div className="mt-1 flex flex-wrap gap-1.5">
          {values.map((value) => (
            <span key={value} className="badge gap-1 bg-brand-50 text-brand-800">
              {labelOf(value)}
              <button
                type="button"
                aria-label={`Quitar ${labelOf(value)}`}
                onClick={() => onChange(values.filter((item) => item !== value))}
              >
                <X className="size-3" aria-hidden="true" />
              </button>
            </span>
          ))}
        </div>
      )}
    </div>
  );
}

/**
 * Builds a campaign audience: quick filters (one-click chips), custom filters and
 * segment rules, with a live count, the reasons accounts are left out and a page
 * of recipients with the values that go in the CSV for Bridge.
 */
export function AudienceBuilder({
  canManage,
  value,
  onChange,
  lockChannel = false,
  fill = false,
}: {
  canManage: boolean;
  value?: AudienceFilters;
  onChange?: (filters: AudienceFilters) => void;
  /** Inside a campaign the channel is chosen in an earlier step. */
  lockChannel?: boolean;
  /**
   * Inside a `fill` Modal: from xl up both panels take the whole height, the
   * filters scroll on their own and the recipients table is the only other
   * scroll (sticky header, pager always visible below it).
   */
  fill?: boolean;
}) {
  const [own, setOwn] = useState<AudienceFilters>(EMPTY_AUDIENCE);
  const filters = value ?? own;
  const update = (patch: Partial<AudienceFilters>) => {
    const next = { ...filters, ...patch };
    if (onChange) onChange(next);
    else setOwn(next);
  };
  const [options, setOptions] = useState<Options | null>(null);
  const [optionsError, setOptionsError] = useState("");
  const [ruleFields, setRuleFields] = useState(RULE_FIELDS);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [meta, setMeta] = useState<Meta | null>(null);
  const [previewError, setPreviewError] = useState("");
  const [loading, setLoading] = useState(false);
  const request = useRef(0);
  const download = useAction();

  useEffect(() => {
    requestApi<{ data: Options }>("/communications/audience/options")
      .then((result) => setOptions(result.data))
      .catch((caught) => setOptionsError(errorMessage(caught, "No se pudieron cargar los filtros.")));
    requestApi<{ data: { key: string; label: string; is_active: boolean }[] }>("/field-definitions")
      .then((result) =>
        setRuleFields([
          ...RULE_FIELDS,
          ...result.data
            .filter((field) => field.is_active)
            .map((field) => ({ value: `custom_fields.${field.key}`, label: `Campo: ${field.label}` })),
        ]),
      )
      .catch(() => undefined);
  }, []);

  const body = useMemo(
    () =>
      JSON.stringify({
        ...filters,
        rules: {
          operator: filters.rules.operator,
          conditions: filters.rules.conditions.map((condition) =>
            NO_VALUE.includes(condition.operator) ? { field: condition.field, operator: condition.operator } : condition,
          ),
        },
      }),
    [filters],
  );

  const load = useCallback(
    async (page: number) => {
      const current = ++request.current;
      setLoading(true);
      try {
        const payload = JSON.parse(body) as Record<string, unknown>;
        const result = await requestApi<{ data: Preview; meta: Meta }>("/communications/audience/preview", {
          method: "POST",
          body: JSON.stringify({ ...payload, page }),
        });
        if (current !== request.current) return;
        setPreview(result.data);
        setMeta(result.meta);
        setPreviewError("");
      } catch (caught) {
        if (current !== request.current) return;
        setPreviewError(errorMessage(caught, "No se pudo calcular la población."));
      } finally {
        if (current === request.current) setLoading(false);
      }
    },
    [body],
  );

  // Recount shortly after the filters stop changing.
  useEffect(() => {
    const timer = setTimeout(() => void load(1), 450);
    return () => clearTimeout(timer);
  }, [load]);

  const toggleQuick = (key: string) =>
    update({ quick: filters.quick.includes(key) ? filters.quick.filter((item) => item !== key) : [...filters.quick, key] });
  const setCondition = (index: number, patch: Partial<Condition>) =>
    update({
      rules: {
        ...filters.rules,
        conditions: filters.rules.conditions.map((condition, i) => (i === index ? { ...condition, ...patch } : condition)),
      },
    });
  const toOptions = (values: string[]) => values.map((item) => ({ value: item, label: item }));
  const addressLabel = filters.channel === "email" ? "Correo" : "Celular";
  const pets = options?.pets === true;
  const columns =
    options?.columns.filter((column) => column.key !== "nombre" && column.key !== "apellido" && column.key !== "cuenta") ?? [];

  const downloadCsv = () =>
    download.run(
      () =>
        downloadApi("/communications/audience/csv", `poblacion-${filters.channel}.csv`, {
          method: "POST",
          body,
        }),
      { fallback: "No se pudo generar el CSV." },
    );

  if (optionsError) return <Notice tone="error">{optionsError}</Notice>;

  const notesList = (
    <dl className={`grid gap-2 ${fill ? "" : "border-t border-line"} px-6 py-4 text-xs text-muted sm:grid-cols-2`}>
      <div>
        <dt className="font-medium text-ink">Quién entra</dt>
        <dd>
          Por cada cuenta se elige un contacto con consentimiento documentado para el canal (primero el principal) y con celular o
          correo válido, el suyo o el de la cuenta.
        </dd>
      </div>
      <div>
        <dt className="font-medium text-ink">Celulares</dt>
        <dd>Se envían en formato internacional (+57 si no traen indicativo). Los fijos no sirven para WhatsApp ni SMS.</dd>
      </div>
      <div>
        <dt className="font-medium text-ink">Quién queda fuera</dt>
        <dd>
          Sin contacto, sin consentimiento, sin dato o con dato inválido, quien llegó al tope semanal de mensajes y los datos
          repetidos en otra cuenta.
        </dd>
      </div>
      <div>
        <dt className="font-medium text-ink">El CSV</dt>
        <dd>
          Trae el {addressLabel.toLowerCase()} y una columna por dato personal (
          {pets ? "nombre, mascota, producto, fechas" : "nombre, producto, fechas"}) para las variables del mensaje. El grupo de
          control no va en el archivo.
        </dd>
      </div>
    </dl>
  );

  return (
    <div
      className={`grid gap-6 xl:grid-cols-[minmax(0,22rem)_minmax(0,1fr)] ${
        fill ? "xl:min-h-0 xl:flex-1 xl:grid-rows-[minmax(0,1fr)]" : ""
      }`}
    >
      <Panel
        title="Filtros"
        description="Los filtros se combinan entre sí: la cuenta debe cumplirlos todos."
        className={fill ? "xl:flex xl:min-h-0 xl:flex-col" : ""}
        bodyClassName={fill ? "p-6 xl:min-h-0 xl:flex-1 xl:overflow-y-auto" : "p-6"}
      >
        <div className="space-y-5">
          <label className={lockChannel ? "hidden" : "field"}>
            Canal
            <Select
              aria-label="Canal"
              options={CHANNELS}
              value={filters.channel}
              onChange={(channel) => update({ channel: channel as AudienceChannel })}
            />
          </label>

          <div>
            <p className="text-sm font-medium text-ink">Filtros rápidos</p>
            <p className="text-xs text-muted">
              Los del mismo tipo suman ({options?.pets ? "perro o gato" : "recompra próxima o vencida"}); los de tipos distintos
              se cruzan.
            </p>
            <div className="mt-2 flex flex-wrap gap-2">
              {options?.quick.map((quick) => {
                const active = filters.quick.includes(quick.key);
                return (
                  <button
                    key={quick.key}
                    type="button"
                    title={quick.description}
                    aria-pressed={active}
                    onClick={() => toggleQuick(quick.key)}
                    className={`rounded-full border px-3 py-1 text-sm transition ${
                      active ? "border-brand-600 bg-brand-600 text-white" : "border-line bg-white text-ink hover:border-brand-300"
                    }`}
                  >
                    {quick.label}
                  </button>
                );
              })}
            </div>
          </div>

          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-1 2xl:grid-cols-2">
            {options?.pets && (
              <>
                <MultiPick
                  label="Especie"
                  options={toOptions(options.species)}
                  values={filters.species}
                  onChange={(species) => update({ species })}
                  empty="Sin especies registradas"
                />
                <MultiPick
                  label="Etapa de vida"
                  options={toOptions(options.life_stages)}
                  values={filters.life_stages}
                  onChange={(life_stages) => update({ life_stages })}
                  empty="Sin mascotas con etapa"
                />
              </>
            )}
            <MultiPick
              label="Categoría comprada"
              options={toOptions(options?.categories ?? [])}
              values={filters.categories}
              onChange={(categories) => update({ categories })}
              empty="Sin categorías"
            />
            <MultiPick
              label="Marca comprada"
              options={toOptions(options?.brands ?? [])}
              values={filters.brands}
              onChange={(brands) => update({ brands })}
              empty="Sin marcas"
            />
            <MultiPick
              label="Segmento"
              options={(options?.segments ?? []).map((segment) => ({ value: String(segment.id), label: segment.name }))}
              values={filters.segment_ids.map(String)}
              onChange={(ids) => update({ segment_ids: ids.map(Number) })}
              empty="Sin segmentos"
            />
            <label className="field">
              Recompra en los próximos días
              <input
                className="input"
                type="number"
                min={1}
                max={180}
                placeholder="Ej. 10"
                value={filters.repurchase_within_days ?? ""}
                onChange={(event) =>
                  update({ repurchase_within_days: event.target.value === "" ? null : Number(event.target.value) })
                }
              />
            </label>
            <label className="field">
              Última compra desde
              <input
                className="input"
                type="date"
                value={filters.last_purchase_from ?? ""}
                onChange={(event) => update({ last_purchase_from: event.target.value || null })}
              />
            </label>
            <label className="field">
              Última compra hasta
              <input
                className="input"
                type="date"
                value={filters.last_purchase_to ?? ""}
                onChange={(event) => update({ last_purchase_to: event.target.value || null })}
              />
            </label>
          </div>

          <div className="space-y-2">
            <div className="flex items-center justify-between gap-2">
              <p className="text-sm font-medium text-ink">Condiciones avanzadas</p>
              {filters.rules.conditions.length > 1 && (
                <Select
                  aria-label="Lógica de condiciones"
                  className="input w-44"
                  options={[
                    { value: "and", label: "Todas (Y)" },
                    { value: "or", label: "Cualquiera (O)" },
                  ]}
                  value={filters.rules.operator}
                  onChange={(operator) => update({ rules: { ...filters.rules, operator: operator as "and" | "or" } })}
                />
              )}
            </div>
            {filters.rules.conditions.map((condition, index) => (
              <div key={index} className="grid grid-cols-[1fr_auto] gap-2 rounded-xl border border-line p-2">
                <div className="grid gap-2">
                  <Select
                    aria-label="Campo"
                    options={ruleFields}
                    value={condition.field}
                    onChange={(field) => setCondition(index, { field })}
                  />
                  <div className="grid grid-cols-2 gap-2">
                    <Select
                      aria-label="Operador"
                      options={OPERATORS}
                      value={condition.operator}
                      onChange={(operator) => setCondition(index, { operator })}
                    />
                    <input
                      className="input"
                      aria-label="Valor"
                      disabled={NO_VALUE.includes(condition.operator)}
                      value={NO_VALUE.includes(condition.operator) ? "" : condition.value}
                      onChange={(event) => setCondition(index, { value: event.target.value })}
                    />
                  </div>
                </div>
                <button
                  type="button"
                  className="btn-secondary self-start px-2"
                  aria-label="Quitar condición"
                  onClick={() =>
                    update({ rules: { ...filters.rules, conditions: filters.rules.conditions.filter((_, i) => i !== index) } })
                  }
                >
                  <Trash2 className="size-4" aria-hidden="true" />
                </button>
              </div>
            ))}
            <button
              type="button"
              className="btn-secondary"
              disabled={filters.rules.conditions.length >= 30}
              onClick={() =>
                update({
                  rules: {
                    ...filters.rules,
                    conditions: [...filters.rules.conditions, { field: "score.priority", operator: ">=", value: "70" }],
                  },
                })
              }
            >
              <Plus className="size-4" aria-hidden="true" />
              Condición
            </button>
          </div>

          <label className="field">
            Grupo de control (%)
            <input
              className="input"
              type="number"
              min={0}
              max={50}
              value={filters.holdout_percent}
              onChange={(event) => update({ holdout_percent: Math.max(0, Math.min(50, Number(event.target.value) || 0)) })}
            />
            <span className="text-xs text-muted">
              Una parte de la población no recibe la campaña, para medir cuánto compra de más quien sí la recibe.
            </span>
          </label>

          <button
            type="button"
            className="btn-secondary w-full"
            onClick={() => update({ ...EMPTY_AUDIENCE, channel: filters.channel })}
          >
            Limpiar filtros
          </button>
        </div>
      </Panel>

      <Panel
        title="Población"
        description="Se recalcula al cambiar los filtros."
        className={`relative ${fill ? "xl:flex xl:min-h-0 xl:flex-col" : ""}`}
        bodyClassName={fill ? "xl:flex xl:min-h-0 xl:flex-1 xl:flex-col" : ""}
        actions={
          canManage && (
            <ActionButton
              type="button"
              className="btn-secondary"
              pending={download.pending}
              pendingLabel="Generando…"
              disabled={!preview || preview.recipients === 0}
              icon={<Download className="size-4" aria-hidden="true" />}
              onClick={() => void downloadCsv()}
            >
              Descargar CSV
            </ActionButton>
          )
        }
      >
        <LoadingOverlay show={loading && preview !== null} />
        {previewError && (
          <div className="px-6 pt-4">
            <Notice tone="error">{previewError}</Notice>
          </div>
        )}
        {!preview ? (
          <div className="p-6">
            <EmptyState icon={<Users className="size-5" />} title="Calculando la población…" />
          </div>
        ) : (
          <>
            <dl className="grid gap-3 border-b border-line px-6 py-4 sm:grid-cols-4">
              {[
                { label: "Cumplen los filtros", value: preview.matched, help: "Cuentas que cumplen los filtros." },
                { label: "Recibirán la campaña", value: preview.recipients, help: "Van en el CSV para Bridge." },
                { label: "Grupo de control", value: preview.holdout, help: "No reciben la campaña." },
                { label: "Excluidas", value: preview.excluded_total, help: "Ver motivos abajo." },
              ].map((item) => (
                <div key={item.label}>
                  <dt className="text-xs text-muted">{item.label}</dt>
                  <dd className="font-serif text-2xl text-ink">{item.value.toLocaleString("es-CO")}</dd>
                  <dd className="text-xs text-muted">{item.help}</dd>
                </div>
              ))}
            </dl>
            {preview.recipients > preview.bridge_limit && (
              <div className="px-6 pt-4">
                <Notice tone="error">
                  Bridge acepta hasta {preview.bridge_limit.toLocaleString("es-CO")} destinatarios por campaña. Ajusta los filtros
                  o divide la población en varias campañas.
                </Notice>
              </div>
            )}
            {preview.excluded_total > 0 && options && (
              <ul className="flex flex-wrap gap-2 border-b border-line px-6 py-3 text-xs">
                {Object.entries(preview.excluded)
                  .filter(([, count]) => count > 0)
                  .map(([reason, count]) => (
                    <li key={reason} className="badge bg-canvas text-muted">
                      {options.reasons[reason] ?? reason}: {count.toLocaleString("es-CO")}
                    </li>
                  ))}
              </ul>
            )}
            {preview.sample.length === 0 ? (
              <div className="p-6">
                <EmptyState icon={<Users className="size-5" />} title="Nadie cumple estos filtros con un contacto autorizado">
                  Prueba con menos filtros o revisa el consentimiento de los contactos para este canal.
                </EmptyState>
              </div>
            ) : (
              <div className={`table-scroll-capped ${fill ? "xl:max-h-none xl:min-h-0 xl:flex-1" : ""}`}>
                <table className="table">
                  <thead>
                    <tr>
                      <th>Contacto</th>
                      <th>{addressLabel}</th>
                      {columns.map((column) => (
                        <th key={column.key}>{column.label}</th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {preview.sample.map((row) => (
                      <tr key={row.account_id}>
                        <td>
                          <span className="font-medium text-ink">{row.contact_name || row.values.nombre}</span>
                          {row.account_name.toLowerCase() !== (row.contact_name || row.values.nombre).toLowerCase() && (
                            <span className="block text-xs text-muted">{row.account_name}</span>
                          )}
                        </td>
                        <td className="whitespace-nowrap">{row.address}</td>
                        {columns.map((column) => (
                          <td key={column.key}>{row.values[column.key] || "—"}</td>
                        ))}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
            {meta && (
              <Pager
                page={meta.page}
                lastPage={meta.last_page}
                total={meta.total}
                noun="destinatarios"
                loading={loading}
                onPage={(page) => void load(page)}
              />
            )}
            {fill ? (
              <details className="shrink-0 border-t border-line">
                <summary className="cursor-pointer px-6 py-3 text-xs font-medium text-muted hover:text-ink">
                  Quién entra, quién queda fuera y qué lleva el CSV
                </summary>
                {notesList}
              </details>
            ) : (
              notesList
            )}
          </>
        )}
      </Panel>
    </div>
  );
}
