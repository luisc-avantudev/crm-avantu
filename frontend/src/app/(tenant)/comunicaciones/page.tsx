"use client";

import { Eye, KeyRound, MessageSquareText, Pencil, Plus, RefreshCw, RotateCcw, Send, Settings2 } from "lucide-react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { type FormEvent, Suspense, useCallback, useEffect, useMemo, useRef, useState } from "react";
import { toast } from "sonner";

import { AudienceBuilder } from "@/components/communications/AudienceBuilder";
import { BridgeTab } from "@/components/communications/BridgeTab";
import { type BridgeLink, BridgeTemplateLink, useBridgeConnected } from "@/components/communications/BridgeTemplateLink";
import { CampaignsTab } from "@/components/communications/CampaignsTab";
import { WhatsAppTemplatesTab } from "@/components/communications/WhatsAppTemplatesTab";
import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { Tabs } from "@/components/ui/Tabs";
import { apiBaseUrl, currentTenantSlug, errorMessage, requestApi } from "@/lib/api/client";
import type { EmailProvider } from "@/lib/emailChannel";
import { formatDateTime } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type Template = {
  id: number;
  key: string;
  name: string;
  channel: string;
  subject: string | null;
  body: string;
  is_active: boolean;
  bridge: BridgeLink | null;
};
type Journey = {
  id: number;
  key: string;
  name: string;
  channel: string;
  anchor: string;
  offset_days: number;
  is_active: boolean;
  template_id: number;
  settings: { segment_id?: number | null; holdout_percent?: number; conversion_window_days?: number } | null;
  template?: { id: number; name: string; channel: string } | null;
};
type Message = {
  id: number;
  channel: string;
  status: string;
  scheduled_at: string;
  sent_at: string | null;
  suppression_reason: string | null;
  error: string | null;
  metadata?: { read_at?: string; delivery?: string } | null;
  account?: { id: number; name: string } | null;
  contact?: { id: number; first_name: string; last_name: string | null } | null;
  journey?: { id: number; name: string } | null;
  product?: { id: number; name: string } | null;
};
type Settings = {
  enabled: boolean;
  test_mode: boolean;
  weekly_frequency_cap: number;
  gateway_configured: boolean;
  gateway_endpoint: string | null;
  from: string | null;
  webhook_configured: boolean;
  /** Bridge channel the journey emails leave by; null when they use the gateway. */
  journey_email_provider: EmailProvider | null;
};
type Variable = { key: string; label: string; group: string; alias?: string | null };
type Preview = { channel: string; subject: string | null; body: string };
type Named = { id: number; name: string };
type Option = { value: string; label: string };

const EMAIL_PROVIDERS: Record<EmailProvider, string> = { smtp: "SMTP", mailrelay: "Mailrelay" };
/** Bridge could not tell whether the email left: it must not look like a normal delivery. */
const isUnconfirmed = (message: Message) => message.status === "sent" && message.metadata?.delivery === "uncertain";
const CHANNELS: Option[] = [
  { value: "whatsapp", label: "WhatsApp" },
  { value: "email", label: "Email" },
  { value: "sms", label: "SMS" },
];
const ANCHORS: Option[] = [
  { value: "next_estimated_at", label: "Fecha estimada de recompra" },
  { value: "reminder_at", label: "Fecha de recordatorio" },
];
const STATUSES: Option[] = [
  { value: "scheduled", label: "Programado (envíos apagados)" },
  { value: "simulated", label: "Simulado (modo de prueba)" },
  { value: "postponed", label: "Pospuesto (producto agotado)" },
  { value: "queued", label: "En cola" },
  { value: "sent", label: "Enviado" },
  { value: "delivered", label: "Entregado" },
  { value: "replied", label: "Respondido" },
  { value: "suppressed", label: "Suprimido" },
  { value: "failed", label: "Fallido" },
];
const GROUPS: Record<string, string> = {
  account: "Cuenta",
  contact: "Contacto",
  product: "Producto",
  purchase: "Compra",
  delivery: "Domicilio",
  repurchase: "Recompra",
  cross_sell: "Venta cruzada",
  object: "Objetos personalizados",
  form: "Formularios",
};
const REASONS: Record<string, string> = {
  purchase_after_anchor: "Ya compró",
  no_consented_contact: "Sin contacto con consentimiento",
  consent_withdrawn: "Consentimiento retirado",
  frequency_cap: "Tope semanal",
  journey_or_template_paused: "Recorrido o plantilla en pausa",
  missing_destination: "Sin teléfono o email",
  out_of_stock: "Producto agotado",
  stock_unknown: "Stock desconocido",
};
const label = (list: Option[], value: string | null | undefined) =>
  list.find((item) => item.value === value)?.label ?? value ?? "";
const STATUS_TONE: Record<string, string> = {
  failed: "bg-red-50 text-red-700",
  suppressed: "bg-amber-50 text-amber-800",
  delivered: "bg-emerald-50 text-emerald-700",
  replied: "bg-emerald-50 text-emerald-700",
  sent: "bg-brand-50 text-brand-800",
  postponed: "bg-amber-50 text-amber-800",
};

export default function CommunicationsPage() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <Communications />
      </Suspense>
    </RequirePermission>
  );
}

/**
 * The screen has two worlds: automatic repurchase reminders (journeys sent by
 * the CRM, history in communication_messages) and mass campaigns sent through
 * Bridge (results inside each campaign), plus what both share: one template
 * library and the settings. Each section owns its tabs; `?tab=` stays the only
 * URL parameter, so old links (?tab=plantillas, ?tab=whatsapp) open the library.
 */
