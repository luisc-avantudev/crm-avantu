"use client";

import { ArrowRight, Check, CircleDashed, PackageCheck, PartyPopper, SkipForward, Undo2 } from "lucide-react";
import Link from "next/link";
import { useCallback, useEffect, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useTenantSession } from "@/components/session";
import { ActionButton } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDate } from "@/lib/format";
import { MODULE_LABELS, type Onboarding, type OnboardingStep, type PackSummary, packContents } from "@/lib/saas";
import { useAction } from "@/lib/useAction";

function ProgressRing({ percent }: { percent: number }) {
  const radius = 34;
  const circumference = 2 * Math.PI * radius;
  return (
    <svg viewBox="0 0 80 80" className="size-24 shrink-0" role="img" aria-label={`${percent}% completado`}>
      <circle cx="40" cy="40" r={radius} className="fill-none stroke-white/15" strokeWidth="8" />
      <circle
        cx="40"
        cy="40"
        r={radius}
        className="fill-none stroke-accent-300 transition-[stroke-dashoffset] duration-500"
        strokeWidth="8"
        strokeLinecap="round"
        strokeDasharray={circumference}
        strokeDashoffset={circumference * (1 - percent / 100)}
        transform="rotate(-90 40 40)"
      />
      <text x="40" y="46" textAnchor="middle" className="fill-white font-display text-lg font-semibold">
        {percent}%
      </text>
    </svg>
  );
}

function StepRow({
  step,
  index,
  busy,
  onSkip,
  onConfirm,
  onChoosePack,
}: {
  step: OnboardingStep;
  index: number;
  busy: boolean;
  onSkip: (skipped: boolean) => void;
  onConfirm: () => void;
  onChoosePack: () => void;
}) {
  const finished = step.done || step.skipped;
  return (
    <li className={`flex flex-wrap items-center gap-4 px-6 py-4 ${finished ? "bg-canvas/40" : ""}`}>
      <span
        className={`flex size-9 shrink-0 items-center justify-center rounded-full text-sm font-semibold ${
          step.done ? "bg-emerald-500 text-white" : step.skipped ? "bg-slate-200 text-slate-500" : "bg-brand-50 text-brand-700 ring-1 ring-brand-200"
        }`}
      >
        {step.done ? <Check className="size-4" aria-hidden="true" /> : step.skipped ? <SkipForward className="size-4" aria-hidden="true" /> : index + 1}
      </span>
      <div className="min-w-0 flex-1">
        <p className={`font-semibold ${finished ? "text-muted" : "text-ink"} ${step.skipped ? "line-through decoration-slate-300" : ""}`}>{step.title}</p>
        <p className="text-sm text-muted">{step.done ? "Listo." : step.skipped ? "Omitido: puedes retomarlo cuando quieras." : step.description}</p>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        {!finished && step.key === "industry_pack" && (
          <button type="button" className="btn-primary px-3 py-1.5" onClick={onChoosePack}>
            Elegir configuración
          </button>
        )}
        {!finished && step.key === "company" && (
          <>
            <Link href="/configuracion" className="btn-secondary px-3 py-1.5">
              Revisar
            </Link>
            <button type="button" className="btn-primary px-3 py-1.5" disabled={busy} onClick={onConfirm}>
              Están bien
            </button>
          </>
        )}
        {!finished && step.href && step.key !== "company" && (
          <Link href={step.href} className="btn-primary px-3 py-1.5">
            Ir
            <ArrowRight className="size-3.5" aria-hidden="true" />
          </Link>
        )}
        {!finished && (
          <button type="button" className="btn-ghost px-3 py-1.5 text-muted" disabled={busy} onClick={() => onSkip(true)}>
            Omitir
          </button>
        )}
        {step.skipped && (
          <button type="button" className="btn-ghost px-3 py-1.5 text-muted" disabled={busy} onClick={() => onSkip(false)}>
            <Undo2 className="size-3.5" aria-hidden="true" />
            Retomar
          </button>
        )}
      </div>
    </li>
  );
}

