/**
 * The tenant menu. Each entry can require a permission (spatie, per tenant)
 * and/or a module (Pennant feature); the API returns both in GET /tenant.
 */
export type NavItem = {
  href: string;
  label: string;
  permission?: string;
  feature?: string;
};

export type Access = {
  permissions: readonly string[];
  features: Readonly<Record<string, boolean>>;
};

export const TENANT_NAV: readonly NavItem[] = [
  { href: "/", label: "Inicio" },
  { href: "/usuarios", label: "Usuarios", permission: "users.view" },
  { href: "/auditoria", label: "Auditoría", permission: "audit.view" },
  { href: "/configuracion", label: "Configuración", permission: "settings.manage" },
  // Modules: the screens arrive in later phases; the menu already follows the flags.
  { href: "/retail", label: "Retail y recurrencia", feature: "b2c" },
  { href: "/ventas", label: "Ventas B2B", feature: "b2b" },
  { href: "/analitica", label: "Analítica", feature: "analytics" },
  { href: "/seguridad", label: "Mi seguridad" },
];

export function can(access: Access, permission: string): boolean {
  return access.permissions.includes(permission);
}

export function visibleNavItems(items: readonly NavItem[], access: Access): NavItem[] {
  return items.filter(
    (item) =>
      (item.permission === undefined || can(access, item.permission)) &&
      (item.feature === undefined || access.features[item.feature] === true),
  );
}
