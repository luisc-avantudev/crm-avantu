"use client";

import { KeyRound, Lock, Mail } from "lucide-react";
import { useRouter } from "next/navigation";
import { type FormEvent, useState } from "react";

import { BrandMark } from "@/components/ui/Brand";
import { ActionButton } from "@/components/ui/feedback";
import { api, ApiError, errorMessage, tokenStore, unwrap } from "@/lib/api/client";
import { isAdminHost, rootDomain } from "@/lib/tenant";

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
          setBusy(false);
        } else if (result.token) {
          enter(result.token);
        } else {
          setBusy(false);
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
      setError(errorMessage(caught, "No se pudo ingresar."));
      setBusy(false);
    }
  }

  return (
    <main className="grid min-h-dvh lg:grid-cols-[1.1fr_1fr]">
      <section className="relative hidden overflow-hidden bg-gradient-to-br from-brand-950 via-brand-900 to-brand-700 p-12 text-white lg:flex lg:flex-col">
        <div
          aria-hidden="true"
          className="pointer-events-none absolute inset-0 opacity-[0.07] [background-image:radial-gradient(circle_at_1px_1px,white_1px,transparent_0)] [background-size:22px_22px]"
        />
        <div aria-hidden="true" className="pointer-events-none absolute -right-32 -bottom-32 size-[420px] rounded-full bg-accent-400/20 blur-3xl" />

        <div className="relative flex items-center gap-3">
          <BrandMark className="size-10" />
          <div className="leading-none">
            <div className="text-xl font-semibold tracking-[0.18em]">AVANTU</div>
            <div className="mt-1 text-[0.65rem] font-medium tracking-[0.3em] text-brand-200 uppercase">CRM</div>
          </div>
        </div>

        <div className="relative mt-auto max-w-md">
          <p className="text-xs font-bold tracking-[0.18em] text-accent-300 uppercase">Tu operación comercial, en un solo lugar</p>
          <h2 className="mt-4 font-display text-5xl leading-[1.05] font-semibold">Clientes, ventas y recurrencia sin hojas sueltas.</h2>
          <p className="mt-5 text-brand-100">Cada empresa con su espacio, sus permisos y su formato regional.</p>
        </div>
      </section>

      <section className="flex items-center justify-center bg-canvas p-6 sm:p-12">
        <div className="w-full max-w-sm">
          <div className="mb-8 flex items-center gap-3 lg:hidden">
            <div className="rounded-xl bg-brand-900 p-2">
              <BrandMark className="size-7" />
            </div>
            <span className="text-lg font-semibold tracking-[0.18em] text-brand-900">AVANTU</span>
          </div>

          <h1 className="font-display text-4xl font-semibold tracking-tight text-ink">
            {step.kind === "password" ? "Bienvenido" : "Verificación"}
          </h1>
          <p className="mt-2 text-sm text-muted">
            {step.kind === "password"
              ? "Ingresa con tu correo y contraseña."
              : step.useRecovery
                ? "Escribe uno de tus códigos de recuperación."
                : "Escribe el código de 6 dígitos de tu aplicación de autenticación."}
          </p>

          <form className="card mt-8 flex flex-col gap-5 p-6 sm:p-7" onSubmit={submit}>
            {step.kind === "password" ? (
              <>
                <label className="field">
                  Correo
                  <span className="relative">
                    <Mail className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                    <input className="input pl-9" name="email" type="email" autoComplete="username" required autoFocus />
                  </span>
                </label>
                <label className="field">
                  Contraseña
                  <span className="relative">
                    <Lock className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                    <input className="input pl-9" name="password" type="password" autoComplete="current-password" required />
                  </span>
                </label>
              </>
            ) : (
              <>
                <label className="field">
                  {step.useRecovery ? "Código de recuperación" : "Código"}
                  <span className="relative">
                    <KeyRound className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                    <input
                      key={step.useRecovery ? "recovery" : "code"}
                      className="input pl-9 font-mono tracking-[0.3em]"
                      name="code"
                      inputMode={step.useRecovery ? "text" : "numeric"}
                      autoComplete="one-time-code"
                      required
                      autoFocus
                    />
                  </span>
                </label>
                <button
                  type="button"
                  className="self-start text-sm font-medium text-brand-600 hover:text-brand-800"
                  onClick={() => setStep({ ...step, useRecovery: !step.useRecovery })}
                >
                  {step.useRecovery ? "Usar el código de la aplicación" : "Usar un código de recuperación"}
                </button>
              </>
            )}

            {error && (
              <p role="alert" className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">
                {error}
              </p>
            )}

            <ActionButton className="btn-primary h-11 w-full" type="submit" pending={busy} pendingLabel={step.kind === "password" ? "Ingresando…" : "Verificando…"}>
              {step.kind === "password" ? "Ingresar" : "Verificar"}
            </ActionButton>
          </form>
        </div>
      </section>
    </main>
  );
}
