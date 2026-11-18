import Image from "next/image";
import { MaterialIcon } from "./material-icon";
import { notFound } from "next/navigation";
import type { Metadata } from "next";
import { CatalogFilterForm } from "./catalog-filter-form";
import { ParticleBackground } from "./particle-background";
import { SiteHeader } from "./site-header";
import { catalogFilterParams, filterCatalog, readCatalogFilters } from "../lib/catalog-filters";
import type { CatalogQuery } from "../lib/catalog-filters";
import { isDemoEnabled, readCatalog } from "../lib/demo-event";
import type { CatalogEvent } from "../lib/demo-event";
import { eventCover } from "../lib/event-covers";
import { formatEventPrice } from "../lib/event-price";
import { catalogHref, eventHref, selectViewer } from "../lib/participants";
import type { Viewer } from "../lib/participants";

export const dynamic = "force-dynamic";

type CatalogPageProps = { searchParams: Promise<CatalogQuery> };

export async function generateMetadata({ searchParams }: CatalogPageProps): Promise<Metadata> {
  const filters = readCatalogFilters(await searchParams);
  const params = catalogFilterParams(filters);
  const title = params ? "Подборка мероприятий" : "Мероприятия";
  const conditions = [
    filters.q && `«${filters.q}»`, filters.city, filters.topic,
    filters.from && `с ${filters.from.split("-").reverse().join(".")}`,
    filters.to && `по ${filters.to.split("-").reverse().join(".")}`,
    filters.available && "со свободными местами",
  ].filter(Boolean);
  const description = conditions.length > 0
    ? `Мероприятия EventHub · ${conditions.join(" · ")}`.slice(0, 190)
    : "Актуальные мероприятия EventHub и запись на них.";
  const href = params ? `/?${params}` : "/";

  return {
    title,
    description,
    alternates: { canonical: href },
    openGraph: { title: `${title} — EventHub`, description, url: href, siteName: "EventHub", locale: "ru_RU", type: "website" },
  };
}

const seatCount = new Intl.PluralRules("ru-RU");

function availabilityLabel(event: CatalogEvent) {
  switch (event.registrationPhase) {
    case "scheduled": return "Запись ещё не открылась";
    case "started": return "Запись закрыта";
    case "unavailable": return "Запись недоступна";
  }
  if (event.available === 0) return "Нет свободных мест";
  const form = seatCount.select(event.available);
  return `${event.available} ${form === "one" ? "свободное место" : form === "few" ? "свободных места" : "свободных мест"}`;
}

function EventRow({ event, viewer, catalogQuery }: { event: CatalogEvent; viewer: Viewer; catalogQuery: string }) {
  const startsAt = new Date(event.startsAt);
  const date = new Intl.DateTimeFormat("ru-RU", {
    day: "numeric", month: "short", year: "numeric", timeZone: event.timeZone,
  }).format(startsAt);
  const time = new Intl.DateTimeFormat("ru-RU", {
    hour: "2-digit", minute: "2-digit", timeZone: event.timeZone,
  }).format(startsAt);
  const location = [event.city, event.venueName].filter(Boolean).join(", ");
  return (
    <li>
      <a className="catalog-event" href={eventHref(event.eventId, viewer, catalogQuery)}>
        <time className="catalog-event-date" dateTime={event.startsAt}>
          <span>{date}</span>
          <strong>{time}</strong>
        </time>
        <div className="catalog-event-overview">
          <span className="catalog-event-photo">
            {/* Wide covers need enough pixels to fill the 4:3 thumbnail vertically. */}
            <Image src={eventCover(event.eventId)} alt="" fill sizes="(min-width: 640px) 224px, 128px" />
          </span>
          <div className="catalog-event-main">
            <h2>{event.title}</h2>
            {location ? <p>{location}</p> : null}
          </div>
        </div>
        <div className="catalog-event-booking">
          <strong>{formatEventPrice(event.priceMinor)}</strong>
          <span>{availabilityLabel(event)}</span>
        </div>
        <span className="catalog-event-arrow" aria-hidden="true">
          <MaterialIcon name="arrow_forward" size={18} />
        </span>
      </a>
    </li>
  );
}

function filterOptions(events: CatalogEvent[], field: "city" | "topic", selected: string) {
  return Array.from(new Set([...events.map((event) => event[field]), selected].filter(Boolean)))
    .sort((first, second) => first.localeCompare(second, "ru"));
}

export default async function CatalogPage({ searchParams }: CatalogPageProps) {
  if (!isDemoEnabled()) notFound();
  const [query, events] = await Promise.all([searchParams, readCatalog()]);
  const viewer = selectViewer(query.participant);
  const filters = readCatalogFilters(query);
  const params = catalogFilterParams(filters);
  const catalogPath = catalogHref("guest", params);
  const retryHref = catalogHref(viewer, params);
  const dateError = Boolean(filters.from && filters.to && filters.from > filters.to);
  const matching = events && !dateError ? filterCatalog(events, filters) : [];
  const resetFilters = <a className="account-link account-link-outline" href={catalogHref(viewer)}>Сбросить фильтры</a>;

  return (
    <>
      <ParticleBackground />
      <a className="skip-link" href="#catalog-title">К списку мероприятий</a>
      <SiteHeader viewer={viewer} path={catalogPath} catalogQuery={params} />
      <main className="shell catalog-layout">
        <h1 id="catalog-title">Мероприятия</h1>
        <CatalogFilterForm
          key={params}
          cities={filterOptions(events ?? [], "city", filters.city)}
          topics={filterOptions(events ?? [], "topic", filters.topic)}
          filters={filters}
          viewer={viewer}
          dateError={dateError}
        />
        {events === null ? (
          <p role="alert">Не удалось загрузить мероприятия. <a className="account-link" href={retryHref}>Попробовать снова</a></p>
        ) : !dateError ? (
          <div className="catalog-results">
            {params && matching.length > 0 ? (
              <div className="catalog-results-summary">
                <p>Найдено: {matching.length}</p>
                {resetFilters}
              </div>
            ) : null}
            {matching.length > 0 ? (
              <ul className="catalog-events">
                {matching.map((event) => <EventRow key={event.eventId} event={event} viewer={viewer} catalogQuery={params} />)}
              </ul>
            ) : params ? (
              <div className="catalog-empty">
                <p>По этим условиям ничего не найдено. Попробуй изменить фильтры.</p>
                {resetFilters}
              </div>
            ) : <p>Пока нет опубликованных мероприятий.</p>}
          </div>
        ) : null}
      </main>
    </>
  );
}
