"use client";

import { ArrowRight, Rocket } from "lucide-react";
import Link from "next/link";
import { useEffect, useState } from "react";

import { requestApi } from "@/lib/api/client";
import type { Onboarding } from "@/lib/saas";

/** Progress of the guided onboarding on the home screen, while it is open. */
export function OnboardingCard() {
  const [onboarding, setOnboarding] = useState<Onboarding | null>(null);

  useEffect(() => {
    requestApi<{ data: Onboarding }>("/onboarding")
      .then((result) => setOnboarding(result.data))
      .catch(() => setOnboarding(null));
  }, []);

  if (onboarding === null || onboarding.completed) return null;
  const next = onboarding.steps.find((step) => !step.done && !step.skipped);

  return (
    <section className="card flex flex-wrap items-center gap-5 border-accent-300/60 p-5">
      <span className="flex size-12 shrink-0 items-center justify-center rounded-xl bg-accent-300/20 text-brand-800">
        <Rocket className="size-6" aria-hidden="true" />
      </span>
      <div className="min-w-0 flex-1">
        <p className="font-semibold text-ink">Deja tu CRM listo para operar</p>
        <p className="text-sm text-muted">
          {onboarding.done} de {onboarding.total} pasos{next ? ` · Siguiente: ${next.title.toLowerCase()}` : ""}
        </p>
        <div className="mt-2 h-2 max-w-md overflow-hidden rounded-full bg-brand-100">
          <div className="h-full rounded-full bg-brand-600 transition-[width]" style={{ width: `${onboarding.percent}%` }} />
        </div>
      </div>
      <Link href="/primeros-pasos" className="btn-primary">
        Continuar
        <ArrowRight className="size-4" aria-hidden="true" />
      </Link>
    </section>
  );
}
