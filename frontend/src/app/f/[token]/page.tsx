"use client";

import { CheckCircle2, Lock, Plus, ShieldCheck, Trash2 } from "lucide-react";
import { type FormEvent, use, useEffect, useState } from "react";

import { useBranding } from "@/components/BrandingProvider";
import { CompanyLogo } from "@/components/ui/Brand";
import { ActionButton, Spinner } from "@/components/ui/feedback";
import { Select } from "@/components/ui/Select";
import { apiBaseUrl, currentTenantSlug } from "@/lib/api/client";
import { cleanRecord, type FormField } from "@/lib/dataForms";

/**
 * Public page of a personal form link (no login). The customer confirms a short
 * check, then fills the data the company asked for; it is saved in their account.
 * See docs/formularios.md.
 */
type Intro = {
  state: "open" | "expired" | "locked" | "revoked";
  company: string;
  title: string;
  intro: string | null;
  verification: "document_last4" | "phone_last4" | "none";
  verification_hint: string | null;
  attempts_left: number;
};
type RecordRow = { id?: number; key: string; data: Record<string, unknown> };
type Questions = {
  session: string;
  customer: string;
  thanks: string | null;
  account_fields: (FormField & { value: unknown })[];
  object: {
    label: string;
    plural_label: string;
    allow_multiple: boolean;
    fields: FormField[];
    records: { id: number; data: Record<string, unknown> }[];
  } | null;
  submitted_at: string | null;
};
type Failure = { message?: string; errors?: Record<string, string[]>; attempts_left?: number };

let rowKey = 0;
const newRow = (): RecordRow => ({ key: `n${++rowKey}`, data: {} });

async function call<T>(path: string, init: RequestInit = {}, session?: string): Promise<T> {
  const headers = new Headers(init.headers);
  headers.set("Accept", "application/json");
  if (init.body) headers.set("Content-Type", "application/json");
  if (session) headers.set("X-Form-Session", session);
  const response = await fetch(`${apiBaseUrl()}/forms/data/${currentTenantSlug() ?? ""}/${path}`, { ...init, headers });
  const payload = (await response.json().catch(() => ({}))) as T & Failure;
  if (!response.ok)
    throw Object.assign(new Error(payload.message ?? "Algo falló. Intenta de nuevo."), { status: response.status, payload });
  return payload;
}

const CLOSED: Record<string, string> = {
  expired: "Este enlace ya venció. Pide a la tienda que te envíe uno nuevo.",
  locked: "Este enlace se bloqueó por seguridad después de varios intentos. Pide a la tienda uno nuevo.",
  revoked: "Este enlace ya no está disponible.",
};

