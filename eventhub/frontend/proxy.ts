import { NextResponse } from "next/server";
import type { NextRequest } from "next/server";
import { selectViewer } from "./lib/participants";

// The API enforces access. This check sets the document status before React streams HTML.
export async function proxy(request: NextRequest) {
  if (process.env.EVENTHUB_DEMO_MODE !== "1" || !process.env.EVENTHUB_API_URL
    || (request.method !== "GET" && request.method !== "HEAD")) {
    return NextResponse.next();
  }
  const values = request.nextUrl.searchParams.getAll("participant");
  const viewer = selectViewer(values.length === 1 ? values[0] : undefined);
  const eventId = request.nextUrl.pathname.split("/")[2];
  try {
    const result = await fetch(new URL(`/api/events/${encodeURIComponent(eventId)}`, process.env.EVENTHUB_API_URL), {
      cache: "no-store",
      headers: viewer === "guest" ? {} : { Authorization: `Bearer local-demo-${viewer}` },
      signal: AbortSignal.timeout(5000),
    });
    if (result.status === 410) {
      const destination = new URL("/unpublished", request.url);
      destination.searchParams.set("participant", viewer);
      destination.searchParams.set("eventId", eventId);
      return NextResponse.rewrite(destination, {
        status: 410,
        headers: { "Cache-Control": "private, no-store", "X-Robots-Tag": "noindex" },
      });
    }
  } catch {
    // The page renders its retryable service error; an outage must not look like unpublishing.
  }
  return NextResponse.next();
}

export const config = { matcher: ["/events/:eventId"] };
