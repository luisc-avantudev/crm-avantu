"use client";

import { X } from "lucide-react";
import { type ReactNode, useEffect, useId, useRef } from "react";
import { createPortal } from "react-dom";

const FOCUSABLE =
  'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

const SIZES = {
  sm: "max-w-md",
  md: "max-w-xl",
  lg: "max-w-3xl",
  xl: "max-w-5xl",
  /** Always the whole viewport width minus 5 % (2.5 % per side) on screens from sm up. */
  full: "max-w-none sm:w-[95vw]",
} as const;

type Props = {
  open: boolean;
  onClose: () => void;
  title: string;
  description?: ReactNode;
  /** While true (e.g. a request is running) the modal can't be closed. */
  busy?: boolean;
  size?: keyof typeof SIZES;
  /**
   * From xl up the dialog takes its full height and the body stops scrolling:
   * the content (a flex column) decides which part scrolls, e.g. a long table.
   */
  fill?: boolean;
  children: ReactNode;
};

/**
 * Centered dialog over a dimmed backdrop. Every create/edit form in the app
 * opens in one of these (see "Convenciones del frontend" in the README).
 *
 * Closes with Esc, the X button or a click on the backdrop, keeps Tab inside
 * the dialog, focuses the first field on open and gives focus back on close.
 * It is a plain fixed layer (not <dialog>) so toasts stay visible above it.
 */
export function Modal({ open, onClose, title, description, busy = false, size = "md", fill = false, children }: Props) {
  const panel = useRef<HTMLDivElement>(null);
  const titleId = useId();
  const descriptionId = useId();
  const closeRef = useRef(onClose);
  const busyRef = useRef(busy);

  useEffect(() => {
    closeRef.current = onClose;
    busyRef.current = busy;
  });

  useEffect(() => {
    if (!open) {
      return;
    }

    const previous = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const overflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";

    // Hidden tab panels stay mounted: their fields can't take focus, so they don't count.
    const focusables = () => Array.from(panel.current?.querySelectorAll<HTMLElement>(FOCUSABLE) ?? []).filter((element) => element.getClientRects().length > 0);
    const first = panel.current?.querySelector<HTMLElement>("input, select, textarea") ?? focusables()[0];
    first?.focus();

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        if (!busyRef.current) {
          closeRef.current();
        }
        return;
      }

      if (event.key === "Tab") {
        const items = focusables();
        if (items.length === 0) {
          return;
        }
        const head = items[0];
        const tail = items[items.length - 1];
        if (event.shiftKey && document.activeElement === head) {
          event.preventDefault();
          tail?.focus();
        } else if (!event.shiftKey && document.activeElement === tail) {
          event.preventDefault();
          head?.focus();
        }
      }
    };

    document.addEventListener("keydown", onKeyDown);
    return () => {
      document.removeEventListener("keydown", onKeyDown);
      document.body.style.overflow = overflow;
      previous?.focus();
    };
  }, [open]);

  if (!open || typeof document === "undefined") {
    return null;
  }

  return createPortal(
    <div className="fixed inset-0 z-50 flex items-end justify-center p-0 sm:items-center sm:p-6">
      <div
        className="absolute inset-0 bg-brand-950/45 backdrop-blur-[2px]"
        aria-hidden="true"
        onMouseDown={() => !busy && onClose()}
      />
      <div
        ref={panel}
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        aria-describedby={description ? descriptionId : undefined}
        className={`card relative flex max-h-[92dvh] w-full ${SIZES[size]} ${fill ? "xl:h-[88dvh]" : ""} flex-col rounded-b-none shadow-2xl sm:max-h-[88dvh] sm:rounded-b-2xl`}
      >
        <header className="flex items-start justify-between gap-4 border-b border-line px-6 py-4">
          <div>
            <h2 id={titleId} className="font-display text-xl font-semibold text-ink">
              {title}
            </h2>
            {description && (
              <p id={descriptionId} className="mt-0.5 text-sm text-muted">
                {description}
              </p>
            )}
          </div>
          <button
            type="button"
            className="-mr-2 rounded-lg p-1.5 text-muted transition hover:bg-brand-50 hover:text-ink disabled:opacity-40"
            aria-label="Cerrar"
            disabled={busy}
            onClick={onClose}
          >
            <X className="size-5" aria-hidden="true" />
          </button>
        </header>
        <div className={`overflow-y-auto px-6 py-5 ${fill ? "xl:flex xl:min-h-0 xl:flex-1 xl:flex-col xl:overflow-hidden" : ""}`}>
          {children}
        </div>
      </div>
    </div>,
    document.body,
  );
}

/** Footer row for a form inside a Modal: general error on the left, buttons on the right. */
export function ModalActions({ error, children }: { error?: ReactNode; children: ReactNode }) {
  return (
    <div className="-mx-6 -mb-5 mt-6 flex shrink-0 flex-col-reverse gap-3 border-t border-line bg-canvas/60 px-6 py-4 sm:flex-row sm:items-center sm:justify-end">
      {error && <p className="error-text sm:mr-auto">{error}</p>}
      <div className="flex flex-col-reverse gap-2 sm:flex-row">{children}</div>
    </div>
  );
}
