"use client";

import { CornerDownLeft, type LucideIcon, Search } from "lucide-react";
import { useMemo, useState } from "react";

export type Command = {
  id: string;
  label: string;
  group: string;
  icon: LucideIcon;
  run: () => void;
};

function normalize(text: string): string {
  return text
    .normalize("NFD")
    .replace(/\p{Diacritic}/gu, "")
    .toLowerCase();
}

/**
 * Ctrl K / ⌘K search over the modules and actions the user can reach.
 * The parent mounts it only while open, so each opening starts clean.
 */
export function CommandPalette({ commands, onClose }: { commands: Command[]; onClose: () => void }) {
  const [query, setQuery] = useState("");
  const [cursor, setCursor] = useState(0);

  const results = useMemo(() => {
    const needle = normalize(query.trim());
    return needle === "" ? commands : commands.filter((command) => normalize(`${command.label} ${command.group}`).includes(needle));
  }, [commands, query]);

  const selected = Math.min(cursor, Math.max(results.length - 1, 0));

  function run(command: Command | undefined) {
    if (command) {
      onClose();
      command.run();
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-start justify-center bg-brand-950/40 p-4 pt-[12vh] backdrop-blur-sm" onClick={onClose}>
      <div
        role="dialog"
        aria-modal="true"
        aria-label="Buscar módulos y acciones"
        className="card w-full max-w-xl overflow-hidden shadow-2xl"
        onClick={(event) => event.stopPropagation()}
      >
        <div className="flex items-center gap-3 border-b border-line px-4">
          <Search className="size-4 text-muted" aria-hidden="true" />
          <input
            autoFocus
            value={query}
            onChange={(event) => {
              setQuery(event.target.value);
              setCursor(0);
            }}
            onKeyDown={(event) => {
              if (event.key === "ArrowDown") {
                event.preventDefault();
                setCursor((selected + 1) % Math.max(results.length, 1));
              } else if (event.key === "ArrowUp") {
                event.preventDefault();
                setCursor((selected - 1 + results.length) % Math.max(results.length, 1));
              } else if (event.key === "Enter") {
                event.preventDefault();
                run(results[selected]);
              } else if (event.key === "Escape") {
                onClose();
              }
            }}
            placeholder="Buscar módulos y acciones…"
            className="h-14 flex-1 bg-transparent text-sm outline-none placeholder:text-muted/70"
          />
          <kbd className="rounded border border-line px-1.5 py-0.5 font-mono text-[0.65rem] text-muted">Esc</kbd>
        </div>

        <ul className="max-h-80 overflow-y-auto p-2" role="listbox">
          {results.length === 0 && <li className="px-3 py-8 text-center text-sm text-muted">Sin resultados para “{query}”.</li>}
          {results.map((command, index) => {
            const Icon = command.icon;
            const active = index === selected;
            return (
              <li key={command.id} role="option" aria-selected={active}>
                <button
                  type="button"
                  onMouseEnter={() => setCursor(index)}
                  onClick={() => run(command)}
                  className={`flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm ${active ? "bg-brand-50 text-brand-900" : "text-ink"}`}
                >
                  <Icon className="size-4 shrink-0 text-brand-600" aria-hidden="true" />
                  <span className="flex-1 font-medium">{command.label}</span>
                  <span className="text-xs text-muted">{command.group}</span>
                  {active && <CornerDownLeft className="size-3.5 text-muted" aria-hidden="true" />}
                </button>
              </li>
            );
          })}
        </ul>
      </div>
    </div>
  );
}
