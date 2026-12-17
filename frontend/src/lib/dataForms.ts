/**
 * Data forms ("enlaces mágicos"): types shared by the Formularios screen and the
 * public page the customer opens (/f/{token}). See docs/formularios.md.
 */
export type FormField = {
  key: string;
  label: string;
  type: "text" | "number" | "date" | "boolean" | "email" | "select" | string;
  options: string[];
  required: boolean;
};

export type DataForm = {
  id: number;
  key: string;
  variable: string;
  name: string;
  title: string;
  intro: string | null;
  thanks: string | null;
  account_fields: string[];
  object_type_id: number | null;
  object_label: string | null;
  object_fields: string[];
  allow_multiple: boolean;
  verification: Verification;
  link_days: number;
  is_active: boolean;
  stats: { links: number; opened: number; submitted: number };
};

export type Verification = "document_last4" | "phone_last4" | "none";

export type FormOptions = {
  account_fields: FormField[];
  objects: { id: number; key: string; label: string; plural_label: string; fields: FormField[] }[];
  verifications: { key: Verification; label: string; hint: string }[];
};

export type FormLink = {
  id: number;
  account_id: number;
  account_name: string | null;
  source: "campaign" | "journey" | "manual" | string;
  campaign_id: number | null;
  state: LinkState;
  url: string | null;
  expires_at: string;
  opened_at: string | null;
  submitted_at: string | null;
  submissions: number;
  failed_attempts: number;
  created_at: string | null;
};

export type LinkState = "open" | "expired" | "locked" | "revoked";

export const LINK_SOURCES: Record<string, string> = { campaign: "Campaña", journey: "Recorrido", manual: "Manual" };

/** What the list shows for a link: answered wins over the link's own state. */
export function linkStatus(link: Pick<FormLink, "state" | "opened_at" | "submitted_at">): {
  label: string;
  tone: "success" | "info" | "muted" | "danger";
} {
  if (link.submitted_at) return { label: "Respondido", tone: "success" };
  if (link.state === "locked") return { label: "Bloqueado", tone: "danger" };
  if (link.state === "revoked") return { label: "Desactivado", tone: "muted" };
  if (link.state === "expired") return { label: "Vencido", tone: "muted" };
  if (link.opened_at) return { label: "Abierto, sin responder", tone: "info" };
  return { label: "Enviado", tone: "info" };
}

/** Share of links answered, as a whole percent (null when none was sent). */
export function responseRate(stats: DataForm["stats"]): number | null {
  return stats.links === 0 ? null : Math.round((stats.submitted / stats.links) * 100);
}

/** The object fields a form always asks (required) plus the chosen ones, in the object's order. */
export function askedObjectFields(fields: FormField[], chosen: string[]): FormField[] {
  return fields.filter((field) => field.required || chosen.includes(field.key));
}

/** Answers of one record for the API: empty values dropped, numbers and yes/no typed. */
export function cleanRecord(fields: FormField[], values: Record<string, unknown>): Record<string, unknown> {
  const data: Record<string, unknown> = {};
  for (const field of fields) {
    const value = values[field.key];
    if (value === undefined || value === null || value === "") continue;
    if (field.type === "number") data[field.key] = Number(value);
    else if (field.type === "boolean") data[field.key] = value === true || value === "1" || value === "true";
    else data[field.key] = typeof value === "string" ? value.trim() : value;
  }
  return data;
}
