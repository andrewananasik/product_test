"use client";

import { MaterialIcon } from "./material-icon";
import { unstable_isUnrecognizedActionError } from "next/navigation";
import { useActionState, useId, useRef, useState } from "react";
import type { FormEvent } from "react";
import { demoEmail } from "../lib/participants";
import type { Participant } from "../lib/participants";
import { createGroupRegistration } from "./actions";
import type { BookingFeedback } from "./actions";

type GroupFeedback = BookingFeedback | { kind: "refresh-required"; message: string };

export function GroupRegistrationForm({ participant, eventId, hasPlaces, alreadyRegistered, onBooked }: {
  participant: Participant;
  eventId: string;
  hasPlaces: boolean;
  alreadyRegistered: boolean;
  onBooked: (feedback: Extract<BookingFeedback, { kind: "created" }>) => void;
}) {
  const inputPrefix = useId();
  const dialogRef = useRef<HTMLDialogElement>(null);
  const dialogId = `${inputPrefix}-dialog`;
  const titleId = `${inputPrefix}-title`;
  const descriptionId = `${inputPrefix}-description`;
  const nextEmailId = useRef(1);
  const [open, setOpen] = useState(false);
  const [dismissedFeedback, setDismissedFeedback] = useState<GroupFeedback | null>(null);
  const [emails, setEmails] = useState([{ id: 0, value: "" }]);
  const [fieldError, setFieldError] = useState<{ id: string; message: string } | null>(null);
  const [lastFeedback, action, pending] = useActionState<GroupFeedback | null, FormData>(
    async (_previous, formData) => {
      try {
        const result = await createGroupRegistration(participant, eventId, formData);
        if (result.kind === "created") {
          dialogRef.current?.close();
          setEmails([{ id: 0, value: "" }]);
          onBooked(result);
          return null;
        }
        return result;
      } catch (error) {
        if (unstable_isUnrecognizedActionError(error)) {
          return { kind: "refresh-required", message: "Сайт обновился. Обнови страницу и отправь заявку снова." };
        }
        return { kind: "error", message: "Не удалось получить ответ. Проверь «Мои записи» перед повторной отправкой." };
      }
    },
    null,
  );
  const feedback = lastFeedback === dismissedFeedback ? null : lastFeedback;
  const needsRefresh = feedback?.kind === "refresh-required";

  function addEmail() {
    const id = nextEmailId.current++;
    setEmails((current) => [...current, { id, value: "" }]);
  }

  function removeEmail(index: number) {
    const remaining = emails.filter((_, position) => position !== index);
    const adjacent = remaining[Math.min(index, remaining.length - 1)];
    setEmails(remaining);
    document.getElementById(`${inputPrefix}-${adjacent.id}`)?.focus();
  }

  function showFieldError(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const firstInvalid = event.currentTarget.querySelector<HTMLInputElement>("input:invalid");
    if (!firstInvalid || event.target !== firstInvalid) return;

    setFieldError({
      id: firstInvalid.id,
      message: firstInvalid.validity.valueMissing ? "Укажи email участника." : "Введи email в формате name@example.com.",
    });
    firstInvalid.focus();
  }

  function clearFieldError(id: string) {
    setFieldError((current) => current?.id === id ? null : current);
  }

  if (!hasPlaces && !open && !feedback && !pending) return null;

  return (
    <div className="group-registration">
      {hasPlaces ? (
        <button
          aria-controls={dialogId}
          aria-haspopup="dialog"
          className="booking-button booking-button-plain"
          type="button"
          onClick={() => {
            if (!needsRefresh) setDismissedFeedback(lastFeedback);
            dialogRef.current?.showModal();
            dialogRef.current?.querySelector<HTMLInputElement>("input:enabled")?.focus();
            setOpen(true);
          }}
        >
          Пригласить коллег
        </button>
      ) : null}
      <dialog
        id={dialogId}
        ref={dialogRef}
        className="group-registration-dialog"
        aria-labelledby={titleId}
        aria-describedby={descriptionId}
        onClose={() => {
          setOpen(false);
          setFieldError(null);
        }}
      >
        <div className="group-registration-heading">
          <h2 id={titleId}>Пригласить коллег</h2>
          <button
            className="group-registration-remove group-registration-close"
            type="button"
            aria-label="Закрыть окно приглашения"
            onClick={() => dialogRef.current?.close()}
          >
            <MaterialIcon name="close" size={16} />
          </button>
        </div>
        <p id={descriptionId} className="participant-label">
          Можно указать до четырёх адресов. Места забронируются сразу, а участники получат письма с подтверждением.
          {!alreadyRegistered ? ` Чтобы записаться вместе с коллегами, добавь свой адрес ${demoEmail(participant)}.` : null}
        </p>
        <form action={action} onInvalid={showFieldError}>
          <fieldset className="group-registration-fields" disabled={pending || !hasPlaces}>
            <legend className="sr-only">Email участников</legend>
            {emails.map((email, index) => {
              const id = `${inputPrefix}-${email.id}`;
              const errorMessage = fieldError?.id === id ? fieldError.message : undefined;
              return (
                <div className="group-registration-row" key={email.id}>
                  <div className="group-registration-field">
                    <label>
                      <span>Email участника {index + 1}</span>
                      <input
                        id={id}
                        type="email"
                        name="email"
                        autoComplete="off"
                        maxLength={254}
                        value={email.value}
                        aria-invalid={errorMessage ? true : undefined}
                        aria-describedby={errorMessage ? `${id}-error` : undefined}
                        onBlur={() => clearFieldError(id)}
                        onChange={(event) => {
                          const value = event.target.value;
                          setEmails((current) => current.map((item) => item.id === email.id ? { ...item, value } : item));
                          clearFieldError(id);
                        }}
                        required
                      />
                    </label>
                    {errorMessage ? (
                      <p id={`${id}-error`} className="field-error-tooltip" role="alert">
                        <span aria-hidden="true"><MaterialIcon name="error" size={14} /></span>
                        {errorMessage}
                      </p>
                    ) : null}
                  </div>
                  {emails.length > 1 ? (
                    <button
                      aria-label={`Удалить поле email участника ${index + 1}`}
                      className="group-registration-remove"
                      type="button"
                      onClick={() => removeEmail(index)}
                    >
                      <MaterialIcon name="close" size={16} />
                    </button>
                  ) : null}
                </div>
              );
            })}
            {emails.length < 4 ? (
              <button className="account-link group-registration-add" type="button" onClick={addEmail}>
                Добавить email
              </button>
            ) : null}
            <button className="booking-button" type="submit" disabled={needsRefresh}>
              {pending ? "Отправляем…" : "Отправить приглашения"}
            </button>
          </fieldset>
        </form>
        <div className="booking-message" role="status" aria-atomic="true">
          {!hasPlaces && !feedback && !pending ? <p data-kind="error">Свободных мест нет.</p> : null}
          {feedback ? <p data-kind={needsRefresh ? "error" : feedback.kind}>{feedback.message}</p> : null}
        </div>
        {needsRefresh ? (
          <button className="booking-button booking-button-secondary" type="button" onClick={() => window.location.reload()}>
            Обновить страницу
          </button>
        ) : null}
      </dialog>
      <div className="booking-message" role="status" aria-atomic="true">
        {!open && feedback ? <p data-kind={needsRefresh ? "error" : feedback.kind}>{feedback.message}</p> : null}
      </div>
    </div>
  );
}
