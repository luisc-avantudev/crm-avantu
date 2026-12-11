"use client";

import { useEffect, useState } from "react";

import { type Cycle, CycleTable } from "@/components/insights/CycleTable";
import { useTenantSession } from "@/components/session";
import { Panel } from "@/components/ui/PageHeader";
import { requestApi } from "@/lib/api/client";

/** The account's own purchase cycle with each product it buys (B2C). */
export function AccountCyclesPanel({ accountId, embedded = false }: { accountId: number; embedded?: boolean }) {
  const { tenant } = useTenantSession();
  const [cycles, setCycles] = useState<Cycle[] | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    requestApi<{ data: Cycle[] }>(`/insights/cycles?account_id=${accountId}&per_page=100`)
      .then((result) => setCycles(result.data))
      .catch(() => {
        setFailed(true);
        setCycles([]);
      });
  }, [accountId]);

  return (
    <Panel
      embedded={embedded}
      title="Ciclos de compra"
      description="Cada cuánto compra cada producto y cuándo debería volver. Se recalcula cada noche."
      bodyClassName="p-0"
    >
      <CycleTable
        cycles={cycles}
        settings={tenant}
        showAccount={false}
        emptyText={failed ? "No se pudieron cargar los ciclos." : "Esta cuenta todavía no tiene compras con ciclo."}
      />
    </Panel>
  );
}
