"use client";

import { MaterialIcon } from "./material-icon";
import { useEffect, useRef, useState } from "react";

/** A gently folding point mesh, drawn behind the page without intercepting input. */
export function ParticleBackground() {
  const canvasRef = useRef<HTMLCanvasElement>(null);
  const elapsedRef = useRef(0);
  const [paused, setPaused] = useState(false);

  useEffect(() => {
    const canvas = canvasRef.current;
    const context = canvas?.getContext("2d", { alpha: true });
    if (!canvas || !context) return;

    const reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)");
    let width = 0;
    let height = 0;
    let frame = 0;
    let previousTime = 0;
    const styles = getComputedStyle(canvas);
    const colors = ["--wave-ink", "--wave-neutral", "--wave-accent"].map((token) => styles.getPropertyValue(token).trim());

    function draw() {
      if (!context) return;
      context.clearRect(0, 0, width, height);
      const time = elapsedRef.current * 0.00018;
      const columns = width < 768 ? 100 : 190;
      const rows = width < 768 ? 34 : 58;
      const amplitude = Math.min(height * 0.18, 180);

      // Batch the mesh into three paths, keeping thousands of dots inexpensive.
      for (let band = 0; band < colors.length; band++) {
        context.beginPath();
        context.fillStyle = colors[band];
        for (let row = 0; row < rows; row++) {
          const v = row / (rows - 1);
          for (let column = 0; column < columns; column++) {
            const u = column / (columns - 1);
            const fold = Math.sin(u * 13 + v * 5 - time)
              + 0.42 * Math.sin(u * 24 - v * 8 + time * 0.7)
              + 0.24 * Math.cos(v * 17 + u * 9 + time * 0.5);
            const colorBand = Math.sin(u * 7 + v * 3) > 0.4 ? 2 : v > 0.55 ? 1 : 0;
            if (colorBand !== band) continue;
            const x = u * (width + 240) - 120 + Math.sin(v * 7 + time * 0.4) * 36;
            const y = height * (0.16 + u * 0.51) + (v - 0.5) * height * 0.43
              + fold * amplitude * (0.45 + Math.sin(v * Math.PI) * 0.55);
            const radius = 0.65 + Math.sin(v * Math.PI) * 0.55;
            context.moveTo(x + radius, y);
            context.arc(x, y, radius, 0, Math.PI * 2);
          }
        }
        context.fill();
      }
    }

    function tick(timestamp: number) {
      if (timestamp - previousTime >= 1000 / 30) {
        if (previousTime) elapsedRef.current += Math.min(timestamp - previousTime, 80);
        previousTime = timestamp;
        draw();
      }
      frame = requestAnimationFrame(tick);
    }

    function syncMotion() {
      cancelAnimationFrame(frame);
      previousTime = 0;
      draw();
      if (!paused && !reducedMotion.matches && !document.hidden) {
        frame = requestAnimationFrame(tick);
      }
    }

    function resize() {
      if (!canvas || !context) return;
      width = canvas.clientWidth;
      height = canvas.clientHeight;
      const ratio = Math.min(window.devicePixelRatio || 1, 1.5);
      canvas.width = Math.round(width * ratio);
      canvas.height = Math.round(height * ratio);
      context.setTransform(ratio, 0, 0, ratio, 0, 0);
      draw();
    }

    resize();
    syncMotion();
    window.addEventListener("resize", resize);
    document.addEventListener("visibilitychange", syncMotion);
    reducedMotion.addEventListener("change", syncMotion);
    return () => {
      cancelAnimationFrame(frame);
      window.removeEventListener("resize", resize);
      document.removeEventListener("visibilitychange", syncMotion);
      reducedMotion.removeEventListener("change", syncMotion);
    };
  }, [paused]);

  return (
    <>
      <canvas ref={canvasRef} className="particle-background" aria-hidden="true" />
      <button
        className="motion-toggle"
        type="button"
        aria-label={paused ? "Включить анимацию фона" : "Остановить анимацию фона"}
        title={paused ? "Включить анимацию фона" : "Остановить анимацию фона"}
        onClick={() => setPaused((value) => !value)}
      >
        <MaterialIcon name={paused ? "play_arrow" : "pause"} />
      </button>
    </>
  );
}
