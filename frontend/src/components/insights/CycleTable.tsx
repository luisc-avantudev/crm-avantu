"use client";

import { SkeletonRows } from "@/components/ui/feedback";
import { CYCLE_PATTERNS, daysUntil, patternDescription, patternLabel, variationLabel } from "@/lib/cycles";
import { formatDate, type RegionalSettings } from "@/lib/format";

export type Cycle = {
  id: number;
  purchase_count: number;
  average_days: string | null;
  standard_deviation_days: string | null;
  pattern: string;
  average_discarded: boolean;
  cycle_source: string;
  cycle_days: number | null;
  next_estimated_at: string | null;
  habitual_brand: string | null;
  habitual_presentation: string | null;
  brand_changed: boolean;
  presentation_changed: boolean;
  substitute_changed: boolean;
  account: { id: number; name: string };
  product: { id: number; name: string; sku: string | null };
};

const PATTERN_TONES: Record<string, string> = {
  regular: "bg-emerald-50 text-emerald-700",
  irregular: "bg-amber-50 text-amber-800",
  insufficient_data: "bg-slate-100 text-slate-600",
};

/** What each pattern means, above the table. */
function PatternLegend() {
  return (
    <dl className="flex shrink-0 flex-wrap gap-x-5 gap-y-1 border-b border-line bg-canvas/60 px-5 py-2 text-xs text-muted">
      {CYCLE_PATTERNS.map((item) => (
        <div key={item.value} className="flex items-center gap-1.5">
          <dt>
            <span className={`rounded-full px-2 py-0.5 font-semibold whitespace-nowrap ${PATTERN_TONES[item.value]}`}>
              {item.label}
            </span>
          </dt>
          <dd>{item.description}</dd>
        </div>
      ))}
    </dl>
  );
}

function NextDate({ date, settings }: { date: string | null; settings: RegionalSettings }) {
  const days = daysUntil(date);
  if (!date || days === null) return <>—</>;
  const note = days < 0 ? `vencida hace ${-days} d` : days === 0 ? "hoy" : `en ${days} d`;
  return (
    <>
      {formatDate(date, settings)}
      <small className={`block ${days < 0 ? "font-medium text-red-700" : "text-muted"}`}>{note}</small>
    </>
  );
}

/**
 * Purchase cycles per account and product: the account's own average once it
 * has three purchases (and it is not below the minimum), else the cycle
 * configured in the product or in its category.
 */
export function CycleTable({
  cycles,
  settings,
  showAccount = true,
  emptyText,
  className = "overflow-x-auto",
}: {
  cycles: Cycle[] | null;
  settings: RegionalSettings;
  showAccount?: boolean;
  emptyText: string;
  /** Classes of the scroll box around the table (`table-scroll` for an inner scroll). */
  className?: string;
}) {
  const columns = showAccount ? 8 : 7;
  return (
    <>
      <PatternLegend />
      <div className={className}>
        <table className="table">
          <thead>
            <tr>
              {showAccount && <th>Cuenta</th>}
              <th>Producto</th>
              <th title="Días distintos en que compró el producto: varias facturas del mismo día cuentan como una.">Compras</th>
              <th title="Con tres compras o más se usa el promedio del cliente; antes, o si el promedio es menor al mínimo, el ciclo del producto o de su categoría.">
                Cada cuánto compra
              </th>
              <th>Patrón</th>
              <th>Próxima compra estimada</th>
              <th>Marca / presentación</th>
              <th>Cambios</th>
            </tr>
          </thead>
          <tbody>
            {cycles === null && <SkeletonRows columns={columns} />}
            {cycles?.map((cycle) => {
              const variation = variationLabel(cycle.standard_deviation_days);
              const fromHistory = cycle.cycle_source === "history" && cycle.average_days;
              return (
                <tr key={cycle.id}>
                  {showAccount && <td className="font-medium">{cycle.account?.name}</td>}
                  <td>
                    {cycle.product?.name}
                    {cycle.product?.sku && <small className="block text-muted">{cycle.product.sku}</small>}
                  </td>
                  <td>{cycle.purchase_count}</td>
                  <td>
                    {fromHistory ? (
                      <>
                        {Number(cycle.average_days).toFixed(1)} días
                        {variation && <small className="block whitespace-nowrap text-muted">{variation}</small>}
                      </>
                    ) : cycle.cycle_days ? (
                      <>
                        {cycle.cycle_days} días
                        <small className="block whitespace-nowrap text-muted">
                          {cycle.cycle_source === "category_default" ? "ciclo de la categoría" : "ciclo del producto"}
                        </small>
                      </>
                    ) : (
                      "—"
                    )}
                    {cycle.average_discarded && (
                      <small className="block whitespace-nowrap text-amber-800" title="Menor al ciclo mínimo configurado.">
                        promedio de {Number(cycle.average_days).toFixed(1)} días descartado
                      </small>
                    )}
                  </td>
                  <td>
                    <span
                      title={patternDescription(cycle.pattern)}
                      className={`rounded-full px-2 py-0.5 text-xs font-semibold whitespace-nowrap ${PATTERN_TONES[cycle.pattern] ?? "bg-slate-100 text-slate-600"}`}
                    >
                      {patternLabel(cycle.pattern)}
                    </span>
                  </td>
                  <td>
                    <NextDate date={cycle.next_estimated_at} settings={settings} />
                  </td>
                  <td>{[cycle.habitual_brand, cycle.habitual_presentation].filter(Boolean).join(" · ") || "—"}</td>
                  <td>
                    {[
                      cycle.brand_changed && "marca",
                      cycle.presentation_changed && "presentación",
                      cycle.substitute_changed && "sustituto",
                    ]
                      .filter(Boolean)
                      .join(", ") || "—"}
                  </td>
                </tr>
              );
            })}
            {cycles?.length === 0 && (
              <tr>
                <td colSpan={columns} className="py-8 text-center text-muted">
                  {emptyText}
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>
    </>
  );
}
