import { describe, expect, it } from "vitest";

import { hexGrid, moveCell } from "./hexGrid";

describe("hexGrid", () => {
  it("covers the whole area", () => {
    const [width, height, radius] = [264, 900, 15];
    const cells = hexGrid(width, height, radius);
    for (let x = 0; x <= width; x += 12) {
      for (let y = 0; y <= height; y += 12) {
        expect(cells.some((cell) => Math.hypot(cell.x - x, cell.y - y) <= radius + 0.001)).toBe(true);
      }
    }
  });

  it("draws nothing while the menu is hidden", () => {
    expect(hexGrid(0, 0, 15)).toEqual([]);
  });
});

describe("moveCell", () => {
  const cellAt = (x: number, y: number) => ({ x, y, dx: 0, dy: 0, vx: 0, vy: 0, heat: 0 });

  it.each([0.5, 1, 3])("pushes a cell away from the pointer and takes it back (%s frames per step)", (frames) => {
    const cell = cellAt(20, 0);
    for (let step = 0; step < 200; step++) moveCell(cell, { x: 0, y: 0 }, 80, 10, frames);
    expect(cell.dx).toBeCloseTo(7.5, 1);
    expect(cell.dy).toBeCloseTo(0);
    expect(cell.heat).toBeCloseTo(0.75);

    for (let step = 0; step < 400; step++) moveCell(cell, null, 80, 10, frames);
    expect(cell.dx).toBeCloseTo(0, 2);
    expect(cell.heat).toBeLessThan(0.01);
  });

  it("leaves the cells out of reach still", () => {
    const cell = cellAt(200, 0);
    moveCell(cell, { x: 0, y: 0 }, 80, 10, 1);
    expect(cell).toEqual(cellAt(200, 0));
  });

  it("does not break right under the pointer", () => {
    const cell = cellAt(5, 5);
    moveCell(cell, { x: 5, y: 5 }, 80, 10, 1);
    expect(cell.dx).toBe(0);
    expect(cell.heat).toBe(1);
  });
});
