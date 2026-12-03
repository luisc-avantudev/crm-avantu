"use client";

import { Check, ChevronDown } from "lucide-react";
import { type KeyboardEvent, useId, useMemo, useRef, useState } from "react";

import { CURRENCIES, DEFAULT_REGIONAL, filterTimeZones, LOCALES, timeZones, utcOffset, withCurrent } from "@/lib/regional";

type SelectProps = { name?: string; defaultValue?: string };

/** Currency picker (ISO 4217 codes the backend accepts). */
export function CurrencySelect({ name = "currency", defaultValue = DEFAULT_REGIONAL.currency }: SelectProps) {
  return (
    <select className="input" name={name} defaultValue={defaultValue} required>
      {withCurrent(CURRENCIES, defaultValue).map((option) => (
        <option key={option.value} value={option.value}>
          {option.label}
        </option>
      ))}
    </select>
  );
}

/** Language and region used to format numbers and dates. */
export function LocaleSelect({ name = "locale", defaultValue = DEFAULT_REGIONAL.locale }: SelectProps) {
  return (
    <select className="input" name={name} defaultValue={defaultValue} required>
      {withCurrent(LOCALES, defaultValue).map((option) => (
        <option key={option.value} value={option.value}>
          {option.label}
        </option>
      ))}
    </select>
  );
}

/**
 * Searchable time zone picker: type any part of the name ("bogota",
 * "new york") and pick with the mouse or the arrow keys and Enter. The
 * chosen zone is submitted through a hidden input named `name`.
 */
export function TimezoneSelect({ name = "timezone", defaultValue = DEFAULT_REGIONAL.timezone }: SelectProps) {
  const zones = useMemo(timeZones, []);
  const [value, setValue] = useState(defaultValue);
  const [query, setQuery] = useState(defaultValue);
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const listId = useId();
  const listRef = useRef<HTMLUListElement>(null);

  const typed = query !== value;
  const matches = useMemo(() => filterTimeZones(zones, typed ? query : ""), [zones, query, typed]);

  function show() {
    setOpen(true);
    setActive(Math.max(0, matches.indexOf(value)));
    requestAnimationFrame(() => scrollTo(Math.max(0, matches.indexOf(value))));
  }

  function choose(zone: string) {
    setValue(zone);
    setQuery(zone);
    setOpen(false);
  }

  function close() {
    setQuery(value);
    setOpen(false);
  }

  function scrollTo(index: number) {
    listRef.current?.children[index]?.scrollIntoView({ block: "nearest" });
  }

  function move(step: number) {
    if (!open) return show();
    const next = Math.min(Math.max(active + step, 0), matches.length - 1);
    setActive(next);
    scrollTo(next);
  }

  function onKeyDown(event: KeyboardEvent<HTMLInputElement>) {
    if (event.key === "ArrowDown") {
      event.preventDefault();
      move(1);
    } else if (event.key === "ArrowUp") {
      event.preventDefault();
      move(-1);
    } else if (event.key === "Enter" && open) {
      event.preventDefault();
      if (matches[active]) choose(matches[active]);
    } else if (event.key === "Escape" && open) {
      event.preventDefault();
      event.stopPropagation(); // close the list, not the modal around it
      close();
    }
  }

  return (
    <div className="relative">
      <input type="hidden" name={name} value={value} />
      <input
        className="input pr-9"
        role="combobox"
        aria-expanded={open}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-activedescendant={open && matches[active] ? `${listId}-${active}` : undefined}
        autoComplete="off"
        spellCheck={false}
        placeholder="Busca una ciudad o región"
        value={query}
        onFocus={(event) => {
          event.currentTarget.select();
          show();
        }}
        onClick={(event) => {
          if (open) return;
          event.currentTarget.select();
          show();
        }}
        onBlur={close}
        onChange={(event) => {
          setQuery(event.target.value);
          setActive(0);
          setOpen(true);
        }}
        onKeyDown={onKeyDown}
      />
      <ChevronDown className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
      {open && (
        <ul
          id={listId}
          ref={listRef}
          role="listbox"
          className="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-line bg-white py-1 text-sm font-normal shadow-lg"
        >
          {matches.length === 0 && <li className="px-3 py-2 text-muted">Sin resultados para “{query}”</li>}
          {matches.map((zone, index) => (
            <li
              key={zone}
              id={`${listId}-${index}`}
              role="option"
              aria-selected={zone === value}
              className={`flex cursor-pointer items-center gap-2 px-3 py-1.5 ${index === active ? "bg-brand-50" : ""}`}
              onMouseDown={(event) => event.preventDefault()} // keep focus on the input
              onMouseEnter={() => setActive(index)}
              onClick={() => choose(zone)}
            >
              <Check className={`size-4 shrink-0 text-brand-600 ${zone === value ? "" : "invisible"}`} aria-hidden="true" />
              <span className="flex-1 truncate text-ink">{zone.replaceAll("_", " ")}</span>
              <span className="text-xs text-muted">{utcOffset(zone)}</span>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
