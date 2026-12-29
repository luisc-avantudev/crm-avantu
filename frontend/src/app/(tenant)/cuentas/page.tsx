"use client";

import { ArrowLeft, Check, ContactRound, GitMerge, Minus, Pencil, Plus, Search, Trash2, UserRoundPlus } from "lucide-react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { type FormEvent, Fragment, Suspense, useCallback, useEffect, useState } from "react";

import { DocumentNumberField } from "@/components/accounts/DocumentNumberField";
import { AccountDuplicatesNotice, DuplicatesNotice } from "@/components/accounts/DuplicatesNotice";
import { AccountRepurchasePanel } from "@/components/AccountRepurchasePanel";
import { AccountCyclesPanel } from "@/components/insights/AccountCyclesPanel";
import { AccountPointsPanel } from "@/components/loyalty/AccountPointsPanel";
import { RecordFields, readRecordFields } from "@/components/objects/RecordFields";
import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError, FullScreenLoader, SkeletonRows } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
import { Select } from "@/components/ui/Select";
import { type Tab as TabItem, Tabs } from "@/components/ui/Tabs";
import { errorMessage, requestApi } from "@/lib/api/client";
import { type CustomField, displayLabel, formatFieldValue } from "@/lib/customFields";
import { formatDate, formatDateTime, formatMoney, formatNumber } from "@/lib/format";
import { useAction } from "@/lib/useAction";
import { useModalParam } from "@/lib/useModalParam";

type Account = {
  id: number;
  type: "person" | "organization";
  name: string;
  email: string | null;
  phone: string | null;
  document_type: string | null;
  document_number: string | null;
  zone: string | null;
  custom_fields: Record<string, unknown>;
  contacts_count?: number;
  contacts?: Contact[];
};
type Contact = {
  id: number;
  account_id: number;
  first_name: string;
  last_name: string | null;
  email: string | null;
  phone: string | null;
  job_title: string | null;
  is_primary: boolean;
  communication_preferences?: {
    id: number;
    channel: string;
    consent_status: string;
    is_allowed: boolean;
    consented_at: string | null;
    consent_source: string | null;
    legal_basis: string | null;
    preferences: Record<string, unknown>;
  }[];
};
type ContactPreference = NonNullable<Contact["communication_preferences"]>[number];

const CONSENT_CHANNELS = [
  { value: "email", label: "Correo electrónico" },
  { value: "whatsapp", label: "WhatsApp" },
  { value: "sms", label: "SMS" },
  { value: "phone", label: "Llamada" },
];
const CONSENT_STATUS: Record<string, { label: string; className: string }> = {
  unknown: { label: "Sin confirmar", className: "bg-slate-100 text-slate-600" },
  granted: { label: "Autorizado", className: "bg-emerald-50 text-emerald-700" },
  withdrawn: { label: "Retirado", className: "bg-rose-50 text-rose-700" },
};

/** Most recently recorded consent, used to prefill source and legal basis. */
function latestConsent(contact: Contact): ContactPreference | undefined {
  return [...(contact.communication_preferences ?? [])]
    .filter((preference) => preference.consent_status === "granted")
    .sort((a, b) => (b.consented_at ?? "").localeCompare(a.consented_at ?? ""))[0];
}

/** Status shared by every recorded channel, or "granted" when they differ or none exist. */
function defaultConsentStatus(contact: Contact): string {
  const statuses = new Set((contact.communication_preferences ?? []).map((preference) => preference.consent_status));
  return statuses.size === 1 ? [...statuses][0] : "granted";
}

type OrderSummary = {
  id: number;
  occurred_at: string;
  channel: string | null;
  total: string;
  currency: string;
  items: { id: number; product_name: string; quantity: string; total: string }[];
};
type LinkedRecord = { id: number; data: Record<string, unknown> };
type LinkedObject = { object: string; plural_label: string; key: string; fields: CustomField[]; records: LinkedRecord[] };
type RecordEditor = { object: LinkedObject; record: LinkedRecord | null } | null;
type AccountOverview = { data: Account; activities: AccountActivity[]; orders: OrderSummary[]; linked_objects: LinkedObject[] };
type FieldDefinition = {
  id: number;
  key: string;
  label: string;
  type: "text" | "number" | "date" | "boolean" | "email" | "select";
  is_required: boolean;
  is_active: boolean;
  options: string[];
  position: number;
};
type AccountActivity = {
  id: number;
  account_id: number;
  actor: string | null;
  type: "note" | "task" | "call" | "email" | "meeting" | "campaign";
  title: string;
  description: string | null;
  occurred_at: string;
  due_at: string | null;
  completed_at: string | null;
  campaign_id?: number | null;
};
type Resource<T> = { data: T };
type Page<T> = { data: T[]; meta: { total: number; current_page: number; last_page: number } };
type AccountEditor = Account | "new" | null;
type ContactEditor = Contact | "new" | null;

const accountTypes = [
  { value: "person", label: "Persona" },
  { value: "organization", label: "Empresa" },
];

