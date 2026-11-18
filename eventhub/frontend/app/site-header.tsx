import { myRegistrationsHref } from "../lib/participants";
import type { Viewer } from "../lib/participants";
import { Brand } from "./brand";
import { ParticipantSwitch } from "./participant-switch";

export function SiteHeader({ viewer = "guest", path, catalogQuery, onAccountPage, onStaffPage, staffSignOut }: {
  viewer?: Viewer;
  path?: string;
  catalogQuery?: string;
  onAccountPage?: boolean;
  onStaffPage?: boolean;
  staffSignOut?: () => Promise<void>;
}) {
  return (
    <header className={path ? "site-header" : "site-header site-header--no-switch"}>
      <div className="shell">
        <Brand viewer={viewer} />
        {path ? <ParticipantSwitch viewer={viewer} path={path} showLabel={false} /> : null}
        <nav className="site-header-actions" aria-label="Личный кабинет">
          <a className="account-link account-link-outline" href={myRegistrationsHref(viewer, catalogQuery)} aria-current={onAccountPage ? "page" : undefined}>Мои записи</a>
          <a className="account-link account-link-outline site-header-management" href="/staff" aria-current={onStaffPage ? "page" : undefined}>Управление мероприятиями</a>
          {staffSignOut ? (
            <form action={staffSignOut}>
              <button className="account-link account-link-outline" type="submit">Выйти</button>
            </form>
          ) : null}
        </nav>
      </div>
    </header>
  );
}
