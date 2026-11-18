import { requestStaff, staffToken } from "../../../../../lib/staff";

const privateHeaders = { "Cache-Control": "private, no-store", "X-Content-Type-Options": "nosniff" };

export async function GET(_request: Request, { params }: { params: Promise<{ eventId: string }> }) {
  const [{ eventId }, token] = await Promise.all([params, staffToken()]);
  if (!token) {
    return new Response("Войдите в кабинет, чтобы скачать список.", { status: 401, headers: privateHeaders });
  }
  if (!/^[A-Za-z0-9_-]{1,100}$/.test(eventId)) {
    return new Response("Мероприятие недоступно.", { status: 404, headers: privateHeaders });
  }

  const response = await requestStaff(token, `/events/${eventId}/participants.csv`, 60000);
  if (!response?.ok) {
    const status = response && [401, 403, 404].includes(response.status) ? response.status : 502;
    return new Response(status === 502 ? "Не удалось скачать список. Попробуйте снова." : "Список участников недоступен.", {
      status,
      headers: privateHeaders,
    });
  }

  return new Response(response.body, {
    headers: {
      ...privateHeaders,
      "Content-Type": "text/csv; charset=UTF-8",
      "Content-Disposition": `attachment; filename="${eventId}-participants.csv"`,
    },
  });
}
