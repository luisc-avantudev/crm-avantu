/**
 * The tenant menu. Each entry can require a permission (spatie, per tenant)
 * and/or a module (Pennant feature); the API returns both in GET /tenant.
 * Entries are grouped in sections, drawn as collapsible groups in the sidebar.
 */
export type NavIcon =
  | "home"
  | "users"
  | "audit"
  | "settings"
  | "retail"
  | "sales"
  | "analytics"
  | "security"
  | "companies";

export type NavItem = {
  href: string;
  label: string;
  section: string;
  icon: NavIcon;
  permission?: string;
  feature?: string;
};

export type NavSection = {
  title: string;
  items: NavItem[];
};

export type Access = {
  permissions: readonly string[];
  features: Readonly<Record<string, boolean>>;
};

export const TENANT_NAV: readonly NavItem[] = [
  { href: "/", label: "Inicio", section: "Trabajo", icon: "home" },
  // Modules: the screens arrive in later phases; the menu already follows the flags.
  { href: "/retail", label: "Retail y recurrencia", section: "Módulos", icon: "retail", feature: "b2c" },
  { href: "/ventas", label: "Ventas B2B", section: "Módulos", icon: "sales", feature: "b2b" },
  { href: "/analitica", label: "Analítica", section: "Módulos", icon: "analytics", feature: "analytics" },
  { href: "/usuarios", label: "Usuarios", section: "Administración", icon: "users", permission: "users.view" },
  { href: "/auditoria", label: "Auditoría", section: "Administración", icon: "audit", permission: "audit.view" },
  { href: "/configuracion", label: "Configuración", section: "Administración", icon: "settings", permission: "settings.manage" },
  { href: "/seguridad", label: "Mi seguridad", section: "Mi cuenta", icon: "security" },
];

export const ADMIN_NAV: readonly NavItem[] = [
  { href: "/admin", label: "Empresas", section: "Plataforma", icon: "companies" },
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

/** Groups entries by section, keeping the order in which sections first appear. */
export function groupNavItems(items: readonly NavItem[]): NavSection[] {
  const sections: NavSection[] = [];

  for (const item of items) {
    const section = sections.find((candidate) => candidate.title === item.section);
    if (section) {
      section.items.push(item);
    } else {
      sections.push({ title: item.section, items: [item] });
    }
  }

  return sections;
}

/** Whether an entry is the current page; "/" only matches itself. */
export function isActive(href: string, pathname: string): boolean {
  return href === "/" || href === "/admin" ? pathname === href : pathname === href || pathname.startsWith(`${href}/`);
}
