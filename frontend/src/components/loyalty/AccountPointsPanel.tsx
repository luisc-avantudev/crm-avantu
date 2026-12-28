"use client";

import { Gift, PencilLine, Plus } from "lucide-react";
import { useCallback, useEffect, useState } from "react";

import { useCan, useTenantSession } from "@/components/session";
import { LoadingOverlay } from "@/components/ui/feedback";
import { Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatMoney, formatNumber } from "@/lib/format";
import type { Movement, MovementType, Page, PointsRule } from "@/lib/loyalty";

import { MovementTable } from "./MovementTable";
import { PointsModal } from "./PointsModal";

type AccountPoints = Page<Movement> & { balance: number; rule: PointsRule };

/** Tab "Puntos" of an account: balance, manual movements and history. */
export function AccountPointsPanel({ accountId }: { accountId: number }) {
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const [result, setResult] = useState<AccountPoints | null>(null);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [editor, setEditor] = useState<MovementType | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setResult(await requestApi<AccountPoints>(`/accounts/${accountId}/points?page=${page}`));
      setError("");
    } catch (caught) {
      setError(errorMessage(caught, "No se pudieron cargar los puntos."));
    } finally {
      setLoading(false);
    }
  }, [accountId, page]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  function saved() {
    setEditor(null);
    if (page === 1) void load();
    else setPage(1);
  }

  const canRedeem = result !== null && result.balance >= result.rule.min_redeem_points;
  return (
    <Panel
      embedded
      title="Puntos"
      description={
        result
          ? `Gana 1 punto por cada ${formatMoney(result.rule.amount_per_point, tenant)} en compras y redime a partir de ${formatNumber(result.rule.min_redeem_points, tenant)}.`
          : "Cargando…"
      }
      bodyClassName="p-0"
      actions={
        canManage &&
        result && (
          <div className="flex flex-wrap gap-2">
            <button type="button" className="btn-ghost" onClick={() => setEditor("adjust")}>
              <PencilLine className="size-4" aria-hidden="true" /> Corregir saldo
            </button>
            <button
              type="button"
              className="btn-secondary"
              disabled={!canRedeem}
              title={canRedeem ? undefined : "El saldo no llega al mínimo para redimir"}
              onClick={() => setEditor("redeem")}
            >
              <Gift className="size-4" aria-hidden="true" /> Redimir
            </button>
            <button type="button" className="btn-primary" onClick={() => setEditor("earn")}>
              <Plus className="size-4" aria-hidden="true" /> Acumular
            </button>
          </div>
        )
      }
    >
      {error && (
        <p className="error-text px-6 pt-4" role="alert">
          {error}{" "}
          <button type="button" className="underline" onClick={() => void load()}>
            Reintentar
          </button>
        </p>
      )}
      <div className="border-b border-line bg-canvas/50 px-6 py-5">
        <p className="text-sm text-muted">Saldo disponible</p>
        <p className="font-display text-4xl font-semibold text-ink tabular-nums">{result ? formatNumber(result.balance, tenant) : "—"}</p>
      </div>
      <div className="relative">
        <LoadingOverlay show={loading && result !== null} />
        <div className="table-scroll-capped">
          <MovementTable movements={result?.data ?? null} empty="Este cliente todavía no tiene movimientos de puntos." />
        </div>
      </div>
      {result && (
        <Pager page={page} lastPage={result.meta.last_page} total={result.meta.total} noun="movimientos" loading={loading} onPage={setPage} />
      )}
      {editor && result && (
        <PointsModal accountId={accountId} type={editor} balance={result.balance} rule={result.rule} onClose={() => setEditor(null)} onSaved={saved} />
      )}
    </Panel>
  );
}
