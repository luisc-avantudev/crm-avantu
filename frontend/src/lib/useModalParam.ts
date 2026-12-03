"use client";

import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { useCallback, useEffect, useState } from "react";

/** Query parameter that opens a screen's create modal, e.g. /usuarios?nuevo=1. */
export const CREATE_PARAM = "nuevo";

/** Link to a screen with its create modal open (used by the "Crear" menu and Ctrl K). */
export function createHref(path: string): string {
  return `${path}?${CREATE_PARAM}=1`;
}

/**
 * Open state for a screen's create modal that can also be opened from a link
 * (?nuevo=1). The parameter is removed from the URL once the modal opens, so
 * reloading the page or going back doesn't reopen it.
 * Pages that call this must render inside <Suspense> (useSearchParams).
 */
export function useModalParam(name: string = CREATE_PARAM) {
  const params = useSearchParams();
  const pathname = usePathname();
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const requested = params.get(name) !== null;

  useEffect(() => {
    if (requested) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setOpen(true);
      router.replace(pathname, { scroll: false });
    }
  }, [requested, pathname, router]);

  return { open, show: useCallback(() => setOpen(true), []), hide: useCallback(() => setOpen(false), []) };
}
