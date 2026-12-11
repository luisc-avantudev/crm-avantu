"use client";

import { useEffect, useMemo, useState } from "react";

import { Select } from "@/components/ui/Select";
import { requestApi } from "@/lib/api/client";
import type { Option } from "@/lib/options";

type Product = { id: number; name: string; sku: string | null };

/**
 * Product picker searched on the server as the user types (a real catalog
 * can have thousands of products). `initial` keeps the current product visible.
 */
export function ProductSelect({
  value,
  onChange,
  initial,
  placeholder = "Busca un producto…",
}: {
  value: string;
  onChange: (value: string) => void;
  initial?: { id: number; name: string; sku?: string | null } | null;
  placeholder?: string;
}) {
  const [query, setQuery] = useState("");
  const [products, setProducts] = useState<Product[]>([]);
  const [loading, setLoading] = useState(true);
  // The last product picked here, so its name stays visible after a new search.
  const [picked, setPicked] = useState<Product | null>(null);

  useEffect(() => {
    const timer = window.setTimeout(
      () => {
        requestApi<{ data: Product[] }>(`/products?per_page=30${query ? `&search=${encodeURIComponent(query)}` : ""}`)
          .then((result) => setProducts(result.data))
          .catch(() => setProducts([]))
          .finally(() => setLoading(false));
      },
      query ? 250 : 0,
    );
    return () => window.clearTimeout(timer);
  }, [query]);

  const options = useMemo<Option[]>(() => {
    const list = products.map((product) => ({ value: String(product.id), label: product.name, hint: product.sku ?? undefined }));
    const current = picked && String(picked.id) === value ? picked : initial;
    if (current && !list.some((option) => option.value === String(current.id)))
      list.unshift({ value: String(current.id), label: current.name, hint: current.sku ?? undefined });
    return list;
  }, [products, picked, initial, value]);

  return (
    <Select
      aria-label="Producto"
      options={options}
      value={value}
      placeholder={placeholder}
      loading={loading}
      onQueryChange={(next) => {
        if (next === query) return;
        setLoading(true);
        setQuery(next);
      }}
      onChange={(next) => {
        setPicked(products.find((product) => String(product.id) === next) ?? null);
        onChange(next);
      }}
    />
  );
}
