"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { isDemoEnabled, isDemoParticipant, requestRegistration } from "../lib/demo-event";
import type { PaymentBooking, Viewer } from "../lib/demo-event";

export type BookingFeedback =
  | { kind: "cancelled"; message: string }
  | { kind: "created"; message: string }
  | { kind: "error"; message: string };

const registrationIdPattern = /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/;
const eventIdPattern = /^[A-Za-z0-9_-]{1,100}$/;

function cancellationMessage(refundStatus: string | null) {
  switch (refundStatus) {
    case "refund_pending": return "Запись отменена. Оформляем возврат оплаты.";
    case "refunded": return "Запись отменена. Оплата возвращена.";
    case "cancelled_no_refund": return "Запись отменена. При отмене менее чем за 24 часа оплата не возвращается.";
    default: return "Запись отменена.";
  }
}

export async function startPayment(participant: Viewer, eventId: string): Promise<BookingFeedback> {
  if (!isDemoEnabled() || !isDemoParticipant(participant)) {
    return { kind: "error", message: "Для брони выбери тестового участника." };
  }
  if (typeof eventId !== "string" || !eventIdPattern.test(eventId)) {
    return { kind: "error", message: "Мероприятие недоступно." };
  }

  const response = await requestRegistration(participant, "/checkout", "POST", eventId).catch(() => null);
  revalidatePath(`/events/${eventId}`);
  const payload = await response?.json().catch(() => null) as { paymentBooking?: PaymentBooking; error?: string } | null;
  const checkoutUrl = payload?.paymentBooking?.checkoutUrl;
  if (response?.ok && checkoutUrl) redirect(checkoutUrl);

  switch (payload?.error) {
    case "sold_out":
      return { kind: "error", message: "Последнее место уже заняли." };
    case "hold_inactive":
      return { kind: "error", message: "Бронь уже не действует. Проверь остаток мест." };
    case "already_registered":
      return { kind: "error", message: "У тебя уже есть запись на это мероприятие." };
    case "event_unpublished":
      return { kind: "error", message: "Мероприятие снято с публикации." };
    case "registration_not_open":
      return { kind: "error", message: "Регистрация ещё не открылась." };
    case "event_started":
      return { kind: "error", message: "Мероприятие уже началось. Регистрация закрыта." };
    case "gateway_unavailable":
      return { kind: "error", message: "Платёжный шлюз временно недоступен. Можно попробовать ещё раз или отменить бронь." };
    default:
      return { kind: "error", message: "Не удалось открыть страницу оплаты. Проверь статус брони и попробуй ещё раз." };
  }
}

export async function cancelPaymentHold(participant: Viewer, eventId: string, bookingId: string): Promise<BookingFeedback> {
  if (!isDemoEnabled() || !isDemoParticipant(participant)) {
    return { kind: "error", message: "Для отмены брони выбери тестового участника." };
  }
  if (typeof eventId !== "string" || !eventIdPattern.test(eventId)
      || typeof bookingId !== "string" || !registrationIdPattern.test(bookingId)) {
    return { kind: "error", message: "Бронь недоступна." };
  }

  const response = await requestRegistration(participant, `/checkout/${bookingId}`, "DELETE", eventId).catch(() => null);
  revalidatePath(`/events/${eventId}`);
  if (response?.ok) return { kind: "cancelled", message: "Бронь отменена. Место освобождено." };
  if (response?.status === 409) {
    return { kind: "error", message: "Оплата уже подтверждена. Запись можно отменить на странице мероприятия." };
  }
  return { kind: "error", message: "Не удалось отменить бронь. Попробуй ещё раз." };
}

export async function changeRegistration(
  participant: Viewer,
  eventId: string,
  registrationId: string | null,
): Promise<BookingFeedback> {
  return await submitRegistration(participant, eventId, registrationId)
    ?? { kind: "created", message: "Запись подтверждена." };
}

