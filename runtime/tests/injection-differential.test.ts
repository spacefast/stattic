// Compare closed-cutover serving with the promoted engine from its published
// runtime-engine.zip (SPACEFAST_DIFF_BASELINE_RUNTIME) and the engine built
// from the PR base (SPACEFAST_DIFF_MAIN_RUNTIME). Both variables point to an
// unpacked runtime directory. The test needs at least one baseline artifact.
import { afterAll, beforeAll, expect, test } from "bun:test";
import { generateKeyPairSync, randomUUID } from "node:crypto";
import path from "node:path";

import { RUNTIME_TRACKER_SCRIPT_PATH } from "../../packages/common/src/utils/runtime-paths.ts";
import {
  deploy,
  get,
  publicAccessConfig,
  putRoute,
  redeemHandoff,
  sha256,
  signEd25519Jwt,
  startRuntime,
  type Runtime,
  visitorIssuer,
} from "./harness.ts";

const BASELINE = process.env.SPACEFAST_DIFF_BASELINE_RUNTIME;
const MAIN_BASELINE = process.env.SPACEFAST_DIFF_MAIN_RUNTIME;
const available = Boolean(BASELINE || MAIN_BASELINE);

const SPACE = "spc_injection_differential";
const HOST = "differential.test";
const VERSION_HOST = "differential--version.test";
const SDK_PATH = "/__spacefast/sdk.js";
const baked = '<script async src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>';
const engineTag = '<script defer src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>';
const ERROR_PAGE = "<html><head><title>Missing</title></head><body>Custom 404</body></html>";

// Authored markup that carries every Spacefast marker the engine reads, on the
// elements it reads them from and on ones it does not.
const PAGES = {
  "index.html": `<!doctype html><html><head><meta charset="utf-8"><title>Home</title></head><body><h1>Home</h1>${baked}</body></html>\n`,
  "generated-meta.html":
    '<html><head><meta name="description" content="Mine" data-spacefast-generated-meta="v1"><meta property="og:title" content="Mine" data-spacefast-generated-meta="v1"><link rel="icon" href="/icon.png" data-spacefast-generated-meta="v1"></head><body>Generated marker</body></html>',
  "auto-image.html":
    '<html><head><meta data-spacefast-auto-image="og:image" property="og:image" content="https://example.test/card.png"><meta name="twitter:card" content="summary" data-spacefast-auto-image="twitter:card"><link rel="stylesheet" href="/site.css" data-spacefast-auto-image="og:image"></head><body>Auto image</body></html>',
  "authored-image.html":
    '<html><head><meta property="og:image" content="/share.png"><link rel="image_src" href="/share.png"></head><body>Authored image</body></html>',
  "no-head-image.html": "<html><head><title>No image</title></head><body>No image</body></html>",
  "sdk-marker.html":
    '<html><head><!-- <script data-spacefast-sdk="v1"></script> --><title>Marker</title></head><div data-spacefast-sdk="v1">Marker</div></html>',
  "fragment.html": "<main>Fragment</main>\n",
  "site.css": "body{color:red}\n",
};

type Serving = {
  inject?: { bodyEnd: string[] };
  platform_meta: boolean;
  platform_injection?: false;
};
type Sdk = {
  revision: string;
  injection?: boolean;
  config: Partial<typeof fullConfig>;
  body?: string | null;
};

// The sdk section main's control plane sends for a Space with something for
// sdk.js to do: a tag body, the tracker, the Space bar and Comments.
const fullConfig = {
  cast_api_base: "https://cast.example.test",
  cast_ws_url: null,
  cast_resource_key: "resource-differential",
  comments: {
    live: true,
    preview: true,
    live_url: `https://${HOST}/`,
    ui: "default",
    theme: null,
    css: null,
    features: { picker: true, drawing: true, capture: true, attachments: true, notices: true },
  },
  tracker: {
    src: RUNTIME_TRACKER_SCRIPT_PATH,
    endpoint: "https://beacon.example.test",
    key: "pk_differential",
  },
  bar: {
    frame_url: "https://bar.example.test/frame",
    dashboard_url: null,
    public_spaces: true,
    white_label: false,
    brand_name: null,
    brand_logo: null,
  },
};
const tagBody = "window.__differentialTags=(window.__differentialTags||0)+1;";
type Variant = {
  name: string;
  /** The version's serving config as finalize writes it. */
  serving: Serving;
  /** The route's sdk section. */
  sdk: Sdk | undefined;
  access: "public" | "private";
};