const SECTIONS = [
  {
    value: "recordatorios",
    label: "Recorridos automáticos",
    help: "Recordatorios de recompra que el CRM envía solo, según el ciclo de compra de cada cliente.",
    tabs: ["recorridos", "historial"],
  },
  {
    value: "campanas",
    label: "Campañas",
    help: "Envíos masivos a una población elegida, por WhatsApp, correo o SMS a través de Bridge. Lo enviado y sus resultados se ven en cada campaña.",
    tabs: ["campanas", "poblacion"],
  },
  {
    value: "plantillas",
    label: "Plantillas",
    help: "Una sola biblioteca para recorridos y campañas. Las variables son las mismas en todas: {{nombre}} o {{ contact.first_name }}, {{mascota}}, {{proxima_recompra}}…",
    tabs: ["whatsapp", "plantillas"],
  },
  {
    value: "configuracion",
    label: "Configuración",
    help: "Conexión con Bridge, remitentes de correo y ajustes de envío.",
    tabs: ["bridge", "ajustes"],
  },
] as const;
const TABS = SECTIONS.flatMap((section) => section.tabs);
type TabKey = (typeof TABS)[number];
const DEFAULT_TAB: TabKey = "recorridos";

function Communications() {
  const params = useSearchParams();
  const pathname = usePathname();
  const router = useRouter();
  const requestedTab = params.get("tab");
  const tab: TabKey = TABS.includes(requestedTab as TabKey) ? (requestedTab as TabKey) : DEFAULT_TAB;
  const section = SECTIONS.find((item) => (item.tabs as readonly TabKey[]).includes(tab)) ?? SECTIONS[0];
  /** A campaign open on its own screen (?tab=campanas&campana=ID) hides the section and tab bars, like an account's record. */
  const campaignOpen = tab === "campanas" && Number(params.get("campana")) > 0;
  const showTab = (next: string) =>
    router.replace(next === DEFAULT_TAB ? pathname : `${pathname}?tab=${next}`, { scroll: false });
  const { tenant } = useTenantSession();
  const canManage = useCan("accounts.manage");
  const bridgeConnected = useBridgeConnected();
  const [settings, setSettings] = useState<Settings | null>(null);
  const [templates, setTemplates] = useState<Template[] | null>(null);
  const [journeys, setJourneys] = useState<Journey[] | null>(null);
  const [messages, setMessages] = useState<Message[] | null>(null);
  const [variables, setVariables] = useState<Variable[]>([]);
  const [segments, setSegments] = useState<Named[]>([]);
  const [statusFilter, setStatusFilter] = useState("");
  const [channelFilter, setChannelFilter] = useState("");
  const [template, setTemplate] = useState<Template | "new" | null>(null);
  const [journey, setJourney] = useState<Journey | "new" | null>(null);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [settingsOpen, setSettingsOpen] = useState(false);
  const [webhookSecret, setWebhookSecret] = useState<string | null>(null);
  const [dispatching, setDispatching] = useState(false);
  const templateAction = useAction();
  const journeyAction = useAction();
  const settingsAction = useAction();
  const rowAction = useAction();

  const loadConfig = useCallback(async () => {
    try {
      const [settingsResult, templateList, journeyList] = await Promise.all([
        requestApi<{ data: Settings }>("/communications/settings"),
        requestApi<{ data: Template[] }>("/communications/templates"),
        requestApi<{ data: Journey[] }>("/communications/journeys"),
      ]);
      setSettings(settingsResult.data);
      setTemplates(templateList.data);
      setJourneys(journeyList.data);
    } catch (caught) {
      setTemplates([]);
      setJourneys([]);
      toast.error(errorMessage(caught, "No se pudo cargar la configuración de comunicaciones."));
    }
  }, []);

  const loadMessages = useCallback(async () => {
    const params = new URLSearchParams();
    if (statusFilter) params.set("status", statusFilter);
    if (channelFilter) params.set("channel", channelFilter);
    try {
      setMessages((await requestApi<{ data: Message[] }>(`/communications/messages?${params}`)).data);
    } catch (caught) {
      setMessages([]);
      toast.error(errorMessage(caught, "No se pudo cargar el historial de mensajes."));
    }
  }, [statusFilter, channelFilter]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadConfig();
  }, [loadConfig]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadMessages();
  }, [loadMessages]);

  useEffect(() => {
    Promise.all([requestApi<{ data: Variable[] }>("/communications/variables"), requestApi<{ data: Named[] }>("/segments")])
      .then(([variableList, segmentList]) => {
        setVariables(variableList.data);
        setSegments(segmentList.data);
      })
      .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudieron cargar las variables.")));
  }, []);

  const templateOptions = useMemo(
    () =>
      (templates ?? [])
        .filter((item) => item.is_active)
        .map((item) => ({ value: String(item.id), label: `${item.name} · ${label(CHANNELS, item.channel)}` })),
    [templates],
  );
  const segmentOptions = useMemo(
    () => [{ value: "", label: "Todas las cuentas" }, ...segments.map((item) => ({ value: String(item.id), label: item.name }))],
    [segments],
  );

  async function dispatchDue() {
    setDispatching(true);
    try {
      const result = await requestApi<{ data: { queued: number } }>("/communications/dispatch-due", { method: "POST" });
      toast.success(result.data.queued === 1 ? "Se preparó 1 mensaje." : `Se prepararon ${result.data.queued} mensajes.`);
      await loadMessages();
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudieron procesar los envíos."));
    } finally {
      setDispatching(false);
    }
  }

  async function retry(message: Message) {
    const ok = await rowAction.run(() => requestApi(`/communications/messages/${message.id}/retry`, { method: "POST" }), {
      success: "Mensaje en cola de nuevo.",
    });
    if (ok) await loadMessages();
  }

  async function showPreview(item: Journey) {
    await rowAction.run(async () =>
      setPreview((await requestApi<{ data: Preview }>(`/communications/journeys/${item.id}/preview`, { method: "POST" })).data),
    );
  }

  async function toggleTemplate(item: Template) {
    const ok = await rowAction.run(
      () =>
        item.is_active
          ? requestApi(`/communications/templates/${item.id}`, { method: "DELETE" })
          : requestApi(`/communications/templates/${item.id}`, { method: "PATCH", body: JSON.stringify({ is_active: true }) }),
      { success: item.is_active ? "Plantilla desactivada." : "Plantilla activada." },
    );
    if (ok) await loadConfig();
  }

  async function toggleJourney(item: Journey) {
    const ok = await rowAction.run(
      () =>
        item.is_active
          ? requestApi(`/communications/journeys/${item.id}`, { method: "DELETE" })
          : requestApi(`/communications/journeys/${item.id}`, { method: "PATCH", body: JSON.stringify({ is_active: true }) }),
      { success: item.is_active ? "Recorrido pausado." : "Recorrido activado." },
    );
    if (ok) await loadConfig();
  }

  async function saveTemplate(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const bridge = form.get("bridge") ? (JSON.parse(String(form.get("bridge"))) as BridgeLink) : null;
    const body = {
      key: String(form.get("key") ?? ""),
      name: String(form.get("name") ?? ""),
      channel: String(form.get("channel") ?? ""),
      subject: String(form.get("subject") ?? "") || null,
      // A WhatsApp template linked to Bridge gets its text from Bridge.
      ...(bridge ? { bridge } : { body: String(form.get("body") ?? ""), bridge: null }),
    };
    const editing = template !== "new" && template !== null;
    const ok = await templateAction.run(
      () =>
        requestApi(editing ? `/communications/templates/${template.id}` : "/communications/templates", {
          method: editing ? "PATCH" : "POST",
          body: JSON.stringify(body),
        }),
      { success: editing ? "Plantilla actualizada." : "Plantilla creada." },
    );
    if (ok) {
      setTemplate(null);
      await loadConfig();
    }
  }

  async function saveJourney(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const segment = String(form.get("segment_id") ?? "");
    const body = {
      key: String(form.get("key") ?? ""),
      name: String(form.get("name") ?? ""),
      template_id: Number(form.get("template_id")),
      anchor: String(form.get("anchor") ?? ""),
      offset_days: Number(form.get("offset_days")),
      segment_id: segment ? Number(segment) : null,
      holdout_percent: Number(form.get("holdout_percent") ?? 0),
      conversion_window_days: Number(form.get("conversion_window_days") ?? 14),
    };
    const editing = journey !== "new" && journey !== null;
    const ok = await journeyAction.run(
      () =>
        requestApi(editing ? `/communications/journeys/${journey.id}` : "/communications/journeys", {
          method: editing ? "PATCH" : "POST",
          body: JSON.stringify(body),
        }),
      { success: editing ? "Recorrido actualizado." : "Recorrido creado." },
    );
    if (ok) {
      setJourney(null);
      await loadConfig();
    }
  }

  async function saveSettings(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = {
      enabled: form.get("enabled") === "on",
      test_mode: form.get("test_mode") === "on",
      weekly_frequency_cap: Number(form.get("weekly_frequency_cap")),
      gateway: {
        endpoint: String(form.get("endpoint") ?? "") || null,
        token: String(form.get("token") ?? "") || null,
        from: String(form.get("from") ?? "") || null,
      },
    };
    const ok = await settingsAction.run(
      async () =>
        setSettings(
          (await requestApi<{ data: Settings }>("/communications/settings", { method: "PUT", body: JSON.stringify(body) })).data,
        ),
      { success: "Ajustes de envío guardados." },
    );
    if (ok) setSettingsOpen(false);
  }

  async function rotateSecret() {
    const ok = await settingsAction.run(async () => {
      const result = await requestApi<{ data: { webhook_secret: string } }>("/communications/settings/rotate-webhook-secret", {
        method: "POST",
      });
      setWebhookSecret(result.data.webhook_secret);
      setSettings((current) => (current ? { ...current, webhook_configured: true } : current));
    });
    if (ok) toast.success("Secreto generado. Cópialo ahora: no se vuelve a mostrar.");
  }

  function closeSettings() {
    setSettingsOpen(false);
    setWebhookSecret(null);
  }

  const webhookUrl = `${apiBaseUrl()}/webhooks/communications/${currentTenantSlug() ?? ""}`;
  const usedIn = (templateId: number) => {
    const names = (journeys ?? [])
      .filter((item) => item.template?.id === templateId || item.template_id === templateId)
      .map((item) => item.name);
    return names.length > 0 ? `La usa: ${names.join(", ")}` : "Ningún recorrido la usa todavía";
  };
  const segmentName = (id: number | null | undefined) => segments.find((item) => item.id === id)?.name;

  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Comunicaciones"
        description="Recordatorios automáticos de recompra y campañas por WhatsApp, email o SMS, con consentimiento y tope de frecuencia."
        actions={
          canManage &&
          section.value === "recordatorios" && (
            <>
              <ActionButton
                type="button"
                pending={dispatching}
                pendingLabel="Procesando…"
                icon={<Send className="size-4" />}
                onClick={() => void dispatchDue()}
              >
                Procesar envíos de hoy
              </ActionButton>
            </>
          )
        }
      />

      {settings && section.value === "recordatorios" && <SendingNotice settings={settings} />}

      {!campaignOpen && (
        <div className="space-y-3">
          <div
            role="group"
            aria-label="Secciones de comunicaciones"
            className="inline-flex flex-wrap gap-1 rounded-xl border border-line bg-white p-1"
          >
            {SECTIONS.map((item) => (
              <button
                key={item.value}
                type="button"
                aria-pressed={item.value === section.value}
                onClick={() => item.value !== section.value && showTab(item.tabs[0])}
                className={`rounded-lg px-4 py-1.5 text-sm font-medium transition ${
                  item.value === section.value ? "bg-brand-600 text-white" : "text-muted hover:bg-brand-50 hover:text-ink"
                }`}
              >
                {item.label}
              </button>
            ))}
          </div>
          <p className="text-sm text-muted">{section.help}</p>
          <Tabs
            label={section.label}
            value={tab}
            onChange={showTab}
            tabs={section.tabs.map((value) => ({ value, ...TAB_LABELS[value]({ templates, journeys }) }))}
          />
        </div>
      )}

      {tab === "whatsapp" && <WhatsAppTemplatesTab canManage={canManage} />}
      {tab === "campanas" && <CampaignsTab canManage={canManage} />}
      {tab === "poblacion" && <AudienceBuilder canManage={canManage} />}
      {tab === "bridge" && <BridgeTab canManage={canManage} />}
      {tab === "ajustes" && (
        <Panel
          title="Ajustes de envío"
          description="Aplican a los recordatorios de los recorridos. Las campañas solo se pueden enviar con los envíos reales activos."
          actions={
            canManage && (
              <button type="button" className="btn-secondary" onClick={() => setSettingsOpen(true)} disabled={!settings}>
                <Settings2 className="size-4" />
                Editar ajustes
              </button>
            )
          }
        >
          {settings ? (
            <div className="space-y-4">
              <SendingNotice settings={settings} />
              <dl className="grid gap-4 text-sm sm:grid-cols-3">
                <div>
                  <dt className="text-muted">Envíos</dt>
                  <dd className="font-medium text-ink">
                    {settings.test_mode ? "Modo de prueba" : !settings.enabled ? "Apagados" : "Reales activos"}
                  </dd>
                </div>
                <div>
                  <dt className="text-muted">Tope semanal por cliente</dt>
                  <dd className="font-medium text-ink">{settings.weekly_frequency_cap} mensajes</dd>
                </div>
                <div>
                  <dt className="text-muted">Remitente</dt>
                  <dd className="font-medium text-ink">{settings.from || "Sin definir"}</dd>
                </div>
              </dl>
            </div>
          ) : (
            <p className="p-6 text-sm text-muted">Cargando…</p>
          )}
        </Panel>
      )}

      {tab === "plantillas" && (
        <Panel
          className="screen-fill"
          title="Mensajes de los recorridos"
          description="El texto de cada recordatorio por correo, SMS o WhatsApp. En WhatsApp se vincula a una plantilla aprobada por Meta."
          bodyClassName="table-scroll"
          actions={
            canManage && (
              <button type="button" className="btn-secondary" onClick={() => (templateAction.clearError(), setTemplate("new"))}>
                <Plus className="size-4" />
                Nueva plantilla
              </button>
            )
          }
        >
          {templates === null ? (
            <p className="p-6 text-sm text-muted">Cargando…</p>
          ) : templates.length === 0 ? (
            <div className="p-6">
              <EmptyState icon={<MessageSquareText className="size-5" />} title="Aún no hay plantillas">
                Crea una plantilla para poder armar un recorrido.
              </EmptyState>
            </div>
          ) : (
            <ul className="divide-y divide-line">
              {templates.map((item) => (
                <li key={item.id} className="flex flex-col gap-2 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                  <div className="min-w-0">
                    <p className="font-semibold text-ink">
                      {item.name} <span className="text-sm font-normal text-muted">· {label(CHANNELS, item.channel)}</span>
                      {!item.is_active && (
                        <span className="ml-2 rounded-full bg-canvas px-2 py-0.5 text-xs text-muted">Inactiva</span>
                      )}
                    </p>
                    <p className="mt-0.5 line-clamp-2 text-sm text-muted">{item.body}</p>
                    <p className="mt-0.5 text-xs text-muted">{usedIn(item.id)}</p>
                    {item.bridge && (
                      <p className="mt-0.5 text-xs text-muted">
                        Se envía por Bridge con la plantilla aprobada {item.bridge.template_name} ({item.bridge.language})
                      </p>
                    )}
                    {!item.bridge && item.channel === "whatsapp" && bridgeConnected && (
                      <p className="mt-0.5 text-xs text-amber-700">
                        Sin plantilla de Bridge: sus mensajes fallarán hasta que la vincules en Editar.
                      </p>
                    )}
                  </div>
                  {canManage && (
                    <div className="flex shrink-0 gap-2">
                      <button
                        type="button"
                        className="btn-secondary"
                        onClick={() => (templateAction.clearError(), setTemplate(item))}
                      >
                        <Pencil className="size-4" />
                        Editar
                      </button>
                      <button
                        type="button"
                        className="btn-secondary"
                        disabled={rowAction.pending}
                        onClick={() => void toggleTemplate(item)}
                      >
                        {item.is_active ? "Desactivar" : "Activar"}
                      </button>
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}
        </Panel>
      )}

      {tab === "recorridos" && (
        <Panel
          className="screen-fill"
          title="Recorridos"
          description="Cuándo se envía cada plantilla: días antes o después de la fecha estimada de recompra de cada producto."
          bodyClassName="table-scroll"
          actions={
            canManage && (
              <button
                type="button"
                className="btn-secondary"
                disabled={templateOptions.length === 0}
                onClick={() => (journeyAction.clearError(), setJourney("new"))}
              >
                <Plus className="size-4" />
                Nuevo recorrido
              </button>
            )
          }
        >
          {journeys === null ? (
            <p className="p-6 text-sm text-muted">Cargando…</p>
          ) : journeys.length === 0 ? (
            <p className="p-6 text-sm text-muted">
              Aún no hay recorridos.
              {templateOptions.length === 0 && (
                <>
                  {" "}
                  Primero crea su mensaje en{" "}
                  <button
                    type="button"
                    className="font-medium text-brand-700 hover:underline"
                    onClick={() => showTab("plantillas")}
                  >
                    Plantillas
                  </button>
                  .
                </>
              )}
            </p>
          ) : (
            <ul className="divide-y divide-line">
              {journeys.map((item) => (
                <li key={item.id} className="flex flex-col gap-2 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                  <div className="min-w-0">
                    <p className="font-semibold text-ink">
                      {item.name}
                      {!item.is_active && (
                        <span className="ml-2 rounded-full bg-canvas px-2 py-0.5 text-xs text-muted">Pausado</span>
                      )}
                    </p>
                    <p className="mt-0.5 text-sm text-muted">
                      {[
                        item.template?.name ?? "Sin plantilla",
                        label(CHANNELS, item.channel),
                        `${describeOffset(item.offset_days)} la ${label(ANCHORS, item.anchor).toLowerCase()}`,
                        segmentName(item.settings?.segment_id)
                          ? `Segmento: ${segmentName(item.settings?.segment_id)}`
                          : "Todas las cuentas",
                        item.settings?.holdout_percent ? `Control: ${item.settings.holdout_percent} %` : null,
                      ]
                        .filter(Boolean)
                        .join(" · ")}
                    </p>
                  </div>
                  <div className="flex shrink-0 gap-2">
                    <button
                      type="button"
                      className="btn-secondary"
                      disabled={rowAction.pending}
                      onClick={() => void showPreview(item)}
                    >
                      <Eye className="size-4" />
                      Vista previa
                    </button>
                    {canManage && (
                      <>
                        <button
                          type="button"
                          className="btn-secondary"
                          onClick={() => (journeyAction.clearError(), setJourney(item))}
                        >
                          <Pencil className="size-4" />
                          Editar
                        </button>
                        <button
                          type="button"
                          className="btn-secondary"
                          disabled={rowAction.pending}
                          onClick={() => void toggleJourney(item)}
                        >
                          {item.is_active ? "Pausar" : "Activar"}
                        </button>
                      </>
                    )}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Panel>
      )}

      {tab === "historial" && (
        <Panel
          className="screen-fill"
          title="Historial de mensajes"
          description="Los últimos 50 mensajes y su estado. Un mensaje se suprime si el cliente compró antes, retiró su consentimiento o superó el tope semanal, y se pospone si el producto está agotado."
          bodyClassName="table-scroll"
          actions={
            <div className="flex flex-wrap gap-2">
              <Select
                aria-label="Estado"
                className="input w-56"
                options={[{ value: "", label: "Todos los estados" }, ...STATUSES]}
                value={statusFilter}
                onChange={setStatusFilter}
              />
              <Select
                aria-label="Canal"
                className="input w-40"
                options={[{ value: "", label: "Todos los canales" }, ...CHANNELS]}
                value={channelFilter}
                onChange={setChannelFilter}
              />
              <button type="button" className="btn-secondary" onClick={() => void loadMessages()} aria-label="Recargar historial">
                <RefreshCw className="size-4" />
              </button>
            </div>
          }
        >
          {messages === null ? (
            <p className="p-6 text-sm text-muted">Cargando…</p>
          ) : messages.length === 0 ? (
            <p className="p-6 text-sm text-muted">No hay mensajes con estos filtros.</p>
          ) : (
            <>
              <table className="table">
                <thead>
                  <tr>
                    <th>Cliente</th>
                    <th>Recorrido</th>
                    <th>Canal</th>
                    <th>Programado</th>
                    <th>Estado</th>
                    {canManage && <th />}
                  </tr>
                </thead>
                <tbody>
                  {messages.map((message) => (
                    <tr key={message.id}>
                      <td>
                        <span className="font-medium text-ink">{message.account?.name ?? "—"}</span>
                        {message.contact && (
                          <span className="block text-xs text-muted">
                            {[message.contact.first_name, message.contact.last_name].filter(Boolean).join(" ")}
                          </span>
                        )}
                      </td>
                      <td>
                        {message.journey?.name ?? "—"}
                        {message.product && <span className="block text-xs text-muted">{message.product.name}</span>}
                      </td>
                      <td>{label(CHANNELS, message.channel)}</td>
                      <td className="whitespace-nowrap text-muted">
                        {formatDateTime(message.sent_at ?? message.scheduled_at, tenant)}
                      </td>
                      <td>
                        <span
                          className={`rounded-full px-2 py-0.5 text-xs ${isUnconfirmed(message) ? "bg-amber-50 text-amber-800" : (STATUS_TONE[message.status] ?? "bg-canvas text-muted")}`}
                        >
                          {message.metadata?.read_at
                            ? "Leído"
                            : isUnconfirmed(message)
                              ? "Sin confirmar"
                              : label(STATUSES, message.status).replace(/ \(.*\)$/, "")}
                        </span>
                        {message.metadata?.read_at && (
                          <span className="mt-1 block text-xs text-muted">
                            {formatDateTime(message.metadata.read_at, tenant)}
                          </span>
                        )}
                        {(message.suppression_reason ?? message.error) && (
                          <span className="mt-1 block max-w-64 text-xs text-muted">
                            {message.suppression_reason
                              ? (REASONS[message.suppression_reason] ?? message.suppression_reason)
                              : message.error}
                          </span>
                        )}
                      </td>
                      {canManage && (
                        <td className="text-right">
                          {message.status === "failed" && (
                            <button
                              type="button"
                              className="btn-secondary"
                              disabled={rowAction.pending}
                              onClick={() => void retry(message)}
                            >
                              <RotateCcw className="size-4" />
                              Reintentar
                            </button>
                          )}
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </>
          )}
        </Panel>
      )}

      <Modal
        open={template !== null}
        onClose={() => setTemplate(null)}
        busy={templateAction.pending}
        size="lg"
        title={template === "new" ? "Nueva plantilla" : "Editar plantilla"}
      >
        {template !== null && (
          <TemplateForm
            key={template === "new" ? "new" : template.id}
            template={template === "new" ? null : template}
            variables={variables}
            action={templateAction}
            onSubmit={saveTemplate}
            onCancel={() => setTemplate(null)}
          />
        )}
      </Modal>

      <Modal
        open={journey !== null}
        onClose={() => setJourney(null)}
        busy={journeyAction.pending}
        title={journey === "new" ? "Nuevo recorrido" : "Editar recorrido"}
      >
        {journey !== null && (
          <form key={journey === "new" ? "new" : journey.id} className="grid gap-4 sm:grid-cols-2" onSubmit={saveJourney}>
            <label className="field">
              Nombre
              <input
                className="input"
                name="name"
                required
                maxLength={160}
                defaultValue={journey === "new" ? "" : journey.name}
              />
              <FieldError message={journeyAction.error?.field("name")} />
            </label>
            <label className="field">
              Clave
              <input
                className="input"
                name="key"
                required
                maxLength={80}
                pattern="[a-z][a-z0-9_\-]*"
                placeholder="recordatorio-recompra"
                defaultValue={journey === "new" ? "" : journey.key}
              />
              <FieldError message={journeyAction.error?.field("key")} />
            </label>
            <label className="field sm:col-span-2">
              Plantilla
              <Select
                name="template_id"
                required
                options={templateOptions}
                defaultValue={journey === "new" ? templateOptions[0]?.value : String(journey.template_id)}
              />
              <FieldError message={journeyAction.error?.field("template_id") ?? journeyAction.error?.field("channel")} />
            </label>
            <label className="field">
              Fecha de referencia
              <Select name="anchor" options={ANCHORS} defaultValue={journey === "new" ? "next_estimated_at" : journey.anchor} />
            </label>
            <label className="field">
              Días respecto a esa fecha
              <input
                className="input"
                type="number"
                name="offset_days"
                min={-60}
                max={60}
                required
                defaultValue={journey === "new" ? -3 : journey.offset_days}
              />
              <span className="text-xs text-muted">Negativo: antes. Positivo: después.</span>
              <FieldError message={journeyAction.error?.field("offset_days")} />
            </label>
            <label className="field sm:col-span-2">
              Solo para el segmento
              <Select
                name="segment_id"
                options={segmentOptions}
                defaultValue={journey === "new" ? "" : String(journey.settings?.segment_id ?? "")}
              />
              <FieldError message={journeyAction.error?.field("segment_id")} />
            </label>
            <label className="field">
              Grupo de control (%)
              <input
                className="input"
                type="number"
                name="holdout_percent"
                min={0}
                max={50}
                required
                defaultValue={journey === "new" ? 10 : (journey.settings?.holdout_percent ?? 0)}
              />
              <span className="text-xs text-muted">
                Cuentas que no reciben este recordatorio, para medir cuánto suma en Analítica. 0 lo apaga.
              </span>
              <FieldError message={journeyAction.error?.field("holdout_percent")} />
            </label>
            <label className="field">
              Ventana de conversión (días)
              <input
                className="input"
                type="number"
                name="conversion_window_days"
                min={1}
                max={90}
                required
                defaultValue={journey === "new" ? 14 : (journey.settings?.conversion_window_days ?? 14)}
              />
              <span className="text-xs text-muted">Una compra del producto en estos días cuenta como conversión.</span>
              <FieldError message={journeyAction.error?.field("conversion_window_days")} />
            </label>
            <div className="sm:col-span-2">
              <ModalActions
                error={
                  journeyAction.error && !Object.keys(journeyAction.error.errors).length ? journeyAction.error.message : undefined
                }
              >
                <button type="button" className="btn-secondary" onClick={() => setJourney(null)} disabled={journeyAction.pending}>
                  Cancelar
                </button>
                <ActionButton pending={journeyAction.pending} pendingLabel="Guardando…">
                  Guardar
                </ActionButton>
              </ModalActions>
            </div>
          </form>
        )}
      </Modal>

      <Modal
        open={preview !== null}
        onClose={() => setPreview(null)}
        title="Vista previa"
        description="Con datos de ejemplo: así se verá el mensaje para un cliente."
      >
        {preview && (
          <div className="space-y-3">
            {preview.subject && (
              <p className="text-sm">
                <span className="text-muted">Asunto: </span>
                <span className="font-medium text-ink">{preview.subject}</span>
              </p>
            )}
            <div className="whitespace-pre-wrap rounded-lg border border-line bg-canvas p-4 text-sm text-ink">{preview.body}</div>
          </div>
        )}
      </Modal>

      <Modal
        open={settingsOpen}
        onClose={closeSettings}
        busy={settingsAction.pending}
        size="lg"
        title="Ajustes de envío"
        description="Mientras el modo de prueba esté activo, los mensajes se simulan y nunca salen del CRM."
      >
        {settings && (
          <form className="space-y-5" onSubmit={saveSettings}>
            <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-2">
              <label className="flex items-center gap-2 font-medium">
                <input type="checkbox" name="enabled" defaultChecked={settings.enabled} /> Envíos activados
              </label>
              <label className="flex items-center gap-2 font-medium">
                <input type="checkbox" name="test_mode" defaultChecked={settings.test_mode} /> Modo de prueba
              </label>
              <label className="field sm:col-span-2">
                Máximo de mensajes por cliente a la semana
                <input
                  className="input"
                  type="number"
                  name="weekly_frequency_cap"
                  min={1}
                  max={20}
                  required
                  defaultValue={settings.weekly_frequency_cap}
                />
              </label>
              <FieldError message={settingsAction.error?.field("enabled")} />
            </fieldset>
            <fieldset className="grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-2">
              <legend className="px-1 text-sm font-medium text-ink">Gateway de envío</legend>
              <p className="text-sm text-muted sm:col-span-2">
                {settings.journey_email_provider
                  ? `Los correos de los recorridos salen por ${EMAIL_PROVIDERS[settings.journey_email_provider]}, con el remitente por defecto de Bridge y remitentes. El gateway no se usa para ellos.`
                  : "Los correos de los recorridos salen por este gateway. Para enviarlos por SMTP o Mailrelay, elige el remitente por defecto en Bridge y remitentes."}
              </p>
              <label className="field sm:col-span-2">
                URL del gateway (https)
                <input
                  className="input"
                  type="url"
                  name="endpoint"
                  defaultValue={settings.gateway_endpoint ?? ""}
                  placeholder="https://"
                />
                <FieldError message={settingsAction.error?.field("gateway.endpoint")} />
              </label>
              <label className="field">
                Token
                <input
                  className="input"
                  type="password"
                  name="token"
                  autoComplete="off"
                  placeholder={settings.gateway_configured ? "Guardado. Déjalo vacío para conservarlo." : ""}
                />
              </label>
              <label className="field">
                Remitente
                <input className="input" name="from" maxLength={255} defaultValue={settings.from ?? ""} />
              </label>
            </fieldset>
            <fieldset className="space-y-2 rounded-lg border border-line p-4">
              <legend className="px-1 text-sm font-medium text-ink">Webhook de estados y respuestas</legend>
              <p className="text-sm text-muted">
                El gateway debe enviar las entregas, respuestas y bajas (opted_out) a esta URL, firmadas con el secreto. Una baja
                retira el consentimiento del contacto en ese canal.
              </p>
              <code className="block break-all rounded bg-canvas px-2 py-1 text-xs">{webhookUrl}</code>
              <div className="flex flex-wrap items-center gap-3">
                <span className="text-sm">
                  {settings.webhook_configured ? "Secreto configurado." : "Sin secreto: el webhook rechaza todo."}
                </span>
                <ActionButton
                  type="button"
                  className="btn-secondary"
                  pending={settingsAction.pending}
                  icon={<KeyRound className="size-4" />}
                  onClick={() => void rotateSecret()}
                >
                  {settings.webhook_configured ? "Generar uno nuevo" : "Generar secreto"}
                </ActionButton>
              </div>
              {webhookSecret && (
                <Notice tone="success">
                  Copia este secreto en el gateway, no se vuelve a mostrar:
                  <code className="mt-1 block break-all text-xs">{webhookSecret}</code>
                </Notice>
              )}
            </fieldset>
            <ModalActions
              error={
                settingsAction.error && !Object.keys(settingsAction.error.errors).length
                  ? settingsAction.error.message
                  : undefined
              }
            >
              <button type="button" className="btn-secondary" onClick={closeSettings} disabled={settingsAction.pending}>
                Cancelar
              </button>
              <ActionButton pending={settingsAction.pending} pendingLabel="Guardando…">
                Guardar
              </ActionButton>
            </ModalActions>
          </form>
        )}
      </Modal>
    </div>
  );
}

type TabCounts = { templates: Template[] | null; journeys: Journey[] | null };
const TAB_LABELS: Record<TabKey, (counts: TabCounts) => { label: string; count?: number | null }> = {
  recorridos: ({ journeys }) => ({ label: "Recorridos", count: journeys?.length ?? null }),
  plantillas: ({ templates }) => ({ label: "Mensajes de recorridos", count: templates?.length ?? null }),
  historial: () => ({ label: "Historial de mensajes" }),
  campanas: () => ({ label: "Campañas" }),
  poblacion: () => ({ label: "Población" }),
  whatsapp: () => ({ label: "WhatsApp aprobadas (Meta)" }),
  bridge: () => ({ label: "Bridge y remitentes" }),
  ajustes: () => ({ label: "Ajustes de envío" }),
};

function SendingNotice({ settings }: { settings: Settings }) {
  if (settings.test_mode) {
    return (
      <Notice tone="info">
        Modo de prueba: los recorridos generan mensajes simulados para revisar a quién le llegarían, sin enviar nada.
      </Notice>
    );
  }
  if (!settings.enabled) {
    return <Notice tone="info">Los envíos están apagados: los mensajes quedan programados hasta que los actives.</Notice>;
  }
  return (
    <Notice tone="success">
      Envíos reales activos, con un máximo de {settings.weekly_frequency_cap} mensajes por cliente a la semana.
    </Notice>
  );
}

function describeOffset(days: number): string {
  if (days === 0) return "El mismo día de";
  const amount = Math.abs(days) === 1 ? "1 día" : `${Math.abs(days)} días`;
  return days < 0 ? `${amount} antes de` : `${amount} después de`;
}

function TemplateForm({
  template,
  variables,
  action,
  onSubmit,
  onCancel,
}: {
  template: Template | null;
  variables: Variable[];
  action: ReturnType<typeof useAction>;
  onSubmit: (event: FormEvent<HTMLFormElement>) => void;
  onCancel: () => void;
}) {
  const body = useRef<HTMLTextAreaElement>(null);
  const [channel, setChannel] = useState(template?.channel ?? "whatsapp");
  const bridgeConnected = useBridgeConnected();
  const [bridge, setBridge] = useState<BridgeLink | null>(template?.bridge ?? null);
  // With Bridge connected, WhatsApp reminders go out through it with an approved template.
  const throughBridge = channel === "whatsapp" && bridgeConnected === true;
  const [variable, setVariable] = useState("");
  const options = useMemo(
    () => variables.map((item) => ({ value: item.key, label: `${GROUPS[item.group] ?? item.group} · ${item.label}` })),
    [variables],
  );

  function insert(key: string) {
    setVariable(key);
    const field = body.current;
    if (!key || !field) return;
    const token = `{{ ${key} }}`;
    const start = field.selectionStart ?? field.value.length;
    const end = field.selectionEnd ?? start;
    field.setRangeText(token, start, end, "end");
    field.focus();
  }

  return (
    <form className="grid gap-4 sm:grid-cols-2" onSubmit={onSubmit}>
      <label className="field">
        Nombre
        <input className="input" name="name" required maxLength={160} defaultValue={template?.name ?? ""} />
        <FieldError message={action.error?.field("name")} />
      </label>
      <label className="field">
        Clave
        <input
          className="input"
          name="key"
          required
          maxLength={80}
          pattern="[a-z][a-z0-9_\-]*"
          placeholder="recompra-whatsapp"
          defaultValue={template?.key ?? ""}
        />
        <FieldError message={action.error?.field("key")} />
      </label>
      <label className="field">
        Canal
        <Select name="channel" options={CHANNELS} value={channel} onChange={setChannel} />
        <FieldError message={action.error?.field("channel")} />
      </label>
      {channel === "email" && (
        <label className="field">
          Asunto
          <input className="input" name="subject" maxLength={255} defaultValue={template?.subject ?? ""} />
          <FieldError message={action.error?.field("subject")} />
        </label>
      )}
      {throughBridge && (
        <>
          <input type="hidden" name="bridge" value={bridge ? JSON.stringify(bridge) : ""} />
          <BridgeTemplateLink
            value={bridge}
            onChange={setBridge}
            variables={options}
            aliases={Object.fromEntries(variables.filter((item) => item.alias).map((item) => [item.alias as string, item.key]))}
            errors={(field) => action.error?.field(field)}
          />
        </>
      )}
      {channel === "whatsapp" && bridgeConnected === null && (
        <p className="text-sm text-muted sm:col-span-2">Consultando Bridge…</p>
      )}
      {!throughBridge && bridgeConnected !== null && (
        <>
          <label className="field sm:col-span-2">
            Insertar variable
            <Select
              aria-label="Insertar variable"
              options={[{ value: "", label: "Elige una variable…" }, ...options]}
              value={variable}
              onChange={insert}
            />
            <span className="text-xs text-muted">
              Se inserta donde está el cursor. Si el cliente no tiene el dato, la variable queda vacía.
            </span>
          </label>
          <label className="field sm:col-span-2">
            Mensaje
            <textarea
              ref={body}
              className="input min-h-40 font-mono text-sm"
              name="body"
              required
              maxLength={20000}
              defaultValue={
                template?.body ??
                "Hola {{ contact.first_name }}, se acerca la fecha de reponer {{ product.name }} ({{ purchase.next_date }})."
              }
            />
            <FieldError message={action.error?.field("body")} />
          </label>
        </>
      )}
      <div className="sm:col-span-2">
        <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
          <button type="button" className="btn-secondary" onClick={onCancel} disabled={action.pending}>
            Cancelar
          </button>
          <ActionButton
            pending={action.pending}
            pendingLabel="Guardando…"
            disabled={throughBridge && (!bridge || Object.values(bridge.variables).some((key) => !key))}
          >
            Guardar
          </ActionButton>
        </ModalActions>
      </div>
    </form>
  );
}
