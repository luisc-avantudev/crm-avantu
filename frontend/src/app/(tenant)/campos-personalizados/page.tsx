"use client";

import { Pencil, Plus, SlidersHorizontal } from "lucide-react";
import { type FormEvent, Suspense, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { ActionButton, FieldError, SkeletonRows } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

type Field = {
  id: number;
  key: string;
  label: string;
  type: "text" | "number" | "date" | "boolean" | "email" | "select";
  is_required: boolean;
  is_active: boolean;
  options: string[];
  position: number;
};
type Resource<T> = { data: T };
type Editor = Field | "new" | null;

const types = [
  { value: "text", label: "Texto" },
  { value: "number", label: "Número" },
  { value: "date", label: "Fecha" },
  { value: "boolean", label: "Sí o no" },
  { value: "email", label: "Correo" },
  { value: "select", label: "Lista de opciones" },
];

function FieldsScreen() {
  const [fields, setFields] = useState<Field[] | null>(null);
  const [editor, setEditor] = useState<Editor>(null);
  const [loadError, setLoadError] = useState("");
  const action = useAction();
  const current = editor && editor !== "new" ? editor : null;

  const load = useCallback(async () => {
    try {
      const response = await requestApi<Resource<Field[]>>("/field-definitions");
      setFields(response.data);
      setLoadError("");
    } catch (caught) {
      setLoadError(errorMessage(caught, "No se pudieron cargar los campos."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const type = String(form.get("type")) as Field["type"];
    const body = {
      key: String(form.get("key") ?? "")
        .trim()
        .toLowerCase(),
      label: String(form.get("label") ?? "").trim(),
      type,
      is_required: form.get("is_required") === "on",
      is_active: form.get("is_active") === "on",
      options:
        type === "select"
          ? String(form.get("options") ?? "")
              .split("\n")
              .map((value) => value.trim())
              .filter(Boolean)
          : [],
    };
    const saved = await action.run(
      async () => {
        await requestApi<Resource<Field>>(current ? `/field-definitions/${current.id}` : "/field-definitions", {
          method: current ? "PATCH" : "POST",
          body: JSON.stringify(body),
        });
      },
      { success: current ? "Campo actualizado." : "Campo creado.", fallback: "No se pudo guardar el campo." },
    );
    if (saved) {
      setEditor(null);
      await load();
    }
  }

  async function remove(field: Field) {
    if (
      !window.confirm(
        `¿Eliminar el campo “${field.label}”? Los valores guardados en cuentas se conservarán, pero dejarán de mostrarse.`,
      )
    )
      return;
    try {
      await requestApi<void>(`/field-definitions/${field.id}`, { method: "DELETE" });
      toast.success("Campo eliminado.");
      await load();
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo eliminar el campo."));
    }
  }

  function close() {
    setEditor(null);
    action.clearError();
  }

  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Campos personalizados"
        description="Define datos adicionales que aparecerán en las fichas de cuentas."
        actions={
          <button type="button" className="btn-primary" onClick={() => setEditor("new")}>
            <Plus className="size-4" aria-hidden="true" /> Nuevo campo
          </button>
        }
      />
      <Panel
        className="screen-fill"
        title="Campos de cuenta"
        description={fields === null ? "Cargando…" : `${fields.length} campos`}
        bodyClassName="table-scroll"
        actions={
          loadError && (
            <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load()}>
              Reintentar
            </button>
          )
        }
      >
        {loadError && (
          <p className="error-text px-5 py-3" role="alert">
            {loadError}
          </p>
        )}
        <table className="table">
          <thead>
            <tr>
              <th>Etiqueta</th>
              <th>Clave API</th>
              <th>Tipo</th>
              <th>Requerido</th>
              <th>Estado</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {fields === null && <SkeletonRows columns={6} />}
            {fields?.map((field) => (
              <tr key={field.id}>
                <td className="font-medium">{field.label}</td>
                <td>
                  <code className="rounded bg-canvas px-2 py-1 text-xs">{field.key}</code>
                </td>
                <td>{types.find((item) => item.value === field.type)?.label ?? field.type}</td>
                <td>{field.is_required ? "Sí" : "No"}</td>
                <td>
                  <span
                    className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${field.is_active ? "bg-emerald-50 text-emerald-700" : "bg-canvas text-muted"}`}
                  >
                    {field.is_active ? "Activo" : "Inactivo"}
                  </span>
                </td>
                <td className="text-right">
                  <div className="flex justify-end gap-2">
                    <button
                      type="button"
                      className="btn-secondary px-2.5 py-1.5"
                      onClick={() => setEditor(field)}
                      aria-label={`Editar ${field.label}`}
                    >
                      <Pencil className="size-4" aria-hidden="true" />
                    </button>
                    <button type="button" className="btn-danger px-3 py-1.5" onClick={() => void remove(field)}>
                      Eliminar
                    </button>
                  </div>
                </td>
              </tr>
            ))}
            {fields?.length === 0 && (
              <tr>
                <td colSpan={6} className="py-10">
                  <EmptyState icon={<SlidersHorizontal className="size-6" aria-hidden="true" />} title="Todavía no hay campos">
                    Crea campos para adaptar las fichas a tu operación.
                  </EmptyState>
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </Panel>
      <Modal
        open={editor !== null}
        onClose={close}
        busy={action.pending}
        title={current ? "Editar campo" : "Nuevo campo"}
        description="La clave se guarda en custom_fields y no cambia al editar."
      >
        <form key={current?.id ?? "new-field"} className="grid gap-4 sm:grid-cols-2" onSubmit={save}>
          <label className="field">
            Etiqueta
            <input className="input" name="label" required maxLength={120} defaultValue={current?.label ?? ""} />
            <FieldError message={action.error?.field("label")} />
          </label>
          <label className="field">
            Clave API
            <input
              className="input"
              name="key"
              required
              disabled={current !== null}
              pattern="[a-z][a-z0-9_]*"
              maxLength={80}
              defaultValue={current?.key ?? ""}
              placeholder="fecha_ultima_compra"
            />
            <FieldError message={action.error?.field("key")} />
          </label>
          <label className="field">
            Tipo
            <Select name="type" options={types} defaultValue={current?.type ?? "text"} />
            <FieldError message={action.error?.field("type")} />
          </label>
          <div className="flex flex-col justify-center gap-2 pt-5 text-sm">
            <label className="flex items-center gap-2">
              <input
                type="checkbox"
                name="is_required"
                className="size-4 accent-brand-700"
                defaultChecked={current?.is_required ?? false}
              />{" "}
              Requerido al guardar cuenta
            </label>
            <label className="flex items-center gap-2">
              <input
                type="checkbox"
                name="is_active"
                className="size-4 accent-brand-700"
                defaultChecked={current?.is_active ?? true}
              />{" "}
              Campo activo
            </label>
          </div>
          <label className="field sm:col-span-2">
            Opciones (una por línea, solo para listas)
            <textarea className="input min-h-24" name="options" defaultValue={current?.options.join("\n") ?? ""} />
            <FieldError message={action.error?.field("options")} />
          </label>
          <div className="sm:col-span-2">
            <ModalActions error={action.error && Object.keys(action.error.errors).length === 0 ? action.error.message : null}>
              <button type="button" className="btn-secondary" disabled={action.pending} onClick={close}>
                Cancelar
              </button>
              <ActionButton type="submit" pending={action.pending} pendingLabel="Guardando…">
                Guardar campo
              </ActionButton>
            </ModalActions>
          </div>
        </form>
      </Modal>
    </div>
  );
}

export default function FieldsPage() {
  return (
    <RequirePermission permission="accounts.manage">
      <Suspense>
        <FieldsScreen />
      </Suspense>
    </RequirePermission>
  );
}
