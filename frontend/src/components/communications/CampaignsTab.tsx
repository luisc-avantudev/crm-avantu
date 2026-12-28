"use client";

import { ArrowLeft, Ban, BarChart3, Download, Megaphone, Pencil, Play, Plus, RefreshCw, RotateCcw, Send } from "lucide-react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { type FormEvent, useCallback, useEffect, useRef, useState } from "react";
import { toast } from "sonner";

import { AudienceBuilder, type AudienceFilters, EMPTY_AUDIENCE } from "@/components/communications/AudienceBuilder";
import { CampaignMetrics, type CampaignMetricsData } from "@/components/communications/CampaignMetrics";
import { EMAIL_LIMITS, EmailEditor, EmailFrame, emailSize } from "@/components/communications/EmailEditor";
import { useTenantSession } from "@/components/session";
import { ActionButton, FullScreenLoader, LoadingOverlay, Spinner } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
import { Tabs } from "@/components/ui/Tabs";
import { Select } from "@/components/ui/Select";
import { ApiError, downloadApi, errorMessage, requestApi } from "@/lib/api/client";
import { type CatalogVariable, toCampaignVariables } from "@/lib/campaignVariables";
import { type EmailChannel, type SenderProfile, usableSenders } from "@/lib/emailChannel";
import { type CampaignTracking, missingReason, policySummary, type TrackingPolicy } from "@/lib/emailTracking";
import { formatDateTime } from "@/lib/format";
import {
  audienceSummary,
  type EmailAudience,
  MAILRELAY_VARIABLES,
  type MailrelayGroup,
  parseSender,
  pauseReason,
  senderFields,
  senderValue,
} from "@/lib/mailrelayCampaign";
import { useAction } from "@/lib/useAction";

type Channel = "whatsapp" | "email" | "sms";
type Campaign = {
  id: number;
  channel: Channel;
  name: string;
  status: string;
  editable: boolean;
  phone_number_id: string | null;
  template_id: string | null;
  template_name: string | null;
  smtp_profile_id: string | null;
  /** Email sent through Mailrelay instead of SMTP: the account and the group it goes to. */
  email_provider_profile_id: string | null;
  email_audience_id: number | null;
  email_audience_name: string | null;
  provider_error: string | null;
  subject: string | null;
  text: string | null;
  text_format: "plain" | "html" | null;
  html?: string | null;
  /** Data form whose personal link goes in {{enlace}}. */
  form_id?: number | null;
  /** CRM template (Comunicaciones → Plantillas) the email or SMS text was copied from. */
  message_template_id?: number | null;
  audience: Partial<AudienceFilters> | null;
  recipient_count: number;
  holdout_count: number;
  excluded_count: number;
  sent_count: number;
  failed_count: number;
  estimated_cost: string | null;
  charged_cost: string | null;
  currency: string | null;
  sms_budget: string | null;
  pause_reason: string | null;
  /** Refused emails Bridge can send again without duplicates; confirmed back as they come. */
  email_retry: { revision: string; count: number } | null;
  sent_at: string | null;
  last_synced_at: string | null;
  created_at: string | null;
};
type Preview = {
  recipients: number;
  segments: number | null;
  estimated: string | null;
  currency: string | null;
  send_enabled: boolean;
  sample: { subject?: string; text?: string; html?: string } | null;
  email_images: EmailImage[];
  /** Email: sent back when confirming, so Bridge refuses if the tracking changed after the review. */
  tracking_revision: number | null;
  tracking_policy: TrackingPolicy | null;
  /** Mailrelay: the recipients checked against the group, or why they could not be. */
  email_audience: EmailAudience | null;
  email_audience_error: string | null;
};
type EmailImage = { cid: string; content_type: string; data: string };
type Recipient = {
  id: number;
  account_name: string | null;
  address: string;
  status: string;
  status_label: string;
  provider_status: string | null;
  status_at: string | null;
  charged_cost: string | null;
  error: string | null;
  /** Email opens and clicks; null when not measured. */
  opens: number | null;
  clicks: number | null;
  unsubscribed_at: string | null;
  values: Record<string, string>;
};
type Group = { accounts: number; buyers: number; orders: number; revenue: number; rate: number };
type Results = {
  delivery: {
    recipients: number;
    delivered: number;
    read: number;
    read_rate: number | null;
    failed: number;
    charged_cost: number;
    by_status: { status: string; label: string; total: number }[];
  };
  conversion: {
    days: number;
    until: string;
    complete: boolean;
    recipients: Group;
    holdout: Group;
    lift_points: number | null;
    incremental_revenue: number | null;
  } | null;
  metrics: CampaignMetricsData | null;
  tracking: CampaignTracking | null;
  recipients_synced_at: string | null;
};
type Line = { id: string; phone: string | null; name: string | null };
type Template = { id: string; name: string; language: string; status: string; body: string; variables: string[] };
type SmtpProfile = { id: string; name: string; from_email: string; active: boolean; verification_status: string | null };

const CHANNEL_LABEL: Record<Channel, string> = { whatsapp: "WhatsApp", email: "Correo", sms: "SMS" };
const STATUS: Record<string, { label: string; tone: string; help: string }> = {
  draft: {
    label: "Borrador",
    tone: "bg-canvas text-muted",
    help: "Creada en Bridge con sus destinatarios; todavía se puede editar.",
  },
  ready: { label: "Lista", tone: "bg-brand-50 text-brand-800", help: "Bridge la validó y está lista para enviar." },
  scheduled: {
    label: "Programada",
    tone: "bg-brand-50 text-brand-800",
    help: "Programada desde Bridge: saldrá en la fecha elegida allí.",
  },
  dispatching: { label: "Preparando", tone: "bg-brand-50 text-brand-800", help: "Bridge está preparando el envío." },
  sending: { label: "Enviando", tone: "bg-amber-50 text-amber-800", help: "Bridge está entregando los mensajes." },
  completed: { label: "Completada", tone: "bg-emerald-50 text-emerald-700", help: "Bridge terminó de enviar." },
  failed: { label: "Falló", tone: "bg-red-50 text-red-700", help: "Bridge no pudo enviarla. Revisa los fallidos." },
  cancelled: { label: "Cancelada", tone: "bg-canvas text-muted", help: "Se cancelaron los envíos pendientes." },
  paused: {
    label: "Pausada",
    tone: "bg-amber-50 text-amber-800",
    help: "Detenida antes de terminar, por ejemplo al agotar el presupuesto de SMS. Al abrirla se ve el motivo.",
  },
};
/** Values the CRM sends with each recipient; the message variables must use these names. */
const ALL_VARIABLES = [
  "nombre",
  "apellido",
  "cuenta",
  "mascota",
  "mascotas",
  "producto_habitual",
  "proxima_recompra",
  "ultima_compra",
];
const PET_VARIABLES = ["mascota", "mascotas"];

/** {{mascota}} and {{mascotas}} only go out when the company has the Mascotas module. */
export function campaignVariables(features: Readonly<Record<string, boolean>>): string[] {
  return features.mascotas === true ? ALL_VARIABLES : ALL_VARIABLES.filter((variable) => !PET_VARIABLES.includes(variable));
}

