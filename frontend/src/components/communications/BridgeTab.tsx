"use client";

import { KeyRound, Mail, Pencil, Plug, Plus, RefreshCw, ShieldCheck, Unplug } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { useTenantSession } from "@/components/session";
import { ActionButton, FieldError, LoadingOverlay } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatDateTime } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type Connection = { configured: boolean; key_hint: string | null; connected_at: string | null; base_url: string };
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
 * Bridge connection of the company (its API key) and its email senders (SMTP
 * profiles), which live in Bridge. Used by the Bridge tab of Comunicaciones.
 */
export function BridgeTab({ canManage }: { canManage: boolean }) {
  const { tenant } = useTenantSession();
  const [connection, setConnection] = useState<Connection | null>(null);
  const [numbers, setNumbers] = useState<BridgeNumber[] | null>(null);
  const [profiles, setProfiles] = useState<SmtpProfile[] | null>(null);
  const [loadingProfiles, setLoadingProfiles] = useState(false);
  const [keyOpen, setKeyOpen] = useState(false);
  const [profile, setProfile] = useState<SmtpProfile | "new" | null>(null);
  const keyAction = useAction();
  const profileAction = useAction();
  const rowAction = useAction();

  const loadRemote = useCallback(async () => {
    setLoadingProfiles(true);
    try {
      const [numberList, profileList] = await Promise.all([
        requestApi<{ data: BridgeNumber[] }>("/communications/bridge/numbers"),
        requestApi<{ data: SmtpProfile[] }>("/communications/bridge/smtp-profiles"),
      ]);
      setNumbers(numberList.data);
      setProfiles(profileList.data);
    } catch (caught) {
      setNumbers([]);
      setProfiles([]);
      toast.error(errorMessage(caught, "No se pudo consultar Bridge."));
    } finally {
      setLoadingProfiles(false);
    }
  }, []);

  const load = useCallback(async () => {
    try {
      const result = (await requestApi<{ data: Connection }>("/communications/bridge")).data;
      setConnection(result);
      if (result.configured) await loadRemote();
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo cargar la conexión con Bridge."));
    }
  }, [loadRemote]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  async function saveKey(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const apiKey = String(new FormData(event.currentTarget).get("api_key") ?? "").trim();
    const ok = await keyAction.run(
      async () => {
        const result = (
          await requestApi<{ data: Connection & { numbers: BridgeNumber[] } }>("/communications/bridge", {
            method: "PUT",
            body: JSON.stringify({ api_key: apiKey }),
          })
        ).data;
        setConnection(result);
        setNumbers(result.numbers);
      },
      { success: "Empresa conectada con Bridge." },
    );
    if (ok) {
      setKeyOpen(false);
      await loadRemote();
    }
  }

  async function disconnect() {
    const ok = await rowAction.run(
      async () => setConnection((await requestApi<{ data: Connection }>("/communications/bridge", { method: "DELETE" })).data),
      { success: "Clave de Bridge eliminada del CRM." },
    );
    if (ok) {
      setNumbers(null);
      setProfiles(null);
    }
  }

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
    <div className="screen-fill flex min-h-0 flex-col gap-6 overflow-y-auto">
      <Panel
        title="Conexión con Bridge"
        description="Bridge envía las campañas por WhatsApp, correo y SMS. La clave API identifica a esta empresa: solo se ven y crean sus campañas, plantillas y remitentes."
        actions={
          canManage &&
          connection && (
            <div className="flex gap-2">
              {connection.configured && (
                <button type="button" className="btn-secondary" disabled={rowAction.pending} onClick={() => void disconnect()}>
                  <Unplug className="size-4" />
                  Desconectar
                </button>
              )}
              <button type="button" className="btn-secondary" onClick={() => (keyAction.clearError(), setKeyOpen(true))}>
                <KeyRound className="size-4" />
                {connection.configured ? "Cambiar clave" : "Conectar"}
              </button>
            </div>
          )
        }
      >
        {connection === null ? (
          <p className="text-sm text-muted">Cargando…</p>
        ) : !connection.configured ? (
          <EmptyState icon={<Plug className="size-5" />} title="La empresa aún no está conectada">
            Pide a Avantu la clave API de Bridge de esta empresa (empieza por ah_live_) y pégala con el botón Conectar.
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

      <Modal
        open={keyOpen}
        onClose={() => setKeyOpen(false)}
        busy={keyAction.pending}
        title={connection?.configured ? "Cambiar clave de Bridge" : "Conectar con Bridge"}
        description="El CRM prueba la clave con Bridge antes de guardarla. Se guarda cifrada y no se vuelve a mostrar."
      >
        <form className="space-y-4" onSubmit={saveKey}>
          <label className="field">
            Clave API
            <input className="input font-mono" name="api_key" required autoComplete="off" placeholder="ah_live_…" />
            <FieldError message={keyAction.error?.field("api_key")} />
          </label>
          <ModalActions
            error={keyAction.error && !Object.keys(keyAction.error.errors).length ? keyAction.error.message : undefined}
          >
            <button type="button" className="btn-secondary" onClick={() => setKeyOpen(false)} disabled={keyAction.pending}>
              Cancelar
            </button>
            <ActionButton pending={keyAction.pending} pendingLabel="Probando clave…">
              Guardar
            </ActionButton>
          </ModalActions>
        </form>
      </Modal>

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
