"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";

import { FieldError } from "@/components/ui/feedback";
import { requestApi } from "@/lib/api/client";
import { documentKey, type DuplicateAccount } from "@/lib/duplicates";

/**
 * Document number of the account form. On leaving the field it looks for other
 * accounts with the same document and warns; the person can open them, or tick
 * the box (allow_duplicate_document) to save anyway.
 */
export function DocumentNumberField({
  accountId,
  defaultValue,
  error,
}: {
  accountId?: number;
  defaultValue: string;
  error?: string;
}) {
  const [duplicates, setDuplicates] = useState<DuplicateAccount[]>([]);
  const input = useRef<HTMLInputElement>(null);
  const latest = useRef(0);

  async function check() {
    const document = input.current?.value ?? "";
    const request = ++latest.current;
    // An account that already shared its document can be edited without being asked again.
    if (documentKey(document) === "" || documentKey(document) === documentKey(defaultValue)) {
      setDuplicates([]);
      return;
    }
    const query = new URLSearchParams({ document_number: document });
    if (accountId) query.set("except", String(accountId));
    try {
      const result = await requestApi<{ data: DuplicateAccount[] }>(`/accounts/duplicates/check?${query.toString()}`);
      if (request === latest.current) setDuplicates(result.data);
    } catch {
      // The server checks again when saving.
    }
  }

  useEffect(() => {
    // Saved with Enter, without leaving the field: the server answered first.
    if (error) void check();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [error]);

  return (
    <div className="space-y-2">
      <label className="field">
        Número de documento
        <input
          ref={input}
          className="input"
          name="document_number"
          maxLength={80}
          defaultValue={defaultValue}
          onChange={() => {
            latest.current++;
            setDuplicates([]);
          }}
          onBlur={() => void check()}
        />
        {duplicates.length === 0 && <FieldError message={error} />}
      </label>
      {duplicates.length > 0 && (
        <div role="alert" className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
          <p className="font-semibold">Ya hay un cliente con este documento</p>
          <ul className="mt-1 space-y-0.5">
            {duplicates.map((account) => (
              <li key={account.id}>
                <Link href={`/cuentas?cuenta=${account.id}`} target="_blank" className="font-medium underline">
                  {account.name}
                </Link>
                {account.phone || account.email ? ` · ${account.phone || account.email}` : ""}
              </li>
            ))}
          </ul>
          <label className="mt-2 flex items-center gap-2">
            <input type="checkbox" name="allow_duplicate_document" className="size-4 accent-brand-700" /> Guardar de todas formas
          </label>
        </div>
      )}
    </div>
  );
}
