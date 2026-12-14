"use client";

import { LoaderCircle } from "lucide-react";
import type { ButtonHTMLAttributes, ReactNode } from "react";
import { Toaster as Sonner } from "sonner";

export function Spinner({ className = "size-4" }: { className?: string }) {
  return <LoaderCircle className={`${className} animate-spin`} aria-hidden="true" />;
}

/**
 * Button that shows a spinner and stays disabled while its action runs,
 * so a slow request never looks like nothing happened.
 */
export function ActionButton({
  pending,
  pendingLabel,
  icon,
  children,
  className = "btn-primary",
  disabled,
  ...props
}: ButtonHTMLAttributes<HTMLButtonElement> & { pending: boolean; pendingLabel?: string; icon?: ReactNode }) {
  return (
    <button {...props} className={className} disabled={pending || disabled} aria-busy={pending}>
      {pending ? <Spinner /> : icon}
      {pending && pendingLabel ? pendingLabel : children}
    </button>
  );
}

/** Placeholder rows shown while a table loads. */
export function SkeletonRows({ columns, rows = 3 }: { columns: number; rows?: number }) {
  return (
    <>
      {Array.from({ length: rows }, (_, row) => (
        <tr key={row} aria-hidden="true">
          {Array.from({ length: columns }, (_, column) => (
            <td key={column}>
              <div className={`h-4 animate-pulse rounded bg-brand-100/70 ${column === 0 ? "w-3/4" : "w-1/2"}`} />
            </td>
          ))}
        </tr>
      ))}
    </>
  );
}

export function FieldError({ message }: { message?: string }) {
  return message ? <span className="text-xs font-normal text-red-700">{message}</span> : null;
}

/** Success and error notices in the corner of the screen (sonner). */
export function Toaster() {
  return (
    <Sonner
      position="top-right"
      offset={{ top: 84, right: 24 }}
      mobileOffset={{ top: 80 }}
      richColors
      closeButton
      toastOptions={{ className: "font-sans", duration: 5000 }}
    />
  );
}

/** Veil with a spinner over a list that is reloading (parent needs `relative`). */
export function LoadingOverlay({ show, label = "Consultando…" }: { show: boolean; label?: string }) {
  if (!show) return null;
  return (
    <div className="absolute inset-0 z-[2] flex items-start justify-center bg-white/60 pt-16" role="status" aria-live="polite">
      <span className="flex items-center gap-2 rounded-full border border-line bg-white px-4 py-2 text-sm font-medium text-brand-700 shadow-sm">
        <Spinner className="size-4" /> {label}
      </span>
    </div>
  );
}

/** Covers the whole screen while something the user asked for loads, so they wait instead of clicking again. */
export function FullScreenLoader({ show, label = "Cargando…" }: { show: boolean; label?: string }) {
  if (!show) return null;
  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-white/60 backdrop-blur-[1px]"
      role="status"
      aria-live="polite"
    >
      <span className="flex items-center gap-2 rounded-full border border-line bg-white px-5 py-2.5 text-sm font-medium text-brand-700 shadow-md">
        <Spinner className="size-4" /> {label}
      </span>
    </div>
  );
}
