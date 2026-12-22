"use client";

import { useEffect, useRef } from "react";

import { useBranding } from "@/components/BrandingProvider";
import { type HexCell, hexGrid, moveCell, type Point } from "@/lib/hexGrid";

const CORNERS = Array.from({ length: 6 }, (_, corner) => {
  const angle = (Math.PI / 3) * corner - Math.PI / 2;
  return [Math.cos(angle), Math.sin(angle)] as const;
});

/** Without the pointer over it, the background moves slowly: fewer frames look the same and spare the battery. */
const IDLE_FRAME_MS = 1000 / 24;
const SPARK_EVERY_MS = 700;

/**
 * Animated hexagon background. It fills its parent, which must be `relative`,
 * and goes behind the content: the hexagons open up and light under the
 * pointer, and the ones behind the parent's `aria-current="page"` link stay lit, so
 * the light travels to the module being opened. Takes the accent color, so it
 * follows the company's. With reduced motion it is a still drawing.
 */
export function HexField({ radius = 15, className = "" }: { radius?: number; className?: string }) {
  const { color } = useBranding();
  const canvasRef = useRef<HTMLCanvasElement>(null);

  useEffect(() => {
    const canvas = canvasRef.current;
    const area = canvas?.parentElement;
    const context = canvas?.getContext("2d");
    if (!canvas || !area || !context) return;

    const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)");
    const tone = getComputedStyle(canvas).color;
    let cells: HexCell[] = [];
    let width = 0;
    let height = 0;
    let pointer: Point | null = null;
    let request = 0;
    let last = 0;
    let lastSpark = 0;
    // The lit row behind the active link: `glow` fades it in and out.
    let row: { y: number; left: number; right: number } | null = null;
    let glow = 0;

    function followActive(frames: number) {
      const link = area!.querySelector('[aria-current="page"]');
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

    function draw(now: number, still: boolean) {
      context!.clearRect(0, 0, width, height);
      context!.strokeStyle = tone;
      context!.fillStyle = tone;
      context!.lineWidth = 1;

      for (const cell of cells) {
        const wave = still ? 0 : Math.sin(now / 1700 + cell.x * 0.018 + cell.y * 0.011);
        let active = 0;
        if (row && glow > 0.01 && cell.x > row.left - radius && cell.x < row.right + radius) {
          const near = Math.max(0, 1 - Math.abs(cell.y - row.y) / (radius * 1.7));
          active = near * glow * (0.72 + 0.28 * Math.sin(now / 420 - cell.x * 0.045));
        }

        const size = radius * (0.9 - 0.16 * cell.heat - 0.08 * active);
        const x = cell.x + cell.dx;
        const y = cell.y + cell.dy;
        context!.beginPath();
        CORNERS.forEach(([cos, sin], corner) => {
          if (corner === 0) context!.moveTo(x + cos * size, y + sin * size);
          else context!.lineTo(x + cos * size, y + sin * size);
        });
        context!.closePath();

        // The fill stays low so the menu's texts keep their contrast on top of it.
        const fill = 0.16 * cell.heat + 0.2 * active;
        if (fill > 0.01) {
          context!.globalAlpha = Math.min(0.26, fill);
          context!.fill();
        }
        context!.globalAlpha = Math.min(0.75, 0.09 + 0.035 * wave + 0.4 * cell.heat + 0.45 * active);
        context!.stroke();
      }
      context!.globalAlpha = 1;
    }

    function frame(now: number) {
      request = requestAnimationFrame(frame);
      if (pointer === null && now - last < IDLE_FRAME_MS) return;
      // After a pause (hidden tab) the elapsed time is huge: go on from where it was.
      const frames = Math.min(3, (now - last) / (1000 / 60));
      last = now;

      if (now - lastSpark > SPARK_EVERY_MS) {
        lastSpark = now;
        const spark = cells[Math.floor(Math.random() * cells.length)];
        if (spark) spark.heat = Math.max(spark.heat, 0.7);
      }
      for (const cell of cells) moveCell(cell, pointer, radius * 5.5, radius * 0.75, frames);
      followActive(frames);
      draw(now, false);
    }

    function start() {
      cancelAnimationFrame(request);
      if (cells.length === 0) return; // Hidden: the desktop menu on a phone, for example.
      if (reducedMotion.matches) {
        pointer = null;
        row = null;
        cells = hexGrid(width, height, radius);
        draw(0, true);
      } else {
        request = requestAnimationFrame(frame);
      }
    }

    const observer = new ResizeObserver(() => {
      width = canvas.clientWidth;
      height = canvas.clientHeight;
      const scale = Math.min(2, window.devicePixelRatio || 1);
      canvas.width = Math.round(width * scale);
      canvas.height = Math.round(height * scale);
      context.setTransform(scale, 0, 0, scale, 0, 0);
      cells = hexGrid(width, height, radius);
      start();
    });
    observer.observe(canvas);

    function onMove(event: PointerEvent) {
      const origin = canvas!.getBoundingClientRect();
      pointer = { x: event.clientX - origin.left, y: event.clientY - origin.top };
    }
    function onLeave() {
      pointer = null;
    }
    const leaving = ["pointerleave", "pointerup", "pointercancel"] as const;
    area.addEventListener("pointermove", onMove);
    area.addEventListener("pointerdown", onMove);
    // A lifted finger leaves; a mouse button released stays over the menu.
    const onEnd = (event: PointerEvent) => {
      if (event.type !== "pointerup" || event.pointerType !== "mouse") onLeave();
    };
    leaving.forEach((name) => area.addEventListener(name, onEnd));
    reducedMotion.addEventListener("change", start);

    return () => {
      cancelAnimationFrame(request);
      observer.disconnect();
      area.removeEventListener("pointermove", onMove);
      area.removeEventListener("pointerdown", onMove);
      leaving.forEach((name) => area.removeEventListener(name, onEnd));
      reducedMotion.removeEventListener("change", start);
    };
  }, [radius, color]);

  return <canvas ref={canvasRef} aria-hidden="true" className={`pointer-events-none absolute inset-0 size-full text-accent-400 ${className}`} />;
}