export default function PublicFormPage({ params }: PageProps<"/f/[token]">) {
  const { token } = use(params);
  const { logoUrl } = useBranding();
  const [intro, setIntro] = useState<Intro | null>(null);
  const [fatal, setFatal] = useState<string | null>(null);
  const [questions, setQuestions] = useState<Questions | null>(null);
  const [rows, setRows] = useState<RecordRow[]>([]);
  const [account, setAccount] = useState<Record<string, unknown>>({});
  const [code, setCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [done, setDone] = useState<string | null>(null);

  useEffect(() => {
    call<{ data: Intro }>(token)
      .then((result) => setIntro(result.data))
      .catch((caught: Error) => setFatal(caught.message || "Este enlace no existe."));
  }, [token]);

  function load(data: Questions) {
    setQuestions(data);
    setAccount(Object.fromEntries(data.account_fields.map((field) => [field.key, field.value ?? ""])));
    const existing = (data.object?.records ?? []).map((record) => ({ id: record.id, key: `r${record.id}`, data: record.data }));
    setRows(existing.length > 0 || !data.object ? existing : [newRow()]);
  }

  async function verify(event?: FormEvent<HTMLFormElement>) {
    event?.preventDefault();
    setBusy(true);
    setError(null);
    try {
      load((await call<{ data: Questions }>(`${token}/verify`, { method: "POST", body: JSON.stringify({ code }) })).data);
    } catch (caught) {
      const failure = caught as Error & { status?: number; payload?: Failure };
      if (failure.status === 410 || failure.payload?.attempts_left === 0)
        setIntro((current) => (current ? { ...current, state: "locked" } : current));
      setError(failure.message);
    } finally {
      setBusy(false);
    }
  }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!questions) return;
    setBusy(true);
    setError(null);
    setFieldErrors({});
    const fields = questions.object?.fields ?? [];
    const records = rows
      .map((row) => ({ ...(row.id ? { id: row.id } : {}), data: cleanRecord(fields, row.data) }))
      .filter((row) => row.id || Object.keys(row.data).length > 0);
    const accountAnswers = Object.fromEntries(
      Object.entries(account).filter(([, value]) => value !== "" && value !== null && value !== undefined),
    );
    try {
      const result = await call<{ data: Questions & { message: string } }>(
        `${token}/submit`,
        { method: "POST", body: JSON.stringify({ account: accountAnswers, records }) },
        questions.session,
      );
      // Reload what is saved, so "Corregir" edits the new records instead of adding them twice.
      load({ ...result.data, session: questions.session });
      setDone(result.data.message);
    } catch (caught) {
      const failure = caught as Error & { status?: number; payload?: Failure };
      if (failure.status === 401) setQuestions(null);
      setFieldErrors(failure.payload?.errors ?? {});
      setError(failure.payload?.errors ? "Revisa los datos marcados." : failure.message);
    } finally {
      setBusy(false);
    }
  }

  const setRecordValue = (key: string, field: string, value: unknown) =>
    setRows((current) => current.map((row) => (row.key === key ? { ...row, data: { ...row.data, [field]: value } } : row)));

  return (
    <main className="min-h-screen bg-canvas px-4 py-8 sm:py-14">
      <div className="mx-auto max-w-xl">
        {logoUrl && (
          <div className="mb-3 flex justify-center">
            <CompanyLogo url={logoUrl} className="h-16 max-w-56 px-3 py-2" />
          </div>
        )}
        {intro && (
          <p className="mb-3 text-center text-sm font-semibold tracking-wide text-brand-800 uppercase">{intro.company}</p>
        )}
        <section className="card p-6 sm:p-8">
          {!intro && !fatal && (
            <p className="flex items-center justify-center gap-2 py-10 text-muted">
              <Spinner /> Cargando…
            </p>
          )}
          {fatal && <p className="py-8 text-center text-muted">{fatal}</p>}

          {intro && intro.state !== "open" && !questions && !done && (
            <div className="py-6 text-center">
              <Lock className="mx-auto size-10 text-muted" aria-hidden="true" />
              <p className="mt-3 text-ink">{CLOSED[intro.state]}</p>
            </div>
          )}

          {intro && intro.state === "open" && !questions && !done && (
            <form onSubmit={verify} className="space-y-4">
              <h1 className="font-display text-2xl font-semibold text-ink">{intro.title}</h1>
              {intro.intro && <p className="whitespace-pre-line text-muted">{intro.intro}</p>}
              <div className="flex gap-3 rounded-lg border border-brand-200 bg-brand-50 p-4 text-sm text-brand-900">
                <ShieldCheck className="size-5 shrink-0" aria-hidden="true" />
                <p>
                  {intro.verification === "none"
                    ? "Este enlace es personal: no lo compartas."
                    : `Para proteger tus datos, primero confirma que eres tú. ${intro.verification_hint ?? ""}`}
                </p>
              </div>
              {intro.verification !== "none" && (
                <label className="field">
                  Últimos 4 dígitos
                  <input
                    className="input text-center text-2xl tracking-[0.5em]"
                    inputMode="numeric"
                    autoComplete="off"
                    pattern="[0-9]{4}"
                    maxLength={4}
                    required
                    value={code}
                    onChange={(event) => setCode(event.target.value.replace(/\D/g, "").slice(0, 4))}
                  />
                </label>
              )}
              {error && (
                <p className="error-text" role="alert">
                  {error}
                </p>
              )}
              <ActionButton
                type="submit"
                className="btn-primary w-full justify-center"
                pending={busy}
                pendingLabel="Verificando…"
              >
                Continuar
              </ActionButton>
            </form>
          )}

          {questions && !done && (
            <form onSubmit={submit} className="space-y-6">
              <div>
                <h1 className="font-display text-2xl font-semibold text-ink">
                  {questions.customer ? `Hola, ${questions.customer}` : intro?.title}
                </h1>
                {questions.submitted_at && (
                  <p className="mt-1 text-sm text-muted">Ya nos habías enviado tus datos. Puedes corregirlos o agregar más.</p>
                )}
              </div>

              {questions.account_fields.length > 0 && (
                <fieldset className="space-y-3">
                  <legend className="mb-2 font-semibold text-ink">Tus datos</legend>
                  {questions.account_fields.map((field) => (
                    <Input
                      key={field.key}
                      field={field}
                      value={account[field.key]}
                      error={fieldErrors[`account.${field.key}`]?.[0]}
                      onChange={(value) => setAccount((current) => ({ ...current, [field.key]: value }))}
                    />
                  ))}
                </fieldset>
              )}

              {questions.object && (
                <fieldset className="space-y-4">
                  <legend className="mb-2 font-semibold text-ink">{questions.object.plural_label}</legend>
                  {rows.map((row, index) => (
                    <div key={row.key} className="rounded-lg border border-line p-4">
                      <div className="mb-3 flex items-center justify-between">
                        <p className="text-sm font-semibold text-ink">
                          {questions.object?.label} {questions.object?.allow_multiple ? index + 1 : ""}
                        </p>
                        {!row.id && rows.length > 1 && (
                          <button
                            type="button"
                            className="text-sm text-muted hover:text-red-700"
                            onClick={() => setRows((current) => current.filter((item) => item.key !== row.key))}
                          >
                            <Trash2 className="inline size-4" aria-hidden="true" /> Quitar
                          </button>
                        )}
                      </div>
                      <div className="grid gap-3 sm:grid-cols-2">
                        {questions.object?.fields.map((field) => (
                          <Input
                            key={field.key}
                            field={field}
                            value={row.data[field.key]}
                            error={fieldErrors[`records.${index}.data.${field.key}`]?.[0]}
                            onChange={(value) => setRecordValue(row.key, field.key, value)}
                          />
                        ))}
                      </div>
                    </div>
                  ))}
                  {(questions.object.allow_multiple ? rows.length < 20 : rows.length === 0) && (
                    <button
                      type="button"
                      className="btn-secondary w-full justify-center"
                      onClick={() => setRows((current) => [...current, newRow()])}
                    >
                      <Plus className="size-4" aria-hidden="true" /> Agregar {questions.object.label.toLowerCase()}
                    </button>
                  )}
                </fieldset>
              )}

              {error && (
                <p className="error-text" role="alert">
                  {error}
                </p>
              )}
              <ActionButton type="submit" className="btn-primary w-full justify-center" pending={busy} pendingLabel="Enviando…">
                Enviar
              </ActionButton>
            </form>
          )}

          {done && (
            <div className="py-6 text-center">
              <CheckCircle2 className="mx-auto size-12 text-emerald-600" aria-hidden="true" />
              <p className="mt-3 text-lg text-ink">{done}</p>
              <button type="button" className="btn-secondary mt-6" onClick={() => setDone(null)}>
                Corregir o agregar más
              </button>
            </div>
          )}
        </section>
        <p className="mt-4 text-center text-xs text-muted">
          Tus datos solo los ve {intro?.company ?? "la tienda"} y se usan para atenderte mejor.
        </p>
      </div>
    </main>
  );
}