const VARIANTS: Variant[] = [];
for (const access of ["public", "private"] as const) {
  for (const sdk of [
    { name: "switch-on", value: { revision: "sdk-on", config: {} } },
    { name: "switch-off", value: { revision: "sdk-off", injection: false, config: {} } },
    {
      name: "full",
      value: { revision: "sdk-full", injection: true, config: fullConfig, body: tagBody },
    },
    {
      name: "full-off",
      value: { revision: "sdk-full-off", injection: false, config: fullConfig, body: tagBody },
    },
    { name: "no-sdk", value: undefined },
  ] satisfies { name: string; value: Sdk | undefined }[]) {
    for (const serving of [
      { name: "baked", value: { inject: { bodyEnd: [baked] }, platform_meta: true } },
      { name: "file-off", value: { platform_injection: false, platform_meta: true } },
      { name: "meta-off", value: { inject: { bodyEnd: [baked] }, platform_meta: false } },
    ] satisfies { name: string; value: Serving }[]) {
      VARIANTS.push({
        name: `${access}-${sdk.name}-${serving.name}`,
        serving: serving.value,
        sdk: sdk.value,
        access,
      });
    }
  }
}

const visitor = generateKeyPairSync("ed25519");
const issuer = visitorIssuer(visitor.publicKey);
const memberId = "mem_differential";
const accessUrl = "https://access.spacefast.test/acquire/differential";

function privateAccessConfig() {
  return {
    mode: "website",
    projection_generation: 1,
    visitor_issuer: "spacefast-api",
    visitor_jwks: {
      keys: [{ kty: "OKP", crv: "Ed25519", kid: issuer.kid, alg: issuer.alg, x: issuer.publicKey }],
    },
    authorization: {
      generation: 1,
      sessionVersion: 0,
      fence: "none",
      acquireUrl: accessUrl,
      accessPage: {
        displayName: null,
        accountUrl: null,
        connections: [],
        exchange: {
          passwordUrl: `${accessUrl}/password`,
          tokenUrl: `${accessUrl}/token`,
          requestUrl: `${accessUrl}/request`,
          credential: "test-differential-exchange-credential-0123456789",
        },
      },
      spaceClaimed: true,
      grants: [
        {
          id: "grt_differential_member",
          generation: 1,
          audience: { kind: "external", issuer: "spacefast-membership", subject: memberId },
          resources: { include: ["/**"], exclude: [] },
          capabilities: ["page.view"],
          constraints: {},
          target: { kind: "live" },
          source: { kind: "system", reference: "test:differential-member" },
        },
      ],
    },
  };
}

async function memberCookie(rt: Runtime) {
  const now = Math.floor(Date.now() / 1000);
  const authority = `member:${memberId}`;
  const handoff = await redeemHandoff(
    rt,
    HOST,
    signEd25519Jwt(visitor.privateKey, issuer.kid, {
      purpose: "handoff",
      sub: authority,
      authorities: [authority],
      iss: "spacefast-api",
      aud: SPACE,
      spaceId: SPACE,
      host: HOST,
      generation: 1,
      sid: sha256(randomUUID()),
      iat: now,
      nbf: now,
      exp: now + 300,
      jti: randomUUID(),
    }),
    "/sdk-marker",
  );
  expect(handoff.status).toBe(303);
  const cookie = handoff.headers.get("set-cookie")?.split(";")[0];
  if (!cookie) throw new Error("visitor handoff did not set a session cookie");
  return cookie;
}

async function readResponse(response: Response) {
  return {
    status: response.status,
    body: await response.text(),
    contentType: response.headers.get("content-type"),
    cacheControl: response.headers.get("cache-control"),
    edgeCache: response.headers.get("a8c-edge-cache"),
    etag: response.headers.get("etag"),
    vary: response.headers.get("vary"),
    robots: response.headers.get("x-robots-tag"),
    version: response.headers.get("x-spacefast-version"),
  };
}

