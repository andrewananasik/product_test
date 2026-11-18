"use client";

import { useEffect, useLayoutEffect, useRef, useState } from "react";
import { MaterialIcon } from "./material-icon";

export type BookingNotice = { tone: "success" | "info" | "error"; message: string };

export function BookingAlert({ notice }: { notice: BookingNotice | null }) {
  const regionRef = useRef<HTMLDivElement>(null);
  const [dismissedNotice, setDismissedNotice] = useState<BookingNotice | null>(null);
  const visibleNotice = notice === dismissedNotice ? null : notice;
  const visible = visibleNotice !== null;

  useLayoutEffect(() => {
    const region = regionRef.current;
    if (!visible || !region) return;

    const header = document.querySelector(".site-header");
    const positionAlert = () => {
      const bottom = header?.getBoundingClientRect().bottom ?? 0;
      region.style.setProperty("--alert-top", `${Math.max(16, bottom + 8)}px`);
    };
    positionAlert();
    const headerObserver = new ResizeObserver(positionAlert);
    if (header) headerObserver.observe(header);
    window.addEventListener("scroll", positionAlert, { passive: true });
    return () => {
      headerObserver.disconnect();
      window.removeEventListener("scroll", positionAlert);
    };
  }, [visible]);

  useEffect(() => {
    if (!visibleNotice) return;
    const timer = window.setTimeout(() => setDismissedNotice(visibleNotice), 10_000);
    return () => window.clearTimeout(timer);
  }, [visibleNotice]);

  return (
    <div className="shell booking-alert-region" ref={regionRef}>
      <div className={visibleNotice ? "booking-alert" : undefined} data-tone={visibleNotice?.tone}>
        <div className="booking-alert-message" role="status" aria-atomic="true">
          {visibleNotice ? (
            <>
              <span className="booking-alert-icon" aria-hidden="true">
                <MaterialIcon name={visibleNotice.tone === "success" ? "check" : visibleNotice.tone} size={14} />
              </span>
              <span>{visibleNotice.message}</span>
            </>
          ) : null}
        </div>
        {visibleNotice ? (
          <button className="booking-alert-close" type="button" aria-label="Закрыть уведомление" onClick={() => setDismissedNotice(visibleNotice)}>
            <MaterialIcon name="close" size={14} />
          </button>
        ) : null}
      </div>
    </div>
  );
}
