"use client";

import { useEffect, useMemo, useState } from "react";

import { Notice } from "@/components/ui/PageHeader";
import { Select } from "@/components/ui/Select";
import { errorMessage, requestApi } from "@/lib/api/client";

/** How a WhatsApp journey template is sent through Bridge: an approved Meta template and what fills each variable. */
export type BridgeLink = {
  phone_number_id: string;
  template_id: string | null;
  template_name: string;
  language: string;
  header_text: string | null;
  body: string;
  variables: Record<string, string>;
};

type Line = { id: string; phone: string | null; name: string | null };
type BridgeTemplate = {
  id: string;
  name: string;
  language: string;
  body: string;
  header: { format: string; text: string | null };
  buttons: { type: string; value: string | null }[];
  variables: string[];
  examples: Record<string, string>;
};
type Option = { value: string; label: string };

const VARIABLE = /{{\s*([a-z][a-z0-9_]*)\s*}}/g;

/** Whether the company has Bridge connected; null while it is asked. */
export function useBridgeConnected(): boolean | null {
  const [connected, setConnected] = useState<boolean | null>(null);
  useEffect(() => {
    requestApi<{ data: { configured: boolean } }>("/communications/bridge")
      .then((result) => setConnected(result.data.configured))
      .catch(() => setConnected(false));
  }, []);
  return connected;
}

/**
 * Picks the Meta-approved Bridge template a WhatsApp reminder is sent with and
 * which CRM data fills each of its variables. Meta only lets a business start a
 * conversation with an approved template, so free text is not possible here.
 */