function AccountsScreen() {
  const canManage = useCan("accounts.manage");
  const { tenant } = useTenantSession();
  const b2c = tenant.features?.b2c === true;
  const loyalty = tenant.features?.loyalty === true;
  const [accounts, setAccounts] = useState<Account[] | null>(null);
  const [accountTotal, setAccountTotal] = useState(0);
  const [lastPage, setLastPage] = useState(1);
  const [fieldDefinitions, setFieldDefinitions] = useState<FieldDefinition[]>([]);
  const [selected, setSelected] = useState<Account | null>(null);
  const [activities, setActivities] = useState<AccountActivity[]>([]);
  const [recentOrders, setRecentOrders] = useState<OrderSummary[]>([]);
  const [linkedObjects, setLinkedObjects] = useState<LinkedObject[]>([]);
  const [accountTab, setAccountTab] = useState("resumen");
  const [recordEditor, setRecordEditor] = useState<RecordEditor>(null);
  const recordAction = useAction();
  const [recordToDelete, setRecordToDelete] = useState<{ object: LinkedObject; record: LinkedRecord; title: string } | null>(
    null,
  );
  const deleteRecordAction = useAction();
  const [opening, setOpening] = useState(false);
  const [editingInline, setEditingInline] = useState(false);
  const router = useRouter();
  const params = useSearchParams();
  const openId = Number(params.get("cuenta")) || null;
  const [search, setSearch] = useState("");
  // What the list shows. Each search or page change is a new object, so repeating a search asks again.
  const [listing, setListing] = useState({ term: "", page: 1 });
  const [paging, setPaging] = useState(false);
  const [searching, setSearching] = useState(false);
  const [loadError, setLoadError] = useState("");
  const [accountEditor, setAccountEditor] = useState<AccountEditor>(null);
  const [contactEditor, setContactEditor] = useState<ContactEditor>(null);
  const [consentEditor, setConsentEditor] = useState<Contact | null>(null);
  const [consentChannels, setConsentChannels] = useState<string[]>([]);
  const [mergeEditor, setMergeEditor] = useState(false);
  const [duplicateAccountId, setDuplicateAccountId] = useState("");
  const [activityEditor, setActivityEditor] = useState(false);
  const [activityBusy, setActivityBusy] = useState<number | null>(null);
  const accountAction = useAction();
  const contactAction = useAction();
  const consentAction = useAction();
  const mergeAction = useAction();
  const activityAction = useAction();
  const createParam = useModalParam();

  const load = useCallback(async () => {
    try {
      const params = new URLSearchParams({ per_page: "50", page: String(listing.page) });
      if (listing.term) params.set("search", listing.term);
      const result = await requestApi<Page<Account>>(`/accounts?${params.toString()}`);
      setAccounts(result.data);
      setAccountTotal(result.meta.total);
      setLastPage(result.meta.last_page);
      setLoadError("");
    } catch (caught) {
      const message = errorMessage(caught, "No se pudieron cargar las cuentas.");
      setLoadError(message);
    } finally {
      setSearching(false);
      setPaging(false);
    }
  }, [listing]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  useEffect(() => {
    requestApi<Resource<FieldDefinition[]>>("/field-definitions")
      .then((result) => setFieldDefinitions(result.data))
      .catch((caught: unknown) => setLoadError(errorMessage(caught, "No se pudieron cargar los campos personalizados.")));
  }, []);

  useEffect(() => {
    if (createParam.open && accountEditor === null) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setAccountEditor("new");
    }
  }, [createParam.open, accountEditor]);

  /** Opens an account: the URL (?cuenta=ID) drives the view, so the browser's back button returns to the list. */
  function choose(account: Pick<Account, "id">) {
    router.push(`/cuentas?cuenta=${account.id}`, { scroll: false });
  }

  function backToList() {
    router.push("/cuentas", { scroll: false });
  }

  useEffect(() => {
    if (openId === null) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setSelected(null);
      return;
    }
    void openAccount(openId);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [openId]);

  async function openAccount(id: number) {
    setOpening(true);
    try {
      const result = await requestApi<AccountOverview>(`/accounts/${id}/overview`);
      setSelected(result.data);
      setActivities(result.activities);
      setRecentOrders(result.orders);
      setLinkedObjects(result.linked_objects);
      // Another account always opens on Resumen; reloading the same one (after saving) keeps the tab.
      const tabs = [
        "resumen",
        "accion",
        "compras",
        "actividad",
        ...result.linked_objects.map((object) => `objeto-${object.key}`),
      ];
      const sameAccount = result.data.id === selected?.id;
      if (!sameAccount) setEditingInline(params.get("editar") !== null);
      setAccountTab((current) => (sameAccount && tabs.includes(current) ? current : "resumen"));
      window.scrollTo({ top: 0 });
    } catch (caught) {
      setLoadError(errorMessage(caught, "No se pudo abrir la cuenta."));
      backToList();
    } finally {
      setOpening(false);
    }
  }

  async function saveRecord(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected || !recordEditor) return;
    const { object, record } = recordEditor;
    const data = readRecordFields(object.fields, new FormData(event.currentTarget));
    const saved = await recordAction.run(
      async () => {
        await requestApi(`/custom-objects/${object.key}/records${record ? `/${record.id}` : ""}`, {
          method: record ? "PATCH" : "POST",
          body: JSON.stringify({ account_id: selected.id, data }),
        });
      },
      {
        success: `Se guardó ${object.object.toLowerCase()}.`,
        fallback: `No se pudo guardar ${object.object.toLowerCase()}.`,
      },
    );
    if (saved) {
      setRecordEditor(null);
      const result = await requestApi<AccountOverview>(`/accounts/${selected.id}/overview`);
      setLinkedObjects(result.linked_objects);
    }
  }

  /** Removes a linked record (e.g. a pet). Purchases that named it are kept; they just lose the link. */
  async function deleteRecord() {
    if (!selected || !recordToDelete) return;
    const { object, record, title } = recordToDelete;
    const deleted = await deleteRecordAction.run(
      async () => {
        await requestApi(`/custom-objects/${object.key}/records/${record.id}`, { method: "DELETE" });
      },
      {
        success: `Se eliminó ${title}.`,
        fallback: `No se pudo eliminar ${object.object.toLowerCase()}.`,
      },
    );
    if (deleted) {
      setRecordToDelete(null);
      const result = await requestApi<AccountOverview>(`/accounts/${selected.id}/overview`);
      setLinkedObjects(result.linked_objects);
    }
  }

  async function saveActivity(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected) return;
    const form = new FormData(event.currentTarget);
    const body = {
      type: String(form.get("type")),
      title: String(form.get("title") ?? "").trim(),
      description: String(form.get("description") ?? "").trim() || null,
      due_at: String(form.get("due_at") ?? "") || null,
    };
    const saved = await activityAction.run(
      async () => {
        await requestApi<Resource<AccountActivity>>(`/accounts/${selected.id}/activities`, {
          method: "POST",
          body: JSON.stringify(body),
        });
      },
      { success: "Actividad agregada a la línea de tiempo.", fallback: "No se pudo guardar la actividad." },
    );
    if (saved) {
      setActivityEditor(false);
      const timeline = await requestApi<Page<AccountActivity>>(`/accounts/${selected.id}/activities?per_page=50`);
      setActivities(timeline.data);
    }
  }

  async function toggleTask(activity: AccountActivity) {
    if (!selected) return;
    setActivityBusy(activity.id);
    try {
      await requestApi<Resource<AccountActivity>>(`/accounts/${selected.id}/activities/${activity.id}`, {
        method: "PATCH",
        body: JSON.stringify({ completed: !activity.completed_at }),
      });
      const timeline = await requestApi<Page<AccountActivity>>(`/accounts/${selected.id}/activities?per_page=50`);
      setActivities(timeline.data);
    } catch (caught) {
      setLoadError(errorMessage(caught, "No se pudo actualizar la tarea."));
    } finally {
      setActivityBusy(null);
    }
  }

  async function saveAccount(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = {
      type: String(form.get("type")) as Account["type"],
      name: String(form.get("name") ?? ""),
      email: String(form.get("email") ?? "") || null,
      phone: String(form.get("phone") ?? "") || null,
      document_type: String(form.get("document_type") ?? "") || null,
      document_number: String(form.get("document_number") ?? "") || null,
      zone: String(form.get("zone") ?? "") || null,
      allow_duplicate_document: form.get("allow_duplicate_document") === "on",
      custom_fields: Object.fromEntries(
        fieldDefinitions
          .filter((field) => field.is_active)
          .map((field) => {
            const value = form.get(`custom_${field.key}`);
            if (field.type === "boolean") return [field.key, value === "on"];
            return [field.key, value === "" || value === null ? null : value];
          }),
      ),
    };
    const current = editingInline ? selected : accountEditor && accountEditor !== "new" ? accountEditor : null;
    let savedId: number | null = null;
    const saved = await accountAction.run(
      async () => {
        const result = await requestApi<Resource<Account>>(current ? `/accounts/${current.id}` : "/accounts", {
          method: current ? "PATCH" : "POST",
          body: JSON.stringify(body),
        });
        savedId = result.data.id;
      },
      { success: current ? "Cuenta actualizada." : "Cuenta creada.", fallback: "No se pudo guardar la cuenta." },
    );
    if (saved) {
      setAccountEditor(null);
      setEditingInline(false);
      createParam.hide();
      await load();
      if (savedId !== null) {
        if (savedId === selected?.id) await openAccount(savedId);
        else choose({ id: savedId });
      }
    }
  }

  async function saveContact(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected) return;
    const form = new FormData(event.currentTarget);
    const body = {
      first_name: String(form.get("first_name") ?? ""),
      last_name: String(form.get("last_name") ?? "") || null,
      email: String(form.get("email") ?? "") || null,
      phone: String(form.get("phone") ?? "") || null,
      job_title: String(form.get("job_title") ?? "") || null,
      is_primary: form.get("is_primary") === "on",
    };
    const current = contactEditor && contactEditor !== "new" ? contactEditor : null;
    const saved = await contactAction.run(
      async () => {
        await requestApi<Resource<Contact>>(
          current ? `/accounts/${selected.id}/contacts/${current.id}` : `/accounts/${selected.id}/contacts`,
          { method: current ? "PATCH" : "POST", body: JSON.stringify(body) },
        );
      },
      { success: current ? "Contacto actualizado." : "Contacto agregado.", fallback: "No se pudo guardar el contacto." },
    );
    if (saved) {
      setContactEditor(null);
      await openAccount(selected.id);
      await load();
    }
  }

  async function saveConsent(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected || !consentEditor) return;
    const form = new FormData(event.currentTarget);
    const status = String(form.get("consent_status"));
    const saved = await consentAction.run(
      async () => {
        await requestApi(`/accounts/${selected.id}/contacts/${consentEditor.id}/preferences`, {
          method: "PUT",
          body: JSON.stringify({
            channels: consentChannels,
            consent_status: status,
            consent_source: String(form.get("consent_source") ?? "") || null,
            legal_basis: String(form.get("legal_basis") ?? "") || null,
            consented_at: status === "granted" || status === "withdrawn" ? new Date().toISOString() : null,
          }),
        });
      },
      {
        success:
          consentChannels.length > 1
            ? "Consentimiento actualizado en los canales elegidos."
            : "Preferencia y consentimiento actualizados.",
        fallback: "No se pudo guardar el consentimiento.",
      },
    );
    if (saved) {
      setConsentEditor(null);
      await openAccount(selected.id);
    }
  }

  function closeAccount() {
    setAccountEditor(null);
    createParam.hide();
    accountAction.clearError();
  }
  function closeContact() {
    setContactEditor(null);
    contactAction.clearError();
  }
  function openConsent(contact: Contact) {
    const preferences = contact.communication_preferences ?? [];
    const granted = preferences
      .filter((preference) => preference.consent_status === "granted")
      .map((preference) => preference.channel);
    const fallback = [contact.email ? "email" : null, contact.phone ? "whatsapp" : null].filter(
      (channel): channel is string => channel !== null,
    );
    setConsentChannels(granted.length > 0 ? granted : fallback.length > 0 ? fallback : ["whatsapp"]);
    consentAction.clearError();
    setConsentEditor(contact);
  }
  function toggleConsentChannel(channel: string) {
    setConsentChannels((current) =>
      current.includes(channel)
        ? current.filter((item) => item !== channel)
        : CONSENT_CHANNELS.map((item) => item.value).filter((item) => item === channel || current.includes(item)),
    );
  }
  function toggleAllConsentChannels() {
    setConsentChannels((current) =>
      current.length === CONSENT_CHANNELS.length ? [] : CONSENT_CHANNELS.map((item) => item.value),
    );
  }
  function closeConsent() {
    setConsentEditor(null);
    consentAction.clearError();
  }
  function closeMerge() {
    setMergeEditor(false);
    setDuplicateAccountId("");
    mergeAction.clearError();
  }

  async function mergeDuplicate(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected || !duplicateAccountId) return;
    const saved = await mergeAction.run(
      async () => {
        await requestApi(`/accounts/${selected.id}/merge`, {
          method: "POST",
          body: JSON.stringify({ duplicate_account_id: Number(duplicateAccountId) }),
        });
      },
      {
        success: "Las cuentas se fusionaron. Se conservaron los registros e historial.",
        fallback: "No se pudieron fusionar las cuentas.",
      },
    );
    if (saved) {
      closeMerge();
      await load();
      if (selected) await openAccount(selected.id);
    }
  }
  function closeActivity() {
    setActivityEditor(false);
    activityAction.clearError();
  }

  const accountTabs: TabItem[] = [
    { value: "resumen", label: "Resumen", count: selected?.contacts?.length ?? null },
    ...(b2c ? [{ value: "accion", label: "Siguiente acción" }] : []),
    { value: "compras", label: "Compras", count: recentOrders.length },
    ...(loyalty ? [{ value: "puntos", label: "Puntos" }] : []),
    ...linkedObjects.map((object) => ({
      value: `objeto-${object.key}`,
      label: object.plural_label || object.object,
      count: object.records.length,
    })),
    { value: "actividad", label: "Actividad", count: activities.length },
  ];

  /** The account inputs, shared by the "Nueva cuenta" modal and the inline edit of the Resumen tab. */
  function accountFields(editing: Account | null) {
    return (
      <>
        <label className="field sm:col-span-2">
          Tipo de cuenta
          <Select name="type" options={accountTypes} defaultValue={editing?.type ?? "person"} />
          <FieldError message={accountAction.error?.field("type")} />
        </label>
        <label className="field sm:col-span-2">
          Nombre
          <input className="input" name="name" required maxLength={255} defaultValue={editing?.name ?? ""} />
          <FieldError message={accountAction.error?.field("name")} />
        </label>
        <label className="field">
          Correo
          <input className="input" name="email" type="email" defaultValue={editing?.email ?? ""} />
          <FieldError message={accountAction.error?.field("email")} />
        </label>
        <label className="field">
          Teléfono
          <input className="input" name="phone" type="tel" defaultValue={editing?.phone ?? ""} />
          <FieldError message={accountAction.error?.field("phone")} />
        </label>
        <label className="field">
          Tipo de documento
          <Select
            name="document_type"
            options={[
              { value: "", label: "Sin documento" },
              { value: "cc", label: "Cédula" },
              { value: "ce", label: "Cédula de extranjería" },
              { value: "nit", label: "NIT" },
              { value: "passport", label: "Pasaporte" },
            ]}
            defaultValue={editing?.document_type ?? ""}
          />
        </label>
        <DocumentNumberField
          accountId={editing?.id}
          defaultValue={editing?.document_number ?? ""}
          error={accountAction.error?.field("document_number")}
        />
        <label className="field">
          Zona
          <input className="input" name="zone" maxLength={120} defaultValue={editing?.zone ?? ""} />
        </label>
        {fieldDefinitions
          .filter((field) => field.is_active)
          .map((field) => (
            <label key={field.id} className="field">
              {field.label}
              {field.is_required && <span className="text-red-600"> *</span>}
              {field.type === "boolean" ? (
                <span className="flex items-center gap-2">
                  <input
                    type="checkbox"
                    name={`custom_${field.key}`}
                    className="size-4 accent-brand-700"
                    defaultChecked={editing?.custom_fields?.[field.key] === true}
                  />{" "}
                  Sí
                </span>
              ) : field.type === "select" ? (
                <Select
                  name={`custom_${field.key}`}
                  options={field.options.map((option) => ({ value: option, label: option }))}
                  defaultValue={String(editing?.custom_fields?.[field.key] ?? "")}
                />
              ) : (
                <input
                  className="input"
                  name={`custom_${field.key}`}
                  type={
                    field.type === "email"
                      ? "email"
                      : field.type === "number"
                        ? "number"
                        : field.type === "date"
                          ? "date"
                          : "text"
                  }
                  required={field.is_required}
                  defaultValue={String(editing?.custom_fields?.[field.key] ?? "")}
                />
              )}
              <FieldError message={accountAction.error?.field(`custom_fields.${field.key}`)} />
            </label>
          ))}
      </>
    );
  }

  const editingAccount = accountEditor && accountEditor !== "new" ? accountEditor : null;
  const editingContact = contactEditor && contactEditor !== "new" ? contactEditor : null;

  return (
    <div className={`space-y-6 ${selected || openId ? "" : "screen-fit"}`}>
      <FullScreenLoader show={opening} label="Abriendo cuenta…" />
      <FullScreenLoader show={searching && !opening} label="Buscando cuentas…" />
      <PageHeader
        title="Cuentas"
        description="Personas y empresas en una ficha común, con sus contactos asociados."
        actions={
          canManage && (
            <>
              <Link href="/importaciones" className="btn-secondary">
                Importar datos
              </Link>
              <Link href="/campos-personalizados" className="btn-secondary">
                Configurar campos
              </Link>
              <button type="button" className="btn-primary" onClick={() => setAccountEditor("new")}>
                <Plus className="size-4" aria-hidden="true" /> Nueva cuenta
              </button>
            </>
          )
        }
      />

      {!openId && <DuplicatesNotice />}

      {!openId && (
        <Panel
          className="screen-fill"
          title="Cartera de cuentas"
          description={accounts === null ? "Cargando…" : `${accountTotal} ${accountTotal === 1 ? "cuenta" : "cuentas"}`}
          bodyClassName="screen-fill-body"
          actions={
            loadError && (
              <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load()}>
                Reintentar
              </button>
            )
          }
        >
          <form
            className="flex flex-col gap-2 border-b border-line p-4 sm:flex-row"
            onSubmit={(event) => {
              event.preventDefault();
              setSearching(true);
              setListing({ term: search.trim(), page: 1 });
            }}
          >
            <label className="relative flex-1">
              <Search
                className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted"
                aria-hidden="true"
              />
              <input
                className="input pl-9"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
                placeholder="Buscar por nombre o número de documento"
                aria-label="Buscar cuentas"
              />
            </label>
            <ActionButton className="btn-secondary" type="submit" pending={searching} pendingLabel="Buscando…">
              Buscar
            </ActionButton>
          </form>
          {loadError && (
            <p className="error-text px-5 py-3" role="alert">
              {loadError}
            </p>
          )}
          <div className="table-scroll">
            <table className="table">
              <thead>
                <tr>
                  <th>Cuenta</th>
                  <th>Documento</th>
                  <th>Tipo</th>
                  <th>Correo</th>
                  <th>Teléfono</th>
                  <th>Contactos</th>
                  {canManage && <th />}
                </tr>
              </thead>
              <tbody>
                {accounts === null && <SkeletonRows columns={canManage ? 7 : 6} />}
                {accounts?.map((account) => (
                  <tr key={account.id} className={selected?.id === account.id ? "bg-brand-50/70" : undefined}>
                    <td>
                      <button
                        type="button"
                        className="font-semibold text-brand-800 hover:underline"
                        onClick={() => choose(account)}
                      >
                        {account.name}
                      </button>
                    </td>
                    <td className="text-muted">{account.document_number || "—"}</td>
                    <td>{account.type === "person" ? "Persona" : "Empresa"}</td>
                    <td className="text-muted">{account.email || "—"}</td>
                    <td className="text-muted">{account.phone || "—"}</td>
                    <td>{account.contacts_count ?? "—"}</td>
                    {canManage && (
                      <td className="text-right">
                        <button
                          type="button"
                          className="btn-secondary px-2.5 py-1.5"
                          onClick={() => router.push(`/cuentas?cuenta=${account.id}&editar=1`, { scroll: false })}
                          aria-label={`Editar ${account.name}`}
                        >
                          <Pencil className="size-4" aria-hidden="true" />
                        </button>
                      </td>
                    )}
                  </tr>
                ))}
                {accounts?.length === 0 && (
                  <tr>
                    <td colSpan={canManage ? 7 : 6} className="py-10">
                      {listing.term ? (
                        <EmptyState
                          icon={<Search className="size-6" aria-hidden="true" />}
                          title={`Ninguna cuenta coincide con «${listing.term}»`}
                        >
                          Revisa la búsqueda o bórrala para ver toda la cartera.
                        </EmptyState>
                      ) : (
                        <EmptyState icon={<ContactRound className="size-6" aria-hidden="true" />} title="Aún no hay cuentas">
                          Crea una cuenta para empezar a organizar tu cartera.
                        </EmptyState>
                      )}
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
          <Pager
            page={listing.page}
            lastPage={lastPage}
            total={accountTotal}
            noun="cuentas"
            loading={paging || searching}
            onPage={(page) => {
              setPaging(true);
              setListing({ ...listing, page });
            }}
          />
        </Panel>
      )}

      {openId && (
        <button type="button" className="btn-secondary" onClick={backToList}>
          <ArrowLeft className="size-4" aria-hidden="true" /> Volver a la lista de cuentas
        </button>
      )}

      {selected && (
        <Panel
          title={selected.name}
          description={selected.type === "person" ? "Cuenta persona" : "Cuenta empresa"}
          bodyClassName="p-0"
          actions={
            canManage && (
              <>
                {!editingInline && (
                  <button
                    type="button"
                    className="btn-secondary"
                    onClick={() => {
                      setAccountTab("resumen");
                      setEditingInline(true);
                    }}
                  >
                    <Pencil className="size-4" aria-hidden="true" /> Editar cuenta
                  </button>
                )}
                <button type="button" className="btn-secondary" onClick={() => setMergeEditor(true)}>
                  <GitMerge className="size-4" aria-hidden="true" /> Fusionar duplicado
                </button>
                <button type="button" className="btn-secondary" onClick={() => setContactEditor("new")}>
                  <UserRoundPlus className="size-4" aria-hidden="true" /> Agregar contacto
                </button>
              </>
            )
          }
        >
          <div className="px-5 pt-1">
            <Tabs label="Secciones de la cuenta" tabs={accountTabs} value={accountTab} onChange={setAccountTab} />
          </div>
          {accountTab === "resumen" && (
            <>
              {!editingInline && selected.document_number && <AccountDuplicatesNotice account={selected} />}
              {editingInline ? (
                <form
                  key={selected.id}
                  className="grid gap-4 border-b border-line bg-canvas/50 p-5 sm:grid-cols-2"
                  onSubmit={(event) => void saveAccount(event)}
                >
                  {accountFields(selected)}
                  <div className="flex flex-wrap items-center justify-end gap-2 sm:col-span-2">
                    {accountAction.error && Object.keys(accountAction.error.errors).length === 0 && (
                      <p className="error-text mr-auto">{accountAction.error.message}</p>
                    )}
                    <button
                      type="button"
                      className="btn-secondary"
                      disabled={accountAction.pending}
                      onClick={() => setEditingInline(false)}
                    >
                      Cancelar
                    </button>
                    <ActionButton type="submit" pending={accountAction.pending} pendingLabel="Guardando…">
                      Guardar cambios
                    </ActionButton>
                  </div>
                </form>
              ) : (
                <div className="grid gap-4 border-b border-line bg-canvas/50 p-5 sm:grid-cols-2">
                  <p className="text-sm">
                    <span className="text-muted">Correo</span>
                    <br />
                    {selected.email || "Sin correo"}
                  </p>
                  <p className="text-sm">
                    <span className="text-muted">Teléfono</span>
                    <br />
                    {selected.phone || "Sin teléfono"}
                  </p>
                  <p className="text-sm">
                    <span className="text-muted">Documento</span>
                    <br />
                    {[selected.document_type?.toUpperCase(), selected.document_number].filter(Boolean).join(" · ") ||
                      "Sin documento"}
                  </p>
                  <p className="text-sm">
                    <span className="text-muted">Zona</span>
                    <br />
                    {selected.zone || "Sin zona"}
                  </p>
                  {fieldDefinitions
                    .filter(
                      (field) =>
                        field.is_active &&
                        selected.custom_fields?.[field.key] !== null &&
                        selected.custom_fields?.[field.key] !== undefined &&
                        selected.custom_fields?.[field.key] !== "",
                    )
                    .map((field) => (
                      <p key={field.id} className="text-sm">
                        <span className="text-muted">{field.label}</span>
                        <br />
                        {formatFieldValue(field, selected.custom_fields[field.key], tenant)}
                      </p>
                    ))}
                </div>
              )}
              <div className="overflow-x-auto">
                <table className="table">
                  <thead>
                    <tr>
                      <th>Contacto</th>
                      <th>Cargo</th>
                      <th>Correo</th>
                      <th>Teléfono</th>
                      <th>Principal</th>
                      {canManage && <th />}
                    </tr>
                  </thead>
                  <tbody>
                    {(selected.contacts ?? []).map((contact) => (
                      <tr key={contact.id}>
                        <td className="font-medium">
                          {contact.first_name} {contact.last_name}
                        </td>
                        <td>{contact.job_title || "—"}</td>
                        <td className="text-muted">{contact.email || "—"}</td>
                        <td className="text-muted">{contact.phone || "—"}</td>
                        <td>
                          {contact.is_primary ? (
                            <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700">
                              Principal
                            </span>
                          ) : (
                            "—"
                          )}
                        </td>
                        {canManage && (
                          <td className="text-right">
                            <div className="flex justify-end gap-2">
                              <button
                                type="button"
                                className="btn-secondary px-2.5 py-1.5"
                                onClick={() => setContactEditor(contact)}
                                aria-label={`Editar ${contact.first_name}`}
                              >
                                <Pencil className="size-4" aria-hidden="true" />
                              </button>
                              <button
                                type="button"
                                className="btn-secondary px-2 py-1.5"
                                onClick={() => openConsent(contact)}
                                aria-label={`Preferencias de ${contact.first_name}`}
                              >
                                Consentimiento
                              </button>
                            </div>
                          </td>
                        )}
                      </tr>
                    ))}
                    {(selected.contacts ?? []).length === 0 && (
                      <tr>
                        <td colSpan={canManage ? 6 : 5} className="py-7 text-center text-sm text-muted">
                          Esta cuenta todavía no tiene contactos asociados.
                        </td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </div>
            </>
          )}

          {selected && b2c && accountTab === "accion" && (
            <AccountRepurchasePanel key={selected.id} accountId={selected.id} embedded />
          )}

          {selected && b2c && accountTab === "compras" && (
            <AccountCyclesPanel key={`cycles-${selected.id}`} accountId={selected.id} embedded />
          )}

          {selected && loyalty && accountTab === "puntos" && (
            <AccountPointsPanel key={`points-${selected.id}`} accountId={selected.id} />
          )}

          {selected && accountTab === "compras" && (
            <Panel
              embedded
              className="border-t border-line"
              title="Historial de compras"
              description={`${recentOrders.length} órdenes recientes`}
              bodyClassName="p-0"
            >
              {recentOrders.length === 0 ? (
                <p className="px-6 py-6 text-center text-sm text-muted">Esta cuenta todavía no tiene compras asociadas.</p>
              ) : (
                <div className="table-scroll-capped">
                  <table className="table">
                    <thead>
                      <tr>
                        <th>Fecha</th>
                        <th>Canal</th>
                        <th>Productos</th>
                        <th>Total</th>
                      </tr>
                    </thead>
                    <tbody>
                      {recentOrders.map((order) => (
                        <tr key={order.id}>
                          <td>{formatDate(order.occurred_at, tenant)}</td>
                          <td>{order.channel || "—"}</td>
                          <td>
                            {order.items
                              .map((item) => `${item.product_name} × ${formatNumber(Number(item.quantity), tenant)}`)
                              .join(", ")}
                          </td>
                          <td>{formatMoney(Number(order.total), { ...tenant, currency: order.currency })}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </Panel>
          )}

          {linkedObjects
            .filter((object) => accountTab === `objeto-${object.key}`)
            .map((object) => {
              const titleField = object.fields.find((field) => field.type === "text") ?? object.fields[0];
              return (
                <Panel
                  embedded
                  key={object.key}
                  title={object.plural_label || object.object}
                  description={`${object.records.length} vinculad${object.records.length === 1 ? "o" : "os"} a esta cuenta.`}
                  actions={
                    canManage && (
                      <button type="button" className="btn-secondary" onClick={() => setRecordEditor({ object, record: null })}>
                        <Plus className="size-4" aria-hidden="true" /> Agregar {object.object.toLowerCase()}
                      </button>
                    )
                  }
                >
                  {object.records.length === 0 ? (
                    <p className="py-4 text-center text-sm text-muted">
                      Esta cuenta todavía no tiene registros en {object.plural_label || object.object}.
                    </p>
                  ) : (
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                      {object.records.map((record) => (
                        <article key={record.id} className="rounded-xl border border-line p-4">
                          <header className="mb-2 flex items-start justify-between gap-2">
                            <h3 className="font-semibold text-ink">
                              {titleField ? formatFieldValue(titleField, record.data[titleField.key], tenant) : `#${record.id}`}
                            </h3>
                            {canManage && (
                              <div className="flex shrink-0 gap-1">
                                <button
                                  type="button"
                                  className="btn-secondary px-2 py-1"
                                  onClick={() => setRecordEditor({ object, record })}
                                  aria-label={`Editar ${recordTitle(titleField, record)}`}
                                  title="Editar"
                                >
                                  <Pencil className="size-4" aria-hidden="true" />
                                </button>
                                <button
                                  type="button"
                                  className="btn-secondary px-2 py-1 text-red-700"
                                  onClick={() => {
                                    deleteRecordAction.clearError();
                                    setRecordToDelete({ object, record, title: recordTitle(titleField, record) });
                                  }}
                                  aria-label={`Eliminar ${recordTitle(titleField, record)}`}
                                  title="Eliminar"
                                >
                                  <Trash2 className="size-4" aria-hidden="true" />
                                </button>
                              </div>
                            )}
                          </header>
                          <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                            {object.fields
                              .filter((field) => field.key !== titleField?.key)
                              .map((field) => (
                                <Fragment key={field.key}>
                                  <dt className="text-muted">{displayLabel(field)}</dt>
                                  <dd>{formatFieldValue(field, record.data[field.key], tenant)}</dd>
                                </Fragment>
                              ))}
                          </dl>
                        </article>
                      ))}
                    </div>
                  )}
                </Panel>
              );
            })}

          {selected && accountTab === "actividad" && (
            <Panel
              embedded
              title="Línea de tiempo"
              description="Notas, tareas y contactos registrados para esta cuenta."
              bodyClassName="p-0"
              actions={
                canManage && (
                  <button type="button" className="btn-secondary" onClick={() => setActivityEditor(true)}>
                    <Plus className="size-4" aria-hidden="true" /> Registrar actividad
                  </button>
                )
              }
            >
              {activities.length === 0 ? (
                <p className="px-6 py-8 text-center text-sm text-muted">Todavía no hay actividad registrada en esta cuenta.</p>
              ) : (
                <ol className="divide-y divide-line">
                  {activities.map((activity) => (
                    <li key={activity.id} className="flex gap-4 px-5 py-4">
                      <span
                        className={`mt-1 flex size-8 shrink-0 items-center justify-center rounded-full ${activity.type === "task" ? "bg-amber-50 text-amber-700" : "bg-brand-50 text-brand-700"}`}
                        aria-hidden="true"
                      >
                        {activity.type === "task" && activity.completed_at ? (
                          <Check className="size-4" />
                        ) : (
                          <ContactRound className="size-4" />
                        )}
                      </span>
                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                          <p
                            className={`font-semibold ${activity.type === "task" && activity.completed_at ? "text-muted line-through" : "text-ink"}`}
                          >
                            {activity.title}
                          </p>
                          <span className="rounded-full bg-canvas px-2 py-0.5 text-xs text-muted">
                            {
                              {
                                note: "Nota",
                                task: "Tarea",
                                call: "Llamada",
                                email: "Correo",
                                meeting: "Reunión",
                                campaign: "Campaña",
                              }[activity.type]
                            }
                          </span>
                        </div>
                        {activity.description && (
                          <p className="mt-1 whitespace-pre-wrap text-sm text-muted">{activity.description}</p>
                        )}
                        <p className="mt-1 text-xs text-muted">
                          {formatDateTime(activity.occurred_at, tenant)}
                          {activity.actor ? ` · ${activity.actor}` : ""}
                          {activity.due_at ? ` · Vence ${formatDateTime(activity.due_at, tenant)}` : ""}
                          {activity.campaign_id ? (
                            <>
                              {" · "}
                              <Link
                                href={`/comunicaciones?tab=campanas&campana=${activity.campaign_id}`}
                                className="font-medium text-brand-700 hover:underline"
                              >
                                Ver campaña
                              </Link>
                            </>
                          ) : null}
                        </p>
                      </div>
                      {canManage && activity.type === "task" && (
                        <button
                          type="button"
                          className="btn-secondary h-fit px-3 py-1.5"
                          disabled={activityBusy === activity.id}
                          onClick={() => void toggleTask(activity)}
                        >
                          {activity.completed_at ? "Reabrir" : "Completar"}
                        </button>
                      )}
                    </li>
                  ))}
                </ol>
              )}
            </Panel>
          )}
        </Panel>
      )}

      <Modal
        open={recordToDelete !== null}
        onClose={() => setRecordToDelete(null)}
        busy={deleteRecordAction.pending}
        title={recordToDelete ? `Eliminar ${recordToDelete.title}` : ""}
        description={recordToDelete && selected ? `Se quita de ${selected.name} y no se puede deshacer.` : undefined}
      >
        {recordToDelete && (
          <div className="space-y-4">
            <ul className="list-disc space-y-1 pl-5 text-sm text-muted">
              <li>
                Las compras se conservan, con sus ciclos de recompra; solo dejan de indicar para qué{" "}
                {recordToDelete.object.object.toLowerCase()} eran.
              </li>
              <li>
                Los recordatorios y mensajes dejan de usar sus datos; si la cuenta tiene más{" "}
                {(recordToDelete.object.plural_label || recordToDelete.object.object).toLowerCase()}, usan una de ellas.
              </li>
              <li>Deja de contar en las audiencias que filtran por sus datos, por ejemplo especie o etapa de vida.</li>
            </ul>
            <ModalActions error={deleteRecordAction.error?.message}>
              <button
                type="button"
                className="btn-secondary"
                disabled={deleteRecordAction.pending}
                onClick={() => setRecordToDelete(null)}
              >
                Cancelar
              </button>
              <ActionButton
                type="button"
                className="btn-danger"
                pending={deleteRecordAction.pending}
                pendingLabel="Eliminando…"
                onClick={() => void deleteRecord()}
              >
                Eliminar
              </ActionButton>
            </ModalActions>
          </div>
        )}
      </Modal>

      <Modal
        open={recordEditor !== null}
        onClose={() => setRecordEditor(null)}
        busy={recordAction.pending}
        title={recordEditor ? `${recordEditor.record ? "Editar" : "Agregar"} ${recordEditor.object.object.toLowerCase()}` : ""}
        description={selected ? `Se vincula a ${selected.name}.` : undefined}
      >
        {recordEditor && (
          <form
            key={recordEditor.record?.id ?? "new-record"}
            className="grid gap-4 sm:grid-cols-2"
            onSubmit={(event) => void saveRecord(event)}
          >
            <RecordFields
              fields={recordEditor.object.fields}
              values={recordEditor.record?.data}
              error={(field) => recordAction.error?.field(field)}
            />
            <div className="sm:col-span-2">
              <ModalActions
                error={
                  recordAction.error && Object.keys(recordAction.error.errors).length === 0 ? recordAction.error.message : null
                }
              >
                <button
                  type="button"
                  className="btn-secondary"
                  disabled={recordAction.pending}
                  onClick={() => setRecordEditor(null)}
                >
                  Cancelar
                </button>
                <ActionButton type="submit" pending={recordAction.pending} pendingLabel="Guardando…">
                  Guardar
                </ActionButton>
              </ModalActions>
            </div>
          </form>
        )}
      </Modal>

      <Modal
        open={accountEditor !== null}
        onClose={closeAccount}
        busy={accountAction.pending}
        title={editingAccount ? "Editar cuenta" : "Nueva cuenta"}
        description="La información queda dentro de la empresa actual."
      >
        <form key={editingAccount?.id ?? "new-account"} className="grid gap-4 sm:grid-cols-2" onSubmit={saveAccount}>
          {accountFields(editingAccount)}
          <div className="sm:col-span-2">
            <ModalActions
              error={
                accountAction.error && Object.keys(accountAction.error.errors).length === 0 ? accountAction.error.message : null
              }
            >
              <button type="button" className="btn-secondary" disabled={accountAction.pending} onClick={closeAccount}>
                Cancelar
              </button>
              <ActionButton type="submit" pending={accountAction.pending} pendingLabel="Guardando…">
                Guardar
              </ActionButton>
            </ModalActions>
          </div>
        </form>
      </Modal>

      <Modal
        open={mergeEditor}
        onClose={closeMerge}
        busy={mergeAction.pending}
        title="Fusionar cuentas duplicadas"
        description="La cuenta abierta se conservará. Contactos, actividades, compras y objetos vinculados pasarán a ella."
      >
        <form className="space-y-4" onSubmit={mergeDuplicate}>
          <label className="field">
            Cuenta duplicada
            <Select
              aria-label="Cuenta duplicada"
              placeholder="Selecciona una cuenta"
              options={(accounts ?? [])
                .filter((account) => account.id !== selected?.id && account.type === selected?.type)
                .map((account) => ({
                  value: String(account.id),
                  label: account.name,
                  hint: account.document_number ?? account.email ?? "",
                }))}
              value={duplicateAccountId}
              onChange={setDuplicateAccountId}
            />
            <FieldError message={mergeAction.error?.field("duplicate_account_id")} />
          </label>
          <p className="text-sm text-amber-800">La fusión elimina la ficha duplicada y no se puede deshacer.</p>
          <ModalActions
            error={mergeAction.error && Object.keys(mergeAction.error.errors).length === 0 ? mergeAction.error.message : null}
          >
            <button type="button" className="btn-secondary" disabled={mergeAction.pending} onClick={closeMerge}>
              Cancelar
            </button>
            <ActionButton type="submit" pending={mergeAction.pending} pendingLabel="Fusionando…" disabled={!duplicateAccountId}>
              Fusionar cuentas
            </ActionButton>
          </ModalActions>
        </form>
      </Modal>

      <Modal
        open={contactEditor !== null}
        onClose={closeContact}
        busy={contactAction.pending}
        title={editingContact ? "Editar contacto" : "Agregar contacto"}
        description={selected?.name}
      >
        <form key={editingContact?.id ?? "new-contact"} className="grid gap-4 sm:grid-cols-2" onSubmit={saveContact}>
          <label className="field">
            Nombre
            <input className="input" name="first_name" required defaultValue={editingContact?.first_name ?? ""} />
            <FieldError message={contactAction.error?.field("first_name")} />
          </label>
          <label className="field">
            Apellido
            <input className="input" name="last_name" defaultValue={editingContact?.last_name ?? ""} />
          </label>
          <label className="field">
            Correo
            <input className="input" name="email" type="email" defaultValue={editingContact?.email ?? ""} />
            <FieldError message={contactAction.error?.field("email")} />
          </label>
          <label className="field">
            Teléfono
            <input className="input" name="phone" type="tel" defaultValue={editingContact?.phone ?? ""} />
          </label>
          <label className="field sm:col-span-2">
            Cargo
            <input className="input" name="job_title" defaultValue={editingContact?.job_title ?? ""} />
          </label>
          <label className="flex items-center gap-2 text-sm text-ink sm:col-span-2">
            <input
              name="is_primary"
              type="checkbox"
              defaultChecked={editingContact?.is_primary ?? false}
              className="size-4 accent-brand-700"
            />{" "}
            Contacto principal
          </label>
          <div className="sm:col-span-2">
            <ModalActions
              error={
                contactAction.error && Object.keys(contactAction.error.errors).length === 0 ? contactAction.error.message : null
              }
            >
              <button type="button" className="btn-secondary" disabled={contactAction.pending} onClick={closeContact}>
                Cancelar
              </button>
              <ActionButton type="submit" pending={contactAction.pending} pendingLabel="Guardando…">
                Guardar contacto
              </ActionButton>
            </ModalActions>
          </div>
        </form>
      </Modal>

      <Modal
        open={activityEditor}
        onClose={closeActivity}
        busy={activityAction.pending}
        title="Registrar actividad"
        description={selected?.name}
      >
        <form className="grid gap-4" onSubmit={saveActivity}>
          <label className="field">
            Tipo
            <Select
              name="type"
              options={[
                { value: "note", label: "Nota" },
                { value: "task", label: "Tarea" },
                { value: "call", label: "Llamada" },
                { value: "email", label: "Correo" },
                { value: "meeting", label: "Reunión" },
              ]}
              defaultValue="note"
            />
            <FieldError message={activityAction.error?.field("type")} />
          </label>
          <label className="field">
            Título
            <input className="input" name="title" required maxLength={180} />
            <FieldError message={activityAction.error?.field("title")} />
          </label>
          <label className="field">
            Detalle
            <textarea className="input min-h-24" name="description" maxLength={10000} />
            <FieldError message={activityAction.error?.field("description")} />
          </label>
          <label className="field">
            Fecha límite <span className="text-muted">(requerida para tareas)</span>
            <input className="input" name="due_at" type="datetime-local" />
            <FieldError message={activityAction.error?.field("due_at")} />
          </label>
          <ModalActions
            error={
              activityAction.error && Object.keys(activityAction.error.errors).length === 0 ? activityAction.error.message : null
            }
          >
            <button type="button" className="btn-secondary" disabled={activityAction.pending} onClick={closeActivity}>
              Cancelar
            </button>
            <ActionButton type="submit" pending={activityAction.pending} pendingLabel="Guardando…">
              Guardar actividad
            </ActionButton>
          </ModalActions>
        </form>
      </Modal>

      <Modal
        open={consentEditor !== null}
        onClose={closeConsent}
        busy={consentAction.pending}
        title="Preferencias y consentimiento"
        description={consentEditor ? `${consentEditor.first_name} ${consentEditor.last_name ?? ""}` : undefined}
      >
        <form className="grid gap-4" onSubmit={saveConsent}>
          <fieldset className="grid gap-2">
            <legend className="mb-1 text-sm font-medium">Canales</legend>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="text-xs text-muted">
                Elige uno a uno o márcalos todos. El estado, el origen y la base legal se aplican a todos los canales marcados.
              </p>
              {(() => {
                const all = consentChannels.length === CONSENT_CHANNELS.length;
                const some = consentChannels.length > 0 && !all;
                return (
                  <button
                    type="button"
                    role="checkbox"
                    aria-checked={all ? true : some ? "mixed" : false}
                    onClick={toggleAllConsentChannels}
                    className="flex items-center gap-2 rounded-lg px-2 py-1 text-sm font-medium text-brand-700 hover:bg-brand-50"
                  >
                    <span
                      className={`grid size-4 shrink-0 place-items-center rounded border ${
                        all || some ? "border-brand-600 bg-brand-600 text-white" : "border-slate-300 bg-white"
                      }`}
                      aria-hidden="true"
                    >
                      {all && <Check className="size-3" />}
                      {some && <Minus className="size-3" />}
                    </span>
                    {all ? "Quitar todos" : "Seleccionar todos"}
                  </button>
                );
              })()}
            </div>
            <div className="grid gap-2 sm:grid-cols-2">
              {CONSENT_CHANNELS.map((channel) => {
                const checked = consentChannels.includes(channel.value);
                const current = consentEditor?.communication_preferences?.find(
                  (preference) => preference.channel === channel.value,
                );
                return (
                  <button
                    key={channel.value}
                    type="button"
                    role="checkbox"
                    aria-checked={checked}
                    onClick={() => toggleConsentChannel(channel.value)}
                    className={`flex items-center justify-between gap-3 rounded-xl border px-3 py-2.5 text-left text-sm transition ${
                      checked ? "border-brand-600 bg-brand-50" : "border-line bg-white hover:bg-slate-50"
                    }`}
                  >
                    <span className="flex items-center gap-2 font-medium">
                      <span
                        className={`grid size-4 shrink-0 place-items-center rounded border ${
                          checked ? "border-brand-600 bg-brand-600 text-white" : "border-slate-300"
                        }`}
                        aria-hidden="true"
                      >
                        {checked && <Check className="size-3" />}
                      </span>
                      {channel.label}
                    </span>
                    <span
                      className={`shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold whitespace-nowrap ${CONSENT_STATUS[current?.consent_status ?? "unknown"]?.className}`}
                    >
                      {CONSENT_STATUS[current?.consent_status ?? "unknown"]?.label}
                    </span>
                  </button>
                );
              })}
            </div>
            <FieldError message={consentAction.error?.field("channels")} />
          </fieldset>
          <label className="field">
            Estado
            <Select
              name="consent_status"
              options={[
                { value: "unknown", label: "Sin confirmar" },
                { value: "granted", label: "Autorizado" },
                { value: "withdrawn", label: "Retirado" },
              ]}
              defaultValue={consentEditor ? defaultConsentStatus(consentEditor) : "granted"}
            />
            <FieldError message={consentAction.error?.field("consent_status")} />
            {consentEditor?.communication_preferences?.some(
              (preference) => preference.channel === "email" && preference.consent_status === "withdrawn",
            ) && (
              <p className="text-xs text-muted">
                Este contacto retiró el consentimiento de correo. Si lo concedes de nuevo, Bridge puede seguir excluyéndolo de las
                campañas de correo: su API no permite deshacer una baja.
              </p>
            )}
          </label>
          <label className="field">
            Origen del consentimiento
            <input
              className="input"
              name="consent_source"
              maxLength={160}
              defaultValue={consentEditor ? (latestConsent(consentEditor)?.consent_source ?? "") : ""}
              placeholder="Formulario web, caja, llamada…"
            />
          </label>
          <label className="field">
            Base legal
            <input
              className="input"
              name="legal_basis"
              maxLength={120}
              defaultValue={consentEditor ? (latestConsent(consentEditor)?.legal_basis ?? "") : ""}
              placeholder="Autorización expresa"
            />
          </label>
          <ModalActions
            error={
              consentAction.error && Object.keys(consentAction.error.errors).length === 0 ? consentAction.error.message : null
            }
          >
            <button type="button" className="btn-secondary" disabled={consentAction.pending} onClick={closeConsent}>
              Cancelar
            </button>
            <ActionButton
              type="submit"
              pending={consentAction.pending}
              pendingLabel="Guardando…"
              disabled={consentChannels.length === 0}
            >
              {consentChannels.length > 1 ? `Guardar en ${consentChannels.length} canales` : "Guardar preferencia"}
            </ActionButton>
          </ModalActions>
        </form>
      </Modal>
    </div>
  );
}

/** The record's display name: its title field (e.g. the pet's name), else its id. */
function recordTitle(titleField: CustomField | undefined, record: LinkedRecord): string {
  const value = titleField ? record.data[titleField.key] : null;
  return value === null || value === undefined || value === "" ? `#${record.id}` : String(value);
}

export default function AccountsPage() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <AccountsScreen />
      </Suspense>
    </RequirePermission>
  );
}
