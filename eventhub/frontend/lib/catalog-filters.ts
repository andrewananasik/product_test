import type { CatalogEvent } from "./demo-event";

export type CatalogQuery = Record<string, string | string[] | undefined>;

export const catalogSearchLimit = 120;

function text(value: CatalogQuery[string], limit: number) {
  return typeof value === "string" ? value.trim().slice(0, limit) : "";
}

function date(value: CatalogQuery[string]) {
  if (typeof value !== "string" || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return "";
  const parsed = new Date(`${value}T00:00:00Z`);
  return !Number.isNaN(parsed.getTime()) && parsed.toISOString().slice(0, 10) === value ? value : "";
}

export function readCatalogFilters(query: CatalogQuery) {
  return {
    q: text(query.q, catalogSearchLimit),
    city: text(query.city, 200),
    topic: text(query.topic, 200),
    from: date(query.from),
    to: date(query.to),
    available: query.available === "1",
  };
}

export type CatalogFilters = ReturnType<typeof readCatalogFilters>;

export function catalogFilterParams(filters: CatalogFilters) {
  const params = new URLSearchParams();
  for (const field of ["q", "city", "topic", "from", "to"] as const) {
    if (filters[field]) params.set(field, filters[field]);
  }
  if (filters.available) params.set("available", "1");
  return params.toString();
}

export function readCatalogReturnQuery(value: CatalogQuery[string]) {
  if (typeof value !== "string") return "";
  return catalogFilterParams(readCatalogFilters(Object.fromEntries(new URLSearchParams(value))));
}

function searchWords(value: string) {
  return value.normalize("NFC").toLocaleLowerCase("ru-RU").replaceAll("ё", "е")
    .match(/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/gu) ?? [];
}

export function filterCatalog(events: CatalogEvent[], filters: CatalogFilters) {
  const terms = searchWords(filters.q);

  return events.filter((event) => {
    if (filters.city && filters.city !== event.city) return false;
    if (filters.topic && filters.topic !== event.topic) return false;
    if (filters.available && (event.registrationPhase !== "open" || event.available < 1)) return false;

    // Bitrix sends the start time with the venue's UTC offset.
    const localDate = event.startsAt.slice(0, 10);
    if ((filters.from && localDate < filters.from) || (filters.to && localDate > filters.to)) return false;
    if (terms.length === 0) return filters.q === "";

    const words = searchWords([event.title, event.topic, event.city, event.venueName].join(" "));
    return terms.every((term) => words.some((word) => word.startsWith(term)));
  });
}
