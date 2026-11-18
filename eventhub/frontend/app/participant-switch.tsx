"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { startTransition, useLayoutEffect, useOptimistic, useRef } from "react";
import type { CSSProperties } from "react";
import type { Viewer } from "../lib/participants";

const participants = [
  { id: "guest", label: "Гость" },
  { id: "alice", label: "Алиса" },
  { id: "bob", label: "Боб" },
] as const;

export function ParticipantSwitch({ viewer, path, showLabel = true }: { viewer: Viewer; path: string; showLabel?: boolean }) {
  const router = useRouter();
  const [selectedViewer, selectViewer] = useOptimistic(viewer);
  const selectedIndex = participants.findIndex((option) => option.id === selectedViewer);
  const previousIndex = useRef(selectedIndex);
  const shape = useRef<HTMLSpanElement>(null);

  useLayoutEffect(() => {
    const direction = Math.sign(selectedIndex - previousIndex.current);
    previousIndex.current = selectedIndex;
    if (!shape.current || !direction || window.matchMedia("(prefers-reduced-motion: reduce)").matches) return;

    const transformOrigin = direction > 0 ? "25% center" : "75% center";
    const morph = shape.current.animate([
      { transform: "scale(1)", transformOrigin, easing: "ease-out" },
      { transform: "scale(1.24, .76)", transformOrigin, offset: 0.26, easing: "ease-in-out" },
      { transform: "scale(1.15, .85)", transformOrigin, offset: 0.52, easing: "ease-out" },
      { transform: "scale(1)", transformOrigin },
    ], { duration: 300 });

    return () => morph.cancel();
  }, [selectedIndex]);

  return (
    <div className="participant-choice">
      <p className={showLabel ? "participant-label" : "sr-only"} id="participant-label">Режим просмотра · демо</p>
      <nav className="participant-switch" aria-labelledby="participant-label" style={{ "--selected-index": selectedIndex } as CSSProperties}>
        <span className="participant-indicator" aria-hidden="true">
          <span className="participant-indicator-shape" ref={shape} />
        </span>
        {participants.map((option) => {
          const href = `${path}${path.includes("?") ? "&" : "?"}participant=${option.id}`;
          return (
            <Link
              key={option.id}
              href={href}
              prefetch={false}
              scroll={false}
              aria-current={selectedViewer === option.id ? "true" : undefined}
              onNavigate={(event) => {
                event.preventDefault();
                startTransition(() => {
                  selectViewer(option.id);
                  router.push(href, { scroll: false });
                });
              }}
            >
              {option.label}
            </Link>
          );
        })}
      </nav>
    </div>
  );
}
