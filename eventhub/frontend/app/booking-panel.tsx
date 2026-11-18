"use client";

import { useRouter } from "next/navigation";
import { useActionState, useEffect, useRef, useState } from "react";
import type { CSSProperties } from "react";
import { cancelPaymentHold, changeRegistration, startPayment } from "./actions";
import type { BookingFeedback } from "./actions";
import { BookingAlert } from "./booking-alert";
import type { BookingNotice } from "./booking-alert";
import type { PaymentBooking, Viewer, RegistrationSnapshot } from "../lib/demo-event";
import { formatEventPrice } from "../lib/event-price";
import { GroupRegistrationForm } from "./group-registration-form";

type RegistrationProps = {
  participant: Viewer;
  eventId: string;
  snapshot?: RegistrationSnapshot;
  error?: "missing" | "unavailable" | "unpublished";
  opensAtLabel?: string;
  priceMinor: number;
};

const paymentNotices: Record<PaymentBooking["status"], BookingNotice> = {
  pending: { tone: "info", message: "Место забронировано. Запись появится после подтверждения оплаты." },
  expired: { tone: "info", message: "Срок брони истёк. Если есть свободные места, можно забронировать снова." },
  confirmed: { tone: "success", message: "Оплата получена. Ты записан на мероприятие." },
  cancelled: { tone: "info", message: "Бронь отменена. Место освобождено." },
  cancelled_no_refund: { tone: "info", message: "Запись отменена. При отмене менее чем за 24 часа оплата не возвращается." },
  refund_pending: { tone: "info", message: "Оформляем возврат. Отправим письмо, когда шлюз подтвердит его." },
  refunded: { tone: "success", message: "Оплата возвращена." },
};

export function BookingPanel(registration: RegistrationProps) {
  const { snapshot, participant, eventId, priceMinor } = registration;
  const [groupFeedback, setGroupFeedback] = useState<BookingFeedback | null>(null);
  const payment = snapshot?.paymentBooking;
  const bookingPriceMinor = payment?.status === "pending" || payment?.status === "confirmed"
    ? payment.amountMinor : priceMinor;
  const soldOut = snapshot?.available === 0;
  const angle = snapshot && snapshot.capacity > 0 ? 360 * snapshot.available / snapshot.capacity : 0;
  const meterStyle = { "--available-angle": `${angle}deg` } as CSSProperties;

  return (
    <section className="booking-panel" aria-labelledby="booking-title">
      <h2 className="booking-heading" id="booking-title">Регистрация</h2>

      <div className="availability">
        <div className="gauge" style={meterStyle} aria-hidden="true">
          <div className="gauge-arc" />
          <div className="gauge-ticks" />
        </div>
        <div className="gauge-content" aria-live="polite" aria-atomic="true">
          {soldOut ? (
            <span className="gauge-status">Нет свободных мест</span>
          ) : (
            <>
              <span className="gauge-label">Свободные места</span>
              <span className="gauge-value"><BookingCount value={snapshot?.available} /></span>
            </>
          )}
        </div>
      </div>

      <dl className="attendance-stats" aria-live="polite" aria-atomic="true">
        <div>
          <dt>Всего мест</dt>
          <dd><BookingCount value={snapshot?.capacity} /></dd>
        </div>
        <div>
          <dt>Записались</dt>
          <dd><BookingCount value={snapshot?.registered} /></dd>
        </div>
      </dl>

      <RegistrationForm {...registration} bookingPriceMinor={bookingPriceMinor} groupFeedback={groupFeedback} />
      {bookingPriceMinor === 0 && participant !== "guest" && snapshot?.published && snapshot.registrationPhase === "open" ? (
        <GroupRegistrationForm participant={participant} eventId={eventId} hasPlaces={!soldOut} alreadyRegistered={snapshot.registrationId !== null} onBooked={setGroupFeedback} />
      ) : null}
    </section>
  );
}

function BookingCount({ value }: { value?: number }) {
  const [count, setCount] = useState<{ current?: number; previous?: number }>({ current: value });

  if (count.current !== value) {
    setCount({ current: value, previous: count.current });
  }

  if (value === undefined) return "—";
  const digits = String(value);
  const previous = count.previous?.toString();

  return (
    <span className="booking-count">
      <span className="sr-only">{digits}</span>
      <span className="booking-count-digits" aria-hidden="true">
        {Array.from(digits, (digit, index) => {
          const place = digits.length - index;
          const previousDigit = previous?.at(-place);
          const changed = previous !== undefined && previousDigit !== digit;

          return (
            <span className="booking-digit" key={`${place}-${digit}`} data-changed={changed || undefined}>
              {changed && previousDigit !== undefined ? (
                <span className="booking-digit-previous">{previousDigit}</span>
              ) : null}
              <span className="booking-digit-current">{digit}</span>
            </span>
          );
        })}
      </span>
    </span>
  );
}

