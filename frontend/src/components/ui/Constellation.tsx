"use client";

import { useEffect, useRef } from "react";

import { animateCanvas } from "@/lib/animatedCanvas";
import { driftStar, hexagon, LINK_DISTANCE, scatterStars, type Star } from "@/lib/constellation";
import type { Point } from "@/lib/hexGrid";

/** Rings of the hexagon, from the outside in: size, turning speed (radians per second) and how strong its lines are. */
const RINGS = [
  { size: 1, speed: 0.16, alpha: 0.85 },
  { size: 0.68, speed: -0.26, alpha: 0.65 },
  { size: 0.36, speed: 0.42, alpha: 0.9 },
] as const;

const POINTER_REACH = 190;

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

    function line(context: CanvasRenderingContext2D, from: Point, to: Point, alpha: number) {
      context.globalAlpha = alpha;
      context.beginPath();
      context.moveTo(from.x, from.y);
      context.lineTo(to.x, to.y);
      context.stroke();
    }

    function dot(context: CanvasRenderingContext2D, at: Point, size: number, alpha: number) {
      context.globalAlpha = alpha;
      context.beginPath();
      context.arc(at.x, at.y, size, 0, Math.PI * 2);
      context.fill();
    }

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
            if (distance < reach) line(context, outer, inner, 0.5 * (1 - distance / reach) + 0.08);
          }
        }
      }
      for (const inner of rings[2]!) line(context, center, inner, 0.3);
      for (const outer of rings[0]!) {
        for (const star of stars) {
          const distance = Math.hypot(outer.x - star.x, outer.y - star.y);
          if (distance < LINK_DISTANCE) line(context, outer, star, 0.45 * (1 - distance / LINK_DISTANCE));
        }
      }

      rings.forEach((corners, index) => corners.forEach((corner) => dot(context, corner, index === 0 ? 4 : 2.8, 1)));
      dot(context, center, 5 + Math.sin(seconds * 2), 1);
      dot(context, center, 12 + 2 * Math.sin(seconds * 2), 0.18);
    }

    return animateCanvas(canvas, {
      resize(nextWidth, nextHeight) {
        width = nextWidth;
        height = nextHeight;
        stars = scatterStars(width, height);
      },
      draw(context, frame) {
        if (frame) for (const star of stars) driftStar(star, width, height, frame.frames);

        context.lineWidth = 1;
        stars.forEach((star, index) => {
          for (let other = index + 1; other < stars.length; other++) {
            const distance = Math.hypot(star.x - stars[other]!.x, star.y - stars[other]!.y);
            if (distance < LINK_DISTANCE) line(context, star, stars[other]!, 0.4 * (1 - distance / LINK_DISTANCE));
          }
          if (frame?.pointer) {
            const distance = Math.hypot(star.x - frame.pointer.x, star.y - frame.pointer.y);
            if (distance < POINTER_REACH) line(context, star, frame.pointer, 0.75 * (1 - distance / POINTER_REACH));
          }
          dot(context, star, star.size, 0.65);
        });
        drawCore(context, frame ? frame.now / 1000 : 0);
      },
    });
  }, []);

  return <canvas ref={canvasRef} aria-hidden="true" className={`pointer-events-none absolute inset-0 size-full text-accent-400 ${className}`} />;
}
