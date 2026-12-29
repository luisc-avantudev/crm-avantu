"use client";

import { TriangleAlert } from "lucide-react";
import Link from "next/link";
import { type ReactNode, useEffect, useState } from "react";

import { requestApi } from "@/lib/api/client";
import { type DuplicateAccount, type DuplicatePage, duplicatesLabel } from "@/lib/duplicates";

function Warning({ children, className = "" }: { children: ReactNode; className?: string }) {
  return (
    <div
      role="status"
      className={`flex flex-wrap items-center gap-3 border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900 ${className}`}
    >
      <TriangleAlert className="size-5 shrink-0 text-amber-600" aria-hidden="true" />
      {children}
      <Link href="/cuentas/duplicados" className="btn-secondary ml-auto px-3 py-1.5">
        Revisar duplicados
      </Link>
    </div>
  );
}

/** Above the account list: how many documents are repeated in the company. */
export function DuplicatesNotice() {
  const [total, setTotal] = useState(0);

  useEffect(() => {
    // Only a warning: if it fails, the list works the same.
    requestApi<DuplicatePage>("/accounts/duplicates?per_page=1")
      .then((result) => setTotal(result.meta.total))
      .catch(() => undefined);
  }, []);

  return total > 0 ? (
    <Warning className="rounded-xl border">
      <p>{duplicatesLabel(total)}</p>
    </Warning>
  ) : null;
}

/** In the open account: the other accounts with its same document. */
export function AccountDuplicatesNotice({ account }: { account: { id: number; document_number: string | null } }) {
  const [duplicates, setDuplicates] = useState<DuplicateAccount[]>([]);

  useEffect(() => {
    let active = true;
    const query = new URLSearchParams({ document_number: account.document_number ?? "", except: String(account.id) });
    requestApi<{ data: DuplicateAccount[] }>(`/accounts/duplicates/check?${query.toString()}`)
      .then((result) => active && setDuplicates(result.data))
      .catch(() => active && setDuplicates([]));
    return () => {
      active = false;
    };
    // The account object is new after each reload (for example after a merge), so it is checked again.
  }, [account]);

  return duplicates.length > 0 ? (
    <Warning className="border-b">
      <p>
        Este documento también está en{" "}
        {duplicates.map((duplicate, index) => (
          <span key={duplicate.id}>
            {index > 0 && ", "}
            <Link href={`/cuentas?cuenta=${duplicate.id}`} className="font-semibold underline">
              {duplicate.name}
            </Link>
          </span>
        ))}
        .
      </p>
    </Warning>
  ) : null;
}
