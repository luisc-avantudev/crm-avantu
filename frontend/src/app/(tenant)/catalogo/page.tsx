"use client";

import { Box, Pencil, Plus, Tags } from "lucide-react";
import { type FormEvent, Suspense, useCallback, useEffect, useState } from "react";

import { ProductSelect } from "@/components/catalog/ProductSelect";
import { RequirePermission } from "@/components/RequirePermission";
import { useCan, useTenantSession } from "@/components/session";
import { ActionButton, FieldError, LoadingOverlay, SkeletonRows } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { formatMoney } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type Product = {
  id: number;
  sku: string | null;
  name: string;
  category: string | null;
  brand: string | null;
  presentation: string | null;
  recurrence_type: string;
  cycle_days: number | null;
  reminder_days: number | null;
  substitute_group: string | null;
  is_active: boolean;
  /** Synced from the source system; `price` includes tax. */
  attributes: { price?: number | null };
};
type PriceItem = { product_id: number; product_name: string; sku: string | null; unit_price: string };
type PriceList = {
  id: number;
  key: string;
  name: string;
  currency: string;
  is_active: boolean;
  starts_at: string | null;
  ends_at: string | null;
  items: PriceItem[];
};
type Page<T> = { data: T[]; meta: { total: number; current_page: number; last_page: number } };
type Facets = { categories: string[]; brands: string[] };
type Row = { product_id: string; unit_price: string; product?: { id: number; name: string; sku: string | null } };
type ProductEditor = Product | "new" | null;
type PriceEditor = PriceList | "new" | null;

const recurrence = [
  { value: "occasional", label: "Ocasional" },
  { value: "consumption", label: "Consumo" },
  { value: "replenishment", label: "Reposición" },
  { value: "periodic_administration", label: "Administración periódica" },
  { value: "follow_up", label: "Seguimiento" },
];

const cycleOptions = [
  { value: "", label: "Con y sin ciclo" },
  { value: "with", label: "Con ciclo" },
  { value: "without", label: "Sin ciclo" },
];
const statusOptions = [
  { value: "", label: "Activos e inactivos" },
  { value: "active", label: "Solo activos" },
  { value: "inactive", label: "Solo inactivos" },
];

