"use client";

import { RefreshCw } from "lucide-react";
import { useCallback, useEffect, useState } from "react";

import { useTenantSession } from "@/components/session";
import { ActionButton, LoadingOverlay, SkeletonRows } from "@/components/ui/feedback";
import { Modal } from "@/components/ui/Modal";
import { Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDateTime } from "@/lib/format";
import { EVENT_STATUS, type LoyaltyEvent, type Page, prettyPayload, signedPoints } from "@/lib/loyalty";
import { useAction } from "@/lib/useAction";

const STATUS_OPTIONS = [{ value: "", label: "Todos los estados" }, ...Object.entries(EVENT_STATUS).map(([value, status]) => ({ value, label: status.label }))];

/** Every invoice event eSuite sent, what came of it and its body as received. */
export function EventsTab() {
  const { tenant } = useTenantSession();
  const [result, setResult] = useState<Page<LoyaltyEvent> | null>(null);
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [viewing, setViewing] = useState<LoyaltyEvent | null>(null);
  const retryAction = useAction();
  const [retrying, setRetrying] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setResult(await requestApi<Page<LoyaltyEvent>>(`/loyalty/events?page=${page}${status ? `&status=${status}` : ""}`));
      setError("");
    } catch (caught) {
      setError(errorMessage(caught, "No se pudieron cargar los eventos."));
    } finally {
      setLoading(false);
    }
  }, [page, status]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  async function retry(event: LoyaltyEvent) {
    setRetrying(event.id);
    await retryAction.run(() => requestApi(`/loyalty/events/${event.id}/retry`, { method: "POST" }), { success: "Evento procesado de nuevo." });
    setRetrying(null);
    await load();
  }

  return (
    <Panel
      className="screen-fill"
      bodyClassName="screen-fill-body p-0"
      title="Eventos de eSuite"
      description="Cada factura que envía eSuite se guarda tal como llegó."
      actions={
        <div className="w-56">
          <Select
            aria-label="Filtrar por estado"
            options={STATUS_OPTIONS}
            value={status}
            onChange={(value) => {
              setStatus(value);
              setPage(1);
            }}
          />
        </div>
      }
    >
      {error && (
        <p className="error-text px-6 pt-4" role="alert">
          {error}
        </p>
      )}
      <div className="table-scroll relative">
        <LoadingOverlay show={loading && result !== null} />
        <table className="table">
          <thead>
            <tr>
              <th>Recibido</th>
              <th>Factura</th>
              <th>Estado</th>
              <th>Resultado</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {result === null && !error && <SkeletonRows columns={5} />}
            {result?.data.map((event) => (
              <tr key={event.id}>
                <td className="whitespace-nowrap">{formatDateTime(event.received_at, tenant)}</td>
                <td>{event.invoice_number ?? "—"}</td>
                <td>
                  <span className={`rounded-full px-2.5 py-1 text-xs font-medium whitespace-nowrap ${EVENT_STATUS[event.status]?.className ?? ""}`}>
                    {EVENT_STATUS[event.status]?.label ?? event.status}
                  </span>
                </td>
                <td>
                  {event.movements?.map((movement) => (
                    <span key={movement.id} className="block">
                      {movement.account_name}: {signedPoints(movement.points, tenant.locale)} puntos
                    </span>
                  ))}
                  {event.detail && <span className="block text-sm text-muted">{event.detail}</span>}
                </td>
                <td>
                  <div className="flex justify-end gap-2">
                    {event.can_retry && (
                      <ActionButton
                        type="button"
                        className="btn-secondary px-2.5 py-1.5"
                        pending={retrying === event.id}
                        disabled={retrying !== null}
                        icon={<RefreshCw className="size-4" aria-hidden="true" />}
                        onClick={() => void retry(event)}
                      >
                        Reintentar
                      </ActionButton>
                    )}
                    <button type="button" className="btn-secondary px-2.5 py-1.5" onClick={() => setViewing(event)}>
                      Ver datos
                    </button>
                  </div>
                </td>
              </tr>
            ))}
            {result?.data.length === 0 && (
              <tr>
                <td colSpan={5} className="py-8 text-center text-sm text-muted">
                  {status ? "No hay eventos en ese estado." : "eSuite todavía no ha enviado facturas. La dirección para configurarlo está en Ajustes de puntos."}
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>
      {result && <Pager page={page} lastPage={result.meta.last_page} total={result.meta.total} noun="eventos" loading={loading} onPage={setPage} />}
      <Modal open={viewing !== null} onClose={() => setViewing(null)} size="lg" title="Datos recibidos" description="El evento tal como lo envió eSuite.">
        <pre className="max-h-[60vh] overflow-auto rounded-lg bg-brand-950 p-4 text-xs text-brand-50">{viewing ? prettyPayload(viewing.payload) : ""}</pre>
      </Modal>
    </Panel>
  );
}