export function BridgeTemplateLink({
  value,
  onChange,
  variables,
  aliases = {},
  errors,
}: {
  value: BridgeLink | null;
  onChange: (value: BridgeLink | null) => void;
  variables: Option[];
  /** Short names ({{nombre}}) => catalog variable: a Meta variable with that name fills itself. */
  aliases?: Record<string, string>;
  errors: (field: string) => string | undefined;
}) {
  const [lines, setLines] = useState<Line[] | null>(null);
  const [line, setLine] = useState(value?.phone_number_id ?? "");
  const [loaded, setLoaded] = useState<{ line: string; items: BridgeTemplate[] } | null>(null);
  const [error, setError] = useState("");
  // A template with an image, video or document header can't be sent from a reminder yet.
  const [mediaPicked, setMediaPicked] = useState<string | null>(null);

  useEffect(() => {
    requestApi<{ data: Line[] }>("/communications/bridge/numbers")
      .then((result) => {
        setLines(result.data);
        if (!line && result.data.length === 1) setLine(result.data[0].id);
      })
      .catch((caught) => setError(errorMessage(caught, "No se pudieron cargar las líneas de WhatsApp.")));
    // Only on open: the line picked later is the user's.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (!line) return;
    requestApi<{ data: BridgeTemplate[] }>(`/communications/bridge/templates?phone_number_id=${line}&status=APPROVED`)
      .then((result) => setLoaded({ line, items: result.data }))
      .catch((caught) => setError(errorMessage(caught, "No se pudieron cargar las plantillas aprobadas.")));
  }, [line]);

  const templates = loaded?.line === line ? loaded.items : null;
  const chosen = templates?.find((item) => item.name === value?.template_name && item.language === value?.language) ?? null;
  const urlVariable = chosen?.buttons.some((button) => button.type === "URL" && /{{/.test(button.value ?? ""));

  async function choose(id: string) {
    const template = templates?.find((item) => item.id === id);
    setMediaPicked(template && !["NONE", "TEXT"].includes(template.header.format) ? template.name : null);
    if (!template || !["NONE", "TEXT"].includes(template.header.format)) return onChange(null);
    const names = [...new Set([...`${template.header.text ?? ""} ${template.body}`.matchAll(VARIABLE)].map((match) => match[1]))];
    // What was saved for this template (by a journey or from Plantillas) comes first; a short name fills itself.
    const saved = await requestApi<{ data: { variables: Record<string, string> } }>(
      `/communications/bridge/templates/${template.id}/variables`,
    )
      .then((result) => result.data.variables)
      .catch(() => ({}) as Record<string, string>);
    onChange({
      phone_number_id: line,
      template_id: template.id,
      template_name: template.name,
      language: template.language,
      header_text: template.header.format === "TEXT" ? template.header.text : null,
      body: template.body,
      variables: Object.fromEntries(names.map((name) => [name, value?.variables[name] || saved[name] || aliases[name] || ""])),
    });
  }

  const preview = useMemo(() => {
    if (!value) return "";
    const label = (key: string) =>
      variables
        .find((item) => item.value === key)
        ?.label.split(" · ")
        .pop() ?? "";
    const fill = (text: string) =>
      text.replace(VARIABLE, (_, name: string) => (value.variables[name] ? `[${label(value.variables[name])}]` : `{{${name}}}`));
    return [value.header_text ? fill(value.header_text) : null, fill(value.body)].filter(Boolean).join("\n\n");
  }, [value, variables]);

  return (
    <div className="space-y-4 rounded-xl border border-line p-4 sm:col-span-2">
      <div>
        <p className="font-medium text-ink">Plantilla aprobada en Bridge</p>
        <p className="text-sm text-muted">
          Los recordatorios de WhatsApp salen por Bridge. Meta solo deja iniciar la conversación con una plantilla aprobada, así
          que eliges una de Plantillas → WhatsApp aprobadas (Meta) y qué dato del cliente llena cada variable.
        </p>
      </div>
      {error && <Notice tone="error">{error}</Notice>}
      <div className="grid gap-4 sm:grid-cols-2">
        <label className="field">
          Línea de WhatsApp
          <Select
            options={(lines ?? []).map((item) => ({
              value: item.id,
              label: `${item.name ?? "Línea"} · ${item.phone ?? item.id}`,
            }))}
            value={line}
            loading={lines === null}
            placeholder="Elige la línea"
            onChange={(next) => {
              setLine(next);
              setMediaPicked(null);
              onChange(null);
            }}
          />
        </label>
        <label className="field">
          Plantilla
          <Select
            options={(templates ?? []).map((item) => ({ value: item.id, label: `${item.name} · ${item.language}` }))}
            value={chosen?.id ?? ""}
            disabled={!line}
            loading={line !== "" && templates === null}
            placeholder={line ? "Elige la plantilla" : "Primero elige la línea"}
            onChange={(id) => void choose(id)}
          />
          {templates?.length === 0 && (
            <span className="text-xs text-muted">
              Esta línea no tiene plantillas aprobadas. Créalas en Plantillas → WhatsApp aprobadas (Meta).
            </span>
          )}
          {value && !chosen && templates !== null && (
            <span className="text-xs text-muted">
              Vinculada a {value.template_name} ({value.language}), que ya no aparece aprobada en esta línea.
            </span>
          )}
          <span className="error-text">{errors("bridge.template_name") ?? errors("bridge")}</span>
        </label>
      </div>
      {mediaPicked && (
        <Notice tone="error">
          La plantilla {mediaPicked} lleva imagen, video o documento en el encabezado, y los recordatorios todavía no los envían.
          Elige una con encabezado de texto o sin encabezado.
        </Notice>
      )}
      {urlVariable && (
        <Notice tone="info">
          El botón con enlace variable de esta plantilla no se llena desde el CRM: sale con el enlace base.
        </Notice>
      )}
      {value && Object.keys(value.variables).length > 0 && (
        <div className="grid gap-3 sm:grid-cols-2">
          <p className="text-xs text-muted sm:col-span-2">
            Se guarda para esta plantilla: otros recorridos y las campañas que la usen la llenan igual.
          </p>
          {Object.keys(value.variables).map((name) => (
            <label key={name} className="field">
              Variable {`{{${name}}}`}
              <Select
                options={variables}
                value={value.variables[name]}
                placeholder="Elige el dato del cliente"
                onChange={(key) => onChange({ ...value, variables: { ...value.variables, [name]: key } })}
              />
              {chosen?.examples[name] && <span className="text-xs text-muted">Ejemplo en Meta: {chosen.examples[name]}</span>}
              <span className="error-text">{errors(`bridge.variables.${name}`)}</span>
            </label>
          ))}
        </div>
      )}
      {value && (
        <div>
          <p className="text-sm font-medium text-ink">Así sale</p>
          <p className="mt-1 whitespace-pre-wrap rounded-lg bg-canvas p-3 text-sm">{preview}</p>
          <p className="mt-1 text-xs text-muted">
            Si al cliente le falta un dato, ese mensaje queda como fallido en el Historial, porque Meta no acepta variables
            vacías.
          </p>
        </div>
      )}
    </div>
  );
}
