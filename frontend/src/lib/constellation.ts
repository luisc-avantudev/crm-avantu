/** Network of dots and lines of the login (components/ui/Constellation.tsx) and the menu (MenuNetwork.tsx). */
export type Point = { x: number; y: number };

export type Star = Point & { vx: number; vy: number; size: number };

/** How far two dots are still joined, and how much area each dot gets. */
export type Network = { link: number; areaPerStar: number };

export const LOGIN_NETWORK: Network = { link: 140, areaPerStar: 13000 };
/** The menu is narrow: more dots, closer to each other. */
export const MENU_NETWORK: Network = { link: 85, areaPerStar: 4400 };

const MAX_STARS = 120;

/** Dots spread over the area, each drifting its own way. */
export function scatterStars(width: number, height: number, { areaPerStar }: Network, random: () => number = Math.random): Star[] {
  const count = Math.min(MAX_STARS, Math.round((width * height) / areaPerStar));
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

/**
 * Dots around a box, for the active module of the menu. They go along a line
 * with round ends, in turns a bit inside and a bit outside, so joining each one
 * with the next two draws a band of triangles and never a plain frame. `shift`
 * moves them along the line, in pixels.
 */
export function ringAround(box: Point & { width: number; height: number }, shift: number, seconds: number): Point[] {
  const radius = box.height / 2;
  const straight = Math.max(0, box.width - box.height);
  const length = 2 * straight + 2 * Math.PI * radius;
  // Always an even number, so the turns inside and outside also match where the line closes.
  const count = 2 * Math.max(4, Math.round(length / 44));

  return Array.from({ length: count }, (_, index) => {
    const at = (((index / count) * length + shift) % length + length) % length;
    const reach = radius + (index % 2 === 0 ? 1.5 : -4) + 1.5 * Math.sin(seconds * 1.3 + index * 1.7);
    const left = box.x + radius;
    const right = left + straight;
    const middle = box.y + radius;
    const arc = Math.PI * radius;

    if (at < straight) return { x: left + at, y: middle - reach };
    if (at < straight + arc) {
      const angle = (at - straight) / radius - Math.PI / 2;
      return { x: right + Math.cos(angle) * reach, y: middle + Math.sin(angle) * reach };
    }
    if (at < 2 * straight + arc) return { x: right - (at - straight - arc), y: middle + reach };
    const angle = (at - 2 * straight - arc) / radius + Math.PI / 2;
    return { x: left + Math.cos(angle) * reach, y: middle + Math.sin(angle) * reach };
  });
}

export function drawLine(context: CanvasRenderingContext2D, from: Point, to: Point, alpha: number): void {
  context.globalAlpha = alpha;
  context.beginPath();
  context.moveTo(from.x, from.y);
  context.lineTo(to.x, to.y);
  context.stroke();
}

export function drawDot(context: CanvasRenderingContext2D, at: Point, size: number, alpha: number): void {
  context.globalAlpha = alpha;
  context.beginPath();
  context.arc(at.x, at.y, size, 0, Math.PI * 2);
  context.fill();
}

/** Draws the dots, the lines between the close ones and the lines to the pointer. */
export function drawNetwork(context: CanvasRenderingContext2D, stars: Star[], pointer: Point | null, { link }: Network): void {
  const reach = link * 1.35;
  context.lineWidth = 1;
  stars.forEach((star, index) => {
    for (let other = index + 1; other < stars.length; other++) {
      const distance = Math.hypot(star.x - stars[other]!.x, star.y - stars[other]!.y);
      if (distance < link) drawLine(context, star, stars[other]!, 0.4 * (1 - distance / link));
    }
    if (pointer) {
      const distance = Math.hypot(star.x - pointer.x, star.y - pointer.y);
      if (distance < reach) drawLine(context, star, pointer, 0.75 * (1 - distance / reach));
    }
    drawDot(context, star, star.size, 0.65);
  });
}
