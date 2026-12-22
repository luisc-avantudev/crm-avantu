import { readFileSync } from "node:fs";

import { describe, expect, it } from "vitest";

import { brandPalette, contrast, DEFAULT_COLOR, DEFAULT_PALETTE, isAdjusted, isHexColor } from "./branding";

const PICKS = ["#e4002b", "#ffd400", "#00b140", "#7a3cff", "#ff7a00", "#00c2ff", "#ff69b4", "#000000", "#ffffff", "#808080", DEFAULT_COLOR];

describe("brandPalette", () => {
  const palettes = [["the default look", DEFAULT_PALETTE], ...PICKS.map((pick) => [pick, brandPalette(pick)] as const)] as const;

  it.each(palettes)("keeps every text readable with %s", (_, palette) => {
    const tone = (step: number) => palette[`--color-brand-${step}`]!;

    // White text on buttons and their hover; brand text on white and on the soft background.
    for (const step of [600, 700, 800, 900, 950]) expect(contrast(tone(step), "#ffffff")).toBeGreaterThanOrEqual(4.5);
    for (const step of [600, 700, 800]) expect(contrast(tone(step), tone(50))).toBeGreaterThanOrEqual(4.5);
    // Menu labels and section titles on the sidebar, and the accent.
    for (const step of [100, 200]) expect(contrast(tone(step), tone(900))).toBeGreaterThanOrEqual(4.5);
    expect(contrast(palette["--color-accent-300"]!, tone(900))).toBeGreaterThanOrEqual(4.5);
    // Text of the accent button.
    expect(contrast(tone(950), palette["--color-accent-400"]!)).toBeGreaterThanOrEqual(4.5);

    for (const value of Object.values(palette)) expect(isHexColor(value)).toBe(true);
  });

  it("uses the picked color as is on buttons when it is dark enough", () => {
    expect(brandPalette("#7a1fa2")["--color-brand-800"]).toBe("#7a1fa2");
    expect(isAdjusted("#7a1fa2")).toBe(false);
    expect(isAdjusted("#ffd400")).toBe(true);
  });
});

it("keeps the default palette equal to globals.css", () => {
  const css = readFileSync(new URL("../app/globals.css", import.meta.url), "utf8");
  const tokens = [...css.matchAll(/^\s+(--color-(?:brand|accent)-\d+): (#[0-9a-f]{6});/gm)].map(([, token, value]) => [token, value]);
  expect(Object.fromEntries(tokens)).toEqual(DEFAULT_PALETTE);
});
