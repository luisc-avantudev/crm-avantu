import type { Option } from "@/lib/options";

/** Whether a person can enter, as a select: "1" with access, "0" without. */
export const ACCESS_OPTIONS: Option[] = [
  { value: "1", label: "Activo" },
  { value: "0", label: "Sin acceso" },
];

/**
 * Whether the signed-in person may edit or remove a member: only an owner
 * (or platform support) manages owners. The API applies the same rule.
 */
export function canManageMember(actor: { roles: string[]; superadmin: boolean }, member: { roles?: string[] }): boolean {
  return actor.superadmin || actor.roles.includes("owner") || !(member.roles ?? []).includes("owner");
}

/** Roles the signed-in person may give: only an owner makes someone an owner. */
export function assignableRoles(actor: { roles: string[]; superadmin: boolean }, roles: string[]): string[] {
  return actor.superadmin || actor.roles.includes("owner") ? roles : roles.filter((role) => role !== "owner");
}
