"use client";

import { Eye, MessageCircle, Pencil, Plus, RefreshCw, Trash2, Upload, X } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useMemo, useRef, useState } from "react";
import { toast } from "sonner";

import { ActionButton, FieldError, FullScreenLoader, LoadingOverlay } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

type Connection = { configured: boolean };
type BridgeNumber = { id: string; phone: string | null; name: string | null };
type HeaderFormat = "NONE" | "TEXT" | "IMAGE" | "VIDEO" | "DOCUMENT";
type ButtonType = "QUICK_REPLY" | "URL" | "PHONE_NUMBER";
type TemplateButton = { type: ButtonType; text: string; value: string | null };
type WhatsAppTemplate = {
  id: string;
  name: string;
  language: string;
  category: string;
  status: string;
  rejected_reason: string | null;
  header: { format: HeaderFormat; text: string | null };
  body: string;
  footer: string | null;
  buttons: TemplateButton[];
  variables: string[];
  examples: Record<string, string>;
};
type Job = { id: string; status: string; error: string | null; template_id: string | null };
type Draft = {
  name: string;
  language: string;
  category: string;
  headerFormat: HeaderFormat;
  headerText: string;
  headerHandle: string;
  body: string;
  footer: string;
  buttons: TemplateButton[];
  examples: Record<string, string>;
};

const STATUS: Record<string, { label: string; tone: string; help: string }> = {
  APPROVED: { label: "Aprobada", tone: "bg-emerald-50 text-emerald-700", help: "Meta la aprobó: se puede usar en campañas." },
  PENDING: {
    label: "En revisión",
    tone: "bg-brand-50 text-brand-800",
    help: "Meta la está revisando; suele tardar de minutos a un día.",
  },
  REJECTED: {
    label: "Rechazada",
    tone: "bg-red-50 text-red-700",
    help: "Meta no la aceptó. Revisa el motivo, corrígela y envíala de nuevo.",
  },
  PAUSED: { label: "Pausada", tone: "bg-amber-50 text-amber-800", help: "Meta la pausó por quejas o baja calidad." },
  DISABLED: { label: "Desactivada", tone: "bg-canvas text-muted", help: "Meta la desactivó; no se puede usar." },
};
const STATUS_OPTIONS = [
  { value: "", label: "Todos los estados" },
  ...Object.entries(STATUS).map(([value, item]) => ({ value, label: item.label })),
];
const CATEGORIES = [
  { value: "MARKETING", label: "Marketing (promociones, recompra)" },
  { value: "UTILITY", label: "Utilidad (pedidos, avisos de servicio)" },
];
const LANGUAGES = [
  { value: "es_CO", label: "Español (Colombia)" },
  { value: "es", label: "Español" },
  { value: "es_MX", label: "Español (México)" },
  { value: "en_US", label: "Inglés (EE. UU.)" },
];
const HEADER_FORMATS = [
  { value: "NONE", label: "Sin encabezado" },
  { value: "TEXT", label: "Texto" },
  { value: "IMAGE", label: "Imagen (JPG o PNG)" },
  { value: "VIDEO", label: "Video (MP4)" },
  { value: "DOCUMENT", label: "Documento (PDF)" },
];
const BUTTON_TYPES = [
  { value: "QUICK_REPLY", label: "Respuesta rápida" },
  { value: "URL", label: "Abrir enlace" },
  { value: "PHONE_NUMBER", label: "Llamar" },
];
const ACCEPT: Record<string, string> = { IMAGE: "image/jpeg,image/png", VIDEO: "video/mp4", DOCUMENT: "application/pdf" };
const VARIABLE = /\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/g;

/**
 * Variables ready to use in a Meta template: the short names of the CRM catalog
 * (GET /communications/variables, entries with an alias), which campaigns send as
 * CSV columns and journeys fill on their own. Used until the catalog loads, or if it
 * can't, and for the example Meta asks for each one.
 */
