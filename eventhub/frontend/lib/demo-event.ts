import "server-only";
import { cache } from "react";

import type { Participant, Viewer } from "./participants";
export { isDemoParticipant } from "./participants";
export type { Participant, Viewer } from "./participants";

export type RegistrationSnapshot = {
  eventId: string;
  capacity: number;
  available: number;
  registered: number;
  registrationId: string | null;
  published: boolean;
  registrationPhase: "scheduled" | "open" | "started" | "unavailable";
  canCancel: boolean;
  paymentBooking?: PaymentBooking;
};

export type PaymentBooking = {
  id: string;
  status: "pending" | "expired" | "confirmed" | "cancelled" | "cancelled_no_refund" | "refund_pending" | "refunded";
  amountMinor: number;
  expiresAt: string;
  checkoutUrl: string | null;
};

export type EventContent = {
  title: string;
  description: string;
  topic: string;
  program: string;
  venue: { name: string; city: string; address: string };
  speakers: string[];
  timeZone: string;
  startsAt: string;
  registrationOpensAt: string | null;
  priceMinor?: number;
};

export type CatalogEvent = Pick<EventContent, "title" | "topic" | "startsAt" | "timeZone">
  & Pick<RegistrationSnapshot, "eventId" | "available" | "registrationPhase">
  & { city: string; venueName: string; priceMinor: number };

type SnapshotResult =
  | { snapshot: RegistrationSnapshot; content: EventContent; error?: never }
  | { snapshot?: never; content?: never; error: "missing" | "unavailable" | "unpublished" };

export function isDemoEnabled() {
  return process.env.EVENTHUB_DEMO_MODE === "1";
}

export function requestRegistration(
  participant: Participant,
  endpoint: string,
  method: "GET" | "POST" | "DELETE",
  eventId: string,
  body?: { emails: string[] },
) {
  return requestApi(participant, `/api/events/${encodeURIComponent(eventId)}/registrations${endpoint}`, method, body);
}

function requestApi(viewer: Viewer, path: string, method: "GET" | "POST" | "DELETE" = "GET", body?: { emails: string[] }) {
  if (!isDemoEnabled() || !process.env.EVENTHUB_API_URL) {
    throw new Error("The local registration demo is unavailable.");
  }

  const url = new URL(path, process.env.EVENTHUB_API_URL);

  const headers = new Headers();
  if (viewer !== "guest") headers.set("Authorization", `Bearer local-demo-${viewer}`);
  if (body) headers.set("Content-Type", "application/json");

  return fetch(url, {
    method,
    cache: "no-store",
    headers,
    body: body ? JSON.stringify(body) : undefined,
    signal: AbortSignal.timeout(5000),
  });
}

export const readRegistration = cache(async (participant: Viewer, eventId: string): Promise<SnapshotResult> => {
  try {
    const response = await requestApi(participant, `/api/events/${encodeURIComponent(eventId)}`);

    if (response.ok) {
      const { content, ...snapshot } = (await response.json()) as RegistrationSnapshot & {
        content?: EventContent;
      };
      return content ? { snapshot, content } : { error: "missing" };
    }
    if (response.status === 404) {
      return { error: "missing" };
    }
    if (response.status === 410) {
      return { error: "unpublished" };
    }
  } catch {
    return { error: "unavailable" };
  }

  return { error: "unavailable" };
});

export type MyRegistration = {
  registrationId: string;
  applicationId: string;
  email: string;
  isOwnSeat: boolean;
  canCancel: boolean;
  refundOnCancellation: boolean | null;
  eventId: string;
  published: boolean;
  content: EventContent | null;
};

export async function readMyRegistrations(participant: Participant): Promise<MyRegistration[] | null> {
  try {
    const response = await requestApi(participant, "/api/me/registrations");
    if (!response.ok) return null;
    const payload = await response.json() as { registrations: MyRegistration[] };
    return payload.registrations;
  } catch {
    return null;
  }
}

export async function readCatalog(): Promise<CatalogEvent[] | null> {
  try {
    const response = await requestApi("guest", "/api/events");
    if (!response.ok) return null;
    const payload = await response.json() as { events: CatalogEvent[] };
    return payload.events;
  } catch {
    return null;
  }
}
