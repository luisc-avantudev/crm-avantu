"use client";

import { Save } from "lucide-react";
import type { FormEvent } from "react";

import { useTenantSession } from "@/components/session";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Select } from "@/components/ui/Select";
import { NewPasswordField } from "@/components/users/NewPasswordField";
import { api, type Schemas, tenantParams, unwrap } from "@/lib/api/client";
import { roleLabel } from "@/lib/labels";
import { useAction } from "@/lib/useAction";
import { ACCESS_OPTIONS } from "@/lib/users";

type User = Schemas["UserResource"];

/** Edits a person of the company: name, email, role and access. Render it only while a person is being edited. */
export function EditMemberModal({
  user,
  roles,
  onClose,
  onSaved,
}: {
  user: User;
  roles: string[];
  onClose: () => void;
  onSaved: () => Promise<void>;
}) {
  const { me, tenant, reload } = useTenantSession();
  const saving = useAction();
  const isSelf = user.id === me.id;
  // The API applies the same rule: one company can't rename an account used in another.
  const accountLocked = user.shared_account && !isSelf && !me.is_superadmin;
  const allowedDomains = (tenant.allowed_email_domains ?? []).map((domain) => `@${domain}`);

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const name = String(form.get("name") ?? user.name);
    const password = String(form.get("password") ?? "");
    const active = form.get("active") === "1";

    const saved = await saving.run(
      async () => {
        unwrap(
          await api.PATCH("/users/{user}", {
            params: { ...tenantParams(), path: { user: user.id } },
            body: {
              ...(accountLocked ? {} : { name, email: String(form.get("email")), ...(password ? { password } : {}) }),
              ...(isSelf ? {} : { role: String(form.get("role")), ...(active === user.active ? {} : { active }) }),
            },
          }),
        );
      },
      { success: `Se guardaron los cambios de ${name}.`, fallback: "No se pudieron guardar los cambios." },
    );

    if (saved) {
      onClose();
      await (isSelf ? Promise.all([onSaved(), reload()]) : onSaved());
    }
  }

  return (
    <Modal open onClose={onClose} busy={saving.pending} title="Editar persona" description={user.email}>
      <form className="grid gap-4 sm:grid-cols-2" onSubmit={save}>
        <label className="field sm:col-span-2">
          Nombre
          <input className="input" name="name" required maxLength={255} defaultValue={user.name} disabled={accountLocked} />
          <FieldError message={saving.error?.field("name")} />
        </label>
        <label className="field sm:col-span-2">
          Correo
          <input
            className="input"
            name="email"
            type="email"
            required
            maxLength={255}
            defaultValue={user.email}
            disabled={accountLocked}
          />
          {accountLocked ? (
            <span className="text-xs font-normal text-muted">
              Esta persona usa la misma cuenta fuera de esta empresa: solo ella o el administrador de la plataforma pueden cambiar
              su nombre, correo y contraseña.
            </span>
          ) : (
            <span className="text-xs font-normal text-muted">
              Es el correo con el que ingresa.
              {allowedDomains.length > 0 && ` Esta empresa solo permite correos ${allowedDomains.join(", ")}.`}
            </span>
          )}
          <FieldError message={saving.error?.field("email")} />
        </label>
        {!isSelf && !accountLocked && <NewPasswordField error={saving.error?.field("password")} />}
        {!isSelf && (
          <>
            <label className="field">
              Rol
              <Select
                aria-label="Rol"
                name="role"
                defaultValue={user.roles?.[0] ?? "member"}
                options={roles.map((role) => ({ value: role, label: roleLabel(role) }))}
              />
              <FieldError message={saving.error?.field("role")} />
            </label>
            <label className="field">
              Acceso a la empresa
              <Select
                aria-label="Acceso a la empresa"
                name="active"
                defaultValue={user.active ? "1" : "0"}
                options={ACCESS_OPTIONS}
              />
              <span className="text-xs font-normal text-muted">
                Sin acceso no puede entrar, pero conserva su rol y su historial.
              </span>
              <FieldError message={saving.error?.field("active")} />
            </label>
          </>
        )}
        <div className="sm:col-span-2">
          <ModalActions error={saving.error && Object.keys(saving.error.errors).length === 0 ? saving.error.message : null}>
            <button type="button" className="btn-secondary" disabled={saving.pending} onClick={onClose}>
              Cancelar
            </button>
            <ActionButton
              type="submit"
              pending={saving.pending}
              pendingLabel="Guardando…"
              icon={<Save className="size-4" aria-hidden="true" />}
            >
              Guardar
            </ActionButton>
          </ModalActions>
        </div>
      </form>
    </Modal>
  );
}
