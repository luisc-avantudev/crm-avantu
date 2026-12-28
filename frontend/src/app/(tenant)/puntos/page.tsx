"use client";

import { Settings } from "lucide-react";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { Suspense, useCallback, useEffect, useState } from "react";

import { EventsTab } from "@/components/loyalty/EventsTab";
import { LoyaltySettingsModal } from "@/components/loyalty/LoyaltySettingsModal";
import { MovementTable } from "@/components/loyalty/MovementTable";
import { RewardsTab } from "@/components/loyalty/RewardsTab";
import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { LoadingOverlay } from "@/components/ui/feedback";
import { Notice, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
import { Select } from "@/components/ui/Select";
import { Tabs } from "@/components/ui/Tabs";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatNumber } from "@/lib/format";
import { type Movement, MOVEMENT_LABELS, type Page } from "@/lib/loyalty";

type Movements = Page<Movement> & { summary: { earned: number; redeemed: number; balance: number } };

function MovementsTab() {
  const { tenant } = useTenantSession();
  const [result, setResult] = useState<Movements | null>(null);
  const [type, setType] = useState("");
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    try {
      setResult(await requestApi<Movements>(`/loyalty/movements?page=${page}${type ? `&type=${type}` : ""}`));
      setError("");
    } catch (caught) {
      setError(errorMessage(caught, "No se pudieron cargar los movimientos."));
    } finally {
      setLoading(false);
    }
  }, [page, type]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const totals = [
    { label: "Acumulados", value: result?.summary.earned },
    { label: "Redimidos", value: result?.summary.redeemed },
    { label: "Por redimir", value: result?.summary.balance },
  ];
  return (
    <Panel
      className="screen-fill"
      bodyClassName="screen-fill-body p-0"
      title="Movimientos"
      description="Para registrar puntos, abre la ficha del cliente y entra a la pestaña Puntos."
      actions={
        <div className="w-56">
          <Select
            aria-label="Filtrar por movimiento"
            options={[{ value: "", label: "Todos los movimientos" }, ...Object.entries(MOVEMENT_LABELS).map(([value, label]) => ({ value, label }))]}
            value={type}
            onChange={(value) => {
              setType(value);
              setPage(1);
            }}
          />
        </div>
      }
    >
      <dl className="flex shrink-0 flex-wrap gap-x-10 gap-y-3 border-b border-line bg-canvas/50 px-6 py-4">
        {totals.map((total) => (
          <div key={total.label}>
            <dt className="text-sm text-muted">{total.label}</dt>
            <dd className="font-display text-2xl font-semibold text-ink tabular-nums">{total.value === undefined ? "—" : formatNumber(total.value, tenant)}</dd>
          </div>
        ))}
      </dl>
      {error && (
        <p className="error-text px-6 pt-4" role="alert">
          {error}
        </p>
      )}
      <div className="table-scroll relative">
        <LoadingOverlay show={loading && result !== null} />
        <MovementTable showAccount movements={result?.data ?? (error ? [] : null)} empty="Todavía no hay movimientos de puntos." />
      </div>
      {result && <Pager page={page} lastPage={result.meta.last_page} total={result.meta.total} noun="movimientos" loading={loading} onPage={setPage} />}
    </Panel>
  );
}

function PointsScreen() {
  const { tenant } = useTenantSession();
  const canConfigure = useCan("settings.manage");
  const params = useSearchParams();
  const pathname = usePathname();
  const router = useRouter();
  const [settings, setSettings] = useState(false);
  const tabs = [
    { value: "movimientos", label: "Movimientos" },
    { value: "premios", label: "Premios" },
    ...(canConfigure ? [{ value: "eventos", label: "Eventos de eSuite" }] : []),
  ];
  const requested = params.get("tab");
  const tab = tabs.some((item) => item.value === requested) ? requested : "movimientos";

  if (tenant.features.loyalty !== true) return <Notice>El módulo de puntos no está activo para tu empresa.</Notice>;
  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Puntos"
        description="Puntos que ganan los clientes con sus compras y los premios por los que los redimen."
        actions={
          canConfigure && (
            <button type="button" className="btn-secondary" onClick={() => setSettings(true)}>
              <Settings className="size-4" aria-hidden="true" /> Ajustes de puntos
            </button>
          )
        }
      />
      <Tabs label="Secciones de puntos" tabs={tabs} value={tab ?? "movimientos"} onChange={(value) => router.replace(`${pathname}?tab=${value}`, { scroll: false })} />
      {tab === "movimientos" && <MovementsTab />}
      {tab === "premios" && <RewardsTab />}
      {tab === "eventos" && <EventsTab />}
      {settings && <LoyaltySettingsModal onClose={() => setSettings(false)} />}
    </div>
  );
}

export default function PointsPage() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <PointsScreen />
      </Suspense>
    </RequirePermission>
  );
}