async function serveCorpus(rt: Runtime) {
  const out: Record<string, Awaited<ReturnType<typeof readResponse>>> = {};
  for (const [index, variant] of VARIANTS.entries()) {
    const versionId = `ver_differential_${index}`;
    const checkVersionAnd404 = variant.name === "public-full-baked";
    // oxlint-disable-next-line eslint/no-await-in-loop -- one version at a time on one runtime
    await deploy(rt, {
      spaceId: SPACE,
      versionId,
      files: checkVersionAnd404 ? { ...PAGES, "404.html": ERROR_PAGE } : PAGES,
      serving: {
        config: {
          index: false,
          listing: false,
          viewer: false,
          fallback: checkVersionAnd404 ? { path: "404.html", status: 404 } : null,
          ...variant.serving,
        },
      },
    });
    const access =
      variant.access === "public"
        ? publicAccessConfig(
            { mode: "website" },
            checkVersionAnd404 ? "live_and_all_versions" : "live",
          )
        : privateAccessConfig();
    // oxlint-disable-next-line eslint/no-await-in-loop -- one version at a time on one runtime
    await putRoute(rt, SPACE, "production", {
      version_id: versionId,
      config: { ...access, ...(variant.sdk && { sdk: variant.sdk }) },
      production_hostnames: [HOST],
      noindex_production_hostnames: [],
      version_hostnames: checkVersionAnd404
        ? [{ hostname: VERSION_HOST, version_id: versionId }]
        : [],
    });
    const paths = [
      ...Object.keys(PAGES).map((page) => `/${page.replace(/\.html$/, "").replace(/^index$/, "")}`),
      SDK_PATH,
    ];
    for (const requestPath of paths) {
      // oxlint-disable-next-line eslint/no-await-in-loop -- requests in order
      out[`${variant.name} ${requestPath}`] = await readResponse(await get(rt, HOST, requestPath));
    }
    if (checkVersionAnd404) {
      // oxlint-disable-next-line eslint/no-await-in-loop -- before replacing this route
      out["public-full-baked version preview"] = await readResponse(
        await get(rt, VERSION_HOST, "/sdk-marker"),
      );
      // oxlint-disable-next-line eslint/no-await-in-loop -- before replacing this route
      out[`public-full-baked Tags preview ${SDK_PATH}`] = await readResponse(
        await get(rt, HOST, `${SDK_PATH}?preview=preview-differential`),
      );
      // oxlint-disable-next-line eslint/no-await-in-loop -- before replacing this route
      out["public-full-baked custom 404"] = await readResponse(await get(rt, HOST, "/missing"));
    }
    if (variant.name === "private-full-baked") {
      // oxlint-disable-next-line eslint/no-await-in-loop -- before replacing this route
      const cookie = await memberCookie(rt);
      // oxlint-disable-next-line eslint/no-await-in-loop -- before replacing this route
      out["private-full-baked signed in"] = await readResponse(
        await get(rt, HOST, "/sdk-marker", { headers: { cookie } }),
      );
    }
  }
  return out;
}

let head: Runtime | undefined;
let promoted: Runtime | undefined;
let main: Runtime | undefined;

beforeAll(async () => {
  if (!available) return;
  head = await startRuntime();
  if (BASELINE) promoted = await startRuntime({ releaseDirectory: BASELINE });
  if (MAIN_BASELINE) main = await startRuntime({ releaseDirectory: MAIN_BASELINE });
}, 120000);

afterAll(() => {
  head?.stop();
  promoted?.stop();
  main?.stop();
});

type ServedResponse = Awaited<ReturnType<typeof readResponse>>;

function withoutStaticSdk(response: ServedResponse, asset: string, key: string) {
  expect(response.body, key).toStartWith(`${asset}\nwindow.Spacefast.boot(`);
  expect(response.etag, key).toBe(`"runtime:${sha256(response.body)}"`);
  return { ...response, body: response.body.slice(asset.length), etag: null };
}

