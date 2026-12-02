"use client";

import { useEffect, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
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
      <h1>Auditoría</h1>
      {entries === null ? (
        <p className="muted">Cargando…</p>
      ) : (
        <table>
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
                <td>{entry.created_at ? formatDateTime(entry.created_at, tenant) : ""}</td>
                <td>{entry.causer?.name ?? "Sistema"}</td>
                <td>{entry.description}</td>
                <td className="muted">{entry.event}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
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
