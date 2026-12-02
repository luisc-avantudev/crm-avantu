export const ROLE_LABELS: Record<string, string> = { owner: "Propietario", admin: "Administrador", member: "Miembro" };

export function roleLabel(role: string): string {
  return ROLE_LABELS[role] ?? role;
}