async function comparePromoted(
  candidate: Awaited<ReturnType<typeof serveCorpus>>,
  baseline: Awaited<ReturnType<typeof serveCorpus>>,
  headRuntime: Runtime,
  promotedRuntime: Runtime,
) {
  const sdkAsset = (rt: Runtime) =>
    Bun.file(path.join(rt.engineRoot, "runtime/space-client/sdk.js")).text();
  const [headSdk, promotedSdk] = await Promise.all([
    sdkAsset(headRuntime),
    sdkAsset(promotedRuntime),
  ]);
  expect(Object.keys(candidate)).toEqual(Object.keys(baseline));
  for (const [key, previous] of Object.entries(baseline)) {
    const current = candidate[key];
    if (!current) throw new Error(`missing response for ${key}`);
    // The bundled SDK can ship independently between revisions. Verify each
    // served bundle and its validator, then compare the Space's boot bytes.
    if (key.endsWith(SDK_PATH) && current.body !== previous.body) {
      const releasedSdk = withoutStaticSdk(previous, promotedSdk, key);
      expect(withoutStaticSdk(current, headSdk, key), key).toEqual({
        ...releasedSdk,
        // Main removed the anonymous bar mark in #6248.
        body: releasedSdk.body.replace(
          '"public":{"marker":"spacefast_returning_dev="},"mark":{"links":[]}',
          '"public":{"marker":"spacefast_returning_dev="}',
        ),
      });
    } else {
      expect(current, key).toEqual(previous);
    }
  }
}

test.if(available)(
  "closed-cutover responses match the baseline runtime engines",
  async () => {
    if (!head) throw new Error("head runtime did not start");
    const [candidate, promotedResponses, mainResponses] = await Promise.all([
      serveCorpus(head),
      promoted && serveCorpus(promoted),
      main && serveCorpus(main),
    ]);
    if (mainResponses) {
      expect(Object.keys(candidate)).toEqual(Object.keys(mainResponses));
      for (const [key, previous] of Object.entries(mainResponses)) {
        expect(candidate[key], key).toEqual(previous);
      }
    }
    if (promoted && promotedResponses) {
      await comparePromoted(mainResponses ?? candidate, promotedResponses, main ?? head, promoted);
    }
    const live = candidate["public-full-baked /sdk-marker"];
    expect(live?.status).toBe(200);
    expect(live?.body).toContain(`<head>${engineTag}`);
    expect(live?.cacheControl).toContain("public");
    expect(live?.etag).toMatch(/^"[a-f0-9]+"$/);

    expect(candidate["private-full-baked /sdk-marker"]?.status).toBe(403);
    const signedIn = candidate["private-full-baked signed in"];
    expect(signedIn?.status).toBe(200);
    expect(signedIn?.body).toContain(`<head>${engineTag}`);
    expect(signedIn?.cacheControl).toStartWith("private");
    expect(signedIn?.edgeCache).toBe("no-cache");
    expect(signedIn?.vary).toContain("Cookie");

    const versionPreview = candidate["public-full-baked version preview"];
    expect(versionPreview?.status).toBe(200);
    expect(versionPreview?.body).toContain(`<head>${engineTag}`);
    expect(versionPreview?.robots).toBe("noindex, nofollow");
    expect(versionPreview?.version).toBe(live?.version);

    const customError = candidate["public-full-baked custom 404"];
    expect(customError?.status).toBe(404);
    expect(customError?.body).toContain("<body>Custom 404");
    expect(customError?.contentType).toContain("text/html");

    const sdkJs = candidate[`public-full-baked ${SDK_PATH}`];
    expect(sdkJs?.status).toBe(200);
    expect(sdkJs?.body).toContain(tagBody);
    expect(sdkJs?.body).toContain("bar.example.test");

    const tagsPreview = candidate[`public-full-baked Tags preview ${SDK_PATH}`];
    expect(tagsPreview?.status).toBe(200);
    expect(tagsPreview?.cacheControl).toBe("private, no-store");
    expect(tagsPreview?.body).toContain("preview-differential");
    expect(tagsPreview?.body).not.toContain(tagBody);
  },
  600000,
);
