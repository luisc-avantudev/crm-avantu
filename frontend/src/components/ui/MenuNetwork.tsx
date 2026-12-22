"use client";

import { useEffect, useRef } from "react";

import { useBranding } from "@/components/BrandingProvider";
import { animateCanvas } from "@/lib/animatedCanvas";
import { drawDot, drawLine, drawNetwork, driftStar, MENU_NETWORK, type Point, ringAround, scatterStars, type Star } from "@/lib/constellation";

/** Pixels per second that the dots of the ring travel around the active module. */
const RING_SPEED = 14;

/**
 * Animated background of the menu: drifting dots joined by lines. It fills
 * its parent, which must be `relative`, and goes behind the content. A
 * brighter ring of the same dots and lines turns around the parent's
 * `aria-current="page"` link, and flies to the module being opened. Takes the
 * accent color, so it follows the company's.
 */
export function MenuNetwork({ className = "" }: { className?: string }) {
  const { color } = useBranding();
  const canvasRef = useRef<HTMLCanvasElement>(null);

  useEffect(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;

    let stars: Star[] = [];
    let ring: Point[] = [];
    let area = { width: 0, height: 0 };

    function drawActive(context: CanvasRenderingContext2D, seconds: number, frames: number | null) {
      const link = canvas!.parentElement?.querySelector('[aria-current="page"]');
      const nav = link?.closest("nav");
      if (!link || !nav) {
        ring = [];
        return;
      }
      const origin = canvas!.getBoundingClientRect();
      const view = nav.getBoundingClientRect();
      const box = link.getBoundingClientRect();
      const targets = ringAround({ x: box.left - origin.left, y: box.top - origin.top, width: box.width, height: box.height }, seconds * RING_SPEED, seconds);

      // Each dot catches up at its own pace, so the ring stretches while it flies to another module.
      const previous = ring;
      ring = targets.map((target, index) => {
        const from = previous[index];
        if (!from || frames === null) return target;
        const step = 1 - (0.74 + 0.03 * (index % 6)) ** frames;
        return { x: from.x + (target.x - from.x) * step, y: from.y + (target.y - from.y) * step };
      });

      context.save();
      // A module scrolled out of sight must not show behind the menu's header or footer.
      context.beginPath();
      context.rect(0, view.top - origin.top, area.width, view.height);
      context.clip();
      ring.forEach((dot, index) => {
        context.lineWidth = 1.3;
        drawLine(context, dot, ring[(index + 1) % ring.length]!, 0.85);
        context.lineWidth = 1;
        drawLine(context, dot, ring[(index + 2) % ring.length]!, 0.4);
        for (const star of stars) {
          const distance = Math.hypot(dot.x - star.x, dot.y - star.y);
          if (distance < MENU_NETWORK.link) drawLine(context, dot, star, 0.3 * (1 - distance / MENU_NETWORK.link));
        }
      });
      ring.forEach((dot, index) => drawDot(context, dot, 1.6 + 0.9 * (index % 3 === 0 ? 1 : 0), 1));
      context.restore();
    }

    return animateCanvas(canvas, {
      resize(width, height) {
        area = { width, height };
        stars = scatterStars(width, height, MENU_NETWORK);
        ring = [];
      },
      draw(context, frame) {
        if (frame) for (const star of stars) driftStar(star, area.width, area.height, frame.frames);
        drawNetwork(context, stars, frame?.pointer ?? null, MENU_NETWORK);
        drawActive(context, frame ? frame.now / 1000 : 0, frame ? frame.frames : null);
      },
    });
  }, [color]);

  return <canvas ref={canvasRef} aria-hidden="true" className={`pointer-events-none absolute inset-0 size-full text-accent-400 ${className}`} />;
}
