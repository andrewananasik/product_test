import { MaterialIcon } from "../material-icon";
import { eventHref } from "../../lib/participants";
import type { Viewer } from "../../lib/participants";
import { ParticipantSwitch } from "../participant-switch";
import { Brand } from "../brand";

export function UnpublishedMessage({ viewer, eventId }: { viewer: Viewer; eventId: string }) {
  return (
    <main className="shell account-layout">
      <header className="account-header">
        <Brand viewer={viewer} />
        <ParticipantSwitch viewer={viewer} path={`/events/${encodeURIComponent(eventId)}`} />
      </header>
      <a className="account-link account-link-outline" href={`/my-registrations?participant=${viewer}`}>
        <MaterialIcon name="arrow_back" /> Мои записи
      </a>
      <h1>Мероприятие снято с публикации</h1>
      <p>Публичная страница закрыта. Если вы уже записаны, откройте мероприятие из «Моих записей».</p>
      <a className="account-link account-link-outline" href={eventHref(eventId, viewer)}>Проверить публикацию снова</a>
    </main>
  );
}
