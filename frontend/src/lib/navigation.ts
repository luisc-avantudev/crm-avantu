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
  | "companies"
  | "accounts"
  | "objects"
  | "upload"
  | "catalog"
  | "orders"
  | "repurchase"
  | "integrations"
  | "pipeline"
  | "leads"
  | "quotes"
  | "forecast"
  | "billing"
  | "onboarding"
  | "packs"
  | "forms"
  | "conversations"
  | "loyalty";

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
  { href: "/cuentas", label: "Cuentas", section: "Trabajo", icon: "accounts", permission: "accounts.view" },
  { href: "/objetos-personalizados", label: "Objetos y catálogos", section: "Trabajo", icon: "objects", permission: "accounts.view" },
  { href: "/catalogo", label: "Catálogo y precios", section: "Trabajo", icon: "catalog", permission: "accounts.view" },
  { href: "/ordenes", label: "Órdenes", section: "Trabajo", icon: "orders", permission: "accounts.view" },
  { href: "/formularios", label: "Formularios", section: "Trabajo", icon: "forms", permission: "accounts.view" },
  { href: "/inteligencia", label: "Inteligencia de compra", section: "Módulos", icon: "analytics", permission: "accounts.view", feature: "b2c" },
  { href: "/segmentos", label: "Segmentos", section: "Módulos", icon: "users", permission: "accounts.view", feature: "b2c" },
  { href: "/bandeja-comercial", label: "Bandeja comercial", section: "Trabajo", icon: "sales", permission: "accounts.view", feature: "b2c" },
  { href: "/conversaciones", label: "Conversaciones", section: "Trabajo", icon: "conversations", permission: "accounts.view", feature: "conversations" },
  { href: "/comunicaciones", label: "Comunicaciones", section: "Módulos", icon: "orders", permission: "accounts.view", feature: "b2c" },
  { href: "/recompra", label: "Recompra e inventario", section: "Módulos", icon: "repurchase", permission: "accounts.view", feature: "b2c" },
  { href: "/puntos", label: "Puntos", section: "Módulos", icon: "loyalty", permission: "accounts.view", feature: "loyalty" },
  { href: "/analitica", label: "Analítica", section: "Módulos", icon: "analytics", permission: "accounts.view", feature: "analytics" },
  { href: "/importaciones", label: "Importar datos", section: "Trabajo", icon: "upload", permission: "accounts.manage" },
  { href: "/ventas/oportunidades", label: "Oportunidades", section: "Ventas B2B", icon: "pipeline", permission: "accounts.view", feature: "b2b" },
  { href: "/ventas/leads", label: "Leads", section: "Ventas B2B", icon: "leads", permission: "accounts.view", feature: "b2b" },
  { href: "/ventas/cotizaciones", label: "Cotizaciones", section: "Ventas B2B", icon: "quotes", permission: "accounts.view", feature: "b2b" },
  { href: "/ventas/reportes", label: "Reportes de ventas", section: "Ventas B2B", icon: "forecast", permission: "accounts.view", feature: "b2b" },
  { href: "/usuarios", label: "Usuarios", section: "Administración", icon: "users", permission: "users.view" },
  { href: "/campos-personalizados", label: "Campos personalizados", section: "Administración", icon: "settings", permission: "accounts.manage" },
  { href: "/auditoria", label: "Auditoría", section: "Administración", icon: "audit", permission: "audit.view" },
  { href: "/integraciones", label: "Integraciones y API", section: "Administración", icon: "integrations", permission: "settings.manage" },
  { href: "/configuracion", label: "Configuración", section: "Administración", icon: "settings", permission: "settings.manage" },
  { href: "/suscripcion", label: "Suscripción", section: "Administración", icon: "billing", permission: "settings.manage" },
  { href: "/primeros-pasos", label: "Primeros pasos", section: "Administración", icon: "onboarding", permission: "settings.manage" },
  { href: "/seguridad", label: "Mi seguridad", section: "Mi cuenta", icon: "security" },
];

export const ADMIN_NAV: readonly NavItem[] = [
  { href: "/admin", label: "Resumen", section: "Plataforma", icon: "home" },
  { href: "/admin/empresas", label: "Empresas", section: "Plataforma", icon: "companies" },
  { href: "/admin/usuarios", label: "Usuarios", section: "Plataforma", icon: "users" },
  { href: "/admin/facturacion", label: "Facturación", section: "Ingresos", icon: "billing" },
  { href: "/admin/planes", label: "Planes y paquetes", section: "Ingresos", icon: "packs" },
  { href: "/admin/onboarding", label: "Onboarding", section: "Crecimiento", icon: "onboarding" },
  { href: "/admin/seguridad", label: "Mi seguridad", section: "Mi cuenta", icon: "security" },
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
