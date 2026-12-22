"use client";

import {
  ChevronDown,
  ChevronsLeft,
  ChevronsRight,
  LogOut,
  Menu,
  Plus,
  Search,
  ShieldCheck,
  X,
} from "lucide-react";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from "react";

import { useBranding } from "@/components/BrandingProvider";
import { isActive, type NavSection } from "@/lib/navigation";

import { Brand } from "./Brand";
import { type Command, CommandPalette } from "./CommandPalette";
import { Spinner } from "./feedback";
import { HexField } from "./HexField";
import { NAV_ICONS } from "./icons";

export type CreateAction = { label: string; href: string };

type Props = {
  caption: string;
  sections: NavSection[];
  user: { name: string; detail: string };
  notice?: ReactNode;
  /** Full-width strip above the page (e.g. a billing warning). */
  banner?: ReactNode;
  createActions?: CreateAction[];
  securityHref?: string;
  onLogout: () => Promise<void>;
  children: ReactNode;
};

const COLLAPSED_KEY = "crm.sidebar.collapsed";

function readCollapsed(): boolean {
  try {
    return window.localStorage.getItem(COLLAPSED_KEY) === "1";
  } catch {
    return false;
  }
}

function initials(name: string): string {
  const parts = name.trim().split(/\s+/);
  return ((parts[0]?.[0] ?? "") + (parts.length > 1 ? (parts[parts.length - 1]?.[0] ?? "") : "")).toUpperCase() || "?";
}

/** Marks the active module: a hexagon around its icon, with another one turning around it. */
function ActiveHexagon() {
  const points = "50,4 89.8,27 89.8,73 50,96 10.2,73 10.2,27";
  return (
    <svg viewBox="0 0 100 100" className="absolute -inset-2 overflow-visible text-accent-400" fill="none" stroke="currentColor" aria-hidden="true">
      <polygon points={points} fill="currentColor" fillOpacity="0.18" strokeWidth="4" />
      <polygon className="core-spin-fast" points={points} strokeOpacity="0.55" strokeWidth="3" strokeDasharray="24 22" />
    </svg>
  );
}

/**
 * Application frame shared by the tenant CRM and the superadmin panel:
 * dark sidebar with a live hexagon background and collapsible sections, top bar with search (Ctrl K),
 * a "Crear" menu and the user menu.
 */
