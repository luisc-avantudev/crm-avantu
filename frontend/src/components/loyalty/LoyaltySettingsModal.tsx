"use client";

import { Copy, KeyRound, RefreshCw } from "lucide-react";
import { type FormEvent, useEffect, useState } from "react";
import { toast } from "sonner";

import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { errorMessage, requestApi } from "@/lib/api/client";
import { type LoyaltySettings, webhookUrlWithToken } from "@/lib/loyalty";
import { useAction } from "@/lib/useAction";

/** The points rule and the address eSuite sends its invoices to. Render it only while open. */
export function LoyaltySettingsModal({ onClose }: { onClose: () => void }) {
  const [settings, setSettings] = useState<LoyaltySettings | null>(null);
  const [confirming, setConfirming] = useState(false);
  const action = useAction();
  const tokenAction = useAction();

  useEffect(() => {
    requestApi<{ data: LoyaltySettings }>("/loyalty/settings")
      .then((result) => setSettings(result.data))
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudieron cargar los ajustes de puntos.")));
  }, []);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = { amount_per_point: Number(form.get("amount_per_point")), min_redeem_points: Number(form.get("min_redeem_points")) };
    const ok = await action.run(() => requestApi("/loyalty/settings", { method: "PUT", body: JSON.stringify(body) }), { success: "Ajustes de puntos guardados." });
    if (ok) onClose();
  }

  async function rotate() {
    const replaced = settings?.webhook_token != null;
    await tokenAction.run(
      async () => setSettings((await requestApi<{ data: LoyaltySettings }>("/loyalty/settings/rotate-webhook-token", { method: "POST" })).data),
      { success: replaced ? "Token cambiado. Actualízalo en eSuite." : "Dirección lista para eSuite." },
    );
    setConfirming(false);
  }

  const copy = (value: string, message: string) => void navigator.clipboard.writeText(value).then(() => toast.success(message));
  return (
    <Modal open onClose={onClose} busy={action.pending || tokenAction.pending} size="lg" title="Ajustes de puntos" description="La regla para ganar y redimir puntos, y la conexión con eSuite.">
      {settings === null ? (
        <p className="text-sm text-muted">Cargando…</p>
      ) : (
        <form className="space-y-6" onSubmit={(event) => void submit(event)}>
          <fieldset className="grid gap-4 sm:grid-cols-2">
            <legend className="mb-2 text-sm font-semibold text-ink">Regla</legend>
            <label className="field">
              Pesos en compras por cada punto
              <input className="input" name="amount_per_point" type="number" min={1} step="any" required defaultValue={settings.amount_per_point} />
              <span className="text-xs font-normal text-muted">Se cuentan puntos completos sobre el total de la factura, con impuestos y descuentos.</span>
              <FieldError message={action.error?.field("amount_per_point")} />
            </label>
            <label className="field">
              Mínimo de puntos para redimir
              <input className="input" name="min_redeem_points" type="number" min={1} step={1} required defaultValue={settings.min_redeem_points} />
              <span className="text-xs font-normal text-muted">Cambiar la regla no modifica los puntos ya registrados.</span>
              <FieldError message={action.error?.field("min_redeem_points")} />
            </label>
          </fieldset>
          <fieldset className="space-y-3">
            <legend className="mb-2 text-sm font-semibold text-ink">Webhook para eSuite</legend>
            {settings.webhook_token === null ? (
              <>
                <p className="text-sm text-muted">Crea la dirección a la que eSuite enviará cada factura. Sin ella, los puntos se registran a mano.</p>
                <ActionButton type="button" className="btn-secondary" pending={tokenAction.pending} icon={<KeyRound className="size-4" />} onClick={() => void rotate()}>
                  Crear dirección
                </ActionButton>
              </>
            ) : (
              <>
                <CopyRow label="Dirección (URL)" value={settings.webhook_url} onCopy={() => copy(settings.webhook_url, "Dirección copiada.")} />
                <CopyRow label="Token, en el encabezado X-Webhook-Token" value={settings.webhook_token} onCopy={() => copy(settings.webhook_token ?? "", "Token copiado.")} />
                <CopyRow
                  label="Si eSuite solo permite una URL, usa esta con el token incluido"
                  value={webhookUrlWithToken(settings)}
                  onCopy={() => copy(webhookUrlWithToken(settings), "Dirección con token copiada.")}
                />
                {confirming ? (
                  <div className="flex flex-wrap items-center gap-2 text-sm">
                    <span>El token actual dejará de funcionar de inmediato.</span>
                    <ActionButton type="button" className="btn-secondary" pending={tokenAction.pending} onClick={() => void rotate()}>
                      Sí, cambiarlo
                    </ActionButton>
                    <button type="button" className="btn-ghost" disabled={tokenAction.pending} onClick={() => setConfirming(false)}>
                      No
                    </button>
                  </div>
                ) : (
                  <button type="button" className="btn-ghost" onClick={() => setConfirming(true)}>
                    <RefreshCw className="size-4" aria-hidden="true" /> Cambiar token
                  </button>
                )}
              </>
            )}
          </fieldset>
          <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
            <button type="button" className="btn-secondary" onClick={onClose} disabled={action.pending}>
              Cerrar
            </button>
            <ActionButton pending={action.pending} pendingLabel="Guardando…">
              Guardar
            </ActionButton>
          </ModalActions>
        </form>
      )}
    </Modal>
  );
}

function CopyRow({ label, value, onCopy }: { label: string; value: string; onCopy: () => void }) {
  return (
    <div>
      <p className="text-sm font-medium text-ink">{label}</p>
      <div className="mt-1 flex items-center gap-2">
        <code className="min-w-0 flex-1 rounded-lg border border-line bg-canvas px-3 py-2 text-xs break-all">{value}</code>
        <button type="button" className="btn-secondary px-2.5 py-2" onClick={onCopy} aria-label={`Copiar: ${label}`}>
          <Copy className="size-4" aria-hidden="true" />
        </button>
      </div>
    </div>
  );
}
