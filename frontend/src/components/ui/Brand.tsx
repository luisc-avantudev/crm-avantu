import { PRODUCT_NAME } from "@/lib/product";

/**
 * Product mark: a four-facet diamond with the product name. Drop the
 * official logo in public/ and swap the <svg> if the brand team provides one.
 */
export function BrandMark({ className = "size-8" }: { className?: string }) {
  return (
    <svg viewBox="0 0 32 32" className={className} aria-hidden="true">
      <path d="M16 2 L16 16 L4 16 Z" fill="#ffffff" />
      <path d="M16 2 L28 16 L16 16 Z" fill="#b9cdf2" />
      <path d="M4 16 L16 16 L16 30 Z" fill="#8eaee8" />
      <path d="M16 16 L28 16 L16 30 Z" fill="#22d3ee" />
    </svg>
  );
}

export function Brand({ caption, compact = false }: { caption: string; compact?: boolean }) {
  return (
    <div className="flex items-center gap-3">
      <BrandMark className="size-9 shrink-0" />
      {!compact && (
        <div className="min-w-0 leading-none">
          <div className="text-lg font-semibold tracking-[0.18em] text-white uppercase">{PRODUCT_NAME}</div>
          <div className="mt-1 truncate text-[0.65rem] font-medium tracking-[0.3em] text-brand-200 uppercase">{caption}</div>
        </div>
      )}
    </div>
  );
}
