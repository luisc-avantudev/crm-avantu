"use client";

import { type FormEvent, useCallback, useEffect, useState } from "react";

import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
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

  return (
    <>
      <h1>Usuarios</h1>

      {canManage && (
        <form className="inline" onSubmit={add}>
          <label>
            Correo
            <input name="email" type="email" required />
          </label>
          <label>
            Nombre (si es nuevo)
            <input name="name" />
          </label>
          <label>
            Contraseña (si es nuevo)
            <input name="password" type="password" autoComplete="new-password" />
          </label>
          <label>
            Rol
            <select name="role" defaultValue="member" key={roles.join(",")}>
              {roles.map((role) => (
                <option key={role} value={role}>
                  {ROLE_LABELS[role] ?? role}
                </option>
              ))}
            </select>
          </label>
          <button className="primary" type="submit">
            Agregar
          </button>
        </form>
      )}

      {error && <p className="error">{Object.values(error.errors)[0]?.[0] ?? error.message}</p>}

      <h2>Personas con acceso</h2>
      <table>
        <thead>
          <tr>
            <th>Nombre</th>
            <th>Correo</th>
            <th>Rol</th>
            <th>2FA</th>
            {canManage && <th />}
          </tr>
        </thead>
        <tbody>
          {users.map((user) => (
            <tr key={user.id}>
              <td>{user.name}</td>
              <td>{user.email}</td>
              <td>
                {canManage && user.id !== me.id ? (
                  <select
                    value={user.roles?.[0] ?? ""}
                    onChange={(event) =>
                      void run(async () =>
                        unwrap(
                          await api.PATCH("/users/{user}", {
                            params: { ...tenantParams(), path: { user: user.id } },
                            body: { role: event.target.value },
                          }),
                        ),
                      )
                    }
                  >
                    {roles.map((role) => (
                      <option key={role} value={role}>
                        {ROLE_LABELS[role] ?? role}
                      </option>
                    ))}
                  </select>
                ) : (
                  (user.roles ?? []).map((role) => ROLE_LABELS[role] ?? role).join(", ")
                )}
              </td>
              <td>{user.two_factor_enabled ? "Sí" : "No"}</td>
              {canManage && (
                <td>
                  {user.id !== me.id && (
                    <button
                      type="button"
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
    </>
  );
}

export default function UsersPage() {
  return (
    <RequirePermission permission="users.view">
      <UsersScreen />
    </RequirePermission>
  );
}