const READY_VARIABLES: { name: string; label: string; example: string }[] = [
  { name: "nombre", label: "Nombre del contacto", example: "Ana" },
  { name: "apellido", label: "Apellido del contacto", example: "Gómez" },
  { name: "cuenta", label: "Nombre de la cuenta", example: "Ana Gómez" },
  { name: "mascota", label: "Nombre de la mascota", example: "Luna" },
  { name: "mascotas", label: "Nombres de todas las mascotas", example: "Luna y Max" },
  { name: "producto_habitual", label: "Producto habitual", example: "Alimento adulto 3 kg" },
  { name: "proxima_recompra", label: "Fecha estimada de recompra", example: "20 de enero" },
  { name: "ultima_compra", label: "Fecha de la última compra", example: "20 de diciembre" },
];
/** The personal link to a data form; campaigns with a form send it in this column. */
const LINK_VARIABLE = {
  name: "enlace",
  label: "Enlace al formulario (campañas con formulario)",
  example: "https://formularios.ejemplo.com/abc123",
};
type CatalogVariable = { key: string; label: string; alias: string | null };

const variablesOf = (text: string) => [...new Set([...text.matchAll(VARIABLE)].map((match) => match[1]))];
const fill = (text: string, examples: Record<string, string>) =>
  text.replace(VARIABLE, (_, name: string) => examples[name] || `{{${name}}}`);

function draftOf(template: WhatsAppTemplate | null): Draft {
  return {
    name: template?.name ?? "",
    language: template?.language || "es_CO",
    category: template?.category || "MARKETING",
    headerFormat: template?.header.format ?? "NONE",
    headerText: template?.header.text ?? "",
    headerHandle: "",
    body: template?.body ?? "",
    footer: template?.footer ?? "",
    buttons: template?.buttons ?? [],
    examples: template?.examples ?? {},
  };
}

/**
 * WhatsApp templates of the company's lines, created and reviewed in Meta
 * through Bridge. Used by the "WhatsApp aprobadas (Meta)" tab of Comunicaciones → Plantillas.
 */
