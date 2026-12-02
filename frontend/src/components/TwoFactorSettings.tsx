"use client";

import { type FormEvent, useState } from "react";

import { api, ApiError, unwrap } from "@/lib/api/client";

type Setup = { secret: string; qr: string };

/**
 * Turns two-factor authentication (TOTP) on and off for the signed-in user.
 */
export function TwoFactorSettings({ enabled, onChange }: { enabled: boolean; onChange: () => Promise<void> }) {
  const [setup, setSetup] = useState<Setup | null>(null);
  const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  async function attempt(action: () => Promise<void>) {
    setError(null);
    try {
      await action();
    } catch (caught) {
      setError(caught instanceof ApiError ? (Object.values(caught.errors)[0]?.[0] ?? caught.message) : "Algo falló.");
    }
  }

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
    });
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
    });
  };

  return (
    <section>
      <h2>Verificación en dos pasos</h2>

      {recoveryCodes && (
        <div className="card">
          <p>Guarda estos códigos de recuperación en un lugar seguro. Cada uno sirve una sola vez y no se volverán a mostrar.</p>
          <pre>{recoveryCodes.join("\n")}</pre>
        </div>
      )}

      {enabled && !setup && (
        <form className="stack" onSubmit={disable}>
          <p className="muted">Está activa. Para desactivarla, confirma tu contraseña.</p>
          <label>
            Contraseña
            <input name="password" type="password" autoComplete="current-password" required />
          </label>
          <button type="submit">Desactivar</button>
        </form>
      )}

      {!enabled && !setup && (
        <form className="stack" onSubmit={start}>
          <p className="muted">Protege tu cuenta con un código de una aplicación de autenticación.</p>
          <label>
            Contraseña
            <input name="password" type="password" autoComplete="current-password" required />
          </label>
          <button className="primary" type="submit">
            Activar
          </button>
        </form>
      )}

      {setup && (
        <form className="stack" onSubmit={confirm}>
          <p>Escanea el código con tu aplicación de autenticación y escribe el código que muestra.</p>
          {/* eslint-disable-next-line @next/next/no-img-element -- inline SVG data URL from the API */}
          <img src={setup.qr} alt="Código QR para la aplicación de autenticación" width={192} height={192} />
          <p className="muted">
            Clave manual: <code>{setup.secret}</code>
          </p>
          <label>
            Código
            <input name="code" inputMode="numeric" autoComplete="one-time-code" required />
          </label>
          <button className="primary" type="submit">
            Confirmar
          </button>
        </form>
      )}

      {error && <p className="error">{error}</p>}
    </section>
  );
}