function CatalogScreen() {
  const canManage = useCan("accounts.manage");
  const { tenant } = useTenantSession();
  const [products, setProducts] = useState<Product[] | null>(null);
  const [productMeta, setProductMeta] = useState<Page<Product>["meta"]>();
  const [facets, setFacets] = useState<Facets>({ categories: [], brands: [] });
  const [page, setPage] = useState(1);
  const [productsLoading, setProductsLoading] = useState(false);
  const [search, setSearch] = useState("");
  const [category, setCategory] = useState("");
  const [brand, setBrand] = useState("");
  const [recurrenceType, setRecurrenceType] = useState("");
  const [cycle, setCycle] = useState("");
  const [status, setStatus] = useState("");
  const [priceLists, setPriceLists] = useState<PriceList[] | null>(null);
  const [productEditor, setProductEditor] = useState<ProductEditor>(null);
  const [priceEditor, setPriceEditor] = useState<PriceEditor>(null);
  const [priceRows, setPriceRows] = useState<Row[]>([{ product_id: "", unit_price: "" }]);
  const [loadError, setLoadError] = useState("");
  const productAction = useAction();
  const priceAction = useAction();
  const editingProduct = productEditor && productEditor !== "new" ? productEditor : null;
  const editingPriceList = priceEditor && priceEditor !== "new" ? priceEditor : null;

  const hasFilters = Boolean(search.trim() || category || brand || recurrenceType || cycle || status);

  const loadProducts = useCallback(async () => {
    setProductsLoading(true);
    const params = new URLSearchParams({ page: String(page), per_page: "50" });
    if (search.trim()) params.set("search", search.trim());
    if (category) params.set("category", category);
    if (brand) params.set("brand", brand);
    if (recurrenceType) params.set("recurrence_type", recurrenceType);
    if (cycle) params.set("cycle", cycle);
    if (status) params.set("status", status);
    try {
      const result = await requestApi<Page<Product>>(`/products?${params}`);
      setProducts(result.data);
      setProductMeta(result.meta);
      setLoadError("");
    } catch (error) {
      setLoadError(errorMessage(error, "No se pudo cargar el catálogo."));
    } finally {
      setProductsLoading(false);
    }
  }, [page, search, category, brand, recurrenceType, cycle, status]);

  const loadSupport = useCallback(async () => {
    try {
      const [lists, options] = await Promise.all([
        requestApi<Page<PriceList>>("/price-lists"),
        requestApi<{ data: Facets }>("/products/facets"),
      ]);
      setPriceLists(lists.data);
      setFacets(options.data);
    } catch (error) {
      setLoadError(errorMessage(error, "No se pudo cargar el catálogo."));
    }
  }, []);

  const load = useCallback(async () => {
    await Promise.all([loadProducts(), loadSupport()]);
  }, [loadProducts, loadSupport]);

  useEffect(() => {
    const timer = window.setTimeout(() => void loadProducts(), search ? 300 : 0);
    return () => window.clearTimeout(timer);
  }, [loadProducts, search]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadSupport();
  }, [loadSupport]);

  const filter = (setter: (value: string) => void) => (value: string) => {
    setter(value);
    setPage(1);
  };

  function clearFilters() {
    setSearch("");
    setCategory("");
    setBrand("");
    setRecurrenceType("");
    setCycle("");
    setStatus("");
    setPage(1);
  }

  async function saveProduct(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const body = {
      sku: String(form.get("sku") ?? "") || null,
      name: String(form.get("name") ?? "").trim(),
      category: String(form.get("category") ?? "") || null,
      brand: String(form.get("brand") ?? "") || null,
      presentation: String(form.get("presentation") ?? "") || null,
      recurrence_type: String(form.get("recurrence_type") ?? "occasional"),
      cycle_days: Number(form.get("cycle_days")) || null,
      reminder_days: Number(form.get("reminder_days")) || null,
      substitute_group: String(form.get("substitute_group") ?? "") || null,
      is_active: form.get("is_active") === "on",
    };
    const saved = await productAction.run(
      async () => {
        await requestApi(editingProduct ? `/products/${editingProduct.id}` : "/products", {
          method: editingProduct ? "PATCH" : "POST",
          body: JSON.stringify(body),
        });
      },
      {
        success: editingProduct ? "Producto actualizado." : "Producto creado.",
        fallback: "No se pudo guardar el producto.",
      },
    );
    if (saved) {
      setProductEditor(null);
      await load();
    }
  }

  async function savePriceList(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const rows = priceRows.filter((row) => row.product_id !== "" && row.unit_price !== "");
    const saved = await priceAction.run(
      async () => {
        await requestApi(editingPriceList ? `/price-lists/${editingPriceList.id}` : "/price-lists", {
          method: editingPriceList ? "PATCH" : "POST",
          body: JSON.stringify({
            key: String(form.get("key") ?? "")
              .trim()
              .toLowerCase(),
            name: String(form.get("name") ?? "").trim(),
            currency: String(form.get("currency") ?? "COP").toUpperCase(),
            starts_at: String(form.get("starts_at") ?? "") || null,
            ends_at: String(form.get("ends_at") ?? "") || null,
            is_active: form.get("is_active") === "on",
            items: rows.map((row) => ({ product_id: Number(row.product_id), unit_price: Number(row.unit_price) })),
          }),
        });
      },
      {
        success: editingPriceList ? "Lista de precios actualizada." : "Lista de precios creada.",
        fallback: "No se pudo guardar la lista.",
      },
    );
    if (saved) {
      setPriceEditor(null);
      setPriceRows([{ product_id: "", unit_price: "" }]);
      await load();
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Catálogo y precios"
        description="Productos, reglas de recurrencia, sustitutos y listas de precios."
        actions={
          canManage && (
            <>
              <button type="button" className="btn-secondary" onClick={() => setPriceEditor("new")}>
                <Tags className="size-4" aria-hidden="true" /> Nueva lista
              </button>
              <button type="button" className="btn-primary" onClick={() => setProductEditor("new")}>
                <Plus className="size-4" aria-hidden="true" /> Nuevo producto
              </button>
            </>
          )
        }
      />
      {loadError && (
        <p className="error-text" role="alert">
          {loadError}{" "}
          <button type="button" className="underline" onClick={() => void load()}>
            Reintentar
          </button>
        </p>
      )}
      <Panel
        title="Productos"
        description={
          productMeta === undefined ? "Cargando…" : `${productMeta.total} productos${hasFilters ? " con estos filtros" : ""}`
        }
        bodyClassName="p-0"
      >
        <div className="flex flex-wrap items-center gap-3 border-b border-line px-5 py-4">
          <input
            className="input w-64"
            type="search"
            aria-label="Buscar producto"
            placeholder="Buscar nombre o SKU…"
            value={search}
            onChange={(event) => filter(setSearch)(event.target.value)}
          />
          <div className="w-48">
            <Select
              aria-label="Categoría"
              options={[
                { value: "", label: "Todas las categorías" },
                ...facets.categories.map((item) => ({ value: item, label: item })),
              ]}
              value={category}
              onChange={filter(setCategory)}
            />
          </div>
          <div className="w-48">
            <Select
              aria-label="Marca"
              options={[{ value: "", label: "Todas las marcas" }, ...facets.brands.map((item) => ({ value: item, label: item }))]}
              value={brand}
              onChange={filter(setBrand)}
            />
          </div>
          <div className="w-56">
            <Select
              aria-label="Recurrencia"
              options={[{ value: "", label: "Toda recurrencia" }, ...recurrence]}
              value={recurrenceType}
              onChange={filter(setRecurrenceType)}
            />
          </div>
          <div className="w-44">
            <Select aria-label="Ciclo" options={cycleOptions} value={cycle} onChange={filter(setCycle)} />
          </div>
          <div className="w-48">
            <Select aria-label="Estado" options={statusOptions} value={status} onChange={filter(setStatus)} />
          </div>
          {hasFilters && (
            <button type="button" className="text-sm font-medium text-brand-700 underline" onClick={clearFilters}>
              Limpiar filtros
            </button>
          )}
        </div>
        <div className="relative">
          <LoadingOverlay show={productsLoading && products !== null} />
          <div className="table-scroll-capped">
            <table className="table">
              <thead>
                <tr>
                  <th>Producto</th>
                  <th>SKU</th>
                  <th>Categoría</th>
                  <th>Marca / presentación</th>
                  <th>Precio (con IVA)</th>
                  <th>Recurrencia</th>
                  <th>Ciclo / aviso</th>
                  <th>Sustitutos</th>
                  {canManage && <th />}
                </tr>
              </thead>
              <tbody>
                {products === null && <SkeletonRows columns={canManage ? 9 : 8} />}
                {products?.map((product) => (
                  <tr key={product.id}>
                    <td className="font-medium">
                      {product.name}
                      {!product.is_active && <span className="ml-2 text-xs font-normal text-muted">(inactivo)</span>}
                    </td>
                    <td>{product.sku || "—"}</td>
                    <td>{product.category || "—"}</td>
                    <td>{[product.brand, product.presentation].filter(Boolean).join(" · ") || "—"}</td>
                    <td className="whitespace-nowrap">
                      {typeof product.attributes.price === "number" ? formatMoney(product.attributes.price, tenant) : "—"}
                    </td>
                    <td>{recurrence.find((item) => item.value === product.recurrence_type)?.label ?? product.recurrence_type}</td>
                    <td>{product.cycle_days ? `${product.cycle_days} d / ${product.reminder_days ?? 0} d antes` : "—"}</td>
                    <td>{product.substitute_group || "—"}</td>
                    {canManage && (
                      <td className="text-right">
                        <button
                          type="button"
                          className="btn-secondary px-2.5 py-1.5"
                          onClick={() => setProductEditor(product)}
                          aria-label={`Editar ${product.name}`}
                        >
                          <Pencil className="size-4" aria-hidden="true" />
                        </button>
                      </td>
                    )}
                  </tr>
                ))}
                {products?.length === 0 && (
                  <tr>
                    <td colSpan={canManage ? 9 : 8} className="py-8">
                      {hasFilters ? (
                        <EmptyState
                          icon={<Box className="size-6" aria-hidden="true" />}
                          title="Ningún producto con estos filtros"
                        >
                          Cambia o limpia los filtros para ver más productos.
                        </EmptyState>
                      ) : (
                        <EmptyState icon={<Box className="size-6" aria-hidden="true" />} title="Catálogo vacío">
                          Agrega productos manualmente o sincronízalos desde tu sistema de origen.
                        </EmptyState>
                      )}
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>
        {productMeta && (
          <Pager
            page={productMeta.current_page}
            lastPage={productMeta.last_page}
            total={productMeta.total}
            noun="productos"
            loading={productsLoading}
            onPage={setPage}
          />
        )}
      </Panel>
      <Panel
        title="Listas de precios"
        description={priceLists === null ? "Cargando…" : `${priceLists.length} listas`}
        bodyClassName="p-0"
      >
        <div className="table-scroll-capped">
          <table className="table">
            <thead>
              <tr>
                <th>Lista</th>
                <th>Clave</th>
                <th>Moneda</th>
                <th>Productos</th>
                <th>Estado</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {priceLists === null && <SkeletonRows columns={6} />}
              {priceLists?.map((list) => (
                <tr key={list.id}>
                  <td className="font-medium">{list.name}</td>
                  <td>
                    <code>{list.key}</code>
                  </td>
                  <td>{list.currency}</td>
                  <td>{list.items.length}</td>
                  <td>{list.is_active ? "Activa" : "Inactiva"}</td>
                  <td>
                    <button
                      type="button"
                      className="btn-secondary px-2.5 py-1.5"
                      aria-label={`Editar lista ${list.name}`}
                      onClick={() => {
                        setPriceRows(
                          list.items.map((item) => ({
                            product_id: String(item.product_id),
                            unit_price: String(item.unit_price),
                            product: { id: item.product_id, name: item.product_name, sku: item.sku },
                          })),
                        );
                        setPriceEditor(list);
                      }}
                    >
                      <Pencil className="size-4" aria-hidden="true" />
                    </button>
                  </td>
                </tr>
              ))}
              {priceLists?.length === 0 && (
                <tr>
                  <td colSpan={6} className="py-8 text-center text-sm text-muted">
                    Todavía no hay listas de precios.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </Panel>

      <Modal
        open={productEditor !== null}
        onClose={() => {
          setProductEditor(null);
          productAction.clearError();
        }}
        busy={productAction.pending}
        title={editingProduct ? "Editar producto" : "Nuevo producto"}
        description="Define sus atributos comerciales y su ciclo de recompra."
        size="lg"
      >
        <form key={editingProduct?.id ?? "new-product"} className="grid gap-4 sm:grid-cols-2" onSubmit={saveProduct}>
          <label className="field">
            Nombre
            <input className="input" name="name" required maxLength={255} defaultValue={editingProduct?.name ?? ""} />
            <FieldError message={productAction.error?.field("name")} />
          </label>
          <label className="field">
            SKU
            <input className="input" name="sku" maxLength={120} defaultValue={editingProduct?.sku ?? ""} />
            <FieldError message={productAction.error?.field("sku")} />
          </label>
          <label className="field">
            Categoría
            <input className="input" name="category" maxLength={160} defaultValue={editingProduct?.category ?? ""} />
          </label>
          <label className="field">
            Marca
            <input className="input" name="brand" maxLength={160} defaultValue={editingProduct?.brand ?? ""} />
          </label>
          <label className="field">
            Presentación
            <input
              className="input"
              name="presentation"
              maxLength={160}
              placeholder="30 tabletas, 2 kg…"
              defaultValue={editingProduct?.presentation ?? ""}
            />
          </label>
          <label className="field">
            Recurrencia
            <Select name="recurrence_type" options={recurrence} defaultValue={editingProduct?.recurrence_type ?? "occasional"} />
          </label>
          <label className="field">
            Ciclo estimado (días)
            <input className="input" name="cycle_days" type="number" min={1} defaultValue={editingProduct?.cycle_days ?? ""} />
          </label>
          <label className="field">
            Anticipación del aviso (días)
            <input
              className="input"
              name="reminder_days"
              type="number"
              min={0}
              defaultValue={editingProduct?.reminder_days ?? ""}
            />
          </label>
          <label className="field sm:col-span-2">
            Grupo de sustitutos
            <input
              className="input"
              name="substitute_group"
              maxLength={120}
              placeholder="misma categoría y presentación"
              defaultValue={editingProduct?.substitute_group ?? ""}
            />
          </label>
          <label className="flex items-center gap-2 text-sm sm:col-span-2">
            <input
              type="checkbox"
              name="is_active"
              className="size-4 accent-brand-700"
              defaultChecked={editingProduct?.is_active ?? true}
            />{" "}
            Producto activo
          </label>
          <div className="sm:col-span-2">
            <ModalActions
              error={
                productAction.error && Object.keys(productAction.error.errors).length === 0 ? productAction.error.message : null
              }
            >
              <button
                type="button"
                className="btn-secondary"
                disabled={productAction.pending}
                onClick={() => setProductEditor(null)}
              >
                Cancelar
              </button>
              <ActionButton type="submit" pending={productAction.pending} pendingLabel="Guardando…">
                Guardar producto
              </ActionButton>
            </ModalActions>
          </div>
        </form>
      </Modal>
      <Modal
        open={priceEditor !== null}
        onClose={() => {
          setPriceEditor(null);
          priceAction.clearError();
        }}
        busy={priceAction.pending}
        title={editingPriceList ? "Editar lista de precios" : "Nueva lista de precios"}
        description="Asigna precios y fechas de vigencia."
        size="lg"
      >
        <form key={editingPriceList?.id ?? "new-price-list"} className="space-y-4" onSubmit={savePriceList}>
          <div className="grid gap-4 sm:grid-cols-3">
            <label className="field">
              Nombre
              <input className="input" name="name" required defaultValue={editingPriceList?.name ?? ""} />
            </label>
            <label className="field">
              Clave API
              <input
                className="input"
                name="key"
                required
                disabled={editingPriceList !== null}
                pattern="[a-z][a-z0-9_-]*"
                defaultValue={editingPriceList?.key ?? ""}
              />
            </label>
            <label className="field">
              Moneda
              <input
                className="input"
                name="currency"
                defaultValue={editingPriceList?.currency ?? "COP"}
                required
                maxLength={3}
              />
            </label>
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="field">
              Vigente desde
              <input
                className="input"
                name="starts_at"
                type="datetime-local"
                defaultValue={editingPriceList?.starts_at?.slice(0, 16) ?? ""}
              />
            </label>
            <label className="field">
              Vigente hasta
              <input
                className="input"
                name="ends_at"
                type="datetime-local"
                defaultValue={editingPriceList?.ends_at?.slice(0, 16) ?? ""}
              />
            </label>
          </div>
          <label className="flex items-center gap-2 text-sm">
            <input
              type="checkbox"
              name="is_active"
              className="size-4 accent-brand-700"
              defaultChecked={editingPriceList?.is_active ?? true}
            />{" "}
            Lista activa
          </label>
          {priceRows.map((row, index) => (
            <div key={index} className="grid gap-3 sm:grid-cols-[1fr_10rem_auto]">
              <ProductSelect
                initial={row.product}
                value={row.product_id}
                onChange={(value) =>
                  setPriceRows((current) =>
                    current.map((item, position) => (position === index ? { ...item, product_id: value } : item)),
                  )
                }
              />
              <input
                aria-label="Precio unitario"
                className="input"
                type="number"
                min="0"
                step="0.01"
                placeholder="Precio"
                value={row.unit_price}
                onChange={(event) =>
                  setPriceRows((current) =>
                    current.map((item, position) => (position === index ? { ...item, unit_price: event.target.value } : item)),
                  )
                }
              />
              <button
                type="button"
                className="btn-secondary"
                onClick={() =>
                  setPriceRows((current) =>
                    current.length > 1
                      ? current.filter((_, position) => position !== index)
                      : [{ product_id: "", unit_price: "" }],
                  )
                }
              >
                Quitar
              </button>
            </div>
          ))}
          <button
            type="button"
            className="btn-secondary"
            onClick={() => setPriceRows((current) => [...current, { product_id: "", unit_price: "" }])}
          >
            Agregar producto
          </button>
          <ModalActions
            error={priceAction.error && Object.keys(priceAction.error.errors).length === 0 ? priceAction.error.message : null}
          >
            <button type="button" className="btn-secondary" disabled={priceAction.pending} onClick={() => setPriceEditor(null)}>
              Cancelar
            </button>
            <ActionButton type="submit" pending={priceAction.pending} pendingLabel="Guardando…">
              Guardar lista
            </ActionButton>
          </ModalActions>
        </form>
      </Modal>
    </div>
  );
}

export default function CatalogPage() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <CatalogScreen />
      </Suspense>
    </RequirePermission>
  );
}
