"use client";

import { UserPlus } from "lucide-react";
import { type FormEvent, useCallback, useEffect, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { api, ApiError, type Schemas, tenantParams, unwrap } from "@/lib/api/client";
import { ROLE_LABELS } from "@/lib/labels";

type User = Schemas["UserResource"];

function UsersScreen() {
  const { me } = useTenantSession();
  const canManage = useCan("users.manage");
  const [users, setUsers] = useState<User[]>([]);
  const [roles, setRoles] = useState<string[]>([]);
  const [error, setError] = useState<ApiError | null>(null);

  const load = useCallback(async () => {
    const result = unwrap(await api.GET("/users", { params: { ...tenantParams(), query: { per_page: 100 } } }));
    setUsers(result.data);
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
    if (canManage) {
      void api.GET("/roles", { params: tenantParams() }).then(unwrap).then((result) => setRoles(result.data.map((role) => role.name)));
    }
  }, [load, canManage]);

  async function run(action: () => Promise<unknown>) {
    setError(null);
    try {
      await action();
      await load();
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : new ApiError("Algo falló.", 0));
    }
  }

  function add(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const formElement = event.currentTarget;
    const form = new FormData(formElement);
    void run(async () => {
      unwrap(
        await api.POST("/users", {
          params: tenantParams(),
          body: {
            email: String(form.get("email")),
            name: String(form.get("name") || "") || null,
            password: String(form.get("password") || "") || null,
            role: String(form.get("role")),
          },
        }),
      );
      formElement.reset();
    });
  }

  const roleSelect = (props: { value?: string; defaultValue?: string; name?: string; onChange?: (role: string) => void }) => (
    <select
      className="input w-auto min-w-36 py-1.5"
      name={props.name}
      value={props.value}
      defaultValue={props.defaultValue}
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

  return (
    <div className="space-y-6">
      <PageHeader title="Usuarios" description="Personas con acceso al CRM de tu empresa y su rol." />

      {error && <Notice tone="error">{Object.values(error.errors)[0]?.[0] ?? error.message}</Notice>}

      <Panel title="Personas con acceso" description={`${users.length} ${users.length === 1 ? "persona" : "personas"}`} bodyClassName="overflow-x-auto">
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
            {users.map((user) => (
              <tr key={user.id}>
                <td className="font-medium">{user.name}</td>
                <td className="text-muted">{user.email}</td>
                <td>
                  {canManage && user.id !== me.id
                    ? roleSelect({
                        value: user.roles?.[0] ?? "",
                        onChange: (role) =>
                          void run(async () =>
                            unwrap(
                              await api.PATCH("/users/{user}", {
                                params: { ...tenantParams(), path: { user: user.id } },
                                body: { role },
                              }),
                            ),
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
                      <button
                        type="button"
                        className="btn-danger px-3 py-1.5"
                        onClick={() =>
                          void run(async () => {
                            const { error: failed, response } = await api.DELETE("/users/{user}", {
                              params: { ...tenantParams(), path: { user: user.id } },
                            });
                            if (failed !== undefined || !response.ok) {
                              unwrap({ error: failed ?? {}, response });
                            }
                          })
                        }
                      >
                        Quitar
                      </button>
                    )}
                  </td>
                )}
              </tr>
            ))}
          </tbody>
        </table>
      </Panel>

      {canManage && (
        <div id="nuevo" className="scroll-mt-24">
          <Panel title="Agregar persona" description="Si el correo ya tiene cuenta, solo se le da acceso a esta empresa.">
            <form className="grid gap-4 sm:grid-cols-2 xl:grid-cols-[1.3fr_1fr_1fr_auto_auto] xl:items-end" onSubmit={add}>
              <label className="field">
                Correo
                <input className="input" name="email" type="email" required />
              </label>
              <label className="field">
                Nombre (si es nuevo)
                <input className="input" name="name" />
              </label>
              <label className="field">
                Contraseña (si es nuevo)
                <input className="input" name="password" type="password" autoComplete="new-password" />
              </label>
              <label className="field">
                Rol
                {roleSelect({ name: "role", defaultValue: "member" })}
              </label>
              <button className="btn-primary h-[38px]" type="submit">
                <UserPlus className="size-4" aria-hidden="true" />
                Agregar
              </button>
            </form>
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
