/**
 * Resolves the tenant slug from the request host.
 *
 *   holanda-pets.crm.com   -> "holanda-pets"
 *   demo.localhost:3000    -> "demo"
 *   crm.com / localhost    -> null (no tenant)
 *
 * The slug is sent to the API in the X-Tenant header.
 */
const RESERVED_SUBDOMAINS = new Set(["www", "api", "app", "admin"]);

const SLUG_PATTERN = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;

export function tenantSlugFromHost(host: string | null | undefined, rootDomain: string): string | null {
  if (!host) {
    return null;
  }

  const hostname = host.trim().toLowerCase().replace(/:\d+$/, "");
  const root = rootDomain.trim().toLowerCase().replace(/:\d+$/, "");

  if (hostname === root || !hostname.endsWith(`.${root}`)) {
    return null;
  }

  const subdomain = hostname.slice(0, -(root.length + 1));

  if (subdomain.includes(".") || RESERVED_SUBDOMAINS.has(subdomain) || !SLUG_PATTERN.test(subdomain)) {
    return null;
  }

  return subdomain;
}

/**
 * Whether the host is the superadmin panel (admin.{root}).
 */
export function isAdminHost(host: string | null | undefined, rootDomain: string): boolean {
  if (!host) {
    return false;
  }

  const hostname = host.trim().toLowerCase().replace(/:\d+$/, "");
  const root = rootDomain.trim().toLowerCase().replace(/:\d+$/, "");

  return hostname === `admin.${root}`;
}

export function rootDomain(): string {
  return process.env.NEXT_PUBLIC_ROOT_DOMAIN ?? "localhost";
}
