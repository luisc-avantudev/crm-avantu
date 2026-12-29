"use client";

import { ArrowLeft, ChartColumn, Check, ExternalLink, FileText, MessageCircle, MessageCirclePlus, Paperclip, RefreshCw, RotateCcw, Search, SendHorizontal, X } from "lucide-react";
import Link from "next/link";
import { type FormEvent, type KeyboardEvent, useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";

import { NewConversationModal } from "@/components/communications/NewConversationModal";
import { ReplyTemplateModal } from "@/components/communications/ReplyTemplateModal";
import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, LoadingOverlay, Spinner } from "@/components/ui/feedback";
import { EmptyState, Notice, PageHeader } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import {
  ASSIGNED_FILTERS,
  type Conversation,
  type ConversationMessage,
  checkFile,
  CONVERSATION_STATUSES,
  CRM_CONVERSATION_STATUSES,
  contactLabel,
  DELIVERY_LABELS,
  FILE_LABELS,
  mergeMessages,
  previewText,
  SENDABLE_EXTENSIONS,
} from "@/lib/conversations";
import { formatDateTime } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type ListMeta = { total: number; has_more: boolean; inbox_name: string; phone: string | null; provider: string; chatwoot_url: string | null; can_manage: boolean; counts: { all: number; assigned: number; none: number } };
type Agent = { id: number; name: string; active: boolean };
type Thread = { data: ConversationMessage[]; meta: { has_more: boolean; conversation: Conversation } };

/** How often the open screen asks for news (nothing is pushed to the browser yet). */
const LIST_REFRESH_MS = 30_000;
const THREAD_REFRESH_MS = 10_000;

