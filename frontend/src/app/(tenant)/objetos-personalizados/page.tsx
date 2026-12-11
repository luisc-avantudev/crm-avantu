"use client";

import { Calculator, Database, Link2, Pencil, Plus, Search, Trash2 } from "lucide-react";
import { type FormEvent, Suspense, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan } from "@/components/session";
import { ActionButton, FieldError, SkeletonRows } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

type Field = {
  key: string;
  label: string;
  type: "text" | "number" | "date" | "email" | "boolean" | "select" | "calculated";
  required?: boolean;
  options?: string[];
  formula?: Record<string, string | string[]>;
};
type ObjectType = {
  id: number;
  key: string;
  label: string;
  plural_label: string;
  is_catalog: boolean;
  fields: Field[];
  records_count?: number;
};
type Account = { id: number; name: string };
type RecordItem = { id: number; account_id: number | null; account_name?: string | null; data: Record<string, unknown> };
type Resource<T> = { data: T };
type Page<T> = { data: T[]; meta: { total: number } };
type Editor = ObjectType | "new" | null;
type RecordEditor = RecordItem | "new" | null;

const fieldTypes = [
  { value: "text", label: "Texto" },
  { value: "number", label: "Número" },
  { value: "date", label: "Fecha" },
  { value: "email", label: "Correo" },
  { value: "boolean", label: "Sí o no" },
  { value: "select", label: "Lista" },
  { value: "calculated", label: "Calculado" },
];
const formulaTypes = [
  { value: "sum", label: "Sumar números" },
  { value: "subtract", label: "Restar números" },
  { value: "multiply", label: "Multiplicar" },
  { value: "divide", label: "Dividir" },
  { value: "days_between", label: "Días entre fechas" },
  { value: "days_since", label: "Días desde una fecha" },
  { value: "add_days", label: "Sumar días a una fecha" },
];

