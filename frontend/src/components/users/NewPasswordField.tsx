import { FieldError } from "@/components/ui/feedback";
import { PasswordInput } from "@/components/ui/PasswordInput";

/** Optional new password when editing someone else's account; empty keeps the current one. */
export function NewPasswordField({ error }: { error?: string }) {
  return (
    <div className="field sm:col-span-2">
      <label htmlFor="new-password">Nueva contraseña (opcional)</label>
      <PasswordInput
        id="new-password"
        name="password"
        autoComplete="new-password"
        minLength={8}
        maxLength={255}
        placeholder="Déjala en blanco para no cambiarla"
      />
      <span className="text-xs font-normal text-muted">
        Mínimo 8 caracteres. Al guardarla se cierran sus sesiones: compártele la nueva para que ingrese.
      </span>
      <FieldError message={error} />
    </div>
  );
}
