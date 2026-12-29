"use client";

import { useEffect, useMemo, useRef, useState } from "react";

import { Select } from "@/components/ui/Select";
import { requestApi } from "@/lib/api/client";
import type { Option } from "@/lib/options";

type Account = { id: number; name: string; type: string; document_number?: string | null };

/**
 * Account picker searched on the server as the user types (a tenant can
 * have thousands of accounts). `initial` keeps the current account visible.
 */
export function AccountSelect({
  name,
  value,
  onChange,
  initial,
  disabled,
  placeholder = "Busca una cuenta…",
}: {
  name?: string;
  value: string;
  onChange: (value: string, account: Account | null) => void;
  initial?: { id: number; name: string } | null;
  disabled?: boolean;
  placeholder?: string;
}) {
  const [query, setQuery] = useState("");
  const [accounts, setAccounts] = useState<Account[]>([]);
  const [loading, setLoading] = useState(true);
  const known = useRef(new Map<string, Account>());

  useEffect(() => {
    const timer = window.setTimeout(() => {
      requestApi<{ data: Account[] }>(`/accounts?per_page=30${query ? `&search=${encodeURIComponent(query)}` : ""}`)
        .then((result) => {
          result.data.forEach((account) => known.current.set(String(account.id), account));
          setAccounts(result.data);
        })
        .catch(() => setAccounts([]))
        .finally(() => setLoading(false));
    }, query ? 250 : 0);
    return () => window.clearTimeout(timer);
  }, [query]);

  const options = useMemo<Option[]>(() => {
    const list = accounts.map((account) => ({ value: String(account.id), label: account.name, hint: account.document_number || (account.type === "organization" ? "Empresa" : "Persona") }));
    if (initial && !list.some((option) => option.value === String(initial.id))) list.unshift({ value: String(initial.id), label: initial.name, hint: "" });
    return list;
  }, [accounts, initial]);

  return (
    <Select
      name={name}
      aria-label="Cuenta"
      options={options}
      value={value}
      placeholder={placeholder}
      disabled={disabled}
      loading={loading}
      onQueryChange={(next) => {
        if (next === query) return;
        setLoading(true);
        setQuery(next);
      }}
      onChange={(next) => onChange(next, known.current.get(next) ?? null)}
    />
  );
}
