import Image from "next/image";
import { notFound } from "next/navigation";
import type { Metadata } from "next";
import { BookingPanel } from "../../booking-panel";
import { CatalogBackLink } from "../../catalog-back-link";
import { ParticleBackground } from "../../particle-background";
import { SiteHeader } from "../../site-header";
import { UnpublishedMessage } from "../../unpublished/message";
import { readCatalogReturnQuery } from "../../../lib/catalog-filters";
import { isDemoEnabled, readRegistration } from "../../../lib/demo-event";
import { eventCover } from "../../../lib/event-covers";
import { formatEventPrice } from "../../../lib/event-price";
import { selectViewer } from "../../../lib/participants";

export const dynamic = "force-dynamic";

type EventPageProps = {
  searchParams: Promise<{ participant?: string | string[]; catalog?: string | string[] }>;
  params: Promise<{ eventId: string }>;
};

export async function generateMetadata({ searchParams, params }: EventPageProps): Promise<Metadata> {
  if (!isDemoEnabled()) {
    return {};
  }
  const { participant } = await searchParams;
  const { eventId } = await params;
  const { content } = await readRegistration(selectViewer(participant), eventId);

  return content ? { title: content.title, description: content.description } : {};
}

export default async function EventPage({ searchParams, params }: EventPageProps) {
  if (!isDemoEnabled()) {
    notFound();
  }

  const { participant: queryParticipant, catalog } = await searchParams;
  const participant = selectViewer(queryParticipant);
  const { eventId } = await params;
  const catalogQuery = readCatalogReturnQuery(catalog);
  const eventPath = `/events/${encodeURIComponent(eventId)}${catalogQuery ? `?${new URLSearchParams({ catalog: catalogQuery })}` : ""}`;
  const { snapshot, content, error } = await readRegistration(participant, eventId);
  if (error === "unpublished") return <UnpublishedMessage viewer={participant} eventId={eventId} />;
  if (error === "missing") notFound();
  const priceMinor = content?.priceMinor ?? 0;
  const eventDateFormat = content
    ? new Intl.DateTimeFormat("ru-RU", {
        day: "numeric",
        month: "long",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
        timeZone: content.timeZone,
        timeZoneName: "short",
      })
    : null;
  const startsAt = content ? eventDateFormat?.format(new Date(content.startsAt)) : null;
  const opensAtLabel = snapshot?.registrationPhase === "scheduled" && content?.registrationOpensAt
    ? eventDateFormat?.format(new Date(content.registrationOpensAt))
    : undefined;

  return (
    <>
      <ParticleBackground />
      <a className="skip-link" href="#event-title">К мероприятию</a>
      <SiteHeader viewer={participant} path={eventPath} catalogQuery={catalogQuery} />
      <CatalogBackLink viewer={participant} catalogQuery={catalogQuery} />

      <main className="shell event-layout">
        <div className="event-content">
          {content ? (
            <div className="event-photo relative">
              <Image
                src={eventCover(eventId)}
                alt=""
                fill
                preload
                sizes="(max-width: 799px) 100vw, (max-width: 1279px) 57vw, 680px"
              />
            </div>
          ) : null}
          <section className="event-intro" aria-labelledby="event-title">
            <header className="event-heading">
              {content?.topic ? <p className="eyebrow"><span>Тема:</span> {content.topic}</p> : null}
              <h1 id="event-title">{content?.title ?? "Мероприятие недоступно"}</h1>
            </header>
            {snapshot && !snapshot.published ? (
              <p className="publication-notice">Мероприятие снято с публикации. {snapshot.registrationId ? "Ваша запись сохранена." : "Места в вашей заявке сохранены."}</p>
            ) : null}
            {content?.description ? <p className="event-description">{content.description}</p> : null}
            {content ? (
              <dl className="event-details">
                <div>
                  <dt>Стоимость</dt>
                  <dd className="event-detail-price">{formatEventPrice(priceMinor)}</dd>
                </div>
                <div>
                  <dt>Начало</dt>
                  <dd><time dateTime={content.startsAt}>{startsAt}</time></dd>
                </div>
                <div>
                  <dt>Площадка</dt>
                  <dd>{[content.venue.city, content.venue.name, content.venue.address].filter(Boolean).join(", ")}</dd>
                </div>
                {content.speakers.length > 0 ? (
                  <div>
                    <dt>{content.speakers.length === 1 ? "Спикер" : "Спикеры"}</dt>
                    <dd>{content.speakers.join(", ")}</dd>
                  </div>
                ) : null}
              </dl>
            ) : null}
          </section>

          {content?.program ? (
            <section className="event-program" aria-labelledby="program-title">
              <h2 id="program-title">Программа</h2>
              <ul className="program-list">
                {content.program.split("\n").filter((line) => line.trim()).map((line, index) => (
                  <li key={index}>{line}</li>
                ))}
              </ul>
            </section>
          ) : null}
        </div>

        <BookingPanel key={`${eventId}:${participant}`} eventId={eventId} participant={participant} snapshot={snapshot} error={error} opensAtLabel={opensAtLabel} priceMinor={priceMinor} />
      </main>
    </>
  );
}
