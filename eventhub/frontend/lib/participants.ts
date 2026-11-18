export type Participant = "alice" | "bob";
export type Viewer = Participant | "guest";

export function isDemoParticipant(value: unknown): value is Participant {
  return value === "alice" || value === "bob";
}

export function selectViewer(value: unknown): Viewer {
  return isDemoParticipant(value) ? value : "guest";
}

export function demoEmail(participant: Participant) {
  return `demo-${participant}@eventhub.test`;
}

export function eventHref(eventId: string, viewer: Viewer, catalogQuery = "") {
  const params = new URLSearchParams({ participant: viewer });
  if (catalogQuery) params.set("catalog", catalogQuery);
  return `/events/${encodeURIComponent(eventId)}?${params}`;
}

export function catalogHref(viewer: Viewer, catalogQuery = "") {
  const params = new URLSearchParams(catalogQuery);
  if (viewer !== "guest") params.set("participant", viewer);
  return params.size ? `/?${params}` : "/";
}

export function myRegistrationsHref(viewer?: Viewer, catalogQuery = "") {
  const params = new URLSearchParams();
  if (viewer) params.set("participant", viewer);
  if (catalogQuery) params.set("catalog", catalogQuery);
  return params.size ? `/my-registrations?${params}` : "/my-registrations";
}
