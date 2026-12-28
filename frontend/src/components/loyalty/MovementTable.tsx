"use client";

import Link from "next/link";
import type { ReactNode } from "react";

import { useTenantSession } from "@/components/session";
import { SkeletonRows } from "@/components/ui/feedback";
import { formatDateTime, formatMoney } from "@/lib/format";
import { type Movement, MOVEMENT_LABELS, MOVEMENT_TONES, movementDetail, signedPoints } from "@/lib/loyalty";

/** Points history, of one account or (with `showAccount`) of the whole company. */
export function MovementTable({ movements, showAccount = false, empty }: { movements: Movement[] | null; showAccount?: boolean; empty: ReactNode }) {
  const { tenant } = useTenantSession();
  const columns = showAccount ? 6 : 5;
  return (
    <table className="table">
      <thead>
        <tr>
          <th>Fecha</th>
          {showAccount && <th>Cliente</th>}
          <th>Movimiento</th>
          <th>Puntos</th>
          <th>Detalle</th>
          <th>Registrado por</th>
        </tr>
      </thead>
      <tbody>
        {movements === null && <SkeletonRows columns={columns} />}
        {movements?.map((movement) => (
          <tr key={movement.id}>
            <td className="whitespace-nowrap">{formatDateTime(movement.occurred_at, tenant)}</td>
            {showAccount && (
              <td>
                <Link className="font-medium text-brand-700 hover:underline" href={`/cuentas?cuenta=${movement.account_id}`}>
                  {movement.account_name ?? "Cuenta"}
                </Link>
              </td>
            )}
            <td>
              <span className={`rounded-full px-2.5 py-1 text-xs font-medium ${MOVEMENT_TONES[movement.type]}`}>{MOVEMENT_LABELS[movement.type]}</span>
            </td>
            <td className={`font-semibold tabular-nums ${movement.points < 0 ? "text-red-700" : "text-emerald-700"}`}>
              {signedPoints(movement.points, tenant.locale)}
            </td>
            <td>
              {movementDetail(movement) || "—"}
              {movement.purchase_amount !== null && (
                <span className="block text-xs text-muted">Compra de {formatMoney(Number(movement.purchase_amount), tenant)}</span>
              )}
            </td>
            <td>{movement.source === "esuite" ? "eSuite" : (movement.actor ?? "—")}</td>
          </tr>
        ))}
        {movements?.length === 0 && (
          <tr>
            <td colSpan={columns} className="py-8 text-center text-sm text-muted">
              {empty}
            </td>
          </tr>
        )}
      </tbody>
    </table>
  );
}
