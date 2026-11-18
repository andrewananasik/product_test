import { MaterialIcon } from "../../../material-icon";
import type { Metadata } from "next";
import { notFound, redirect } from "next/navigation";
import { requestStaff, staffEventPath, staffToken } from "../../../../lib/staff";
import type { StaffRoster } from "../../../../lib/staff";
import { SiteHeader } from "../../../site-header";
import { signOutStaff } from "../../actions";
import { CapacityWarning, StaffEventDate, StaffUnavailable } from "../../staff-ui";

export const metadata: Metadata = { title: "Участники мероприятия", robots: { index: false, follow: false } };

const registrationDate = new Intl.DateTimeFormat("ru-RU", {
  dateStyle: "medium",
  timeStyle: "short",
  timeZone: "Europe/Moscow",
});

export default async function StaffEventPage({ params, searchParams }: {
  params: Promise<{ eventId: string }>;
  searchParams: Promise<{ page?: string | string[] }>;
}) {
  const [{ eventId }, query, token] = await Promise.all([params, searchParams, staffToken()]);
  if (!token) redirect("/staff");
  if (!/^[A-Za-z0-9_-]{1,100}$/.test(eventId)) notFound();

  const page = typeof query.page === "string" && /^[1-9]\d{0,8}$/.test(query.page) ? query.page : "1";
  const path = staffEventPath(eventId);
  const response = await requestStaff(token, `/events/${eventId}/participants?page=${page}`);
  if (response?.status === 401 || response?.status === 403) redirect("/staff");
  if (response?.status === 404) notFound();

  const data = response?.ok ? await response.json() as StaffRoster : null;

  return (
    <>
      <SiteHeader staffSignOut={signOutStaff} />
      <main className="shell account-layout staff-layout">
        <nav aria-label="Навигация кабинета">
          <a className="account-link catalog-back-link" href="/staff"><MaterialIcon name="arrow_back" /> К мероприятиям</a>
        </nav>
        {data ? (
          <>
            <div className="staff-heading">
              <h1>{data.event.title}</h1>
              <StaffEventDate event={data.event} />
              {!data.event.published ? <p>Снято с публикации</p> : null}
            </div>
            <CapacityWarning event={data.event} />
            <section className="registration-card staff-roster" aria-labelledby="staff-roster-title">
              <div className="staff-event-row">
                <div className="staff-heading">
                  <h2 id="staff-roster-title">Участники</h2>
                  <p>Подтверждено {data.event.registered.toLocaleString("ru-RU")} из {data.event.capacity.toLocaleString("ru-RU")} мест</p>
                </div>
                <a className="account-link account-link-outline staff-primary" href={`${path}/export`}>Скачать CSV</a>
              </div>
              {data.participants.length ? (
                <table className="staff-table" aria-labelledby="staff-roster-title">
                  <thead><tr><th scope="col">Email</th><th scope="col">Дата записи, МСК</th></tr></thead>
                  <tbody>
                    {data.participants.map((participant) => (
                      <tr key={participant.email}>
                        <td>{participant.email}</td>
                        <td><time dateTime={participant.registeredAt}>{registrationDate.format(new Date(participant.registeredAt))}</time></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              ) : <p>Подтверждённых записей пока нет.</p>}
              {data.pageCount > 1 ? (
                <nav className="staff-pagination" aria-label="Страницы списка участников">
                  <span>Страница {data.page} из {data.pageCount}</span>
                  {data.page > 1 ? <a className="account-link account-link-outline" href={`${path}?page=${data.page - 1}`}>Назад</a> : null}
                  {data.page < data.pageCount ? <a className="account-link account-link-outline" href={`${path}?page=${data.page + 1}`}>Далее</a> : null}
                </nav>
              ) : null}
            </section>
          </>
        ) : <StaffUnavailable retryHref={`${path}?page=${page}`} />}
      </main>
    </>
  );
}
