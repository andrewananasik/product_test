"use client";

import { MaterialIcon } from "../material-icon";
import { createContext, useActionState, useContext, useId, useState } from "react";
import type { ReactNode } from "react";
import type { Participant } from "../../lib/participants";
import { changeRegistration } from "../actions";
import type { BookingFeedback } from "../actions";
import { BookingAlert } from "../booking-alert";
import type { BookingNotice } from "../booking-alert";

const CancellationNotice = createContext<((notice: BookingNotice) => void) | null>(null);

export function CancellationNotices({ children }: { children: ReactNode }) {
  const [notice, setNotice] = useState<BookingNotice | null>(null);

  return (
    <CancellationNotice.Provider value={setNotice}>
      <BookingAlert notice={notice} />
      {children}
    </CancellationNotice.Provider>
  );
}

export function CancelSeatButton({ viewer, eventId, registrationId, email, refundOnCancellation }: {
  viewer: Participant;
  eventId: string;
  registrationId: string;
  email: string;
  refundOnCancellation: boolean | null;
}) {
  const notifyCancellation = useContext(CancellationNotice);
  const refundHintId = useId();
  const hasRefundHint = typeof refundOnCancellation === "boolean";
  const [feedback, action, pending] = useActionState<BookingFeedback | null>(
    async () => {
      const feedback = await changeRegistration(viewer, eventId, registrationId);
      if (feedback.kind === "cancelled") notifyCancellation?.({ tone: "success", message: feedback.message });
      return feedback;
    },
    null,
  );
  const label = pending ? "Отменяем…" : "Отменить запись";

  return (
    <form action={action} className="seat-cancel-form">
      {hasRefundHint ? (
        <span className="refund-chip" id={refundHintId} data-refundable={refundOnCancellation}>
          {refundOnCancellation ? "Деньги вернутся при отмене" : "Отмена без возврата"}
        </span>
      ) : null}
      <button className="account-link account-link-outline seat-cancel" type="submit" disabled={pending} aria-label={`${label} для ${email}`} aria-describedby={hasRefundHint ? refundHintId : undefined}>
        <MaterialIcon name="close" size={16} />
        {label}
      </button>
      {feedback?.kind === "error" ? <p className="booking-message" role="status" data-kind="error">{feedback.message}</p> : null}
    </form>
  );
}