function Conversations() {
  const { tenant } = useTenantSession();
  const [items, setItems] = useState<Conversation[] | null>(null);
  const [meta, setMeta] = useState<ListMeta | null>(null);
  const [status, setStatus] = useState("open");
  const [assigned, setAssigned] = useState<"" | "any" | "none">("");
  const [onlyMine, setOnlyMine] = useState(false);
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [selected, setSelected] = useState<number | null>(null);
  const [starting, setStarting] = useState(false);
  const canStart = useCan("accounts.manage") && (meta?.can_manage ?? false);
  const canSupervise = useCan("audit.view") && (meta?.can_manage ?? false);
  const request = useRef(0);

  const load = useCallback(
    async (quiet = false) => {
      const current = ++request.current;
      if (!quiet) setLoading(true);
      const params = new URLSearchParams({ status, page: String(page) });
      if (assigned) params.set("assigned", assigned === "any" && onlyMine ? "me" : assigned);
      if (search) params.set("search", search);
      try {
        const result = await requestApi<{ data: Conversation[]; meta: ListMeta }>(`/conversations?${params}`);
        if (current !== request.current) return;
        setItems(result.data);
        setMeta(result.meta);
        setError(null);
      } catch (caught) {
        if (current === request.current) setError(errorMessage(caught, "No se pudieron cargar las conversaciones."));
      } finally {
        if (current === request.current) setLoading(false);
      }
    },
    [status, assigned, onlyMine, search, page],
  );

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
    const timer = window.setInterval(() => {
      if (!document.hidden) void load(true);
    }, LIST_REFRESH_MS);
    return () => window.clearInterval(timer);
  }, [load]);

  function submitSearch(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPage(1);
    setSearch(String(new FormData(event.currentTarget).get("search") ?? "").trim());
  }

  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Conversaciones"
        description={meta ? `Mensajes de WhatsApp${meta.provider === "chatwoot" ? " en Chatwoot" : ""} · ${meta.inbox_name}${meta.phone ? ` · ${meta.phone}` : ""}` : "Mensajes de WhatsApp de la empresa."}
        actions={
          <>
            {canSupervise && (
              <Link className="btn-secondary" href="/conversaciones/desempeno">
                <ChartColumn className="size-4" aria-hidden="true" />
                Desempeño
              </Link>
            )}
            <button type="button" className="btn-secondary" onClick={() => void load()} disabled={loading}>
              <RefreshCw className="size-4" aria-hidden="true" />
              Actualizar
            </button>
            {meta?.chatwoot_url && (
              <a className="btn-secondary" href={meta.chatwoot_url} target="_blank" rel="noreferrer">
                <ExternalLink className="size-4" aria-hidden="true" />
                Abrir Chatwoot
              </a>
            )}
            {canStart && (
              <button type="button" className="btn-primary" onClick={() => setStarting(true)}>
                <MessageCirclePlus className="size-4" aria-hidden="true" />
                Nueva conversación
              </button>
            )}
          </>
        }
      />

      {error && <Notice tone="error">{error}</Notice>}

      <section className="card screen-fill overflow-hidden">
        <div className="grid min-h-0 flex-1 lg:grid-cols-[22rem_1fr]">
          <div className={`flex min-h-0 flex-col border-line lg:border-r ${selected !== null ? "max-lg:hidden" : ""}`}>
            <div className="space-y-2 border-b border-line p-3">
              <div role="group" aria-label="Asignación" className="flex gap-1 rounded-xl bg-canvas p-1">
                {ASSIGNED_FILTERS.map((filter) => (
                  <button
                    key={filter.value}
                    type="button"
                    aria-pressed={assigned === filter.value}
                    onClick={() => {
                      setPage(1);
                      setAssigned(filter.value);
                    }}
                    className={`flex-auto rounded-lg px-2 py-1.5 text-sm font-medium whitespace-nowrap transition ${
                      assigned === filter.value ? "bg-white text-brand-700 shadow-sm" : "text-muted hover:text-ink"
                    }`}
                  >
                    {filter.label}
                    {meta && <span className="ml-1.5 text-xs font-normal">{meta.counts[filter.count]}</span>}
                  </button>
                ))}
              </div>
              {assigned === "any" && meta?.can_manage && (
                <label className="flex items-center gap-2 text-sm text-ink">
                  <input
                    type="checkbox"
                    checked={onlyMine}
                    onChange={(event) => {
                      setPage(1);
                      setOnlyMine(event.target.checked);
                    }}
                  />
                  Solo las asignadas a mí
                </label>
              )}
              <Select
                aria-label="Estado de las conversaciones"
                value={status}
                onChange={(value) => {
                  setPage(1);
                  setStatus(value);
                }}
                options={meta?.provider === "bridge" ? CRM_CONVERSATION_STATUSES : CONVERSATION_STATUSES}
                disabled={search !== ""}
              />
              <form className="flex gap-2" onSubmit={submitSearch} role="search">
                <input className="input" type="search" name="search" placeholder="Buscar en los mensajes" aria-label="Buscar en los mensajes" maxLength={100} />
                <button type="submit" className="btn-secondary px-3" aria-label="Buscar">
                  <Search className="size-4" aria-hidden="true" />
                </button>
              </form>
              {search && (
                <p className="text-xs text-muted">
                  Mensajes con “{search}”, en cualquier estado. Borra el texto y busca de nuevo para ver todo.
                </p>
              )}
            </div>
            <div className="relative min-h-0 flex-1 overflow-y-auto max-lg:max-h-[65dvh] max-lg:min-h-60">
              <LoadingOverlay show={loading} />
              {items?.length === 0 && !loading && <p className="p-6 text-center text-sm text-muted">No hay conversaciones con estos filtros.</p>}
              <ul className="divide-y divide-line">
                {items?.map((item) => (
                  <li key={item.id}>
                    <button
                      type="button"
                      onClick={() => setSelected(item.id)}
                      aria-current={selected === item.id}
                      className={`w-full px-4 py-3 text-left transition ${selected === item.id ? "bg-brand-50" : "hover:bg-canvas"}`}
                    >
                      <span className="flex items-baseline justify-between gap-2">
                        <span className="truncate font-medium text-ink">{contactLabel(item)}</span>
                        {item.last_activity_at && <span className="shrink-0 text-xs text-muted">{formatDateTime(item.last_activity_at, tenant)}</span>}
                      </span>
                      <span className="mt-0.5 flex items-center justify-between gap-2">
                        <span className="truncate text-sm text-muted">{previewText(item)}</span>
                        {item.unread_count > 0 && (
                          <span className="badge shrink-0 bg-brand-800 text-white" aria-label={`${item.unread_count} sin leer`}>
                            {item.unread_count}
                          </span>
                        )}
                      </span>
                      <span className="mt-0.5 block truncate text-xs text-muted">
                        {item.assignee ? `Atiende ${item.assignee}` : "Sin asignar"}
                        {item.account ? ` · Cliente: ${item.account.name}` : ""}
                      </span>
                    </button>
                  </li>
                ))}
              </ul>
            </div>
            {(page > 1 || meta?.has_more) && (
              <div className="flex items-center justify-between gap-2 border-t border-line px-3 py-2 text-sm text-muted">
                <button type="button" className="btn-secondary px-3 py-1.5" disabled={loading || page <= 1} onClick={() => setPage(page - 1)}>
                  Anterior
                </button>
                Página {page}
                <button type="button" className="btn-secondary px-3 py-1.5" disabled={loading || !meta?.has_more} onClick={() => setPage(page + 1)}>
                  Siguiente
                </button>
              </div>
            )}
          </div>

          <div className={`min-h-0 flex-col ${selected === null ? "hidden lg:flex" : "flex"}`}>
            {selected === null ? (
              <div className="m-auto p-8 text-center text-sm text-muted">
                <MessageCircle className="mx-auto mb-3 size-8 text-brand-300" aria-hidden="true" />
                Elige una conversación para leerla.
              </div>
            ) : (
              <ConversationThread key={selected} id={selected} manageable={meta?.can_manage ?? false} onBack={() => setSelected(null)} onChanged={() => void load(true)} />
            )}
          </div>
        </div>
      </section>
      {starting && (
        <NewConversationModal
          onClose={() => setStarting(false)}
          onStarted={(conversation) => {
            setStarting(false);
            setSelected(conversation.id);
          }}
        />
      )}
    </div>
  );
}

