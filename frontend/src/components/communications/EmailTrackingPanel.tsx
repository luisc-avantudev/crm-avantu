"use client";

import { useCallback, useEffect, useState } from "react";

import { ActionButton } from "@/components/ui/feedback";
import { Notice, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { ApiError, errorMessage, requestApi } from "@/lib/api/client";
import { TRACKING_WINDOWS, type TrackingPolicy } from "@/lib/emailTracking";
import { useAction } from "@/lib/useAction";

const PATH = "/communications/bridge/email-tracking";
const METRICS = [
  {
    key: "opens" as const,
    title: "Medir aperturas",
    help: "Bridge agrega una imagen invisible al correo. Es una estimación: algunos buzones la cargan solos y otros la bloquean.",
  },
  {
    key: "clicks" as const,
    title: "Medir clics",
    help: "Los enlaces pasan primero por Bridge. En las campañas con formulario no se miden, porque el enlace de cada cliente es personal.",
  },
];

/** Whether the company's email campaigns measure opens and clicks, and for how long. Bridge keeps it. */
export function EmailTrackingPanel({ canManage }: { canManage: boolean }) {
  const [saved, setSaved] = useState<TrackingPolicy | null>(null);
  const [draft, setDraft] = useState<TrackingPolicy | null>(null);
  const [error, setError] = useState("");
  const saving = useAction();

  const load = useCallback(async () => {
    try {
      const { data } = await requestApi<{ data: TrackingPolicy }>(PATH);
      setSaved(data);
      setDraft(data);
      setError("");
    } catch (caught) {
      setError(errorMessage(caught, "No se pudieron consultar las preferencias de seguimiento."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  async function save() {
    await saving.run(
      async () => {
        try {
          const { data } = await requestApi<{ data: TrackingPolicy }>(PATH, { method: "PATCH", body: JSON.stringify(draft) });
          setSaved(data);
          setDraft(data);
        } catch (caught) {
          // Someone else saved first: show their values before trying again.
          if (caught instanceof ApiError && caught.status === 409) await load();
          throw caught;
        }
      },
      { success: "Preferencias de seguimiento guardadas." },
    );
  }

  const changed =
    saved !== null &&
    draft !== null &&
    (draft.opens !== saved.opens || draft.clicks !== saved.clicks || draft.window_days !== saved.window_days);
  const locked = !canManage || saving.pending;

  return (
    <Panel
      title="Seguimiento de correos"
      description="Qué se mide en las campañas de correo que envíes desde ahora, por SMTP o por Mailrelay."
    >
      <div className="space-y-4 text-sm">
        {error && <Notice tone="error">{error}</Notice>}
        {!draft ? (
          !error && <p className="text-muted">Consultando…</p>
        ) : (
          <>
            <div className="grid gap-3 sm:grid-cols-2">
              {METRICS.map((metric) => (
                <label
                  key={metric.key}
                  className={`flex gap-3 rounded-xl border p-4 ${draft[metric.key] ? "border-brand-500 bg-brand-50" : "border-line"} ${locked ? "" : "cursor-pointer"}`}
                >
                  <input
                    type="checkbox"
                    className="mt-1"
                    checked={draft[metric.key]}
                    disabled={locked}
                    onChange={(event) => setDraft({ ...draft, [metric.key]: event.target.checked })}
                  />
                  <span>
                    <span className="block font-semibold text-ink">{metric.title}</span>
                    <span className="text-muted">{metric.help}</span>
                  </span>
                </label>
              ))}
            </div>
            <div className="flex flex-wrap items-end justify-between gap-3">
              <div className="field w-full sm:w-60">
                Medir después del envío durante
                <Select
                  aria-label="Días de medición"
                  disabled={locked || (!draft.opens && !draft.clicks)}
                  options={TRACKING_WINDOWS.map((days) => ({ value: String(days), label: `${days} días` }))}
                  value={String(draft.window_days)}
                  onChange={(days) => setDraft({ ...draft, window_days: Number(days) })}
                />
              </div>
              {canManage && (
                <ActionButton
                  type="button"
                  pending={saving.pending}
                  pendingLabel="Guardando…"
                  disabled={!changed}
                  onClick={() => void save()}
                >
                  Guardar seguimiento
                </ActionButton>
              )}
            </div>
            <p className="text-xs text-muted">Por SMTP solo se miden los correos con diseño visual, no los de texto plano.</p>
          </>
        )}
      </div>
    </Panel>
  );
}
