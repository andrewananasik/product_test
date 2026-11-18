import "server-only";
import { cookies } from "next/headers";

export const staffCookie = "eventhub-staff";

export type StaffSession = {
  id: string;
  role: "organizer" | "admin";
};

export type StaffEvent = {
  eventId: string;
  title: string;
  startsAt: string | null;
  timeZone: string | null;
  published: boolean;
  capacity: number;
  registered: number;
  overCapacityBy: number;
};

export type StaffRoster = {
  event: StaffEvent;
  participants: { email: string; registeredAt: string }[];
  page: number;
  pageCount: number;
};

export async function staffToken() {
  return (await cookies()).get(staffCookie)?.value;
}

export async function requestStaff(token: string, path: string, timeout = 5000) {
  if (!process.env.EVENTHUB_API_URL) return null;

  try {
    return await fetch(new URL(`/api/staff${path}`, process.env.EVENTHUB_API_URL), {
      headers: { Authorization: `Bearer ${token}` },
      cache: "no-store",
      redirect: "error",
      signal: AbortSignal.timeout(timeout),
    });
  } catch {
    return null;
  }
}

export function staffEventPath(eventId: string) {
  return `/staff/events/${encodeURIComponent(eventId)}`;
}
