"use client";

import { Check, ChevronDown, Search } from "lucide-react";
import { type CSSProperties, type KeyboardEvent, useCallback, useId, useLayoutEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";

import { filterOptions, type Option } from "@/lib/options";

import { Spinner } from "./feedback";

type Props = {
  options: Option[];
  /** Form field name; the value is submitted through a hidden input. */
  name?: string;
  /** Controlled value (use with `onChange`)… */
  value?: string;
  /** …or the initial value of an uncontrolled field. */
  defaultValue?: string;
  onChange?: (value: string) => void;
  disabled?: boolean;
  required?: boolean;
  placeholder?: string;
  "aria-label"?: string;
  /** Classes for the field itself; defaults to the `input` look. */
  className?: string;
  /**
   * Called with what the user types, for lists searched on the server (accounts):
   * the parent loads matching options and passes them in `options`.
   */
  onQueryChange?: (query: string) => void;
  /** Options are being loaded (server search): shows a spinner in the field and the list. */
  loading?: boolean;
};

const GAP = 4;
const MAX_HEIGHT = 288;

/**
 * The app's only dropdown: type to filter, pick with the mouse or ↑ ↓ and
 * Enter, Esc closes the list (not the modal around it). The list is drawn in
 * a layer over the page, so it is never cut by a modal or a table. See
 * "Selectores" in frontend/README.md.
 */
export function Select({
  options,
  name,
  value: controlled,
  defaultValue,
  onChange,
  disabled,
  required,
  placeholder = "Selecciona…",
  className = "input",
  onQueryChange,
  loading = false,
  ...aria
}: Props) {
  const [uncontrolled, setUncontrolled] = useState(defaultValue ?? options[0]?.value ?? "");
  const value = controlled ?? uncontrolled;
  const selected = options.find((option) => option.value === value);
  const label = selected?.label ?? value;

  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState("");
  const [active, setActive] = useState(0);
  const [position, setPosition] = useState<CSSProperties>({});
  const input = useRef<HTMLInputElement>(null);
  const list = useRef<HTMLUListElement>(null);
  const listId = useId();

  const matches = useMemo(() => filterOptions(options, query), [options, query]);

  const place = useCallback(() => {
    const box = input.current?.getBoundingClientRect();
    if (!box) return;
    const below = window.innerHeight - box.bottom - GAP * 2;
    const above = box.top - GAP * 2;
    const up = below < Math.min(MAX_HEIGHT, 160) && above > below;
    setPosition({
      left: Math.min(box.left, window.innerWidth - Math.max(box.width, 16) - 8),
      minWidth: box.width,
      maxWidth: `calc(100vw - ${Math.max(box.left, 8) + 8}px)`,
      maxHeight: Math.min(MAX_HEIGHT, up ? above : below),
      ...(up ? { bottom: window.innerHeight - box.top + GAP } : { top: box.bottom + GAP }),
    });
  }, []);

  // Follow the field while the page or a modal scrolls, or the window resizes.
  useLayoutEffect(() => {
    if (!open) return;
    place();
    window.addEventListener("scroll", place, true);
    window.addEventListener("resize", place);
    return () => {
      window.removeEventListener("scroll", place, true);
      window.removeEventListener("resize", place);
    };
  }, [open, place]);

  function scrollTo(index: number) {
    list.current?.children[index]?.scrollIntoView({ block: "nearest" });
  }

  function show() {
    if (open || disabled) return;
    const index = Math.max(0, options.findIndex((option) => option.value === value));
    setQuery("");
    setActive(index);
    setOpen(true);
    requestAnimationFrame(() => scrollTo(index));
  }

  function close() {
    setOpen(false);
    setQuery("");
    onQueryChange?.("");
  }

  function choose(option: Option) {
    close();
    requestAnimationFrame(() => input.current?.select());
    if (option.value === value) return;
    if (controlled === undefined) setUncontrolled(option.value);
    onChange?.(option.value);
  }

  function move(step: number) {
    if (!open) return show();
    const next = Math.min(Math.max(active + step, 0), matches.length - 1);
    setActive(next);
    scrollTo(next);
  }

  function onKeyDown(event: KeyboardEvent<HTMLInputElement>) {
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      move(event.key === "ArrowDown" ? 1 : -1);
    } else if (event.key === "Enter" && open) {
      event.preventDefault();
      if (matches[active]) choose(matches[active]);
    } else if (event.key === "Escape" && open) {
      event.preventDefault();
      event.stopPropagation(); // close the list, not the modal around it
      close();
    } else if (event.key === "Tab" && open) {
      close();
    }
  }

  return (
    <div className="relative">
      {name && <input type="hidden" name={name} value={value} />}
      <input
        ref={input}
        {...aria}
        className={`${className} cursor-pointer truncate pr-9 text-left`}
        role="combobox"
        aria-expanded={open}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-activedescendant={open && matches[active] ? `${listId}-${active}` : undefined}
        aria-required={required}
        autoComplete="off"
        spellCheck={false}
        disabled={disabled}
        placeholder={open ? "Buscar…" : placeholder}
        value={open ? query : label}
        // Selecting the text lets typing replace the shown label right away.
        onFocus={(event) => event.currentTarget.select()}
        onMouseDown={() => (open ? close() : show())}
        onBlur={close}
        onChange={(event) => {
          setQuery(event.target.value);
          onQueryChange?.(event.target.value);
          setActive(0);
          if (!open) setOpen(true);
        }}
        onKeyDown={onKeyDown}
      />
      {loading ? (
        <Spinner className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-brand-600" />
      ) : open ? (
        <Search className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
      ) : (
        <ChevronDown className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 opacity-60" aria-hidden="true" />
      )}
      {open &&
        createPortal(
          <ul
            id={listId}
            ref={list}
            role="listbox"
            style={position}
            className="fixed z-[60] w-max overflow-y-auto rounded-lg border border-line bg-white py-1 text-sm font-normal shadow-lg"
          >
            {loading && (
              <li className="flex items-center gap-2 px-3 py-2 text-muted" role="status">
                <Spinner className="size-4 text-brand-600" /> Cargando…
              </li>
            )}
            {!loading && matches.length === 0 && (
              <li className="px-3 py-2 text-muted">{query ? `Sin resultados para “${query}”` : "Sin opciones"}</li>
            )}
            {matches.map((option, index) => (
              <li
                key={option.value}
                id={`${listId}-${index}`}
                role="option"
                aria-selected={option.value === value}
                className={`flex cursor-pointer items-center gap-2 px-3 py-1.5 ${index === active ? "bg-brand-50" : ""}`}
                onMouseDown={(event) => event.preventDefault()} // keep focus on the field
                onMouseEnter={() => setActive(index)}
                onClick={() => choose(option)}
              >
                <Check className={`size-4 shrink-0 text-brand-600 ${option.value === value ? "" : "invisible"}`} aria-hidden="true" />
                <span className="flex-1 text-ink">{option.label}</span>
                {option.hint && <span className="pl-4 text-xs text-muted">{option.hint}</span>}
              </li>
            ))}
          </ul>,
          document.body,
        )}
    </div>
  );
}
