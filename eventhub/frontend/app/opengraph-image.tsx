import { readFile } from "node:fs/promises";
import { join } from "node:path";
import { ImageResponse } from "next/og";

export const alt = "EventHub — мероприятия";
export const size = { width: 1200, height: 630 };
export const contentType = "image/png";

export default async function CatalogPreview() {
  const [mark, medeo] = await Promise.all([
    readFile(join(process.cwd(), "public/icons/eventhub-mark-blue.svg")),
    readFile(join(process.cwd(), "assets/fonts/medeo/MedeoSansDisplay-Bold.ttf")),
  ]);
  const markSrc = `data:image/svg+xml;base64,${mark.toString("base64")}`;
  return new ImageResponse(
    <div style={{ display: "flex", width: "100%", height: "100%", alignItems: "center", justifyContent: "space-between", padding: 72, background: "#f7f8fa", color: "#20211f" }}>
      <div style={{ display: "flex", flexDirection: "column", gap: 28 }}>
        <div style={{ display: "flex", alignItems: "center", gap: 14, fontFamily: "Medeo Sans Display", fontSize: 30, fontWeight: 700 }}>
          <img src={markSrc} alt="" width={54} height={54} />
          EventHub
        </div>
        <span style={{ fontFamily: "Medeo Sans Display", fontSize: 64, fontWeight: 700, letterSpacing: -3 }}>Мероприятия</span>
      </div>
      <div style={{ display: "flex", alignItems: "center", justifyContent: "center", width: 370, height: 390, borderRadius: 48, background: "#eaf3ff" }}>
        <div style={{ display: "flex", flexDirection: "column", width: 234, height: 212, borderRadius: 30, background: "#20211f", overflow: "hidden", transform: "rotate(-12deg)" }}>
          <div style={{ display: "flex", height: 62, background: "#1668dc" }} />
          <div style={{ display: "flex", gap: 12, flexWrap: "wrap", padding: 29 }}>
            {Array.from({ length: 8 }, (_, index) => (
              <div key={index} style={{ display: "flex", width: 34, height: 34, borderRadius: 8, background: index === 5 ? "#1668dc" : "#4e5967" }} />
            ))}
          </div>
        </div>
      </div>
    </div>,
    {
      ...size,
      fonts: [{ name: "Medeo Sans Display", data: medeo, weight: 700 }],
    },
  );
}
