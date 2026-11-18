import type { Metadata } from "next";
import type { ReactNode } from "react";
import localFont from "next/font/local";
import "./globals.css";

const medeo = localFont({
  src: "../assets/fonts/medeo/MedeoSansVariable.woff2",
  weight: "100 900",
  display: "swap",
  variable: "--font-medeo",
});

export const metadata: Metadata = {
  metadataBase: new URL(process.env.EVENTHUB_PUBLIC_URL ?? "http://localhost:3000"),
  title: { default: "EventHub", template: "%s — EventHub" },
  icons: { icon: { url: "/icons/eventhub-mark-blue.svg", type: "image/svg+xml", sizes: "any" } },
};

export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="ru" className={medeo.variable}>
      <body>{children}</body>
    </html>
  );
}
