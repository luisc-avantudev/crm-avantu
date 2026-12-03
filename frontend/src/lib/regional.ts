/**
 * Options for a tenant's regional settings. Currencies and locales mirror
 * `backend/config/regional.php` (regional.test.ts keeps them in sync); time
 * zones come from the runtime's IANA list.
 */

export type Option = { value: string; label: string };

export const DEFAULT_REGIONAL = { currency: "COP", timezone: "America/Bogota", locale: "es-CO" } as const;

export const CURRENCIES: Option[] = [
  { value: "COP", label: "COP · Peso colombiano" },
  { value: "USD", label: "USD · Dólar estadounidense" },
  { value: "EUR", label: "EUR · Euro" },
  { value: "MXN", label: "MXN · Peso mexicano" },
  { value: "PEN", label: "PEN · Sol peruano" },
  { value: "CLP", label: "CLP · Peso chileno" },
  { value: "ARS", label: "ARS · Peso argentino" },
  { value: "BRL", label: "BRL · Real brasileño" },
  { value: "UYU", label: "UYU · Peso uruguayo" },
  { value: "PYG", label: "PYG · Guaraní paraguayo" },
  { value: "BOB", label: "BOB · Boliviano" },
  { value: "VES", label: "VES · Bolívar venezolano" },
  { value: "CRC", label: "CRC · Colón costarricense" },
  { value: "GTQ", label: "GTQ · Quetzal guatemalteco" },
  { value: "HNL", label: "HNL · Lempira hondureño" },
  { value: "NIO", label: "NIO · Córdoba nicaragüense" },
  { value: "PAB", label: "PAB · Balboa panameño" },
  { value: "DOP", label: "DOP · Peso dominicano" },
  { value: "CAD", label: "CAD · Dólar canadiense" },
  { value: "GBP", label: "GBP · Libra esterlina" },
];

export const LOCALES: Option[] = [
  { value: "es-CO", label: "Español (Colombia)" },
  { value: "es-MX", label: "Español (México)" },
  { value: "es-PE", label: "Español (Perú)" },
  { value: "es-CL", label: "Español (Chile)" },
  { value: "es-AR", label: "Español (Argentina)" },
  { value: "es-EC", label: "Español (Ecuador)" },
  { value: "es-VE", label: "Español (Venezuela)" },
  { value: "es-UY", label: "Español (Uruguay)" },
  { value: "es-PY", label: "Español (Paraguay)" },
  { value: "es-BO", label: "Español (Bolivia)" },
  { value: "es-CR", label: "Español (Costa Rica)" },
  { value: "es-PA", label: "Español (Panamá)" },
  { value: "es-GT", label: "Español (Guatemala)" },
  { value: "es-HN", label: "Español (Honduras)" },
  { value: "es-NI", label: "Español (Nicaragua)" },
  { value: "es-SV", label: "Español (El Salvador)" },
  { value: "es-DO", label: "Español (República Dominicana)" },
  { value: "es-PR", label: "Español (Puerto Rico)" },
  { value: "es-US", label: "Español (Estados Unidos)" },
  { value: "es-ES", label: "Español (España)" },
  { value: "en-US", label: "Inglés (Estados Unidos)" },
  { value: "en-GB", label: "Inglés (Reino Unido)" },
  { value: "pt-BR", label: "Portugués (Brasil)" },
];

/**
 * The options plus `current` when it isn't one of them, so a value saved
 * before the list existed still shows instead of silently changing.
 */
export function withCurrent(options: Option[], current: string | undefined): Option[] {
  if (!current || options.some((option) => option.value === current)) return options;
  return [{ value: current, label: current }, ...options];
}

/** Every IANA time zone the runtime knows, with the defaults guaranteed present. */
export function timeZones(): string[] {
  const zones = typeof Intl.supportedValuesOf === "function" ? Intl.supportedValuesOf("timeZone") : [];
  return zones.includes(DEFAULT_REGIONAL.timezone) ? zones : [DEFAULT_REGIONAL.timezone, ...zones];
}

/** "GMT-5" style offset of a zone right now, or "" when unknown. */
export function utcOffset(zone: string, at: Date = new Date()): string {
  try {
    const part = new Intl.DateTimeFormat("en-US", { timeZone: zone, timeZoneName: "shortOffset" })
      .formatToParts(at)
      .find((p) => p.type === "timeZoneName");
    return part?.value ?? "";
  } catch {
    return "";
  }
}

/** Zones whose name matches every word of `query` (accents, case, "_" and "/" ignored). */
export function filterTimeZones(zones: string[], query: string): string[] {
  const normalize = (text: string) =>
    text
      .normalize("NFD")
      .replace(/[̀-ͯ]/g, "")
      .replace(/[_/]/g, " ")
      .toLowerCase();
  const words = normalize(query).split(/\s+/).filter(Boolean);
  if (words.length === 0) return zones;
  return zones.filter((zone) => {
    const name = normalize(zone);
    return words.every((word) => name.includes(word));
  });
}