function ObjectsScreen() {
  const canManage = useCan("accounts.manage");
  const [objects, setObjects] = useState<ObjectType[] | null>(null);
  const [accounts, setAccounts] = useState<Account[]>([]);
  const [selected, setSelected] = useState<ObjectType | null>(null);
  const [records, setRecords] = useState<RecordItem[]>([]);
  const [editor, setEditor] = useState<Editor>(null);
  const [recordEditor, setRecordEditor] = useState<RecordEditor>(null);
  const [schemaFields, setSchemaFields] = useState<Field[]>([]);
  const [loadError, setLoadError] = useState("");
  const [search, setSearch] = useState("");
  const [filterField, setFilterField] = useState("");
  const [filterValue, setFilterValue] = useState("");
  const definitionAction = useAction();
  const recordAction = useAction();
  const editingObject = editor && editor !== "new" ? editor : null;
  const editingRecord = recordEditor && recordEditor !== "new" ? recordEditor : null;

  const loadObjects = useCallback(async () => {
    try {
      const result = await requestApi<Resource<ObjectType[]>>("/custom-objects");
      setObjects(result.data);
      setLoadError("");
    } catch (caught) {
      setLoadError(errorMessage(caught, "No se pudieron cargar los objetos."));
    }
  }, []);

  const loadRecords = useCallback(async () => {
    if (!selected) return;
    const params = new URLSearchParams({ per_page: "100" });
    if (search.trim()) params.set("search", search.trim());
    if (filterField && filterValue.trim()) {
      params.set("field", filterField);
      params.set("value", filterValue.trim());
    }
    try {
      const result = await requestApi<Page<RecordItem>>(`/custom-objects/${selected.key}/records?${params.toString()}`);
      setRecords(result.data);
      setLoadError("");
    } catch (caught) {
      setLoadError(errorMessage(caught, "No se pudieron cargar los registros."));
    }
  }, [filterField, filterValue, search, selected]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadObjects();
    requestApi<Page<Account>>("/accounts?per_page=100")
      .then((result) => setAccounts(result.data))
      .catch(() => undefined);
  }, [loadObjects]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadRecords();
  }, [loadRecords]);

  function chooseType(type: ObjectType) {
    setSelected(type);
    setRecords([]);
    setFilterField("");
    setFilterValue("");
    setSearch("");
  }

  function addSchemaField() {
    const n = schemaFields.length + 1;
    setSchemaFields([...schemaFields, { key: `campo_${n}`, label: `Campo ${n}`, type: "text", required: false }]);
  }

  function updateSchemaField(index: number, update: Partial<Field>) {
    setSchemaFields((current) => current.map((field, item) => (item === index ? { ...field, ...update } : field)));
  }

  async function saveObject(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = {
      key: String(form.get("key") ?? "")
        .trim()
        .toLowerCase(),
      label: String(form.get("label") ?? "").trim(),
      plural_label: String(form.get("plural_label") ?? "").trim(),
      is_catalog: form.get("is_catalog") === "on",
      fields: schemaFields.map((field) => ({ ...field, options: field.type === "select" ? (field.options ?? []) : [] })),
    };
    const saved = await definitionAction.run(
      async () => {
        const result = await requestApi<Resource<ObjectType>>(
          editingObject ? `/custom-objects/${editingObject.key}` : "/custom-objects",
          {
            method: editingObject ? "PATCH" : "POST",
            body: JSON.stringify(body),
          },
        );
        setSelected(result.data);
      },
      { success: editingObject ? "Objeto actualizado." : "Objeto creado.", fallback: "No se pudo guardar el objeto." },
    );
    if (saved) {
      setEditor(null);
      await loadObjects();
    }
  }

  async function saveRecord(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected) return;
    const form = new FormData(event.currentTarget);
    const data: Record<string, unknown> = {};
    for (const field of selected.fields) {
      if (field.type === "calculated") continue;
      const value = form.get(`record_${field.key}`);
      if (field.type === "boolean") data[field.key] = value === "on";
      else if (value === "" || value === null) data[field.key] = null;
      else if (field.type === "number") data[field.key] = Number(value);
      else data[field.key] = String(value);
    }
    const accountId = selected.is_catalog ? null : Number(form.get("account_id"));
    const saved = await recordAction.run(
      async () => {
        await requestApi<Resource<RecordItem>>(
          editingRecord
            ? `/custom-objects/${selected.key}/records/${editingRecord.id}`
            : `/custom-objects/${selected.key}/records`,
          { method: editingRecord ? "PATCH" : "POST", body: JSON.stringify({ account_id: accountId, data }) },
        );
      },
      {
        success: editingRecord ? "Registro actualizado." : "Registro creado.",
        fallback: "No se pudo guardar el registro.",
      },
    );
    if (saved) {
      setRecordEditor(null);
      await loadRecords();
      await loadObjects();
    }
  }

  async function deleteObject(type: ObjectType) {
    if (!window.confirm(`Eliminar ${type.label} y sus ${type.records_count ?? 0} registros asociados?`)) return;
    try {
      await requestApi<void>(`/custom-objects/${type.key}`, { method: "DELETE" });
      toast.success("Objeto eliminado.");
      if (selected?.id === type.id) setSelected(null);
      await loadObjects();
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo eliminar el objeto."));
    }
  }

  function closeObject() {
    setEditor(null);
    definitionAction.clearError();
  }
  function closeRecord() {
    setRecordEditor(null);
    recordAction.clearError();
  }

  const formulaFieldOptions = (index: number, types: string[]) =>
    schemaFields
      .filter((field, item) => item !== index && types.includes(field.type))
      .map((field) => ({ value: field.key, label: field.label }));

  return (
    <div className="space-y-6">
      <PageHeader
        title="Objetos y catálogos"
        description="Crea registros propios y vincúlalos con las cuentas."
        actions={
          canManage && (
            <button
              type="button"
              className="btn-primary"
              onClick={() => {
                setSchemaFields([{ key: "nombre", label: "Nombre", type: "text", required: true }]);
                setEditor("new");
              }}
            >
              <Plus className="size-4" aria-hidden="true" /> Nuevo objeto
            </button>
          )
        }
      />

      <Panel
        title="Definiciones"
        description={objects === null ? "Cargando…" : `${objects.length} objetos y catálogos`}
        bodyClassName="p-0"
        actions={
          loadError && (
            <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void loadObjects()}>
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
        <div className="overflow-x-auto">
          <table className="table">
            <thead>
              <tr>
                <th>Nombre</th>
                <th>Clave</th>
                <th>Campos</th>
                <th>Registros</th>
                <th>Clase</th>
                {canManage && <th />}
              </tr>
            </thead>
            <tbody>
              {objects === null && <SkeletonRows columns={canManage ? 6 : 5} />}
              {objects?.map((type) => (
                <tr key={type.id} className={selected?.id === type.id ? "bg-brand-50/70" : undefined}>
                  <td>
                    <button
                      type="button"
                      className="font-semibold text-brand-800 hover:underline"
                      onClick={() => chooseType(type)}
                    >
                      {type.plural_label}
                    </button>
                  </td>
                  <td>
                    <code className="text-xs">{type.key}</code>
                  </td>
                  <td>{type.fields.length}</td>
                  <td>{type.records_count ?? 0}</td>
                  <td>{type.is_catalog ? "Catálogo" : "Objeto"}</td>
                  {canManage && (
                    <td className="text-right">
                      <div className="flex justify-end gap-2">
                        <button
                          type="button"
                          className="btn-secondary px-2.5 py-1.5"
                          onClick={() => {
                            setSchemaFields(type.fields);
                            setEditor(type);
                          }}
                          aria-label={`Editar ${type.label}`}
                        >
                          <Pencil className="size-4" aria-hidden="true" />
                        </button>
                        <button
                          type="button"
                          className="btn-danger px-2.5 py-1.5"
                          onClick={() => void deleteObject(type)}
                          aria-label={`Eliminar ${type.label}`}
                        >
                          <Trash2 className="size-4" aria-hidden="true" />
                        </button>
                      </div>
                    </td>
                  )}
                </tr>
              ))}
              {objects?.length === 0 && (
                <tr>
                  <td colSpan={canManage ? 6 : 5} className="py-8">
                    <EmptyState icon={<Database className="size-6" aria-hidden="true" />} title="Sin objetos definidos">
                      Crea un objeto para guardar información vinculada a las cuentas, o un catálogo sin cuenta asociada.
                    </EmptyState>
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </Panel>

      {selected && (
        <Panel
          title={selected.plural_label}
          description={selected.is_catalog ? "Registros reutilizables del catálogo." : "Cada registro pertenece a una cuenta."}
          bodyClassName="p-0"
          actions={
            canManage && (
              <button type="button" className="btn-primary" onClick={() => setRecordEditor("new")}>
                <Plus className="size-4" aria-hidden="true" /> Nuevo registro
              </button>
            )
          }
        >
          <div className="grid gap-2 border-b border-line p-4 lg:grid-cols-[1fr_12rem_1fr_auto]">
            <label className="relative">
              <Search
                className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted"
                aria-hidden="true"
              />
              <input
                className="input pl-9"
                aria-label="Buscar registros"
                placeholder="Buscar registros"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
              />
            </label>
            <Select
              aria-label="Filtrar por campo"
              options={[
                { value: "", label: "Todos los campos" },
                ...selected.fields.map((field) => ({ value: field.key, label: field.label })),
              ]}
              value={filterField}
              onChange={setFilterField}
            />
            <input
              className="input"
              placeholder="Valor exacto"
              value={filterValue}
              onChange={(event) => setFilterValue(event.target.value)}
            />
            <button type="button" className="btn-secondary" onClick={() => void loadRecords()}>
              Filtrar
            </button>
          </div>
          <div className="table-scroll-capped">
            <table className="table">
              <thead>
                <tr>
                  {!selected.is_catalog && <th>Cuenta</th>}
                  {selected.fields.map((field) => (
                    <th key={field.key}>{field.label}</th>
                  ))}
                  {canManage && <th />}
                </tr>
              </thead>
              <tbody>
                {records.map((record) => (
                  <tr key={record.id}>
                    {!selected.is_catalog && (
                      <td>
                        <Link2 className="mr-1 inline size-3.5 text-muted" aria-hidden="true" />
                        {record.account_name ?? "—"}
                      </td>
                    )}
                    {selected.fields.map((field) => (
                      <td key={field.key}>
                        {field.type === "boolean"
                          ? record.data[field.key]
                            ? "Sí"
                            : "No"
                          : String(record.data[field.key] ?? "—")}
                      </td>
                    ))}
                    {canManage && (
                      <td className="text-right">
                        <button
                          type="button"
                          className="btn-secondary px-2.5 py-1.5"
                          aria-label="Editar registro"
                          onClick={() => setRecordEditor(record)}
                        >
                          <Pencil className="size-4" aria-hidden="true" />
                        </button>
                      </td>
                    )}
                  </tr>
                ))}
                {records.length === 0 && (
                  <tr>
                    <td
                      colSpan={selected.fields.length + (selected.is_catalog ? 1 : 2)}
                      className="py-8 text-center text-sm text-muted"
                    >
                      No hay registros que coincidan.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </Panel>
      )}

      <Modal
        open={editor !== null}
        onClose={closeObject}
        busy={definitionAction.pending}
        title={editingObject ? "Editar definición" : "Nuevo objeto"}
        description="Configura campos simples o cálculos seguros entre campos y fechas."
        size="lg"
      >
        <form className="space-y-5" onSubmit={saveObject}>
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="field">
              Nombre
              <input className="input" name="label" required defaultValue={editingObject?.label ?? ""} />
              <FieldError message={definitionAction.error?.field("label")} />
            </label>
            <label className="field">
              Nombre plural
              <input className="input" name="plural_label" required defaultValue={editingObject?.plural_label ?? ""} />
            </label>
            <label className="field">
              Clave API
              <input
                className="input"
                name="key"
                required
                disabled={editingObject !== null}
                pattern="[a-z][a-z0-9_-]*"
                maxLength={60}
                defaultValue={editingObject?.key ?? ""}
                placeholder="mascotas"
              />
              <FieldError message={definitionAction.error?.field("key")} />
            </label>
            <label className="flex items-center gap-2 pt-6 text-sm">
              <input
                type="checkbox"
                name="is_catalog"
                className="size-4 accent-brand-700"
                defaultChecked={editingObject?.is_catalog ?? false}
              />{" "}
              Es un catálogo sin cuenta asociada
            </label>
          </div>
          <div className="space-y-3">
            <div className="flex items-center justify-between">
              <h3 className="font-semibold">Campos</h3>
              <button type="button" className="btn-secondary px-3 py-1.5" onClick={addSchemaField}>
                <Plus className="size-4" aria-hidden="true" /> Agregar campo
              </button>
            </div>
            {schemaFields.map((field, index) => (
              <div key={`${index}-${field.key}`} className="rounded-xl border border-line bg-canvas/40 p-4">
                <div className="grid gap-3 sm:grid-cols-2">
                  <label className="field">
                    Etiqueta
                    <input
                      className="input"
                      value={field.label}
                      onChange={(event) => updateSchemaField(index, { label: event.target.value })}
                      required
                    />
                  </label>
                  <label className="field">
                    Clave
                    <input
                      className="input"
                      value={field.key}
                      onChange={(event) =>
                        updateSchemaField(index, {
                          key: event.target.value.toLowerCase().replace(/[^a-z0-9_]/g, "_"),
                        })
                      }
                      required
                      pattern="[a-z][a-z0-9_]*"
                    />
                  </label>
                  <label className="field">
                    Tipo
                    <Select
                      options={fieldTypes}
                      value={field.type}
                      onChange={(value) =>
                        updateSchemaField(index, {
                          type: value as Field["type"],
                          ...(value === "calculated" ? { formula: { op: "subtract" } } : {}),
                        })
                      }
                    />
                  </label>
                  {field.type !== "calculated" && (
                    <label className="flex items-center gap-2 pt-6 text-sm">
                      <input
                        type="checkbox"
                        className="size-4 accent-brand-700"
                        checked={field.required ?? false}
                        onChange={(event) => updateSchemaField(index, { required: event.target.checked })}
                      />{" "}
                      Requerido
                    </label>
                  )}
                  {field.type === "select" && (
                    <label className="field sm:col-span-2">
                      Opciones (separadas por coma)
                      <input
                        className="input"
                        value={(field.options ?? []).join(", ")}
                        onChange={(event) =>
                          updateSchemaField(index, {
                            options: event.target.value
                              .split(",")
                              .map((value) => value.trim())
                              .filter(Boolean),
                          })
                        }
                      />
                    </label>
                  )}
                  {field.type === "calculated" && (
                    <div className="grid gap-3 rounded-lg bg-brand-50 p-3 sm:col-span-2 sm:grid-cols-2">
                      <p className="flex items-center gap-2 text-sm font-semibold sm:col-span-2">
                        <Calculator className="size-4" aria-hidden="true" /> Fórmula calculada
                      </p>
                      <label className="field sm:col-span-2">
                        Operación
                        <Select
                          options={formulaTypes}
                          value={String(field.formula?.op ?? "subtract")}
                          onChange={(op) => updateSchemaField(index, { formula: { op } })}
                        />
                      </label>
                      {String(field.formula?.op) === "sum" ? (
                        <div className="field sm:col-span-2">
                          <span>Campos numéricos</span>
                          <div className="grid gap-2 sm:grid-cols-2">
                            {formulaFieldOptions(index, ["number"]).map((option) => (
                              <label key={option.value} className="flex items-center gap-2 text-sm">
                                <input
                                  type="checkbox"
                                  className="size-4 accent-brand-700"
                                  checked={Array.isArray(field.formula?.fields) && field.formula.fields.includes(option.value)}
                                  onChange={(event) => {
                                    const current = Array.isArray(field.formula?.fields) ? field.formula.fields : [];
                                    updateSchemaField(index, {
                                      formula: {
                                        ...field.formula,
                                        fields: event.target.checked
                                          ? [...current, option.value]
                                          : current.filter((key) => key !== option.value),
                                      },
                                    });
                                  }}
                                />{" "}
                                {option.label}
                              </label>
                            ))}
                          </div>
                        </div>
                      ) : String(field.formula?.op) === "days_since" ? (
                        <label className="field sm:col-span-2">
                          Fecha
                          <Select
                            options={formulaFieldOptions(index, ["date"])}
                            value={String(field.formula?.field ?? "")}
                            onChange={(source) =>
                              updateSchemaField(index, {
                                formula: { ...field.formula, field: source },
                              })
                            }
                          />
                        </label>
                      ) : String(field.formula?.op) === "days_between" ? (
                        <>
                          <label className="field">
                            Desde
                            <Select
                              options={formulaFieldOptions(index, ["date"])}
                              value={String(field.formula?.from ?? "")}
                              onChange={(source) =>
                                updateSchemaField(index, {
                                  formula: { ...field.formula, from: source },
                                })
                              }
                            />
                          </label>
                          <label className="field">
                            Hasta
                            <Select
                              options={formulaFieldOptions(index, ["date"])}
                              value={String(field.formula?.to ?? "")}
                              onChange={(source) =>
                                updateSchemaField(index, {
                                  formula: { ...field.formula, to: source },
                                })
                              }
                            />
                          </label>
                        </>
                      ) : String(field.formula?.op) === "add_days" ? (
                        <>
                          <label className="field">
                            Fecha
                            <Select
                              options={formulaFieldOptions(index, ["date"])}
                              value={String(field.formula?.date ?? "")}
                              onChange={(source) =>
                                updateSchemaField(index, {
                                  formula: { ...field.formula, date: source },
                                })
                              }
                            />
                          </label>
                          <label className="field">
                            Días
                            <input
                              type="number"
                              className="input"
                              value={String(field.formula?.days ?? "0")}
                              onChange={(event) =>
                                updateSchemaField(index, {
                                  formula: { ...field.formula, days: event.target.value },
                                })
                              }
                            />
                          </label>
                        </>
                      ) : (
                        <>
                          <label className="field">
                            Primer valor
                            <Select
                              options={formulaFieldOptions(index, ["number"])}
                              value={String(field.formula?.left ?? "")}
                              onChange={(source) =>
                                updateSchemaField(index, {
                                  formula: { ...field.formula, left: source },
                                })
                              }
                            />
                          </label>
                          <label className="field">
                            Segundo valor
                            <Select
                              options={formulaFieldOptions(index, ["number"])}
                              value={String(field.formula?.right ?? "")}
                              onChange={(source) =>
                                updateSchemaField(index, {
                                  formula: { ...field.formula, right: source },
                                })
                              }
                            />
                          </label>
                        </>
                      )}
                    </div>
                  )}
                  <div className="sm:col-span-2">
                    <button
                      type="button"
                      className="btn-danger px-3 py-1.5"
                      onClick={() => setSchemaFields(schemaFields.filter((_, item) => item !== index))}
                    >
                      Quitar campo
                    </button>
                  </div>
                </div>
              </div>
            ))}
          </div>
          <ModalActions
            error={
              definitionAction.error && Object.keys(definitionAction.error.errors).length === 0
                ? definitionAction.error.message
                : null
            }
          >
            <button type="button" className="btn-secondary" disabled={definitionAction.pending} onClick={closeObject}>
              Cancelar
            </button>
            <ActionButton type="submit" pending={definitionAction.pending} pendingLabel="Guardando…">
              Guardar definición
            </ActionButton>
          </ModalActions>
        </form>
      </Modal>

      <Modal
        open={recordEditor !== null}
        onClose={closeRecord}
        busy={recordAction.pending}
        title={editingRecord ? "Editar registro" : `Nuevo ${selected?.label ?? "registro"}`}
        description={selected?.is_catalog ? "Registro de catálogo." : "Vincula este registro con una cuenta."}
      >
        {selected && (
          <form className="grid gap-4 sm:grid-cols-2" onSubmit={saveRecord}>
            {!selected.is_catalog && (
              <label className="field sm:col-span-2">
                Cuenta
                <Select
                  name="account_id"
                  options={accounts.map((account) => ({ value: String(account.id), label: account.name }))}
                  defaultValue={String(editingRecord?.account_id ?? "")}
                />
                <FieldError message={recordAction.error?.field("account_id")} />
              </label>
            )}
            {selected.fields
              .filter((field) => field.type !== "calculated")
              .map((field) => (
                <label key={field.key} className="field">
                  {field.label}
                  {field.required && <span className="text-red-600"> *</span>}
                  {field.type === "boolean" ? (
                    <span className="flex items-center gap-2">
                      <input
                        type="checkbox"
                        name={`record_${field.key}`}
                        className="size-4 accent-brand-700"
                        defaultChecked={editingRecord?.data[field.key] === true}
                      />{" "}
                      Sí
                    </span>
                  ) : field.type === "select" ? (
                    <Select
                      name={`record_${field.key}`}
                      options={(field.options ?? []).map((option) => ({ value: option, label: option }))}
                      defaultValue={String(editingRecord?.data[field.key] ?? "")}
                    />
                  ) : (
                    <input
                      className="input"
                      name={`record_${field.key}`}
                      type={
                        field.type === "email"
                          ? "email"
                          : field.type === "number"
                            ? "number"
                            : field.type === "date"
                              ? "date"
                              : "text"
                      }
                      required={field.required}
                      defaultValue={String(editingRecord?.data[field.key] ?? "")}
                    />
                  )}
                  <FieldError message={recordAction.error?.field(`data.${field.key}`)} />
                </label>
              ))}
            {selected.fields
              .filter((field) => field.type === "calculated")
              .map((field) => (
                <p key={field.key} className="field rounded-lg bg-brand-50 p-3 sm:col-span-2">
                  <Calculator className="mr-1 inline size-4" aria-hidden="true" />
                  {field.label} se calculará al guardar.
                </p>
              ))}
            <div className="sm:col-span-2">
              <ModalActions
                error={
                  recordAction.error && Object.keys(recordAction.error.errors).length === 0 ? recordAction.error.message : null
                }
              >
                <button type="button" className="btn-secondary" disabled={recordAction.pending} onClick={closeRecord}>
                  Cancelar
                </button>
                <ActionButton type="submit" pending={recordAction.pending} pendingLabel="Guardando…">
                  Guardar registro
                </ActionButton>
              </ModalActions>
            </div>
          </form>
        )}
      </Modal>
    </div>
  );
}

export default function ObjectsPage() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <ObjectsScreen />
      </Suspense>
    </RequirePermission>
  );
}
