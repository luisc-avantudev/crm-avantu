"use client";

import { Gift, Pencil, Plus } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useState } from "react";

import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError, SkeletonRows } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Panel } from "@/components/ui/PageHeader";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatMoney, formatNumber } from "@/lib/format";
import type { Reward } from "@/lib/loyalty";
import { useAction } from "@/lib/useAction";

/** The rewards points are redeemed for. They are turned off, not deleted: the history names them. */
export function RewardsTab() {
  const { tenant } = useTenantSession();
  const canEdit = useCan("settings.manage");
  const [rewards, setRewards] = useState<Reward[] | null>(null);
  const [error, setError] = useState("");
  const [editing, setEditing] = useState<Reward | "new" | null>(null);
  const action = useAction();
  const current = editing === "new" ? null : editing;

  const load = useCallback(async () => {
    try {
      setRewards((await requestApi<{ data: Reward[] }>("/loyalty/rewards")).data);
      setError("");
    } catch (caught) {
      setError(errorMessage(caught, "No se pudieron cargar los premios."));
    }
  }, []);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  function open(reward: Reward | "new") {
    action.clearError();
    setEditing(reward);
  }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const value = (name: string) => String(form.get(name) ?? "").trim() || null;
    const worth = value("value");
    const body = {
      name: value("name"),
      points: Number(form.get("points")),
      value: worth === null ? null : Number(worth),
      product_code: value("product_code"),
      is_active: form.get("is_active") === "on",
    };
    const ok = await action.run(
      () => requestApi(current ? `/loyalty/rewards/${current.id}` : "/loyalty/rewards", { method: current ? "PATCH" : "POST", body: JSON.stringify(body) }),
      { success: "Premio guardado." },
    );
    if (ok) {
      setEditing(null);
      await load();
    }
  }

  const fieldError = (field: string) => action.error?.field(field);
  return (
    <Panel
      className="screen-fill"
      bodyClassName="screen-fill-body p-6"
      title="Premios"
      description="Lo que el cliente se lleva a cambio de sus puntos."
      actions={
        canEdit && (
          <button type="button" className="btn-primary" onClick={() => open("new")}>
            <Plus className="size-4" aria-hidden="true" /> Nuevo premio
          </button>
        )
      }
    >
      {error && (
        <p className="error-text mb-3" role="alert">
          {error}
        </p>
      )}
      <div className="table-scroll">
        <table className="table">
          <thead>
            <tr>
              <th>Premio</th>
              <th>Puntos</th>
              <th>Valor</th>
              <th>Código en eSuite</th>
              <th>Estado</th>
              {canEdit && <th />}
            </tr>
          </thead>
          <tbody>
            {rewards === null && !error && <SkeletonRows columns={canEdit ? 6 : 5} />}
            {rewards?.map((reward) => (
              <tr key={reward.id}>
                <td className="font-medium">{reward.name}</td>
                <td className="tabular-nums">{formatNumber(reward.points, tenant)}</td>
                <td>{reward.value === null ? "—" : formatMoney(Number(reward.value), tenant)}</td>
                <td>{reward.product_code ?? "—"}</td>
                <td>
                  <span className={`rounded-full px-2.5 py-1 text-xs font-medium ${reward.is_active ? "bg-emerald-50 text-emerald-700" : "bg-slate-100 text-slate-600"}`}>
                    {reward.is_active ? "Activo" : "Inactivo"}
                  </span>
                </td>
                {canEdit && (
                  <td>
                    <button type="button" className="btn-secondary px-2.5 py-1.5" onClick={() => open(reward)}>
                      <Pencil className="size-4" aria-hidden="true" /> Editar
                    </button>
                  </td>
                )}
              </tr>
            ))}
            {rewards?.length === 0 && (
              <tr>
                <td colSpan={canEdit ? 6 : 5} className="py-10">
                  <EmptyState icon={<Gift className="size-6" aria-hidden="true" />} title="Sin premios">
                    Agrega los premios con los puntos que cuesta cada uno. Mientras tanto se pueden redimir puntos escribiendo la cantidad.
                  </EmptyState>
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>
      <Modal open={editing !== null} onClose={() => setEditing(null)} busy={action.pending} title={current ? "Editar premio" : "Nuevo premio"}>
        <form className="grid gap-4 sm:grid-cols-2" onSubmit={(event) => void submit(event)}>
          <label className="field sm:col-span-2">
            Nombre
            <input className="input" name="name" required maxLength={160} defaultValue={current?.name ?? ""} />
            <FieldError message={fieldError("name")} />
          </label>
          <label className="field">
            Puntos que cuesta
            <input className="input" name="points" type="number" min={1} step={1} required defaultValue={current?.points ?? ""} />
            <FieldError message={fieldError("points")} />
          </label>
          <label className="field">
            Valor de referencia (opcional)
            <input className="input" name="value" type="number" min={0} step="any" defaultValue={current?.value ?? ""} />
            <FieldError message={fieldError("value")} />
          </label>
          <label className="field sm:col-span-2">
            Código del producto en eSuite (opcional)
            <input className="input" name="product_code" maxLength={100} defaultValue={current?.product_code ?? ""} />
            <span className="text-xs font-normal text-muted">
              Si una factura de eSuite trae este código con valor $0, los puntos se descuentan solos. Déjalo vacío si las redenciones se registran a mano en el CRM, para no descontarlas dos veces.
            </span>
            <FieldError message={fieldError("product_code")} />
          </label>
          <label className="flex items-center gap-2 text-sm sm:col-span-2">
            <input type="checkbox" name="is_active" defaultChecked={current?.is_active ?? true} />
            Activo: se puede redimir
          </label>
          <div className="sm:col-span-2">
            <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
              <button type="button" className="btn-secondary" onClick={() => setEditing(null)} disabled={action.pending}>
                Cancelar
              </button>
              <ActionButton pending={action.pending} pendingLabel="Guardando…">
                Guardar
              </ActionButton>
            </ModalActions>
          </div>
        </form>
      </Modal>
    </Panel>
  );
}
