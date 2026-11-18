const covers = new Map([
  ["demo-paid-one-seat", "/images/paid-design-workshop.webp"],
  ["demo-interface-lab-kazan", "/images/interface-lab-kazan.webp"],
  ["demo-product-data-ekaterinburg", "/images/product-data-ekaterinburg.webp"],
  ["demo-design-systems-workshop", "/images/design-systems-workshop.webp"],
  ["demo-product-discovery-kazan", "/images/product-discovery-workshop.webp"],
]);

export function eventCover(eventId: string) {
  return covers.get(eventId) ?? "/images/workshop.png";
}
