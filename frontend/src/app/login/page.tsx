"use client";

import { useRouter } from "next/navigation";
import { type FormEvent, useState } from "react";

import { api, ApiError, tokenStore, unwrap } from "@/lib/api/client";
import { isAdminHost, rootDomain } from "@/lib/tenant";

import styles from "./login.module.css";

type Step = { kind: "password" } | { kind: "two-factor"; challenge: string; useRecovery: boolean };

export default function LoginPage() {
  const router = useRouter();
  const [step, setStep] = useState<Step>({ kind: "password" });
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  function enter(token: string) {
    tokenStore.set(token);
    router.replace(isAdminHost(window.location.host, rootDomain()) ? "/admin" : "/");
  }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    setBusy(true);
    setError(null);

    try {
      if (step.kind === "password") {
        const result = unwrap(
          await api.POST("/auth/login", {
            body: { email: String(form.get("email")), password: String(form.get("password")), device_name: "web" },
          }),
        );

        if (result.two_factor && result.challenge) {
          setStep({ kind: "two-factor", challenge: result.challenge, useRecovery: false });
        } else if (result.token) {
          enter(result.token);
        }
      } else {
        const value = String(form.get("code"));
        const result = unwrap(
          await api.POST("/auth/two-factor-challenge", {
            body: step.useRecovery
              ? { challenge: step.challenge, recovery_code: value }
              : { challenge: step.challenge, code: value },
          }),
        );
        enter(result.token);
      }
    } catch (caught) {
      if (caught instanceof ApiError && caught.field("challenge")) {
        setStep({ kind: "password" });
      }
      setError(caught instanceof ApiError ? (Object.values(caught.errors)[0]?.[0] ?? caught.message) : "No se pudo ingresar.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className={styles.page}>
      <form className={`stack ${styles.box}`} onSubmit={submit}>
        <h1>Ingresar</h1>

        {step.kind === "password" ? (
          <>
            <label>
              Correo
              <input name="email" type="email" autoComplete="username" required />
            </label>
            <label>
              Contraseña
              <input name="password" type="password" autoComplete="current-password" required />
            </label>
          </>
        ) : (
          <>
            <p className="muted">
              {step.useRecovery
                ? "Escribe uno de tus códigos de recuperación."
                : "Escribe el código de 6 dígitos de tu aplicación de autenticación."}
            </p>
            <label>
              {step.useRecovery ? "Código de recuperación" : "Código"}
              <input
                key={step.useRecovery ? "recovery" : "code"}
                name="code"
                inputMode={step.useRecovery ? "text" : "numeric"}
                autoComplete="one-time-code"
                required
                autoFocus
              />
            </label>
            <button type="button" onClick={() => setStep({ ...step, useRecovery: !step.useRecovery })}>
              {step.useRecovery ? "Usar el código de la aplicación" : "Usar un código de recuperación"}
            </button>
          </>
        )}

        {error && <p className="error">{error}</p>}

        <button className="primary" type="submit" disabled={busy}>
          {busy ? "Ingresando…" : "Ingresar"}
        </button>
      </form>
    </main>
  );
}
