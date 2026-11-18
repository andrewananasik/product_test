import Image from "next/image";
import { catalogHref } from "../lib/participants";
import type { Viewer } from "../lib/participants";

export function Brand({ viewer }: { viewer: Viewer }) {
  return (
    <a className="brand" href={catalogHref(viewer)}>
      <Image className="brand-mark" src="/icons/eventhub-mark-blue.svg" alt="" width={40} height={40} unoptimized />
      <span>EventHub</span>
    </a>
  );
}