function RegistrationForm({ participant, eventId, snapshot, error, opensAtLabel, priceMinor, bookingPriceMinor, groupFeedback }: RegistrationProps & {
  bookingPriceMinor: number;
  groupFeedback: BookingFeedback | null;
}) {
  const router = useRouter();
  const registrationId = snapshot?.registrationId ?? null;
  const registered = registrationId !== null;
  const payment = snapshot?.paymentBooking;
  const held = payment?.status === "pending";
  const paid = payment?.status === "confirmed";
  const takingPayment = !registered && (priceMinor > 0 || held);
  const price = snapshot ? (
    <dl className="booking-price">
      <dt>{held ? "К оплате" : paid ? "Оплачено" : "Стоимость"}</dt>
      <dd>{formatEventPrice(bookingPriceMinor)}</dd>
    </dl>
  ) : null;
  const [feedback, formAction, pending] = useActionState<BookingFeedback | null, FormData>(
    (_previous, formData) => {
      const bookingId = formData.get("cancelHold");
      if (typeof bookingId === "string") {
        return cancelPaymentHold(participant, eventId, bookingId);
      }
      return takingPayment ? startPayment(participant, eventId) : changeRegistration(participant, eventId, registrationId);
    },
    null,
  );

  useEffect(() => {
    const refresh = () => {
      if (!document.hidden && !pending) {
        router.refresh();
      }
    };
    const timer = window.setInterval(refresh, 5000);
    window.addEventListener("focus", refresh);

    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", refresh);
    };
  }, [pending, router]);

  const soldOut = snapshot?.available === 0;
  const phase = snapshot?.registrationPhase;
  const canAct = registered ? snapshot?.canCancel === true : held || (snapshot?.published && phase === "open");
  const showButton = participant !== "guest" && (registered || held || (snapshot?.published !== false && (!soldOut || phase !== "open")));
  const showGuestHint = participant === "guest" && phase === "open" && !soldOut;
  let scheduleMessage: string | undefined;
  if (phase === "scheduled" && !registered) {
    scheduleMessage = opensAtLabel ? `Регистрация откроется ${opensAtLabel}.` : "Регистрация ещё не открылась.";
  } else if (phase === "started") {
    scheduleMessage = registered ? "Отмена доступна только до начала мероприятия." : "Мероприятие уже началось. Регистрация закрыта.";
  } else if (phase === "unavailable" && !canAct) {
    scheduleMessage = "Расписание пока недоступно.";
  }
  let buttonLabel = takingPayment ? "Забронировать и оплатить" : "Записаться";
  if (registered) buttonLabel = "Отменить запись";
  if (!snapshot) buttonLabel = "Запись недоступна";
  if (snapshot && !canAct && !registered && phase === "scheduled") buttonLabel = "Регистрация ещё не открылась";
  if (snapshot && !canAct && phase === "started") buttonLabel = registered ? "Отмена недоступна" : "Регистрация закрыта";
  if (pending) buttonLabel = registered ? "Отменяем запись…" : takingPayment ? "Открываем оплату…" : "Записываем…";

  const contextMessage = error === "unpublished"
    ? "Мероприятие снято с публикации."
    : error === "missing"
    ? "Данные мероприятия пока недоступны."
    : error === "unavailable"
      ? "Не удалось узнать остаток мест. Данные обновятся автоматически."
      : scheduleMessage;
  return (
    <>
      <RegistrationAlert feedback={feedback} groupFeedback={groupFeedback} contextMessage={contextMessage} contextIsError={Boolean(error)} payment={payment} />
      {showButton || showGuestHint ? (
        <form className="booking-actions" action={formAction}>
          {price}
          {showGuestHint ? (
            <p className="participant-label">Чтобы записаться, выбери Алису или Боба в шапке.</p>
          ) : null}
          {held ? (
            <PaymentHoldAction key={payment.id} payment={payment} pending={pending} />
          ) : showButton ? (
            <button
              className={`booking-button${registered ? " booking-button-secondary" : ""}`}
              disabled={pending || !canAct}
              type="submit"
            >
              {buttonLabel}
            </button>
          ) : null}
          {held ? (
            <button className="booking-button booking-button-secondary" type="submit" name="cancelHold" value={payment.id} disabled={pending}>
              Отменить бронь
            </button>
          ) : null}
          {payment?.status === "confirmed" && snapshot?.canCancel ? (
            <p className="participant-label">Оплата вернётся при отмене за 24 часа до начала или раньше.</p>
          ) : null}
        </form>
      ) : price}
    </>
  );
}

