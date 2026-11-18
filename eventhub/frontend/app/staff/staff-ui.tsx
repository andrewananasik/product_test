import type { StaffEvent } from "../../lib/staff";

export function StaffEventDate({ event }: { event: StaffEvent }) {
  if (!event.startsAt || !Number.isFinite(Date.parse(event.startsAt))) return null;

  let date: string;
  try {
    date = new Intl.DateTimeFormat("ru-RU", {
      dateStyle: "long",
      timeStyle: "short",
      timeZone: event.timeZone ?? "UTC",
    }).format(new Date(event.startsAt));
  } catch {
    return null;
  }

  return <time dateTime={event.startsAt}>{date}</time>;
}

export function CapacityWarning({ event }: { event: StaffEvent }) {
  if (!event.overCapacityBy) return null;

  return (
    <p className="publication-notice staff-warning">
      <strong>Записей больше, чем мест.</strong>{" "}
      Подтверждено {event.registered.toLocaleString("ru-RU")} при вместимости {event.capacity.toLocaleString("ru-RU")}.
    </p>
  );
}

export function StaffUnavailable({ retryHref }: { retryHref: string }) {
  return (
    <p role="alert">
      Не удалось загрузить данные кабинета. <a className="account-link" href={retryHref}>Попробовать снова</a>
    </p>
  );
}