export function WhatsAppTemplatesTab({ canManage }: { canManage: boolean }) {
  const [connection, setConnection] = useState<Connection | null>(null);
  const [numbers, setNumbers] = useState<BridgeNumber[] | null>(null);
  const [line, setLine] = useState("");
  const [templates, setTemplates] = useState<WhatsAppTemplate[] | null>(null);
  const [loading, setLoading] = useState(false);
  const [connectionFailed, setConnectionFailed] = useState(false);
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("");
  const [editing, setEditing] = useState<WhatsAppTemplate | "new" | null>(null);
  const [preview, setPreview] = useState<WhatsAppTemplate | null>(null);
  const [toDelete, setToDelete] = useState<WhatsAppTemplate | null>(null);
  const saving = useAction();
  const deleting = useAction();

  useEffect(() => {
    requestApi<{ data: Connection }>("/communications/bridge")
      .then(async (result) => {
        setConnection(result.data);
        if (!result.data.configured) return;
        const list = (await requestApi<{ data: BridgeNumber[] }>("/communications/bridge/numbers")).data;
        setNumbers(list);
        setLine(list[0]?.id ?? "");
      })
      .catch((caught: unknown) => {
        setConnectionFailed(true);
        setNumbers([]);
        toast.error(errorMessage(caught, "No se pudo consultar Bridge."));
      });
  }, []);

  const load = useCallback(
    async (refresh = false) => {
      if (!line) return;
      setLoading(true);
      const params = new URLSearchParams({ phone_number_id: line });
      if (search.trim()) params.set("name", search.trim());
      if (status) params.set("status", status);
      if (refresh) params.set("refresh", "1");
      try {
        setTemplates((await requestApi<{ data: WhatsAppTemplate[] }>(`/communications/bridge/templates?${params}`)).data);
        if (refresh) toast.success("Plantillas actualizadas desde Meta.");
      } catch (caught) {
        setTemplates((current) => current ?? []);
        toast.error(errorMessage(caught, "No se pudieron cargar las plantillas."));
      } finally {
        setLoading(false);
      }
    },
    [line, search, status],
  );

  useEffect(() => {
    const timer = setTimeout(() => void load(), 300);
    return () => clearTimeout(timer);
  }, [load]);

  /** Follows a Bridge job for up to ~30 s and reports how it ended. */
  const follow = useCallback(
    async (job: Job, done: string) => {
      let current = job;
      for (
        let attempt = 0;
        attempt < 10 && !["succeeded", "completed", "done", "failed", "error"].includes(current.status);
        attempt++
      ) {
        await new Promise((resolve) => setTimeout(resolve, 3000));
        try {
          current = (await requestApi<{ data: Job }>(`/communications/bridge/jobs/${current.id}`)).data;
        } catch {
          break;
        }
      }
      if (["failed", "error"].includes(current.status)) {
        toast.error(current.error ?? "Meta no aceptó el cambio.");
      } else if (["succeeded", "completed", "done"].includes(current.status)) {
        toast.success(done);
      } else {
        toast.info("Meta sigue procesando el cambio. Actualiza en unos minutos.");
      }
      await load();
    },
    [load],
  );

  async function save(draft: Draft) {
    const isNew = editing === "new";
    const body = {
      phone_number_id: line,
      ...(isNew ? { name: draft.name, language: draft.language } : {}),
      category: draft.category,
      header: { format: draft.headerFormat, text: draft.headerText || null, handle: draft.headerHandle || null },
      body: draft.body,
      footer: draft.footer || null,
      buttons: draft.buttons,
      examples: draft.examples,
    };
    let job: Job | null = null;
    const ok = await saving.run(
      async () => {
        job = (
          await requestApi<{ data: Job }>(
            isNew ? "/communications/bridge/templates" : `/communications/bridge/templates/${(editing as WhatsAppTemplate).id}`,
            { method: isNew ? "POST" : "PATCH", body: JSON.stringify(body) },
          )
        ).data;
      },
      { success: isNew ? "Plantilla enviada a Meta para revisión." : "Cambios enviados a Meta." },
    );
    if (ok && job) {
      setEditing(null);
      void follow(job, isNew ? "Meta recibió la plantilla; queda en revisión." : "Meta recibió los cambios.");
    }
  }

  async function remove() {
    if (!toDelete) return;
    let job: Job | null = null;
    const ok = await deleting.run(async () => {
      job = (
        await requestApi<{ data: Job }>(`/communications/bridge/templates/${toDelete.id}?phone_number_id=${line}`, {
          method: "DELETE",
        })
      ).data;
    });
    if (ok && job) {
      setToDelete(null);
      void follow(job, "Plantilla eliminada en Meta.");
    }
  }

  const lineOptions = useMemo(
    () =>
      (numbers ?? []).map((item) => ({ value: item.id, label: [item.phone ?? item.id, item.name].filter(Boolean).join(" · ") })),
    [numbers],
  );

  if (connection && !connection.configured) {
    return (
      <Panel className="screen-fill" title="Plantillas de WhatsApp">
        <EmptyState icon={<MessageCircle className="size-5" />} title="La empresa aún no está conectada con Bridge">
          El administrador de la plataforma debe configurar la clave de Bridge de esta empresa.
        </EmptyState>
      </Panel>
    );
  }

  return (
    <Panel
      className="screen-fill relative"
      title="Plantillas de WhatsApp"
      description="Mensajes aprobados por Meta para escribir a clientes fuera de la ventana de 24 horas. Las campañas de WhatsApp solo usan plantillas aprobadas."
      bodyClassName="relative flex min-h-0 flex-1 flex-col"
      actions={
        <div className="flex flex-wrap gap-2">
          <button type="button" className="btn-secondary" disabled={!line || loading} onClick={() => void load(true)}>
            <RefreshCw className="size-4" />
            Actualizar desde Meta
          </button>
          {canManage && (
            <button
              type="button"
              className="btn-secondary"
              disabled={!line}
              onClick={() => (saving.clearError(), setEditing("new"))}
            >
              <Plus className="size-4" />
              Nueva plantilla
            </button>
          )}
        </div>
      }
    >
      <div className="grid gap-3 border-b border-line px-6 py-4 sm:grid-cols-3">
        <label className="field">
          Línea
          <Select
            aria-label="Línea de WhatsApp"
            value={line}
            options={lineOptions}
            disabled={lineOptions.length === 0}
            onChange={setLine}
          />
        </label>
        <label className="field">
          Buscar por nombre
          <input className="input" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="recompra" />
        </label>
        <label className="field">
          Estado
          <Select aria-label="Estado" value={status} options={STATUS_OPTIONS} onChange={setStatus} />
        </label>
      </div>
      <div className="table-scroll relative min-h-0 flex-1">
        <FullScreenLoader
          show={
            !connectionFailed &&
            (connection === null || (connection.configured && (numbers === null || (line !== "" && templates === null))))
          }
          label="Consultando plantillas en Bridge…"
        />
        <LoadingOverlay show={loading && templates !== null} />
        {numbers !== null && numbers.length === 0 ? (
          <p className="p-6 text-sm text-muted">La clave de Bridge de esta empresa no tiene líneas de WhatsApp autorizadas.</p>
        ) : templates === null ? (
          <p className="p-6 text-sm text-muted">Cargando…</p>
        ) : templates.length === 0 ? (
          <div className="p-6">
            <EmptyState icon={<MessageCircle className="size-5" />} title="No hay plantillas con estos filtros">
              Crea una plantilla o usa “Actualizar desde Meta” si la creaste en otro lugar.
            </EmptyState>
          </div>
        ) : (
          <ul className="divide-y divide-line">
            {templates.map((item) => {
              const badge = STATUS[item.status] ?? { label: item.status, tone: "bg-canvas text-muted" };
              return (
                <li key={item.id} className="flex flex-col gap-2 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                  <div className="min-w-0">
                    <p className="font-semibold text-ink">
                      {item.name}
                      <span className={`ml-2 rounded-full px-2 py-0.5 text-xs font-medium ${badge.tone}`}>{badge.label}</span>
                      <span className="ml-2 text-sm font-normal text-muted">
                        {CATEGORIES.find((category) => category.value === item.category)?.label.split(" (")[0] ?? item.category} ·{" "}
                        {item.language}
                      </span>
                    </p>
                    <p className="mt-0.5 line-clamp-2 text-sm text-muted">{item.body}</p>
                    {item.status === "REJECTED" && item.rejected_reason && (
                      <p className="mt-1 text-sm text-red-700">Motivo: {item.rejected_reason}</p>
                    )}
                  </div>
                  <div className="flex shrink-0 gap-2">
                    <button type="button" className="btn-secondary" onClick={() => setPreview(item)}>
                      <Eye className="size-4" />
                      Ver
                    </button>
                    {canManage && (
                      <>
                        <button type="button" className="btn-secondary" onClick={() => (saving.clearError(), setEditing(item))}>
                          <Pencil className="size-4" />
                          Editar
                        </button>
                        <button
                          type="button"
                          className="btn-secondary"
                          aria-label={`Eliminar ${item.name}`}
                          onClick={() => (deleting.clearError(), setToDelete(item))}
                        >
                          <Trash2 className="size-4" />
                        </button>
                      </>
                    )}
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </div>
      <dl className="grid gap-2 border-t border-line px-6 py-4 text-xs text-muted sm:grid-cols-2 lg:grid-cols-5">
        {Object.entries(STATUS).map(([key, item]) => (
          <div key={key}>
            <dt className={`inline-block rounded-full px-2 py-0.5 font-medium ${item.tone}`}>{item.label}</dt>
            <dd className="mt-1">{item.help}</dd>
          </div>
        ))}
      </dl>

      <Modal
        open={editing !== null}
        onClose={() => setEditing(null)}
        busy={saving.pending}
        size="lg"
        title={editing === "new" ? "Nueva plantilla de WhatsApp" : `Editar ${editing ? (editing as WhatsAppTemplate).name : ""}`}
        description="Meta revisa cada plantilla antes de poder usarla. Usa las variables disponibles debajo del cuerpo y escribe un ejemplo para cada una."
      >
        {editing !== null && (
          <TemplateForm
            key={editing === "new" ? "new" : editing.id}
            template={editing === "new" ? null : editing}
            line={line}
            action={saving}
            onSubmit={(draft) => void save(draft)}
            onCancel={() => setEditing(null)}
          />
        )}
      </Modal>

      <Modal
        open={preview !== null}
        onClose={() => setPreview(null)}
        title={preview?.name ?? ""}
        description="Así lo verá el cliente, con los datos de ejemplo."
      >
        {preview && (
          <Bubble
            headerFormat={preview.header.format}
            headerText={preview.header.text ?? ""}
            body={preview.body}
            footer={preview.footer ?? ""}
            buttons={preview.buttons}
            examples={preview.examples}
          />
        )}
      </Modal>

      <Modal
        open={toDelete !== null}
        onClose={() => setToDelete(null)}
        busy={deleting.pending}
        title={`Eliminar ${toDelete?.name ?? ""}`}
        description="Se elimina en Meta y no se puede deshacer. Meta no deja reutilizar el mismo nombre durante 30 días."
      >
        <div className="space-y-4">
          <Notice tone="error">
            Si la cuenta de WhatsApp tiene líneas de otros clientes, la plantilla también desaparece para ellos. No se puede
            eliminar si está en una campaña en envío.
          </Notice>
          <ModalActions error={deleting.error?.message}>
            <button type="button" className="btn-secondary" onClick={() => setToDelete(null)} disabled={deleting.pending}>
              Cancelar
            </button>
            <ActionButton
              type="button"
              className="btn-danger"
              pending={deleting.pending}
              pendingLabel="Eliminando…"
              onClick={() => void remove()}
            >
              Eliminar
            </ActionButton>
          </ModalActions>
        </div>
      </Modal>
    </Panel>
  );
}

function TemplateForm({
  template,
  line,
  action,
  onSubmit,
  onCancel,
}: {
  template: WhatsAppTemplate | null;
  line: string;
  action: ReturnType<typeof useAction>;
  onSubmit: (draft: Draft) => void;
  onCancel: () => void;
}) {
  const [draft, setDraft] = useState<Draft>(() => draftOf(template));
  const [uploading, setUploading] = useState(false);
  const [sampleName, setSampleName] = useState<string | null>(null);
  const set = <K extends keyof Draft>(key: K, value: Draft[K]) => setDraft((current) => ({ ...current, [key]: value }));
  const field = (name: string) => action.error?.field(name);
  const variables = variablesOf(`${draft.headerFormat === "TEXT" ? draft.headerText : ""} ${draft.body}`);
  const [ready, setReady] = useState(READY_VARIABLES);
  const bodyRef = useRef<HTMLTextAreaElement>(null);
  const headerRef = useRef<HTMLInputElement>(null);
  const [target, setTarget] = useState<"body" | "headerText">("body");
  const media = !["NONE", "TEXT"].includes(draft.headerFormat);

  useEffect(() => {
    // Only the variables with a short name: Meta doesn't accept dotted names like contact.first_name.
    requestApi<{ data: CatalogVariable[] }>("/communications/variables")
      .then(({ data }) => {
        const list = data.filter((item) => item.alias);
        if (list.length > 0) {
          setReady(
            list.map((item) => ({
              name: item.alias as string,
              label: READY_VARIABLES.find((known) => known.name === item.alias)?.label ?? item.label,
              example: READY_VARIABLES.find((known) => known.name === item.alias)?.example ?? "",
            })),
          );
        }
      })
      .catch(() => undefined);
  }, []);

  /** Writes {{name}} where the cursor is (body, or the header text if that was the last field used) and fills its example. */
  function insertVariable(variable: { name: string; example: string }) {
    const inHeader = target === "headerText" && draft.headerFormat === "TEXT";
    const field = inHeader ? headerRef.current : bodyRef.current;
    const text = inHeader ? draft.headerText : draft.body;
    const token = `{{${variable.name}}}`;
    const start = field?.selectionStart ?? text.length;
    const end = field?.selectionEnd ?? start;
    const next = text.slice(0, start) + token + text.slice(end);
    setDraft((current) => ({
      ...current,
      [inHeader ? "headerText" : "body"]: next,
      examples: current.examples[variable.name] ? current.examples : { ...current.examples, [variable.name]: variable.example },
    }));
    requestAnimationFrame(() => {
      field?.focus();
      field?.setSelectionRange(start + token.length, start + token.length);
    });
  }

  async function uploadSample(file: File) {
    const form = new FormData();
    form.set("phone_number_id", line);
    form.set("format", draft.headerFormat);
    form.set("file", file);
    setUploading(true);
    try {
      const { data } = await requestApi<{ data: { handle: string } }>("/communications/bridge/templates/sample", {
        method: "POST",
        body: form,
      });
      set("headerHandle", data.handle);
      setSampleName(file.name);
      toast.success("Archivo de muestra cargado en Meta.");
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo subir el archivo."));
    } finally {
      setUploading(false);
    }
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    onSubmit({ ...draft, examples: Object.fromEntries(variables.map((name) => [name, draft.examples[name] ?? ""])) });
  }

  return (
    <form className="grid gap-6 lg:grid-cols-[1fr_280px]" onSubmit={submit}>
      <div className="grid content-start gap-4 sm:grid-cols-2">
        <label className="field">
          Nombre
          <input
            className="input font-mono"
            required
            maxLength={512}
            pattern="[a-z0-9_]+"
            disabled={template !== null}
            value={draft.name}
            onChange={(event) => set("name", event.target.value.toLowerCase().replace(/[^a-z0-9_]/g, "_"))}
            placeholder="recompra_alimento"
          />
          <span className="text-xs text-muted">Minúsculas, números y guion bajo. No se puede cambiar después.</span>
          <FieldError message={field("name")} />
        </label>
        <label className="field">
          Idioma
          <Select
            aria-label="Idioma"
            value={draft.language}
            options={LANGUAGES}
            disabled={template !== null}
            onChange={(value) => set("language", value)}
          />
          <FieldError message={field("language")} />
        </label>
        <label className="field sm:col-span-2">
          Categoría
          <Select
            aria-label="Categoría"
            value={draft.category}
            options={CATEGORIES}
            onChange={(value) => set("category", value)}
          />
          <span className="text-xs text-muted">
            Marketing tiene costo por mensaje en Meta; Utilidad solo para avisos de un pedido o servicio.
          </span>
          <FieldError message={field("category")} />
        </label>
        <label className="field">
          Encabezado
          <Select
            aria-label="Encabezado"
            value={draft.headerFormat}
            options={HEADER_FORMATS}
            onChange={(value) => (set("headerFormat", value as HeaderFormat), set("headerHandle", ""), setSampleName(null))}
          />
        </label>
        {draft.headerFormat === "TEXT" && (
          <label className="field">
            Texto del encabezado
            <input
              className="input"
              maxLength={60}
              required
              ref={headerRef}
              value={draft.headerText}
              onFocus={() => setTarget("headerText")}
              onChange={(event) => set("headerText", event.target.value)}
            />
            <FieldError message={field("header.text")} />
          </label>
        )}
        {media && (
          <div className="field">
            Archivo de muestra
            <label className="btn-secondary cursor-pointer justify-center">
              <Upload className="size-4" />
              {uploading ? "Subiendo…" : (sampleName ?? "Elegir archivo")}
              <input
                type="file"
                className="sr-only"
                accept={ACCEPT[draft.headerFormat]}
                disabled={uploading}
                onChange={(event) => event.target.files?.[0] && void uploadSample(event.target.files[0])}
              />
            </label>
            <span className="text-xs text-muted">Solo para que Meta lo revise; en cada campaña se envía el archivo real.</span>
            <FieldError message={field("header.handle")} />
          </div>
        )}
        <label className="field sm:col-span-2">
          Cuerpo
          <textarea
            className="input min-h-32"
            required
            maxLength={1024}
            ref={bodyRef}
            value={draft.body}
            onFocus={() => setTarget("body")}
            onChange={(event) => set("body", event.target.value)}
            placeholder="Hola {{nombre}}, ya casi se te acaba {{producto_habitual}}. ¿Te lo enviamos?"
          />
          <span className="text-xs text-muted">{draft.body.length} / 1024 caracteres</span>
          <FieldError message={field("body")} />
        </label>
        <div className="space-y-2 rounded-lg bg-canvas p-3 sm:col-span-2">
          <p className="text-sm font-medium text-ink">Variables disponibles</p>
          <p className="text-xs text-muted">
            Haz clic en una para escribirla donde está el cursor. Cada variable se reemplaza por el dato de cada cliente al
            enviar.
          </p>
          <div className="flex flex-wrap gap-2">
            {[...ready, LINK_VARIABLE].map((variable) => (
              <button
                key={variable.name}
                type="button"
                title={variable.label}
                className="badge max-w-full whitespace-normal bg-brand-50 text-left text-brand-800 hover:bg-brand-100"
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => insertVariable(variable)}
              >
                <span className="font-mono">{`{{${variable.name}}}`}</span>
                <span className="ml-1 font-normal text-brand-800/70">{variable.label}</span>
              </button>
            ))}
          </div>
          <p className="text-xs text-muted">
            Meta exige un ejemplo de cada variable para revisar la plantilla; al insertarla llenamos uno que puedes cambiar abajo.
            ¿Necesitas otro dato, como el precio? Escribe tu propio nombre (por ejemplo {"{{precio}}"}) y elige qué dato lo llena
            al usar la plantilla en un recorrido; las campañas solo llenan las variables de esta lista.
          </p>
        </div>
        {variables.length > 0 && (
          <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:col-span-2 sm:grid-cols-2">
            <legend className="px-1 text-sm font-medium text-ink">Ejemplos de las variables (los pide Meta)</legend>
            {variables.map((name) => (
              <label key={name} className="field">
                <span className="font-mono">{`{{${name}}}`}</span>
                <input
                  className="input"
                  required
                  maxLength={200}
                  value={draft.examples[name] ?? ""}
                  onChange={(event) => set("examples", { ...draft.examples, [name]: event.target.value })}
                />
                <FieldError message={field(`examples.${name}`)} />
              </label>
            ))}
          </fieldset>
        )}
        <label className="field sm:col-span-2">
          Pie (opcional)
          <input className="input" maxLength={60} value={draft.footer} onChange={(event) => set("footer", event.target.value)} />
          <FieldError message={field("footer")} />
        </label>
        <div className="space-y-3 sm:col-span-2">
          <div className="flex items-center justify-between">
            <p className="text-sm font-medium text-ink">Botones (opcional)</p>
            <button
              type="button"
              className="btn-ghost px-2 py-1 text-xs"
              disabled={draft.buttons.length >= 10}
              onClick={() => set("buttons", [...draft.buttons, { type: "QUICK_REPLY", text: "", value: null }])}
            >
              <Plus className="size-3.5" />
              Agregar botón
            </button>
          </div>
          {draft.buttons.map((button, index) => {
            const update = (patch: Partial<TemplateButton>) =>
              set(
                "buttons",
                draft.buttons.map((item, position) => (position === index ? { ...item, ...patch } : item)),
              );
            return (
              <div key={index} className="relative grid gap-2 rounded-lg border border-line p-3 pr-12 sm:grid-cols-2">
                <Select
                  aria-label="Tipo de botón"
                  value={button.type}
                  options={BUTTON_TYPES}
                  onChange={(value) => update({ type: value as ButtonType, value: null })}
                />
                <div>
                  <input
                    className="input w-full"
                    required
                    maxLength={25}
                    placeholder="Texto"
                    value={button.text}
                    onChange={(event) => update({ text: event.target.value })}
                  />
                  <FieldError message={field(`buttons.${index}.text`)} />
                </div>
                {button.type !== "QUICK_REPLY" && (
                  <div className="sm:col-span-2">
                    <input
                      className="input w-full"
                      required
                      placeholder={button.type === "URL" ? "https://…" : "+573001234567"}
                      value={button.value ?? ""}
                      onChange={(event) => update({ value: event.target.value })}
                    />
                    <FieldError message={field(`buttons.${index}.value`)} />
                  </div>
                )}
                <button
                  type="button"
                  className="btn-ghost absolute top-3 right-2 px-2"
                  aria-label="Quitar botón"
                  onClick={() =>
                    set(
                      "buttons",
                      draft.buttons.filter((_, position) => position !== index),
                    )
                  }
                >
                  <X className="size-4" />
                </button>
              </div>
            );
          })}
        </div>
        {template && (
          <div className="sm:col-span-2">
            <Notice>
              Meta decide si el cambio necesita una nueva revisión. Mientras tanto la plantilla puede quedar en revisión.
            </Notice>
          </div>
        )}
      </div>
      <div className="space-y-2 self-start lg:sticky lg:top-0">
        <p className="text-sm font-medium text-ink">Vista previa</p>
        <Bubble
          headerFormat={draft.headerFormat}
          headerText={draft.headerText}
          body={draft.body}
          footer={draft.footer}
          buttons={draft.buttons}
          examples={draft.examples}
        />
      </div>
      <div className="lg:col-span-2">
        <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
          <button type="button" className="btn-secondary" onClick={onCancel} disabled={action.pending}>
            Cancelar
          </button>
          <ActionButton
            pending={action.pending}
            pendingLabel="Enviando a Meta…"
            disabled={uploading || (media && !draft.headerHandle && !template)}
          >
            {template ? "Guardar cambios" : "Enviar a revisión"}
          </ActionButton>
        </ModalActions>
      </div>
    </form>
  );
}

/** WhatsApp-like message bubble with the examples filled in. */
function Bubble({
  headerFormat,
  headerText,
  body,
  footer,
  buttons,
  examples,
}: {
  headerFormat: HeaderFormat;
  headerText: string;
  body: string;
  footer: string;
  buttons: TemplateButton[];
  examples: Record<string, string>;
}) {
  const mediaLabel: Record<string, string> = { IMAGE: "Imagen", VIDEO: "Video", DOCUMENT: "Documento PDF" };
  return (
    <div className="rounded-xl bg-[#e5ddd5] p-4">
      <div className="max-w-full overflow-hidden rounded-lg bg-white text-sm text-ink shadow-sm">
        {mediaLabel[headerFormat] && (
          <div className="flex h-28 items-center justify-center bg-canvas text-xs text-muted">{mediaLabel[headerFormat]}</div>
        )}
        <div className="space-y-1 p-3">
          {headerFormat === "TEXT" && headerText && <p className="font-semibold">{fill(headerText, examples)}</p>}
          <p className="whitespace-pre-wrap">
            {body ? fill(body, examples) : <span className="text-muted">Escribe el cuerpo…</span>}
          </p>
          {footer && <p className="text-xs text-muted">{footer}</p>}
        </div>
        {buttons.map((button, index) => (
          <div key={index} className="border-t border-line px-3 py-2 text-center text-sm font-medium text-sky-700">
            {button.text || "Botón"}
          </div>
        ))}
      </div>
    </div>
  );
}
