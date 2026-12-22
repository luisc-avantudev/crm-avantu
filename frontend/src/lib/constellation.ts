import type { Point } from "./hexGrid";

/** Geometry of the network of dots and lines behind the login (components/ui/Constellation.tsx). */
export type Star = Point & { vx: number; vy: number; size: number };

export const LINK_DISTANCE = 140;
const AREA_PER_STAR = 13000;
const MAX_STARS = 120;

/** Dots spread over the area, each drifting its own way. */
export function scatterStars(width: number, height: number, random: () => number = Math.random): Star[] {
  const count = Math.min(MAX_STARS, Math.round((width * height) / AREA_PER_STAR));
  return Array.from({ length: count }, () => {
    const angle = random() * Math.PI * 2;
    const speed = 0.12 + random() * 0.25;
    return { x: random() * width, y: random() * height, vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed, size: 0.8 + random() * 1.8 };
  });
}

/** Moves a dot; at an edge it turns back inside. */
export function driftStar(star: Star, width: number, height: number, frames: number): void {
  star.x += star.vx * frames;
  star.y += star.vy * frames;
  if (star.x < 0) star.vx = Math.abs(star.vx);
  if (star.x > width) star.vx = -Math.abs(star.vx);
  if (star.y < 0) star.vy = Math.abs(star.vy);
  if (star.y > height) star.vy = -Math.abs(star.vy);
}

/** Corners of a hexagon turned by `angle`; `tilt` (0 to 1) flattens it, as seen turning in depth. */
export function hexagon(center: Point, radius: number, angle: number, tilt = 1): Point[] {
  return Array.from({ length: 6 }, (_, corner) => {
    const at = angle + (Math.PI / 3) * corner;
    return { x: center.x + Math.cos(at) * radius * tilt, y: center.y + Math.sin(at) * radius };
  });
}
