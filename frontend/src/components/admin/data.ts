"use client";

import { createContext, useCallback, useContext, useEffect, useState } from "react";
import { toast } from "sonner";

import type { Me } from "@/components/session";
import { api, errorMessage, requestApi, type Schemas, unwrap } from "@/lib/api/client";
import { daysUntil, type PackSummary, type PlanCatalogEntry, type Subscription } from "@/lib/saas";

export type Tenant = Schemas["AdminTenantResource"];
export type Plan = Schemas["StoreTenantRequest"]["plan"];
export type Plans = { plans: string[]; modules: string[]; default: string; currency: string; catalog: PlanCatalogEntry[] };

/** The platform is billed from Colombia, so amounts and dates use its settings. */
export const REGIONAL = { locale: "es-CO", timezone: "America/Bogota" };

export const subscriptionOf = (tenant: Tenant) => (tenant.subscription ?? null) as Subscription | null;

/** Monthly equivalent of a subscription price, for the recurring revenue figure. */
export const monthly = (subscription: Subscription) => (subscription.billing_cycle === "yearly" ? subscription.price / 12 : subscription.price);

/** The signed-in superadmin, shared by the panel's pages. */
export type AdminSession = { me: Me; reload: () => Promise<void> };

export const AdminSessionContext = createContext<AdminSession | null>(null);

export function useAdminSession(): AdminSession {
  const session = useContext(AdminSessionContext);
  if (session === null) {
    throw new Error("useAdminSession must be used inside AdminShell");
  }
  return session;
}

/** Platform figures computed from the tenant list (no extra request). */
export function platformSummary(tenants: readonly Tenant[], now: Date = new Date()) {
  const subscriptions = tenants.map(subscriptionOf).filter((subscription): subscription is Subscription => subscription !== null);
  const onboarded = tenants.filter((tenant) => tenant.onboarding_completed_at !== null);
  const minutes = tenants.map((tenant) => tenant.onboarding_minutes).filter((value): value is number => value !== null);

  return {
    tenants: tenants.length,
    upToDate: subscriptions.filter((subscription) => subscription.status === "active").length,
    trials: subscriptions.filter((subscription) => subscription.status === "trialing").length,
    inArrears: subscriptions.filter((subscription) => subscription.status === "past_due" || subscription.status === "suspended").length,
    mrr: subscriptions
      .filter((subscription) => subscription.status === "active" || subscription.status === "past_due")
      .reduce((total, subscription) => total + monthly(subscription), 0),
    onboarded: onboarded.length,
    onboardingPending: tenants.length - onboarded.length,
    medianMinutes: median(minutes),
    underAnHour: minutes.filter((value) => value < 60).length,
    /** Tenants that need a follow-up: in arrears, suspended, or a trial ending within 7 days. */
    attention: tenants
      .map((tenant) => ({ tenant, reason: attentionReason(tenant, now) }))
      .filter((entry): entry is { tenant: Tenant; reason: string } => entry.reason !== null),
  };
}

function median(values: number[]): number | null {
  if (values.length === 0) return null;
  const sorted = [...values].sort((a, b) => a - b);
  const middle = Math.floor(sorted.length / 2);
  return sorted.length % 2 === 0 ? Math.round((sorted[middle - 1]! + sorted[middle]!) / 2) : sorted[middle]!;
}

export function attentionReason(tenant: Tenant, now: Date = new Date()): string | null {
  const subscription = subscriptionOf(tenant);
  if (subscription?.status === "suspended" || tenant.status === "suspended") return "Suspendida";
  if (subscription?.status === "past_due") {
    const days = subscription.suspends_on ? daysUntil(subscription.suspends_on, now) : null;
    return days !== null && days > 0 ? `En mora · se suspende en ${days === 1 ? "1 día" : `${days} días`}` : "En mora";
  }
  if (subscription?.status === "trialing" && subscription.trial_ends_at) {
    const days = daysUntil(subscription.trial_ends_at, now);
    if (days <= 7) return days <= 0 ? "La prueba terminó" : `La prueba termina en ${days === 1 ? "1 día" : `${days} días`}`;
  }
  return null;
}

/** Tenants, plan catalog and industry packs, as the superadmin pages use them. */
export function useAdminData({ catalog = true }: { catalog?: boolean } = {}) {
  const [tenants, setTenants] = useState<Tenant[] | null>(null);
  const [plans, setPlans] = useState<Plans | null>(null);
  const [packs, setPacks] = useState<PackSummary[]>([]);
  const [loadFailed, setLoadFailed] = useState(false);

  const load = useCallback(async () => {
    try {
      const result = unwrap(await api.GET("/admin/tenants", { params: { query: { per_page: 100 } } }));
      setTenants(result.data);
      setLoadFailed(false);
    } catch (caught) {
      setLoadFailed(true);
      toast.error(errorMessage(caught, "No se pudieron cargar las empresas."));
    }
  }, []);

  const loadCatalog = useCallback(async () => {
    try {
      setPlans(await requestApi<Plans>("/admin/plans"));
      setPacks((await requestApi<{ data: PackSummary[] }>("/admin/industry-packs")).data);
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudieron cargar los planes y paquetes."));
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
    if (catalog) void loadCatalog();
  }, [load, loadCatalog, catalog]);

  return { tenants, plans, packs, loadFailed, load, loadCatalog };
}
