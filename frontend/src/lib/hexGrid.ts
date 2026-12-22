/** Geometry and motion of the animated hexagon background (components/ui/HexField.tsx). */
export type HexCell = {
  /** Resting center. */
  x: number;
  y: number;
  /** How far the cell is from its resting place, and its speed (pixels per frame at 60 fps). */
  dx: number;
  dy: number;
  vx: number;
  vy: number;
  /** 0 to 1: how lit the cell is. Fades on its own. */
  heat: number;
};

export type Point = { x: number; y: number };

const SPRING = 0.09;
const DAMPING = 0.8;
const COOLING = 0.95;

/** Pointy-top hexagons of the given radius covering the whole area, edges included. */
export function hexGrid(width: number, height: number, radius: number): HexCell[] {
  if (width <= 0 || height <= 0) return [];
  const stepX = Math.sqrt(3) * radius;
  const stepY = 1.5 * radius;
  const cells: HexCell[] = [];
  for (let row = 0; row * stepY <= height + radius; row++) {
    const shift = row % 2 === 0 ? 0 : stepX / 2;
    for (let column = 0; column * stepX + shift <= width + stepX / 2; column++) {
      cells.push({ x: column * stepX + shift, y: row * stepY, dx: 0, dy: 0, vx: 0, vy: 0, heat: 0 });
    }
  }
  return cells;
}

/**
 * Moves a cell one step: the pointer pushes away and lights the cells within
 * `reach`, and a spring takes them back. `frames` is the elapsed time in
 * 60 fps frames, so the motion lasts the same on any screen.
 */
export function moveCell(cell: HexCell, pointer: Point | null, reach: number, push: number, frames: number): void {
  let targetX = 0;
  let targetY = 0;
  cell.heat *= COOLING ** frames;

  if (pointer) {
    const awayX = cell.x - pointer.x;
    const awayY = cell.y - pointer.y;
    const distance = Math.hypot(awayX, awayY);
    if (distance < reach) {
      const force = 1 - distance / reach;
      // Right under the pointer there is no direction to go: the cell only lights up.
      if (distance > 0.01) {
        targetX = (awayX / distance) * force * push;
        targetY = (awayY / distance) * force * push;
      }
      cell.heat = Math.max(cell.heat, force);
    }
  }

  const damping = DAMPING ** frames;
  cell.vx = (cell.vx + (targetX - cell.dx) * SPRING * frames) * damping;
  cell.vy = (cell.vy + (targetY - cell.dy) * SPRING * frames) * damping;
  cell.dx += cell.vx * frames;
  cell.dy += cell.vy * frames;
}
