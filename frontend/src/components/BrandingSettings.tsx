"use client";

import { ImageUp, RotateCcw, Trash2 } from "lucide-react";
import { type ChangeEvent, type CSSProperties, type FormEvent, useEffect, useRef, useState } from "react";

import { useBranding } from "@/components/BrandingProvider";
import { useTenantSession } from "@/components/session";
import { Brand } from "@/components/ui/Brand";
import { ActionButton, FieldError } from "@/components/ui/feedback";
import { Notice, Panel } from "@/components/ui/PageHeader";
import { requestApi } from "@/lib/api/client";
import { type Branding, brandPalette, DEFAULT_COLOR, DEFAULT_PALETTE, isAdjusted, isHexColor } from "@/lib/branding";
import { useAction } from "@/lib/useAction";

const MAX_LOGO_BYTES = 1024 * 1024;
const LOGO_TYPES = ["image/png", "image/jpeg", "image/webp"];

/** Main color and logo of the company, with a preview before saving. Only its owner can change them. */
export function BrandingSettings() {
  const { tenant } = useTenantSession();
  const branding = useBranding();
  const saving = useAction();
  const fileInput = useRef<HTMLInputElement>(null);
  const [color, setColor] = useState(branding.color ?? "");
  const [logo, setLogo] = useState<{ file: File; url: string } | null>(null);
  const [removeLogo, setRemoveLogo] = useState(false);
  const [logoError, setLogoError] = useState<string | null>(null);

  useEffect(() => () => {
    if (logo) URL.revokeObjectURL(logo.url);
  }, [logo]);

  if (!tenant.roles.includes("owner")) {
    return (
      <Panel className="mt-6" title="Personalización" description="Color principal y logo de la empresa.">
        <p className="text-sm text-muted">Solo el propietario de la empresa puede cambiar el color y el logo.</p>
      </Panel>
    );
  }

  const validColor = isHexColor(color);
  const colorError = color !== "" && !validColor ? `Escribe el color con # y 6 dígitos, por ejemplo ${DEFAULT_COLOR}.` : saving.error?.field("color");
  const shownLogo = logo?.url ?? (removeLogo ? null : branding.logoUrl);
  const changed = color.toLowerCase() !== (branding.color ?? "") || logo !== null || (removeLogo && branding.logoUrl !== null);

  function pickLogo(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    event.target.value = ""; // Picking the same file again must fire a change.
    if (!file) return;
    saving.clearError();
    if (!LOGO_TYPES.includes(file.type)) {
      setLogoError("El logo debe ser una imagen PNG, JPG o WebP.");
    } else if (file.size > MAX_LOGO_BYTES) {
      setLogoError("El logo puede pesar hasta 1 MB.");
    } else {
      setLogoError(null);
      setRemoveLogo(false);
      setLogo({ file, url: URL.createObjectURL(file) });
    }
  }

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const body = new FormData();
    body.set("color", color);
    if (logo) body.set("logo", logo.file);
    else if (removeLogo) body.set("remove_logo", "1");

    await saving.run(
      async () => {
        const result = await requestApi<{ data: Branding }>("/tenant/branding", { method: "POST", body });
        branding.update(result.data);
        setColor(result.data.color ?? "");
        setLogo(null);
        setRemoveLogo(false);
      },
      { success: "Personalización guardada.", fallback: "No se pudo guardar la personalización." },
    );
  }

  return (
    <Panel
      className="mt-6"
      title="Personalización"
      description="Color principal y logo que ven tu equipo y tus clientes: menú, botones y formularios. En el ingreso se ve tu logo con los colores de Rayo CRM. Solo el propietario puede cambiarlos."
    >
      <form className="grid gap-8 lg:grid-cols-[minmax(0,1fr)_20rem]" onSubmit={save}>
        <div className="space-y-6">
          <div className="field">
            <label htmlFor="brand-color">Color principal</label>
            <div className="flex flex-wrap items-center gap-2">
              <input
                type="color"
                aria-label="Elegir color"
                className="h-10 w-14 cursor-pointer rounded-lg border border-line bg-white p-1"
                value={validColor ? color : DEFAULT_COLOR}
                onChange={(event) => setColor(event.target.value)}
              />
              <input
                id="brand-color"
                className="input w-32 font-mono"
                placeholder={DEFAULT_COLOR}
                maxLength={7}
                value={color}
                onChange={(event) => setColor(event.target.value.trim())}
              />
              {color !== "" && (
                <button type="button" className="btn-ghost px-3" onClick={() => setColor("")}>
                  <RotateCcw className="size-4" aria-hidden="true" />
                  Usar el de Rayo CRM
                </button>
              )}
            </div>
            <FieldError message={colorError} />
            {validColor && isAdjusted(color) && (
              <span className="text-xs font-normal text-muted">
                En botones y menú usamos un tono ajustado de este color para que los textos se lean bien.
              </span>
            )}
          </div>

          <div className="field">
            <span>Logo</span>
            <div className="flex flex-wrap items-center gap-2">
              <input ref={fileInput} type="file" className="sr-only" tabIndex={-1} aria-label="Archivo del logo" accept={LOGO_TYPES.join(",")} onChange={pickLogo} />
              <button type="button" className="btn-secondary" onClick={() => fileInput.current?.click()}>
                <ImageUp className="size-4" aria-hidden="true" />
                {shownLogo ? "Cambiar logo" : "Subir logo"}
              </button>
              {shownLogo && (
                <button
                  type="button"
                  className="btn-ghost px-3"
                  onClick={() => {
                    setLogo(null);
                    setRemoveLogo(true);
                  }}
                >
                  <Trash2 className="size-4" aria-hidden="true" />
                  Quitar logo
                </button>
              )}
            </div>
            <span className="text-xs font-normal text-muted">
              PNG, JPG o WebP, hasta 1 MB. {shownLogo ? "" : "Mientras no subas uno se muestra el logo de Rayo CRM."}
            </span>
            <FieldError message={logoError ?? saving.error?.field("logo")} />
          </div>

          {saving.error && Object.keys(saving.error.errors).length === 0 && <Notice tone="error">{saving.error.message}</Notice>}
          <ActionButton type="submit" pending={saving.pending} pendingLabel="Guardando…" disabled={!changed || (color !== "" && !validColor)}>
            Guardar personalización
          </ActionButton>
        </div>

        <Preview name={tenant.name} color={validColor ? color : null} logoUrl={shownLogo} />
      </form>
    </Panel>
  );
}

/** A small piece of the app drawn with the color being picked: the tokens change only inside it. */
function Preview({ name, color, logoUrl }: { name: string; color: string | null; logoUrl: string | null }) {
  const style = (color === null ? DEFAULT_PALETTE : brandPalette(color)) as CSSProperties;
  return (
    <div>
      <p className="mb-1.5 text-sm font-medium text-ink">Vista previa</p>
      <div className="overflow-hidden rounded-xl border border-line bg-canvas" style={style} aria-hidden="true">
        <div className="relative isolate bg-gradient-to-b from-brand-900 to-brand-950 px-4 py-3">
          <Brand caption={name} logoUrl={logoUrl} />
          <div className="nav-glow mt-3 rounded-lg px-3 py-1.5 text-sm font-semibold text-white">Inicio</div>
          <div className="px-3 py-1.5 text-sm font-medium text-brand-100">Cuentas</div>
        </div>
        <div className="flex items-center gap-3 p-4">
          <span className="btn-primary">Guardar</span>
          <span className="text-sm font-medium text-brand-700">Ver detalle</span>
        </div>
      </div>
    </div>
  );
}