function Input({
  field,
  value,
  error,
  onChange,
}: {
  field: FormField;
  value: unknown;
  error?: string;
  onChange: (value: unknown) => void;
}) {
  const label = (
    <span>
      {field.label}
      {field.required && <span className="text-red-700"> *</span>}
    </span>
  );
  const text = value === null || value === undefined ? "" : String(value);
  let control;
  if (field.type === "select" || field.type === "boolean") {
    const options =
      field.type === "boolean"
        ? [
            { value: "1", label: "Sí" },
            { value: "0", label: "No" },
          ]
        : field.options.map((option) => ({ value: option, label: option }));
    const current =
      field.type === "boolean"
        ? value === true || text === "1" || text === "true"
          ? "1"
          : value === false || text === "0" || text === "false"
            ? "0"
            : ""
        : text;
    control = (
      <Select
        aria-label={field.label}
        options={options}
        value={current}
        placeholder="Elige…"
        required={field.required}
        onChange={(next) => onChange(field.type === "boolean" ? next === "1" : next)}
      />
    );
  } else {
    const type = field.type === "number" ? "number" : field.type === "date" ? "date" : field.type === "email" ? "email" : "text";
    control = (
      <input
        className="input"
        type={type}
        required={field.required}
        max={type === "date" ? new Date().toISOString().slice(0, 10) : undefined}
        step={type === "number" ? "any" : undefined}
        value={text}
        onChange={(event) => onChange(event.target.value)}
      />
    );
  }
  return (
    <label className="field">
      {label}
      {control}
      {error && <span className="error-text text-xs">{error}</span>}
    </label>
  );
}
