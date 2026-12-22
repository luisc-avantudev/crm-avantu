import type { Point } from "./constellation";

export type Frame = {
  now: number;
  /** Time since the last frame, in 60 fps frames, so the motion lasts the same on any screen. */
  frames: number;
  pointer: Point | null;
};

export type Scene = {
  resize: (width: number, height: number) => void;
  /** Draws with the accent color already set. `frame` is null for the single still drawing used with reduced motion. */
  draw: (context: CanvasRenderingContext2D, frame: Frame | null) => void;
};

/** Without the pointer over it a background moves slowly: fewer frames look the same and spare the battery. */
const IDLE_FRAME_MS = 1000 / 24;

/**
 * Runs an animated background on a canvas that fills its parent, and follows
 * the pointer over that parent. It stops while hidden. With reduced motion it
 * draws a still image, again only when the active link or the scroll change.
 * Returns how to stop it.
 */
export function animateCanvas(canvas: HTMLCanvasElement, scene: Scene): () => void {
  const area = canvas.parentElement;
  const context = canvas.getContext("2d");
  if (!area || !context) return () => undefined;

  const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)");
  const tone = getComputedStyle(canvas).color;
  let width = 0;
  let height = 0;
  let pointer: Point | null = null;
  let request = 0;
  let last = 0;

  function draw(frame: Frame | null) {
    context!.clearRect(0, 0, width, height);
    context!.strokeStyle = tone;
    context!.fillStyle = tone;
    scene.draw(context!, frame);
    context!.globalAlpha = 1;
  }

  function tick(now: number) {
    request = requestAnimationFrame(tick);
    if (pointer === null && now - last < IDLE_FRAME_MS) return;
    // After a pause (hidden tab) the elapsed time is huge: go on from where it was.
    const frames = Math.min(3, (now - last) / (1000 / 60));
    last = now;
    draw({ now, frames, pointer });
  }

  function start() {
    cancelAnimationFrame(request);
    if (width === 0 || height === 0) return; // Hidden: the desktop menu on a phone, for example.
    if (reducedMotion.matches) {
      pointer = null;
      scene.resize(width, height);
      draw(null);
    } else {
      request = requestAnimationFrame(tick);
    }
  }

  const observer = new ResizeObserver(() => {
    width = canvas.clientWidth;
    height = canvas.clientHeight;
    const scale = Math.min(2, window.devicePixelRatio || 1);
    canvas.width = Math.round(width * scale);
    canvas.height = Math.round(height * scale);
    context.setTransform(scale, 0, 0, scale, 0, 0);
    scene.resize(width, height);
    start();
  });
  observer.observe(canvas);

  function onMove(event: PointerEvent) {
    const origin = canvas.getBoundingClientRect();
    pointer = { x: event.clientX - origin.left, y: event.clientY - origin.top };
  }
  // A lifted finger leaves; a mouse button released stays over the area.
  function onEnd(event: PointerEvent) {
    if (event.type !== "pointerup" || event.pointerType !== "mouse") pointer = null;
  }
  function redrawStill() {
    if (reducedMotion.matches && width > 0 && height > 0) draw(null);
  }
  const activeLink = new MutationObserver(redrawStill);
  activeLink.observe(area, { subtree: true, childList: true, attributes: true, attributeFilter: ["aria-current"] });
  area.addEventListener("scroll", redrawStill, { capture: true, passive: true });

  const moving = ["pointermove", "pointerdown"] as const;
  const ending = ["pointerleave", "pointerup", "pointercancel"] as const;
  moving.forEach((name) => area.addEventListener(name, onMove));
  ending.forEach((name) => area.addEventListener(name, onEnd));
  reducedMotion.addEventListener("change", start);

  return () => {
    cancelAnimationFrame(request);
    observer.disconnect();
    activeLink.disconnect();
    area.removeEventListener("scroll", redrawStill, { capture: true });
    moving.forEach((name) => area.removeEventListener(name, onMove));
    ending.forEach((name) => area.removeEventListener(name, onEnd));
    reducedMotion.removeEventListener("change", start);
  };
}