function ConversationThread({
  id,
  manageable,
  onBack,
  onChanged,
}: {
  id: number;
  /** Agents, status and templates are handled here (Bridge) and not in Chatwoot. */
  manageable: boolean;
  onBack: () => void;
  onChanged: () => void;
}) {
  const { tenant } = useTenantSession();
  const canReply = useCan("accounts.manage");
  const [conversation, setConversation] = useState<Conversation | null>(null);
  const [messages, setMessages] = useState<ConversationMessage[]>([]);
  const [hasMore, setHasMore] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [loadingOlder, setLoadingOlder] = useState(false);
  const [draft, setDraft] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const filePicker = useRef<HTMLInputElement>(null);
  const isAudio = file !== null && checkFile(file).kind === "audio";
  const sending = useAction();
  const updating = useAction();
  const [writingTemplate, setWritingTemplate] = useState(false);
  const canManage = canReply && manageable;
  const canSeeUsers = useCan("users.view");
  const [agents, setAgents] = useState<Agent[]>([]);
  const scroller = useRef<HTMLDivElement>(null);
  const lastId = messages[messages.length - 1]?.id;

  const refresh = useCallback(async () => {
    try {
      const result = await requestApi<Thread>(`/conversations/${id}/messages`);
      setConversation((current) => {
        // Older pages already loaded keep their own "has more".
        if (current === null) setHasMore(result.meta.has_more);
        return result.meta.conversation;
      });
      setMessages((current) => mergeMessages(current, result.data));
      setError(null);
    } catch (caught) {
      setError(errorMessage(caught, "No se pudo cargar la conversación."));
    }
  }, [id]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void refresh();
    const timer = window.setInterval(() => {
      if (!document.hidden) void refresh();
    }, THREAD_REFRESH_MS);
    return () => window.clearInterval(timer);
  }, [refresh]);

  // Down to the newest message when one arrives, not when older ones are added on top.
  useEffect(() => {
    scroller.current?.scrollTo({ top: scroller.current.scrollHeight });
  }, [lastId]);

  async function loadOlder() {
    setLoadingOlder(true);
    try {
      const result = await requestApi<Thread>(`/conversations/${id}/messages?before=${messages[0]!.id}`);
      setMessages((current) => mergeMessages(current, result.data));
      setHasMore(result.meta.has_more);
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudieron cargar los mensajes anteriores."));
    } finally {
      setLoadingOlder(false);
    }
  }

  async function send() {
    const content = draft.trim();
    if ((!content && !file) || sending.pending) return;
    const ok = await sending.run(
      async () => {
        const form = new FormData();
        if (file) {
          form.set("file", file);
          if (content && !isAudio) form.set("caption", content);
        }
        const result = await requestApi<{ data: ConversationMessage }>(
          `/conversations/${id}/${file ? "files" : "messages"}`,
          { method: "POST", body: file ? form : JSON.stringify({ content }) },
        );
        setMessages((current) => mergeMessages(current, [result.data]));
      },
      { fallback: file ? "No se pudo enviar el archivo." : "No se pudo enviar el mensaje." },
    );
    if (ok) {
      // Text typed before choosing an audio stays: WhatsApp does not take it with the file.
      if (!isAudio) setDraft("");
      setFile(null);
      onChanged();
    }
  }

  useEffect(() => {
    if (!canManage || !canSeeUsers) return;
    requestApi<{ data: Agent[] }>("/users?per_page=100")
      .then((result) => setAgents(result.data.filter((agent) => agent.active)))
      .catch(() => setAgents([]));
  }, [canManage, canSeeUsers]);

  async function change(changes: { status?: string; assigned_to?: number | null }, success: string) {
    const ok = await updating.run(
      async () => {
        const result = await requestApi<{ data: Conversation }>(`/conversations/${id}`, { method: "PATCH", body: JSON.stringify(changes) });
        setConversation(result.data);
      },
      { success, fallback: "No se pudo actualizar la conversación." },
    );
    if (ok) onChanged();
  }

  const agentOptions = [{ value: "", label: "Sin asignar" }, ...agents.map((agent) => ({ value: String(agent.id), label: agent.name }))];
  if (conversation?.assignee_id && !agents.some((agent) => agent.id === conversation.assignee_id)) {
    agentOptions.push({ value: String(conversation.assignee_id), label: conversation.assignee ?? "Otro agente" });
  }

  function pickFile(picked: File | undefined) {
    if (filePicker.current) filePicker.current.value = "";
    if (!picked) return;
    const { error: problem } = checkFile(picked);
    if (problem) toast.error(problem);
    else setFile(picked);
  }

  function onKeyDown(event: KeyboardEvent<HTMLTextAreaElement>) {
    if (event.key === "Enter" && !event.shiftKey && !event.nativeEvent.isComposing) {
      event.preventDefault();
      void send();
    }
  }

  return (
    <>
      <header className="flex flex-wrap items-center gap-3 border-b border-line px-4 py-3">
        <button type="button" className="btn-ghost px-2 py-1.5 lg:hidden" onClick={onBack} aria-label="Volver a la lista">
          <ArrowLeft className="size-4" aria-hidden="true" />
        </button>
        <div className="min-w-40 flex-1">
          <h2 className="truncate font-semibold text-ink">{conversation ? contactLabel(conversation) : "Cargando…"}</h2>
          <p className="truncate text-xs text-muted">
            {conversation?.contact_phone ?? ""}
            {conversation?.assignee && !(canManage && canSeeUsers) ? ` · Atiende ${conversation.assignee}` : ""}
            {conversation?.status === "resolved" ? " · Resuelta" : ""}
          </p>
        </div>
        {conversation && canManage && canSeeUsers && (
          <div className="w-44">
            <Select
              aria-label="Agente que atiende"
              value={String(conversation.assignee_id ?? "")}
              options={agentOptions}
              disabled={updating.pending}
              onChange={(value) => void change({ assigned_to: value ? Number(value) : null }, value ? "Conversación asignada." : "Conversación sin agente.")}
            />
          </div>
        )}
        {conversation && canManage && (
          <ActionButton
            type="button"
            className="btn-secondary px-3 py-1.5"
            pending={updating.pending}
            pendingLabel="Guardando…"
            icon={conversation.status === "resolved" ? <RotateCcw className="size-4" aria-hidden="true" /> : <Check className="size-4" aria-hidden="true" />}
            onClick={() =>
              void (conversation.status === "resolved" ? change({ status: "open" }, "Conversación reabierta.") : change({ status: "resolved" }, "Conversación resuelta."))
            }
          >
            {conversation.status === "resolved" ? "Reabrir" : "Resolver"}
          </ActionButton>
        )}
        {conversation?.account ? (
          <Link className="btn-secondary px-3 py-1.5" href={`/cuentas?cuenta=${conversation.account.id}`}>
            Ver cuenta
          </Link>
        ) : (
          conversation && <span className="text-xs text-muted">Sin cuenta en el CRM</span>
        )}
      </header>

      <div ref={scroller} className="min-h-0 flex-1 space-y-3 overflow-y-auto bg-canvas/60 p-4 max-lg:max-h-[55dvh] max-lg:min-h-60">
        {error && <Notice tone="error">{error}</Notice>}
        {conversation === null && !error && (
          <p className="flex items-center justify-center gap-2 py-10 text-sm text-muted">
            <Spinner /> Cargando mensajes…
          </p>
        )}
        {hasMore && messages.length > 0 && (
          <div className="text-center">
            <ActionButton type="button" className="btn-secondary px-3 py-1.5" pending={loadingOlder} pendingLabel="Cargando…" onClick={() => void loadOlder()}>
              Ver mensajes anteriores
            </ActionButton>
          </div>
        )}
        {messages.map((message) => (
          <Message key={message.id} message={message} time={message.created_at ? formatDateTime(message.created_at, tenant) : ""} />
        ))}
      </div>

      {conversation && canReply && (
        <footer className="border-t border-line p-3">
          {conversation.can_reply ? (
            <form
              className="flex flex-wrap items-end gap-2"
              onSubmit={(event) => {
                event.preventDefault();
                void send();
              }}
            >
              {file && (
                <p className="flex w-full items-center gap-2 text-sm text-ink">
                  <Paperclip className="size-4 shrink-0" aria-hidden="true" />
                  <span className="truncate">{file.name}</span>
                  {isAudio && <span className="shrink-0 text-xs text-muted">El audio se envía sin texto</span>}
                  <button type="button" className="btn-ghost px-2 py-1" onClick={() => setFile(null)} disabled={sending.pending} aria-label="Quitar archivo">
                    <X className="size-4" aria-hidden="true" />
                  </button>
                </p>
              )}
              {manageable && (
                <>
                  <input
                    ref={filePicker}
                    type="file"
                    className="hidden"
                    accept={SENDABLE_EXTENSIONS}
                    aria-label="Archivo para enviar"
                    onChange={(event) => pickFile(event.target.files?.[0])}
                  />
                  <button
                    type="button"
                    className="btn-secondary px-3"
                    onClick={() => filePicker.current?.click()}
                    disabled={sending.pending}
                    aria-label="Adjuntar archivo"
                    title="Adjuntar archivo"
                  >
                    <Paperclip className="size-4" aria-hidden="true" />
                  </button>
                </>
              )}
              <textarea
                className="input max-h-40 min-w-0 flex-1"
                rows={2}
                maxLength={4096}
                value={draft}
                disabled={sending.pending}
                onChange={(event) => setDraft(event.target.value)}
                onKeyDown={onKeyDown}
                placeholder={file && !isAudio ? "Texto que acompaña el archivo (opcional)" : "Escribe una respuesta. Enter envía, Mayús + Enter baja de línea."}
                aria-label="Respuesta"
              />
              <ActionButton type="submit" pending={sending.pending} pendingLabel="Enviando…" disabled={!draft.trim() && !file} icon={<SendHorizontal className="size-4" aria-hidden="true" />}>
                Enviar
              </ActionButton>
            </form>
          ) : (
            <div className="flex flex-wrap items-center justify-between gap-3">
              <p className="min-w-60 flex-1 text-sm text-muted">
                El cliente no ha escrito en las últimas 24 horas. WhatsApp solo permite escribirle con una plantilla aprobada.
              </p>
              {manageable && (
                <button type="button" className="btn-primary" onClick={() => setWritingTemplate(true)}>
                  <FileText className="size-4" aria-hidden="true" />
                  {conversation.last_message === null ? "Escribir con plantilla" : "Responder con plantilla"}
                </button>
              )}
            </div>
          )}
        </footer>
      )}
      {writingTemplate && (
        <ReplyTemplateModal
          conversationId={id}
          onClose={() => setWritingTemplate(false)}
          onSent={(message) => {
            setMessages((current) => mergeMessages(current, [message]));
            setWritingTemplate(false);
            // The first message assigns the conversation to its author.
            void refresh();
            onChanged();
          }}
        />
      )}
    </>
  );
}

