const rubles = new Intl.NumberFormat("ru-RU", {
  style: "currency",
  currency: "RUB",
  minimumFractionDigits: 0,
});

export function formatEventPrice(priceMinor: number) {
  return priceMinor > 0 ? rubles.format(priceMinor / 100) : "Бесплатно";
}
