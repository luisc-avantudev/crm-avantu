"use client";

import { useEffect, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { api, type Schemas, tenantParams, unwrap } from "@/lib/api/client";
import { formatDateTime } from "@/lib/format";

type Activity = Schemas["ActivityResource"];

function AuditScreen() {
  const { tenant } = useTenantSession();
  const [entries, setEntries] = useState<Activity[] | null>(null);

  useEffect(() => {
    void api
      .GET("/audit-log", { params: { ...tenantParams(), query: { per_page: 100 } } })
      .then(unwrap)
      .then((result) => setEntries(result.data));
  }, []);

  return (
    <>
      <PageHeader title="Auditoría" description="Cambios hechos en tu empresa: quién, qué y cuándo." />
      <Panel bodyClassName="overflow-x-auto">
        {entries === null ? (
          <p className="p-6 text-sm text-muted">Cargando…</p>
        ) : entries.length === 0 ? (
          <p className="p-6 text-sm text-muted">Aún no hay movimientos registrados.</p>
        ) : (
          <table className="table">
            <thead>
              <tr>
                <th>Fecha</th>
                <th>Quién</th>
                <th>Qué</th>
                <th>Evento</th>
              </tr>
            </thead>
            <tbody>
              {entries.map((entry) => (
                <tr key={entry.id}>
                  <td className="whitespace-nowrap text-muted">{entry.created_at ? formatDateTime(entry.created_at, tenant) : ""}</td>
                  <td className="font-medium">{entry.causer?.name ?? "Sistema"}</td>
                  <td>{entry.description}</td>
                  <td>
                    <span className="rounded-full bg-brand-50 px-2.5 py-0.5 font-mono text-xs text-brand-800">{entry.event}</span>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Panel>
    </>
  );
}

export default function AuditPage() {
  return (
    <RequirePermission permission="audit.view">
      <AuditScreen />
    </RequirePermission>
  );
}