function useCampaignVariables() {
  const { tenant } = useTenantSession();
  return campaignVariables(tenant.features);
}
const SMS_MAX = 160;
const GSM = /^[\n\r @£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ!"#¤%&'()*+,\-./0-9:;<=>?¡A-ZÄÖÑÜ§¿a-zäöñüà^{}\\[~\]|€]*$/;

type Draft = {
  name: string;
  channel: Channel;
  phone_number_id: string;
  template_id: string;
  template_name: string;
  /** Email: `smtp:<id>` or `mailrelay:<id>` ("" = not chosen). */
  sender: string;
  /** Mailrelay only: the contact group the email goes to. */
  group: MailrelayGroup | null;
  subject: string;
  text: string;
  /** Email only: designed in the visual editor (html) or plain text. */
  format: "plain" | "html";
  html: string;
  /** Data form whose personal link each recipient gets in {{enlace}} ("" = none). */
  form_id: string;
  /** Email/SMS: CRM template the text was copied from ("" = written here). */
  message_template_id: string;
  audience: AudienceFilters;
};
/** A CRM message template (Comunicaciones → Plantillas → Mensajes de recorridos). */
type MessageTemplate = { id: number; name: string; channel: Channel; subject: string | null; body: string; is_active: boolean };
const emptyDraft = (): Draft => ({
  name: "",
  channel: "whatsapp",
  phone_number_id: "",
  template_id: "",
  template_name: "",
  sender: "",
  group: null,
  subject: "",
  text: "",
  format: "html",
  html: "",
  form_id: "",
  message_template_id: "",
  audience: { ...EMPTY_AUDIENCE },
});
const STEPS = ["Canal y nombre", "Contenido", "Población"];

/** Colour of each recipient status reported by Bridge. */
function recipientTone(status: string) {
  if (["delivered", "read", "opened", "clicked", "replied"].includes(status)) return "bg-emerald-50 text-emerald-700";
  if (["failed", "undelivered", "bounced", "rejected"].includes(status)) return "bg-red-50 text-red-700";
  if (["sent", "accepted", "sending"].includes(status)) return "bg-brand-50 text-brand-800";
  return "bg-canvas text-muted";
}

const percent = (rate: number) => `${(rate * 100).toLocaleString("es-CO", { maximumFractionDigits: 1 })} %`;

/**
 * What the campaign achieved: delivery from the statuses Bridge reported, and
 * purchases of recipients against the control group in the days after sending.
 */
function CampaignResults({
  id,
  channel,
  currency,
  synced,
  onShowMetrics,
}: {
  id: number;
  channel: string;
  currency: string | null;
  synced: number;
  onShowMetrics: () => void;
}) {
  const { tenant } = useTenantSession();
  const [days, setDays] = useState("14");
  const [results, setResults] = useState<Results | null>(null);
  const [error, setError] = useState("");

  useEffect(() => {
    let cancelled = false;
    requestApi<{ data: Results }>(`/communications/campaigns/${id}/results?days=${days}`)
      .then((value) => {
        if (!cancelled) {
          setResults(value.data);
          setError("");
        }
      })
      .catch((caught) => !cancelled && setError(errorMessage(caught, "No se pudieron calcular los resultados.")));
    return () => {
      cancelled = true;
    };
  }, [id, days, synced]);

  const money2 = (value: number | null) => (value === null ? "—" : money(String(value), tenant.currency));
  if (error) return <Notice tone="error">{error}</Notice>;
  if (!results) return <p className="text-sm text-muted">Calculando resultados…</p>;
  const { delivery, conversion } = results;
  // Purchases only say something about the campaign against a control group.
  const measurable = conversion !== null && conversion.holdout.accounts > 0;
  // SMTP servers accept the email without confirming that it arrived.
  const unconfirmed = channel === "email" && delivery.delivered === 0;
  // Why an email campaign has no opens to show, instead of a misleading zero.
  const noOpens = results.tracking && delivery.read === 0 ? missingReason(results.tracking, "opens") : null;

  return (
    <div className="space-y-4 rounded-xl border border-line p-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap items-center gap-3">
          <h3 className="font-serif text-lg text-ink">Resultados</h3>
          <button type="button" className="btn-secondary px-3 py-1.5" onClick={onShowMetrics}>
            <BarChart3 className="size-4" aria-hidden="true" />
            Ver métricas y alcance
          </button>
        </div>
        {measurable && (
          <div className="flex items-center gap-2 text-sm">
            <span className="text-muted">Compras en los</span>
            <div className="w-32">
              <Select
                value={days}
                onChange={setDays}
                options={[
                  { value: "7", label: "7 días" },
                  { value: "14", label: "14 días" },
                  { value: "30", label: "30 días" },
                ]}
              />
            </div>
            <span className="text-muted">después del envío</span>
          </div>
        )}
      </div>

      <dl className="grid gap-3 sm:grid-cols-3">
        <div className="rounded-xl bg-canvas/60 p-3">
          <dt className="text-xs text-muted">Entregados</dt>
          <dd className="font-serif text-xl text-ink">{unconfirmed ? "Sin dato" : delivery.delivered.toLocaleString("es-CO")}</dd>
          <dd className="text-xs text-muted">
            {unconfirmed
              ? "Bridge no ha confirmado entregas de estos correos."
              : `de ${delivery.recipients.toLocaleString("es-CO")} destinatarios`}
          </dd>
        </div>
        <div className="rounded-xl bg-canvas/60 p-3">
          <dt className="text-xs text-muted">{channel === "email" ? "Abiertos" : "Leídos"}</dt>
          <dd className="font-serif text-xl text-ink">
            {channel === "sms" ? "—" : noOpens ? "Sin dato" : delivery.read.toLocaleString("es-CO")}
            {channel !== "sms" && !noOpens && delivery.read_rate !== null && (
              <span className="ml-2 text-sm text-muted">
                {percent(delivery.read_rate)} de los {channel === "email" ? "correos medidos" : "entregados"}
              </span>
            )}
          </dd>
          <dd className="text-xs text-muted">
            {channel === "sms"
              ? "Los SMS no tienen confirmación de lectura."
              : channel === "email"
                ? (noOpens ?? "Estimado: incluye aperturas automáticas de algunos buzones.")
                : "Mínimo real: WhatsApp solo avisa si la persona tiene activadas las confirmaciones de lectura."}
          </dd>
        </div>
        <div className="rounded-xl bg-canvas/60 p-3">
          <dt className="text-xs text-muted">Fallidos</dt>
          <dd className="font-serif text-xl text-ink">{delivery.failed.toLocaleString("es-CO")}</dd>
        </div>
      </dl>

      <div className="flex flex-wrap gap-2 text-xs">
        {delivery.by_status.map((item) => (
          <span key={item.status} className={`badge ${recipientTone(item.status)}`}>
            {item.label}: {item.total.toLocaleString("es-CO")}
          </span>
        ))}
        <span className="text-muted">· Costo cobrado {money(String(delivery.charged_cost), currency)}</span>
      </div>

      {conversion && !measurable && (
        <Notice>
          Esta campaña no tiene grupo de control, así que no se puede medir cuánto vendió gracias a ella: cualquier compra
          posterior podría haber ocurrido igual. Para medir el efecto, crea la campaña con un grupo de control (por ejemplo 10 %)
          en el paso Población.
        </Notice>
      )}

      {conversion && measurable && (
        <>
          <dl className="grid gap-3 sm:grid-cols-2">
            <div className="rounded-xl bg-canvas/60 p-3">
              <dt className="text-xs text-muted">Efecto en la compra</dt>
              <dd className="font-serif text-xl text-ink">
                {`${(conversion.lift_points ?? 0) > 0 ? "+" : ""}${(conversion.lift_points ?? 0).toLocaleString("es-CO")} puntos`}
              </dd>
              <dd className="text-xs text-muted">
                Compró el {percent(conversion.recipients.rate)} de quienes la recibieron frente al{" "}
                {percent(conversion.holdout.rate)} del grupo de control.
              </dd>
            </div>
            <div className="rounded-xl bg-canvas/60 p-3">
              <dt className="text-xs text-muted">Venta adicional estimada</dt>
              <dd className="font-serif text-xl text-ink">{money2(conversion.incremental_revenue)}</dd>
              <dd className="text-xs text-muted">Lo que se vendió de más frente a lo que habría pasado sin la campaña.</dd>
            </div>
          </dl>
          {(conversion.holdout.accounts < 30 || conversion.recipients.accounts < 30) && (
            <Notice>
              Los grupos son pequeños ({conversion.recipients.accounts.toLocaleString("es-CO")} y{" "}
              {conversion.holdout.accounts.toLocaleString("es-CO")} cuentas): la diferencia puede deberse al azar. Tómala como una
              señal, no como una cifra exacta.
            </Notice>
          )}
          <details className="text-sm">
            <summary className="cursor-pointer text-brand-700">Ver el detalle por grupo</summary>
            <table className="table mt-2">
              <thead>
                <tr>
                  <th>Grupo</th>
                  <th className="text-right">Cuentas</th>
                  <th className="text-right">Compraron</th>
                  <th className="text-right">Conversión</th>
                  <th className="text-right">Pedidos</th>
                  <th className="text-right">Ventas</th>
                </tr>
              </thead>
              <tbody>
                {(
                  [
                    ["Recibieron la campaña", conversion.recipients],
                    ["Grupo de control", conversion.holdout],
                  ] as const
                ).map(([label, group]) => (
                  <tr key={label}>
                    <td>{label}</td>
                    <td className="text-right">{group.accounts.toLocaleString("es-CO")}</td>
                    <td className="text-right">{group.buyers.toLocaleString("es-CO")}</td>
                    <td className="text-right">{percent(group.rate)}</td>
                    <td className="text-right">{group.orders.toLocaleString("es-CO")}</td>
                    <td className="text-right">{money2(group.revenue)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </details>
          <p className="text-xs text-muted">
            Cuentan los pedidos completados de cada grupo desde el envío hasta el {formatDateTime(conversion.until, tenant)}
            {conversion.complete ? "" : " (la ventana sigue abierta: las cifras pueden cambiar)"}. Las compras no llevan marca de
            campaña: el efecto sale de comparar con el grupo de control, que no recibió nada. Si una cuenta estuvo en otra campaña
            en las mismas fechas, sus compras cuentan en ambas.
          </p>
        </>
      )}
      {results.recipients_synced_at && (
        <p className="text-xs text-muted">
          Estados por destinatario leídos de Bridge: {formatDateTime(results.recipients_synced_at, tenant)}
        </p>
      )}
    </div>
  );
}

function StatusBadge({ status }: { status: string }) {
  const item = STATUS[status] ?? { label: status, tone: "bg-canvas text-muted" };
  return <span className={`badge ${item.tone}`}>{item.label}</span>;
}

function money(value: string | null, currency: string | null) {
  if (value === null) return "—";
  const amount = Number(value);
  return `${amount.toLocaleString("es-CO", { maximumFractionDigits: 2 })} ${currency ?? ""}`.trim();
}

/**
 * Campaigns sent through Bridge: list with filters, a three-step wizard (channel,
 * content, audience) that saves a draft in Bridge with its recipients, and the
 * campaign detail with the preview cost, recipients and the send, cancel and
 * resume actions. Sending asks to type the campaign name.
 */
export function CampaignsTab({ canManage }: { canManage: boolean }) {
  const { tenant } = useTenantSession();
  const [campaigns, setCampaigns] = useState<Campaign[] | null>(null);
  const [meta, setMeta] = useState<{ page: number; last_page: number; total: number } | null>(null);
  const [filters, setFilters] = useState({ channel: "", status: "", search: "" });
  const [loading, setLoading] = useState(false);
  const [loadError, setLoadError] = useState("");
  const request = useRef(0);
  const [wizard, setWizard] = useState<{ campaign: Campaign | null } | null>(null);
  const [reloadDetail, setReloadDetail] = useState(0);
  const params = useSearchParams();
  const pathname = usePathname();
  const router = useRouter();
  /**
   * ?campana=ID opens the campaign on its own screen (like an account's record);
   * the browser's back button, or "Volver a campañas", returns to the list. The
   * link from an account's timeline uses the same address.
   */
  const detail = Number(params.get("campana")) || null;
  const openDetail = (id: number) => router.push(`${pathname}?tab=campanas&campana=${id}`, { scroll: false });
  const closeDetail = () => router.push(`${pathname}?tab=campanas`, { scroll: false });

  const load = useCallback(
    async (page = 1) => {
      const current = ++request.current;
      setLoading(true);
      try {
        const query = new URLSearchParams({ page: String(page) });
        Object.entries(filters).forEach(([key, value]) => value && query.set(key, value));
        const result = await requestApi<{ data: Campaign[]; meta: { current_page: number; last_page: number; total: number } }>(
          `/communications/campaigns?${query}`,
        );
        if (current !== request.current) return;
        setCampaigns(result.data);
        setMeta({ page: result.meta.current_page, last_page: result.meta.last_page, total: result.meta.total });
        setLoadError("");
      } catch (caught) {
        if (current === request.current) setLoadError(errorMessage(caught, "No se pudieron cargar las campañas."));
      } finally {
        if (current === request.current) setLoading(false);
      }
    },
    [filters],
  );

  useEffect(() => {
    const timer = setTimeout(() => void load(1), 250);
    return () => clearTimeout(timer);
  }, [load]);

  const wizardModal = wizard && (
    <CampaignWizard
      campaign={wizard.campaign}
      onClose={() => setWizard(null)}
      onSaved={(saved) => {
        setWizard(null);
        void load(meta?.page ?? 1);
        if (saved.id === detail) setReloadDetail((value) => value + 1);
        else openDetail(saved.id);
      }}
    />
  );

  if (detail !== null) {
    return (
      <>
        <CampaignDetail
          key={`${detail}-${reloadDetail}`}
          id={detail}
          canManage={canManage}
          onBack={closeDetail}
          onEdit={(campaign) => setWizard({ campaign })}
          onChanged={() => void load(meta?.page ?? 1)}
        />
        {wizardModal}
      </>
    );
  }

  return (
    <>
      <Panel
        title="Campañas"
        description="Envíos masivos por WhatsApp, correo o SMS a través de Bridge. Abre una campaña para ver su seguimiento y sus métricas."
        className="relative"
        bodyClassName=""
        actions={
          canManage && (
            <button type="button" className="btn-primary" onClick={() => setWizard({ campaign: null })}>
              <Plus className="size-4" aria-hidden="true" />
              Nueva campaña
            </button>
          )
        }
      >
        <div className="grid gap-3 border-b border-line px-6 py-4 sm:grid-cols-3">
          <input
            className="input"
            placeholder="Buscar por nombre…"
            aria-label="Buscar campaña"
            value={filters.search}
            onChange={(event) => setFilters({ ...filters, search: event.target.value })}
          />
          <Select
            aria-label="Canal"
            options={[
              { value: "", label: "Todos los canales" },
              ...Object.entries(CHANNEL_LABEL).map(([value, label]) => ({ value, label })),
            ]}
            value={filters.channel}
            onChange={(channel) => setFilters({ ...filters, channel })}
          />
          <Select
            aria-label="Estado"
            options={[
              { value: "", label: "Todos los estados" },
              ...Object.entries(STATUS).map(([value, item]) => ({ value, label: item.label })),
            ]}
            value={filters.status}
            onChange={(status) => setFilters({ ...filters, status })}
          />
        </div>
        <FullScreenLoader show={campaigns === null && !loadError} label="Consultando campañas en Bridge…" />
        <LoadingOverlay show={loading && campaigns !== null} />
        {loadError && (
          <div className="px-6 pt-4">
            <Notice tone="error">{loadError}</Notice>
          </div>
        )}
        {campaigns !== null && campaigns.length === 0 ? (
          <div className="p-6">
            <EmptyState icon={<Megaphone className="size-5" />} title="Todavía no hay campañas">
              Crea una campaña: eliges el canal y el mensaje, armas la población con filtros y Bridge se encarga del envío.
            </EmptyState>
          </div>
        ) : (
          <div className="table-scroll-capped">
            <table className="table">
              <thead>
                <tr>
                  <th>Campaña</th>
                  <th>Canal</th>
                  <th>Estado</th>
                  <th className="text-right">Destinatarios</th>
                  <th className="text-right">Enviados</th>
                  <th className="text-right">Fallidos</th>
                  <th>Costo estimado</th>
                  <th>Creada</th>
                </tr>
              </thead>
              <tbody>
                {campaigns?.map((campaign) => (
                  <tr key={campaign.id} className="cursor-pointer hover:bg-canvas/60" onClick={() => openDetail(campaign.id)}>
                    <td className="font-medium text-ink">{campaign.name}</td>
                    <td>{CHANNEL_LABEL[campaign.channel]}</td>
                    <td>
                      <StatusBadge status={campaign.status} />
                    </td>
                    <td className="text-right">{campaign.recipient_count.toLocaleString("es-CO")}</td>
                    <td className="text-right">{campaign.sent_count.toLocaleString("es-CO")}</td>
                    <td className="text-right">{campaign.failed_count.toLocaleString("es-CO")}</td>
                    <td>{money(campaign.estimated_cost, campaign.currency)}</td>
                    <td className="whitespace-nowrap">
                      {campaign.created_at ? formatDateTime(campaign.created_at, tenant) : "—"}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {meta && (
          <Pager
            page={meta.page}
            lastPage={meta.last_page}
            total={meta.total}
            noun="campañas"
            loading={loading}
            onPage={(page) => void load(page)}
          />
        )}
        <dl className="grid gap-2 border-t border-line px-6 py-4 text-xs text-muted sm:grid-cols-2 lg:grid-cols-4">
          {Object.entries(STATUS).map(([key, item]) => (
            <div key={key}>
              <dt className={`inline-block rounded-full px-2 py-0.5 font-medium ${item.tone}`}>{item.label}</dt>
              <dd className="mt-1">{item.help}</dd>
            </div>
          ))}
        </dl>
      </Panel>

      {wizardModal}
    </>
  );
}

/**
 * The visual editor of an email campaign, Bridge's cleaned-up preview of it and
 * the optional plain-text version for mail clients that do not show HTML.
 */
function EmailDesign({
  draft,
  variables,
  update,
}: {
  draft: Draft;
  variables: string[];
  update: (patch: Partial<Draft>) => void;
}) {
  const mailrelay = parseSender(draft.sender)?.provider === "mailrelay";
  const [preview, setPreview] = useState<{
    html: string;
    images: EmailImage[];
    skipped_images: number;
    problems: string[];
  } | null>(null);
  const checking = useAction();

  const check = () =>
    checking.run(
      async () => {
        const result = await requestApi<{
          data: { html: string; images: EmailImage[]; skipped_images: number; problems: string[] };
        }>("/communications/campaigns/email-content", { method: "POST", body: JSON.stringify({ html: draft.html, mailrelay }) });
        setPreview(result.data);
      },
      { fallback: "Bridge no pudo revisar el diseño." },
    );

  return (
    <div className="space-y-3">
      <EmailEditor
        value={draft.html}
        variables={variables}
        onChange={(html) => {
          update({ html });
          setPreview(null);
        }}
      />
      <div className="flex flex-wrap items-center gap-3">
        <ActionButton
          type="button"
          className="btn-secondary"
          pending={checking.pending}
          disabled={draft.html.trim() === ""}
          onClick={() => void check()}
        >
          Ver cómo queda en Bridge
        </ActionButton>
        <span className="text-xs text-muted">
          Bridge limpia el diseño (estilos y etiquetas que los correos no admiten) antes de enviarlo. Revísalo aquí.
        </span>
      </div>
      {preview && (
        <div className="space-y-2">
          {preview.skipped_images > 0 && (
            <Notice tone="error">Bridge descartó {preview.skipped_images} imagen(es) que no puede enviar.</Notice>
          )}
          {preview.problems.map((problem) => (
            <Notice key={problem} tone="error">
              {problem}
            </Notice>
          ))}
          <EmailFrame html={preview.html} images={preview.images} />
        </div>
      )}
      <label className="field">
        Versión en texto plano (opcional)
        <textarea
          className="input min-h-20"
          maxLength={30000}
          value={draft.text}
          placeholder="Para los programas de correo que no muestran diseño. Si la dejas vacía, Bridge la genera."
          onChange={(event) => update({ text: event.target.value })}
        />
      </label>
    </div>
  );
}

function CampaignWizard({
  campaign,
  onClose,
  onSaved,
}: {
  campaign: Campaign | null;
  onClose: () => void;
  onSaved: (campaign: Campaign) => void;
}) {
  const baseVariables = useCampaignVariables();
  const [step, setStep] = useState(0);
  const [draft, setDraft] = useState<Draft>(() =>
    campaign
      ? {
          name: campaign.name,
          channel: campaign.channel,
          phone_number_id: campaign.phone_number_id ?? "",
          template_id: campaign.template_id ?? "",
          template_name: campaign.template_name ?? "",
          sender: campaign.email_provider_profile_id
            ? senderValue("mailrelay", campaign.email_provider_profile_id)
            : campaign.smtp_profile_id
              ? senderValue("smtp", campaign.smtp_profile_id)
              : "",
          group: campaign.email_audience_id
            ? { id: campaign.email_audience_id, name: campaign.email_audience_name ?? `Grupo ${campaign.email_audience_id}` }
            : null,
          subject: campaign.subject ?? "",
          text: campaign.text ?? "",
          format: campaign.text_format === "html" ? "html" : "plain",
          html: campaign.html ?? "",
          form_id: campaign.form_id ? String(campaign.form_id) : "",
          message_template_id: campaign.message_template_id ? String(campaign.message_template_id) : "",
          audience: { ...EMPTY_AUDIENCE, ...(campaign.audience ?? {}), channel: campaign.channel },
        }
      : emptyDraft(),
  );
  const mailrelayAccount = draft.channel === "email" && parseSender(draft.sender)?.provider === "mailrelay" ? draft.sender : "";
  const mailrelay = mailrelayAccount !== "";
  // {{enlace}} exists only when the campaign carries a data form; Mailrelay knows only its own two.
  const VARIABLES = mailrelay ? MAILRELAY_VARIABLES : draft.form_id ? [...baseVariables, "enlace"] : baseVariables;
  const [forms, setForms] = useState<{ id: number; name: string }[] | null>(null);
  const [lines, setLines] = useState<Line[]>([]);
  const [loadedTemplates, setLoadedTemplates] = useState<{ line: string; items: Template[] } | null>(null);
  const [profiles, setProfiles] = useState<SmtpProfile[]>([]);
  const [accounts, setAccounts] = useState<SenderProfile[]>([]);
  /** Groups of the chosen Mailrelay account; `error` when they could not be read. */
  const [groups, setGroups] = useState<{ sender: string; items: MailrelayGroup[]; error: string } | null>(null);
  const [messageTemplates, setMessageTemplates] = useState<MessageTemplate[]>([]);
  const [catalog, setCatalog] = useState<CatalogVariable[]>([]);
  const [saved, setSaved] = useState<{ template: string; variables: Record<string, string> } | null>(null);
  const [chosenColumns, setChosenColumns] = useState<Record<string, string>>({});
  const [sourceError, setSourceError] = useState("");
  const saving = useAction();
  const textRef = useRef<HTMLTextAreaElement>(null);
  const update = (patch: Partial<Draft>) => setDraft((previous) => ({ ...previous, ...patch }));

  useEffect(() => {
    requestApi<{ data: { id: number; name: string }[] }>("/data-forms?active=1&per_page=100")
      .then((result) => setForms(result.data))
      .catch(() => setForms([]));
    // The shared template library; without it the text is simply written here.
    Promise.all([
      requestApi<{ data: MessageTemplate[] }>("/communications/templates"),
      requestApi<{ data: CatalogVariable[] }>("/communications/variables"),
    ])
      .then(([templateList, variableList]) => {
        setMessageTemplates(templateList.data);
        setCatalog(variableList.data);
      })
      .catch(() => setMessageTemplates([]));
  }, []);

  useEffect(() => {
    if (draft.channel === "whatsapp") {
      requestApi<{ data: Line[] }>("/communications/bridge/numbers")
        .then((result) => setLines(result.data))
        .catch((caught) => setSourceError(errorMessage(caught, "No se pudieron cargar las líneas de WhatsApp.")));
    }
    if (draft.channel === "email") {
      const read = <T,>(path: string) => requestApi<{ data: T }>(`/communications/bridge/${path}`).then(({ data }) => data);
      void Promise.allSettled([
        read<SmtpProfile[]>("smtp-profiles"),
        read<SenderProfile[]>("email-profiles"),
        read<EmailChannel>("email-channel"),
      ]).then(([smtp, relay, preferred]) => {
        const senders = {
          smtp: smtp.status === "fulfilled" ? smtp.value : [],
          mailrelay: relay.status === "fulfilled" ? usableSenders("mailrelay", relay.value) : [],
        };
        setProfiles(senders.smtp);
        setAccounts(senders.mailrelay);
        const channel = preferred.status === "fulfilled" ? preferred.value : null;
        // The Bridge key may have no access to Mailrelay: it only matters to who uses it.
        const failed =
          smtp.status === "rejected" ? smtp : channel?.provider === "mailrelay" && relay.status === "rejected" ? relay : null;
        if (failed) setSourceError(errorMessage(failed.reason, "No se pudieron cargar los remitentes."));
        // A new campaign starts with the company's preferred channel and its default sender.
        if (!channel?.profile_id || !senders[channel.provider].some((item) => item.active && item.id === channel.profile_id))
          return;
        const sender = senderValue(channel.provider, channel.profile_id);
        setDraft((previous) => (previous.sender ? previous : { ...previous, sender }));
      });
    }
  }, [draft.channel]);

  useEffect(() => {
    const account = parseSender(mailrelayAccount);
    if (!account) return;
    let cancelled = false;
    void (async () => {
      const items: MailrelayGroup[] = [];
      let error = "";
      try {
        // Bridge gives the groups by pages; the limit only guards against a list that never ends.
        for (let page: number | null = 1, read = 0; page !== null && read < 20; read++) {
          const result: { data: MailrelayGroup[]; meta: { next_page: number | null } } = await requestApi(
            `/communications/bridge/email-profiles/${account.id}/audiences?page=${page}`,
          );
          items.push(...result.data);
          page = result.meta.next_page;
        }
      } catch (caught) {
        error = errorMessage(caught, "No se pudieron cargar los grupos de Mailrelay.");
      }
      if (!cancelled) setGroups({ sender: mailrelayAccount, items, error });
    })();
    return () => {
      cancelled = true;
    };
  }, [mailrelayAccount]);

  useEffect(() => {
    if (draft.channel !== "whatsapp" || !draft.phone_number_id) return;
    const line = draft.phone_number_id;
    requestApi<{ data: Template[] }>(`/communications/bridge/templates?phone_number_id=${line}&status=APPROVED`)
      .then((result) => setLoadedTemplates({ line, items: result.data }))
      .catch((caught) => setSourceError(errorMessage(caught, "No se pudieron cargar las plantillas.")));
  }, [draft.channel, draft.phone_number_id]);

  useEffect(() => {
    if (draft.channel !== "whatsapp" || !draft.template_id) return;
    const id = draft.template_id;
    requestApi<{ data: { variables: Record<string, string> } }>(`/communications/bridge/templates/${id}/variables`)
      .then((result) => setSaved({ template: id, variables: result.data.variables }))
      .catch(() => setSaved({ template: id, variables: {} }));
  }, [draft.channel, draft.template_id]);

  // Templates of the chosen line; null while they load.
  const templates = loadedTemplates?.line === draft.phone_number_id ? loadedTemplates.items : null;
  const template = templates?.find((item) => item.id === draft.template_id) ?? null;
  // Columns of the catalog variables ({{ contact.first_name }} → nombre) and back.
  const columnOf = (key: string | undefined) => {
    const alias = catalog.find((item) => item.key === key)?.alias;
    return alias && VARIABLES.includes(alias) ? alias : undefined;
  };
  const savedFor = saved?.template === draft.template_id ? saved.variables : {};
  // A Meta variable named otherwise ({{producto}}) is filled from the column of the CRM variable saved for the template.
  const columnFor = (variable: string) => chosenColumns[variable] || columnOf(savedFor[variable]);
  const otherVariables = (template?.variables ?? []).filter((variable) => !VARIABLES.includes(variable));
  const unknownVariables = otherVariables.filter((variable) => !columnFor(variable));
  const visual = draft.channel === "email" && draft.format === "html";
  const textVariables = Array.from(
    `${draft.text} ${draft.channel === "email" ? draft.subject : ""} ${visual ? draft.html : ""}`.matchAll(
      /{{\s*([a-z0-9_.]+)\s*}}/g,
    ),
  ).map((match) => match[1]);
  const size = emailSize(draft.html);
  const htmlFits =
    size.markup <= EMAIL_LIMITS.markup &&
    size.images <= EMAIL_LIMITS.images &&
    size.imageBytes <= EMAIL_LIMITS.total &&
    size.largest <= EMAIL_LIMITS.image;
  const unknownText = textVariables.filter((variable) => !VARIABLES.includes(variable));
  const unicode = draft.channel === "sms" && !GSM.test(draft.text);

  const loadedGroups = groups?.sender === draft.sender ? groups : null;
  const groupsError = loadedGroups?.error ?? "";
  // The saved group stays in the list even if it could not be read again.
  const groupOptions = [
    ...(draft.group && !loadedGroups?.items.some((item) => item.id === draft.group?.id) ? [draft.group] : []),
    ...(loadedGroups?.items ?? []),
  ];

  const stepValid = [
    draft.name.trim() !== "",
    draft.channel === "whatsapp"
      ? draft.phone_number_id !== "" && draft.template_id !== "" && unknownVariables.length === 0
      : (visual ? draft.html.trim() !== "" && htmlFits : draft.text.trim() !== "") &&
        unknownText.length === 0 &&
        (draft.channel !== "email" || (draft.sender !== "" && draft.subject.trim() !== "")) &&
        (!mailrelay || (draft.group !== null && draft.form_id === "")) &&
        (draft.channel !== "sms" || draft.text.length <= SMS_MAX),
    true,
  ];

  const insertVariable = (variable: string) => {
    const area = textRef.current;
    const token = `{{${variable}}}`;
    if (!area) return update({ text: draft.text + token });
    const start = area.selectionStart ?? draft.text.length;
    const end = area.selectionEnd ?? start;
    update({ text: draft.text.slice(0, start) + token + draft.text.slice(end) });
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (step < STEPS.length - 1) {
      setStep(step + 1);
      return;
    }
    const body = {
      name: draft.name,
      channel: draft.channel,
      ...(draft.channel === "whatsapp"
        ? { phone_number_id: draft.phone_number_id, template_id: draft.template_id, template_name: draft.template_name || null }
        : visual
          ? { text_format: "html", html: draft.html, text: draft.text.trim() || null }
          : { text: draft.text }),
      ...(draft.channel === "email" ? { ...senderFields(draft.sender, draft.group), subject: draft.subject } : {}),
      form_id: draft.form_id ? Number(draft.form_id) : null,
      ...(draft.channel === "whatsapp"
        ? {}
        : { message_template_id: draft.message_template_id ? Number(draft.message_template_id) : null }),
      audience: { ...draft.audience, channel: undefined },
    };
    await saving.run(
      async () => {
        // Columns chosen here are saved for the template, for the next campaigns and journeys.
        const picked = Object.entries(chosenColumns).filter(([name]) => template?.variables.includes(name));
        if (draft.channel === "whatsapp" && template && picked.length > 0) {
          const keyOf = (column: string) => catalog.find((item) => item.alias === column)?.key ?? column;
          await requestApi(`/communications/bridge/templates/${template.id}/variables`, {
            method: "PUT",
            body: JSON.stringify({
              phone_number_id: draft.phone_number_id,
              template_name: template.name,
              language: template.language,
              variables: Object.fromEntries(picked.map(([name, column]) => [name, keyOf(column)])),
            }),
          });
        }
        const result = await requestApi<{ data: Campaign }>(
          campaign ? `/communications/campaigns/${campaign.id}` : "/communications/campaigns",
          { method: campaign ? "PUT" : "POST", body: JSON.stringify(body) },
        );
        toast.success(campaign ? "Campaña actualizada en Bridge." : "Campaña creada en Bridge como borrador.");
        onSaved(result.data);
      },
      { fallback: "No se pudo guardar la campaña." },
    );
  };

  return (
    <Modal
      open
      size="full"
      fill={step === 2}
      busy={saving.pending}
      onClose={onClose}
      title={campaign ? "Editar campaña" : "Nueva campaña"}
      description="Se guarda como borrador en Bridge con sus destinatarios. El envío se confirma después."
    >
      <ol className="mb-5 flex shrink-0 flex-wrap gap-2 text-sm">
        {STEPS.map((label, index) => (
          <li key={label}>
            <button
              type="button"
              disabled={index > step && !stepValid.slice(0, index).every(Boolean)}
              onClick={() => setStep(index)}
              className={`rounded-full px-3 py-1 ${index === step ? "bg-brand-600 text-white" : "bg-canvas text-muted"}`}
            >
              {index + 1}. {label}
            </button>
          </li>
        ))}
      </ol>
      <form
        onSubmit={(event) => void submit(event)}
        className={`space-y-4 ${step === 2 ? "xl:flex xl:min-h-0 xl:flex-1 xl:flex-col" : ""}`}
      >
        {sourceError && <Notice tone="error">{sourceError}</Notice>}
        {step === 0 && (
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="field">
              Nombre de la campaña
              <input
                className="input"
                required
                maxLength={160}
                placeholder="Ej. Recompra de alimento diciembre"
                value={draft.name}
                onChange={(event) => update({ name: event.target.value })}
              />
            </label>
            <label className="field">
              Canal
              <Select
                aria-label="Canal"
                disabled={campaign !== null}
                options={Object.entries(CHANNEL_LABEL).map(([value, label]) => ({ value, label }))}
                value={draft.channel}
                onChange={(channel) =>
                  update({ channel: channel as Channel, audience: { ...draft.audience, channel: channel as Channel } })
                }
              />
            </label>
            <label className="field sm:col-span-2">
              Formulario para completar datos (opcional)
              <Select
                aria-label="Formulario"
                loading={forms === null}
                options={[
                  { value: "", label: "Sin formulario" },
                  ...(forms ?? []).map((form) => ({ value: String(form.id), label: form.name })),
                ]}
                value={draft.form_id}
                onChange={(form_id) => update({ form_id })}
              />
              <span className="text-xs text-muted">
                Cada destinatario recibe su propio enlace en la variable {"{{enlace}}"}: lo que responda se guarda en su cuenta,
                sin tener que identificarlo a mano. En WhatsApp, usa una plantilla con la variable enlace. Los formularios se
                crean en el menú Formularios.
              </span>
            </label>
          </div>
        )}

        {step === 1 && draft.channel === "whatsapp" && (
          <div className="space-y-4">
            <div className="grid gap-4 sm:grid-cols-2">
              <label className="field">
                Línea de WhatsApp
                <Select
                  aria-label="Línea"
                  options={lines.map((line) => ({ value: line.id, label: `${line.name ?? "Línea"} · ${line.phone ?? line.id}` }))}
                  value={draft.phone_number_id}
                  placeholder="Elige la línea"
                  onChange={(phone_number_id) => update({ phone_number_id, template_id: "", template_name: "" })}
                />
              </label>
              <label className="field">
                Plantilla aprobada
                <Select
                  aria-label="Plantilla"
                  disabled={!draft.phone_number_id}
                  loading={draft.phone_number_id !== "" && templates === null}
                  options={(templates ?? []).map((item) => ({ value: item.id, label: item.name }))}
                  value={draft.template_id}
                  placeholder={draft.phone_number_id ? "Elige la plantilla" : "Primero elige la línea"}
                  onChange={(template_id) =>
                    update({ template_id, template_name: templates?.find((item) => item.id === template_id)?.name ?? "" })
                  }
                />
              </label>
            </div>
            {template && (
              <div className="rounded-xl border border-line bg-canvas/60 p-4 text-sm whitespace-pre-wrap text-ink">
                {template.body}
              </div>
            )}
            {otherVariables.length > 0 && (
              <div className="grid gap-3 sm:grid-cols-2">
                {otherVariables.map((variable) => (
                  <label key={variable} className="field">
                    Variable {`{{${variable}}}`}
                    <Select
                      aria-label={`Dato para ${variable}`}
                      options={VARIABLES.filter((column) => column !== "enlace").map((column) => ({
                        value: column,
                        label: `{{${column}}}`,
                      }))}
                      value={columnFor(variable) ?? ""}
                      placeholder="Elige el dato del cliente"
                      onChange={(column) => setChosenColumns((previous) => ({ ...previous, [variable]: column }))}
                    />
                  </label>
                ))}
                <p className="text-xs text-muted sm:col-span-2">
                  Se guarda para esta plantilla: los recorridos y las próximas campañas que la usen la llenan igual.
                </p>
              </div>
            )}
            {unknownVariables.length > 0 && (
              <Notice tone="error">
                Elige qué dato del cliente llena {unknownVariables.join(", ")}. Las variables con estos nombres se llenan solas:{" "}
                {VARIABLES.join(", ")}.
              </Notice>
            )}
            {templates !== null && templates.length === 0 && (
              <Notice>Esta línea no tiene plantillas aprobadas. Créalas en Plantillas → WhatsApp aprobadas (Meta).</Notice>
            )}
          </div>
        )}

        {step === 1 && draft.channel !== "whatsapp" && (
          <div className="space-y-4">
            <div className="field">
              Usar plantilla
              <Select
                aria-label="Usar plantilla"
                options={[
                  { value: "", label: "Escribir el mensaje aquí" },
                  ...messageTemplates
                    .filter((item) => item.is_active && item.channel === draft.channel)
                    .map((item) => ({ value: String(item.id), label: item.name })),
                ]}
                value={draft.message_template_id}
                onChange={(value) => {
                  const chosen = messageTemplates.find((item) => String(item.id) === value);
                  if (!chosen) return update({ message_template_id: "" });
                  update({
                    message_template_id: value,
                    text: toCampaignVariables(chosen.body, catalog),
                    // CRM templates are plain text: an email starts in plain text and can be redesigned.
                    ...(draft.channel === "email"
                      ? { format: "plain", subject: toCampaignVariables(chosen.subject ?? "", catalog) }
                      : {}),
                  });
                }}
              />
              <span className="text-xs text-muted">
                Copia el texto de una plantilla de Plantillas → Mensajes de recorridos. Lo puedes ajustar solo para esta campaña.
              </span>
            </div>
            {draft.channel === "email" && (
              <div className="grid gap-4 sm:grid-cols-2">
                <label className="field">
                  Remitente
                  <Select
                    aria-label="Remitente"
                    options={[
                      ...profiles
                        .filter((profile) => profile.active)
                        .map((profile) => ({
                          value: senderValue("smtp", profile.id),
                          label: `${profile.name} · ${profile.from_email} · SMTP${profile.verification_status === "verified" ? "" : " (sin verificar)"}`,
                        })),
                      ...accounts.map((account) => ({
                        value: senderValue("mailrelay", account.id),
                        label: `${account.name} · ${account.from_email} · Mailrelay`,
                      })),
                    ]}
                    value={draft.sender}
                    placeholder="Elige el remitente"
                    onChange={(sender) => update({ sender, group: null })}
                  />
                </label>
                <label className="field">
                  Asunto
                  <input
                    className="input"
                    maxLength={255}
                    value={draft.subject}
                    onChange={(event) => update({ subject: event.target.value })}
                  />
                </label>
              </div>
            )}
            {mailrelay && (
              <div className="grid gap-4 sm:grid-cols-2">
                <label className="field">
                  Grupo de Mailrelay
                  <Select
                    aria-label="Grupo de Mailrelay"
                    loading={groups?.sender !== draft.sender}
                    options={groupOptions.map((group) => ({ value: String(group.id), label: group.name }))}
                    value={draft.group ? String(draft.group.id) : ""}
                    placeholder="Elige el grupo"
                    onChange={(value) => update({ group: groupOptions.find((group) => String(group.id) === value) ?? null })}
                  />
                  <span className="text-xs text-muted">
                    Solo reciben el correo las personas de la población que ya estén activas en este grupo. Al guardar verás
                    cuántas entran y cuántas quedan por fuera.
                  </span>
                </label>
                <div className="space-y-3">
                  {groupsError && <Notice tone="error">{groupsError}</Notice>}
                  {draft.form_id !== "" && (
                    <Notice tone="error">
                      Mailrelay no admite enlaces personales a formularios. Quita el formulario en el paso 1 o elige un remitente
                      SMTP.
                    </Notice>
                  )}
                </div>
              </div>
            )}
            {draft.channel === "email" && (
              <div className="flex flex-wrap items-center gap-2 text-sm">
                <span className="text-muted">Formato:</span>
                {(
                  [
                    ["html", "Diseño visual"],
                    ["plain", "Texto plano"],
                  ] as const
                ).map(([format, label]) => (
                  <button
                    key={format}
                    type="button"
                    className={`rounded-lg border px-3 py-1.5 ${draft.format === format ? "border-brand-600 bg-brand-50 text-brand-800" : "border-line text-ink"}`}
                    onClick={() => update({ format })}
                  >
                    {label}
                  </button>
                ))}
                <span className="text-xs text-muted">El asunto también admite variables, por ejemplo {"{{nombre}}"}.</span>
              </div>
            )}
            {unknownText.length > 0 && (
              <Notice tone="error">
                {mailrelay
                  ? `Mailrelay solo admite nombre y correo. Quita ${[...new Set(unknownText)].join(", ")} o elige un remitente SMTP.`
                  : `Variables desconocidas: ${unknownText.join(", ")}.`}
              </Notice>
            )}
            {visual ? (
              <EmailDesign draft={draft} variables={VARIABLES} update={update} />
            ) : (
              <>
                <label className="field">
                  {draft.channel === "email" ? "Texto del correo (texto plano)" : "Texto del SMS"}
                  <textarea
                    ref={textRef}
                    className="input min-h-36"
                    maxLength={draft.channel === "sms" ? SMS_MAX : 30000}
                    value={draft.text}
                    onChange={(event) => update({ text: event.target.value })}
                  />
                  {draft.channel === "sms" && (
                    <span className={`text-xs ${draft.text.length > SMS_MAX ? "text-red-700" : "text-muted"}`}>
                      {draft.text.length} / {SMS_MAX} caracteres
                      {unicode &&
                        " · Tiene tildes, ñ u otros símbolos especiales: el operador puede cobrar más de un SMS (70 caracteres por mensaje)."}
                    </span>
                  )}
                </label>
                <div className="flex flex-wrap items-center gap-2 text-xs text-muted">
                  Variables:
                  {VARIABLES.map((variable) => (
                    <button
                      key={variable}
                      type="button"
                      className="badge bg-brand-50 text-brand-800"
                      onClick={() => insertVariable(variable)}
                    >
                      {`{{${variable}}}`}
                    </button>
                  ))}
                </div>
              </>
            )}
            {draft.channel === "sms" && (
              <p className="text-xs text-muted">
                Las variables se reemplazan por el dato de cada cliente, así que el mensaje final puede ser más largo que este
                texto.
              </p>
            )}
          </div>
        )}

        {step === 2 && (
          <AudienceBuilder
            canManage={false}
            lockChannel
            fill
            value={draft.audience}
            onChange={(audience) => update({ audience })}
          />
        )}

        <ModalActions error={saving.error?.message}>
          <button
            type="button"
            className="btn-secondary"
            disabled={saving.pending}
            onClick={step === 0 ? onClose : () => setStep(step - 1)}
          >
            {step === 0 ? "Cancelar" : "Atrás"}
          </button>
          <ActionButton type="submit" pending={saving.pending} pendingLabel="Guardando en Bridge…" disabled={!stepValid[step]}>
            {step < STEPS.length - 1 ? "Siguiente" : campaign ? "Guardar cambios" : "Crear borrador"}
          </ActionButton>
        </ModalActions>
      </form>
    </Modal>
  );
}

function CampaignDetail({
  id,
  canManage,
  onBack,
  onEdit,
  onChanged,
}: {
  id: number;
  canManage: boolean;
  onBack: () => void;
  onEdit: (campaign: Campaign) => void;
  onChanged: () => void;
}) {
  const { tenant } = useTenantSession();
  const pets = tenant.features.mascotas === true;
  const [campaign, setCampaign] = useState<Campaign | null>(null);
  const [stale, setStale] = useState(false);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [recipients, setRecipients] = useState<Recipient[] | null>(null);
  const [recipientMeta, setRecipientMeta] = useState<{ page: number; last_page: number; total: number } | null>(null);
  const [holdout, setHoldout] = useState(false);
  const [synced, setSynced] = useState(0);
  const [error, setError] = useState("");
  const [confirming, setConfirming] = useState<"send" | "resume" | "retry" | null>(null);
  const [typed, setTyped] = useState("");
  const [budget, setBudget] = useState("");
  const action = useAction();
  const params = useSearchParams();
  const pathname = usePathname();
  const router = useRouter();
  /** ?vista=metricas shows the charts; kept in the URL so a reload or a shared link opens the same view. */
  const view = params.get("vista") === "metricas" ? "metricas" : "resumen";
  const showView = (next: string) =>
    router.replace(`${pathname}?tab=campanas&campana=${id}${next === "metricas" ? "&vista=metricas" : ""}`, { scroll: false });

  const load = useCallback(async () => {
    try {
      const result = await requestApi<{ data: Campaign; meta: { stale: boolean } }>(`/communications/campaigns/${id}`);
      setCampaign(result.data);
      setStale(result.meta.stale);
      setSynced((value) => value + 1);
      setError("");
      if (result.data.editable) {
        requestApi<{ data: Preview }>(`/communications/campaigns/${id}/preview`)
          .then((value) => setPreview(value.data))
          .catch(() => setPreview(null));
      }
    } catch (caught) {
      setError(errorMessage(caught, "No se pudo abrir la campaña."));
    }
  }, [id]);

  const loadRecipients = useCallback(
    async (page: number) => {
      const result = await requestApi<{ data: Recipient[]; meta: { page: number; last_page: number; total: number } }>(
        `/communications/campaigns/${id}/recipients?page=${page}${holdout ? "&holdout=1" : ""}`,
      );
      setRecipients(result.data);
      setRecipientMeta(result.meta);
    },
    [id, holdout],
  );

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);
  // Recipients are read after the campaign, which brings their results from Bridge first.
  useEffect(() => {
    if (synced === 0) return;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadRecipients(1).catch(() => setRecipients([]));
  }, [loadRecipients, synced]);

  const post = (path: string, body: Record<string, unknown>, success: string) =>
    action.run(
      async () => {
        const result = await requestApi<{ data: Campaign }>(`/communications/campaigns/${id}/${path}`, {
          method: "POST",
          body: JSON.stringify(body),
        }).catch(async (caught) => {
          // The campaign or its tracking changed after the review: show the current preview before confirming again.
          if (caught instanceof ApiError && caught.status === 409) await load();
          throw caught;
        });
        setCampaign(result.data);
        setConfirming(null);
        setTyped("");
        toast.success(success);
        onChanged();
      },
      { fallback: "Bridge no aceptó la operación." },
    );

  const status = campaign ? (STATUS[campaign.status] ?? null) : null;

  const actions = campaign && (
    <div className="flex flex-wrap items-center gap-2">
      <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load()}>
        <RefreshCw className="size-4" aria-hidden="true" />
        Actualizar
      </button>
      {canManage && (
        <ActionButton
          type="button"
          className="btn-secondary px-3 py-1.5"
          pending={false}
          icon={<Download className="size-4" aria-hidden="true" />}
          onClick={() =>
            void action.run(() => downloadApi(`/communications/campaigns/${id}/csv`, `campana-${id}.csv`), {
              fallback: "No se pudo descargar el CSV.",
            })
          }
        >
          CSV enviado
        </ActionButton>
      )}
      {canManage && ["ready", "scheduled", "dispatching", "sending", "paused"].includes(campaign.status) && (
        <ActionButton
          type="button"
          className="btn-secondary px-3 py-1.5"
          pending={action.pending}
          icon={<Ban className="size-4" aria-hidden="true" />}
          onClick={() => void post("cancel", {}, "Se cancelaron los envíos pendientes.")}
        >
          Cancelar envíos
        </ActionButton>
      )}
      {canManage && campaign.status === "paused" && campaign.channel === "sms" && (
        <button
          type="button"
          className="btn-secondary px-3 py-1.5"
          onClick={() => {
            showView("resumen");
            setConfirming("resume");
          }}
        >
          <Play className="size-4" aria-hidden="true" />
          Reanudar
        </button>
      )}
      {canManage && campaign.email_retry && (
        <button
          type="button"
          className="btn-secondary px-3 py-1.5"
          onClick={() => {
            showView("resumen");
            setConfirming("retry");
          }}
        >
          <RotateCcw className="size-4" aria-hidden="true" />
          Reintentar rechazados ({campaign.email_retry.count.toLocaleString("es-CO")})
        </button>
      )}
      {canManage && campaign.editable && (
        <>
          <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => onEdit(campaign)}>
            <Pencil className="size-4" aria-hidden="true" />
            Editar
          </button>
          <button
            type="button"
            className="btn-primary px-3 py-1.5"
            disabled={
              campaign.recipient_count === 0 ||
              preview?.send_enabled === false ||
              !!preview?.email_audience_error ||
              preview?.email_audience?.eligible === 0
            }
            onClick={() => setConfirming("send")}
          >
            <Send className="size-4" aria-hidden="true" />
            Enviar
          </button>
        </>
      )}
    </div>
  );

  return (
    <div className="space-y-4">
      <button type="button" className="btn-secondary" onClick={onBack}>
        <ArrowLeft className="size-4" aria-hidden="true" /> Volver a campañas
      </button>
      <Panel title={campaign?.name ?? "Campaña"} description={status?.help} actions={actions}>
        {error && <Notice tone="error">{error}</Notice>}
        {action.error?.message && <Notice tone="error">{action.error.message}</Notice>}
        {!campaign ? (
          !error && (
            <p className="flex items-center gap-2 text-sm text-brand-700">
              <Spinner /> Consultando Bridge…
            </p>
          )
        ) : (
          <div className="space-y-5">
            <div className="flex flex-wrap items-center gap-3 text-sm">
              <StatusBadge status={campaign.status} />
              <span className="text-muted">{CHANNEL_LABEL[campaign.channel]}</span>
              {campaign.email_provider_profile_id && (
                <span className="text-muted">
                  Por Mailrelay, grupo {campaign.email_audience_name ?? campaign.email_audience_id}
                </span>
              )}
              {campaign.template_name && <span className="text-muted">Plantilla {campaign.template_name}</span>}
              {campaign.sent_at && <span className="text-muted">Enviada {formatDateTime(campaign.sent_at, tenant)}</span>}
              {campaign.last_synced_at && !stale && (
                <span className="text-xs text-muted">Actualizada {formatDateTime(campaign.last_synced_at, tenant)}</span>
              )}
            </div>
            {stale && (
              <Notice tone="error">
                Bridge no respondió: se muestra la copia local
                {campaign.last_synced_at ? ` sincronizada el ${formatDateTime(campaign.last_synced_at, tenant)}` : ""}.
              </Notice>
            )}
            {campaign.sent_at && (
              <Tabs
                label="Vistas de la campaña"
                value={view}
                onChange={showView}
                tabs={[
                  { value: "resumen", label: "Seguimiento" },
                  { value: "metricas", label: "Métricas y alcance" },
                ]}
              />
            )}
            {confirming && (
              <div className="space-y-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm">
                <p className="font-medium text-ink">
                  {confirming === "send"
                    ? `Vas a enviar "${campaign.name}" a ${campaign.email_provider_profile_id && !preview?.email_audience ? "máximo " : ""}${(preview?.email_audience?.eligible ?? campaign.recipient_count).toLocaleString("es-CO")} personas. No se puede deshacer.`
                    : confirming === "retry"
                      ? `Vas a enviar de nuevo ${campaign.email_retry?.count === 1 ? "1 correo que fue rechazado" : `${(campaign.email_retry?.count ?? 0).toLocaleString("es-CO")} correos que fueron rechazados`}. Corrige antes la causa del rechazo. Los que salieron o quedaron en duda no se repiten.`
                      : "Vas a reanudar el envío de los SMS pendientes."}
                </p>
                {confirming === "send" && preview?.email_audience && preview.email_audience.excluded > 0 && (
                  <p className="text-ink">{audienceSummary(preview.email_audience)}</p>
                )}
                {confirming === "send" && preview?.tracking_policy && campaign.channel === "email" && (
                  <p className="text-ink">
                    {campaign.text_format === "html"
                      ? policySummary(preview.tracking_policy)
                      : "Los correos en texto plano salen sin medir aperturas ni clics."}
                  </p>
                )}
                {confirming === "send" && (
                  <label className="field">
                    Escribe el nombre de la campaña para confirmar
                    <input className="input" value={typed} onChange={(event) => setTyped(event.target.value)} />
                  </label>
                )}
                {campaign.channel === "sms" && (
                  <label className="field">
                    Presupuesto máximo en COP
                    <input
                      className="input"
                      inputMode="decimal"
                      placeholder="Ej. 50000"
                      value={budget}
                      onChange={(event) => setBudget(event.target.value)}
                    />
                  </label>
                )}
                <div className="flex justify-end gap-2">
                  <button type="button" className="btn-secondary" onClick={() => setConfirming(null)}>
                    Volver
                  </button>
                  <ActionButton
                    type="button"
                    pending={action.pending}
                    pendingLabel="Enviando…"
                    disabled={
                      (confirming === "send" && typed !== campaign.name) ||
                      (confirming === "retry" && !campaign.email_retry) ||
                      (campaign.channel === "sms" && budget.trim() === "")
                    }
                    icon={<Send className="size-4" aria-hidden="true" />}
                    onClick={() =>
                      void (confirming === "send"
                        ? post(
                            "send",
                            {
                              confirm: true,
                              name: typed,
                              ...(campaign.channel === "sms" ? { budget } : {}),
                              ...(campaign.channel === "email" && preview?.tracking_revision != null
                                ? { tracking_revision: preview.tracking_revision }
                                : {}),
                            },
                            "Bridge recibió la campaña para enviar.",
                          )
                        : confirming === "retry"
                          ? post(
                              "retry",
                              { confirm: true, ...campaign.email_retry },
                              "Bridge recibió los correos para reintentar.",
                            )
                          : post("resume", { confirm: true, ...(budget ? { budget } : {}) }, "Envío reanudado."))
                    }
                  >
                    {confirming === "send" ? "Enviar ahora" : confirming === "retry" ? "Reintentar" : "Reanudar"}
                  </ActionButton>
                </div>
              </div>
            )}

            {view === "metricas" && campaign.sent_at ? (
              <CampaignMetrics id={campaign.id} channel={campaign.channel} sentAt={campaign.sent_at} synced={synced} />
            ) : (
              <>
                {campaign.pause_reason && <Notice tone="error">Pausada: {pauseReason(campaign.pause_reason)}</Notice>}
                {campaign.provider_error && <Notice tone="error">Mailrelay respondió: {campaign.provider_error}</Notice>}
                {campaign.editable && preview?.email_audience_error && (
                  <Notice tone="error">No se pudo revisar el grupo de Mailrelay: {preview.email_audience_error}</Notice>
                )}
                {campaign.editable && confirming === null && preview?.email_audience && (
                  <Notice tone={preview.email_audience.eligible === 0 ? "error" : undefined}>
                    {audienceSummary(preview.email_audience)}
                  </Notice>
                )}

                <dl className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                  {[
                    ["Destinatarios", campaign.recipient_count.toLocaleString("es-CO")],
                    ["Grupo de control", campaign.holdout_count.toLocaleString("es-CO")],
                    ["Excluidas", campaign.excluded_count.toLocaleString("es-CO")],
                    ["Enviados", campaign.sent_count.toLocaleString("es-CO")],
                    ["Fallidos", campaign.failed_count.toLocaleString("es-CO")],
                    [
                      campaign.charged_cost !== null ? "Costo cobrado" : "Costo estimado",
                      money(campaign.charged_cost ?? preview?.estimated ?? campaign.estimated_cost, campaign.currency),
                    ],
                  ].map(([label, value]) => (
                    <div key={label} className="rounded-xl border border-line p-3">
                      <dt className="text-xs text-muted">{label}</dt>
                      <dd className="font-serif text-xl text-ink">{value}</dd>
                    </div>
                  ))}
                </dl>
                {preview?.segments != null && campaign.channel === "sms" && (
                  <p className="text-xs text-muted">
                    Bridge calcula {preview.segments.toLocaleString("es-CO")} segmentos de SMS en total.
                  </p>
                )}
                {campaign.text_format === "html" && campaign.html ? (
                  <div className="space-y-2">
                    <p className="text-sm text-ink">
                      <span className="text-muted">Asunto:</span> {preview?.sample?.subject ?? campaign.subject}
                    </p>
                    <EmailFrame
                      html={preview?.sample?.html ?? campaign.html}
                      images={preview?.sample?.html ? preview.email_images : []}
                    />
                    {preview?.sample?.html && (
                      <p className="text-xs text-muted">Así lo arma Bridge con los datos del primer destinatario.</p>
                    )}
                  </div>
                ) : (
                  campaign.text && (
                    <div className="rounded-xl border border-line bg-canvas/60 p-4 text-sm whitespace-pre-wrap text-ink">
                      {campaign.subject && <p className="mb-2 font-medium">{campaign.subject}</p>}
                      {campaign.text}
                    </div>
                  )
                )}

                {campaign.sent_at && (
                  <CampaignResults
                    id={campaign.id}
                    channel={campaign.channel}
                    currency={campaign.currency}
                    synced={synced}
                    onShowMetrics={() => showView("metricas")}
                  />
                )}

                <div className="rounded-xl border border-line">
                  <div className="flex items-center justify-between gap-2 border-b border-line px-4 py-2 text-sm">
                    <span className="font-medium text-ink">{holdout ? "Grupo de control" : "Destinatarios"}</span>
                    <button type="button" className="text-brand-700 hover:underline" onClick={() => setHoldout(!holdout)}>
                      {holdout ? "Ver destinatarios" : "Ver grupo de control"}
                    </button>
                  </div>
                  <div className="max-h-[60dvh] overflow-auto">
                    <table className="table">
                      <thead>
                        <tr>
                          <th>Cuenta</th>
                          <th>{campaign.channel === "email" ? "Correo" : "Celular"}</th>
                          <th>Nombre</th>
                          {pets && <th>Mascota</th>}
                          {campaign.sent_at && !holdout && <th>Estado</th>}
                        </tr>
                      </thead>
                      <tbody>
                        {recipients?.map((row) => (
                          <tr key={row.id}>
                            <td>{row.account_name ?? "—"}</td>
                            <td className="whitespace-nowrap">{row.address}</td>
                            <td>{row.values.nombre || "—"}</td>
                            {pets && <td>{row.values.mascota || "—"}</td>}
                            {campaign.sent_at && !holdout && (
                              <td>
                                <span className={`badge ${recipientTone(row.status)}`} title={row.provider_status ?? undefined}>
                                  {row.status_label}
                                </span>
                                {((row.opens ?? 0) > 0 || (row.clicks ?? 0) > 0) && (
                                  <p className="mt-1 text-xs text-ink">
                                    {[row.opens && `Aperturas: ${row.opens}`, row.clicks && `Clics: ${row.clicks}`]
                                      .filter(Boolean)
                                      .join(" · ")}
                                  </p>
                                )}
                                {row.unsubscribed_at && <p className="mt-1 text-xs text-red-700">Se dio de baja</p>}
                                {row.error && <p className="mt-1 text-xs text-red-700">{row.error}</p>}
                                {row.status_at && <p className="text-xs text-muted">{formatDateTime(row.status_at, tenant)}</p>}
                              </td>
                            )}
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  {recipientMeta && (
                    <Pager
                      page={recipientMeta.page}
                      lastPage={recipientMeta.last_page}
                      total={recipientMeta.total}
                      noun="personas"
                      onPage={(page) => void loadRecipients(page)}
                    />
                  )}
                </div>
              </>
            )}
          </div>
        )}
      </Panel>
    </div>
  );
}
