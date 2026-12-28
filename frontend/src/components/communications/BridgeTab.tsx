"use client";

import { Mail, Pencil, Plug, Plus, RefreshCw, ShieldCheck } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { EmailChannelPanel } from "@/components/communications/EmailChannelPanel";
import { EmailTrackingPanel } from "@/components/communications/EmailTrackingPanel";
import { MailrelayPanel } from "@/components/communications/MailrelayPanel";
import { useTenantSession } from "@/components/session";
import { ActionButton, FieldError, FullScreenLoader, LoadingOverlay } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import type { EmailChannel, MailrelayProfile } from "@/lib/emailChannel";
import { formatDateTime } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type Connection = {
  configured: boolean;
  key_hint: string | null;
  connected_at: string | null;
  base_url: string;
  webhook_configured: boolean;
  /** The notifications also bring email results and opt-outs. */
  webhook_emails: boolean;
  webhook_url: string;
  /** Email withdrawals of the CRM that Bridge does not have yet. */
  pending_opt_outs: number;
};
type BridgeNumber = { id: string; phone: string | null; name: string | null; calls_enabled: boolean };
type SmtpProfile = {
  id: string;
  name: string;
  host: string;
  port: 465 | 587;
  username: string;
  from_email: string;
  from_name: string | null;
  active: boolean;
  verification_status: "unverified" | "queued" | "checking" | "verified" | "failed" | null;
  verification_error: string | null;
};

const VERIFICATION: Record<string, { label: string; tone: string; help: string }> = {
  unverified: { label: "Sin verificar", tone: "bg-canvas text-muted", help: "Aún no se ha probado la conexión." },
  queued: { label: "En cola", tone: "bg-brand-50 text-brand-800", help: "Bridge va a probar la conexión en unos segundos." },
  checking: { label: "Verificando", tone: "bg-brand-50 text-brand-800", help: "Bridge está probando TLS y usuario." },
  verified: { label: "Verificado", tone: "bg-emerald-50 text-emerald-700", help: "Listo para enviar campañas." },
  failed: { label: "Falló", tone: "bg-red-50 text-red-700", help: "Revisa servidor, puerto, usuario o contraseña." },
};
const PORTS = [
  { value: "587", label: "587 (STARTTLS)" },
  { value: "465", label: "465 (SSL/TLS)" },
];

/**
 * Bridge connection of the company (read-only: the platform administrator sets
 * the key), its preferred email channel and its senders (SMTP profiles and
 * Mailrelay accounts), which live in Bridge. Used by the Bridge tab of Comunicaciones.
 */