function PackCard({ pack, selected, onSelect }: { pack: PackSummary; selected: boolean; onSelect: () => void }) {
  return (
    <button
      type="button"
      onClick={onSelect}
      aria-pressed={selected}
      className={`flex h-full flex-col rounded-xl border p-4 text-left transition ${
        selected ? "border-brand-500 bg-brand-50/70 ring-2 ring-brand-500/30" : "border-line hover:border-brand-200 hover:bg-brand-50/40"
      }`}
    >
      <span className="flex items-center justify-between gap-2">
        <span className="font-semibold text-ink">{pack.name}</span>
        <span className="flex gap-1">
          {pack.requires_modules.map((module) => (
            <span key={module} className="badge bg-brand-800 text-white">
              {MODULE_LABELS[module] ?? module}
            </span>
          ))}
        </span>
      </span>
      <span className="mt-1.5 text-sm text-muted">{pack.description}</span>
      <ul className="mt-3 space-y-1 text-xs text-ink">
        {pack.highlights.map((highlight) => (
          <li key={highlight} className="flex gap-1.5">
            <Check className="mt-0.5 size-3.5 shrink-0 text-emerald-600" aria-hidden="true" />
            {highlight}
          </li>
        ))}
      </ul>
      <span className="mt-auto pt-3 text-xs text-muted">{packContents(pack.counts)}</span>
    </button>
  );
}

