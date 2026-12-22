"use client";

import { Save } from "lucide-react";
import type { FormEvent } from "react";

import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Select } from "@/components/ui/Select";
import { NewPasswordField } from "@/components/users/NewPasswordField";
import { requestApi, type Schemas } from "@/lib/api/client";
import { ROLE_LABELS } from "@/lib/labels";
import { useAction } from "@/lib/useAction";
import { ACCESS_OPTIONS } from "@/lib/users";

type AdminUser = Schemas["AdminUserResource"];

const ROLE_OPTIONS = Object.entries(ROLE_LABELS).map(([value, label]) => ({ value, label }));

/** The platform administrator edits an account, and its role and access in each company. */
export function EditUserModal({
  user,
  isSelf,
  onClose,
  onSaved,
}: {
  user: AdminUser;
  isSelf: boolean;
  onClose: () => void;
  onSaved: () => Promise<void>;
}) {
  const saving = useAction();

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const name = String(form.get("name"));
    const password = String(form.get("password") ?? "");

    const saved = await saving.run(
      () =>
        requestApi(`/admin/users/${user.id}`, {
          method: "PATCH",
          body: JSON.stringify({
            name,
            email: String(form.get("email")),
            ...(password ? { password } : {}),
            ...(isSelf ? {} : { active: form.get("active") === "1" }),
            tenants: user.tenants.map((tenant) => {
              const role = String(form.get(`role-${tenant.id}`) ?? "");
              return { id: tenant.id, ...(role ? { role } : {}), active: form.get(`active-${tenant.id}`) === "1" };
            }),
          }),
        }),
      { success: `Se guardaron los cambios de ${name}.`, fallback: "No se pudieron guardar los cambios." },
    );

    if (saved) {
      onClose();
      await onSaved();
    }
  }

  return (
    <Modal open onClose={onClose} busy={saving.pending} size="lg" title="Editar usuario" description={user.email}>
      <form className="grid gap-4 sm:grid-cols-2" onSubmit={save}>
        <label className="field">
          Nombre
          <input className="input" name="name" required maxLength={255} defaultValue={user.name} />
          <FieldError message={saving.error?.field("name")} />
        </label>
        <label className="field">
          Correo
          <input className="input" name="email" type="email" required maxLength={255} defaultValue={user.email} />
          <FieldError message={saving.error?.field("email")} />
        </label>
        {!isSelf && <NewPasswordField error={saving.error?.field("password")} />}
        {!isSelf && (
          <label className="field sm:col-span-2">
            Cuenta
            <Select aria-label="Cuenta" name="active" defaultValue={user.active ? "1" : "0"} options={ACCESS_OPTIONS} />
            <span className="text-xs font-normal text-muted">
              Sin acceso se cierran sus sesiones y no puede ingresar a ninguna empresa.
            </span>
            <FieldError message={saving.error?.field("active")} />
          </label>
        )}

        {user.tenants.length > 0 && (
          <fieldset className="space-y-3 sm:col-span-2">
            <legend className="mb-2 text-sm font-semibold text-ink">Empresas</legend>
            {user.tenants.map((tenant, index) => (
              <div
                key={tenant.id}
                className="grid items-center gap-3 rounded-xl border border-line px-4 py-3 sm:grid-cols-[1fr_11rem_9rem]"
              >
                <span className="text-sm font-medium">{tenant.name}</span>
                <Select
                  aria-label={`Rol en ${tenant.name}`}
                  name={`role-${tenant.id}`}
                  defaultValue={tenant.role ?? ""}
                  placeholder="Sin rol"
                  options={ROLE_OPTIONS}
                />
                <Select
                  aria-label={`Acceso a ${tenant.name}`}
                  name={`active-${tenant.id}`}
                  defaultValue={tenant.active ? "1" : "0"}
                  options={ACCESS_OPTIONS}
                />
                {["id", "role", "active"].map((field) => {
                  const message = saving.error?.field(`tenants.${index}.${field}`);
                  return message ? (
                    <div key={field} className="sm:col-span-3">
                      <FieldError message={message} />
                    </div>
                  ) : null;
                })}
              </div>
            ))}
          </fieldset>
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
