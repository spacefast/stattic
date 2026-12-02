import { Link, type PageProps } from "spacepress/app";
import { displayPrice } from "../../shop";


export const metadata = { title: "Kitchen supplies" };

export default async function Supplies({ db }: PageProps) {
  const supplies = await db.supplies.list({ limit: 20 });
  return (
    <>
      <h1>Kitchen supplies</h1>
      {supplies.map((supply) => (
        <article>
          <h2><Link href={`/supplies/${supply.slug}`}>{supply.name}</Link></h2>
          {supply.shortDescription && <p>{supply.shortDescription}</p>}
          {supply.purchasable && <a href={`/cart/?add-to-cart=${supply.id}`}>Add to cart · USD {displayPrice(supply.price)}</a>}
        </article>
      ))}
      <Link href="/cart">View cart</Link>
    </>
  );
}
