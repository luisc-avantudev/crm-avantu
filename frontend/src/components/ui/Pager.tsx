"use client";

import { Spinner } from "./feedback";

/**
 * Footer of a paginated list: "Página X de Y · N items", a "Consultando…"
 * spinner while the next page loads, and Anterior / Siguiente (disabled while
 * loading, so repeated clicks don't queue requests).
 */
export function Pager({
  page,
  lastPage,
  total,
  noun,
  loading = false,
  onPage,
}: {
  page: number;
  lastPage: number;
  total: number;
  noun: string;
  loading?: boolean;
  onPage: (page: number) => void;
}) {
  if (lastPage <= 1) return null;
  return (
    <div className="flex shrink-0 items-center justify-between gap-3 border-t border-line px-5 py-3 text-sm text-muted">
      <span className="flex items-center gap-2">
        Página {page} de {lastPage} · {total} {noun}
        {loading && (
          <span className="flex items-center gap-1.5 text-brand-700" role="status">
            <Spinner className="size-4" /> Consultando…
          </span>
        )}
      </span>
      <div className="flex gap-2">
        <button
          type="button"
          className="btn-secondary px-3 py-1.5"
          disabled={loading || page <= 1}
          onClick={() => onPage(page - 1)}
        >
          Anterior
        </button>
        <button
          type="button"
          className="btn-secondary px-3 py-1.5"
          disabled={loading || page >= lastPage}
          onClick={() => onPage(page + 1)}
        >
          Siguiente
        </button>
      </div>
    </div>
  );
}
