"use client";

import { Copy } from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { AccountSelect } from "@/components/sales/AccountSelect";
import { useTenantSession } from "@/components/session";
import { ActionButton, LoadingOverlay, SkeletonRows } from "@/components/ui/feedback";
import { Modal } from "@/components/ui/Modal";
import { Pager } from "@/components/ui/Pager";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";
import { type DataForm, type FormLink, LINK_SOURCES, linkStatus } from "@/lib/dataForms";
import { formatDateTime } from "@/lib/format";
import { useAction } from "@/lib/useAction";

type Page = { data: FormLink[]; meta: { current_page: number; last_page: number; total: number } };

const STATUS_FILTERS = [
  { value: "", label: "Todos" },
  { value: "submitted", label: "Respondidos" },
  { value: "opened", label: "Abiertos sin responder" },
  { value: "pending", label: "Vigentes sin responder" },
  { value: "expired", label: "Vencidos sin responder" },
  { value: "locked", label: "Bloqueados" },
];

const TONES = {
  success: "bg-emerald-50 text-emerald-700",
  info: "bg-brand-50 text-brand-800",
  muted: "bg-canvas text-muted",
  danger: "bg-red-50 text-red-700",
};

async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text);
    toast.success("Enlace copiado.");
  } catch {
    window.prompt("Copia el enlace:", text);
  }
}

/** The personal links of a form: who got one, from where and whether they answered; plus a link by hand for one account. */
export function FormLinks({ form, canManage, onClose }: { form: DataForm | null; canManage: boolean; onClose: () => void }) {
  const { tenant } = useTenantSession();
  const [links, setLinks] = useState<Page | null>(null);
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(false);
  const [account, setAccount] = useState("");
  const [issued, setIssued] = useState<FormLink | null>(null);
  const action = useAction();

  const load = useCallback(async () => {
    if (!form) return;
    setLoading(true);
    try {
      setLinks(await requestApi<Page>(`/data-forms/${form.id}/links?page=${page}${status ? `&status=${status}` : ""}`));
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudieron cargar los enlaces."));
    } finally {
      setLoading(false);
    }
  }, [form, page, status]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  useEffect(() => {
    if (form) return;
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setLinks(null);
    setIssued(null);
    setAccount("");
    setPage(1);
    setStatus("");
  }, [form]);

  async function issue() {
    if (!form || !account) return;
    let result: FormLink | null = null;
    const ok = await action.run(
      async () => {
        result = (
          await requestApi<{ data: FormLink }>(`/data-forms/${form.id}/links`, {
            method: "POST",
            body: JSON.stringify({ account_id: Number(account) }),
          })
        ).data;
      },
      { fallback: "No se pudo generar el enlace." },
    );
    if (ok && result) {
      setIssued(result);
      void load();
    }
  }

  async function revoke(link: FormLink) {
    if (
      !form ||
      !window.confirm(`¿Desactivar el enlace de ${link.account_name ?? "esta cuenta"}? El cliente verá que ya no es válido.`)
    )
      return;
    try {
      await requestApi(`/data-forms/${form.id}/links/${link.id}/revoke`, { method: "POST" });
      toast.success("Enlace desactivado.");
      void load();
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo desactivar el enlace."));
    }
  }

  return (
    <Modal
      open={form !== null}
      onClose={onClose}
      size="xl"
      fill
      title={`Enlaces: ${form?.name ?? ""}`}
      description="Cada fila es el enlace personal de una cuenta."
    >
      <div className="flex min-h-0 flex-1 flex-col gap-4">
        {canManage && form?.is_active && (
          <div className="rounded-lg border border-line p-4">
            <p className="text-sm font-semibold text-ink">Enlace para una cuenta</p>
            <p className="text-xs text-muted">
              Para enviarlo tú mismo por WhatsApp o correo. Si la cuenta ya tiene uno vigente, es el mismo.
            </p>
            <div className="mt-2 flex flex-wrap items-center gap-2">
              <div className="min-w-64 flex-1">
                <AccountSelect value={account} onChange={(value) => setAccount(value)} />
              </div>
              <ActionButton
                type="button"
                pending={action.pending}
                pendingLabel="Generando…"
                disabled={!account}
                onClick={() => void issue()}
              >
                Generar enlace
              </ActionButton>
            </div>
            {issued?.url && (
              <div className="mt-3 flex items-center gap-2 rounded bg-canvas px-3 py-2 text-sm">
                <code className="min-w-0 flex-1 truncate">{issued.url}</code>
                <button type="button" className="btn-secondary px-2.5 py-1" onClick={() => void copy(issued.url ?? "")}>
                  <Copy className="size-4" aria-hidden="true" /> Copiar
                </button>
              </div>
            )}
          </div>
        )}
        <div className="flex items-center gap-2">
          <span className="text-sm text-muted">Mostrar</span>
          <div className="w-64">
            <Select
              aria-label="Estado"
              options={STATUS_FILTERS}
              value={status}
              onChange={(value) => {
                setStatus(value);
                setPage(1);
              }}
            />
          </div>
        </div>
        <div className="relative min-h-0 flex-1 overflow-auto rounded-lg border border-line">
          <LoadingOverlay show={loading && links !== null} />
          <table className="table">
            <thead>
              <tr>
                <th>Cuenta</th>
                <th>Origen</th>
                <th>Estado</th>
                <th>Respondió</th>
                <th>Vence</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {links === null && <SkeletonRows columns={6} />}
              {links?.data.map((link) => {
                const shown = linkStatus(link);
                return (
                  <tr key={link.id}>
                    <td className="font-medium">
                      <a className="hover:underline" href={`/cuentas?cuenta=${link.account_id}`}>
                        {link.account_name ?? `Cuenta ${link.account_id}`}
                      </a>
                    </td>
                    <td>{LINK_SOURCES[link.source] ?? link.source}</td>
                    <td>
                      <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${TONES[shown.tone]}`}>
                        {shown.label}
                      </span>
                      {link.failed_attempts > 0 && !link.submitted_at && (
                        <span className="ml-2 text-xs text-muted">{link.failed_attempts} intentos fallidos</span>
                      )}
                    </td>
                    <td>
                      {link.submitted_at ? formatDateTime(link.submitted_at, tenant) : "—"}
                      {link.submissions > 1 && <span className="ml-1 text-xs text-muted">({link.submissions} veces)</span>}
                    </td>
                    <td>{formatDateTime(link.expires_at, tenant)}</td>
                    <td className="text-right">
                      {canManage && link.state === "open" && (
                        <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void revoke(link)}>
                          Desactivar
                        </button>
                      )}
                    </td>
                  </tr>
                );
              })}
              {links?.data.length === 0 && (
                <tr>
                  <td colSpan={6} className="py-8 text-center text-sm text-muted">
                    Todavía no hay enlaces. Se crean al guardar una campaña con este formulario, al enviar un recorrido que use su
                    variable o aquí arriba.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
        {links && (
          <Pager
            page={links.meta.current_page}
            lastPage={links.meta.last_page}
            total={links.meta.total}
            noun="enlaces"
            loading={loading}
            onPage={setPage}
          />
        )}
      </div>
    </Modal>
  );
}
