"use client";

import { UserPlus } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError, SkeletonRows, Spinner } from "@/components/ui/feedback";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { api, errorMessage, type Schemas, tenantParams, unwrap } from "@/lib/api/client";
import { ROLE_LABELS } from "@/lib/labels";
import { useAction } from "@/lib/useAction";

type User = Schemas["UserResource"];

/** Rows being changed: the row shows a spinner and its controls lock. */
type Busy = { id: number; kind: "role" | "remove" } | null;

function UsersScreen() {
  const { me } = useTenantSession();
  const canManage = useCan("users.manage");
  const [users, setUsers] = useState<User[] | null>(null);
  const [roles, setRoles] = useState<string[]>([]);
  const [loadFailed, setLoadFailed] = useState(false);
  const [busy, setBusy] = useState<Busy>(null);
  const adding = useAction();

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
      await load();
    }
  }

  const roleSelect = (props: {
    value?: string;
    defaultValue?: string;
    name?: string;
    disabled?: boolean;
    onChange?: (role: string) => void;
  }) => (
    <select
      className="input w-auto min-w-36 py-1.5"
      name={props.name}
      value={props.value}
      defaultValue={props.defaultValue}
      disabled={props.disabled}
      key={props.defaultValue !== undefined ? roles.join(",") : undefined}
      onChange={props.onChange ? (event) => props.onChange?.(event.target.value) : undefined}
    >
      {roles.map((role) => (
        <option key={role} value={role}>
          {ROLE_LABELS[role] ?? role}
        </option>
      ))}
    </select>
  );

  const columns = canManage ? 5 : 4;

  return (
    <div className="space-y-6">
      <PageHeader title="Usuarios" description="Personas con acceso al CRM de tu empresa y su rol." />

      <Panel
        title="Personas con acceso"
        description={users === null ? "Cargando…" : `${users.length} ${users.length === 1 ? "persona" : "personas"}`}
        bodyClassName="overflow-x-auto"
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
                    {canManage && user.id !== me.id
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
                      {user.id !== me.id && (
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
                    </td>
                  )}
                </tr>
              );
            })}
          </tbody>
        </table>
      </Panel>

      {canManage && (
        <div id="nuevo" className="scroll-mt-24">
          <Panel title="Agregar persona" description="Si el correo ya tiene cuenta, solo se le da acceso a esta empresa.">
            <form className="grid gap-4 sm:grid-cols-2 xl:grid-cols-[1.3fr_1fr_1fr_auto_auto] xl:items-start" onSubmit={add}>
              <label className="field">
                Correo
                <input className="input" name="email" type="email" required />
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
              <label className="field">
                Rol
                {roleSelect({ name: "role", defaultValue: "member" })}
                <FieldError message={adding.error?.field("role")} />
              </label>
              <ActionButton
                type="submit"
                className="btn-primary h-[38px] xl:mt-[26px]"
                pending={adding.pending}
                pendingLabel="Agregando…"
                icon={<UserPlus className="size-4" aria-hidden="true" />}
              >
                Agregar
              </ActionButton>
            </form>
            {adding.error && Object.keys(adding.error.errors).length === 0 && (
              <p className="error-text mt-3">{adding.error.message}</p>
            )}
          </Panel>
        </div>
      )}
    </div>
  );
}

export default function UsersPage() {
  return (
    <RequirePermission permission="users.view">
      <UsersScreen />
    </RequirePermission>
  );
}
