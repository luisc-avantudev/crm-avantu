"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";

import { ActionButton, SkeletonRows } from "@/components/ui/feedback";
import { Notice, Panel } from "@/components/ui/PageHeader";
import { errorMessage, requestApi } from "@/lib/api/client";
import { type CategoryCycle, inheritedValue } from "@/lib/cycles";

type CycleSettings = { minimum_days: number; categories: CategoryCycle[] };
type Field = "cycle_days" | "reminder_days" | "minimum_days";

const COLUMNS: { field: Field; label: string; help: string; min: number; max: number }[] = [
  {
    field: "cycle_days",
    label: "Ciclo (días)",
    help: "Cada cuánto se recompra, si el producto no tiene su propio ciclo.",
    min: 1,
    max: 3650,
  },
  {
    field: "reminder_days",
    label: "Aviso (días antes)",
    help: "Cuántos días antes de la fecha estimada se avisa.",
    min: 0,
    max: 3650,
  },
  { field: "minimum_days", label: "Mínimo (días)", help: "Un promedio menor se descarta en esta categoría.", min: 0, max: 365 },
];

/** Default cycles per category and subcategory, and the shortest average that is believed. */
export function CycleSettingsPanel({ canManage, onSaved }: { canManage: boolean; onSaved: () => Promise<unknown> }) {
  const [settings, setSettings] = useState<CycleSettings | null>(null);
  const [error, setError] = useState("");
  const [search, setSearch] = useState("");
  const [saving, setSaving] = useState(false);

  // Only the latest load may fill the form: a late answer would erase what was typed.
  const latestLoad = useRef(0);
  const load = useCallback(async () => {
    const id = ++latestLoad.current;
    try {
      const result = await requestApi<{ data: CycleSettings }>("/insights/cycle-settings");
      if (id !== latestLoad.current) return;
      setSettings(result.data);
      setError("");
    } catch (caught) {
      if (id !== latestLoad.current) return;
      setError(errorMessage(caught, "No se pudieron cargar los ciclos por categoría."));
    }
  }, []);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const change = (path: string, field: Field, value: string) =>
    setSettings(
      (current) =>
        current && {
          ...current,
          categories: current.categories.map((item) =>
            item.path === path ? { ...item, [field]: value === "" ? null : Number(value) } : item,
          ),
        },
    );

  const save = async () => {
    if (!settings) return;
    setSaving(true);
    try {
      const result = await requestApi<{ data: CycleSettings }>("/insights/cycle-settings", {
        method: "PUT",
        body: JSON.stringify({
          minimum_days: settings.minimum_days,
          categories: settings.categories
            .filter((item) => item.cycle_days !== null || item.reminder_days !== null || item.minimum_days !== null)
            .map(({ path, cycle_days, reminder_days, minimum_days }) => ({ path, cycle_days, reminder_days, minimum_days })),
        }),
      });
      setSettings(result.data);
      await requestApi("/insights/recalculate", { method: "POST" });
      await onSaved();
      toast.success("Ciclos guardados y recalculados.");
    } catch (caught) {
      toast.error(errorMessage(caught, "No se guardaron los ciclos."));
    } finally {
      setSaving(false);
    }
  };

  const term = search.trim().toLowerCase();
  const rows = settings?.categories.filter((item) => item.path.toLowerCase().includes(term));

  return (
    <Panel className="screen-fill" bodyClassName="screen-fill-body">
      {error && (
        <Notice tone="error">
          {error}{" "}
          <button type="button" className="underline" onClick={() => void load()}>
            Reintentar
          </button>
        </Notice>
      )}
      <div className="flex shrink-0 flex-wrap items-center gap-4 border-b border-line px-5 py-3">
        <label className="w-52 text-sm">
          Ciclo mínimo general (días)
          <input
            className="input mt-1 block"
            type="number"
            min={0}
            max={365}
            disabled={!canManage || settings === null}
            value={settings?.minimum_days ?? ""}
            onChange={(event) => {
              const minimum = Number(event.target.value);
              setSettings((current) => current && { ...current, minimum_days: minimum });
            }}
          />
        </label>
        <p className="max-w-2xl flex-1 text-xs text-muted">
          Si un cliente compra un producto, en promedio, cada menos días que el mínimo, ese promedio no se usa: se toma el ciclo
          del producto o, si no tiene, el de su categoría. Con 0 no se descarta ninguno. Una subcategoría vacía hereda el valor de
          la categoría que la contiene (en gris).
        </p>
        <input
          className="input w-52"
          type="search"
          aria-label="Buscar categoría"
          placeholder="Buscar categoría…"
          value={search}
          onChange={(event) => setSearch(event.target.value)}
        />
        {canManage && (
          <ActionButton
            type="button"
            pending={saving}
            pendingLabel="Guardando…"
            disabled={saving || settings === null}
            onClick={() => void save()}
          >
            Guardar y recalcular
          </ActionButton>
        )}
      </div>
      <div className="table-scroll">
        <table className="table">
          <thead>
            <tr>
              <th>Categoría</th>
              <th>Productos</th>
              {COLUMNS.map((column) => (
                <th key={column.field} title={column.help}>
                  {column.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {!settings && !error && <SkeletonRows columns={5} />}
            {settings &&
              rows?.map((item) => (
                <tr key={item.path}>
                  <td title={item.path} style={{ paddingLeft: `${item.level * 1.25}rem` }}>
                    <span className={item.level === 1 ? "font-semibold" : ""}>{item.name}</span>
                  </td>
                  <td>{item.products}</td>
                  {COLUMNS.map((column) => {
                    const inherited =
                      inheritedValue(settings.categories, item.path, column.field) ??
                      (column.field === "minimum_days" ? settings.minimum_days : null);
                    return (
                      <td key={column.field}>
                        <input
                          className="input w-28"
                          type="number"
                          min={column.min}
                          max={column.max}
                          disabled={!canManage}
                          aria-label={`${column.label} de ${item.path}`}
                          placeholder={inherited === null ? "—" : String(inherited)}
                          value={item[column.field] ?? ""}
                          onChange={(event) => change(item.path, column.field, event.target.value)}
                        />
                      </td>
                    );
                  })}
                </tr>
              ))}
            {rows?.length === 0 && (
              <tr>
                <td colSpan={5} className="py-8 text-center text-muted">
                  {term ? "Ninguna categoría con ese nombre." : "El catálogo todavía no tiene categorías."}
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>
    </Panel>
  );
}
