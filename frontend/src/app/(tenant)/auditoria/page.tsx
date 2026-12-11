"use client";

import { useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { SkeletonRows } from "@/components/ui/feedback";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { api, errorMessage, type Schemas, tenantParams, unwrap } from "@/lib/api/client";
import { formatDateTime } from "@/lib/format";

type Activity = Schemas["ActivityResource"];

function AuditScreen() {
  const { tenant } = useTenantSession();
  const [entries, setEntries] = useState<Activity[] | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);

  const load = useCallback(async () => {
    setLoadFailed(false);
    try {
      const result = unwrap(await api.GET("/audit-log", { params: { ...tenantParams(), query: { per_page: 100 } } }));
      setEntries(result.data);
    } catch (caught) {
      setLoadFailed(true);
      toast.error(errorMessage(caught, "No se pudo cargar la auditoría."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  return (
    <div className="screen-fit space-y-6">
      <PageHeader title="Auditoría" description="Cambios hechos en tu empresa: quién, qué y cuándo." />
      <Panel className="screen-fill" bodyClassName="table-scroll">
        {loadFailed ? (
          <div className="flex items-center justify-between gap-4 p-6 text-sm text-muted">
            No se pudo cargar la auditoría.
            <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load()}>
              Reintentar
            </button>
          </div>
        ) : entries === null ? (
          <table className="table">
            <tbody>
              <SkeletonRows columns={4} rows={6} />
            </tbody>
          </table>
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
    </div>
  );
}

export default function AuditPage() {
  return (
    <RequirePermission permission="audit.view">
      <AuditScreen />
    </RequirePermission>
  );
}
