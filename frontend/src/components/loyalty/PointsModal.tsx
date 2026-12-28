"use client";

import { type FormEvent, useEffect, useState } from "react";
import { toast } from "sonner";

import { useTenantSession } from "@/components/session";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatMoney, formatNumber } from "@/lib/format";
import { type MovementType, pointsFor, type PointsRule, type Reward } from "@/lib/loyalty";
import { useAction } from "@/lib/useAction";

const TITLES: Record<MovementType, { title: string; description: string; save: string; success: string }> = {
  earn: {
    title: "Acumular puntos",
    description: "Escribe el valor de la compra y se calculan los puntos, o escribe los puntos directamente.",
    save: "Acumular",
    success: "Puntos acumulados.",
  },
  redeem: {
    title: "Redimir puntos",
    description: "Elige el premio que se lleva el cliente, o escribe cuántos puntos usa.",
    save: "Redimir",
    success: "Puntos redimidos.",
  },
  adjust: {
    title: "Corregir saldo",
    description: "Para arreglar un error. Con signo menos se descuentan puntos. El movimiento queda en el historial.",
    save: "Corregir",
    success: "Saldo corregido.",
  },
};

/** Registers a points movement by hand. Render it only while open: its fields start empty each time. */
export function PointsModal({
  accountId,
  type,
  balance,
  rule,
  onClose,
  onSaved,
}: {
  accountId: number;
  type: MovementType;
  balance: number;
  rule: PointsRule;
  onClose: () => void;
  onSaved: () => void;
}) {
  const { tenant } = useTenantSession();
  const action = useAction();
  const [points, setPoints] = useState("");
  const [rewards, setRewards] = useState<Reward[]>([]);
  const [rewardId, setRewardId] = useState("");
  const text = TITLES[type];
  const reward = rewards.find((item) => String(item.id) === rewardId);

  useEffect(() => {
    if (type !== "redeem") return;
    requestApi<{ data: Reward[] }>("/loyalty/rewards")
      .then((result) => setRewards(result.data.filter((item) => item.is_active)))
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudieron cargar los premios.")));
  }, [type]);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const value = (name: string) => String(form.get(name) ?? "").trim() || null;
    const amount = value("purchase_amount");
    const body = {
      type,
      ...(reward ? { reward_id: reward.id } : { points: Number(points) }),
      ...(amount === null ? {} : { purchase_amount: Number(amount) }),
      invoice_number: value("invoice_number"),
      note: value("note"),
    };
    const ok = await action.run(() => requestApi(`/accounts/${accountId}/points`, { method: "POST", body: JSON.stringify(body) }), {
      success: text.success,
    });
    if (ok) onSaved();
  }

  const error = (field: string) => action.error?.field(field);
  return (
    <Modal open onClose={onClose} busy={action.pending} title={text.title} description={text.description}>
      <form className="grid gap-4 sm:grid-cols-2" onSubmit={(event) => void submit(event)}>
        <p className="rounded-lg bg-canvas px-4 py-3 text-sm sm:col-span-2">
          Saldo actual: <strong>{formatNumber(balance, tenant)} puntos</strong>
          {type === "redeem" && <span className="text-muted"> · Se redime a partir de {formatNumber(rule.min_redeem_points, tenant)}</span>}
        </p>
        {type === "earn" && (
          <label className="field">
            Valor de la compra (opcional)
            <input
              className="input"
              name="purchase_amount"
              type="number"
              min={0}
              step="any"
              onChange={(event) => setPoints(event.target.value === "" ? "" : String(pointsFor(Number(event.target.value), rule.amount_per_point)))}
            />
            <span className="text-xs font-normal text-muted">1 punto por cada {formatMoney(rule.amount_per_point, tenant)}</span>
            <FieldError message={error("purchase_amount")} />
          </label>
        )}
        {type === "redeem" && (
          <div className="field">
            Premio
            <Select
              aria-label="Premio"
              value={rewardId}
              onChange={setRewardId}
              options={[
                { value: "", label: "Sin premio, escribir los puntos" },
                ...rewards.map((item) => ({ value: String(item.id), label: item.name, hint: `${formatNumber(item.points, tenant)} puntos` })),
              ]}
            />
            <FieldError message={error("reward_id")} />
          </div>
        )}
        <label className="field">
          Puntos
          <input
            className="input"
            type="number"
            step={1}
            min={type === "adjust" ? undefined : type === "redeem" ? rule.min_redeem_points : 1}
            required
            disabled={reward !== undefined}
            value={reward ? reward.points : points}
            onChange={(event) => setPoints(event.target.value)}
          />
          <FieldError message={error("points")} />
        </label>
        {type !== "adjust" && (
          <label className="field sm:col-span-2">
            Número de factura (opcional)
            <input className="input" name="invoice_number" maxLength={100} />
            <span className="text-xs font-normal text-muted">Con el número, la misma factura no se cuenta otra vez cuando llegue de eSuite.</span>
            <FieldError message={error("invoice_number")} />
          </label>
        )}
        <label className="field sm:col-span-2">
          {type === "adjust" ? "Motivo" : "Nota (opcional)"}
          <textarea className="input min-h-20" name="note" maxLength={1000} required={type === "adjust"} />
          <FieldError message={error("note")} />
        </label>
        <div className="sm:col-span-2">
          <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
            <button type="button" className="btn-secondary" onClick={onClose} disabled={action.pending}>
              Cancelar
            </button>
            <ActionButton pending={action.pending} pendingLabel="Guardando…">
              {text.save}
            </ActionButton>
          </ModalActions>
        </div>
      </form>
    </Modal>
  );
}
