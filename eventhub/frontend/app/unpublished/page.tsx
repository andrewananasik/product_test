import { notFound } from "next/navigation";
import { isDemoEnabled } from "../../lib/demo-event";
import { selectViewer } from "../../lib/participants";
import { UnpublishedMessage } from "./message";

export const dynamic = "force-dynamic";
export const metadata = { title: "Мероприятие снято с публикации", robots: { index: false, follow: false } };

export default async function UnpublishedPage({ searchParams }: {
  searchParams: Promise<{ participant?: string | string[]; eventId?: string | string[] }>;
}) {
  if (!isDemoEnabled()) notFound();
  const query = await searchParams;
  const eventId = typeof query.eventId === "string" ? query.eventId : "demo-one-seat";
  return <UnpublishedMessage viewer={selectViewer(query.participant)} eventId={eventId} />;
}
