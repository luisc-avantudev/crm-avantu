"use client";

import { ShieldAlert, ShieldCheck } from "lucide-react";
import { type FormEvent, useState } from "react";

import { api, errorMessage, unwrap } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

import { ActionButton } from "./ui/feedback";
import { Notice, Panel } from "./ui/PageHeader";

type Setup = { secret: string; qr: string };

/**
 * Turns two-factor authentication (TOTP) on and off for the signed-in user.
 */
export function TwoFactorSettings({ enabled, onChange }: { enabled: boolean; onChange: () => Promise<void> }) {
  const [setup, setSetup] = useState<Setup | null>(null);
  const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null);
  const { pending, error, run } = useAction();
  const attempt = (action: () => Promise<void>, success?: string) => run(action, { success });

  const start = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const password = String(new FormData(event.currentTarget).get("password"));
    void attempt(async () => {
      const result = unwrap(await api.POST("/me/two-factor", { body: { password } }));
      setSetup({ secret: result.secret, qr: `data:image/svg+xml;base64,${btoa(result.qr_code_svg)}` });
    });
  };

  const confirm = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const code = String(new FormData(event.currentTarget).get("code"));
    void attempt(async () => {
      const result = unwrap(await api.POST("/me/two-factor/confirm", { body: { code } }));
      setRecoveryCodes(result.recovery_codes);
      setSetup(null);
      await onChange();
    }, "Verificación en dos pasos activada.");
  };

  const disable = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const password = String(new FormData(event.currentTarget).get("password"));
    void attempt(async () => {
      const { error: failed, response } = await api.POST("/me/two-factor/disable", { body: { password } });
      if (failed !== undefined || !response.ok) {
        unwrap({ error: failed ?? {}, response });
      }
      setRecoveryCodes(null);
      await onChange();
    }, "Verificación en dos pasos desactivada.");
  };

  return (
    <Panel
      title="Verificación en dos pasos"
      description="Un código de tu aplicación de autenticación, además de tu contraseña."
      actions={
        <span
          className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-semibold ${
            enabled ? "bg-emerald-50 text-emerald-700" : "bg-amber-50 text-amber-800"
          }`}
        >
          {enabled ? <ShieldCheck className="size-3.5" aria-hidden="true" /> : <ShieldAlert className="size-3.5" aria-hidden="true" />}
          {enabled ? "Activa" : "Inactiva"}
        </span>
      }
    >
      <div className="max-w-md space-y-5">
        {recoveryCodes && (
          <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <p>Guarda estos códigos de recuperación en un lugar seguro. Cada uno sirve una sola vez y no se volverán a mostrar.</p>
            <ul className="mt-3 grid grid-cols-2 gap-x-6 gap-y-1 rounded-lg bg-white p-3 font-mono text-sm text-ink">
              {recoveryCodes.map((code) => (
                <li key={code}>{code}</li>
              ))}
            </ul>
          </div>
        )}

        {enabled && !setup && (
          <form className="space-y-4" onSubmit={disable}>
            <p className="text-sm text-muted">Está activa. Para desactivarla, confirma tu contraseña.</p>
            <label className="field">
              Contraseña
              <input className="input" name="password" type="password" autoComplete="current-password" required />
            </label>
            <ActionButton className="btn-danger" type="submit" pending={pending} pendingLabel="Desactivando…">
              Desactivar
            </ActionButton>
          </form>
        )}

        {!enabled && !setup && (
          <form className="space-y-4" onSubmit={start}>
            <p className="text-sm text-muted">Protege tu cuenta con un código de una aplicación de autenticación.</p>
            <label className="field">
              Contraseña
              <input className="input" name="password" type="password" autoComplete="current-password" required />
            </label>
            <ActionButton type="submit" pending={pending} pendingLabel="Preparando…">
              Activar
            </ActionButton>
          </form>
        )}

        {setup && (
          <form className="space-y-4" onSubmit={confirm}>
            <p className="text-sm">Escanea el código con tu aplicación de autenticación y escribe el código que muestra.</p>
            {/* eslint-disable-next-line @next/next/no-img-element -- inline SVG data URL from the API */}
            <img
              src={setup.qr}
              alt="Código QR para la aplicación de autenticación"
              width={192}
              height={192}
              className="rounded-xl border border-line bg-white p-2"
            />
            <p className="text-sm text-muted">
              Clave manual: <code className="rounded bg-canvas px-1.5 py-0.5 font-mono text-ink">{setup.secret}</code>
            </p>
            <label className="field">
              Código
              <input className="input font-mono tracking-[0.3em]" name="code" inputMode="numeric" autoComplete="one-time-code" required />
            </label>
            <ActionButton type="submit" pending={pending} pendingLabel="Confirmando…">
              Confirmar
            </ActionButton>
          </form>
        )}

        {error && <Notice tone="error">{errorMessage(error)}</Notice>}
      </div>
    </Panel>
  );
}
