"use client";

import { useCallback, useState } from "react";
import { toast } from "sonner";

import { ApiError, errorMessage } from "@/lib/api/client";

type Options = {
  /** Toast shown when the action succeeds. */
  success?: string;
  /** Message when the failure has no better text. */
  fallback?: string;
};

/**
 * Runs an async action with a pending flag and feedback: a success toast,
 * or an error toast plus the ApiError (for field messages next to inputs).
 * Returns true when the action succeeded.
 */
export function useAction() {
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  const run = useCallback(async (action: () => Promise<unknown>, options: Options = {}): Promise<boolean> => {
    setPending(true);
    setError(null);

    try {
      await action();
      if (options.success) {
        toast.success(options.success);
      }
      return true;
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : null);
      toast.error(errorMessage(caught, options.fallback));
      return false;
    } finally {
      setPending(false);
    }
  }, []);

  return { pending, error, run, clearError: useCallback(() => setError(null), []) };
}