function OnboardingScreen() {
  const { tenant, reload } = useTenantSession();
  const [onboarding, setOnboarding] = useState<Onboarding | null>(null);
  const [failed, setFailed] = useState<string | null>(null);
  const [choosing, setChoosing] = useState(false);
  const [packKey, setPackKey] = useState<string | null>(null);
  const acting = useAction();
  const applying = useAction();

  const load = useCallback(async () => {
    try {
      setOnboarding((await requestApi<{ data: Onboarding }>("/onboarding")).data);
      setFailed(null);
    } catch (caught) {
      setFailed(errorMessage(caught, "No se pudieron cargar los primeros pasos."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  async function post(path: string, body?: object, success?: string) {
    let next: Onboarding | null = null;
    const ok = await acting.run(
      async () => {
        next = (await requestApi<{ data: Onboarding }>(path, { method: "POST", body: body ? JSON.stringify(body) : undefined })).data;
      },
      { success, fallback: "No se pudo guardar el paso." },
    );
    if (ok && next) {
      setOnboarding(next);
      if ((next as Onboarding).completed) await reload();
    }
  }

  async function applyPack() {
    if (!packKey) return;
    let next: Onboarding | null = null;
    const ok = await applying.run(
      async () => {
        next = (await requestApi<{ data: Onboarding }>("/onboarding/industry-pack", { method: "POST", body: JSON.stringify({ industry_pack: packKey }) })).data;
      },
      { success: "Configuración de industria aplicada.", fallback: "No se pudo aplicar la configuración." },
    );
    if (ok && next) {
      setOnboarding(next);
      setChoosing(false);
      await reload();
    }
  }

  const pending = onboarding?.steps.filter((step) => !step.done && !step.skipped) ?? [];
  const next = pending[0];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Primeros pasos"
        description="Deja tu CRM listo para trabajar. Cada paso se marca solo cuando lo haces desde su pantalla."
        actions={
          onboarding && !onboarding.completed && (
            <button type="button" className="btn-secondary" disabled={acting.pending} onClick={() => void post("/onboarding/finish", undefined, "Guía cerrada. Puedes volver a ella desde Administración.")}>
              Cerrar la guía
            </button>
          )
        }
      />

      {failed && <Notice tone="error">{failed}</Notice>}

      <section className="relative overflow-hidden rounded-2xl bg-gradient-to-r from-brand-900 via-brand-800 to-brand-700 px-7 py-7 text-white shadow-lg shadow-brand-900/20">
        <div className="relative flex flex-wrap items-center gap-6">
          <ProgressRing percent={onboarding?.percent ?? 0} />
          <div className="min-w-0 flex-1">
            <p className="text-xs font-bold tracking-[0.16em] text-accent-300 uppercase">
              {onboarding ? `${onboarding.done} de ${onboarding.total} pasos` : "Cargando…"}
            </p>
            <h2 className="mt-1 font-display text-2xl font-semibold">
              {onboarding?.completed ? `${tenant.name} está lista para operar` : next ? `Siguiente: ${next.title.toLowerCase()}` : "Todo listo"}
            </h2>
            <p className="mt-1 text-sm text-brand-100">
              {onboarding?.completed && onboarding.completed_at
                ? `Completado el ${formatDate(onboarding.completed_at, tenant)}${onboarding.minutes_to_complete !== null ? `, ${onboarding.minutes_to_complete} minutos después de crear la empresa` : ""}.`
                : "Puedes omitir lo que no aplique y retomarlo después."}
            </p>
          </div>
          {onboarding?.completed && <PartyPopper className="size-10 text-accent-300" aria-hidden="true" />}
        </div>
      </section>

      <Panel title="Tu lista" bodyClassName="p-0">
        {onboarding === null ? (
          <ul className="divide-y divide-line">
            {Array.from({ length: 5 }, (_, index) => (
              <li key={index} className="flex items-center gap-4 px-6 py-4">
                <CircleDashed className="size-9 text-brand-100" aria-hidden="true" />
                <div className="h-4 flex-1 animate-pulse rounded bg-brand-100/60" />
              </li>
            ))}
          </ul>
        ) : (
          <ol className="divide-y divide-line">
            {onboarding.steps.map((step, index) => (
              <StepRow
                key={step.key}
                step={step}
                index={index}
                busy={acting.pending}
                onSkip={(skipped) => void post(`/onboarding/steps/${step.key}/skip`, { skipped })}
                onConfirm={() => void post(`/onboarding/steps/${step.key}/confirm`, undefined, "Datos de la empresa confirmados.")}
                onChoosePack={() => {
                  setPackKey(onboarding.available_packs[0]?.key ?? null);
                  setChoosing(true);
                }}
              />
            ))}
          </ol>
        )}
      </Panel>

      <Modal
        open={choosing}
        onClose={() => {
          setChoosing(false);
          applying.clearError();
        }}
        busy={applying.pending}
        size="lg"
        title="Configuración de tu industria"
        description="Crea campos, segmentos, pipelines y plantillas pensados para tu negocio. Después puedes cambiar todo."
      >
        {onboarding && onboarding.available_packs.length === 0 ? (
          <EmptyPacks />
        ) : (
          <div className="grid gap-3 sm:grid-cols-2">
            {onboarding?.available_packs.map((pack) => (
              <PackCard key={pack.key} pack={pack} selected={packKey === pack.key} onSelect={() => setPackKey(pack.key)} />
            ))}
          </div>
        )}
        <div className="mt-5">
          <ModalActions error={applying.error?.message}>
            <button type="button" className="btn-secondary" disabled={applying.pending} onClick={() => setChoosing(false)}>
              Cancelar
            </button>
            <ActionButton type="button" pending={applying.pending} pendingLabel="Aplicando…" disabled={!packKey} onClick={() => void applyPack()} icon={<PackageCheck className="size-4" aria-hidden="true" />}>
              Aplicar configuración
            </ActionButton>
          </ModalActions>
        </div>
      </Modal>
    </div>
  );
}

function EmptyPacks() {
  return (
    <p className="rounded-xl border border-dashed border-line px-4 py-8 text-center text-sm text-muted">
      Tu plan no incluye los módulos de ninguna configuración de industria. Pide al equipo de la plataforma que revise tu plan.
    </p>
  );
}

export default function OnboardingPage() {
  return (
    <RequirePermission permission="settings.manage">
      <OnboardingScreen />
    </RequirePermission>
  );
}
