"use client";

import { type FormEvent, useEffect, useMemo, useState } from "react";

import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Select } from "@/components/ui/Select";
import { requestApi } from "@/lib/api/client";
import type { DataForm, FormOptions, Verification } from "@/lib/dataForms";
import { useAction } from "@/lib/useAction";

type Draft = {
  name: string;
  title: string;
  intro: string;
  thanks: string;
  account_fields: string[];
  object_type_id: string;
  object_fields: string[];
  allow_multiple: boolean;
  verification: Verification;
  link_days: string;
  is_active: boolean;
};

function draftOf(form: DataForm | null): Draft {
  if (form) {
    return {
      name: form.name,
      title: form.title,
      intro: form.intro ?? "",
      thanks: form.thanks ?? "",
      account_fields: form.account_fields,
      object_type_id: form.object_type_id ? String(form.object_type_id) : "",
      object_fields: form.object_fields,
      allow_multiple: form.allow_multiple,
      verification: form.verification,
      link_days: String(form.link_days),
      is_active: form.is_active,
    };
  }
  return {
    name: "",
    title: "",
    intro: "",
    thanks: "¡Gracias! Ya quedaron guardados tus datos.",
    account_fields: [],
    object_type_id: "",
    object_fields: [],
    allow_multiple: true,
    verification: "document_last4",
    link_days: "15",
    is_active: true,
  };
}

