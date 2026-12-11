"use client";

import { Calculator } from "lucide-react";

import { FieldError } from "@/components/ui/feedback";
import { Select } from "@/components/ui/Select";
import type { CustomField } from "@/lib/customFields";

/**
 * Inputs for the fields of a custom object record (inside a form). Each input
 * is named `record_<key>`; read them back with `readRecordFields`. Calculated
 * fields are not editable: a note says they are filled in when saving.
 */
export function RecordFields({
  fields,
  values,
  error,
}: {
  fields: CustomField[];
  values?: Record<string, unknown>;
  error?: (field: string) => string | undefined;
}) {
  return (
    <>
      {fields
        .filter((field) => field.type !== "calculated")
        .map((field) => (
          <label key={field.key} className="field">
            <span>
              {field.label}
              {field.required && <span className="text-red-600"> *</span>}
            </span>
            {field.type === "boolean" ? (
              <span className="flex items-center gap-2">
                <input
                  type="checkbox"
                  name={`record_${field.key}`}
                  className="size-4 accent-brand-700"
                  defaultChecked={values?.[field.key] === true}
                />{" "}
                Sí
              </span>
            ) : field.type === "select" ? (
              <Select
                name={`record_${field.key}`}
                options={(field.options ?? []).map((option) => ({ value: option, label: option }))}
                defaultValue={String(values?.[field.key] ?? "")}
              />
            ) : (
              <input
                className="input"
                name={`record_${field.key}`}
                type={
                  field.type === "email" ? "email" : field.type === "number" ? "number" : field.type === "date" ? "date" : "text"
                }
                required={field.required}
                defaultValue={String(values?.[field.key] ?? "")}
              />
            )}
            <FieldError message={error?.(`data.${field.key}`)} />
          </label>
        ))}
      {fields
        .filter((field) => field.type === "calculated")
        .map((field) => (
          <p key={field.key} className="field rounded-lg bg-brand-50 p-3 sm:col-span-2">
            <Calculator className="mr-1 inline size-4" aria-hidden="true" />
            {field.label} se calculará al guardar.
          </p>
        ))}
    </>
  );
}

/** The values of `RecordFields` inputs, typed per field; calculated fields are left out. */
export function readRecordFields(fields: CustomField[], form: FormData): Record<string, unknown> {
  const data: Record<string, unknown> = {};
  for (const field of fields) {
    if (field.type === "calculated") continue;
    const value = form.get(`record_${field.key}`);
    if (field.type === "boolean") data[field.key] = value === "on";
    else if (value === "" || value === null) data[field.key] = null;
    else if (field.type === "number") data[field.key] = Number(value);
    else data[field.key] = String(value);
  }
  return data;
}
