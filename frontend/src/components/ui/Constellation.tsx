"use client";

import { useEffect, useRef } from "react";

import { animateCanvas } from "@/lib/animatedCanvas";
import { drawDot, drawLine, drawNetwork, driftStar, hexagon, LOGIN_NETWORK, scatterStars, type Star } from "@/lib/constellation";

/** Rings of the hexagon, from the outside in: size, turning speed (radians per second) and how strong its lines are. */
const RINGS = [
  { size: 1, speed: 0.16, alpha: 0.85 },
  { size: 0.68, speed: -0.26, alpha: 0.65 },
  { size: 0.36, speed: 0.42, alpha: 0.9 },
] as const;

/**
 * Network of drifting dots joined by lines, for the login. It fills its
 * parent, which must be `relative`. An empty element with
 * `data-constellation-core` inside that parent marks where to draw the
 * turning hexagon, made of the same dots and lines.
 */
export function Constellation({ className = "" }: { className?: string }) {
  const canvasRef = useRef<HTMLCanvasElement>(null);

  useEffect(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;

    let stars: Star[] = [];
    let width = 0;
    let height = 0;

    /** The hexagon: three rings turning against each other, tied by lines that reach the nearby dots. */
    function drawCore(context: CanvasRenderingContext2D, seconds: number) {
      const box = canvas!.parentElement?.querySelector("[data-constellation-core]")?.getBoundingClientRect();
      if (!box || box.width === 0) return;
      const origin = canvas!.getBoundingClientRect();
      const center = { x: box.left - origin.left + box.width / 2, y: box.top - origin.top + box.height / 2 };
      const radius = Math.min(box.width, box.height) / 2;
      const rings = RINGS.map((ring, index) =>
        // The inner rings also swing in depth.
        hexagon(center, radius * ring.size, Math.PI / 6 + seconds * ring.speed, index === 0 ? 1 : 0.8 + 0.2 * Math.cos(seconds * 0.5 + index)),
      );

      rings.forEach((corners, index) => {
        context.lineWidth = index === 0 ? 1.5 : 1.2;
        context.beginPath();
        corners.forEach((corner) => context.lineTo(corner.x, corner.y));
        context.closePath();
        context.globalAlpha = 0.05;
        context.fill();
        context.globalAlpha = RINGS[index]!.alpha;
        context.stroke();
      });

      context.lineWidth = 1;
      const reach = radius * 0.62;
      for (let ring = 0; ring < rings.length - 1; ring++) {
        for (const outer of rings[ring]!) {
          for (const inner of rings[ring + 1]!) {
            const distance = Math.hypot(outer.x - inner.x, outer.y - inner.y);
            if (distance < reach) drawLine(context, outer, inner, 0.5 * (1 - distance / reach) + 0.08);
          }
        }
      }
      for (const inner of rings[2]!) drawLine(context, center, inner, 0.3);
      for (const outer of rings[0]!) {
        for (const star of stars) {
          const distance = Math.hypot(outer.x - star.x, outer.y - star.y);
          if (distance < LOGIN_NETWORK.link) drawLine(context, outer, star, 0.45 * (1 - distance / LOGIN_NETWORK.link));
        }
      }

      rings.forEach((corners, index) => corners.forEach((corner) => drawDot(context, corner, index === 0 ? 4 : 2.8, 1)));
      drawDot(context, center, 5 + Math.sin(seconds * 2), 1);
      drawDot(context, center, 12 + 2 * Math.sin(seconds * 2), 0.18);
    }

    return animateCanvas(canvas, {
      resize(nextWidth, nextHeight) {
        width = nextWidth;
        height = nextHeight;
        stars = scatterStars(width, height, LOGIN_NETWORK);
      },
      draw(context, frame) {
        if (frame) for (const star of stars) driftStar(star, width, height, frame.frames);

        drawNetwork(context, stars, frame?.pointer ?? null, LOGIN_NETWORK);
        drawCore(context, frame ? frame.now / 1000 : 0);
      },
    });
  }, []);

  return <canvas ref={canvasRef} aria-hidden="true" className={`pointer-events-none absolute inset-0 size-full text-accent-400 ${className}`} />;
}
