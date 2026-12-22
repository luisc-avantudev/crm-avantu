"use client";

import { Trash2 } from "lucide-react";
import { type FormEvent, type ReactNode, useState } from "react";

import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Modal, ModalActions } from "@/components/ui/Modal";
import { Tabs } from "@/components/ui/Tabs";
import { requestApi } from "@/lib/api/client";
import type { PlanCatalogEntry } from "@/lib/saas";
import { useAction } from "@/lib/useAction";

import type { Tenant } from "./data";
import { BillingPanel, BridgePanel, CustomDomainPanel, EmailDomainsPanel, ModulesPanel, type TenantPanelProps, useReportBusy } from "./modals";
import { WhatsAppPanel } from "./WhatsAppPanel";

type SettingsTab = { value: string; label: string; description: string; render: (props: TenantPanelProps) => ReactNode };

/**
 * Everything the platform administrator sets for a company, one tab each.
 * Mount it with the company's id as key. A tab loads the first time it is
 * opened and stays mounted, so changing tabs doesn't lose what was typed.
 */
export function TenantSettingsModal({
  tenant,
  modules,
  plans,
  onClose,
  onChanged,
}: {
  tenant: Tenant;
  modules: string[];
  plans: PlanCatalogEntry[];
  onClose: () => void;
  onChanged: () => Promise<void>;
}) {
  const tabs: SettingsTab[] = [
    {
      value: "billing",
      label: "Suscripción",
      description: "Plan, precio, facturas y pagos. Una factura vencida pasa a mora y, tras los días de gracia, suspende la empresa.",
      render: (props) => <BillingPanel {...props} />,
    },
    {
      value: "modules",
      label: "Módulos",
      description:
        "Cada módulo sigue lo que incluye el plan, salvo que lo actives o desactives solo para esta empresa. Desactivar un módulo oculta sus funciones; no borra datos.",
      render: (props) => <ModulesPanel {...props} modules={modules} plans={plans} />,
    },
    {
      value: "email-domains",
      label: "Dominios de correo",
      description: "Limita los usuarios de la empresa a sus correos corporativos. Solo tú puedes cambiarlo: la empresa no puede quitar esta restricción.",
      render: (props) => <EmailDomainsPanel {...props} />,
    },
    {
      value: "custom-domain",
      label: "Dominio propio",
      description:
        "La empresa puede abrir el CRM en su propio dominio, además de su subdominio. Solo tú lo configuras, y solo funciona cuando el DNS demuestra que el dominio es de la empresa.",
      render: (props) => <CustomDomainPanel {...props} />,
    },
    {
      value: "whatsapp",
      label: "WhatsApp",
      description: "Elige con qué servicio atiende la empresa sus conversaciones de WhatsApp. Las campañas y los recordatorios siguen saliendo por Bridge.",
      render: (props) => <WhatsAppPanel {...props} />,
    },
    {
      value: "bridge",
      label: "Bridge",
      description:
        "La clave API identifica a la empresa en Bridge: con ella solo se ven y crean sus campañas, plantillas y remitentes. Se prueba antes de guardarla, se guarda cifrada y no se vuelve a mostrar.",
      render: (props) => <BridgePanel {...props} />,
    },
    {
      value: "delete",
      label: "Eliminar",
      description: `Esta acción elimina permanentemente ${tenant.name}, sus cuentas, archivos y registros.`,
      render: (props) => <DeletePanel {...props} />,
    },
  ];
  const [active, setActive] = useState("billing");
  const [visited, setVisited] = useState<string[]>(["billing"]);
  const [busy, setBusy] = useState(false);

  function open(value: string) {
    if (busy) return;
    setActive(value);
    setVisited((current) => (current.includes(value) ? current : [...current, value]));
  }

  return (
    <Modal open onClose={onClose} busy={busy} size="xl" title={`Configurar ${tenant.name}`}>
      <div className="flex min-h-[min(44rem,calc(88dvh-6.5rem))] flex-col">
        <div className="sticky -top-5 z-10 -mx-6 -mt-5 mb-5 shrink-0 bg-white px-6 pt-2">
          <Tabs tabs={tabs} value={active} onChange={open} label={`Configuración de ${tenant.name}`} />
        </div>
        {tabs
          .filter((tab) => visited.includes(tab.value))
          .map((tab) => (
            <div key={tab.value} role="tabpanel" aria-label={tab.label} hidden={tab.value !== active} className="flex flex-1 flex-col gap-5">
              <p className="text-sm text-muted">{tab.description}</p>
              {tab.render({ tenant, onBusyChange: setBusy, onChanged, onClose })}
            </div>
          ))}
      </div>
    </Modal>
  );
}

function DeletePanel({ tenant, onBusyChange, onChanged, onClose }: TenantPanelProps) {
  const removing = useAction();
  useReportBusy(removing.pending, onBusyChange);

  async function remove(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const deleted = await removing.run(
      async () => {
        await requestApi<void>(`/admin/tenants/${tenant.id}`, {
          method: "DELETE",
          body: JSON.stringify({ confirm_slug: String(form.get("confirm_slug") ?? "") }),
        });
      },
      { success: `${tenant.name} y sus datos fueron eliminados.`, fallback: "No se pudo eliminar la empresa." },
    );
    if (deleted) {
      onClose();
      await onChanged();
    }
  }

  return (
    <form className="flex flex-1 flex-col gap-4" onSubmit={remove}>
      <label className="field">
        <span>
          Escribe <code className="rounded bg-canvas px-1.5 py-0.5">{tenant.slug}</code> para confirmar
        </span>
        <input className="input" name="confirm_slug" required autoComplete="off" />
        <FieldError message={removing.error?.field("confirm_slug")} />
      </label>
      <div className="mt-auto">
        <ModalActions error={removing.error && Object.keys(removing.error.errors).length === 0 ? removing.error.message : null}>
          <button type="button" className="btn-secondary" disabled={removing.pending} onClick={onClose}>
            Cerrar
          </button>
          <ActionButton
            type="submit"
            className="btn-danger"
            pending={removing.pending}
            pendingLabel="Eliminando…"
            icon={<Trash2 className="size-4" aria-hidden="true" />}
          >
            Eliminar empresa
          </ActionButton>
        </ModalActions>
      </div>
    </form>
  );
}
