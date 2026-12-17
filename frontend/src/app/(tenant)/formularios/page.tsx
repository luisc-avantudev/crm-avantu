"use client";

import { ClipboardList, Copy, Link2, Pencil, Plus, Trash2 } from "lucide-react";
import { Suspense, useCallback, useEffect, useState } from "react";
import { toast } from "sonner";

import { FormEditor } from "@/components/forms/FormEditor";
import { FormLinks } from "@/components/forms/FormLinks";
import { RequirePermission } from "@/components/RequirePermission";
import { useCan } from "@/components/session";
import { SkeletonRows } from "@/components/ui/feedback";
import { EmptyState, PageHeader, Panel } from "@/components/ui/PageHeader";
import { Pager } from "@/components/ui/Pager";
import { errorMessage, requestApi } from "@/lib/api/client";
import { type DataForm, type FormOptions, responseRate } from "@/lib/dataForms";
import { useModalParam } from "@/lib/useModalParam";

type Page<T> = { data: T[]; meta: { current_page: number; last_page: number; total: number } };

const VERIFICATION_LABELS: Record<string, string> = {
  document_last4: "4 dígitos del documento",
  phone_last4: "4 dígitos del teléfono",
  none: "Solo el enlace",
};

function FormsScreen() {
  const canManage = useCan("accounts.manage");
  const [forms, setForms] = useState<Page<DataForm> | null>(null);
  const [options, setOptions] = useState<FormOptions | null>(null);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [editing, setEditing] = useState<DataForm | null>(null);
  const [linksOf, setLinksOf] = useState<DataForm | null>(null);
  const create = useModalParam();

  const load = useCallback(async (target: number) => {
    setLoading(true);
    try {
      setForms(await requestApi<Page<DataForm>>(`/data-forms?page=${target}`));
      setLoadError("");
    } catch (caught) {
      setLoadError(errorMessage(caught, "No se pudieron cargar los formularios."));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load(page);
  }, [load, page]);

  useEffect(() => {
    requestApi<{ data: FormOptions }>("/data-forms/options")
      .then((result) => setOptions(result.data))
      .catch(() => setOptions(null));
  }, []);

  async function remove(form: DataForm) {
    if (
      !window.confirm(
        `¿Eliminar “${form.name}”? Los enlaces ya enviados dejarán de funcionar. Lo que los clientes respondieron se queda en sus cuentas.`,
      )
    )
      return;
    try {
      await requestApi<void>(`/data-forms/${form.id}`, { method: "DELETE" });
      toast.success("Formulario eliminado.");
      await load(page);
    } catch (caught) {
      toast.error(errorMessage(caught, "No se pudo eliminar el formulario."));
    }
  }

  function asks(form: DataForm): string {
    const parts: string[] = [];
    if (form.object_label) parts.push(form.object_label);
    if (form.account_fields.length > 0) {
      const labels = form.account_fields.map((key) => options?.account_fields.find((field) => field.key === key)?.label ?? key);
      parts.push(labels.join(", "));
    }
    return parts.join(" · ") || "—";
  }

  async function copyVariable(form: DataForm) {
    await navigator.clipboard?.writeText(form.variable).catch(() => undefined);
    toast.success("Variable copiada. Pégala en una plantilla de recorrido.");
  }

  return (
    <div className="screen-fit space-y-6">
      <PageHeader
        title="Formularios"
        description="Pide a tus clientes los datos que te faltan con un enlace personal que llega en una campaña o un recorrido."
        actions={
          canManage && (
            <button type="button" className="btn-primary" onClick={create.show}>
              <Plus className="size-4" aria-hidden="true" /> Nuevo formulario
            </button>
          )
        }
      />
      <details className="card shrink-0 px-5 py-3 text-sm text-muted">
        <summary className="cursor-pointer font-semibold text-ink">¿Cómo funcionan los enlaces personales?</summary>
        <ul className="mt-2 list-disc space-y-1 pl-5">
          <li>
            Cada cliente recibe <strong>su propio enlace</strong>: no hay que buscar quién respondió, el enlace ya sabe de qué
            cuenta es. Si la campaña va a 100 clientes, se crean 100 enlaces distintos.
          </li>
          <li>
            En una <strong>campaña</strong>, elige el formulario y escribe <code>{"{{enlace}}"}</code> en el mensaje (o úsalo como
            variable de la plantilla de WhatsApp). En un <strong>recorrido</strong>, usa la variable del formulario, por ejemplo{" "}
            <code>{"{{ form.actualizacion_de_datos.link }}"}</code>.
          </li>
          <li>
            Antes de ver o cambiar algo, el cliente confirma los <strong>últimos 4 dígitos de su documento</strong> (o de su
            teléfono, si no tiene documento). Con 5 intentos fallidos el enlace se bloquea.
          </li>
          <li>
            Lo que el cliente responde se guarda directo en su cuenta (en la pestaña del objeto elegido o en sus datos) y queda
            una nota en su actividad.
          </li>
          <li>
            Un mismo cliente recibe el mismo enlace mientras siga vigente; puede volver a entrar para corregir o agregar datos.
          </li>
        </ul>
      </details>
      <Panel
        className="screen-fill"
        title="Formularios"
        description={
          forms === null ? "Cargando…" : `${forms.meta.total} ${forms.meta.total === 1 ? "formulario" : "formularios"}`
        }
        bodyClassName="table-scroll"
        actions={
          loadError && (
            <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => void load(page)}>
              Reintentar
            </button>
          )
        }
      >
        {loadError && (
          <p className="error-text px-5 py-3" role="alert">
            {loadError}
          </p>
        )}
        <table className="table">
          <thead>
            <tr>
              <th>Formulario</th>
              <th>Pide</th>
              <th>Verificación</th>
              <th title="Días que dura cada enlace desde que se envía">Vigencia</th>
              <th title="Enlaces enviados · abiertos · respondidos">Enviados · abiertos · respondidos</th>
              <th>Estado</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {forms === null && <SkeletonRows columns={7} />}
            {forms?.data.map((form) => {
              const rate = responseRate(form.stats);
              return (
                <tr key={form.id}>
                  <td>
                    <p className="font-medium">{form.name}</p>
                    <button
                      type="button"
                      className="mt-1 inline-flex items-center gap-1 rounded bg-canvas px-2 py-0.5 text-xs text-muted hover:text-ink"
                      onClick={() => void copyVariable(form)}
                      title="Copiar la variable para recorridos"
                    >
                      <code className="whitespace-nowrap">{form.variable}</code> <Copy className="size-3" aria-hidden="true" />
                    </button>
                  </td>
                  <td>{asks(form)}</td>
                  <td>{VERIFICATION_LABELS[form.verification] ?? form.verification}</td>
                  <td>{form.link_days} días</td>
                  <td>
                    {form.stats.links} · {form.stats.opened} · {form.stats.submitted}
                    {rate !== null && <span className="ml-2 text-xs text-muted">({rate} % respondió)</span>}
                  </td>
                  <td>
                    <span
                      className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${form.is_active ? "bg-emerald-50 text-emerald-700" : "bg-canvas text-muted"}`}
                    >
                      {form.is_active ? "Activo" : "Inactivo"}
                    </span>
                  </td>
                  <td className="text-right">
                    <div className="flex justify-end gap-2">
                      <button type="button" className="btn-secondary px-3 py-1.5" onClick={() => setLinksOf(form)}>
                        <Link2 className="size-4" aria-hidden="true" /> Enlaces
                      </button>
                      {canManage && (
                        <>
                          <button
                            type="button"
                            className="btn-secondary px-2.5 py-1.5"
                            onClick={() => setEditing(form)}
                            aria-label={`Editar ${form.name}`}
                          >
                            <Pencil className="size-4" aria-hidden="true" />
                          </button>
                          <button
                            type="button"
                            className="btn-danger px-2.5 py-1.5"
                            onClick={() => void remove(form)}
                            aria-label={`Eliminar ${form.name}`}
                          >
                            <Trash2 className="size-4" aria-hidden="true" />
                          </button>
                        </>
                      )}
                    </div>
                  </td>
                </tr>
              );
            })}
            {forms?.data.length === 0 && (
              <tr>
                <td colSpan={7} className="py-10">
                  <EmptyState icon={<ClipboardList className="size-6" aria-hidden="true" />} title="Todavía no hay formularios">
                    Crea uno para pedir a tus clientes los registros de un objeto, su correo o cualquier campo de la cuenta.
                  </EmptyState>
                </td>
              </tr>
            )}
          </tbody>
        </table>
        {forms && (
          <Pager
            page={forms.meta.current_page}
            lastPage={forms.meta.last_page}
            total={forms.meta.total}
            noun="formularios"
            loading={loading}
            onPage={setPage}
          />
        )}
      </Panel>
      <FormEditor
        open={create.open || editing !== null}
        form={editing}
        options={options}
        onClose={() => {
          create.hide();
          setEditing(null);
        }}
        onSaved={() => void load(page)}
      />
      <FormLinks form={linksOf} canManage={canManage} onClose={() => setLinksOf(null)} />
    </div>
  );
}

export default function FormsPage() {
  return (
    <RequirePermission permission="accounts.view">
      <Suspense>
        <FormsScreen />
      </Suspense>
    </RequirePermission>
  );
}
