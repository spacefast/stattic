import { order, product, productCategory, productTag, store } from "spacepress/commerce";
import { formatMinorUnits, parseMinorUnits } from "spacepress/server";

const usd = { scale: 2, decimalSeparator: ".", groupSeparator: "," };

export function displayPrice(price: string | null) {
  if (!price) return "";
  // Display unusual WooCommerce prices verbatim. Up to 13 whole digits fit safely in cents.
  if (!/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/.test(price)) return price;
  return formatMinorUnits(parseMinorUnits(price, usd), usd);
}

export const shop = store({
  currency: "USD", country: "US", sellTo: ["US"], payments: ["cod"],
  shipping: [{ name: "United States", countries: ["US"], methods: [{ type: "localPickup", title: "Kitchen pickup" }] }],
});
export const supplies = product({ label: "Kitchen supplies", sync: "content/supplies/*.md" });
export const supplyCategories = productCategory();
export const supplyTags = productTag();
export const orders = order();