export async function createGroupRegistration(
  participant: Viewer,
  eventId: string,
  formData: FormData,
): Promise<BookingFeedback> {
  const emails = formData.getAll("email");
  const validEmails = emails.every((email): email is string =>
    typeof email === "string" && email.trim() !== "" && email.trim().length <= 254,
  );
  if (emails.length < 1 || emails.length > 4 || !validEmails) {
    return { kind: "error", message: "Укажи email для каждого участника. В заявке может быть до четырёх человек." };
  }
  return await submitRegistration(participant, eventId, null, { emails })
    ?? { kind: "created", message: "Места забронированы и появились в «Моих записях». Подтверждения отправятся по почте." };
}

async function submitRegistration(
  participant: Viewer,
  eventId: string,
  registrationId: string | null,
  group?: { emails: string[] },
): Promise<BookingFeedback | null> {
  if (!isDemoEnabled() || !isDemoParticipant(participant)) {
    return { kind: "error", message: "Для записи выбери тестового участника." };
  }
  if (typeof eventId !== "string" || !eventIdPattern.test(eventId)) {
    return { kind: "error", message: "Мероприятие недоступно." };
  }
  if (registrationId !== null && (typeof registrationId !== "string" || !registrationIdPattern.test(registrationId))) {
    return { kind: "error", message: "Обнови страницу и попробуй ещё раз." };
  }

  const cancelling = registrationId !== null;
  let response: Response;

  try {
    response = await requestRegistration(
      participant,
      group ? "/group" : cancelling ? `/${registrationId}` : "",
      cancelling ? "DELETE" : "POST",
      eventId,
      group,
    );
  } catch {
    return { kind: "error", message: "Связь с сервисом прервалась. Проверь статус и попробуй ещё раз." };
  }

  revalidatePath("/");
  revalidatePath(`/events/${eventId}`);
  revalidatePath("/my-registrations");

  if (response.ok) {
    return cancelling
      ? { kind: "cancelled", message: cancellationMessage(response.headers.get("X-EventHub-Refund-Status")) }
      : null;
  }
  if (response.status === 409 || response.status === 422) {
    const payload = await response.json().catch(() => null) as { error?: string; available?: number } | null;
    switch (payload?.error) {
      case "insufficient_places":
        return { kind: "error", message: `На всю заявку мест не хватило. Свободных мест: ${payload.available ?? 0}.` };
      case "duplicate_email":
        return { kind: "error", message: "Каждому участнику нужен свой email. Убери повторяющийся адрес." };
      case "email_already_registered":
        return { kind: "error", message: "На один из указанных email уже оформлено место. Проверь список участников." };
      case "email_has_payment_hold":
        return { kind: "error", message: "На указанный email уже удерживается место для оплаты." };
      case "payment_required":
        return { kind: "error", message: "Это платное мероприятие. Обнови страницу для перехода к оплате." };
      case "sold_out":
        return { kind: "error", message: "Последнее место уже заняли." };
      case "registration_not_open":
        return { kind: "error", message: "Регистрация ещё не открылась." };
      case "event_started":
        return {
          kind: "error",
          message: cancelling ? "Отмена доступна только до начала мероприятия." : "Мероприятие уже началось. Регистрация закрыта.",
        };
      case "schedule_unavailable":
        return { kind: "error", message: "Расписание пока недоступно." };
    }
    if (response.status === 422 && group) {
      return { kind: "error", message: "Проверь адреса участников. В заявке может быть до четырёх человек." };
    }
  }
  if (response.status === 410) {
    return { kind: "error", message: "Мероприятие снято с публикации. Новая запись закрыта." };
  }
  if (response.status === 404 && cancelling) {
    return { kind: "error", message: "Эта запись уже недоступна. Текущий статус обновлён." };
  }

  return { kind: "error", message: "Не удалось обновить запись. Попробуй ещё раз." };
}
