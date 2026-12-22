"use client";

import { Pencil, ShieldCheck } from "lucide-react";
import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { REGIONAL, useAdminData, useAdminSession } from "@/components/admin/data";
import { EditUserModal } from "@/components/admin/EditUserModal";
import { SkeletonRows } from "@/components/ui/feedback";
import { PageHeader, Panel } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi, type Schemas } from "@/lib/api/client";
import { formatDate } from "@/lib/format";
import { roleLabel } from "@/lib/labels";

type AdminUser = Schemas["AdminUserResource"];
type Meta = { current_page: number; last_page: number; total: number };

const ROLE_FILTERS = [
  { value: "", label: "Todos los usuarios" },
  { value: "superadmin", label: "Solo superadministradores" },
];

/**
 * Every user of the platform and the companies each one belongs to.
 * Accounts are edited here, with their role and access in each company; people are invited inside each company.
 */
export default function AdminUsersPage() {
  const { me, reload } = useAdminSession();
  const { tenants } = useAdminData({ catalog: false });
  const [users, setUsers] = useState<AdminUser[] | null>(null);
  const [meta, setMeta] = useState<Meta | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState("");
  const [tenant, setTenant] = useState("");
  const [role, setRole] = useState("");
  const [editing, setEditing] = useState<AdminUser | null>(null);

  const load = useCallback(async () => {
    const params = new URLSearchParams({ page: String(page), per_page: "25" });
    if (search.trim()) params.set("search", search.trim());
    if (tenant) params.set("tenant", tenant);
    if (role === "superadmin") params.set("superadmin", "1");
    try {
      const result = await requestApi<{ data: AdminUser[]; meta: Meta }>(`/admin/users?${params}`);
      setUsers(result.data);
      setMeta(result.meta);
      setLoadFailed(false);
    } catch (caught) {
      setLoadFailed(true);
      toast.error(errorMessage(caught, "No se pudieron cargar los usuarios."));
    }
  }, [page, search, tenant, role]);

  useEffect(() => {
    const timer = window.setTimeout(() => void load(), search ? 300 : 0);
    return () => window.clearTimeout(timer);
  }, [load, search]);

  function filter<T>(set: (value: T) => void) {
    return (value: T) => {
      set(value);
      setPage(1);
    };
  }

  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Usuarios"
        description="Todas las personas con acceso a la plataforma y las empresas a las que pertenecen. Edita sus datos, su rol y su acceso."
      />

      <Panel className="screen-fill"
        title={meta ? `${meta.total} ${meta.total === 1 ? "usuario" : "usuarios"}` : "Usuarios"}
        bodyClassName="table-scroll"
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {loadFailed && (
              <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load()}>
                Reintentar
              </button>
            )}
            <input
              className="input w-64 py-1.5"
              type="search"
              placeholder="Buscar nombre o correo…"
              aria-label="Buscar usuarios"
              value={search}
              onChange={(event) => filter(setSearch)(event.target.value)}
            />
            <Select
              className="input w-52 py-1.5"
              aria-label="Filtrar por empresa"
              value={tenant}
              onChange={filter(setTenant)}
              options={[{ value: "", label: "Todas las empresas" }, ...(tenants ?? []).map((candidate) => ({ value: String(candidate.id), label: candidate.name }))]}
            />
            <Select className="input w-56 py-1.5" aria-label="Filtrar por tipo" value={role} onChange={filter(setRole)} options={ROLE_FILTERS} />
          </div>
        }
      >
        <table className="table">
          <thead>
            <tr>
              <th>Usuario</th>
              <th>Empresas</th>
              <th>Verificación en dos pasos</th>
              <th>Alta</th>
              <th className="w-0" />
            </tr>
          </thead>
          <tbody>
            {users === null && !loadFailed && <SkeletonRows columns={5} />}
            {users?.length === 0 && (
              <tr>
                <td colSpan={5} className="py-10 text-center text-muted">
                  Ningún usuario coincide con el filtro.
                </td>
              </tr>
            )}
            {users?.map((user) => (
              <tr key={user.id}>
                <td>
                  <p className="flex items-center gap-2 font-medium">
                    {user.name}
                    {user.is_superadmin && <span className="badge bg-brand-50 text-brand-700">Superadmin</span>}
                    {!user.active && <span className="badge bg-slate-100 text-slate-700">Sin acceso</span>}
                  </p>
                  <p className="text-xs text-muted">{user.email}</p>
                </td>
                <td>
                  {user.tenants.length === 0 ? (
                    <span className="text-xs text-muted">Sin empresa</span>
                  ) : (
                    <div className="flex flex-wrap gap-1.5">
                      {user.tenants.map((membership) => (
                        <span key={membership.id} className={`badge ${membership.status === "suspended" ? "bg-red-50 text-red-700" : "bg-slate-100 text-slate-700"}`}>
                          {membership.name}
                          {membership.role && ` · ${roleLabel(membership.role)}`}
                          {!membership.active && " · Sin acceso"}
                        </span>
                      ))}
                    </div>
                  )}
                </td>
                <td>
                  {user.two_factor_enabled ? (
                    <span className="inline-flex items-center gap-1.5 text-sm text-emerald-700">
                      <ShieldCheck className="size-4" aria-hidden="true" />
                      Activa
                    </span>
                  ) : (
                    <span className="text-sm text-muted">Sin activar</span>
                  )}
                </td>
                <td className="whitespace-nowrap">{user.created_at ? formatDate(user.created_at, { ...REGIONAL, currency: "COP" }) : "—"}</td>
                <td>
                  <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => setEditing(user)}>
                    <Pencil className="size-4" aria-hidden="true" />
                    Editar
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>

        {meta && meta.last_page > 1 && (
          <div className="flex items-center justify-between gap-3 border-t border-line px-6 py-3 text-sm text-muted">
            <span>
              Página {meta.current_page} de {meta.last_page}
            </span>
            <div className="flex gap-2">
              <button type="button" className="btn-secondary px-3 py-1.5" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                Anterior
              </button>
              <button type="button" className="btn-secondary px-3 py-1.5" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>
                Siguiente
              </button>
            </div>
          </div>
        )}
      </Panel>

      {editing && (
        <EditUserModal
          user={editing}
          isSelf={editing.id === me.id}
          onClose={() => setEditing(null)}
          onSaved={async () => {
            await Promise.all([load(), ...(editing.id === me.id ? [reload()] : [])]);
          }}
        />
      )}

      <p className="text-xs text-muted">
        Para invitar personas, entra a la empresa desde su subdominio. Las empresas están en{" "}
        <Link href="/admin/empresas" className="font-medium text-brand-700 hover:text-brand-900">
          Empresas
        </Link>
        .
      </p>
    </div>
  );
}
