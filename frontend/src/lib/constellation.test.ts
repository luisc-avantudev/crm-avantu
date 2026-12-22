import { describe, expect, it } from "vitest";

import { driftStar, hexagon, LOGIN_NETWORK, ringAround, scatterStars } from "./constellation";

describe("scatterStars", () => {
  it("fills the area without overloading big screens", () => {
    expect(scatterStars(390, 844, LOGIN_NETWORK).length).toBe(25);
    expect(scatterStars(3840, 2160, LOGIN_NETWORK).length).toBe(120);
    expect(scatterStars(0, 0, LOGIN_NETWORK)).toEqual([]);
  });
});

it("keeps the drifting dots inside the area", () => {
  const stars = scatterStars(400, 300, LOGIN_NETWORK);
  for (let step = 0; step < 5000; step++) for (const star of stars) driftStar(star, 400, 300, 3);
  for (const star of stars) {
    expect(star.x).toBeGreaterThan(-2);
    expect(star.x).toBeLessThan(402);
    expect(star.y).toBeGreaterThan(-2);
    expect(star.y).toBeLessThan(302);
  }
});

it("turns the hexagon keeping its size", () => {
  for (const angle of [0, 0.7, 2]) {
    const corners = hexagon({ x: 10, y: 20 }, 50, angle);
    expect(corners).toHaveLength(6);
    for (const corner of corners) expect(Math.hypot(corner.x - 10, corner.y - 20)).toBeCloseTo(50);
  }
});

describe("ringAround", () => {
  // The menu open and collapsed.
  it.each([240, 52])("stays around the module without crossing its text (%s px wide)", (width) => {
    const box = { x: 12, y: 100, width, height: 36 };
    for (const seconds of [0, 1.7, 60, 5000]) {
      const dots = ringAround(box, seconds * 14, seconds);
      expect(dots.length % 2).toBe(0);
      for (const dot of dots) {
        expect(dot.x).toBeGreaterThan(box.x - 4);
        expect(dot.x).toBeLessThan(box.x + width + 4);
        // Distance to the middle line of the box: near its edge, never by the text.
        const nearest = Math.min(Math.max(dot.x, box.x + 18), box.x + width - 18);
        const distance = Math.hypot(dot.x - nearest, dot.y - 118);
        expect(distance).toBeGreaterThan(12);
        expect(distance).toBeLessThan(21.1);
      }
    }
  });
});
