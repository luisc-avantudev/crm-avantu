"use client";

import { Pencil, UserPlus } from "lucide-react";
import { type FormEvent, Suspense, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError, SkeletonRows, Spinner } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EditMemberModal } from "@/components/users/EditMemberModal";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { api, errorMessage, type Schemas, tenantParams, unwrap } from "@/lib/api/client";
import { ROLE_LABELS } from "@/lib/labels";
import { useAction } from "@/lib/useAction";
import { useModalParam } from "@/lib/useModalParam";
import { assignableRoles, canManageMember } from "@/lib/users";

type User = Schemas["UserResource"];

/** Rows being changed: the row shows a spinner and its controls lock. */
type Busy = { id: number; kind: "role" | "remove" } | null;

function UsersScreen() {
  const { me, tenant } = useTenantSession();
  const allowedDomains = (tenant.allowed_email_domains ?? []).map((domain) => `@${domain}`);
  const canManage = useCan("users.manage");
  const actor = { roles: tenant.roles, superadmin: me.is_superadmin };
  const [users, setUsers] = useState<User[] | null>(null);
  const [roles, setRoles] = useState<string[]>([]);
  const [loadFailed, setLoadFailed] = useState(false);
  const [busy, setBusy] = useState<Busy>(null);
  const [editing, setEditing] = useState<User | null>(null);
  const adding = useAction();
  const addModal = useModalParam();

  const load = useCallback(async () => {
    try {
      const result = unwrap(await api.GET("/users", { params: { ...tenantParams(), query: { per_page: 100 } } }));
      setUsers(result.data);
      setLoadFailed(false);
    } catch (caught) {
      setLoadFailed(true);
      toast.error(errorMessage(caught, "No se pudieron cargar los usuarios."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
    if (canManage) {
      api
        .GET("/roles", { params: tenantParams() })
        .then(unwrap)
        .then((result) => setRoles(result.data.map((role) => role.name)))
        .catch((caught: unknown) => toast.error(errorMessage(caught, "No se pudieron cargar los roles.")));
    }
  }, [load, canManage]);

  async function change(user: User, kind: "role" | "remove", action: () => Promise<void>, success: string) {
    setBusy({ id: user.id, kind });
    try {
      await action();
      await load();
      toast.success(success);
    } catch (caught) {
      toast.error(errorMessage(caught));
    } finally {
      setBusy(null);
    }
  }

  async function add(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const formElement = event.currentTarget;
    const form = new FormData(formElement);
    const email = String(form.get("email"));

    const added = await adding.run(
      async () => {
        unwrap(
          await api.POST("/users", {
            params: tenantParams(),
            body: {
              email,
              name: String(form.get("name") || "") || null,
              password: String(form.get("password") || "") || null,
              role: String(form.get("role")),
            },
          }),
        );
      },
      { success: `${email} ahora tiene acceso.`, fallback: "No se pudo agregar a la persona." },
    );

    if (added) {
      formElement.reset();
      addModal.hide();
      await load();
    }
  }

  function closeAdd() {
    addModal.hide();
    adding.clearError();
  }

  const roleSelect = (props: {
    value?: string;
    defaultValue?: string;
    name?: string;
    disabled?: boolean;
    onChange?: (role: string) => void;
  }) => (
    <Select
      aria-label="Rol"
      className={props.name ? "input" : "input w-40 py-1.5"}
      name={props.name}
      value={props.value}
      defaultValue={props.defaultValue}
      disabled={props.disabled}
      key={props.defaultValue !== undefined ? roles.join(",") : undefined}
      options={assignableRoles(actor, roles).map((role) => ({ value: role, label: ROLE_LABELS[role] ?? role }))}
      onChange={props.onChange}
    />
  );

  const columns = canManage ? 6 : 5;

  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Usuarios"
        description="Personas con acceso al CRM de tu empresa y su rol."
        actions={
          canManage && (
            <button type="button" className="btn-primary" onClick={addModal.show}>
              <UserPlus className="size-4" aria-hidden="true" />
              Agregar persona
            </button>
          )
        }
      />

      <Panel
        className="screen-fill"
        title="Personas con acceso"
        description={users === null ? "Cargando…" : `${users.length} ${users.length === 1 ? "persona" : "personas"}`}
        bodyClassName="table-scroll"
        actions={
          loadFailed && (
            <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load()}>
              Reintentar
            </button>
          )
        }
      >
        <table className="table">
          <thead>
            <tr>
              <th>Nombre</th>
              <th>Correo</th>
              <th>Rol</th>
              <th>Acceso</th>
              <th>2FA</th>
              {canManage && <th className="w-0" />}
            </tr>
          </thead>
          <tbody>
            {users === null && !loadFailed && <SkeletonRows columns={columns} />}
            {(users ?? []).map((user) => {
              const rowBusy = busy?.id === user.id;
              return (
                <tr key={user.id} className={rowBusy ? "opacity-60" : undefined}>
                  <td className="font-medium">
                    <span className="flex items-center gap-2">
                      {user.name}
                      {rowBusy && busy?.kind === "role" && <Spinner className="size-3.5 text-brand-600" />}
                    </span>
                  </td>
                  <td className="text-muted">{user.email}</td>
                  <td>
                    {canManage && user.id !== me.id && canManageMember(actor, user)
                      ? roleSelect({
                          value: user.roles?.[0] ?? "",
                          disabled: rowBusy,
                          onChange: (role) =>
                            void change(
                              user,
                              "role",
                              async () => {
                                unwrap(
                                  await api.PATCH("/users/{user}", {
                                    params: { ...tenantParams(), path: { user: user.id } },
                                    body: { role },
                                  }),
                                );
                              },
                              `${user.name} ahora es ${(ROLE_LABELS[role] ?? role).toLowerCase()}.`,
                            ),
                        })
                      : (user.roles ?? []).map((role) => ROLE_LABELS[role] ?? role).join(", ")}
                  </td>
                  <td>
                    <span className={`badge ${user.active ? "bg-emerald-50 text-emerald-700" : "bg-slate-100 text-slate-700"}`}>
                      {user.active ? "Activo" : "Sin acceso"}
                    </span>
                  </td>
                  <td>
                    <span
                      className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${
                        user.two_factor_enabled ? "bg-emerald-50 text-emerald-700" : "bg-canvas text-muted"
                      }`}
                    >
                      {user.two_factor_enabled ? "Sí" : "No"}
                    </span>
                  </td>
                  {canManage && (
                    <td>
                      <div className="flex justify-end gap-2">
                        {canManageMember(actor, user) && (
                          <button
                            type="button"
                            className="btn-secondary px-3 py-1.5"
                            disabled={rowBusy}
                            onClick={() => setEditing(user)}
                          >
                            <Pencil className="size-4" aria-hidden="true" />
                            Editar
                          </button>
                        )}
                        {user.id !== me.id && canManageMember(actor, user) && (
                          <ActionButton
                            type="button"
                            className="btn-danger px-3 py-1.5"
                            pending={rowBusy && busy?.kind === "remove"}
                            disabled={rowBusy}
                            pendingLabel="Quitando…"
                            onClick={() =>
                              void change(
                                user,
                                "remove",
                                async () => {
                                  const { error: failed, response } = await api.DELETE("/users/{user}", {
                                    params: { ...tenantParams(), path: { user: user.id } },
                                  });
                                  if (failed !== undefined || !response.ok) {
                                    unwrap({ error: failed ?? {}, response });
                                  }
                                },
                                `${user.name} ya no tiene acceso.`,
                              )
                            }
                          >
                            Quitar
                          </ActionButton>
                        )}
                      </div>
                    </td>
                  )}
                </tr>
              );
            })}
          </tbody>
        </table>
      </Panel>

      {editing && (
        <EditMemberModal user={editing} roles={assignableRoles(actor, roles)} onClose={() => setEditing(null)} onSaved={load} />
      )}

      {canManage && (
        <Modal
          open={addModal.open}
          onClose={closeAdd}
          busy={adding.pending}
          title="Agregar persona"
          description="Si el correo ya tiene cuenta, solo se le da acceso a esta empresa."
        >
          <form className="grid gap-4 sm:grid-cols-2" onSubmit={add}>
            <label className="field sm:col-span-2">
              Correo
              <input
                className="input"
                name="email"
                type="email"
                required
                placeholder={allowedDomains.length > 0 ? `nombre${allowedDomains[0]}` : undefined}
              />
              {allowedDomains.length > 0 && (
                <span className="text-xs font-normal text-muted">
                  Esta empresa solo permite correos {allowedDomains.join(", ")}.
                </span>
              )}
              <FieldError message={adding.error?.field("email")} />
            </label>
            <label className="field">
              Nombre (si es nuevo)
              <input className="input" name="name" />
              <FieldError message={adding.error?.field("name")} />
            </label>
            <label className="field">
              Contraseña (si es nuevo)
              <input className="input" name="password" type="password" autoComplete="new-password" />
              <FieldError message={adding.error?.field("password")} />
            </label>
            <label className="field sm:col-span-2">
              Rol
              {roleSelect({ name: "role", defaultValue: "member" })}
              <FieldError message={adding.error?.field("role")} />
            </label>
            <div className="sm:col-span-2">
              <ModalActions error={adding.error && Object.keys(adding.error.errors).length === 0 ? adding.error.message : null}>
                <button type="button" className="btn-secondary" disabled={adding.pending} onClick={closeAdd}>
                  Cancelar
                </button>
                <ActionButton
                  type="submit"
                  pending={adding.pending}
                  pendingLabel="Agregando…"
                  icon={<UserPlus className="size-4" aria-hidden="true" />}
                >
                  Agregar
                </ActionButton>
              </ModalActions>
            </div>
          </form>
        </Modal>
      )}
    </div>
  );
}

export default function UsersPage() {
  return (
    <RequirePermission permission="users.view">
      <Suspense>
        <UsersScreen />
      </Suspense>
    </RequirePermission>
  );
}
