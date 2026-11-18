import type { Metadata } from "next";
import Image from "next/image";
import { requestStaff, staffEventPath, staffToken } from "../../lib/staff";
import type { StaffEvent, StaffSession } from "../../lib/staff";
import { Brand } from "../brand";
import { SiteHeader } from "../site-header";
import { signInStaff, signOutStaff } from "./actions";
import { CapacityWarning, StaffEventDate, StaffUnavailable } from "./staff-ui";

export const metadata: Metadata = { title: "Управление мероприятиями", robots: { index: false, follow: false } };

export default async function StaffPage({ searchParams }: {
  searchParams: Promise<{ error?: string | string[] }>;
}) {
  const [token, query] = await Promise.all([staffToken(), searchParams]);
  const response = token ? await requestStaff(token, "/session") : null;
  const session = response?.ok ? await response.json() as StaffSession : null;
  const unavailable = Boolean(token && !session && (!response || response.status >= 500));
  const eventsResponse = session && token ? await requestStaff(token, "/events") : null;
  const data = eventsResponse?.ok ? await eventsResponse.json() as { events: StaffEvent[] } : null;
  const loginError = query.error === "access" ? "Ключ доступа недействителен."
    : query.error === "unavailable" ? "Вход временно недоступен. Попробуйте снова." : null;

  if (!session && !unavailable) {
    return (
      <main className="staff-sign-in-screen">
        <section className="staff-sign-in-card" aria-labelledby="staff-sign-in-title">
          <div className="staff-sign-in-art">
            <Image src="/images/staff-access.webp" alt="" fill loading="eager" unoptimized />
          </div>
          <div className="staff-sign-in-content">
            <Brand viewer="guest" />
            <div className="staff-heading">
              <h1 id="staff-sign-in-title">Вход в кабинет</h1>
              <p>Для организаторов и администраторов</p>
            </div>
            <form action={signInStaff} className="staff-sign-in-form">
              <div className="group-registration-fields">
                <label>Ключ доступа
                  <input type="password" name="token" required maxLength={128} autoComplete="current-password"
                    aria-invalid={query.error === "access" || undefined}
                    aria-describedby={loginError ? "staff-sign-in-error" : undefined} />
                </label>
              </div>
              {loginError ? <p id="staff-sign-in-error" className="booking-message" data-kind="error" role="alert">{loginError}</p> : null}
              <button type="submit" className="account-link account-link-outline staff-primary">Войти</button>
            </form>
          </div>
        </section>
      </main>
    );
  }

  return (
    <>
      <SiteHeader onStaffPage staffSignOut={signOutStaff} />
      <main className="shell account-layout staff-layout">
        {!session ? (
          <>
            <h1>Управление мероприятиями</h1>
            <StaffUnavailable retryHref="/staff" />
          </>
        ) : (
          <>
            <div className="staff-heading">
              <h1>{session.role === "admin" ? "Все мероприятия" : "Мои мероприятия"}</h1>
              <p>{session.role === "admin" ? "Администратор" : "Организатор"} · {session.id}</p>
            </div>
            {!data ? <StaffUnavailable retryHref="/staff" /> : data.events.length === 0 ? (
              <p>За вами пока не закреплено ни одного мероприятия.</p>
            ) : (
              <ul className="registration-list">
                {data.events.map((event) => (
                  <li key={event.eventId}>
                    <a className="registration-card staff-event-card" href={staffEventPath(event.eventId)}>
                      <div className="staff-event-row">
                        <div className="staff-heading">
                          <StaffEventDate event={event} />
                          <h2>{event.title}</h2>
                          <p>{event.published ? "Опубликовано" : "Снято с публикации"}</p>
                        </div>
                        <div className="staff-event-count">
                          <strong>{event.registered.toLocaleString("ru-RU")} из {event.capacity.toLocaleString("ru-RU")}</strong>
                          <span>мест занято</span>
                        </div>
                      </div>
                      <CapacityWarning event={event} />
                    </a>
                  </li>
                ))}
              </ul>
            )}
          </>
        )}
      </main>
    </>
  );
}
