import { bytes } from "spacepress/server";
import type { RouteRequest, RouteResponse } from "spacepress/app";

export const access = "editor";

// Exchange small UTF-8 recipe cards with tools using gzip or raw DEFLATE.
// The envelope is JSON so it can travel through a text-only route.
export function POST(request: RouteRequest): RouteResponse {
  const format = request.query.get("format") ?? "gzip";
  if (format !== "gzip" && format !== "deflate") return { status: 400, body: "Expected gzip or deflate." };
  if (request.body.length > 65536) return { status: 413, body: "Recipe card is too large." };

  const mode = request.query.get("mode") ?? "pack";
  if (mode !== "pack" && mode !== "unpack") return { status: 400, body: "Expected pack or unpack." };
  if (mode === "unpack") {
    try {
      const data = JSON.parse(request.body) as number[];
      if (!Array.isArray(data) || !data.every((n: number) => Number.isInteger(n) && n >= 0 && n <= 255)) {
        return { status: 400, body: "Expected a JSON array of bytes." };
      }
      const packed = new Uint8Array(data);
      const plain = format === "gzip" ? bytes.gunzipSync(packed) : bytes.inflateSync(packed);
      if (plain.byteLength > 8192) return { status: 413, body: "Recipe card exceeds 8 KiB." };
      return { body: String(new TextDecoder().decode(plain)) };
    } catch {
      return { status: 400, body: "Invalid recipe archive." };
    }
  }

  const plain = new TextEncoder().encode(request.body);
  if (plain.byteLength > 8192) return { status: 413, body: "Recipe card exceeds 8 KiB." };
  const packed = format === "gzip" ? bytes.gzipSync(plain) : bytes.deflateSync(plain);
  return {
    headers: { "Content-Type": "application/json", "X-Recipe-Checksum": String(bytes.xxHash32(request.body)) },
    body: JSON.stringify(Array.from(packed)),
  };
}
