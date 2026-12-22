"use client";

import { KeyRound, Lock, Mail } from "lucide-react";
import { useRouter } from "next/navigation";
import { type CSSProperties, type FormEvent, useState } from "react";

import { useBranding } from "@/components/BrandingProvider";
import { AiCore } from "@/components/ui/AiCore";
import { BrandMark, BrandName, CompanyLogo } from "@/components/ui/Brand";
import { ActionButton } from "@/components/ui/feedback";
import { HexField } from "@/components/ui/HexField";
import { api, ApiError, errorMessage, tokenStore, unwrap } from "@/lib/api/client";
import { DEFAULT_PALETTE } from "@/lib/branding";
import { isAdminHost, rootDomain } from "@/lib/tenant";

type Step = { kind: "password" } | { kind: "two-factor"; challenge: string; useRecovery: boolean };

export default function LoginPage() {
  const router = useRouter();
  const { logoUrl } = useBranding();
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
    // The login always has the look of rayocrm.com; the company adds only its logo.
    <main
      className="relative isolate grid min-h-dvh overflow-hidden bg-gradient-to-br from-brand-950 via-brand-900 to-brand-950 text-white lg:grid-cols-[1.1fr_1fr]"
      style={DEFAULT_PALETTE as CSSProperties}
    >
      <HexField radius={30} className="-z-10" />

      <section className="hidden flex-col p-12 lg:flex">
        <div className="flex items-center gap-3">
          <BrandMark className="size-10" />
          <BrandName onDark className="text-2xl" />
        </div>

        <div className="flex flex-1 items-center justify-center py-8">
          <AiCore className="size-[min(38vh,22rem)]">
            {logoUrl ? <CompanyLogo url={logoUrl} className="h-20 max-w-36 px-3 py-2" /> : <BrandMark className="size-[min(10vh,6rem)]" />}
          </AiCore>
        </div>

        <div className="max-w-lg">
          <p className="text-xs font-bold tracking-[0.18em] text-accent-300 uppercase">Tu operación comercial, en un solo lugar</p>
          <h2 className="mt-4 text-4xl leading-[1.1] font-extrabold tracking-tight xl:text-5xl">
            Clientes, ventas y recurrencia{" "}
            <span className="bg-gradient-to-r from-blue-400 via-cyan-300 to-accent-400 bg-clip-text text-transparent">sin hojas sueltas.</span>
          </h2>
          <p className="mt-5 text-slate-300">Cada empresa con su espacio, sus permisos y su formato regional.</p>
        </div>
      </section>

      <section className="flex items-center justify-center p-6 sm:p-12">
        <div className="w-full max-w-sm">
          <div className="mb-8 flex items-center gap-3 lg:hidden">
            {logoUrl ? (
              <CompanyLogo url={logoUrl} className="h-14 max-w-48" />
            ) : (
              <>
                <BrandMark className="size-12 shrink-0" />
                <BrandName onDark className="text-2xl" />
              </>
            )}
          </div>

          <h1 className="text-4xl font-extrabold tracking-tight">{step.kind === "password" ? "Bienvenido" : "Verificación"}</h1>
          <p className="mt-2 text-sm text-slate-300">
            {step.kind === "password"
              ? "Ingresa con tu correo y contraseña."
              : step.useRecovery
                ? "Escribe uno de tus códigos de recuperación."
                : "Escribe el código de 6 dígitos de tu aplicación de autenticación."}
          </p>

          <form className="login-form mt-8 flex flex-col gap-5 rounded-2xl border border-white/10 bg-brand-900/85 p-6 shadow-2xl shadow-black/40 sm:p-7" onSubmit={submit}>
            {step.kind === "password" ? (
              <>
                <label className="field text-white">
                  Correo
                  <span className="relative">
                    <Mail className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
                    <input className="input pl-9" name="email" type="email" autoComplete="username" required autoFocus />
                  </span>
                </label>
                <label className="field text-white">
                  Contraseña
                  <span className="relative">
                    <Lock className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
                    <input className="input pl-9" name="password" type="password" autoComplete="current-password" required />
                  </span>
                </label>
              </>
            ) : (
              <>
                <label className="field text-white">
                  {step.useRecovery ? "Código de recuperación" : "Código"}
                  <span className="relative">
                    <KeyRound className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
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
                  className="self-start text-sm font-medium text-accent-300 hover:text-white"
                  onClick={() => setStep({ ...step, useRecovery: !step.useRecovery })}
                >
                  {step.useRecovery ? "Usar el código de la aplicación" : "Usar un código de recuperación"}
                </button>
              </>
            )}

            {error && (
              <p role="alert" className="rounded-lg border border-red-400/40 bg-red-500/15 px-3 py-2 text-sm text-red-200">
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