/** Create or edit a data form: texts, what to ask, the customer check and how long links last. */
export function FormEditor({
  open,
  form,
  options,
  onClose,
  onSaved,
}: {
  open: boolean;
  form: DataForm | null;
  options: FormOptions | null;
  onClose: () => void;
  onSaved: () => void;
}) {
  const [draft, setDraft] = useState<Draft>(() => draftOf(form));
  const action = useAction();

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    if (open) setDraft(draftOf(form));
  }, [open, form]);

  const object = useMemo(
    () => options?.objects.find((item) => String(item.id) === draft.object_type_id) ?? null,
    [options, draft.object_type_id],
  );
  const hint = options?.verifications.find((item) => item.key === draft.verification)?.hint;
  const set = <K extends keyof Draft>(key: K, value: Draft[K]) => setDraft((current) => ({ ...current, [key]: value }));
  const toggle = (key: "account_fields" | "object_fields", value: string) =>
    setDraft((current) => ({
      ...current,
      [key]: current[key].includes(value) ? current[key].filter((item) => item !== value) : [...current[key], value],
    }));

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const body = {
      ...draft,
      object_type_id: draft.object_type_id ? Number(draft.object_type_id) : null,
      object_fields: object
        ? draft.object_fields.filter((key) => object.fields.some((field) => field.key === key && !field.required))
        : [],
      link_days: Number(draft.link_days),
    };
    const saved = await action.run(
      () =>
        requestApi(form ? `/data-forms/${form.id}` : "/data-forms", {
          method: form ? "PUT" : "POST",
          body: JSON.stringify(body),
        }),
      { success: form ? "Formulario actualizado." : "Formulario creado.", fallback: "No se pudo guardar el formulario." },
    );
    if (saved) {
      onSaved();
      close();
    }
  }

  function close() {
    action.clearError();
    onClose();
  }

  const objectOptions = [
    { value: "", label: "Ninguno (solo datos de la cuenta)" },
    ...(options?.objects ?? []).map((item) => ({ value: String(item.id), label: item.plural_label })),
  ];

  return (
    <Modal
      open={open}
      onClose={close}
      busy={action.pending}
      size="lg"
      title={form ? "Editar formulario" : "Nuevo formulario"}
      description="Elige qué datos pedir. Cada cliente recibirá su propio enlace; lo que responda se guarda en su cuenta."
    >
      <form className="grid gap-4 sm:grid-cols-2" onSubmit={save}>
        <label className="field">
          Nombre interno
          <input
            className="input"
            required
            maxLength={160}
            placeholder="Ej. Actualización de datos"
            value={draft.name}
            onChange={(event) => set("name", event.target.value)}
          />
          <span className="text-xs text-muted">Solo lo ven tus usuarios. De aquí sale la variable para recorridos.</span>
          <FieldError message={action.error?.field("name")} />
        </label>
        <label className="field">
          Título que ve el cliente
          <input
            className="input"
            required
            maxLength={160}
            placeholder="Ej. Ayúdanos a completar tus datos"
            value={draft.title}
            onChange={(event) => set("title", event.target.value)}
          />
          <FieldError message={action.error?.field("title")} />
        </label>
        <label className="field sm:col-span-2">
          Texto de bienvenida
          <textarea
            className="input min-h-20"
            maxLength={2000}
            placeholder="Ej. Con esta información te atendemos mejor y te avisamos a tiempo lo que necesitas."
            value={draft.intro}
            onChange={(event) => set("intro", event.target.value)}
          />
          <span className="text-xs text-muted">
            Explica para qué pides los datos: los clientes responden más cuando ven el beneficio.
          </span>
        </label>

        <fieldset className="sm:col-span-2 rounded-lg border border-line p-4">
          <legend className="px-1 text-sm font-semibold text-ink">Registros que llena el cliente</legend>
          <div className="grid gap-3 sm:grid-cols-2">
            <label className="field">
              Objeto
              <Select
                aria-label="Objeto"
                options={objectOptions}
                value={draft.object_type_id}
                onChange={(value) =>
                  // Choosing an object asks all its fields; uncheck the ones you don't need.
                  setDraft((current) => ({
                    ...current,
                    object_type_id: value,
                    object_fields:
                      options?.objects
                        .find((item) => String(item.id) === value)
                        ?.fields.filter((field) => !field.required)
                        .map((field) => field.key) ?? [],
                  }))
                }
              />
              <FieldError message={action.error?.field("object_type_id")} />
            </label>
            {object && (
              <label className="flex items-center gap-2 pt-6 text-sm">
                <input
                  type="checkbox"
                  className="size-4 accent-brand-700"
                  checked={draft.allow_multiple}
                  onChange={(event) => set("allow_multiple", event.target.checked)}
                />
                Puede registrar varios (hasta 20)
              </label>
            )}
          </div>
          {object && (
            <>
              <p className="mt-3 text-xs text-muted">
                Campos a pedir. Los obligatorios del objeto siempre se piden; los calculados (como la etapa de vida) se completan
                solos.
              </p>
              <div className="mt-2 grid gap-2 sm:grid-cols-3">
                {object.fields.map((field) => (
                  <label key={field.key} className="flex items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      className="size-4 accent-brand-700"
                      checked={field.required || draft.object_fields.includes(field.key)}
                      disabled={field.required}
                      onChange={() => toggle("object_fields", field.key)}
                    />
                    {field.label}
                    {field.required && <span className="text-xs text-muted">(obligatorio)</span>}
                  </label>
                ))}
              </div>
              <FieldError message={action.error?.field("object_fields")} />
            </>
          )}
        </fieldset>

        <fieldset className="sm:col-span-2 rounded-lg border border-line p-4">
          <legend className="px-1 text-sm font-semibold text-ink">Datos de la cuenta</legend>
          <p className="text-xs text-muted">
            Opcional. El cliente ve el valor actual y puede corregirlo; si lo deja vacío, no se borra nada.
          </p>
          <div className="mt-2 grid gap-2 sm:grid-cols-3">
            {(options?.account_fields ?? []).map((field) => (
              <label key={field.key} className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  className="size-4 accent-brand-700"
                  checked={draft.account_fields.includes(field.key)}
                  onChange={() => toggle("account_fields", field.key)}
                />
                {field.label}
              </label>
            ))}
          </div>
          <FieldError message={action.error?.field("account_fields")} />
        </fieldset>

        <label className="field">
          Verificación del cliente
          <Select
            aria-label="Verificación"
            options={(options?.verifications ?? []).map((item) => ({ value: item.key, label: item.label }))}
            value={draft.verification}
            onChange={(value) => set("verification", value as Verification)}
          />
          {hint && <span className="text-xs text-muted">{hint}</span>}
          <FieldError message={action.error?.field("verification")} />
        </label>
        <label className="field">
          Vigencia de cada enlace (días)
          <input
            className="input"
            type="number"
            min={1}
            max={90}
            required
            value={draft.link_days}
            onChange={(event) => set("link_days", event.target.value)}
          />
          <span className="text-xs text-muted">
            Cuenta desde que se envía. Un enlace vencido se reemplaza por uno nuevo en el siguiente envío.
          </span>
          <FieldError message={action.error?.field("link_days")} />
        </label>
        <label className="field sm:col-span-2">
          Mensaje final
          <input
            className="input"
            maxLength={1000}
            value={draft.thanks}
            onChange={(event) => set("thanks", event.target.value)}
          />
        </label>
        <label className="flex items-center gap-2 text-sm sm:col-span-2">
          <input
            type="checkbox"
            className="size-4 accent-brand-700"
            checked={draft.is_active}
            onChange={(event) => set("is_active", event.target.checked)}
          />
          Formulario activo (si lo desactivas, los enlaces enviados dejan de abrir)
        </label>
        <div className="sm:col-span-2">
          <ModalActions error={action.error && Object.keys(action.error.errors).length === 0 ? action.error.message : null}>
            <button type="button" className="btn-secondary" disabled={action.pending} onClick={close}>
              Cancelar
            </button>
            <ActionButton type="submit" pending={action.pending} pendingLabel="Guardando…">
              Guardar formulario
            </ActionButton>
          </ModalActions>
        </div>
      </form>
    </Modal>
  );
}