function PaymentHoldAction({ payment, pending }: { payment: PaymentBooking; pending: boolean }) {
  const router = useRouter();
  const [seconds, setSeconds] = useState<number | null>(null);
  const deadline = Date.parse(payment.expiresAt);

  useEffect(() => {
    let timeout: number;

    function updateCountdown() {
      const remaining = Math.max(0, deadline - Date.now());
      setSeconds(Math.ceil(remaining / 1000));
      if (remaining === 0) {
        router.refresh();
        return;
      }

      timeout = window.setTimeout(updateCountdown, remaining % 1000 || 1000);
    }

    updateCountdown();
    return () => window.clearTimeout(timeout);
  }, [deadline, router]);

  if (seconds === 0) {
    return <button className="booking-button" type="button" disabled>Срок брони истёк</button>;
  }

  const countdown = seconds === null ? null : [Math.floor(seconds / 60), seconds % 60]
    .map((part) => String(part).padStart(2, "0")).join(":");
  const label = pending ? "Открываем оплату…" : "Продолжить оплату";
  const content = (
    <span>
      {label}
      <small className="booking-deadline" aria-hidden="true">До конца брони {countdown ?? "–:––"}</small>
    </span>
  );

  return (
    <>
      {payment.checkoutUrl && !pending ? (
        <a className="booking-button" href={payment.checkoutUrl}>{content}</a>
      ) : (
        <button className="booking-button" type="submit" disabled={pending}>{content}</button>
      )}
      {seconds !== null ? (
        <span className="sr-only" role="timer" aria-label="До конца брони">
          {Math.floor(seconds / 60)} мин., {seconds % 60} сек.
        </span>
      ) : null}
    </>
  );
}

function RegistrationAlert({ feedback, groupFeedback, contextMessage, contextIsError, payment }: {
  feedback: BookingFeedback | null;
  groupFeedback: BookingFeedback | null;
  contextMessage?: string;
  contextIsError: boolean;
  payment?: PaymentBooking;
}) {
  const previousFeedback = useRef<BookingFeedback | null>(null);
  const previousGroupFeedback = useRef<BookingFeedback | null>(null);
  const previousContext = useRef<string | undefined>(undefined);
  const previousPayment = useRef<string | null>(null);
  const [notice, setNotice] = useState<BookingNotice | null>(null);
  const paymentId = payment?.id;
  const paymentStatus = payment?.status;

  useEffect(() => {
    let nextNotice: BookingNotice | undefined;
    if (contextMessage !== previousContext.current) {
      previousContext.current = contextMessage;
      if (contextMessage) nextNotice = { tone: contextIsError ? "error" : "info", message: contextMessage };
    }

    if (paymentId && paymentStatus) {
      const statusKey = `${paymentId}:${paymentStatus}`;
      if (statusKey !== previousPayment.current) {
        previousPayment.current = statusKey;
        let shown = false;
        try {
          const storageKey = `eventhub:payment-notice:${paymentId}`;
          shown = sessionStorage.getItem(storageKey) === paymentStatus;
          sessionStorage.setItem(storageKey, paymentStatus);
        } catch {
          // The in-memory key still prevents repeats when storage is unavailable.
        }
        if (!shown) nextNotice = paymentNotices[paymentStatus];
      }
    }

    const newFeedback = feedback && feedback !== previousFeedback.current ? feedback
      : groupFeedback !== previousGroupFeedback.current ? groupFeedback : null;
    previousFeedback.current = feedback;
    previousGroupFeedback.current = groupFeedback;
    if (newFeedback && (newFeedback.kind === "error" || !nextNotice)) {
      nextNotice = { tone: newFeedback.kind === "error" ? "error" : "success", message: newFeedback.message };
    }
    if (nextNotice) setNotice({ ...nextNotice });
  }, [contextIsError, contextMessage, feedback, groupFeedback, paymentId, paymentStatus]);

  return <BookingAlert notice={notice} />;
}
