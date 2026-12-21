import createClient, { type Middleware } from "openapi-fetch";

import { rootDomain, tenantSlugFromHost } from "@/lib/tenant";

import type { components, paths } from "./schema";

export type Schemas = components["schemas"];

const TOKEN_KEY = "crm.token";

/**
 * Sanctum token. Each subdomain (and each own domain) is its own origin, so a
 * session belongs to one tenant's front (or to the admin panel).
 */
export const tokenStore = {
  get(): string | null {
    try {
      return window.localStorage.getItem(TOKEN_KEY);
    } catch {
      return null;
    }
  },
  set(token: string): void {
    try {
      window.localStorage.setItem(TOKEN_KEY, token);
    } catch {
      // Private mode: the session lasts until the tab is closed.
    }
  },
  clear(): void {
    try {
      window.localStorage.removeItem(TOKEN_KEY);
    } catch {
      // Nothing to clear.
    }
  },
};

export function apiBaseUrl(): string {
  return `${process.env.NEXT_PUBLIC_API_URL ?? "http://api.localhost"}/api`;
}

/** The company of the own domain the front is open on, once CustomDomainGate resolved it. */
let customDomainSlug: string | null = null;

export function setCustomDomainSlug(slug: string | null): void {
  customDomainSlug = slug;
}

/**
 * The tenant of the subdomain (or verified own domain) the front is open on;
 * null in the browser only when the page is on neither.
 */
export function currentTenantSlug(): string | null {
  return typeof window === "undefined" ? null : (tenantSlugFromHost(window.location.host, rootDomain()) ?? customDomainSlug);
}

/**
 * Header parameters for the tenant API routes (X-Tenant is required in the OpenAPI document).
 */
export function tenantParams(): { header: { "X-Tenant": string } } {
  return { header: { "X-Tenant": currentTenantSlug() ?? "" } };
}

/** Small typed escape hatch for endpoints added before the OpenAPI artifact is regenerated. */
export async function requestApi<T>(path: string, init: RequestInit = {}): Promise<T> {
  const headers = new Headers(init.headers);
  headers.set("Accept", "application/json");
  headers.set("X-Tenant", currentTenantSlug() ?? "");
  const token = tokenStore.get();
  if (token) headers.set("Authorization", `Bearer ${token}`);
  if (typeof init.body === "string" && !headers.has("Content-Type")) headers.set("Content-Type", "application/json");

  const response = await fetch(`${apiBaseUrl()}${path}`, { ...init, headers });
  if (response.status === 401) tokenStore.clear();
  if (response.status === 204) return undefined as T;

  const payload: unknown = await response.json().catch(() => ({}));
  if (!response.ok) {
    const body = payload as { message?: string; errors?: Record<string, string[]> };
    throw new ApiError(body.message ?? `Error ${response.status}`, response.status, body.errors ?? {});
  }

  return payload as T;
}

/** Downloads a file; pass `init` (method and JSON body) for files built from a POST. */
export async function downloadApi(path: string, filename: string, init: RequestInit = {}): Promise<void> {
  const headers = new Headers({ Accept: "application/octet-stream", "X-Tenant": currentTenantSlug() ?? "" });
  const token = tokenStore.get();
  if (token) headers.set("Authorization", `Bearer ${token}`);
  if (typeof init.body === "string") {
    // JSON first, so validation errors come back as JSON instead of a redirect.
    headers.set("Accept", "application/json, text/csv, application/octet-stream");
    headers.set("Content-Type", "application/json");
  }
  const response = await fetch(`${apiBaseUrl()}${path}`, { ...init, headers });
  if (response.status === 401) tokenStore.clear();
  if (!response.ok) {
    const body = (await response.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string[]> };
    throw new ApiError(body.message ?? `Error ${response.status}`, response.status, body.errors ?? {});
  }
  const href = URL.createObjectURL(await response.blob());
  const link = document.createElement("a");
  link.href = href;
  link.download = filename;
  link.click();
  URL.revokeObjectURL(href);
}

const auth: Middleware = {
  onRequest({ request }) {
    request.headers.set("Accept", "application/json");

    const token = tokenStore.get();
    if (token) {
      request.headers.set("Authorization", `Bearer ${token}`);
    }

    return request;
  },
  onResponse({ response }) {
    if (response.status === 401) {
      tokenStore.clear();
    }

    return response;
  },
};

export const api = createClient<paths>({ baseUrl: apiBaseUrl() });
api.use(auth);

/**
 * Error with the API message and, for 422, the field errors.
 */
export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly errors: Record<string, string[]> = {},
  ) {
    super(message);
  }

  field(name: string): string | undefined {
    return this.errors[name]?.[0];
  }
}

type Result<T> = { data?: T; error?: unknown; response: Response };

/**
 * Returns the data of an openapi-fetch result, or throws ApiError.
 */
export function unwrap<T>(result: Result<T>): T {
  if (result.error !== undefined || result.data === undefined) {
    const body = (result.error ?? {}) as { message?: string; errors?: Record<string, string[]> };

    throw new ApiError(body.message ?? `Error ${result.response.status}`, result.response.status, body.errors ?? {});
  }

  return result.data;
}

/**
 * Message to show the user for any failure: the first field error of a 422,
 * the API message, or a plain sentence when the server could not be reached.
 */
export function errorMessage(error: unknown, fallback = "Algo falló. Intenta de nuevo."): string {
  if (error instanceof ApiError) {
    return Object.values(error.errors)[0]?.[0] ?? error.message;
  }

  if (error instanceof TypeError) {
    // fetch() rejects with a TypeError when the network or CORS fails.
    return "No se pudo conectar con el servidor. Revisa tu conexión e intenta de nuevo.";
  }

  return fallback;
}
