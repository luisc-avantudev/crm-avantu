/**
 * Turns the one color a company picks into the whole `brand` and `accent`
 * scales of globals.css, so every button, link and menu follows it.
 *
 * Works in OKLCH, where equal lightness looks equally light in any hue. The
 * tones that carry white text or are used as text on white (600 to 950) are
 * darkened until they reach the WCAG AA contrast (4.5:1), so a company can
 * pick a bright yellow and the app stays readable.
 */
export const DEFAULT_COLOR = "#10b981";

export type Branding = { color: string | null; logo_path: string | null };

export const NO_BRANDING: Branding = { color: null, logo_path: null };

const AA = 4.5;
const HEX = /^#[0-9a-f]{6}$/i;

export function isHexColor(value: string): boolean {
  return HEX.test(value);
}

type Oklch = { l: number; c: number; h: number };

function toLinear(hex: string): [number, number, number] {
  return [1, 3, 5].map((start) => {
    const channel = parseInt(hex.slice(start, start + 2), 16) / 255;
    return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
  }) as [number, number, number];
}

function luminance(hex: string): number {
  const [r, g, b] = toLinear(hex);
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function contrast(one: string, other: string): number {
  const [light, dark] = [luminance(one), luminance(other)].sort((a, b) => b - a);
  return (light + 0.05) / (dark + 0.05);
}

function toOklch(hex: string): Oklch {
  const [r, g, b] = toLinear(hex);
  const l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
  const m = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
  const s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
  const A = 1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s;
  const B = 0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s;
  return { l: 0.2104542553 * l + 0.793617785 * m - 0.0040720468 * s, c: Math.hypot(A, B), h: Math.atan2(B, A) };
}

function linearRgb({ l: L, c, h }: Oklch): number[] {
  const A = c * Math.cos(h);
  const B = c * Math.sin(h);
  const l = (L + 0.3963377774 * A + 0.2158037573 * B) ** 3;
  const m = (L - 0.1055613458 * A - 0.0638541728 * B) ** 3;
  const s = (L - 0.0894841775 * A - 1.291485548 * B) ** 3;
  return [
    4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s,
    -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s,
    -0.0041960863 * l - 0.7034186147 * m + 1.707614701 * s,
  ];
}

/** The color as #rrggbb; a color outside sRGB loses saturation, never hue or lightness. */
function toHex(color: Oklch): string {
  let { c } = color;
  let rgb = linearRgb(color);
  while (c > 0 && rgb.some((channel) => channel < -0.0005 || channel > 1.0005)) {
    c = Math.max(0, c - 0.004);
    rgb = linearRgb({ ...color, c });
  }
  return `#${rgb
    .map((channel) => {
      const value = Math.min(1, Math.max(0, channel));
      const encoded = value <= 0.0031308 ? value * 12.92 : 1.055 * value ** (1 / 2.4) - 0.055;
      return Math.round(encoded * 255)
        .toString(16)
        .padStart(2, "0");
    })
    .join("")}`;
}

/** The lightest tone, from `color` down, that reads against `background`. */
function readable(color: Oklch, background: string): Oklch {
  let { l } = color;
  while (l > 0 && contrast(toHex({ ...color, l }), background) < AA) l -= 0.005;
  return { ...color, l };
}

export type Palette = Record<`--color-${"brand" | "accent"}-${number}`, string>;

/** The product's own tokens, as in globals.css (a test keeps both equal): the green and the night blue of rayocrm.com. */
export const DEFAULT_PALETTE: Palette = {
  "--color-brand-50": "#ecfdf5",
  "--color-brand-100": "#d1fae5",
  "--color-brand-200": "#a7f3d0",
  "--color-brand-300": "#6ee7b7",
  "--color-brand-400": "#34d399",
  "--color-brand-500": "#10b981",
  "--color-brand-600": "#05825e",
  "--color-brand-700": "#05805d",
  "--color-brand-800": "#047857",
  "--color-brand-900": "#0b1120",
  "--color-brand-950": "#060911",
  "--color-accent-300": "#6ee7b7",
  "--color-accent-400": "#34d399",
  "--color-accent-500": "#10b981",
};

export function brandPalette(hex: string): Palette {
  const picked = toOklch(hex);
  const tint = (l: number, share: number) => toHex({ l, c: Math.min(picked.c, 0.16) * share, h: picked.h });
  const soft = tint(0.965, 0.12);

  // Buttons use 800. A nearly black pick still needs a darker 900 and 950 below it.
  // It is measured against brand-50, a bit darker than white, because it is also text on it.
  const main = readable({ ...picked, l: Math.max(picked.l, 0.24) }, soft);
  // The hover (700) goes lighter; with no room left for that, darker, so it always shows.
  const lighter = readable({ ...main, l: main.l + 0.045 }, soft);
  const hover = lighter.l - main.l > 0.02 ? lighter : { ...main, l: main.l - 0.045 };
  const menu = { ...main, l: Math.min(main.l * 0.84, 0.38) };

  return {
    "--color-brand-50": soft,
    "--color-brand-100": tint(0.925, 0.25),
    "--color-brand-200": tint(0.85, 0.45),
    "--color-brand-300": tint(0.76, 0.7),
    "--color-brand-400": tint(0.65, 0.95),
    "--color-brand-500": toHex({ ...main, l: Math.min(main.l + 0.1, 0.62) }),
    "--color-brand-600": toHex(readable({ ...main, l: main.l + 0.09 }, soft)),
    "--color-brand-700": toHex(hover),
    "--color-brand-800": toHex(main),
    "--color-brand-900": toHex(menu),
    "--color-brand-950": toHex({ ...menu, l: menu.l * 0.72 }),
    "--color-accent-300": tint(0.88, 0.6),
    "--color-accent-400": tint(0.8, 0.85),
    "--color-accent-500": tint(0.7, 1),
  };
}

/** Whether the app has to change the picked color a little to keep its texts readable. */
export function isAdjusted(hex: string): boolean {
  return isHexColor(hex) && brandPalette(hex)["--color-brand-800"] !== hex.toLowerCase();
}
