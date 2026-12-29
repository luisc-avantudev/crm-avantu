"use client";

import { ArrowLeft, CircleCheck, GitMerge } from "lucide-react";
import Link from "next/link";
import { useCallback, useEffect, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, SkeletonRows } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { errorMessage, requestApi } from "@/lib/api/client";
import { type DuplicateGroup, type DuplicatePage, duplicatesLabel, mergeable } from "@/lib/duplicates";
import { formatDate } from "@/lib/format";
import { useAction } from "@/lib/useAction";

function DuplicatesScreen() {
  const canManage = useCan("accounts.manage");
  const { tenant } = useTenantSession();
  const [result, setResult] = useState<DuplicatePage | null>(null);
  const [page, setPage] = useState(1);
  const [loadError, setLoadError] = useState("");
  /** The account the person chose to keep, by document; the first one (most purchases) by default. */
  const [kept, setKept] = useState<Record<string, number>>({});
  const [merging, setMerging] = useState<DuplicateGroup | null>(null);
  const mergeAction = useAction();

  const load = useCallback(async () => {
    try {
      const next = await requestApi<DuplicatePage>(`/accounts/duplicates?per_page=20&page=${page}`);
      // Merging the last ones of the last page leaves it empty: go back to one that exists.
      if (next.data.length === 0 && page > 1) setPage(Math.max(1, next.meta.last_page));
      else setResult(next);
      setLoadError("");
    } catch (caught) {
      setLoadError(errorMessage(caught, "No se pudieron cargar los duplicados."));
    }
  }, [page]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const keepId = (group: DuplicateGroup) => kept[group.document_number] ?? group.accounts[0].id;
  const survivor = merging?.accounts.find((account) => account.id === keepId(merging));
  const removed = merging ? mergeable(merging, keepId(merging)) : [];

  async function merge() {
    if (!survivor) return;
    await mergeAction.run(
      async () => {
        for (const account of removed) {
          await requestApi(`/accounts/${survivor.id}/merge`, {
            method: "POST",
            body: JSON.stringify({ duplicate_account_id: account.id }),
          });
        }
      },
      { success: `Todo quedó en la cuenta ${survivor.name}.`, fallback: "No se pudieron fusionar las cuentas." },
    );
    // Also after a failure (the notice says why): some of the accounts may be merged already.
    setMerging(null);
    await load();
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Clientes duplicados"
        description="Cuentas con el mismo número de documento, sin importar puntos, guiones ni espacios."
        actions={
          <Link href="/cuentas" className="btn-secondary">
            <ArrowLeft className="size-4" aria-hidden="true" /> Volver a Cuentas
          </Link>
        }
      />

      {loadError && (
        <p className="error-text" role="alert">
          {loadError}
        </p>
      )}

      {result === null && !loadError && (
        <Panel bodyClassName="">
          <table className="table">
            <tbody>
              <SkeletonRows columns={5} />
            </tbody>
          </table>
        </Panel>
      )}

      {result?.data.length === 0 && (
        <EmptyState icon={<CircleCheck className="size-6" aria-hidden="true" />} title="No hay documentos repetidos">
          Cada cliente con documento tiene una sola cuenta.
        </EmptyState>
      )}

      {result && result.meta.total > 0 && (
        <p className="text-sm text-muted">
          {duplicatesLabel(result.meta.total)}
          {canManage && " Elige en cada uno la cuenta que se conserva; viene marcada la que tiene más compras."}
        </p>
      )}

      {result?.data.map((group) => (
        <Panel
          key={group.document_number}
          title={`Documento ${group.document_number}`}
          description={`${group.accounts.length} cuentas`}
          bodyClassName="table-scroll"
          actions={
            canManage && (
              <button
                type="button"
                className="btn-secondary"
                disabled={mergeable(group, keepId(group)).length === 0}
                title={
                  mergeable(group, keepId(group)).length === 0 ? "Una persona y una empresa no se pueden fusionar" : undefined
                }
                onClick={() => setMerging(group)}
              >
                <GitMerge className="size-4" aria-hidden="true" /> Fusionar
              </button>
            )
          }
        >
          <table className="table">
            <thead>
              <tr>
                {canManage && <th>Conservar</th>}
                <th>Cuenta</th>
                <th>Tipo</th>
                <th>Documento</th>
                <th>Correo</th>
                <th>Teléfono</th>
                <th>Compras</th>
                <th>Última compra</th>
              </tr>
            </thead>
            <tbody>
              {group.accounts.map((account) => (
                <tr key={account.id}>
                  {canManage && (
                    <td>
                      <input
                        type="radio"
                        name={`keep-${group.document_number}`}
                        className="size-4 accent-brand-700"
                        checked={keepId(group) === account.id}
                        onChange={() => setKept((current) => ({ ...current, [group.document_number]: account.id }))}
                        aria-label={`Conservar ${account.name}`}
                      />
                    </td>
                  )}
                  <td>
                    <Link href={`/cuentas?cuenta=${account.id}`} className="font-semibold text-brand-800 hover:underline">
                      {account.name}
                    </Link>
                  </td>
                  <td>{account.type === "person" ? "Persona" : "Empresa"}</td>
                  <td>{[account.document_type?.toUpperCase(), account.document_number].filter(Boolean).join(" · ")}</td>
                  <td className="text-muted">{account.email || "—"}</td>
                  <td className="text-muted">{account.phone || "—"}</td>
                  <td>{account.orders_count}</td>
                  <td>{account.last_order_at ? formatDate(account.last_order_at, tenant) : "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </Panel>
      ))}

      {result && result.meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm text-muted">
          <span>
            Página {result.meta.current_page} de {result.meta.last_page}
          </span>
          <div className="flex gap-2">
            <button type="button" className="btn-secondary px-3 py-1.5" disabled={page <= 1} onClick={() => setPage(page - 1)}>
              Anterior
            </button>
            <button
              type="button"
              className="btn-secondary px-3 py-1.5"
              disabled={page >= result.meta.last_page}
              onClick={() => setPage(page + 1)}
            >
              Siguiente
            </button>
          </div>
        </div>
      )}

      <Modal
        open={merging !== null}
        onClose={() => setMerging(null)}
        busy={mergeAction.pending}
        title="Fusionar cuentas duplicadas"
        description={survivor ? `Se conserva ${survivor.name}.` : undefined}
      >
        <div className="space-y-4">
          <p className="text-sm">
            Las compras, contactos, actividades, mensajes y demás registros de{" "}
            <strong>{removed.map((account) => account.name).join(", ")}</strong> pasan a la cuenta que se conserva. Sus datos solo
            llenan lo que esté vacío en ella.
          </p>
          <p className="text-sm text-amber-800">
            {removed.length === 1 ? "La otra ficha se elimina" : `Las otras ${removed.length} fichas se eliminan`} y no se puede
            deshacer.
          </p>
          <ModalActions>
            <button type="button" className="btn-secondary" disabled={mergeAction.pending} onClick={() => setMerging(null)}>
              Cancelar
            </button>
            <ActionButton type="button" pending={mergeAction.pending} pendingLabel="Fusionando…" onClick={() => void merge()}>
              Fusionar cuentas
            </ActionButton>
          </ModalActions>
        </div>
      </Modal>
    </div>
  );
}

export default function DuplicatesPage() {
  return (
    <RequirePermission permission="accounts.view">
      <DuplicatesScreen />
    </RequirePermission>
  );
}
