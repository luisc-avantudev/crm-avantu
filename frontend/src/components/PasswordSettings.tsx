"use client";

import { KeyRound } from "lucide-react";
import type { FormEvent } from "react";

import { requestApi } from "@/lib/api/client";
import { useAction } from "@/lib/useAction";

import { ActionButton, FieldError } from "./ui/feedback";
import { Panel } from "./ui/PageHeader";
import { PasswordInput } from "./ui/PasswordInput";

/** The signed-in person changes their own password. */
export function PasswordSettings() {
  const saving = useAction();

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const formElement = event.currentTarget;
    const form = new FormData(formElement);

    const saved = await saving.run(
      () =>
        requestApi<void>("/me/password", {
          method: "PUT",
          body: JSON.stringify({
            current_password: String(form.get("current_password")),
            password: String(form.get("password")),
            password_confirmation: String(form.get("password_confirmation")),
          }),
        }),
      { success: "Contraseña cambiada. Se cerraron tus otras sesiones.", fallback: "No se pudo cambiar la contraseña." },
    );

    if (saved) formElement.reset();
  }

  return (
    <Panel title="Contraseña" description="Cámbiala cuando quieras. Se cierran tus sesiones en otros equipos.">
      <form className="max-w-md space-y-4" onSubmit={save}>
        <div className="field">
          <label htmlFor="current-password">Contraseña actual</label>
          <PasswordInput id="current-password" name="current_password" autoComplete="current-password" required />
          <FieldError message={saving.error?.field("current_password")} />
        </div>
        <div className="field">
          <label htmlFor="new-password">Contraseña nueva</label>
          <PasswordInput id="new-password" name="password" autoComplete="new-password" minLength={8} maxLength={255} required />
          <span className="text-xs font-normal text-muted">Mínimo 8 caracteres.</span>
          <FieldError message={saving.error?.field("password")} />
        </div>
        <div className="field">
          <label htmlFor="confirm-password">Repite la contraseña nueva</label>
          <PasswordInput id="confirm-password" name="password_confirmation" autoComplete="new-password" required />
        </div>
        <ActionButton
          type="submit"
          pending={saving.pending}
          pendingLabel="Cambiando…"
          icon={<KeyRound className="size-4" aria-hidden="true" />}
        >
          Cambiar contraseña
        </ActionButton>
      </form>
    </Panel>
  );
}
