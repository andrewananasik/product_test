import { MaterialIcon } from "./material-icon";
import { catalogHref } from "../lib/participants";
import type { Viewer } from "../lib/participants";

export function CatalogBackLink({ viewer, catalogQuery }: { viewer: Viewer; catalogQuery: string }) {
  return (
    <nav className="shell catalog-back-navigation" aria-label="Навигация по мероприятиям">
      <a className="account-link catalog-back-link" href={catalogHref(viewer, catalogQuery)}>
        <MaterialIcon name="arrow_back" size={16} /> К мероприятиям
      </a>
    </nav>
  );
}
