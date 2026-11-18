"use server";

import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import { requestStaff, staffCookie } from "../../lib/staff";

function sessionOptions() {
  const publicUrl = new URL(process.env.EVENTHUB_PUBLIC_URL ?? "http://localhost:3000");
  return {
    path: "/staff",
    httpOnly: true,
    sameSite: "lax" as const,
    secure: publicUrl.protocol === "https:" || !["localhost", "127.0.0.1", "[::1]"].includes(publicUrl.hostname),
  };
}

export async function signInStaff(form: FormData) {
  const token = form.get("token");
  if (typeof token !== "string" || !/^[A-Za-z0-9_-]{16,128}$/.test(token)) {
    redirect("/staff?error=access");
  }

  const response = await requestStaff(token, "/session");
  if (!response || response.status >= 500) redirect("/staff?error=unavailable");
  if (!response.ok) redirect("/staff?error=access");

  (await cookies()).set(staffCookie, token, { ...sessionOptions(), maxAge: 8 * 60 * 60 });
  redirect("/staff");
}

export async function signOutStaff() {
  (await cookies()).set(staffCookie, "", { ...sessionOptions(), maxAge: 0 });
  redirect("/staff");
}
