"use client";

import { Mails, Pencil, Plus, ShieldCheck, Users } from "lucide-react";
import { type FormEvent, useState } from "react";

import { ActionButton, FieldError, LoadingOverlay } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, Notice, Panel } from "@/components/ui/PageHeader";
import { requestApi } from "@/lib/api/client";
import { checkLabel, type MailrelayProfile } from "@/lib/emailChannel";
import { useAction } from "@/lib/useAction";

type Group = { id: number; name: string };
type Groups = { profile: MailrelayProfile; items: Group[]; next: number | null };

const URL = "/communications/bridge/email-profiles";
const CHECKS = [
  ["key", "API key"],
  ["marketing", "Campañas"],
  ["transactional", "Correos individuales"],
  ["send_permission", "Permiso de envío"],
] as const;

/** The company's Mailrelay accounts. They live in Bridge; the Mailrelay key never stays in the CRM. */
export function MailrelayPanel({
  profiles,
  error,
  loading,
  canManage,
  onChanged,
}: {
  profiles: MailrelayProfile[] | null;
  error: string | null;
  loading: boolean;
  canManage: boolean;
  onChanged: () => Promise<void>;
}) {
  const [editing, setEditing] = useState<MailrelayProfile | "new" | null>(null);
  const [groups, setGroups] = useState<Groups | null>(null);
  const saving = useAction();
  const row = useAction();
  const loadingGroups = useAction();

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const current = editing !== "new" ? editing : null;
    const text = (name: string) => String(form.get(name) ?? "").trim();
    const ok = await saving.run(
      () =>
        requestApi(current ? `${URL}/${current.id}` : URL, {
          method: current ? "PATCH" : "POST",
          body: JSON.stringify({
            ...(current ? {} : { account_host: text("account_host") }),
            name: text("name"),
            api_key: text("api_key"),
            from_email: text("from_email"),
            from_name: text("from_name") || null,
            marketing_enabled: form.get("marketing_enabled") === "on",
            transactional_enabled: form.get("transactional_enabled") === "on",
            active: form.get("active") === "on",
          }),
        }),
      { success: current ? "Cuenta de Mailrelay actualizada." : "Cuenta de Mailrelay conectada. Verifícala antes de usarla." },
    );
    if (ok) {
      setEditing(null);
      await onChanged();
    }
  }

  async function change(action: () => Promise<unknown>, success: string) {
    if (await row.run(action, { success })) await onChanged();
  }

  const loadGroups = (profile: MailrelayProfile, page: number) =>
    loadingGroups.run(
      async () => {
        const result = await requestApi<{ data: Group[]; meta: { next_page: number | null } }>(
          `${URL}/${profile.id}/audiences?page=${page}`,
        );
        setGroups((previous) => ({
          profile,
          items: page === 1 ? result.data : [...(previous?.items ?? []), ...result.data],
          next: result.meta.next_page,
        }));
      },
      { fallback: "No se pudieron consultar los grupos de Mailrelay." },
    );

  return (
    <Panel
      className="relative"
      title="Cuenta de Mailrelay"
      description="Se guarda en Bridge; la API key de Mailrelay nunca queda en el CRM."
      bodyClassName="relative"
      actions={
        canManage &&
        !error && (
          <button type="button" className="btn-secondary" onClick={() => (saving.clearError(), setEditing("new"))}>
            <Plus className="size-4" />
            Conectar cuenta
          </button>
        )
      }
    >
      <LoadingOverlay show={loading && profiles !== null} />
      {error ? (
        <div className="p-6">
          <Notice tone="error">{error}</Notice>
        </div>
      ) : profiles === null ? (
        <p className="p-6 text-sm text-muted">Cargando…</p>
      ) : profiles.length === 0 ? (
        <div className="p-6">
          <EmptyState icon={<Mails className="size-5" />} title="Aún no hay una cuenta de Mailrelay">
            Conéctala con el dominio de la cuenta y una API key creada en Mailrelay.
          </EmptyState>
        </div>
      ) : (
        <ul className="divide-y divide-line">
          {profiles.map((item) => (
            <li key={item.id} className="flex flex-col gap-3 px-6 py-4 lg:flex-row lg:items-center lg:justify-between">
              <div className="min-w-0">
                <p className="font-semibold text-ink">
                  {item.name}
                  {!item.active && <span className="ml-2 rounded-full bg-canvas px-2 py-0.5 text-xs text-muted">Inactivo</span>}
                </p>
                <p className="mt-0.5 text-sm text-muted">
                  {[item.from_name, item.from_email, item.account_host].filter(Boolean).join(" · ")}
                </p>
                <p className="mt-1 text-xs text-muted">
                  {item.verification
                    ? CHECKS.filter(([key]) => item.verification?.[key])
                        .map(([key, label]) => `${label}: ${checkLabel(item.verification?.[key])}`)
                        .join(" · ")
                    : "Sin verificar"}
                </p>
              </div>
              <div className="flex shrink-0 flex-wrap gap-2">
                <button
                  type="button"
                  className="btn-secondary"
                  disabled={loadingGroups.pending || !item.active}
                  onClick={() => void loadGroups(item, 1)}
                >
                  <Users className="size-4" />
                  Ver grupos
                </button>
                {canManage && (
                  <>
                    <button
                      type="button"
                      className="btn-secondary"
                      disabled={row.pending || !item.active}
                      onClick={() =>
                        void change(() => requestApi(`${URL}/${item.id}/verify`, { method: "POST" }), "Verificación terminada.")
                      }
                    >
                      <ShieldCheck className="size-4" />
                      Verificar
                    </button>
                    <button type="button" className="btn-secondary" onClick={() => (saving.clearError(), setEditing(item))}>
                      <Pencil className="size-4" />
                      Editar
                    </button>
                    <button
                      type="button"
                      className="btn-secondary"
                      disabled={row.pending}
                      onClick={() =>
                        void change(
                          () =>
                            requestApi(`${URL}/${item.id}`, { method: "PATCH", body: JSON.stringify({ active: !item.active }) }),
                          item.active ? "Cuenta desactivada." : "Cuenta activada.",
                        )
                      }
                    >
                      {item.active ? "Desactivar" : "Activar"}
                    </button>
                  </>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
      <p className="border-t border-line px-6 py-4 text-xs text-muted">
        Verificar comprueba la API key y sus permisos de lectura. No garantiza el permiso de envío ni el cupo de tu plan de
        Mailrelay.
      </p>

      <Modal
        open={editing !== null}
        onClose={() => setEditing(null)}
        busy={saving.pending}
        size="lg"
        title={editing === "new" ? "Conectar cuenta de Mailrelay" : "Editar cuenta de Mailrelay"}
        description="El correo remitente debe estar autorizado en tu cuenta de Mailrelay."
      >
        {editing !== null && (
          <MailrelayForm
            key={editing === "new" ? "new" : editing.id}
            profile={editing === "new" ? null : editing}
            action={saving}
            onSubmit={save}
            onCancel={() => setEditing(null)}
          />
        )}
      </Modal>

      <Modal
        open={groups !== null}
        onClose={() => setGroups(null)}
        title={`Grupos de ${groups?.profile.name ?? "Mailrelay"}`}
        description="Una campaña por Mailrelay solo llega a los contactos activos del grupo que se elija."
      >
        {groups &&
          (groups.items.length === 0 ? (
            <p className="text-sm text-muted">La cuenta no tiene grupos. Créalos en Mailrelay.</p>
          ) : (
            <div className="space-y-3">
              <ul className="divide-y divide-line rounded-xl border border-line text-sm">
                {groups.items.map((group) => (
                  <li key={group.id} className="flex justify-between gap-3 px-4 py-2">
                    <span className="font-medium text-ink">{group.name}</span>
                    <span className="text-muted">#{group.id}</span>
                  </li>
                ))}
              </ul>
              {groups.next !== null && (
                <ActionButton
                  type="button"
                  className="btn-secondary"
                  pending={loadingGroups.pending}
                  onClick={() => void loadGroups(groups.profile, groups.next ?? 1)}
                >
                  Ver más
                </ActionButton>
              )}
            </div>
          ))}
      </Modal>
    </Panel>
  );
}

function MailrelayForm({
  profile,
  action,
  onSubmit,
  onCancel,
}: {
  profile: MailrelayProfile | null;
  action: ReturnType<typeof useAction>;
  onSubmit: (event: FormEvent<HTMLFormElement>) => void;
  onCancel: () => void;
}) {
  const field = (name: string) => action.error?.field(name);
  return (
    <form className="grid gap-4 sm:grid-cols-2" onSubmit={onSubmit}>
      <label className="field">
        Nombre
        <input className="input" name="name" required maxLength={160} defaultValue={profile?.name} placeholder="Boletines" />
        <FieldError message={field("name")} />
      </label>
      <label className="field">
        Dominio de la cuenta
        <input
          className="input"
          name="account_host"
          required
          disabled={profile !== null}
          maxLength={255}
          autoComplete="off"
          defaultValue={profile?.account_host ?? ""}
          placeholder="empresa.ipzmarketing.com"
        />
        <FieldError message={field("account_host")} />
      </label>
      <label className="field sm:col-span-2">
        API key de Mailrelay
        <input
          className="input"
          type="password"
          name="api_key"
          required={profile === null}
          maxLength={512}
          autoComplete="new-password"
          placeholder={profile ? "Déjala vacía para conservarla" : ""}
        />
        <FieldError message={field("api_key")} />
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
          maxLength={160}
          defaultValue={profile?.from_name ?? ""}
          placeholder="Holanda Pets"
        />
        <FieldError message={field("from_name")} />
      </label>
      <fieldset className="flex flex-wrap gap-x-6 gap-y-2 font-medium sm:col-span-2">
        <label className="flex items-center gap-2">
          <input type="checkbox" name="marketing_enabled" defaultChecked={profile?.marketing_enabled ?? true} /> Usar en campañas
        </label>
        <label className="flex items-center gap-2">
          <input type="checkbox" name="transactional_enabled" defaultChecked={profile?.transactional_enabled ?? true} /> Usar en
          correos individuales
        </label>
        <label className="flex items-center gap-2">
          <input type="checkbox" name="active" defaultChecked={profile?.active ?? true} /> Activa
        </label>
      </fieldset>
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
