import type { ReactNode } from "react";

/** Rings of light turning around the logo, like an assistant at work: login and loading screens. Decorative. */
export function AiCore({ children, className = "size-40" }: { children: ReactNode; className?: string }) {
  return (
    <div className={`relative flex items-center justify-center text-accent-400 ${className}`}>
      <div aria-hidden="true" className="core-pulse absolute inset-[12%] rounded-full bg-accent-400/25 blur-2xl" />
      <svg viewBox="0 0 200 200" fill="none" stroke="currentColor" className="absolute inset-0 size-full" aria-hidden="true">
        <circle cx="100" cy="100" r="97" strokeOpacity="0.18" />
        <circle className="core-spin" cx="100" cy="100" r="90" strokeOpacity="0.45" strokeWidth="5" strokeDasharray="1 8.425" />
        <g className="core-spin-back" strokeWidth="2.5" strokeLinecap="round">
          <circle cx="100" cy="100" r="80" strokeOpacity="0.9" strokeDasharray="95 72.55" />
        </g>
        <circle className="core-spin-fast" cx="100" cy="100" r="70" strokeOpacity="0.6" strokeWidth="1.5" strokeDasharray="150 40 20 229.8" />
        <polygon points="100,42 150.2,71 150.2,129 100,158 49.8,129 49.8,71" strokeOpacity="0.55" strokeWidth="1.5" fill="currentColor" fillOpacity="0.06" />
      </svg>
      <div className="relative flex items-center justify-center">{children}</div>
    </div>
  );
}