export function AppShell({ caption, sections, user, notice, banner, createActions = [], securityHref, onLogout, children }: Props) {
  const { logoUrl } = useBranding();
  const pathname = usePathname();
  const router = useRouter();
  // The shell mounts only on the client (after the session loads), so reading storage here is safe.
  const [collapsed, setCollapsed] = useState(readCollapsed);
  const [closedSections, setClosedSections] = useState<string[]>([]);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [paletteOpen, setPaletteOpen] = useState(false);
  const [menu, setMenu] = useState<"create" | "user" | null>(null);
  const menuArea = useRef<HTMLDivElement>(null);
  const [leaving, setLeaving] = useState(false);

  // Navigation away unmounts the shell, so the flag never needs resetting on success.
  const logout = useCallback(() => {
    setLeaving(true);
    void onLogout().catch(() => setLeaving(false));
  }, [onLogout]);

  useEffect(() => {
    function onKey(event: KeyboardEvent) {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === "k") {
        event.preventDefault();
        setPaletteOpen((open) => !open);
      } else if (event.key === "Escape") {
        setMenu(null);
        setDrawerOpen(false);
      }
    }

    function onClick(event: MouseEvent) {
      if (menuArea.current && !menuArea.current.contains(event.target as Node)) {
        setMenu(null);
      }
    }

    window.addEventListener("keydown", onKey);
    window.addEventListener("mousedown", onClick);
    return () => {
      window.removeEventListener("keydown", onKey);
      window.removeEventListener("mousedown", onClick);
    };
  }, []);

  function toggleCollapsed() {
    const next = !collapsed;
    setCollapsed(next);
    try {
      window.localStorage.setItem(COLLAPSED_KEY, next ? "1" : "0");
    } catch {
      // Storage may be blocked; the preference just won't persist.
    }
  }

  function toggleSection(title: string) {
    setClosedSections((closed) => (closed.includes(title) ? closed.filter((item) => item !== title) : [...closed, title]));
  }

  const commands = useMemo<Command[]>(
    () => [
      ...sections.flatMap((section) =>
        section.items.map((item) => ({
          id: item.href,
          label: item.label,
          group: section.title,
          icon: NAV_ICONS[item.icon],
          run: () => router.push(item.href),
        })),
      ),
      ...createActions.map((action) => ({
        id: `create:${action.label}`,
        label: action.label,
        group: "Crear",
        icon: Plus,
        run: () => router.push(action.href),
      })),
      { id: "logout", label: "Cerrar sesión", group: "Cuenta", icon: LogOut, run: logout },
    ],
    [sections, createActions, router, logout],
  );

  const sidebar = (compact: boolean) => (
    <div className="relative isolate flex h-full flex-col overflow-hidden bg-gradient-to-b from-brand-900 to-brand-950 text-brand-100">
      <HexField className="-z-10" />
      <div className={`flex h-[72px] shrink-0 items-center border-b border-white/10 ${compact ? "justify-center px-2" : "px-5"}`}>
        <Brand caption={caption} compact={compact} logoUrl={logoUrl} />
      </div>

      <nav className="nav-scroll flex-1 overflow-y-auto px-3 py-4" aria-label="Menú principal">
        {sections.map((section) => {
          const open = compact || !closedSections.includes(section.title);
          return (
            <div key={section.title} className="mb-4">
              {!compact && (
                <button
                  type="button"
                  onClick={() => toggleSection(section.title)}
                  aria-expanded={open}
                  className="flex w-full items-center justify-between px-2 py-1.5 text-[0.7rem] font-bold tracking-[0.12em] text-brand-200/80 uppercase hover:text-white"
                >
                  {section.title}
                  <ChevronDown className={`size-4 transition-transform ${open ? "" : "-rotate-90"}`} aria-hidden="true" />
                </button>
              )}
              {open && (
                <ul className="mt-1 space-y-0.5">
                  {section.items.map((item) => {
                    const Icon = NAV_ICONS[item.icon];
                    const active = isActive(item.href, pathname);
                    return (
                      <li key={item.href}>
                        <Link
                          href={item.href}
                          title={compact ? item.label : undefined}
                          aria-current={active ? "page" : undefined}
                          onClick={() => setDrawerOpen(false)}
                          className={`group relative flex items-center gap-3 rounded-lg px-3 py-2 text-sm transition focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent-300 ${
                            compact ? "justify-center" : ""
                          } ${
                            active
                              ? "nav-glow font-semibold text-white"
                              : "font-medium text-brand-100 hover:text-white"
                          }`}
                        >
                          <span className="relative flex size-[18px] shrink-0 items-center justify-center">
                            {active && <ActiveHexagon />}
                            <Icon
                              className={`relative transition ${active ? "size-4 text-accent-300" : "size-[18px] text-brand-200 group-hover:text-accent-300"}`}
                              aria-hidden="true"
                            />
                          </span>
                          {!compact && (
                            <span className={`truncate transition-transform ${active ? "translate-x-1" : "motion-safe:group-hover:translate-x-0.5"}`}>
                              {item.label}
                            </span>
                          )}
                        </Link>
                      </li>
                    );
                  })}
                </ul>
              )}
            </div>
          );
        })}
      </nav>

      <button
        type="button"
        onClick={toggleCollapsed}
        className={`hidden h-14 shrink-0 items-center gap-3 border-t border-white/10 text-sm font-medium text-brand-100 hover:bg-white/5 hover:text-white lg:flex ${
          compact ? "justify-center" : "px-6"
        }`}
      >
        {compact ? <ChevronsRight className="size-4" aria-hidden="true" /> : <ChevronsLeft className="size-4" aria-hidden="true" />}
        {compact ? <span className="sr-only">Expandir menú</span> : "Contraer menú"}
      </button>
    </div>
  );

  return (
    <div className="flex min-h-dvh">
      {/* Desktop sidebar */}
      <aside className={`sticky top-0 hidden h-dvh shrink-0 transition-[width] lg:block ${collapsed ? "w-[76px]" : "w-[264px]"}`}>
        {sidebar(collapsed)}
      </aside>

      {/* Mobile drawer */}
      {drawerOpen && (
        <div className="fixed inset-0 z-40 lg:hidden">
          <div className="absolute inset-0 bg-brand-950/50" onClick={() => setDrawerOpen(false)} />
          <aside className="relative h-full w-[272px] shadow-2xl">
            {sidebar(false)}
            <button
              type="button"
              onClick={() => setDrawerOpen(false)}
              className="absolute top-5 right-3 rounded-lg p-1.5 text-brand-100 hover:bg-white/10"
              aria-label="Cerrar menú"
            >
              <X className="size-5" />
            </button>
          </aside>
        </div>
      )}

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-30 flex h-[72px] items-center gap-3 border-b border-line bg-white/90 px-4 backdrop-blur sm:px-6">
          <button
            type="button"
            onClick={() => setDrawerOpen(true)}
            className="rounded-lg p-2 text-ink hover:bg-brand-50 lg:hidden"
            aria-label="Abrir menú"
          >
            <Menu className="size-5" />
          </button>

          <button
            type="button"
            onClick={() => setPaletteOpen(true)}
            className="flex h-10 min-w-0 flex-1 items-center sm:max-w-sm gap-2.5 rounded-xl border border-line bg-canvas/60 px-3 text-left text-sm text-muted transition hover:border-brand-200 hover:bg-white"
          >
            <Search className="size-4 shrink-0" aria-hidden="true" />
            <span className="flex-1 truncate">Buscar módulos y acciones…</span>
            <kbd className="hidden rounded border border-line bg-white px-1.5 py-0.5 font-mono text-[0.65rem] sm:inline">Ctrl K</kbd>
          </button>

          <span key={pathname} className="absolute inset-x-0 bottom-0 h-0.5 overflow-hidden" aria-hidden="true">
            <span className="route-sweep" />
          </span>

          {notice && <div className="hidden xl:block">{notice}</div>}

          <div ref={menuArea} className="ml-auto flex shrink-0 items-center gap-2">
            {createActions.length > 0 && (
              <div className="relative">
                <button
                  type="button"
                  className="btn-primary px-3.5 sm:px-4"
                  aria-expanded={menu === "create"}
                  onClick={() => setMenu(menu === "create" ? null : "create")}
                >
                  <Plus className="size-4" aria-hidden="true" />
                  <span className="hidden sm:inline">Crear</span>
                </button>
                {menu === "create" && (
                  <div className="card absolute right-0 mt-2 w-56 p-1.5 shadow-xl">
                    {createActions.map((action) => (
                      <Link
                        key={action.label}
                        href={action.href}
                        onClick={() => setMenu(null)}
                        className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-ink hover:bg-brand-50"
                      >
                        <Plus className="size-4 text-brand-600" aria-hidden="true" />
                        {action.label}
                      </Link>
                    ))}
                  </div>
                )}
              </div>
            )}

            <div className="relative sm:border-l sm:border-line sm:pl-3">
              <button
                type="button"
                className="flex items-center gap-3 rounded-xl py-1 pr-1 text-left"
                aria-expanded={menu === "user"}
                onClick={() => setMenu(menu === "user" ? null : "user")}
              >
                <span className="flex size-10 items-center justify-center rounded-full bg-brand-800 text-sm font-semibold text-white ring-2 ring-brand-100">
                  {initials(user.name)}
                </span>
                <span className="hidden leading-tight md:block">
                  <span className="block text-sm font-semibold text-ink">{user.name}</span>
                  <span className="block text-xs text-muted">{user.detail}</span>
                </span>
                <ChevronDown className="hidden size-4 text-muted md:block" aria-hidden="true" />
              </button>
              {menu === "user" && (
                <div className="card absolute right-0 mt-2 w-56 p-1.5 shadow-xl">
                  <div className="border-b border-line px-3 pt-1.5 pb-2.5 md:hidden">
                    <p className="text-sm font-semibold">{user.name}</p>
                    <p className="text-xs text-muted">{user.detail}</p>
                  </div>
                  {securityHref && (
                    <Link
                      href={securityHref}
                      onClick={() => setMenu(null)}
                      className="flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-ink hover:bg-brand-50"
                    >
                      <ShieldCheck className="size-4 text-brand-600" aria-hidden="true" />
                      Mi seguridad
                    </Link>
                  )}
                  <button
                    type="button"
                    onClick={logout}
                    disabled={leaving}
                    className="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-red-700 hover:bg-red-50"
                  >
                    {leaving ? <Spinner /> : <LogOut className="size-4" aria-hidden="true" />}
                    {leaving ? "Cerrando sesión…" : "Cerrar sesión"}
                  </button>
                </div>
              )}
            </div>
          </div>
        </header>

        {notice && <div className="border-b border-line bg-white px-4 py-2 xl:hidden">{notice}</div>}
        {banner}

        <main className="mx-auto w-full max-w-[1400px] flex-1 px-4 py-6 sm:px-8 sm:py-8">{children}</main>
      </div>

      {paletteOpen && <CommandPalette commands={commands} onClose={() => setPaletteOpen(false)} />}
    </div>
  );
}