function Message({ message, time }: { message: ConversationMessage; time: string }) {
  if (message.direction === "activity") {
    return <p className="text-center text-xs text-muted">{message.content}</p>;
  }
  const outgoing = message.direction === "outgoing";
  const tone = message.private ? "border border-amber-200 bg-amber-50 text-amber-950" : outgoing ? "bg-brand-800 text-white" : "border border-line bg-white text-ink";
  const failed = message.status === "failed";

  return (
    <div className={`flex ${outgoing ? "justify-end" : "justify-start"}`}>
      <div className="max-w-[80%]">
        <div className={`space-y-2 rounded-xl px-3.5 py-2 text-sm ${tone}`}>
          {message.private && <p className="text-xs font-semibold">Nota interna: el cliente no la ve</p>}
          {message.content && <p className="break-words whitespace-pre-wrap">{message.content}</p>}
          {message.attachments.map((file, index) => (
            <Attachment key={file.url ?? index} file={file} sent={outgoing} />
          ))}
          {!message.content && message.attachments.length === 0 && <p className="italic opacity-80">Mensaje sin texto que el CRM no puede mostrar.</p>}
        </div>
        <p className={`mt-1 text-xs ${failed ? "text-red-700" : "text-muted"} ${outgoing ? "text-right" : ""}`}>
          {[outgoing ? message.sender : null, time, outgoing && !message.private && message.status ? DELIVERY_LABELS[message.status] : null].filter(Boolean).join(" · ")}
          {failed && message.error ? `: ${message.error}` : ""}
        </p>
      </div>
    </div>
  );
}