export function BridgeTab({ canManage }: { canManage: boolean }) {
  const { tenant } = useTenantSession();
  const [connection, setConnection] = useState<Connection | null>(null);
  const [numbers, setNumbers] = useState<BridgeNumber[] | null>(null);
  const [profiles, setProfiles] = useState<SmtpProfile[] | null>(null);
  const [channel, setChannel] = useState<EmailChannel | null>(null);
  const [mailrelay, setMailrelay] = useState<{ items: MailrelayProfile[] | null; error: string | null } | null>(null);
  const [smtpFailed, setSmtpFailed] = useState(false);
  const [loadingProfiles, setLoadingProfiles] = useState(false);
  const [loadFailed, setLoadFailed] = useState(false);
  const [profile, setProfile] = useState<SmtpProfile | "new" | null>(null);
  const profileAction = useAction();
  const webhookAction = useAction();
  const rowAction = useAction();

  const loadRemote = useCallback(async () => {
    setLoadingProfiles(true);
    // On its own: a key without the Mailrelay permissions must not hide the SMTP senders.
    const mailrelayList = requestApi<{ data: MailrelayProfile[] }>("/communications/bridge/email-profiles")
      .then((result) => setMailrelay({ items: result.data, error: null }))
      .catch((caught) => setMailrelay({ items: null, error: errorMessage(caught, "No se pudo consultar Mailrelay en Bridge.") }));
    try {
      const [numberList, profileList] = await Promise.all([
        requestApi<{ data: BridgeNumber[] }>("/communications/bridge/numbers"),
        requestApi<{ data: SmtpProfile[] }>("/communications/bridge/smtp-profiles"),
      ]);
      setNumbers(numberList.data);
      setProfiles(profileList.data);
      setSmtpFailed(false);
    } catch (caught) {
      setNumbers([]);
      setProfiles([]);
      setSmtpFailed(true);
      toast.error(errorMessage(caught, "No se pudo consultar Bridge."));
    } finally {
      await mailrelayList;
      setLoadingProfiles(false);
    }
  }, []);

  const load = useCallback(async () => {
    try {
      const result = (await requestApi<{ data: Connection }>("/communications/bridge")).data;
      setConnection(result);
      if (result.configured) {
        setChannel((await requestApi<{ data: EmailChannel }>("/communications/bridge/email-channel")).data);
        await loadRemote();
      }
    } catch (caught) {
      setLoadFailed(true);
      toast.error(errorMessage(caught, "No se pudo cargar la conexión con Bridge."));
    }
  }, [loadRemote]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  async function saveProfile(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const editing = profile !== "new" && profile !== null;
    const body = {
      name: String(form.get("name") ?? ""),
      host: String(form.get("host") ?? "").trim(),
      port: Number(form.get("port")),
      username: String(form.get("username") ?? ""),
      password: String(form.get("password") ?? ""),
      from_email: String(form.get("from_email") ?? "").trim(),
      from_name: String(form.get("from_name") ?? "") || null,
      active: form.get("active") === "on",
    };
    const ok = await profileAction.run(
      () =>
        requestApi(editing ? `/communications/bridge/smtp-profiles/${profile.id}` : "/communications/bridge/smtp-profiles", {
          method: editing ? "PATCH" : "POST",
          body: JSON.stringify(body),
        }),
      { success: editing ? "Remitente actualizado." : "Remitente creado. Verifícalo antes de usarlo." },
    );
    if (ok) {
      setProfile(null);
      await loadRemote();
    }
  }

  async function webhook(enable: boolean) {
    await webhookAction.run(
      async () => {
        const result = await requestApi<{ data: Connection }>("/communications/bridge/webhook", {
          method: enable ? "POST" : "DELETE",
        });
        setConnection(result.data);
      },
      {
        success: enable ? "Bridge avisará al CRM en cuanto cambie una campaña." : "Avisos desactivados.",
        fallback: "Bridge no aceptó el cambio.",
      },
    );
  }

  async function verify(item: SmtpProfile) {
    const ok = await rowAction.run(
      () => requestApi(`/communications/bridge/smtp-profiles/${item.id}/verify`, { method: "POST" }),
      { success: "Verificación en curso. Actualiza en unos segundos para ver el resultado." },
    );
    if (ok) await loadRemote();
  }

  async function toggle(item: SmtpProfile) {
    const ok = await rowAction.run(
      () =>
        requestApi(`/communications/bridge/smtp-profiles/${item.id}`, {
          method: "PATCH",
          body: JSON.stringify({ active: !item.active }),
        }),
      { success: item.active ? "Remitente desactivado." : "Remitente activado." },
    );
    if (ok) await loadRemote();
  }

  return (
    <div className="screen-fill flex min-h-0 flex-col gap-6 overflow-y-auto *:shrink-0">
      <FullScreenLoader
        show={!loadFailed && (connection === null || (connection.configured && profiles === null))}
        label="Consultando Bridge…"
      />
      <Panel
        title="Conexión con Bridge"
        description="Bridge envía las campañas por WhatsApp, correo y SMS. La clave que identifica a esta empresa la configura el administrador de la plataforma; aquí solo se consulta."
      >
        {connection === null ? (
          <p className="text-sm text-muted">Cargando…</p>
        ) : !connection.configured ? (
          <EmptyState icon={<Plug className="size-5" />} title="La empresa aún no está conectada">
            El administrador de la plataforma conecta cada empresa con Bridge desde el panel de empresas. Pídele que configure la
            clave de esta empresa.
          </EmptyState>
        ) : (
          <div className="space-y-4 text-sm">
            <dl className="grid gap-3 sm:grid-cols-3">
              <div>
                <dt className="text-muted">Clave guardada</dt>
                <dd className="font-medium text-ink">{connection.key_hint}</dd>
              </div>
              <div>
                <dt className="text-muted">Conectada desde</dt>
                <dd className="font-medium text-ink">
                  {connection.connected_at ? formatDateTime(connection.connected_at, tenant) : "—"}
                </dd>
              </div>
              <div>
                <dt className="text-muted">Servidor</dt>
                <dd className="truncate font-medium text-ink">{connection.base_url}</dd>
              </div>
            </dl>
            <div className="rounded-xl border border-line p-3">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <p className="font-medium text-ink">
                    Avisos de Bridge{" "}
                    <span
                      className={`badge ${connection.webhook_configured ? "bg-emerald-50 text-emerald-700" : "bg-canvas text-muted"}`}
                    >
                      {connection.webhook_configured ? "Activos" : "Inactivos"}
                    </span>
                  </p>
                  <p className="text-muted">
                    El CRM consulta los resultados de las campañas cada 5 minutos y cada vez que abres una. Con los avisos
                    activos, Bridge además avisa al instante a {connection.webhook_url} cuando cambia una campaña, un destinatario
                    o un correo, y cuando alguien se da de baja. Requiere que el CRM esté publicado con HTTPS.
                  </p>
                </div>
                {canManage && connection.webhook_configured && !connection.webhook_emails && (
                  <ActionButton type="button" pending={webhookAction.pending} onClick={() => void webhook(true)}>
                    Incluir los de correo
                  </ActionButton>
                )}
                {canManage && (
                  <ActionButton
                    type="button"
                    className="btn-secondary"
                    pending={webhookAction.pending}
                    onClick={() => void webhook(!connection.webhook_configured)}
                  >
                    {connection.webhook_configured ? "Desactivar avisos" : "Activar avisos"}
                  </ActionButton>
                )}
              </div>
              {connection.webhook_configured && !connection.webhook_emails && (
                <p className="mt-2 text-amber-800">
                  Estos avisos no incluyen rebotes ni bajas de correo. Si al incluirlos sigue este mensaje, la clave de Bridge
                  necesita los permisos email-tracking:read y transactional-emails:read.
                </p>
              )}
            </div>
            {connection.pending_opt_outs > 0 && (
              <Notice>
                {connection.pending_opt_outs === 1
                  ? "Hay 1 baja de correo por registrar en Bridge."
                  : `Hay ${connection.pending_opt_outs.toLocaleString("es-CO")} bajas de correo por registrar en Bridge.`}{" "}
                Se intenta cada 5 minutos. Si el número no baja, la clave necesita el permiso email-exclusions:write. El CRM ya no
                les escribe.
              </Notice>
            )}
            <div>
              <p className="mb-2 font-medium text-ink">Líneas de WhatsApp autorizadas</p>
              {numbers === null ? (
                <p className="text-muted">Consultando…</p>
              ) : numbers.length === 0 ? (
                <p className="text-muted">Esta clave no tiene líneas de WhatsApp. Las campañas por correo y SMS sí funcionan.</p>
              ) : (
                <ul className="flex flex-wrap gap-2">
                  {numbers.map((number) => (
                    <li key={number.id} className="rounded-lg border border-line bg-canvas px-3 py-2">
                      <span className="font-medium text-ink">{number.phone ?? number.id}</span>
                      {number.name && <span className="text-muted"> · {number.name}</span>}
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
        )}
      </Panel>

      {connection?.configured && channel && profiles && mailrelay && (
        <EmailChannelPanel
          key={`${channel.provider}:${channel.profile_id}`}
          channel={channel}
          senders={{ smtp: smtpFailed ? null : profiles, mailrelay: mailrelay.items }}
          canManage={canManage}
          onSaved={setChannel}
        />
      )}

      {connection?.configured && <EmailTrackingPanel canManage={canManage} />}

      {connection?.configured && (
        <Panel
          className="relative"
          title="Remitentes de correo (SMTP)"
          description="El servidor de correo desde el que salen las campañas. Se guardan en Bridge; la contraseña nunca queda en el CRM."
          bodyClassName="relative"
          actions={
            <div className="flex gap-2">
              <button type="button" className="btn-secondary" disabled={loadingProfiles} onClick={() => void loadRemote()}>
                <RefreshCw className="size-4" />
                Actualizar
              </button>
              {canManage && (
                <button type="button" className="btn-secondary" onClick={() => (profileAction.clearError(), setProfile("new"))}>
                  <Plus className="size-4" />
                  Nuevo remitente
                </button>
              )}
            </div>
          }
        >
          <LoadingOverlay show={loadingProfiles && profiles !== null} />
          {profiles === null ? (
            <p className="p-6 text-sm text-muted">Cargando…</p>
          ) : profiles.length === 0 ? (
            <div className="p-6">
              <EmptyState icon={<Mail className="size-5" />} title="Aún no hay remitentes">
                Crea un remitente para poder enviar campañas por correo.
              </EmptyState>
            </div>
          ) : (
            <ul className="divide-y divide-line">
              {profiles.map((item) => {
                const status = VERIFICATION[item.verification_status ?? "unverified"] ?? VERIFICATION.unverified;
                return (
                  <li key={item.id} className="flex flex-col gap-2 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div className="min-w-0">
                      <p className="font-semibold text-ink">
                        {item.name}
                        <span className={`ml-2 rounded-full px-2 py-0.5 text-xs font-medium ${status.tone}`}>{status.label}</span>
                        {!item.active && (
                          <span className="ml-2 rounded-full bg-canvas px-2 py-0.5 text-xs text-muted">Inactivo</span>
                        )}
                      </p>
                      <p className="mt-0.5 text-sm text-muted">
                        {[item.from_name, item.from_email].filter(Boolean).join(" · ")} · {item.host}:{item.port}
                      </p>
                      {item.verification_status === "failed" && item.verification_error && (
                        <p className="mt-1 text-sm text-red-700">{item.verification_error}</p>
                      )}
                    </div>
                    {canManage && (
                      <div className="flex shrink-0 gap-2">
                        <button
                          type="button"
                          className="btn-secondary"
                          disabled={rowAction.pending}
                          onClick={() => void verify(item)}
                        >
                          <ShieldCheck className="size-4" />
                          Verificar
                        </button>
                        <button
                          type="button"
                          className="btn-secondary"
                          onClick={() => (profileAction.clearError(), setProfile(item))}
                        >
                          <Pencil className="size-4" />
                          Editar
                        </button>
                        <button
                          type="button"
                          className="btn-secondary"
                          disabled={rowAction.pending}
                          onClick={() => void toggle(item)}
                        >
                          {item.active ? "Desactivar" : "Activar"}
                        </button>
                      </div>
                    )}
                  </li>
                );
              })}
            </ul>
          )}
          <dl className="grid gap-2 border-t border-line px-6 py-4 text-xs text-muted sm:grid-cols-2 lg:grid-cols-5">
            {Object.entries(VERIFICATION).map(([key, item]) => (
              <div key={key}>
                <dt className={`inline-block rounded-full px-2 py-0.5 font-medium ${item.tone}`}>{item.label}</dt>
                <dd className="mt-1">{item.help}</dd>
              </div>
            ))}
          </dl>
        </Panel>
      )}

      {connection?.configured && (
        <MailrelayPanel
          profiles={mailrelay?.items ?? null}
          error={mailrelay?.error ?? null}
          loading={loadingProfiles}
          canManage={canManage}
          onChanged={loadRemote}
        />
      )}

      <Modal
        open={profile !== null}
        onClose={() => setProfile(null)}
        busy={profileAction.pending}
        size="lg"
        title={profile === "new" ? "Nuevo remitente de correo" : "Editar remitente de correo"}
        description="Usa los datos SMTP de tu proveedor de correo. Bridge solo admite los puertos 465 y 587."
      >
        {profile !== null && (
          <SmtpForm
            key={profile === "new" ? "new" : profile.id}
            profile={profile === "new" ? null : profile}
            action={profileAction}
            onSubmit={saveProfile}
            onCancel={() => setProfile(null)}
          />
        )}
      </Modal>
    </div>
  );
}

function SmtpForm({
  profile,
  action,
  onSubmit,
  onCancel,
}: {
  profile: SmtpProfile | null;
  action: ReturnType<typeof useAction>;
  onSubmit: (event: FormEvent<HTMLFormElement>) => void;
  onCancel: () => void;
}) {
  const field = (name: string) => action.error?.field(name);
  return (
    <form className="grid gap-4 sm:grid-cols-2" onSubmit={onSubmit}>
      <label className="field sm:col-span-2">
        Nombre
        <input className="input" name="name" required maxLength={120} defaultValue={profile?.name} placeholder="Ventas" />
        <FieldError message={field("name")} />
      </label>
      <label className="field">
        Servidor SMTP
        <input className="input" name="host" required maxLength={255} defaultValue={profile?.host} placeholder="smtp.gmail.com" />
        <FieldError message={field("host")} />
      </label>
      <label className="field">
        Puerto
        <Select name="port" required options={PORTS} defaultValue={String(profile?.port ?? 587)} />
        <FieldError message={field("port")} />
      </label>
      <label className="field">
        Usuario
        <input className="input" name="username" required maxLength={255} autoComplete="off" defaultValue={profile?.username} />
        <FieldError message={field("username")} />
      </label>
      <label className="field">
        Contraseña
        <input
          className="input"
          type="password"
          name="password"
          required={profile === null}
          maxLength={1024}
          autoComplete="new-password"
          placeholder={profile ? "Déjala vacía para conservarla" : ""}
        />
        <FieldError message={field("password")} />
      </label>
      <label className="field">
        Correo remitente
        <input className="input" type="email" name="from_email" required maxLength={255} defaultValue={profile?.from_email} />
        <FieldError message={field("from_email")} />
      </label>
      <label className="field">
        Nombre del remitente
        <input
          className="input"
          name="from_name"
          maxLength={120}
          defaultValue={profile?.from_name ?? ""}
          placeholder="Holanda Pets"
        />
        <FieldError message={field("from_name")} />
      </label>
      <label className="flex items-center gap-2 font-medium sm:col-span-2">
        <input type="checkbox" name="active" defaultChecked={profile?.active ?? true} /> Activo
      </label>
      {profile && (
        <div className="sm:col-span-2">
          <Notice>Si cambias servidor, usuario o contraseña, verifica de nuevo el remitente.</Notice>
        </div>
      )}
      <div className="sm:col-span-2">
        <ModalActions error={action.error && !Object.keys(action.error.errors).length ? action.error.message : undefined}>
          <button type="button" className="btn-secondary" onClick={onCancel} disabled={action.pending}>
            Cancelar
          </button>
          <ActionButton pending={action.pending} pendingLabel="Guardando…">
            Guardar
          </ActionButton>
        </ModalActions>
      </div>
    </form>
  );
}
