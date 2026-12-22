"use client";

import { useEffect, useRef } from "react";

import { useBranding } from "@/components/BrandingProvider";
import { animateCanvas } from "@/lib/animatedCanvas";
import { drawNetwork, driftStar, MENU_NETWORK, scatterStars, type Star } from "@/lib/constellation";
import { type HexCell, hexGrid, moveCell } from "@/lib/hexGrid";

const CORNERS = Array.from({ length: 6 }, (_, corner) => {
  const angle = (Math.PI / 3) * corner - Math.PI / 2;
  return [Math.cos(angle), Math.sin(angle)] as const;
});

const SPARK_EVERY_MS = 700;

/**
 * Animated hexagon background of the menu. It fills its parent, which must be
 * `relative`, and goes behind the content: the hexagons open up and light
 * under the pointer, and the ones behind the parent's `aria-current="page"`
 * link stay lit, so the light travels to the module being opened. The login's
 * network of dots and lines drifts over them. Takes the accent color, so it
 * follows the company's.
 */
export function HexField({ radius = 15, className = "" }: { radius?: number; className?: string }) {
  const { color } = useBranding();
  const canvasRef = useRef<HTMLCanvasElement>(null);

  useEffect(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;

    let cells: HexCell[] = [];
    let stars: Star[] = [];
    let area = { width: 0, height: 0 };
    let lastSpark = 0;
    // The lit row behind the active link: `glow` fades it in and out.
    let row: { y: number; left: number; right: number } | null = null;
    let glow = 0;

    function followActive(frames: number) {
      const link = canvas!.parentElement?.querySelector('[aria-current="page"]');
      const box = link?.getBoundingClientRect();
      const view = link?.closest("nav")?.getBoundingClientRect();
      // No light for a closed section, nor for a module scrolled out of sight: it would show behind the menu's header or footer.
      const middle = box ? box.top + box.height / 2 : 0;
      if (!box || (view && (middle < view.top || middle > view.bottom))) {
        glow *= 0.85 ** frames;
        return;
      }
      const origin = canvas!.getBoundingClientRect();
      const target = { y: middle - origin.top, left: box.left - origin.left, right: box.right - origin.left };
      const step = 1 - 0.82 ** frames;
      row = row === null || glow < 0.05 ? target : { ...target, y: row.y + (target.y - row.y) * step };
      glow += (1 - glow) * step;
    }

    return animateCanvas(canvas, {
      resize(width, height) {
        cells = hexGrid(width, height, radius);
        stars = scatterStars(width, height, MENU_NETWORK);
        area = { width, height };
        row = null;
        glow = 0;
      },
      draw(context, frame) {
        if (frame) {
          if (frame.now - lastSpark > SPARK_EVERY_MS) {
            lastSpark = frame.now;
            const spark = cells[Math.floor(Math.random() * cells.length)];
            if (spark) spark.heat = Math.max(spark.heat, 0.7);
          }
          for (const cell of cells) moveCell(cell, frame.pointer, radius * 5.5, radius * 0.75, frame.frames);
          for (const star of stars) driftStar(star, area.width, area.height, frame.frames);
          followActive(frame.frames);
        }

        context.lineWidth = 1;
        for (const cell of cells) {
          const wave = frame ? Math.sin(frame.now / 1700 + cell.x * 0.018 + cell.y * 0.011) : 0;
          let active = 0;
          if (frame && row && glow > 0.01 && cell.x > row.left - radius && cell.x < row.right + radius) {
            const near = Math.max(0, 1 - Math.abs(cell.y - row.y) / (radius * 1.7));
            active = near * glow * (0.72 + 0.28 * Math.sin(frame.now / 420 - cell.x * 0.045));
          }

          const size = radius * (0.9 - 0.16 * cell.heat - 0.08 * active);
          const x = cell.x + cell.dx;
          const y = cell.y + cell.dy;
          context.beginPath();
          for (const [cos, sin] of CORNERS) context.lineTo(x + cos * size, y + sin * size);
          context.closePath();

          // The fill stays low so the menu's texts keep their contrast on top of it.
          const fill = 0.16 * cell.heat + 0.2 * active;
          if (fill > 0.01) {
            context.globalAlpha = Math.min(0.26, fill);
            context.fill();
          }
          context.globalAlpha = Math.min(0.75, 0.06 + 0.025 * wave + 0.4 * cell.heat + 0.45 * active);
          context.stroke();
        }
        drawNetwork(context, stars, frame?.pointer ?? null, MENU_NETWORK);
      },
    });
  }, [radius, color]);

  return <canvas ref={canvasRef} aria-hidden="true" className={`pointer-events-none absolute inset-0 size-full text-accent-400 ${className}`} />;
}