function Attachment({ file, sent }: { file: ConversationMessage["attachments"][number]; sent: boolean }) {
  if (file.url === null) {
    return (
      <p className="inline-flex items-center gap-1.5 italic opacity-80">
        <Paperclip className="size-4" aria-hidden="true" />
        {file.name ?? FILE_LABELS[file.type] ?? "Archivo"}
        {sent ? "" : ". El CRM todavía no puede abrir este archivo"}
      </p>
    );
  }
  if (file.type === "image") {
    return (
      <a href={file.url} target="_blank" rel="noreferrer">
        {/* Served by the company's Chatwoot, not by this app: next/image can't optimize it. */}
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src={file.url} alt="Imagen adjunta" loading="lazy" className="max-h-64 rounded-lg" />
      </a>
    );
  }
  if (file.type === "audio") {
    return <audio controls preload="none" src={file.url} className="max-w-full" />;
  }
  return (
    <a href={file.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 underline">
      <Paperclip className="size-4" aria-hidden="true" />
      {file.type === "video" ? "Ver video" : "Abrir archivo"}
    </a>
  );
}

export default function ConversationsPage() {
  const { tenant } = useTenantSession();

  return (
    <RequirePermission permission="accounts.view">
      {tenant.features.conversations ? (
        <Conversations />
      ) : (
        <EmptyState icon={<MessageCircle className="size-6" aria-hidden="true" />} title="WhatsApp sin conectar">
          El administrador de la plataforma elige el servicio de WhatsApp de cada empresa.
        </EmptyState>
      )}
    </RequirePermission>
  );
}
