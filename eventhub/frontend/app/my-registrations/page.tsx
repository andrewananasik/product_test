import { MaterialIcon } from "../material-icon";
import { notFound } from "next/navigation";
import { readCatalogReturnQuery } from "../../lib/catalog-filters";
import { isDemoEnabled, readMyRegistrations } from "../../lib/demo-event";
import type { MyRegistration } from "../../lib/demo-event";
import { demoEmail, eventHref, myRegistrationsHref, selectViewer } from "../../lib/participants";
import { CatalogBackLink } from "../catalog-back-link";
import { SiteHeader } from "../site-header";
import { CancellationNotices, CancelSeatButton } from "./cancel-seat-button";

export const dynamic = "force-dynamic";
export const metadata = { title: "Мои записи", robots: { index: false, follow: false } };

function OpenEventLink({ href }: { href: string }) {
  return (
    <a className="account-link account-link-outline registration-event-link" href={href}>
      Открыть мероприятие <MaterialIcon name="arrow_forward" size={16} />
    </a>
  );
}

export default async function MyRegistrationsPage({ searchParams }: {
  searchParams: Promise<{ participant?: string | string[]; catalog?: string | string[] }>;
}) {
  if (!isDemoEnabled()) notFound();
  const query = await searchParams;
  const viewer = selectViewer(query.participant);
  const catalogQuery = readCatalogReturnQuery(query.catalog);
  const registrations = viewer === "guest" ? null : await readMyRegistrations(viewer);
  const seatsByEvent = new Map<string, MyRegistration[]>();
  for (const seat of registrations ?? []) {
    const seats = seatsByEvent.get(seat.eventId);
    if (seats) seats.push(seat);
    else seatsByEvent.set(seat.eventId, [seat]);
  }

  return (
    <>
      <a className="skip-link" href="#my-registrations-title">К моим записям</a>
      <SiteHeader viewer={viewer} path={myRegistrationsHref(undefined, catalogQuery)} catalogQuery={catalogQuery} onAccountPage />
      <CatalogBackLink viewer={viewer} catalogQuery={catalogQuery} />
      <main className="shell account-layout">
        <p className="eyebrow">Личный кабинет · демо</p>
        <h1 id="my-registrations-title">Мои записи</h1>
        {viewer === "guest" ? (
          <p>Вы просматриваете сайт как гость. Выберите тестового участника, чтобы увидеть его записи.</p>
        ) : <p className="participant-label">{demoEmail(viewer)}</p>}
        {viewer !== "guest" && registrations === null ? (
          <p role="alert">Не удалось загрузить записи. <a className="account-link" href={myRegistrationsHref(viewer, catalogQuery)}>Попробовать снова</a></p>
        ) : null}
        <CancellationNotices key={viewer}>
          {registrations?.length === 0 ? (
            <p>У вас пока нет активных записей.</p>
          ) : null}
          {viewer !== "guest" && seatsByEvent.size > 0 ? (
            <ul className="registration-list">
              {Array.from(seatsByEvent.values()).map((seats) => {
                const registration = seats[0];
                const href = eventHref(registration.eventId, viewer, catalogQuery);
                const orderedSeats = seats.toSorted((a, b) => Number(b.isOwnSeat) - Number(a.isOwnSeat));
                return (
                  <li key={registration.eventId} className="registration-card">
                    <header className="registration-card-header">
                      <div className="registration-card-details">
                        <h2><a href={href}>{registration.content?.title ?? registration.eventId}</a></h2>
                        {registration.content?.startsAt ? (
                          <time dateTime={registration.content.startsAt}>
                            {new Intl.DateTimeFormat("ru-RU", { dateStyle: "long", timeStyle: "short", timeZone: registration.content.timeZone }).format(new Date(registration.content.startsAt))}
                          </time>
                        ) : null}
                      </div>
                      <OpenEventLink href={href} />
                    </header>
                    {!registration.published ? (
                      <p className="publication-notice">Снято с публикации. {orderedSeats[0].isOwnSeat ? "Ваша запись сохранена." : "Места коллег сохранены."}</p>
                    ) : null}
                    <ul className="event-seats" aria-label="Места на мероприятии">
                      {orderedSeats.map((seat) => (
                        <li key={seat.registrationId}>
                          <div>
                            <p className="confirmed">{seat.isOwnSeat ? "Вы записаны" : "Место для коллеги"}</p>
                            <p className="seat-email">{seat.email}</p>
                          </div>
                          {seat.canCancel ? (
                            <CancelSeatButton
                              viewer={viewer}
                              eventId={seat.eventId}
                              registrationId={seat.registrationId}
                              email={seat.email}
                              refundOnCancellation={seat.refundOnCancellation}
                            />
                          ) : null}
                        </li>
                      ))}
                    </ul>
                    {seats.every((seat) => !seat.canCancel) ? <p className="participant-label">Отмена недоступна.</p> : null}
                  </li>
                );
              })}
            </ul>
          ) : null}
        </CancellationNotices>
      </main>
    </>
  );
}
