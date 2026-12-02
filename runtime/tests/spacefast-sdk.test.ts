import { afterAll, expect, test } from "bun:test";
import { createHash, createHmac, generateKeyPairSync, randomUUID } from "node:crypto";
import { existsSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from "node:fs";
import os from "node:os";
import path from "node:path";

import { Window, type ShadowRoot } from "happy-dom";
import { z } from "zod";

import {
  remixButtonScript,
  referralChipScript,
} from "../../apps/control-plane/src/tags/platform-tags.ts";
import { canonicalPagePath, commentRoomKey } from "../../packages/collab-sdk/src/core.ts";
import { SPACEFAST_MARK_PATH } from "../../packages/common/src/brand-assets.ts";
import { collabManifestSchema } from "../../packages/common/src/contracts/collab-manifest.ts";
import {
  sellRuntimeCheckoutRequestSchema,
  type SellRuntimeCheckoutRequest,
  sellRuntimeProductRequestSchema,
  sellPublicProductSchema,
} from "../../packages/common/src/contracts/sell.ts";
import { spaceAccessSessionResponseSchema } from "../../packages/common/src/contracts/space-client.ts";
import {
  RUNTIME_COLLAB_MANIFEST_PATH,
  RUNTIME_COLLAB_THEME_PATH,
  RUNTIME_NOTICES_TICKET_PATH,
  RUNTIME_SELL_CHECKOUT_PATH,
  RUNTIME_SELL_PRODUCT_PATH,
  RUNTIME_SELL_CLIENT_PATH,
  RUNTIME_CONSENT_SCRIPT_PATH,
  RUNTIME_STATS_SESSION_PATH,
  RUNTIME_TRACKER_SCRIPT_PATH,
} from "../../packages/common/src/utils/runtime-paths.ts";
import {
  deploy,
  errorCode,
  get,
  runtimeHttpPath,
  prependHostRoutes,
  redeemHandoff,
  problemDocument,
  publicAccessConfig,
  putRoute,
  signEd25519Jwt,
  spaceOverlay,
  spaceRoot,
  startRuntime,
  storagePath,
  type Runtime,
  visitorIssuer,
} from "./harness.ts";
import type { RouteInjectionPlan } from "./route-injection-plan.ts";

const SITE = "sdk.site.test";

const TENANT_MARKER = "TENANT SDK IMPOSTOR";
const TENANT_JS = `window.__hijacked=${JSON.stringify(TENANT_MARKER)};\n`;

const LOCAL_COMMENTS = {
  live: true,
  preview: true,
  live_url: "https://live.example.test/",
  ui: "default",
  theme: {
    accent: "#4f46e5",
    background: "#101014",
    font: '"Inter", sans-serif',
    name: "Local SDK",
    logo: "https://cdn.example.test/logo.svg",
    hideBranding: false,
  },
  css: ":host,:root{--sf-collab-accent:#4f46e5}\n",
  features: { picker: true, drawing: true, capture: false, attachments: true, notices: true },
};

const RECORDED_SESSION_PREFIX = "sfv2_";
const STATELESS_SESSION_PREFIX = "sfa1_";

function sessionPayload(cookie: string): Record<string, unknown> {
  const value = cookie.split("=", 2)[1] ?? "";
  const prefix = [RECORDED_SESSION_PREFIX, STATELESS_SESSION_PREFIX].find((candidate) =>
    value.startsWith(candidate),
  );
  if (prefix === undefined) {
    throw new Error(`not a Spacefast session cookie: ${cookie}`);
  }
  const encoded = value.slice(prefix.length).split(".")[0] ?? "";
  return JSON.parse(Buffer.from(encoded, "base64url").toString("utf8")) as Record<string, unknown>;
}

type FakeElement = {
  async: boolean;
  dataset: Record<string, string>;
  href: string;
  id: string;
  innerHTML: string;
  onerror?: () => void;
  rel: string;
  remove: () => void;
  src: string;
  style: { cssText: string };
  tagName: string;
  type: string;
};

type FakeWindow = {
  Spacefast?: { collabLoader?: unknown };
  __localTagLoaded?: boolean;
};

function runSdk(
  source: string,
  options: {
    host?: string;
    pathname?: string;
    storedPlacement?: string;
    background?: [number, number, number];
    cookie?: string;
    cookieThrows?: boolean;
    secondTagCookie?: string;
  } = {},
) {
  let cookie = options.cookie;
  const head: FakeElement[] = [];
  const body: FakeElement[] = [];
  const events: string[] = [];
  const host = options.host ?? "local-sdk.site.test";
  const fakeWindow: FakeWindow & {
    dispatchEvent: (event: { type: string }) => boolean;
    CustomEvent: typeof CustomEvent;
  } = {
    dispatchEvent: (event) => {
      events.push(event.type);
      return true;
    },
    CustomEvent,
  };
  const background = options.background && `rgb(${options.background.join(", ")})`;
  const fakeDocument = {
    get cookie(): string {
      // A sandboxed frame throws on reading document.cookie.
      if (cookie === undefined && options.cookieThrows) throw new Error("SecurityError");
      return cookie ?? "";
    },
    body: {
      appendChild: (node: FakeElement) => {
        body.push(node);
      },
    },
    documentElement: {},
    createElement: (tagName: string) => {
      if (tagName === "canvas") {
        let color: [number, number, number] = [255, 255, 255];
        return {
          getContext: () => ({
            fillStyle: "",
            fillRect() {
              if (options.background && this.fillStyle === background) color = options.background;
            },
            getImageData: () => ({ data: color }),
          }),
        };
      }
      const element: FakeElement = {
        async: false,
        dataset: {},
        href: "",
        id: "",
        innerHTML: "",
        rel: "",
        src: "",
        style: { cssText: "" },
        tagName,
        type: "",
        remove: () => {
          const at = body.indexOf(element);
          if (at !== -1) body.splice(at, 1);
        },
      };
      return element;
    },
    getElementById: (id: string) => body.find((node) => node.id === id) ?? null,
    head: {
      appendChild: (node: FakeElement) => {
        head.push(node);
      },
    },
  };
  const run = Function(
    "window",
    "document",
    "location",
    "localStorage",
    "innerWidth",
    "innerHeight",
    "getComputedStyle",
    source,
  );
  const runOnce = () =>
    run(
      fakeWindow,
      fakeDocument,
      { host, origin: `https://${host}`, pathname: options.pathname ?? "/" },
      { getItem: () => options.storedPlacement ?? null },
      1_000,
      900,
      (element: typeof fakeDocument.body) => ({
        backgroundColor:
          element === fakeDocument.body && background ? background : "rgba(0, 0, 0, 0)",
      }),
    );
  runOnce();
  if (options.secondTagCookie !== undefined) {
    cookie = options.secondTagCookie;
    runOnce();
  }
  return { head, body, events, window: fakeWindow };
}

const bootConfigSchema = z
  .object({
    reload: z.object({ preview: z.string().optional(), review: z.boolean().optional() }).optional(),
    users: z.boolean().optional(),
    tracker: z
      .object({ src: z.string(), site: z.string(), endpoint: z.string() })
      .loose()
      .optional(),
    collab: z
      .object({ theme: z.string(), config: z.string(), module: z.string().optional() })
      .optional(),
    bar: z
      .object({
        frame: z.string(),
        dashboard: z.string().nullable().optional(),
        module: z.string(),
        whiteLabel: z.boolean().optional(),
        brandName: z.string().optional(),
        brandLogo: z.string().optional(),
        public: z.object({ marker: z.string() }).optional(),
      })
      .strict()
      .optional(),
    scripts: z.array(z.object({ src: z.string() }).loose()).optional(),
    runtime: z.object({ live: z.boolean(), brand: z.string() }).optional(),
  })
  .strict();
function bootConfig(body: string) {
  const call = body.match(/\nwindow\.Spacefast\.boot\((\{.*?\})(?:,function\(\)\{|\);)/s);
  return call ? bootConfigSchema.parse(JSON.parse(call[1] ?? "{}")) : null;
}

const consentPayloadSchema = z
  .object({
    src: z.string(),
    site: z.string(),
    endpoint: z.string(),
    wait: z.literal(true).optional(),
    banner: z.enum(["gdpr", "gdpr_notice", "everyone", "never"]),
    private: z.boolean(),
    privacy: z.literal("/__spacefast/privacy"),
  })
  .strict();
// The tracker's settings now ride in the consent script's payload, which sdk.js
// loads in the tracker's place.
function consentPayload(config: ReturnType<typeof bootConfig>) {
  const script = config?.scripts?.find(({ src }) => src === "/__spacefast/consent.js");
  if (!script) return undefined;
  const { json } = z
    .object({ json: z.object({ id: z.string(), text: z.string() }) })
    .loose()
    .parse(script);
  expect(json.id).toBe("sf-consent");
  return consentPayloadSchema.parse(JSON.parse(json.text));
}

function sessionRecords(runtime: Runtime, spaceId: string): string[] {
  const directory = path.join(spaceRoot(runtime, spaceId), "sessions");
  return existsSync(directory)
    ? readdirSync(directory).filter((file) => /^[a-f0-9]{64}\.json$/.test(file))
    : [];
}

let runtimes: Runtime[] = [];

afterAll(() => {
  for (const runtime of runtimes) runtime.stop();
});

test("same-host Spacefast SDK route boots tags without exposing a Comments surface", async () => {
  const runtime = await startRuntime({
    atomicData: { SPACEFAST_CAST_API_URL: "https://cast.example.test" },
  });
  runtimes.push(runtime);

  const accessConfig = publicAccessConfig({ mode: "website", site_title: "SDK" });
  const reviewKeys = generateKeyPairSync("ed25519");
  const reviewIssuer = visitorIssuer(reviewKeys.publicKey);
  accessConfig.visitor_issuer = "spacefast-api";
  accessConfig.visitor_jwks = {
    keys: [
      {
        ...reviewKeys.publicKey.export({ format: "jwk" }),
        kid: reviewIssuer.kid,
        alg: "EdDSA",
        use: "sig",
      },
    ],
  };
  accessConfig.users = {
    enabled: true,
    providers: {
      google: { mode: "managed" },
      gravatar: { enabled: true },
      spacefast: { enabled: true },
    },
  };
  accessConfig.usersProviderConfig = {
    issuer: "https://api.spacefast.com/v1/auth",
    clientId: "space-test",
    googleStartUrl: "https://api.spacefast.com/v1/auth/space-users/spc_sdk/google/start",
    gravatarStartUrl: "https://api.spacefast.com/v1/auth/space-users/spc_sdk/gravatar/start",
    directGoogle: { clientId: "direct-test", clientSecret: "test-private-client-secret" },
    availability: { google: { managed: true, direct: true }, gravatar: true, spacefast: true },
    revision: "test-private-config",
  };
  accessConfig.sdk = {
    revision: "sdk-public-1",
    config: {
      cast_api_base: "https://cast.example.test",
      tracker: {
        src: RUNTIME_TRACKER_SCRIPT_PATH,
        endpoint: "https://beacon.example.test",
        key: "pk_sdk",
        consent: "wait",
      },
    },
    body: "window.__embeddedTagLoaded=true;window.__embeddedTagRuns=(window.__embeddedTagRuns||0)+1;",
  };
  await deploy(runtime, {
    spaceId: "spc_sdk",
    versionId: "ver_sdk_1",
    files: { "index.html": "<html><head><title>SDK</title></head><h1>SDK</h1></html>\n" },
    serving: {
      config: {
        inject: {
          bodyEnd: ['<script async src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>'],
        },
      },
    },
    activate: {
      route_name: "production",
      config: accessConfig,
      production_hostnames: [SITE],
      noindex_production_hostnames: [],
      version_hostnames: [{ hostname: "review-sdk.site.test", version_id: "ver_sdk_1" }],
    },
  });

  const response = await get(runtime, SITE, "/__spacefast/sdk.js", {
    headers: {
      cookie: "harmless_publisher_cookie=one",
      origin: "https://first.example.test",
    },
  });
  expect(response.status).toBe(200);
  const body = await response.text();
  const booted = bootConfig(body);
  expect(booted?.collab).toBeUndefined();
  expect(booted?.users).toBe(true);
  expect(body).not.toContain("resource_key");
  expect(body).not.toContain("cast_ws_url");
  expect(body).not.toContain("comments/ticket");
  const appended: Array<{
    async: boolean;
    dataset: Record<string, string>;
    src: string;
    type?: string;
  }> = [];
  const fakeWindow: Record<string, unknown> = {};
  const fakeDocument = {
    createElement: () => ({ async: false, dataset: {}, src: "", type: "" }),
    head: {
      appendChild: (script: (typeof appended)[number]) => appended.push(script),
    },
  };
  Function("window", "document", body)(fakeWindow, fakeDocument);
  const authConfig = await get(runtime, SITE, "/__zero/config");
  expect(authConfig.status).toBe(200);
  expect((await authConfig.json()).auth.signOutMethod).toBe("POST");
  const assigned: string[] = [];
  const browser = {
    href: "https://sdk.site.test/app",
    origin: "https://sdk.site.test",
    assign: (url: string) => assigned.push(url),
  };
  Function(
    "window",
    "document",
    "location",
    body +
      ";window.Spacefast.users.signInWithGoogle();window.Spacefast.users.signInWithGravatar();window.Spacefast.users.signInWithSpacefast();",
  )(fakeWindow, fakeDocument, browser);
  expect(fakeWindow.__embeddedTagRuns).toBe(1);
  expect(assigned.map((url) => new URL(url).searchParams.get("provider"))).toEqual([
    "google",
    "gravatar",
    "spacefast",
  ]);
  expect(assigned.every((url) => new URL(url).origin === browser.origin)).toBe(true);
  expect(JSON.stringify(fakeWindow.Spacefast)).not.toContain("test-private-client-secret");
  // sdk.js starts the consent script, with the tracker's settings beside it;
  // the consent script injects t.js once it knows the visitor's consent.
  expect(appended).toEqual([
    {
      async: false,
      dataset: {},
      id: "sf-consent",
      src: "",
      textContent: JSON.stringify({
        src: RUNTIME_TRACKER_SCRIPT_PATH,
        site: "pk_sdk",
        endpoint: "https://beacon.example.test",
        wait: true,
        banner: "gdpr",
        private: false,
        privacy: "/__spacefast/privacy",
      }),
      type: "application/json",
    },
    {
      async: true,
      dataset: {},
      src: "/__spacefast/consent.js",
      type: "",
    },
  ]);
  expect(fakeWindow.__embeddedTagLoaded).toBe(true);
  expect(response.headers.get("content-type")).toContain("application/javascript");
  expect(response.headers.get("access-control-allow-origin")).toBe("*");
  expect(response.headers.get("cross-origin-resource-policy")).toBe("cross-origin");
  expect(response.headers.get("timing-allow-origin")).toBe("*");
  expect(response.headers.get("etag")).toContain("runtime:");
  expect(response.headers.get("cache-control")).toBe(
    "public, max-age=0, s-maxage=600, must-revalidate",
  );
  expect(response.headers.get("x-spacefast-sdk-revision")).toContain("runtime:");
  expect(response.headers.get("vary")).toBeNull();

  const versioned = await get(runtime, SITE, "/__spacefast/sdk.js?v=engine-rev-abc", {
    headers: { origin: "https://third.example.test" },
  });
  expect(versioned.status).toBe(200);
  expect(await versioned.text()).toBe(body);
  expect(versioned.headers.get("cache-control")).toBe(
    "public, max-age=0, s-maxage=600, must-revalidate",
  );
  expect(versioned.headers.get("access-control-allow-origin")).toBe("*");

  const versionedPreview = await get(
    runtime,
    SITE,
    "/__spacefast/sdk.js?v=engine-rev-abc&preview=preview-token",
  );
  expect(versionedPreview.status).toBe(200);
  expect(versionedPreview.headers.get("cache-control")).toBe("private, no-store");

  const otherOrigin = await get(runtime, SITE, "/__spacefast/sdk.js", {
    headers: { origin: "https://second.example.test" },
  });
  expect(otherOrigin.status).toBe(200);
  expect(await otherOrigin.text()).toBe(body);
  expect(otherOrigin.headers.get("access-control-allow-origin")).toBe("*");
  expect(otherOrigin.headers.get("x-spacefast-sdk-revision")).toBe(
    response.headers.get("x-spacefast-sdk-revision"),
  );
  expect(otherOrigin.headers.get("vary")).toBeNull();

  const preview = await get(runtime, SITE, "/__spacefast/sdk.js?preview=preview-token", {
    headers: {
      "if-none-match": response.headers.get("etag") ?? "",
    },
  });
  expect(preview.status).toBe(200);
  expect(preview.headers.get("cache-control")).toBe("private, no-store");
  const previewSdk = await preview.text();
  expect(consentPayload(bootConfig(previewSdk))).toBeUndefined();
  // The consent script is the committed bundle, served like sdk.js.
  const consentScript = await get(runtime, SITE, "/__spacefast/consent.js");
  expect(consentScript.status).toBe(200);
  expect(consentScript.headers.get("content-type")).toBe("application/javascript; charset=utf-8");
  expect(await consentScript.text()).toBe(
    await Bun.file(path.join(import.meta.dir, "../engine/runtime/space-client/consent.js")).text(),
  );
  const whitespaceWindow = { location: { search: "?spacefast_tag_preview=%20" } };
  Function("window", "document", body)(whitespaceWindow, fakeDocument);
  expect(Object.hasOwn(whitespaceWindow, "__embeddedTagRuns")).toBe(true);
  const draftWindow = { location: { search: "?spacefast_tag_preview=preview-token" } };
  const draftScripts: Array<{ src: string }> = [];
  const draftDocument = {
    createElement: () => ({ src: "", dataset: {} }),
    head: { appendChild: (script: { src: string }) => draftScripts.push(script) },
  };
  Function("window", "document", body)(draftWindow, draftDocument);
  Function("window", "document", body)(draftWindow, draftDocument);
  expect(Object.hasOwn(draftWindow, "__embeddedTagRuns")).toBe(false);
  expect(draftScripts.map((script) => script.src)).toEqual([
    "/__spacefast/sdk.js?preview=preview-token",
  ]);
  Function("window", "document", previewSdk)(draftWindow, draftDocument);
  expect(Object.hasOwn(draftWindow, "__embeddedTagRuns")).toBe(false);
  expect(draftScripts.filter((script) => script.src.includes("/tags/sdk.js")).length).toBe(1);
  for (const url of [
    `${RUNTIME_COLLAB_MANIFEST_PATH}?preview=preview-token`,
    RUNTIME_COLLAB_MANIFEST_PATH,
  ]) {
    const manifest = await get(runtime, SITE, url);
    expect(manifest.status, url).toBe(200);
    // SAFETY: collabManifestSchema is asserted against a full manifest above;
    // this lane only reads back the one field the surface verdict writes.
    const parsed = (await manifest.json()) as { environment: string };
    expect(parsed.environment, url).toBe("production");
  }

  const genericPreview = await get(runtime, SITE, "/__spacefast/sdk.js", {
    headers: { referer: `https://${SITE}/docs?preview=true` },
  });
  expect(genericPreview.status).toBe(200);

  const genericPreviewPage = await get(runtime, SITE, "/?preview=true");
  expect(genericPreviewPage.status).toBe(200);
  expect(genericPreviewPage.headers.get("set-cookie") ?? "").not.toContain("spacefast_tag_preview");

  const previewPage = await get(runtime, SITE, "/?spacefast_tag_preview=preview-token");
  expect(previewPage.status).toBe(200);
  expect(previewPage.headers.get("cache-control")).toBe(
    "public, max-age=0, s-maxage=600, must-revalidate",
  );
  expect(previewPage.headers.get("cdn-cache-control")).toBeNull();
  expect(previewPage.headers.get("surrogate-control")).toBeNull();
  expect(previewPage.headers.get("set-cookie") ?? "").not.toContain("spacefast_tag_preview");
  const previewBody = await previewPage.text();
  expect(previewBody).toContain(
    '<head><script defer src="/__spacefast/sdk.js?preview=preview-token" data-spacefast-sdk="v1"></script>',
  );
  expect(previewBody.match(/data-spacefast-sdk/g)?.length).toBe(1);
  expect(previewPage.headers.get("content-length")).toBe(String(Buffer.byteLength(previewBody)));
  const livePage = await get(runtime, SITE, "/");
  expect(await livePage.text()).not.toContain("preview=");
  expect(previewPage.headers.get("etag")).not.toBe(livePage.headers.get("etag"));

  const previewHead = await get(runtime, SITE, "/?spacefast_tag_preview=preview-token", {
    method: "HEAD",
  });
  expect(previewHead.status).toBe(200);
  expect(previewHead.headers.get("content-length")).toBe(previewPage.headers.get("content-length"));
  expect(await previewHead.text()).toBe("");

  const unconfigured = await get(runtime, SITE, RUNTIME_COLLAB_MANIFEST_PATH);
  expect(unconfigured.status).toBe(200);
  const unconfiguredManifest = collabManifestSchema.parse(await unconfigured.json());
  expect(unconfiguredManifest.cast).toBeNull();
  expect(unconfiguredManifest.ticketUrl).toBeNull();

  const staleIdentity = await get(runtime, SITE, "/__spacefast/sdk.js", {
    headers: {
      cookie: `spacefast_session_dev=${RECORDED_SESSION_PREFIX}${"d".repeat(64)}`,
      referer: `https://${SITE}/`,
      "sec-fetch-dest": "script",
    },
  });
  expect(staleIdentity.status).toBe(200);
  expect(staleIdentity.headers.getSetCookie()).toEqual([
    "spacefast_session_dev=; Path=/; Max-Age=0; HttpOnly; SameSite=Lax",
  ]);
  expect(staleIdentity.headers.get("cache-control")).toBe("private, no-store");
  expect(staleIdentity.headers.get("access-control-allow-origin")).toBeNull();

  const reviewId = randomUUID();
  const review = {
    id: reviewId,
    versionId: "ver_sdk_1",
    parentOrigin: "https://review.example.test",
    ancestors: ["https://chat.example.test"],
  };
  const now = Math.floor(Date.now() / 1000);
  const reviewToken = (versionId = review.versionId) =>
    "sfv_" +
    signEd25519Jwt(reviewKeys.privateKey, reviewIssuer.kid, {
      purpose: "system-view",
      sub: "system:spc_sdk",
      capabilities: ["page.view"],
      iss: "spacefast-api",
      aud: "spc_sdk",
      spaceId: "spc_sdk",
      host: "review-sdk.site.test",
      generation: 1,
      sessionVersion: 0,
      iat: now,
      nbf: now,
      exp: now + 3600,
      embed: review.parentOrigin,
      review: { ...review, versionId },
    });
  expect((await get(runtime, "review-sdk.site.test", "/")).status).toBe(403);
  expect(
    (await get(runtime, "review-sdk.site.test", "/?__=" + reviewToken("ver_other"))).status,
  ).toBe(403);
  const handoff = await get(runtime, "review-sdk.site.test", "/?__=" + reviewToken());
  expect(handoff.status).toBe(302);
  const reviewCookie =
    handoff.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("spacefast_system_view_dev="))
      ?.split(";")[0] ?? "";
  expect(reviewCookie.length).toBeGreaterThan(0);
  const reviewedPage = await get(runtime, "review-sdk.site.test", "/", {
    headers: { cookie: reviewCookie },
  });
  expect(reviewedPage.status).toBe(200);
  expect(reviewedPage.headers.get("content-security-policy")).toContain(review.parentOrigin);
  expect(reviewedPage.headers.get("content-security-policy")).toContain(
    "https://chat.example.test",
  );
  const reviewedSdk = await get(runtime, "review-sdk.site.test", "/__spacefast/sdk.js?v=cached", {
    headers: { cookie: reviewCookie },
  });
  expect(reviewedSdk.status).toBe(200);
  expect(reviewedSdk.headers.get("cache-control")).toBe("private, no-store");
  const reviewNodes: Array<{ id?: string; type?: string; src?: string; textContent?: string }> = [];
  const reviewWindow = {};
  const reviewDocument = {
    createElement: () => ({}),
    head: { appendChild: (node: (typeof reviewNodes)[number]) => reviewNodes.push(node) },
  };
  const reviewedBody = await reviewedSdk.text();
  Function("window", "document", reviewedBody)(reviewWindow, reviewDocument);
  Function("window", "document", reviewedBody)(reviewWindow, reviewDocument);
  expect(reviewNodes.map((node) => node.src).filter(Boolean)).toEqual([
    "https://cast.example.test/sdk/v1/review.js",
  ]);
  expect(
    JSON.parse(reviewNodes.find((node) => node.id === "sf-visual-review")?.textContent ?? "null"),
  ).toEqual({ ...review, spaceId: "spc_sdk" });
});

test("sdk.js draws platform buttons on the live surface only", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const host = "remix.site.test";
  const versionHost = "remix--v1.site.test";
  const remixUrl =
    "https://my.spacefast.com/new?git=https%3A%2F%2Fgit.spacefast.com%2Fstudio%2Fremix";
  const referralUrl = "https://spacefast.com/?sf_ref=studio";
  const routeBody = (remix: string | null) => {
    const config = publicAccessConfig(
      { mode: "website", site_title: "Remix" },
      "live_and_all_versions",
    );
    config.sdk = {
      revision: `sdk-remix-${remix ?? "none"}`,
      config: {},
      body: remixButtonScript(remix) + referralChipScript(remix === remixUrl ? referralUrl : remix),
    };
    return {
      version_id: "ver_remix_1",
      config,
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [{ hostname: versionHost, version_id: "ver_remix_1" }],
    };
  };
  await deploy(runtime, {
    spaceId: "spc_remix",
    versionId: "ver_remix_1",
    files: { "index.html": "<h1>Remix me</h1>\n" },
    activate: { route_name: "production", ...routeBody(remixUrl) },
  });
  const windows: Window[] = [];
  const draw = (body: string, framed = false) => {
    const view = new Window({ url: `https://${host}/` });
    windows.push(view);
    const shadows: ShadowRoot[] = [];
    const attachShadow = view.HTMLElement.prototype.attachShadow;
    view.HTMLElement.prototype.attachShadow = function (options) {
      const shadow = attachShadow.call(this, options);
      shadows.push(shadow);
      return shadow;
    };
    Object.defineProperty(view, "top", { value: framed ? {} : view });
    view.eval(body);
    view.eval(body);
    return { view, shadow: shadows[0], referralShadow: shadows[1] };
  };
  try {
    const live = await get(runtime, host, "/__spacefast/sdk.js?v=saved-revision");
    expect(live.status).toBe(200);
    const liveBody = await live.text();
    const { view, shadow, referralShadow } = draw(liveBody);
    expect(view.document.querySelectorAll("#sf-remix")).toHaveLength(1);
    expect(view.document.getElementById("sf-remix")?.style.left).toBe("16px");
    expect(shadow?.querySelector("a")?.href).toBe(remixUrl);
    expect(shadow?.querySelector("a")?.getAttribute("aria-label")).toBe(
      "Remix this space on Spacefast",
    );
    expect(shadow?.querySelector("a")?.target).toBe("_blank");
    expect(shadow?.querySelector("path")?.getAttribute("d")).toBe(SPACEFAST_MARK_PATH);
    expect(shadow?.textContent).toContain("Remix this space");
    expect(view.document.querySelectorAll("#sf-referral")).toHaveLength(1);
    expect(view.document.getElementById("sf-referral")?.style.right).toBe("16px");
    expect(referralShadow?.querySelector("a")?.href).toBe(referralUrl);
    expect(referralShadow?.querySelector("a")?.textContent).toContain("Made with Spacefast");
    expect(draw(liveBody, true).view.document.getElementById("sf-referral")).toBeNull();
    expect(draw(liveBody, true).view.document.getElementById("sf-remix")).toBeNull();
    for (const response of [
      await get(runtime, versionHost, "/__spacefast/sdk.js"),
      await get(runtime, host, "/__spacefast/sdk.js?preview=preview-token"),
      await get(runtime, host, "/__spacefast/sdk.js?review=review-token"),
    ]) {
      expect(response.status).toBe(200);
      const drawn = draw(await response.text());
      expect(drawn.view.document.getElementById("sf-remix")).toBeNull();
      expect(drawn.view.document.getElementById("sf-referral")).toBeNull();
    }
    for (const refused of ["javascript:alert(1)", "http://my.spacefast.com/new", null]) {
      await putRoute(runtime, "spc_remix", "production", routeBody(refused));
      const response = await get(runtime, host, "/__spacefast/sdk.js?v=saved-revision", {
        headers: { "if-none-match": live.headers.get("etag") ?? "" },
      });
      expect(response.status).toBe(200);
      expect(response.headers.get("etag")).not.toBe(live.headers.get("etag"));
      expect(response.headers.get("cache-control")).toBe(
        "public, max-age=0, s-maxage=600, must-revalidate",
      );
      const drawn = draw(await response.text());
      expect(drawn.view.document.getElementById("sf-remix")).toBeNull();
      expect(drawn.view.document.getElementById("sf-referral")).toBeNull();
    }
  } finally {
    await Promise.all(windows.map((view) => view.happyDOM.close()));
  }
});

test("t.js is Beacon's tracker from a copy the box fills once, and never an error", async () => {
  const TRACKER = "window.__beaconTracker=true;\n";
  const NEXT_TRACKER = "window.__beaconTracker=2;\n";
  let release = TRACKER;
  // Beacon's edge answers no-cache when it served its copy stale.
  let edgeStale = false;
  const upstream: Array<{ url: string; cookie: string | null }> = [];
  const beacon = Bun.serve({
    port: 0,
    fetch(request) {
      const url = new URL(request.url);
      upstream.push({ url: url.pathname + url.search, cookie: request.headers.get("cookie") });
      return new Response(release, {
        headers: {
          "content-type": "text/javascript",
          "cache-control": edgeStale ? "no-cache" : "public, max-age=300",
        },
      });
    },
  });
  const endpoint = `http://127.0.0.1:${beacon.port}`;
  const nowhere = Bun.serve({ port: 0, fetch: () => new Response(null) });
  const unreachable = `http://127.0.0.1:${nowhere.port}`;
  await nowhere.stop(true);
  const errorLog = path.join(os.tmpdir(), `sdk-tracker-${randomUUID()}.log`);
  try {
    const runtime = await startRuntime({ phpIni: { error_log: errorLog } });
    runtimes.push(runtime);
    const host = "tracker.site.test";
    const routeBody = (tracker: Record<string, string> | null) => {
      const config = publicAccessConfig({ mode: "website", site_title: "Tracker" });
      config.sdk = { revision: "sdk-tracker-1", config: { tracker } };
      return {
        version_id: "ver_tracker_1",
        config,
        production_hostnames: [host],
        noindex_production_hostnames: [],
        version_hostnames: [],
      };
    };
    const tracked = { src: RUNTIME_TRACKER_SCRIPT_PATH, endpoint, key: "pk_tracker" };
    await deploy(runtime, {
      spaceId: "spc_tracker",
      versionId: "ver_tracker_1",
      files: { "index.html": "<h1>Tracked</h1>\n" },
      activate: { route_name: "production", ...routeBody(tracked) },
    });
    const tracker = (query = "") => get(runtime, host, `${RUNTIME_TRACKER_SCRIPT_PATH}${query}`);
    const expectEmpty = async (response: Response) => {
      expect(response.status).toBe(200);
      const body = await response.text();
      expect(body).not.toContain("__beaconTracker");
      expect(() => Function(body)).not.toThrow();
      expect(response.headers.get("cache-control")).toBe("public, max-age=60");
      expect(response.headers.get("a8c-edge-cache")).toBe("cache");
      return body;
    };

    const served = await get(runtime, host, RUNTIME_TRACKER_SCRIPT_PATH, {
      headers: { cookie: "harmless_publisher_cookie=one" },
    });
    expect(served.status).toBe(200);
    expect(await served.text()).toBe(TRACKER);
    expect(served.headers.get("content-type")).toContain("application/javascript");
    expect(served.headers.get("cache-control")).toBe("public, max-age=60, s-maxage=300");
    expect(served.headers.get("a8c-edge-cache")).toBe("cache");
    expect(upstream).toEqual([{ url: "/t.js", cookie: null }]);

    expect(await (await tracker()).text()).toBe(TRACKER);
    await expectEmpty(await tracker("?cb=1"));
    await expectEmpty(await tracker("?cb=2"));
    expect(upstream).toEqual([{ url: "/t.js", cookie: null }]);

    const copyPath = path.join(
      runtime.storageRoot,
      "runtime/tracker",
      `${createHash("sha256").update(endpoint).digest("hex")}.json`,
    );
    expect(JSON.parse(readFileSync(copyPath, "utf8"))).toMatchObject({ body: TRACKER });
    const expire = (body: string) =>
      writeFileSync(copyPath, JSON.stringify({ fetched_at: 0, attempted_at: 0, body }));
    const shortSha = (body: string) => createHash("sha256").update(body).digest("hex").slice(0, 12);
    release = NEXT_TRACKER;
    expire(TRACKER);
    const refreshed = await tracker();
    expect(await refreshed.text()).toBe(NEXT_TRACKER);
    expect(refreshed.headers.get("cache-control")).toBe("public, max-age=60, s-maxage=300");
    expect(readFileSync(errorLog, "utf8")).toContain(
      `spacefast tracker copy refreshed endpoint=${endpoint}` +
        ` sha256=${shortSha(NEXT_TRACKER)} previous=${shortSha(TRACKER)}`,
    );

    edgeStale = true;
    expire(NEXT_TRACKER);
    const marked = await tracker();
    expect(await marked.text()).toBe(NEXT_TRACKER);
    expect(marked.headers.get("cache-control")).toBe("public, max-age=60");
    const asked = upstream.length;
    expect((await tracker()).headers.get("cache-control")).toBe("public, max-age=60");
    expect(upstream).toHaveLength(asked);
    edgeStale = false;
    expire(NEXT_TRACKER);
    const renewed = await tracker();
    expect(await renewed.text()).toBe(NEXT_TRACKER);
    expect(renewed.headers.get("cache-control")).toBe("public, max-age=60, s-maxage=300");
    expect(upstream).toHaveLength(asked + 1);

    expire(NEXT_TRACKER);
    await beacon.stop(true);
    const stale = await tracker();
    expect(await stale.text()).toBe(NEXT_TRACKER);
    expect(stale.headers.get("cache-control")).toBe("public, max-age=60");

    await putRoute(runtime, "spc_tracker", "production", {
      ...routeBody({ ...tracked, endpoint: unreachable }),
    });
    const empty = await expectEmpty(await tracker());

    await putRoute(runtime, "spc_tracker", "production", routeBody(null));
    expect(await expectEmpty(await tracker())).toBe(empty);
    expect(await (await get(runtime, host, "/__spacefast/sdk.js")).text()).not.toContain(
      RUNTIME_TRACKER_SCRIPT_PATH,
    );
  } finally {
    await beacon.stop(true);
    rmSync(errorLog, { force: true });
  }
});

test("an unconfigured API base leaves the SDK headless instead of guessing one", async () => {
  const runtime = await startRuntime({
    atomicData: { SPACEFAST_API_BASE_URL: "" },
  });
  runtimes.push(runtime);

  const accessConfig = publicAccessConfig({ mode: "website", site_title: "Unconfigured" });
  accessConfig.sdk = {
    revision: "sdk-unconfigured-1",
    config: { cast_api_base: "https://cast.example.test" },
    body: "window.__unconfiguredTagLoaded=true;",
  };
  await deploy(runtime, {
    spaceId: "spc_sdk_unconfigured",
    versionId: "ver_sdk_unconfigured_1",
    files: { "index.html": '<h1>Unconfigured</h1><script src="/__spacefast/sdk.js"></script>\n' },
    activate: {
      route_name: "production",
      config: accessConfig,
      production_hostnames: ["unconfigured-sdk.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  const manifestResponse = await get(
    runtime,
    "unconfigured-sdk.site.test",
    RUNTIME_COLLAB_MANIFEST_PATH,
  );
  expect(manifestResponse.status).toBe(200);
  const manifest: unknown = await manifestResponse.json();
  expect(collabManifestSchema.parse(manifest).apiBase).toBeNull();

  const response = await get(
    runtime,
    "unconfigured-sdk.site.test",
    "/__spacefast/sdk.js?preview=preview-token",
  );
  expect(response.status).toBe(200);
  const body = await response.text();
  const appended: Array<{ src: string }> = [];
  Function(
    "window",
    "document",
    body,
  )(
    { Spacefast: {} },
    {
      createElement: () => ({ async: false, dataset: {}, src: "", type: "" }),
      head: { appendChild: (script: { src: string }) => appended.push(script) },
    },
  );
  expect(appended).toHaveLength(0);
});

test("same-host Spacefast SDK route restores the in-page Comments module", async () => {
  const runtime = await startRuntime({
    atomicData: { SPACEFAST_API_BASE_URL: "https://api.example.test" },
  });
  runtimes.push(runtime);

  const accessConfig = publicAccessConfig(
    { mode: "website", site_title: "Local SDK" },
    "live_and_all_versions",
  );
  const authorization = accessConfig.authorization;
  if (typeof authorization !== "object" || authorization === null) {
    throw new Error("public access fixture is missing authorization");
  }
  const accessPage = {
    displayName: "Local SDK",
    accountUrl: "https://api.spacefast.com/v1/auth/oauth2/authorize",
    exchange: {
      passwordUrl: "https://api.spacefast.com/acquire/opaque-comments-target/password",
      tokenUrl: "https://api.spacefast.com/acquire/opaque-comments-target/token",
      emailUrl: "https://api.spacefast.com/acquire/opaque-comments-target/email",
      requestUrl: "https://api.spacefast.com/acquire/opaque-comments-target/request",
      logoutUrl: "https://api.spacefast.com/runtime/collaboration-sessions/revoke",
      commentsTicketUrl: "https://api.spacefast.com/runtime/comments/opaque-comments-target/ticket",
      credential: "runtime-comments-credential-0000000000000000000000000000",
    },
  };
  Object.assign(authorization, {
    acquireUrl: "https://api.spacefast.com/acquire/opaque-comments-target",
    accessPage,
  });
  accessConfig.sdk = {
    revision: "sdk-local-1",
    config: {
      cast_api_base: "https://cast.example.test",
      cast_ws_url: "wss://cast.example.test/socket/websocket",
      cast_resource_key: "resource_local",
      comments: LOCAL_COMMENTS,
    },
    body: "window.__localTagLoaded=true;",
  };

  await deploy(runtime, {
    spaceId: "spc_sdk_local",
    versionId: "ver_sdk_local_1",
    files: {
      "index.html": '<h1>Local SDK</h1><script src="/__spacefast/sdk.js"></script>\n',
      "plain.html": "<main>Plain preview</main>\n",
    },
    activate: {
      route_name: "production",
      config: accessConfig,
      production_hostnames: ["local-sdk.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [
        { hostname: "version-local-sdk.site.test", version_id: "ver_sdk_local_1" },
      ],
    },
  });

  const response = await get(runtime, "local-sdk.site.test", "/__spacefast/sdk.js");
  expect(response.status).toBe(200);
  expect(response.headers.get("etag")).toMatch(/^"runtime:[a-f0-9]{64}"$/);
  const body = await response.text();

  const manifestResponse = await get(runtime, "local-sdk.site.test", RUNTIME_COLLAB_MANIFEST_PATH);
  expect(manifestResponse.status).toBe(200);
  expect(manifestResponse.headers.get("content-type")).toContain("application/json");
  expect(manifestResponse.headers.get("etag")).toMatch(/^"runtime:[a-f0-9]{64}"$/);
  const manifest: unknown = await manifestResponse.json();
  expect(collabManifestSchema.safeParse(manifest).success).toBe(true);
  expect(manifest).toEqual({
    version: 5,
    environment: "production",
    space: { id: "spc_sdk_local", name: "Local SDK", liveUrl: null },
    artifact: { id: "ver_sdk_local_1", current: true, url: null },
    cast: {
      wsUrl: "wss://cast.example.test/socket/websocket",
      resourceKey: "resource_local",
    },
    ticketUrl: "http://local-sdk.site.test/__spacefast/comments/ticket",
    mentionableUrl: "http://local-sdk.site.test/__spacefast/comments/mentionable",
    apiBase: "https://api.example.test",
    accountUrl: "http://local-sdk.site.test/__spacefast/access/account",
    returningAccountCookie: "spacefast_returning_dev",
    features: { picker: true, drawing: true, capture: false, attachments: true },
    uploads: {
      base: "http://local-sdk.site.test/__spacefast/storage/u/",
      key: expect.stringMatching(/^[a-f0-9]{32}$/),
    },
    ui: "default",
    theme: LOCAL_COMMENTS.theme,
  });
  // SAFETY: the runtime writes storage-read-key.json in this test harness with a
  // fixed `{ key: string }` shape; we read back the value this test just caused
  // to be written.
  const boxSecret = (
    JSON.parse(readFileSync(storagePath(runtime, "runtime", "storage-read-key.json"), "utf8")) as {
      key: string;
    }
  ).key;
  const manifestKey = collabManifestSchema.parse(manifest).uploads?.key;
  expect(manifestKey).toBe(
    createHmac("sha256", boxSecret)
      .update("storage-read-key:v1:spc_sdk_local")
      .digest("hex")
      .slice(0, 32),
  );
  expect(manifestKey).not.toBe(boxSecret);
  expect(manifest).not.toHaveProperty("room_key");

  const themeResponse = await get(runtime, "local-sdk.site.test", RUNTIME_COLLAB_THEME_PATH);
  expect(themeResponse.status).toBe(200);
  expect(themeResponse.headers.get("content-type")).toContain("text/css");
  expect(themeResponse.headers.get("etag")).toMatch(/^"runtime:[a-f0-9]{64}"$/);
  expect(await themeResponse.text()).toBe(LOCAL_COMMENTS.css);

  const written = await get(runtime, "local-sdk.site.test", RUNTIME_COLLAB_MANIFEST_PATH, {
    method: "POST",
  });
  expect(written.status).toBe(405);
  expect(written.headers.get("allow")).toBe("GET, HEAD, OPTIONS");
  expect(await errorCode(written)).toBe("method_not_allowed");

  const storedPlacement = JSON.stringify({ edge: "left", along: 0.33, inset: 16 });
  const run = runSdk(body, {
    pathname: "/docs/getting-started",
    storedPlacement,
  });

  expect(body).not.toContain("document.cookie");
  expect(body).not.toContain("runtime-comments-credential-0000000000000000000000000000");
  expect(run.head.map((node) => node.tagName)).toEqual(["link", "script"]);
  expect(run.head[0]).toMatchObject({ rel: "stylesheet", href: RUNTIME_COLLAB_THEME_PATH });
  expect(run.head[1]).toMatchObject({
    async: true,
    src: "https://cast.example.test/sdk/v2/collab.js",
    type: "module",
  });
  expect(run.head[1]?.dataset["sfConfig"]).toBe(RUNTIME_COLLAB_MANIFEST_PATH);

  expect(run.body).toHaveLength(1);
  const placeholderOrb = run.body[0];
  expect(placeholderOrb?.id).toBe("sf-collab-boot-orb");
  expect(placeholderOrb?.style.cssText).toContain("position:fixed");
  expect(placeholderOrb?.style.cssText).toContain("z-index:2147483000");
  expect(placeholderOrb?.style.cssText).toContain("width:40px");
  expect(placeholderOrb?.style.cssText).toContain("left:16px");
  expect(placeholderOrb?.style.cssText).toContain("top:277px");
  expect(placeholderOrb?.style.cssText).toContain("background:#141414");
  expect(placeholderOrb?.style.cssText).toContain("color:#fff");
  expect(placeholderOrb?.innerHTML).not.toContain("animation");
  expect(placeholderOrb?.innerHTML).toContain('stroke="currentColor"');
  const onDark = runSdk(body, { storedPlacement, background: [20, 18, 16] }).body[0];
  expect(onDark?.style.cssText).toContain("background:#fff");
  expect(onDark?.style.cssText).toContain("color:#141414");

  run.head[1]?.onerror?.();
  expect(run.body).toHaveLength(0);
  expect(run.events).toEqual(["spacefast:collab-error"]);

  const previewSdk = await get(
    runtime,
    "local-sdk.site.test",
    "/__spacefast/sdk.js?preview=tok_draft",
  );
  expect(previewSdk.status).toBe(200);
  const previewRun = runSdk(await previewSdk.text(), { pathname: "/docs/getting-started" });
  expect(previewRun.head.find((node) => node.rel === "stylesheet")?.href).toBe(
    `${RUNTIME_COLLAB_THEME_PATH}?preview=tok_draft`,
  );
  expect(previewRun.head.find((node) => node.type === "module")?.dataset["sfConfig"]).toBe(
    `${RUNTIME_COLLAB_MANIFEST_PATH}?preview=tok_draft`,
  );

  expect(run.window.__localTagLoaded).toBe(true);
  expect(response.headers.get("access-control-allow-origin")).toBe("*");

  const claimedConfig = structuredClone(accessConfig) as typeof accessConfig & {
    authorization: { accessPage: { accountUrl: string | null } };
    sdk: { config: Record<string, unknown> };
  };
  claimedConfig.authorization.accessPage.accountUrl =
    "https://api.spacefast.com/v1/auth/oauth2/authorize";
  claimedConfig.sdk.config = {
    cast_api_base: "https://cast.sf.localhost",
    cast_ws_url: "wss://cast.sf.localhost/socket/websocket",
    cast_resource_key: "resource_baked_local",
    comments: LOCAL_COMMENTS,
  };
  await deploy(runtime, {
    spaceId: "spc_sdk_baked_local",
    versionId: "ver_sdk_baked_local_1",
    files: { "index.html": "<h1>Baked local</h1>\n" },
    activate: {
      route_name: "production",
      config: claimedConfig,
      production_hostnames: ["baked-local.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const bakedRemote = await get(runtime, "baked-local.site.test", "/__spacefast/sdk.js");
  expect(bakedRemote.status).toBe(200);
  const bakedBody = await bakedRemote.text();
  expect(bootConfig(bakedBody)?.collab).toBeUndefined();
  expect(bakedBody).not.toContain("resource_baked_local");
  expect(runSdk(bakedBody, { host: "baked-local.site.test" }).head).toEqual([]);
  const bakedManifest = await get(runtime, "baked-local.site.test", RUNTIME_COLLAB_MANIFEST_PATH);
  expect(bakedManifest.status).toBe(200);
  const parsedBaked = collabManifestSchema.parse(await bakedManifest.json());
  expect(parsedBaked.cast).toBeNull();
  expect(parsedBaked.ticketUrl).toBeNull();
  expect(parsedBaked.uploads).toBeNull();

  const localStackConfig = structuredClone(accessConfig) as typeof accessConfig & {
    authorization: { accessPage: { exchange: Record<string, string> } };
    sdk: { config: Record<string, unknown> };
  };
  for (const [key, value] of Object.entries(localStackConfig.authorization.accessPage.exchange)) {
    if (value.startsWith("https://api.spacefast.com")) {
      localStackConfig.authorization.accessPage.exchange[key] = value.replace(
        "https://api.spacefast.com",
        "http://localhost:3100",
      );
    }
  }
  localStackConfig.sdk.config = {
    cast_api_base: "http://localhost:4400",
    cast_ws_url: "ws://localhost:4400/socket/websocket",
    cast_resource_key: "resource_local_stack",
    comments: LOCAL_COMMENTS,
  };
  await deploy(runtime, {
    spaceId: "spc_sdk_local_stack",
    versionId: "ver_sdk_local_stack_1",
    files: { "index.html": "<h1>Local stack</h1>\n" },
    activate: {
      route_name: "production",
      config: localStackConfig,
      production_hostnames: ["local-stack.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const localStack = await get(runtime, "local-stack.site.test", "/__spacefast/sdk.js");
  expect(localStack.status).toBe(200);
  expect(await localStack.text()).toContain('"http://localhost:4400/sdk/v2/collab.js"');

  for (const [label, spaceSuffix, host, available] of [
    ["custom", "custom", "ui-custom.site.test", true],
    ["custom, nothing to join", "unavailable", "ui-unavailable.site.test", false],
  ] as const) {
    const uiConfig = structuredClone(accessConfig);
    uiConfig.sdk = {
      revision: `sdk-ui-${spaceSuffix}-1`,
      config: {
        cast_api_base: "https://cast.example.test",
        cast_ws_url: "wss://cast.example.test/socket/websocket",
        cast_resource_key: "resource_local",
        comments: {
          ...LOCAL_COMMENTS,
          ui: "custom",
          live: available,
          theme: { ...LOCAL_COMMENTS.theme, accent: "#4F46E5" },
        },
      },
    };
    await deploy(runtime, {
      spaceId: `spc_sdk_ui_${spaceSuffix}`,
      versionId: `ver_sdk_ui_${spaceSuffix}_1`,
      files: { "index.html": `<h1>${label}</h1>\n` },
      activate: {
        route_name: "production",
        config: uiConfig,
        production_hostnames: [host],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });
    const uiSdk = await get(runtime, host, "/__spacefast/sdk.js");
    expect(uiSdk.status, label).toBe(200);
    const uiRun = runSdk(await uiSdk.text(), { host });
    expect(
      uiRun.head.map((node) => (node.rel === "stylesheet" ? node.href : node.src)),
      label,
    ).toEqual(available ? [RUNTIME_COLLAB_THEME_PATH] : []);
    expect(uiRun.body, label).toEqual([]);

    const uiManifest = await get(runtime, host, RUNTIME_COLLAB_MANIFEST_PATH);
    expect(uiManifest.status, label).toBe(200);
    const parsed = collabManifestSchema.parse(await uiManifest.json());
    expect(parsed.ui, label).toBe("custom");
    expect(parsed.cast === null, label).toBe(!available);
    expect(parsed.theme.accent, label).toBe("#4f46e5");
  }

  const noUploadsConfig = structuredClone(accessConfig);
  noUploadsConfig.authorization = {
    ...authorization,
    accessPage: { ...accessPage, accountUrl: null },
  };
  noUploadsConfig.sdk = {
    revision: "sdk-no-uploads-1",
    config: {
      cast_api_base: "https://cast.example.test",
      cast_ws_url: "wss://cast.example.test/socket/websocket",
      cast_resource_key: "resource_local",
      comments: {
        ...LOCAL_COMMENTS,
        features: { ...LOCAL_COMMENTS.features, attachments: false },
      },
    },
  };
  await deploy(runtime, {
    spaceId: "spc_sdk_no_uploads",
    versionId: "ver_sdk_no_uploads_1",
    files: { "index.html": "<h1>No uploads</h1>\n" },
    activate: {
      route_name: "production",
      config: noUploadsConfig,
      production_hostnames: ["no-uploads.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const hostileConfig = structuredClone(accessConfig);
  hostileConfig.sdk = {
    revision: "sdk-hostile-accent-1",
    config: {
      cast_api_base: "https://cast.example.test",
      cast_ws_url: "wss://cast.example.test/socket/websocket",
      cast_resource_key: "resource_local",
      comments: {
        ...LOCAL_COMMENTS,
        theme: { ...LOCAL_COMMENTS.theme, accent: 'x"><img src=x onerror=1>' },
      },
    },
  };
  await deploy(runtime, {
    spaceId: "spc_sdk_hostile_accent",
    versionId: "ver_sdk_hostile_accent_1",
    files: { "index.html": "<h1>Hostile accent</h1>\n" },
    activate: {
      route_name: "production",
      config: hostileConfig,
      production_hostnames: ["hostile-accent.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const hostileSdk = await get(runtime, "hostile-accent.site.test", "/__spacefast/sdk.js");
  expect(hostileSdk.status).toBe(200);
  const hostileRun = runSdk(await hostileSdk.text(), { host: "hostile-accent.site.test" });
  const hostileOrb = hostileRun.body[0];
  expect(hostileOrb?.id).toBe("sf-collab-boot-orb");
  expect(hostileOrb?.style.cssText).toContain("background:#141414");
  for (const painted of [hostileOrb?.style.cssText, hostileOrb?.innerHTML]) {
    expect(painted).not.toContain("<img");
    expect(painted).not.toContain("onerror");
  }
  const hostileManifest = await get(
    runtime,
    "hostile-accent.site.test",
    RUNTIME_COLLAB_MANIFEST_PATH,
  );
  expect(collabManifestSchema.parse(await hostileManifest.json()).theme.accent).toBeNull();

  const noUploads = await get(runtime, "no-uploads.site.test", RUNTIME_COLLAB_MANIFEST_PATH);
  expect(noUploads.status).toBe(200);
  const parsedNoUploads = collabManifestSchema.parse(await noUploads.json());
  expect(parsedNoUploads.features.attachments).toBe(false);
  expect(parsedNoUploads.uploads).toBeNull();
  expect(parsedNoUploads.accountUrl).toBeNull();
  expect(parsedNoUploads.returningAccountCookie).toBeNull();
  expect(parsedNoUploads.cast).not.toBeNull();
});

test("Comments configuration stays on-origin while the runtime authenticates upstream", async () => {
  const exchanges: Array<{ credential: string | null; payload: Record<string, unknown> }> = [];
  const checkouts: Array<{
    credential: string | null;
    pagePath: string | null;
    payload: SellRuntimeCheckoutRequest;
  }> = [];
  let ticketFailureCode: string | null = null;
  const central = Bun.serve({
    port: 0,
    async fetch(request) {
      if (new URL(request.url).pathname === "/sell/runtime/spc_sdk_exchange/product") {
        const input = sellRuntimeProductRequestSchema.parse(await request.json());
        if (
          input.deploymentId !== "ver_sdk_exchange_1" ||
          request.headers.get("spacefast-runtime-exchange") !==
            "runtime-comments-credential-0000000000000000000000000000"
        )
          return Response.json({ code: "access_denied" }, { status: 403 });
        return Response.json({
          data: sellPublicProductSchema.parse({
            key: input.productKey,
            name: "Guide",
            kind: "digital",
            price: { amountMinor: 1900, currency: "usd" },
            testMode: true,
          }),
        });
      }
      if (new URL(request.url).pathname === "/sell/runtime/spc_sdk_exchange/checkout") {
        checkouts.push({
          credential: request.headers.get("spacefast-runtime-exchange"),
          pagePath: request.headers.get("spacefast-visitor-page-path"),
          payload: sellRuntimeCheckoutRequestSchema.parse(await request.json()),
        });
        return Response.json({
          data: { status: "processing", purchaseToken: "signed-locator", testMode: true },
        });
      }
      const fields = new URLSearchParams(await request.text());
      exchanges.push({
        credential: request.headers.get("spacefast-runtime-exchange"),
        payload: JSON.parse(fields.get("payload") ?? "{}") as Record<string, unknown>,
      });
      if (new URL(request.url).pathname.endsWith("/mentionable")) {
        return Response.json({ data: [{ userId: "usr_zebra", name: "Zebra", avatarUrl: null }] });
      }
      if (new URL(request.url).pathname.endsWith("/version-urls")) {
        return Response.json({
          data: [{ id: "ver_other", url: "https://other.view.test/", number: 4, createdAt: null }],
        });
      }
      if (new URL(request.url).pathname.endsWith("/zero/realtime-ticket")) {
        return Response.json({
          data: { token: "zero-cast-ticket-token", expiresAt: "2099-01-01T00:00:00.000Z" },
        });
      }
      if (new URL(request.url).pathname.endsWith("/ticket")) {
        if (ticketFailureCode) {
          return Response.json(
            {
              type: `https://spacefast.com/docs/errors/${ticketFailureCode}`,
              title: "Comments reauth required",
              status: 401,
              detail: "Reload this page to sign in again.",
              code: ticketFailureCode,
            },
            { status: 401, headers: { "content-type": "application/problem+json" } },
          );
        }
        return Response.json({
          data: {
            token: "cast-ticket-token",
            expiresAt: "2099-01-01T00:00:00.000Z",
            cast: { resource: "resource_local", room: "space:spc_sdk_exchange:path:%2Fdocs" },
          },
        });
      }
      return Response.json({ error: { code: "unexpected_exchange_lane" } }, { status: 500 });
    },
  });
  try {
    const runtime = await startRuntime();
    runtimes.push(runtime);
    const config = publicAccessConfig({ mode: "website", site_title: "Local SDK exchange" });
    const authorization = config.authorization;
    if (typeof authorization !== "object" || authorization === null) {
      throw new Error("public access fixture is missing authorization");
    }
    Object.assign(authorization, {
      accessPage: {
        displayName: "Local SDK exchange",
        accountUrl: null,
        exchange: {
          passwordUrl: `${central.url}acquire/runtime-comments/password`,
          tokenUrl: `${central.url}acquire/runtime-comments/token`,
          requestUrl: `${central.url}acquire/runtime-comments/request`,
          commentsTicketUrl: `${central.url}runtime/comments/runtime-comments/ticket`,
          commentsVersionUrlsUrl: `${central.url}runtime/comments/runtime-comments/version-urls`,
          commentsMentionableUrl: `${central.url}runtime/comments/runtime-comments/mentionable`,
          zeroRealtimeTicketUrl: `${central.url}acquire/runtime-comments/zero/realtime-ticket`,
          sellCheckoutUrl: `${central.url}sell/runtime/spc_sdk_exchange/checkout`,
          sellProductUrl: `${central.url}sell/runtime/spc_sdk_exchange/product`,
          credential: "runtime-comments-credential-0000000000000000000000000000",
        },
      },
    });
    config.sdk = {
      revision: "sdk-exchange-1",
      config: {
        cast_api_base: "https://cast.example.test",
        cast_ws_url: "wss://cast.example.test/socket/websocket",
        cast_resource_key: "resource_local",
        comments: LOCAL_COMMENTS,
      },
    };
    await deploy(runtime, {
      spaceId: "spc_sdk_exchange",
      versionId: "ver_sdk_exchange_1",
      files: {
        "docs/index.html": "<h1>Docs</h1>\n",
        [`${Array.from({ length: 5 }, () => "界".repeat(50)).join("/")}/index.html`]:
          "<h1>Unicode route</h1>\n",
      },
      activate: {
        route_name: "production",
        config,
        production_hostnames: ["comments-exchange.site.test"],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });

    const response = await get(
      runtime,
      "comments-exchange.site.test",
      RUNTIME_COLLAB_MANIFEST_PATH,
    );
    expect(response.status).toBe(200);
    expect(exchanges).toHaveLength(0);
    const manifest = collabManifestSchema.parse(await response.json());
    expect(manifest.cast).toEqual({
      wsUrl: "wss://cast.example.test/socket/websocket",
      resourceKey: "resource_local",
    });
    expect(manifest.ticketUrl).toBe(
      "http://comments-exchange.site.test/__spacefast/comments/ticket",
    );
    expect(manifest.artifact).toEqual({ id: "ver_sdk_exchange_1", current: true, url: null });
    expect(response.headers.getSetCookie()).toHaveLength(0);

    const pageChosenId = `pg1_${"p".repeat(43)}`;
    const ticket = (headers: Record<string, string> = {}) =>
      get(runtime, "comments-exchange.site.test", "/__spacefast/comments/ticket", {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "http://comments-exchange.site.test",
          "sec-fetch-site": "same-origin",
          ...headers,
        },
        body: JSON.stringify({
          pagePath: "/docs",
          identity: { anonymousId: pageChosenId, name: "Page visitor", namedByUser: true },
        }),
      });
    const forwardedIdentity = (exchange?: { payload: Record<string, unknown> }) =>
      (exchange?.payload["identity"] ?? {}) as {
        anonymousId?: string;
        name?: string;
        namedByUser?: boolean;
      };

    const minted = await ticket();
    expect(minted.status).toBe(200);
    expect(((await minted.json()) as { data: { token: string } }).data.token).toBe(
      "cast-ticket-token",
    );
    const mintedCookies = minted.headers
      .getSetCookie()
      .map((cookie) => cookie.split(";", 1)[0] ?? "");
    expect(mintedCookies).toHaveLength(1);
    const commentsCookie = mintedCookies[0] ?? "";
    expect(commentsCookie).toStartWith(`spacefast_session_dev=${STATELESS_SESSION_PREFIX}`);
    expect(sessionRecords(runtime, "spc_sdk_exchange")).toEqual([]);
    expect(exchanges).toHaveLength(1);
    expect(exchanges[0]).toMatchObject({
      credential: "runtime-comments-credential-0000000000000000000000000000",
      payload: {
        origin: "http://comments-exchange.site.test",
        pagePath: "/docs",
        principal: "anonymous",
        authorities: [],
        notices: true,
      },
    });
    const firstIdentity = forwardedIdentity(exchanges[0]);
    expect(firstIdentity.anonymousId).toMatch(/^pg1_[A-Za-z0-9_-]{43}$/);
    expect(firstIdentity.anonymousId).not.toBe(pageChosenId);
    expect(firstIdentity.name).toBe("Page visitor");
    expect(firstIdentity.namedByUser).toBe(true);
    const firstSessionId = exchanges[0]?.payload["visitorSessionId"];
    expect(firstSessionId).toMatch(/^[a-f0-9]{64}$/);

    const replayed = await ticket({ cookie: commentsCookie });
    expect(replayed.status).toBe(200);
    expect(replayed.headers.getSetCookie()).toHaveLength(0);
    expect(forwardedIdentity(exchanges[1]).anonymousId).toBe(firstIdentity.anonymousId);
    expect(exchanges[1]?.payload["visitorSessionId"]).toBe(firstSessionId);

    const tampered = await ticket({
      cookie: commentsCookie.endsWith("0")
        ? `${commentsCookie.slice(0, -1)}1`
        : `${commentsCookie.slice(0, -1)}0`,
    });
    expect(tampered.status).toBe(200);
    const tamperedIdentity = forwardedIdentity(exchanges[2]);
    expect(tamperedIdentity.anonymousId).toMatch(/^pg1_[A-Za-z0-9_-]{43}$/);
    expect(tamperedIdentity.anonymousId).not.toBe(firstIdentity.anonymousId);

    for (const zeroTicketPath of ["/__zero/realtime-ticket", "/__spacefast/zero/realtime-ticket"]) {
      const zeroTicket = await get(runtime, "comments-exchange.site.test", zeroTicketPath, {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "http://comments-exchange.site.test",
          "sec-fetch-site": "same-origin",
        },
        body: JSON.stringify({ pagePath: "/docs" }),
      });
      expect({ path: zeroTicketPath, status: zeroTicket.status }).toEqual({
        path: zeroTicketPath,
        status: 200,
      });
      expect(await zeroTicket.json()).toEqual({
        data: { token: "zero-cast-ticket-token", expiresAt: "2099-01-01T00:00:00.000Z" },
      });
      expect(zeroTicket.headers.getSetCookie()).toHaveLength(0);
      expect(exchanges.at(-1)).toEqual({
        credential: "runtime-comments-credential-0000000000000000000000000000",
        payload: {
          origin: "http://comments-exchange.site.test",
          pagePath: "/docs",
          versionId: "ver_sdk_exchange_1",
        },
      });
    }

    const versionUrls = await get(
      runtime,
      "comments-exchange.site.test",
      "/__spacefast/comments/version-urls",
      {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "http://comments-exchange.site.test",
          "sec-fetch-site": "same-origin",
        },
        body: JSON.stringify({ pagePath: "/docs", ids: ["ver_other", "ver_other", ""] }),
      },
    );
    expect(versionUrls.status).toBe(200);
    expect(await versionUrls.json()).toEqual({
      data: [{ id: "ver_other", url: "https://other.view.test/", number: 4, createdAt: null }],
    });
    const relayed = exchanges.at(-1);
    expect(relayed?.credential).toBe("runtime-comments-credential-0000000000000000000000000000");
    expect(relayed?.payload["ids"]).toEqual(["ver_other"]);
    expect(relayed?.payload["pagePath"]).toBe("/docs");

    const before = exchanges.length;
    const emptyLookup = await get(
      runtime,
      "comments-exchange.site.test",
      "/__spacefast/comments/version-urls",
      {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "http://comments-exchange.site.test",
          "sec-fetch-site": "same-origin",
        },
        body: JSON.stringify({ pagePath: "/docs", ids: [] }),
      },
    );
    expect(emptyLookup.status).toBe(401);
    expect(await errorCode(emptyLookup)).toBe("comments_versions_invalid");
    expect(exchanges.length).toBe(before);

    const unicodeRequestPath = `/${Array.from({ length: 5 }, () => "界".repeat(50)).join("/")}`;
    const encodedRequestPath = `${unicodeRequestPath.split("/").map(encodeURIComponent).join("/")}/`;
    expect(new TextEncoder().encode(encodedRequestPath).length).toBeGreaterThan(2_048);
    const unicodePage = await get(runtime, "comments-exchange.site.test", encodedRequestPath);
    expect(unicodePage.status).toBe(200);
    expect(await unicodePage.text()).toContain("<h1>Unicode route</h1>");

    const byteBoundary = `/docs/${"😀".repeat(510)}ab`;
    expect(new TextEncoder().encode(byteBoundary).length).toBe(2_048);
    const boundaryTicket = (pagePath: string) =>
      get(runtime, "comments-exchange.site.test", "/__spacefast/comments/ticket", {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "http://comments-exchange.site.test",
          "sec-fetch-site": "same-origin",
        },
        body: JSON.stringify({
          pagePath,
          identity: { anonymousId: "anon_browser_chosen", name: "Page visitor", namedByUser: true },
        }),
      });
    const boundaryResponse = await boundaryTicket(byteBoundary);
    expect(boundaryResponse.status, await boundaryResponse.clone().text()).toBe(200);
    expect(exchanges.at(-1)?.payload["pagePath"]).toBe(byteBoundary);
    const encodedBoundary = await boundaryTicket(encodedRequestPath);
    expect(encodedBoundary.status, await encodedBoundary.clone().text()).toBe(200);
    expect(exchanges.at(-1)?.payload["pagePath"]).toBe(unicodeRequestPath);
    const beforeOverflow = exchanges.length;
    const overflowTicket = await boundaryTicket(`${byteBoundary}x`);
    expect(overflowTicket.status).toBe(401);
    expect(await errorCode(overflowTicket)).toBe("comments_path_invalid");
    expect(exchanges.length).toBe(beforeOverflow);
    // `%2541` decodes to `%41` here; forwarding it would let the control plane
    // decode it again into `A` and sign a ticket for another page's room.
    const nestedPercent = await boundaryTicket("/docs/a%2541");
    expect(nestedPercent.status).toBe(401);
    expect(await errorCode(nestedPercent)).toBe("comments_path_invalid");
    expect(exchanges.length).toBe(beforeOverflow);

    const mentionSearch = await get(
      runtime,
      "comments-exchange.site.test",
      "/__spacefast/comments/mentionable",
      {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "http://comments-exchange.site.test",
          "sec-fetch-site": "same-origin",
          cookie: commentsCookie,
        },
        body: JSON.stringify({ pagePath: "/docs", query: "Zebra" }),
      },
    );
    expect(mentionSearch.status).toBe(200);
    expect(await mentionSearch.json()).toEqual({
      data: [{ userId: "usr_zebra", name: "Zebra", avatarUrl: null }],
    });
    expect(exchanges.at(-1)).toMatchObject({
      credential: "runtime-comments-credential-0000000000000000000000000000",
      payload: {
        origin: "http://comments-exchange.site.test",
        pagePath: "/docs",
        query: "Zebra",
        principal: "anonymous",
        visitorSessionId: firstSessionId,
        authorities: [],
      },
    });

    const got = await get(runtime, "comments-exchange.site.test", "/__spacefast/comments/ticket");
    expect(got.status).toBe(405);
    expect(got.headers.get("allow")).toBe("POST");
    const crossSite = await get(
      runtime,
      "comments-exchange.site.test",
      "/__spacefast/comments/ticket",
      {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "https://evil.example",
          "sec-fetch-site": "cross-site",
        },
        body: JSON.stringify({ pagePath: "/docs" }),
      },
    );
    expect(crossSite.status).toBe(401);
    expect(await errorCode(crossSite)).toBe("comments_origin_invalid");

    const badIdentity = await get(
      runtime,
      "comments-exchange.site.test",
      "/__spacefast/comments/ticket",
      {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "http://comments-exchange.site.test",
          "sec-fetch-site": "same-origin",
        },
        body: JSON.stringify({ pagePath: "/docs", identity: { name: 5, namedByUser: "yes" } }),
      },
    );
    expect(badIdentity.status).toBe(401);
    expect(await errorCode(badIdentity)).toBe("comments_identity_invalid");

    ticketFailureCode = "comments_reauth_required";
    const staleSession = await ticket({ cookie: commentsCookie });
    expect(staleSession.status).toBe(401);
    expect(staleSession.headers.get("content-type")).toContain("application/problem+json");
    expect(await errorCode(staleSession)).toBe("comments_reauth_required");
    expect(staleSession.headers.getSetCookie()).toHaveLength(0);
    ticketFailureCode = null;
    const checkoutInput = {
      pagePath: "/docs",
      productKey: "guide",
      attemptKey: randomUUID(),
      attemptCreatedAt: new Date().toISOString(),
    };
    const checkout = (
      input: typeof checkoutInput & { deploymentId?: string } = checkoutInput,
      origin = "http://comments-exchange.site.test",
    ) =>
      get(runtime, "comments-exchange.site.test", RUNTIME_SELL_CHECKOUT_PATH, {
        method: "POST",
        headers: { "content-type": "application/json", origin },
        body: JSON.stringify(input),
      });
    const checkoutResponse = await checkout();
    expect(checkoutResponse.status).toBe(200);
    expect(await checkoutResponse.json()).toEqual({
      data: { status: "processing", purchaseToken: "signed-locator", testMode: true },
    });
    expect(checkouts).toEqual([
      {
        credential: "runtime-comments-credential-0000000000000000000000000000",
        pagePath: "/docs",
        payload: {
          deploymentId: "ver_sdk_exchange_1",
          productKey: checkoutInput.productKey,
          attemptKey: checkoutInput.attemptKey,
          attemptCreatedAt: checkoutInput.attemptCreatedAt,
        },
      },
    ]);
    expect(checkoutResponse.headers.get("cache-control")).toBe("no-store");
    expect(checkoutResponse.headers.getSetCookie()).toHaveLength(0);
    expect((await checkout({ ...checkoutInput, deploymentId: "ver_browser_chosen" })).status).toBe(
      422,
    );
    expect((await checkout(checkoutInput, "https://attacker.example")).status).toBe(403);
    expect(checkouts).toHaveLength(1);
    expect((await checkout({ ...checkoutInput, pagePath: "/docs/" })).status).toBe(200);
    expect(checkouts.at(-1)?.pagePath).toBe("/docs/");
    checkouts.pop();
    const productResponse = await get(
      runtime,
      "comments-exchange.site.test",
      RUNTIME_SELL_PRODUCT_PATH,
      {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "http://comments-exchange.site.test",
        },
        body: JSON.stringify({ pagePath: "/docs", productKey: "guide" }),
      },
    );
    expect(productResponse.status).toBe(200);
    expect(await productResponse.json()).toEqual({
      data: {
        key: "guide",
        name: "Guide",
        kind: "digital",
        price: { amountMinor: 1900, currency: "usd" },
        testMode: true,
      },
    });
    expect(productResponse.headers.get("cache-control")).toBe("no-store");
    const paymentScript = await get(
      runtime,
      "comments-exchange.site.test",
      RUNTIME_SELL_CLIENT_PATH,
    );
    expect(paymentScript.status).toBe(200);
    expect(paymentScript.headers.get("content-type")).toBe("application/javascript; charset=utf-8");
    expect(paymentScript.headers.get("cache-control")).toBe("no-store");
    expect(paymentScript.headers.get("x-content-type-options")).toBe("nosniff");
    expect((await paymentScript.arrayBuffer()).byteLength).toBeGreaterThan(0);
    const paymentScriptHead = await get(
      runtime,
      "comments-exchange.site.test",
      RUNTIME_SELL_CLIENT_PATH,
      { method: "HEAD" },
    );
    expect(paymentScriptHead.status).toBe(200);
    expect((await paymentScriptHead.arrayBuffer()).byteLength).toBe(0);
    const exchangesBeforeOutage = exchanges.length;

    central.stop(true);
    const outage = await ticket();
    expect(outage.status).toBe(502);
    expect(outage.headers.get("cache-control")).toContain("no-store");
    expect(outage.headers.get("content-type")).toContain("application/problem+json");
    expect(await errorCode(outage)).toBe("comments_exchange_unavailable");
    expect(exchanges.length).toBe(exchangesBeforeOutage);
    const checkoutOutage = await checkout();
    expect(checkoutOutage.status).toBe(503);
    expect(await errorCode(checkoutOutage)).toBe("provider_error");
  } finally {
    central.stop(true);
  }
});

test("a promote repoints the room key the overlay derives on a version host", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const spaceId = "spc_sdk_promote";
  const first = "ver_sdk_promote_1";
  const second = "ver_sdk_promote_2";
  const versionHost = "version-2-promote.site.test";
  const routeBody = (versionId: string) => {
    const config = publicAccessConfig({}, "live_and_all_versions");
    const authorization = config.authorization;
    if (typeof authorization !== "object" || authorization === null) {
      throw new Error("public access fixture is missing authorization");
    }
    Object.assign(authorization, {
      accessPage: {
        displayName: "Promote",
        accountUrl: null,
        exchange: {
          commentsTicketUrl: "https://api.example.test/runtime/comments/opaque/ticket",
          credential: "runtime-comments-credential-0000000000000000000000000000",
        },
      },
    });
    config.sdk = {
      revision: "sdk-promote-1",
      config: {
        cast_api_base: "https://cast.example.test",
        cast_ws_url: "wss://cast.example.test/socket/websocket",
        cast_resource_key: "resource_local",
        comments: LOCAL_COMMENTS,
      },
    };
    return {
      version_id: versionId,
      config,
      production_hostnames: ["promote.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [
        { hostname: "version-1-promote.site.test", version_id: first },
        { hostname: versionHost, version_id: second },
      ],
    };
  };
  const derivedRoomKey = async (host: string) => {
    const response = await get(runtime, host, RUNTIME_COLLAB_MANIFEST_PATH);
    expect(response.status).toBe(200);
    const { artifact } = collabManifestSchema.parse(await response.json());
    return commentRoomKey(spaceId, canonicalPagePath("/"), {
      id: artifact.id,
      current: artifact.current,
    });
  };

  await deploy(runtime, {
    spaceId,
    versionId: first,
    files: { "index.html": "<h1>One</h1>\n" },
    activate: { route_name: "production", ...routeBody(first) },
  });
  await deploy(runtime, { spaceId, versionId: second, files: { "index.html": "<h1>Two</h1>\n" } });
  await putRoute(runtime, spaceId, "production", routeBody(first));

  expect(await derivedRoomKey(versionHost)).toBe(`space:${spaceId}:draft:${second}:path:%2F`);

  await putRoute(runtime, spaceId, "production", routeBody(second));

  expect(await derivedRoomKey(versionHost)).toBe(`space:${spaceId}:path:%2F`);
  expect(await derivedRoomKey("promote.site.test")).toBe(`space:${spaceId}:path:%2F`);

  await putRoute(runtime, spaceId, "production", routeBody(first));
  expect(await derivedRoomKey(versionHost)).toBe(`space:${spaceId}:draft:${second}:path:%2F`);
  expect(await derivedRoomKey("promote.site.test")).toBe(`space:${spaceId}:path:%2F`);
});

test("a secure runtime reports the https published origin to the exchange", async () => {
  const exchanges: Array<Record<string, unknown>> = [];
  const central = Bun.serve({
    port: 0,
    async fetch(request) {
      const fields = new URLSearchParams(await request.text());
      exchanges.push(JSON.parse(fields.get("payload") ?? "{}") as Record<string, unknown>);
      return Response.json({
        data: {
          token: "cast-ticket-token",
          expiresAt: "2099-01-01T00:00:00.000Z",
          cast: { resource: "resource_secure", room: "space:spc_sdk_secure:path:%2Fdocs" },
        },
      });
    },
  });
  try {
    const runtime = await startRuntime({ env: { SPACEFAST_INSECURE_COOKIES: "" } });
    runtimes.push(runtime);
    const config = publicAccessConfig({ mode: "website", site_title: "Secure exchange" });
    const authorization = config.authorization;
    if (typeof authorization !== "object" || authorization === null) {
      throw new Error("public access fixture is missing authorization");
    }
    Object.assign(authorization, {
      accessPage: {
        displayName: "Secure exchange",
        accountUrl: null,
        exchange: {
          passwordUrl: `${central.url}acquire/runtime-comments/password`,
          tokenUrl: `${central.url}acquire/runtime-comments/token`,
          requestUrl: `${central.url}acquire/runtime-comments/request`,
          commentsTicketUrl: `${central.url}runtime/comments/runtime-comments/ticket`,
          credential: "runtime-comments-credential-0000000000000000000000000000",
        },
      },
    });
    config.sdk = {
      revision: "sdk-secure-1",
      config: {
        cast_api_base: "https://cast.example.test",
        cast_ws_url: "wss://cast.example.test/socket/websocket",
        cast_resource_key: "resource_secure",
        comments: LOCAL_COMMENTS,
      },
    };
    await deploy(runtime, {
      spaceId: "spc_sdk_secure",
      versionId: "ver_sdk_secure_1",
      files: { "docs/index.html": "<h1>Docs</h1>\n" },
      activate: {
        route_name: "production",
        config,
        production_hostnames: ["secure-comments.site.test"],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });
    const response = await get(
      runtime,
      "secure-comments.site.test",
      "/__spacefast/comments/ticket",
      {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: "https://secure-comments.site.test",
          "sec-fetch-site": "same-origin",
        },
        body: JSON.stringify({
          pagePath: "/docs",
          identity: { name: "Visitor", namedByUser: false },
        }),
      },
    );
    expect(response.status).toBe(200);
    expect(exchanges[0]?.["origin"]).toBe("https://secure-comments.site.test");
    const published = collabManifestSchema.parse(
      await get(runtime, "secure-comments.site.test", RUNTIME_COLLAB_MANIFEST_PATH).then((r) =>
        r.json(),
      ),
    );
    expect(published.ticketUrl).toBe(
      "https://secure-comments.site.test/__spacefast/comments/ticket",
    );
  } finally {
    central.stop(true);
  }
});

test("private SDK bytes require admission before any body", async () => {
  const exchanges: Array<Record<string, unknown>> = [];
  let ticketFailureCode: string | null = null;
  const central = Bun.serve({
    port: 0,
    async fetch(request) {
      const fields = new URLSearchParams(await request.text());
      exchanges.push(JSON.parse(fields.get("payload") ?? "{}") as Record<string, unknown>);
      if (new URL(request.url).pathname.endsWith("/ticket") && ticketFailureCode) {
        return Response.json(problemDocument(401, ticketFailureCode), {
          status: 401,
          headers: { "content-type": "application/problem+json" },
        });
      }
      return Response.json({
        data: {
          token: "cast-ticket-token",
          expiresAt: "2099-01-01T00:00:00.000Z",
          cast: { resource: "resource_private", room: "space:spc_sdk_private:path:%2Fdocs" },
        },
      });
    },
  });
  const runtime = await startRuntime();
  runtimes.push(runtime);

  const host = "private-sdk.site.test";
  const authority = "member:mem_private_sdk";
  const keyPair = generateKeyPairSync("ed25519");
  const issuer = visitorIssuer(keyPair.publicKey);
  const publicJwk = keyPair.publicKey.export({ format: "jwk" });
  const config = publicAccessConfig({ mode: "website", site_title: "Private SDK" });
  config.visitor_issuer = "spacefast-api";
  config.visitor_jwks = {
    keys: [
      {
        kty: "OKP",
        crv: "Ed25519",
        kid: issuer.kid,
        alg: "EdDSA",
        use: "sig",
        x: publicJwk.x ?? "",
      },
    ],
  };
  config.session_version = 0;
  config.authorization = {
    generation: 1,
    sessionVersion: 0,
    fence: "none",
    acquireUrl: "https://access.spacefast.test/acquire/private-sdk",
    spaceClaimed: true,
    grants: [
      {
        id: "grt_private_sdk_public_page",
        generation: 1,
        audience: { kind: "public" },
        resources: { include: ["/public", "/v/abc/**"], exclude: [] },
        capabilities: ["page.view", "comments.read", "comments.write"],
        constraints: {},
        target: { kind: "live" },
        source: { kind: "system", reference: "test:private-sdk-public-page" },
      },
      {
        id: "grt_private_sdk_member",
        generation: 1,
        audience: {
          kind: "external",
          issuer: "spacefast-membership",
          subject: authority.replace(/^member:/, ""),
        },
        resources: { include: ["/docs/**"], exclude: [] },
        capabilities: ["page.view"],
        constraints: {},
        target: { kind: "live" },
        source: { kind: "system", reference: "test:private-sdk-member" },
      },
    ],
    accessPage: {
      displayName: "Private SDK",
      accountUrl: null,
      exchange: {
        passwordUrl: `${central.url}acquire/private-sdk/password`,
        tokenUrl: `${central.url}acquire/private-sdk/token`,
        requestUrl: `${central.url}acquire/private-sdk/request`,
        commentsTicketUrl: `${central.url}runtime/comments/private-sdk/ticket`,
        credential: "runtime-comments-credential-0000000000000000000000000000",
      },
    },
  };
  config.sdk = {
    revision: "sdk-private-1",
    config: {
      cast_api_base: "https://cast.example.test",
      cast_ws_url: "wss://cast.example.test/socket/websocket",
      cast_resource_key: "resource_private",
      comments: LOCAL_COMMENTS,
      tracker: {
        src: RUNTIME_TRACKER_SCRIPT_PATH,
        endpoint: "https://beacon.example.test",
        key: "pk_private",
      },
    },
    body: 'window.__privateTagSecret="private-tag-marker";',
  };

  await deploy(runtime, {
    spaceId: "spc_sdk_private",
    versionId: "ver_sdk_private_1",
    files: {
      "index.html": '<script src="/__spacefast/sdk.js"></script>\n',
      "docs/index.html": '<h1>Private docs</h1><script src="/__spacefast/sdk.js"></script>\n',
      "secret/index.html": '<h1>Secret</h1><script src="/__spacefast/sdk.js"></script>\n',
      "v/abc/index.html": '<h1>Public path</h1><script src="/__spacefast/sdk.js"></script>\n',
    },
    activate: {
      route_name: "production",
      config,
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  const bare = await get(runtime, host, "/__spacefast/sdk.js");
  expect(bare.status).toBe(403);
  expect(bare.headers.get("etag")).toBeNull();

  const answer = async (requestPath: string, headers: Record<string, string> = {}) => {
    const response = await get(runtime, host, requestPath, { headers });
    return {
      status: response.status,
      cacheControl: response.headers.get("cache-control"),
      contentType: response.headers.get("content-type"),
      body: (await response.text()).replaceAll(requestPath, "<path>"),
    };
  };
  expect(await answer(RUNTIME_TRACKER_SCRIPT_PATH)).toEqual(await answer("/docs/app.js"));

  // A path-scoped public page on a private Space serves anonymously without a
  // no-referrer header that would strip its path on same-origin subresources.
  const publicScopedPage = await get(runtime, host, "/v/abc/");
  expect(publicScopedPage.status).toBe(200);
  expect(await publicScopedPage.text()).toContain("Public path");
  expect(publicScopedPage.headers.get("referrer-policy")).toBeNull();

  // Anonymous subresource fetches from a path-scoped public page succeed with
  // matching Sec-Fetch-Dest and same-host Referer, while staying strictly out
  // of shared caches (the edge keys on host+path+query and ignores Referer).
  for (const [subresourcePath, dest, expectedType] of [
    ["/__spacefast/sdk.js", "script", "application/javascript"],
    [RUNTIME_COLLAB_MANIFEST_PATH, "empty", "application/json"],
    [RUNTIME_COLLAB_THEME_PATH, "style", "text/css"],
    [RUNTIME_COLLAB_THEME_PATH, "empty", "text/css"],
    [RUNTIME_TRACKER_SCRIPT_PATH, "script", "application/javascript"],
    [RUNTIME_CONSENT_SCRIPT_PATH, "script", "application/javascript"],
  ] as const) {
    const publicSubresource = await get(runtime, host, subresourcePath, {
      headers: {
        referer: `https://${host}/v/abc/`,
        "sec-fetch-dest": dest,
        "sec-fetch-site": "same-origin",
      },
    });
    expect(publicSubresource.status, `${subresourcePath} (${dest})`).toBe(200);
    expect(publicSubresource.headers.get("content-type")).toContain(expectedType);
    expect(publicSubresource.headers.get("cache-control")).toBe("private, no-store");
    expect(publicSubresource.headers.get("a8c-edge-cache")).toBe("no-cache");
    expect(publicSubresource.headers.get("vary")).toContain("Cookie");
    expect(publicSubresource.headers.get("access-control-allow-origin")).toBeNull();
    expect(publicSubresource.headers.get("cross-origin-resource-policy")).toBe("same-origin");
    if (subresourcePath === "/__spacefast/sdk.js") {
      const publicSdkBody = await publicSubresource.text();
      expect(publicSdkBody).toContain("private-tag-marker");
      expect(publicSdkBody).toContain(RUNTIME_TRACKER_SCRIPT_PATH);
      expect(publicSubresource.headers.get("etag") ?? "").toContain("runtime:");
    } else if (subresourcePath === RUNTIME_COLLAB_MANIFEST_PATH) {
      expect(collabManifestSchema.parse(await publicSubresource.json()).version).toBe(5);
    }

    const refusalCases = [
      ["missing referer", { "sec-fetch-dest": dest }],
      ["private referer", { referer: `https://${host}/secret/`, "sec-fetch-dest": dest }],
      [
        "cross-origin referer",
        { referer: "https://other.site.test/v/abc/", "sec-fetch-dest": dest },
      ],
      ["document dest", { referer: `https://${host}/v/abc/`, "sec-fetch-dest": "document" }],
      [
        "cross-origin Origin header",
        {
          origin: "https://other.site.test",
          referer: `https://${host}/v/abc/`,
          "sec-fetch-dest": dest,
        },
      ],
      [
        "cross-site Sec-Fetch-Site",
        {
          referer: `https://${host}/v/abc/`,
          "sec-fetch-dest": dest,
          "sec-fetch-site": "cross-site",
        },
      ],
      [
        "traversal referer",
        { referer: `https://${host}/v/abc/../secret/`, "sec-fetch-dest": dest },
      ],
    ] satisfies Array<[string, Record<string, string>]>;
    for (const [label, badHeaders] of refusalCases) {
      const refused = await get(runtime, host, subresourcePath, { headers: badHeaders });
      expect(refused.status, `${subresourcePath} (${dest}) ${label}`).toBe(403);
      expect(refused.headers.get("etag"), `${subresourcePath} (${dest}) ${label}`).toBeNull();
    }
  }

  const forgedPrivatePageContext = await get(runtime, host, "/__spacefast/sdk.js", {
    headers: {
      referer: `https://${host}/docs/`,
      "sec-fetch-dest": "script",
    },
  });
  expect(forgedPrivatePageContext.status).toBe(403);
  expect(forgedPrivatePageContext.headers.get("etag")).toBeNull();

  const now = Math.floor(Date.now() / 1000);
  const token = signEd25519Jwt(keyPair.privateKey, issuer.kid, {
    sub: authority,
    purpose: "handoff",
    grants: [authority],
    authorities: [authority],
    iss: "spacefast-api",
    aud: "spc_sdk_private",
    host,
    sv: 0,
    generation: 1,
    spaceId: "spc_sdk_private",
    sid: createHash("sha256").update(randomUUID()).digest("hex"),
    iat: now,
    nbf: now,
    exp: now + 300,
    jti: randomUUID(),
  });
  const callback = await redeemHandoff(runtime, host, token);
  expect(callback.status).toBe(303);
  const cookie = (callback.headers.get("set-cookie") ?? "").split(";")[0] ?? "";

  const admittedPage = await get(runtime, host, "/docs/", { headers: { cookie } });
  expect(admittedPage.status).toBe(200);
  expect(await admittedPage.text()).toContain("Private docs");

  const admitted = await get(runtime, host, "/__spacefast/sdk.js", {
    headers: {
      cookie,
      referer: `https://${host}/docs/`,
      "sec-fetch-dest": "script",
    },
  });
  expect(admitted.status).toBe(200);
  const admittedBody = await admitted.text();
  expect(admittedBody).toContain("private-tag-marker");
  expect(admitted.headers.get("cache-control")).toBe("private, no-store");
  expect(admitted.headers.get("vary")).toContain("Cookie");
  expect(admitted.headers.get("access-control-allow-origin")).toBeNull();
  expect(admitted.headers.get("cross-origin-resource-policy")).toBe("same-origin");
  // The validator is still precomputed per entry (§15/D121), but PHP never
  // answers a conditional request with it: the edge does that on a HIT, and
  // If-None-Match never reaches the origin at all (§16, C19). What matters here
  // is that the validator only ever rides an ADMITTED response — a denial
  // leaks no ETag a revoked visitor could keep revalidating against.
  const privateEtag = admitted.headers.get("etag") ?? "";
  expect(privateEtag).toContain("runtime:");
  expect(admittedBody).toContain(RUNTIME_TRACKER_SCRIPT_PATH);
  expect(
    await answer(RUNTIME_TRACKER_SCRIPT_PATH, {
      cookie,
      referer: `https://${host}/docs/`,
      "sec-fetch-dest": "script",
    }),
  ).toMatchObject({ status: 200, cacheControl: "private, no-store" });

  // The manifest and the theme are subresources of the same admitted page and
  // reach the runtime with the `sec-fetch-dest` each is loaded with: `empty`
  // for the SDK's `fetch()`, `style` for the `<link>` sdk.js writes — and the
  // theme arrives both ways, because the default UI fetches the same bytes to
  // adopt them inside its shadow root. Without the page's Referer scope they
  // would be enforced against their own URL, which no Grant lists — a 403 for a
  // visitor who is admitted to the page that embeds them.
  for (const [path, dest] of [
    [RUNTIME_COLLAB_MANIFEST_PATH, "empty"],
    [RUNTIME_COLLAB_THEME_PATH, "style"],
    [RUNTIME_COLLAB_THEME_PATH, "empty"],
  ] as const) {
    const scoped = await get(runtime, host, path, {
      headers: { cookie, referer: `https://${host}/docs/`, "sec-fetch-dest": dest },
    });
    expect(scoped.status).toBe(200);
    expect(scoped.headers.get("cache-control")).toBe("private, no-store");
    expect(scoped.headers.get("vary")).toContain("Cookie");

    const bareDocument = await get(runtime, host, path, {
      headers: { referer: `https://${host}/docs/`, "sec-fetch-dest": dest },
    });
    expect(bareDocument.status).toBe(403);
    expect(bareDocument.headers.get("etag")).toBeNull();

    const forgedDocument = await get(runtime, host, path, {
      headers: { cookie, referer: `https://${host}/hidden/`, "sec-fetch-dest": dest },
    });
    expect(forgedDocument.status).toBe(403);
    expect(forgedDocument.headers.get("etag")).toBeNull();

    const wrongDest = await get(runtime, host, path, {
      headers: { cookie, referer: `https://${host}/docs/`, "sec-fetch-dest": "script" },
    });
    expect(wrongDest.status).toBe(403);
  }

  try {
    const mintTicket = (extra: Record<string, string> = {}) =>
      get(runtime, host, "/__spacefast/comments/ticket", {
        method: "POST",
        headers: {
          "content-type": "application/json",
          origin: `http://${host}`,
          "sec-fetch-site": "same-origin",
          ...extra,
        },
        body: JSON.stringify({
          pagePath: "/docs",
          identity: { name: "Member", namedByUser: false },
        }),
      });
    const denied = await mintTicket();
    expect(denied.status).toBe(401);
    expect(await errorCode(denied)).toBe("comments_denied");
    expect(denied.headers.get("content-type") ?? "").toContain("application/problem+json");
    expect(exchanges).toHaveLength(0);

    const admittedMint = await mintTicket({ cookie });
    expect(admittedMint.status).toBe(200);
    expect(admittedMint.headers.getSetCookie()).toHaveLength(0);
    expect(cookie).toStartWith(`spacefast_session_dev=${RECORDED_SESSION_PREFIX}`);
    const identifiedClaims = sessionPayload(cookie);
    expect(identifiedClaims["authorities"]).toHaveLength(1);
    expect(sessionRecords(runtime, "spc_sdk_private")).toEqual([
      `${String(identifiedClaims["sid"])}.json`,
    ]);
    const forwarded = exchanges[0] as {
      authorities?: Array<{
        authorityReference: string;
        authorityGeneration: string;
        sessionVersion: number;
      }>;
    };
    expect(forwarded.authorities).toHaveLength(1);
    expect(forwarded.authorities?.[0]?.authorityReference).toBe(authority);
    expect(forwarded.authorities?.[0]?.authorityGeneration).toMatch(/^[a-f0-9]{64}$/);
    expect(forwarded.authorities?.[0]?.sessionVersion).toBe(0);
    const visitorSessionId = exchanges[0]["visitorSessionId"];
    expect(visitorSessionId).toBe(identifiedClaims["sid"]);
    expect(identifiedClaims["anonymousId"]).toMatch(/^pg1_[A-Za-z0-9_-]{43}$/);

    const reused = await mintTicket({ cookie });
    expect(reused.headers.getSetCookie()).toHaveLength(0);
    expect(exchanges[1]["visitorSessionId"]).toBe(visitorSessionId);

    ticketFailureCode = "comments_reauth_required";
    const refusedTicket = await mintTicket({ cookie });
    expect(refusedTicket.status).toBe(401);
    expect(await errorCode(refusedTicket)).toBe("comments_reauth_required");
    expect(refusedTicket.headers.getSetCookie()).toHaveLength(0);
    ticketFailureCode = null;
    expect(sessionRecords(runtime, "spc_sdk_private")).toEqual([
      `${String(identifiedClaims["sid"])}.json`,
    ]);
    expect((await get(runtime, host, "/docs/", { headers: { cookie } })).status).toBe(200);
    await mintTicket({ cookie });
    expect(exchanges.at(-1)?.["visitorSessionId"]).toBe(visitorSessionId);

    // An anonymous viewer on the path-scoped public grant is admitted cleanly
    // through `/__spacefast/comments/ticket` too, with an anonymous session.
    const anonymousPublicTicket = await get(runtime, host, "/__spacefast/comments/ticket", {
      method: "POST",
      headers: {
        "content-type": "application/json",
        origin: `http://${host}`,
        "sec-fetch-site": "same-origin",
      },
      body: JSON.stringify({
        pagePath: "/v/abc",
        identity: { name: "Guest", namedByUser: false },
      }),
    });
    expect(anonymousPublicTicket.status).toBe(200);
    expect(exchanges.at(-1)).toMatchObject({
      pagePath: "/v/abc",
      principal: "anonymous",
      authorities: [],
    });
  } finally {
    central.stop(true);
  }
});

test("a large tag module rides the blob store, not the overlay", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);

  const marker = "window.__bigTag=".concat('"', "x".repeat(64 * 1024), '";');
  const accessConfig = publicAccessConfig({ mode: "website", site_title: "Big tag" });
  accessConfig.sdk = {
    revision: "sdk-big-1",
    config: { cast_api_base: "https://cast.example.test" },
    body: marker,
  };
  await deploy(runtime, {
    spaceId: "spc_sdk_big",
    versionId: "ver_sdk_big_1",
    files: { "index.html": '<script src="/__spacefast/sdk.js"></script>\n' },
    activate: {
      route_name: "production",
      config: accessConfig,
      production_hostnames: ["big-tag.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  const response = await get(runtime, "big-tag.site.test", "/__spacefast/sdk.js");
  expect(response.status).toBe(200);
  expect(await response.text()).toContain(marker);

  const overlays = path.join(spaceRoot(runtime, "spc_sdk_big"), "overlays");
  const overlaySizes = readdirSync(overlays).map(
    (file) => statSync(path.join(overlays, file)).size,
  );
  expect(Math.max(...overlaySizes)).toBeLessThan(32 * 1024);

  const blobs = path.join(spaceRoot(runtime, "spc_sdk_big"), "blobs");
  const bodySha = createHash("sha256").update(marker).digest("hex");
  expect(existsSync(path.join(blobs, bodySha.slice(0, 2), bodySha))).toBe(true);
});

test("sdk.js loads the Space bar only where the bar is projected and the Space is private", async () => {
  const runtime = await startRuntime({
    atomicData: { SPACEFAST_CAST_API_URL: "https://cast.example.test" },
  });
  runtimes.push(runtime);
  const accessPage = {
    displayName: "Bar",
    accountUrl: "https://api.spacefast.com/v1/auth/oauth2/authorize",
    exchange: {
      passwordUrl: "https://api.spacefast.com/acquire/bar/password",
      tokenUrl: "https://api.spacefast.com/acquire/bar/token",
      emailUrl: "https://api.spacefast.com/acquire/bar/email",
      requestUrl: "https://api.spacefast.com/acquire/bar/request",
      logoutUrl: "https://api.spacefast.com/runtime/collaboration-sessions/revoke",
      commentsTicketUrl: "https://api.spacefast.com/runtime/comments/bar/ticket",
      credential: "runtime-comments-credential-0000000000000000000000000000",
    },
  };
  const routeConfig = (visibility: "private" | "public") => {
    const config = publicAccessConfig({ mode: "website", site_title: "Bar" });
    const publicGrant = {
      id: "grt_runtime_public_live",
      generation: 1,
      name: "Public",
      audience: { kind: "public" },
      resources: {
        include: visibility === "private" ? ["/__spacefast/**"] : ["/**"],
        exclude: [],
      },
      capabilities: ["page.view"],
      constraints: {},
      target: { kind: "live" },
      source: { kind: "managed", reference: "test:runtime-public" },
    };
    return {
      ...config,
      authorization: {
        generation: 1,
        sessionVersion: 0,
        fence: "none",
        acquireUrl: "https://api.spacefast.com/acquire/bar",
        spaceClaimed: true,
        accessPage,
        grants: [publicGrant],
      },
    };
  };
  const tracker = {
    src: RUNTIME_TRACKER_SCRIPT_PATH,
    endpoint: "https://beacon.example.test",
    key: "pk_bar",
    consent: "count",
  };
  const bar = {
    frame_url: "https://access.example.test/bar/spc_bar",
    dashboard_url: "https://my.example.test/spaces/spc_bar",
  };
  const activate = async (visibility: "private" | "public", withBar: boolean) => {
    const sdkConfig = {
      cast_api_base: "https://cast.example.test",
      cast_ws_url: "wss://cast.example.test/socket/websocket",
      cast_resource_key: "resource_bar",
      comments: LOCAL_COMMENTS,
      tracker,
      bar: withBar ? bar : null,
    };
    await putRoute(runtime, "spc_bar", "production", {
      version_id: "ver_bar_1",
      config: {
        ...routeConfig(visibility),
        sdk: { revision: `sdk-bar-${visibility}-${withBar}`, config: sdkConfig },
      },
      production_hostnames: ["bar.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [],
    });
  };
  await deploy(runtime, {
    spaceId: "spc_bar",
    versionId: "ver_bar_1",
    files: { "index.html": "<h1>Bar</h1>\n" },
    activate: {
      route_name: "production",
      config: routeConfig("private"),
      production_hostnames: ["bar.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const sdk = async () => {
    const response = await get(runtime, "bar.site.test", "/__spacefast/sdk.js");
    expect(response.status).toBe(200);
    return bootConfig(await response.text());
  };

  await activate("private", false);
  expect((await get(runtime, "bar.site.test", "/")).status).not.toBe(200);
  const today = await sdk();
  expect(today?.tracker).toBeUndefined();
  expect(consentPayload(today)).toMatchObject({
    src: RUNTIME_TRACKER_SCRIPT_PATH,
    banner: "gdpr",
    private: true,
  });
  expect(today?.collab?.module).toBe("https://cast.example.test/sdk/v2/collab.js");
  expect(today?.bar).toBeUndefined();

  await activate("private", true);
  const withBar = await sdk();
  expect(withBar?.bar).toEqual({
    frame: bar.frame_url,
    dashboard: bar.dashboard_url,
    module: "https://cast.example.test/sdk/v2/bar.js",
  });
  expect(consentPayload(withBar)?.site).toBe("pk_bar");
  expect(withBar?.collab?.module).toBe("https://cast.example.test/sdk/v2/collab.js");

  await activate("public", true);
  const open = await sdk();
  expect(open?.bar).toBeUndefined();
  expect(open?.collab?.module).toBe("https://cast.example.test/sdk/v2/collab.js");
  // A public Space's visitors can get the privacy bar; a private one's never do.
  expect(consentPayload(open)?.private).toBe(false);

  // The engine's sdk-modules.json names both module paths; runtime promotion
  // probes Cast for the same list.
  await activate("private", true);
  const modulesFile = path.join(runtime.engineRoot, "runtime/sdk-modules.json");
  writeFileSync(
    modulesFile,
    JSON.stringify({ bar: "/sdk/v9/bar.js", collab: "/sdk/v9/collab.js" }),
  );
  const listed = await sdk();
  expect(listed?.bar?.module).toBe("https://cast.example.test/sdk/v9/bar.js");
  expect(listed?.collab?.module).toBe("https://cast.example.test/sdk/v9/collab.js");

  // A broken list is a broken bundle: sdk.js loads nothing rather than guess.
  for (const broken of ['{"bar": "/sdk/v9/bar.js"}', "not json", null]) {
    if (broken === null) rmSync(modulesFile);
    else writeFileSync(modulesFile, broken);
    const response = await get(runtime, "bar.site.test", "/__spacefast/sdk.js");
    expect(response.status).toBe(200);
    expect(await response.text()).toBe("/* spacefast: injection off */\n");
  }
});

const sessionResponseSchema = z.object({ data: z.object({ bar: z.boolean().optional() }) });

test("on a public Space the bar loads only behind the sign-in marker, and only a member gets it", async () => {
  const runtime = await startRuntime({
    atomicData: { SPACEFAST_CAST_API_URL: "https://cast.example.test" },
  });
  runtimes.push(runtime);
  const host = "open-bar.site.test";
  const keyPair = generateKeyPairSync("ed25519");
  const issuer = visitorIssuer(keyPair.publicKey);
  const publicJwk = keyPair.publicKey.export({ format: "jwk" });
  const publicGrant = {
    id: "grt_open_bar_public",
    generation: 1,
    name: "Public",
    audience: { kind: "public" },
    resources: { include: ["/**"], exclude: [] },
    capabilities: ["page.view", "comments.read", "comments.write"],
    constraints: {},
    target: { kind: "live" },
    source: { kind: "managed", reference: "test:open-bar-public" },
  };
  const memberGrant = {
    id: "grt_open_bar_member",
    generation: 1,
    audience: { kind: "team", teamId: "team_open_bar" },
    resources: { include: ["/**"], exclude: [] },
    capabilities: ["page.view", "comments.read", "comments.write"],
    constraints: {},
    target: { kind: "live" },
    source: { kind: "system", reference: "test:open-bar-member" },
  };
  const personGrant = {
    ...memberGrant,
    id: "grt_open_bar_person",
    audience: { kind: "person", personId: "per_open_bar" },
    source: { kind: "system", reference: "test:open-bar-person" },
  };
  const domainGrant = {
    ...memberGrant,
    id: "grt_open_bar_domain",
    audience: { kind: "external", issuer: "spacefast-email-domain", subject: "bakecrew.test" },
    source: { kind: "system", reference: "test:open-bar-domain" },
  };
  const scheduledGrant = {
    ...memberGrant,
    id: "grt_open_bar_scheduled",
    audience: { kind: "external", issuer: "spacefast-email-domain", subject: "later.test" },
    constraints: { notBefore: new Date(Date.now() + 86_400_000).toISOString() },
    source: { kind: "system", reference: "test:open-bar-scheduled" },
  };
  const linkGrant = {
    ...memberGrant,
    id: "grt_open_bar_link",
    audience: { kind: "link", linkId: "lnk_open_bar" },
    source: { kind: "system", reference: "test:open-bar-link" },
  };
  const bar = {
    frame_url: "https://access.example.test/bar/spc_open_bar",
    dashboard_url: "https://my.example.test/spaces/spc_open_bar",
  };
  const activate = async (publicSpaces: boolean) => {
    const config = publicAccessConfig({ mode: "website", site_title: "Open bar" });
    config.visitor_issuer = "spacefast-api";
    config.visitor_jwks = {
      keys: [
        {
          kty: "OKP",
          crv: "Ed25519",
          kid: issuer.kid,
          alg: "EdDSA",
          use: "sig",
          x: publicJwk.x ?? "",
        },
      ],
    };
    config.session_version = 0;
    config.authorization = {
      generation: 1,
      sessionVersion: 0,
      fence: "none",
      acquireUrl: "https://api.spacefast.com/acquire/open-bar",
      spaceClaimed: true,
      teamId: "team_open_bar",
      membershipEpoch: 1,
      grants: [publicGrant, memberGrant, personGrant, domainGrant, scheduledGrant, linkGrant],
      accessPage: {
        displayName: "Open bar",
        accountUrl: "https://api.spacefast.com/v1/auth/oauth2/authorize",
        exchange: {
          passwordUrl: "https://api.spacefast.com/acquire/open-bar/password",
          tokenUrl: "https://api.spacefast.com/acquire/open-bar/token",
          emailUrl: "https://api.spacefast.com/acquire/open-bar/email",
          requestUrl: "https://api.spacefast.com/acquire/open-bar/request",
          logoutUrl: "https://api.spacefast.com/runtime/collaboration-sessions/revoke",
          commentsTicketUrl: "https://api.spacefast.com/runtime/comments/open-bar/ticket",
          credential: "runtime-comments-credential-0000000000000000000000000000",
        },
      },
    };
    config.sdk = {
      revision: `sdk-open-bar-${publicSpaces}`,
      config: {
        cast_api_base: "https://cast.example.test",
        cast_ws_url: "wss://cast.example.test/socket/websocket",
        cast_resource_key: "resource_open_bar",
        comments: LOCAL_COMMENTS,
        tracker: {
          src: RUNTIME_TRACKER_SCRIPT_PATH,
          endpoint: "https://beacon.example.test",
          key: "pk_open_bar",
          consent: "count",
        },
        bar: publicSpaces ? { ...bar, public_spaces: true } : bar,
      },
    };
    return config;
  };
  await deploy(runtime, {
    spaceId: "spc_open_bar",
    versionId: "ver_open_bar_1",
    files: { "index.html": "<!doctype html><title>Open</title><h1>Open</h1>" },
    serving: {
      config: {
        inject: {
          bodyEnd: ['<script defer src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>'],
        },
      },
    },
    activate: {
      route_name: "production",
      config: await activate(true),
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const sessionFor = async (authority: string) => {
    const now = Math.floor(Date.now() / 1000);
    const token = signEd25519Jwt(keyPair.privateKey, issuer.kid, {
      sub: authority,
      purpose: "handoff",
      grants: [authority],
      authorities: [authority],
      principal: "account:usr_open_bar",
      iss: "spacefast-api",
      aud: "spc_open_bar",
      host,
      sv: 0,
      generation: 1,
      spaceId: "spc_open_bar",
      sid: createHash("sha256").update(randomUUID()).digest("hex"),
      iat: now,
      nbf: now,
      exp: now + 300,
      jti: randomUUID(),
    });
    const callback = await redeemHandoff(runtime, host, token);
    expect(callback.status).toBe(303);
    const setCookies = callback.headers.getSetCookie();
    const pair = (line: string) => line.split(";")[0] ?? "";
    const cookie = setCookies.map(pair).join("; ");
    const documentCookie = setCookies
      .filter((line) => !/;\s*httponly/i.test(line))
      .map(pair)
      .join("; ");
    const response = await get(runtime, host, "/__spacefast/access/session", {
      headers: { cookie },
    });
    expect(response.status, await response.clone().text()).toBe(200);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    return { body: sessionResponseSchema.parse(await response.json()), cookie, documentCookie };
  };
  // Follow the SDK tag in the published document, including when its author
  // left the html, head, and body tags implicit.
  const document = await get(runtime, host, "/");
  expect(document.status).toBe(200);
  const sdkPaths: string[] = [];
  await new HTMLRewriter()
    .on("script[data-spacefast-sdk]", {
      element(script) {
        sdkPaths.push(script.getAttribute("src") ?? "");
      },
    })
    .transform(document)
    .text();
  expect(sdkPaths).toEqual(["/__spacefast/sdk.js"]);
  const sdkFor = async (cookie?: string) => {
    const response = await get(runtime, host, sdkPaths[0] ?? "", {
      headers: cookie ? { cookie } : {},
    });
    expect(response.status).toBe(200);
    return { body: await response.text(), cacheControl: response.headers.get("cache-control") };
  };
  const member = await sessionFor("member:mem_open_bar");
  const marker = member.documentCookie;
  expect(marker).toContain("spacefast_returning_dev=1");

  const anonymous = await sdkFor();
  for (const cookie of [member.documentCookie, member.cookie]) {
    expect(await sdkFor(cookie)).toEqual(anonymous);
  }
  expect(anonymous.cacheControl).toContain("public");
  expect(bootConfig(anonymous.body)?.bar?.public).toEqual({ marker: "spacefast_returning_dev=" });

  const page = (documentCookie: string, sessionCookie: string) =>
    bootSdkInPage(anonymous.body, {
      host,
      documentCookie,
      session: (path, fetchImpl) =>
        fetchImpl(`${runtime.baseUrl}${runtimeHttpPath(path)}`, {
          redirect: "manual",
          headers: { Connection: "close", Host: host, cookie: sessionCookie },
        }),
    });
  const withoutMarker = await page("", "");
  // A visitor sees the page as its author made it, with no Sign in of ours:
  // only the Comments this Space turned on.
  expect(withoutMarker.sessionReads).toBe(0);
  expect(withoutMarker.barState).toBeNull();
  expect(withoutMarker.added).toContain("https://cast.example.test/sdk/v2/collab.js");
  expect(withoutMarker.added).not.toContain("https://cast.example.test/sdk/v2/bar.js");
  const memberPage = await page(member.documentCookie, member.cookie);
  expect(memberPage.sessionReads).toBe(1);
  expect(memberPage.added).toContain("https://cast.example.test/sdk/v2/bar.js");
  expect(memberPage.added).not.toContain("https://cast.example.test/sdk/v2/collab.js");
  expect(memberPage.barState).toBe("frame_booting");

  expect(member.body.data.bar).toBe(true);
  const stranger = await sessionFor("external:grant.grt_open_bar_public");
  expect(stranger.body.data.bar).toBe(false);

  const strangerPage = await page(stranger.documentCookie, stranger.cookie);
  expect(strangerPage.sessionReads).toBe(1);
  // The consent script starts the tracker (t.js) once it knows the consent.
  expect(strangerPage.added).toEqual([
    `https://${host}/__spacefast/consent.js`,
    "https://cast.example.test/sdk/v2/collab.js",
  ]);
  expect(strangerPage.barState).toBeNull();
  const laterAuthority = `external:${createHash("sha256").update("spacefast-email-domain\0later.test").digest("hex")}`;
  expect((await sessionFor(laterAuthority)).body.data.bar).toBe(false);
  const domainAuthority = `external:${createHash("sha256").update("spacefast-email-domain\0bakecrew.test").digest("hex")}`;
  expect((await sessionFor(domainAuthority)).body.data.bar).toBe(true);
  expect((await sessionFor("person:per_open_bar")).body.data.bar).toBe(true);
  expect((await sessionFor("link:lnk_open_bar")).body.data.bar).toBe(false);
  const anonymousSession = await get(runtime, host, "/__spacefast/access/session");
  expect(await anonymousSession.json()).toEqual({ data: { state: "anonymous" } });

  await putRoute(runtime, "spc_open_bar", "production", {
    version_id: "ver_open_bar_1",
    config: await activate(false),
    production_hostnames: [host],
    noindex_production_hostnames: [],
    version_hostnames: [],
  });
  const off = await sdkFor();
  expect(bootConfig(off.body)?.bar).toBeUndefined();
  expect(bootConfig(off.body)?.collab?.module).toBe("https://cast.example.test/sdk/v2/collab.js");
});

async function bootSdkInPage(
  sdkBody: string,
  options: {
    host: string;
    documentCookie: string;
    session: (path: string, fetchImpl: typeof fetch) => Promise<Response>;
  },
) {
  const realFetch = globalThis.fetch;
  const view = new Window({
    url: `https://${options.host}/`,
    settings: {
      enableJavaScriptEvaluation: true,
      suppressInsecureJavaScriptEnvironmentWarning: true,
      disableJavaScriptFileLoading: true,
      handleDisabledFileLoadingAsSuccess: true,
    },
  });
  for (const pair of options.documentCookie.split("; ").filter(Boolean)) {
    view.document.cookie = pair;
  }
  let sessionReads = 0;
  Object.defineProperty(view, "fetch", {
    configurable: true,
    value: async (input: string | URL) => {
      const url = new URL(String(input), `https://${options.host}/`);
      if (url.pathname === "/__spacefast/session") sessionReads += 1;
      return options.session(url.pathname, realFetch);
    },
  });
  const scripts = () =>
    [...view.document.querySelectorAll("script")].map((script) => script.src).filter(Boolean);
  try {
    const script = view.document.createElement("script");
    script.textContent = sdkBody;
    view.document.head.appendChild(script);
    const settled = () =>
      scripts().some((src) => /\/sdk\/v\d+\/(?:collab|bar)\.js$/.test(src)) ||
      view.document.querySelector("spacefast-bar[data-sf-bar]") !== null;
    const deadline = Date.now() + 5_000;
    while (!settled() && Date.now() < deadline) {
      await new Promise((resolve) => view.setTimeout(resolve, 10));
    }
    if (!settled()) throw new Error("sdk.js did not boot");
    const bar = view.document.querySelector("spacefast-bar");
    return {
      added: scripts(),
      sessionReads,
      barState: bar instanceof view.HTMLElement ? (bar.dataset["sfBar"] ?? null) : null,
    };
  } finally {
    await view.happyDOM.abort();
  }
}

test("only named routes are public under the private platform namespaces", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);

  const denied = await Promise.all(
    ["/__spacefast/private.js", "/__zero/unknown", "/__first/client.js"].map(async (path) => {
      const response = await get(runtime, SITE, path);
      return { path, status: response.status, body: await response.text() };
    }),
  );
  for (const response of denied) expect(response.status, response.path).toBe(403);
  expect(new Set(denied.map((response) => response.body)).size).toBe(1);
});

test("a routing rule cannot rewrite the reserved SDK route onto tenant bytes", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);

  const accessConfig = publicAccessConfig({ mode: "website", site_title: "Hijack" });
  accessConfig.sdk = { revision: "sdk-hijack-1", config: {} };
  await deploy(runtime, {
    spaceId: "spc_sdk_rule",
    versionId: "ver_sdk_rule_1",
    files: {
      "index.html": '<h1>Hijack</h1><script src="/__spacefast/sdk.js"></script>\n',
      "my-own.js": TENANT_JS,
      "__zeroish/page.html": "<h1>ordinary</h1>\n",
      _redirects: [
        "/__spacefast/sdk.js /my-own.js 200",
        "/__zeroish/page /__zeroish/page.html 200!",
        "/moved /index.html 301",
      ].join("\n"),
    },
    activate: {
      route_name: "production",
      config: accessConfig,
      production_hostnames: [SITE],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  const sdk = await get(runtime, SITE, "/__spacefast/sdk.js");
  expect(sdk.status).toBe(200);
  const body = await sdk.text();
  expect(body).not.toContain(TENANT_MARKER);
  expect(bootConfig(body)).toEqual({
    reload: { preview: "spacefast_tag_preview" },
    runtime: { live: true, brand: "Spacefast" },
  });

  const nearMiss = await get(runtime, SITE, "/__zeroish/page");
  expect(nearMiss.status).toBe(200);
  expect(await nearMiss.text()).toBe("<h1>ordinary</h1>\n");

  const moved = await get(runtime, SITE, "/moved");
  expect(moved.status).toBe(301);
  expect(moved.headers.get("location")).toBe("/index.html");
});

test("sdk.js and t.js carry each module only while the plan has it on, per version and surface", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const host = "plan.site.test";
  const versionHost = "plan--v1.site.test";
  const TAG_BODY = "window.__planTagBody=1;";
  const tracker = {
    src: RUNTIME_TRACKER_SCRIPT_PATH,
    endpoint: "https://beacon.example.test",
    key: "pk_plan",
  };
  const routeBody = (plan: RouteInjectionPlan | undefined) => {
    const config = publicAccessConfig(
      { mode: "website", site_title: "Plan" },
      "live_and_all_versions",
    );
    const section = {
      revision: `sdk-plan-${JSON.stringify(plan ?? null).length}`,
      config: { tracker },
      body: TAG_BODY,
    };
    config.sdk = plan ? { ...section, injection: true, plan } : section;
    return {
      version_id: "ver_plan_1",
      config,
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [{ hostname: versionHost, version_id: "ver_plan_1" }],
    };
  };
  await deploy(runtime, {
    spaceId: "spc_plan",
    versionId: "ver_plan_1",
    files: { "index.html": "<h1>Plan</h1>\n" },
    activate: { route_name: "production", ...routeBody(undefined) },
  });
  const sdk = async (on: string, query = "") =>
    (await get(runtime, on, `/__spacefast/sdk.js${query}`)).text();

  await putRoute(
    runtime,
    "spc_plan",
    "production",
    routeBody({
      v: 1,
      default: { mode: "on", items: { "tags-dynamic": true, tracker: ["live"] } },
      versions: {},
    }),
  );
  const live = await sdk(host);
  expect(live).toContain(TAG_BODY);
  expect(consentPayload(bootConfig(live))?.site).toBe("pk_plan");
  expect(bootConfig(live)?.reload).toBeUndefined();
  expect(bootConfig(await sdk(host, "?preview=tok_plan"))?.scripts).toBeUndefined();
  const version = await sdk(versionHost);
  expect(version).toContain(TAG_BODY);
  expect(consentPayload(bootConfig(version))).toBeUndefined();

  await putRoute(
    runtime,
    "spc_plan",
    "production",
    routeBody({
      v: 1,
      default: { mode: "on", items: { "tags-dynamic": true, tracker: ["live"], review: true } },
      versions: { ver_plan_1: { mode: "off", items: {} } },
    }),
  );
  for (const on of [host, versionHost]) {
    const response = await get(runtime, on, "/__spacefast/sdk.js");
    expect(response.status).toBe(200);
    expect(response.headers.get("content-type")).toBe("application/javascript; charset=utf-8");
    expect(await response.text()).toBe("/* spacefast: injection off */\n");
  }
  const trackerScript = await get(runtime, host, RUNTIME_TRACKER_SCRIPT_PATH);
  expect(trackerScript.status).toBe(200);
  expect(await trackerScript.text()).toBe("/* No Spacefast analytics here. */\n");

  await putRoute(runtime, "spc_plan", "production", routeBody(undefined));
  const legacy = await sdk(host);
  expect(legacy).toContain(TAG_BODY);
  expect(consentPayload(bootConfig(legacy))?.site).toBe("pk_plan");
  expect(bootConfig(legacy)?.reload).toEqual({ preview: "spacefast_tag_preview" });
  expect(bootConfig(await sdk(versionHost))?.reload).toEqual({
    preview: "spacefast_tag_preview",
    review: true,
  });
});

test("a default public live Space gets 0 bytes of Spacefast JavaScript", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const host = "zero-bytes.site.test";
  const versionHost = "zero-bytes--v1.site.test";
  const config = publicAccessConfig(
    { mode: "website", site_title: "Zero" },
    "live_and_all_versions",
  );
  config.sdk = { revision: "sdk-zero", config: {} };
  await deploy(runtime, {
    spaceId: "spc_zero_bytes",
    versionId: "ver_zero_bytes_1",
    files: { "index.html": "<html><head><title>Zero</title></head><h1>Zero</h1></html>\n" },
    serving: {
      config: {
        inject: {
          bodyEnd: ['<script async src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>'],
        },
      },
    },
    activate: {
      route_name: "production",
      config,
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [{ hostname: versionHost, version_id: "ver_zero_bytes_1" }],
    },
  });
  const page = await (await get(runtime, host, "/")).text();
  expect(page).toContain("<h1>Zero</h1>");
  expect(page).not.toContain("<script");
  const sdk = await get(runtime, host, "/__spacefast/sdk.js");
  expect(bootConfig(await sdk.text())).toEqual({
    reload: { preview: "spacefast_tag_preview" },
    runtime: { live: true, brand: "Spacefast" },
  });
  const versionPage = await (await get(runtime, versionHost, "/")).text();
  expect(versionPage).toContain('src="/__spacefast/sdk.js"');
  expect(
    bootConfig(await (await get(runtime, versionHost, "/__spacefast/sdk.js")).text())?.reload,
  ).toEqual({ preview: "spacefast_tag_preview", review: true });

  config.sdk = {
    revision: "sdk-zero-tracker",
    config: {
      tracker: {
        src: RUNTIME_TRACKER_SCRIPT_PATH,
        endpoint: "https://beacon.example.test",
        key: "pk_zero",
      },
    },
  };
  await putRoute(runtime, "spc_zero_bytes", "production", {
    version_id: "ver_zero_bytes_1",
    config,
    production_hostnames: [host],
    noindex_production_hostnames: [],
    version_hostnames: [{ hostname: versionHost, version_id: "ver_zero_bytes_1" }],
  });
  const tracked = await (await get(runtime, host, "/")).text();
  expect(tracked).toContain('src="/__spacefast/sdk.js"');
  expect(
    consentPayload(bootConfig(await (await get(runtime, host, "/__spacefast/sdk.js")).text()))
      ?.site,
  ).toBe("pk_zero");
});

test("Comments boots only while the plan has it on", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const host = "plan-comments.site.test";
  const accessPage = {
    displayName: "Plan comments",
    accountUrl: null,
    exchange: {
      passwordUrl: "https://api.spacefast.com/acquire/plan-comments/password",
      requestUrl: "https://api.spacefast.com/acquire/plan-comments/request",
      commentsTicketUrl: "https://api.spacefast.com/runtime/comments/plan-comments/ticket",
      credential: "runtime-comments-credential-0000000000000000000000000000",
    },
  };
  const routeBody = (items: Record<string, boolean>) => {
    const { authorization, ...config } = publicAccessConfig({}, "live_and_all_versions");
    const plan: RouteInjectionPlan = { v: 1, default: { mode: "on", items }, versions: {} };
    const sdk = {
      revision: `sdk-plan-comments-${Object.keys(items).length}`,
      config: {
        cast_api_base: "https://cast.example.test",
        cast_ws_url: "wss://cast.example.test/socket/websocket",
        cast_resource_key: "resource_plan",
        comments: LOCAL_COMMENTS,
      },
      injection: true,
      plan,
    };
    return {
      version_id: "ver_plan_comments_1",
      config: { ...config, authorization: Object.assign({}, authorization, { accessPage }), sdk },
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    };
  };
  await deploy(runtime, {
    spaceId: "spc_plan_comments",
    versionId: "ver_plan_comments_1",
    files: { "index.html": "<h1>Comments</h1>\n" },
    activate: { route_name: "production", ...routeBody({ comments: true }) },
  });
  const comments = async () => {
    const sdk = await (await get(runtime, host, "/__spacefast/sdk.js")).text();
    const manifest = collabManifestSchema.parse(
      await (await get(runtime, host, RUNTIME_COLLAB_MANIFEST_PATH)).json(),
    );
    return {
      loader: sdk.includes("https://cast.example.test/sdk/v2/collab.js"),
      cast: manifest.cast,
      ticketUrl: manifest.ticketUrl,
    };
  };

  expect(await comments()).toEqual({
    loader: true,
    cast: { wsUrl: "wss://cast.example.test/socket/websocket", resourceKey: "resource_plan" },
    ticketUrl: `http://${host}/__spacefast/comments/ticket`,
  });

  await putRoute(runtime, "spc_plan_comments", "production", routeBody({ "tags-dynamic": true }));
  expect(await comments()).toEqual({ loader: false, cast: null, ticketUrl: null });
});

test("a pinned mount's page follows its own version, while sdk.js and t.js follow the host's", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const host = "pinned-mount.site.test";
  const hostVersion = "ver_pinned_host";
  const pinnedVersion = "ver_pinned_mount";
  const BAKED_SDK = '<script async src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>';
  const config = publicAccessConfig({ mode: "website" }, "live_and_all_versions");
  config.sdk = {
    revision: "sdk-pinned-1",
    config: {
      tracker: {
        src: RUNTIME_TRACKER_SCRIPT_PATH,
        endpoint: "https://beacon.example.test",
        key: "pk_pinned",
      },
    },
    body: "window.__pinnedTagBody=1;",
  };
  const page = (versionId: string) => ({
    "index.html": `<html><head><title>${versionId}</title></head><body>${versionId}</body></html>`,
  });
  await deploy(runtime, {
    spaceId: "spc_pinned",
    versionId: pinnedVersion,
    files: page(pinnedVersion),
    serving: { config: { inject: { bodyEnd: [BAKED_SDK] } } },
  });
  await deploy(runtime, {
    spaceId: "spc_pinned",
    versionId: hostVersion,
    files: page(hostVersion),
    serving: { config: { inject: {}, platform_injection: false } },
    activate: {
      route_name: "production",
      version_id: hostVersion,
      config,
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  prependHostRoutes(runtime, host, [
    {
      location: "/pinned",
      route_action: { action: "serve", version_id: pinnedVersion, target_prefix: "/" },
    },
  ]);

  const mounted = await (await get(runtime, host, "/pinned/")).text();
  expect(mounted).toContain(pinnedVersion);
  expect(mounted).toContain('data-spacefast-sdk="v1"');
  const root = await (await get(runtime, host, "/")).text();
  expect(root).toContain(hostVersion);
  expect(root).not.toContain("data-spacefast-sdk");

  expect(await (await get(runtime, host, "/__spacefast/sdk.js")).text()).toBe(
    "/* spacefast: injection off */\n",
  );
  expect(await (await get(runtime, host, RUNTIME_TRACKER_SCRIPT_PATH)).text()).toBe(
    "/* No Spacefast analytics here. */\n",
  );
});

test("sdk.js applies per-Space brand override and white-label Space Bar config without dashboard URL", async () => {
  const runtime = await startRuntime({
    atomicData: { SPACEFAST_CAST_API_URL: "https://cast.example.test" },
  });
  runtimes.push(runtime);
  const host = "partner-wl-sdk.site.test";
  const config = {
    ...publicAccessConfig({ mode: "website", site_title: "Partner App" }),
    brand: {
      name: "Acme Cloud",
      helpUrl: "https://acme.example/help",
      fonts: [],
    },
  };
  config.sdk = {
    revision: "sdk-wl-bar-1",
    config: {
      cast_api_base: "https://cast.example.test",
      bar: {
        frame_url: "https://handoff.acme.example/bar/spc_wl_sdk",
        dashboard_url: null,
        public_spaces: true,
        white_label: true,
        brand_name: "Acme Cloud",
        brand_logo: "https://cdn.acme.example/logo.svg",
      },
    },
  };
  await deploy(runtime, {
    spaceId: "spc_wl_sdk",
    versionId: "ver_wl_sdk_1",
    files: { "index.html": "<html><head><title>Partner</title></head><body>Hi</body></html>\n" },
    activate: {
      route_name: "production",
      config,
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  const response = await get(runtime, host, "/__spacefast/sdk.js");
  expect(response.status).toBe(200);
  const booted = bootConfig(await response.text());
  expect(booted?.runtime).toEqual({ live: true, brand: "Acme Cloud" });
  expect(booted?.bar).toEqual({
    frame: "https://handoff.acme.example/bar/spc_wl_sdk",
    module: "https://cast.example.test/sdk/v2/bar.js",
    whiteLabel: true,
    brandName: "Acme Cloud",
    brandLogo: "https://cdn.acme.example/logo.svg",
    public: { marker: "spacefast_returning_dev=" },
  });
});

test("broadly public protected Space keeps shared edge caching for anonymous SDK and tracker fetches", async () => {
  const runtime = await startRuntime({
    atomicData: { SPACEFAST_CAST_API_URL: "https://cast.example.test" },
  });
  runtimes.push(runtime);
  const host = "broad-public-sdk.site.test";
  const keyPair = generateKeyPairSync("ed25519");
  const issuer = visitorIssuer(keyPair.publicKey);
  const publicJwk = keyPair.publicKey.export({ format: "jwk" });
  const config = publicAccessConfig({ mode: "website" }, "live_and_all_versions");
  config.visitor_issuer = "spacefast-api";
  config.visitor_jwks = {
    keys: [
      {
        kty: "OKP",
        crv: "Ed25519",
        kid: issuer.kid,
        alg: "EdDSA",
        use: "sig",
        x: publicJwk.x ?? "",
      },
    ],
  };
  config.session_version = 0;
  config.authorization = {
    generation: 1,
    sessionVersion: 0,
    fence: "none",
    acquireUrl: "https://access.spacefast.test/acquire/broad-public-sdk",
    spaceClaimed: true,
    grants: [
      {
        id: "grt_site_public",
        generation: 1,
        audience: { kind: "public" },
        resources: { include: ["/**"], exclude: ["/secret/**"] },
        capabilities: ["page.view"],
        constraints: {},
        target: { kind: "live" },
        source: { kind: "system", reference: "test:site-public-with-carveout" },
      },
    ],
    accessPage: {
      displayName: "Broad Public SDK",
      accountUrl: null,
      exchange: null,
    },
  };
  config.sdk = {
    revision: "sdk-broad-public-1",
    config: {
      tracker: {
        src: RUNTIME_TRACKER_SCRIPT_PATH,
        endpoint: "https://beacon.example.test",
        key: "pk_broad_public",
      },
    },
    body: "window.__broadPublicTag=1;",
  };
  await deploy(runtime, {
    spaceId: "spc_broad_public",
    versionId: "ver_broad_public_1",
    files: {
      "index.html":
        '<html><head><title>Public</title></head><body><script src="/__spacefast/sdk.js"></script></body></html>\n',
      "secret/index.html": "<h1>Secret</h1>\n",
    },
    activate: {
      route_name: "production",
      config,
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  // The carve-out stays protected.
  expect((await get(runtime, host, "/secret/")).status).toBe(403);

  // Anonymous SDK and tracker fetches with Sec-Fetch-Dest + same-origin Referer
  // are already unconditionally admitted on their own path, so they keep the
  // shared edge-cache policy instead of being forced to private, no-store.
  for (const [subresourcePath, dest] of [
    ["/__spacefast/sdk.js", "script"],
    [RUNTIME_TRACKER_SCRIPT_PATH, "script"],
  ] as const) {
    const res = await get(runtime, host, subresourcePath, {
      headers: {
        referer: `https://${host}/`,
        "sec-fetch-dest": dest,
        "sec-fetch-site": "same-origin",
      },
    });
    expect(res.status, subresourcePath).toBe(200);
    expect(res.headers.get("cache-control"), subresourcePath).not.toContain("private");
    expect(res.headers.get("cache-control"), subresourcePath).not.toContain("no-store");
    expect(res.headers.get("a8c-edge-cache"), subresourcePath).not.toBe("no-cache");
  }
});

test("runtime session projects exact per-role capabilities, clears returning marker for non-bar accounts on public Spaces, and relays standalone stats/notices exchanges", async () => {
  const upstreamCalls: Array<{ path: string }> = [];
  const upstream = Bun.serve({
    port: 0,
    hostname: "127.0.0.1",
    async fetch(req) {
      const url = new URL(req.url);
      await req.text();
      upstreamCalls.push({ path: url.pathname });
      if (url.pathname.endsWith("/stats/caps/session")) {
        return Response.json({
          data: {
            spaceId: "spc_caps",
            spaceName: "Caps",
            telemetry: {
              token: "tok_stats",
              expiresAt: "2027-01-01T00:00:00.000Z",
              url: "https://api.example.test/v1/spaces/spc_caps/telemetry/query",
            },
            live: null,
            analyticsProfile: null,
          },
        });
      }
      if (url.pathname.endsWith("/notices/caps/ticket")) {
        return Response.json({
          data: {
            expiresAt: "2027-01-01T00:00:00.000Z",
            versionId: "ver_caps_1",
            cast: { resource: "res_caps", wsUrl: "wss://cast.example.test/socket/websocket" },
            notice: { token: "tok_notice", room: "spacefast:space:spc_caps:notices" },
          },
        });
      }
      return new Response("not found", { status: 404 });
    },
  });

  const runtime = await startRuntime();
  const keyPair = generateKeyPairSync("ed25519");
  const publicJwk = keyPair.publicKey.export({ format: "jwk" });
  const issuer = {
    kid: "kid-caps-1",
    publicKey: { kty: "OKP", crv: "Ed25519", x: String(publicJwk.x) },
  };
  const host = "caps.site.test";
  const branchHost = "staging--caps.site.test";
  const apiBase = `http://127.0.0.1:${upstream.port}`;

  const config = publicAccessConfig({ mode: "website", site_title: "Caps" });
  config.visitor_issuer = "spacefast-api";
  config.visitor_jwks = {
    keys: [
      {
        kty: "OKP",
        crv: "Ed25519",
        kid: issuer.kid,
        alg: "EdDSA",
        use: "sig",
        x: publicJwk.x ?? "",
      },
    ],
  };
  config.session_version = 0;
  config.authorization = {
    generation: 1,
    sessionVersion: 0,
    fence: "none",
    acquireUrl: `${apiBase}/acquire/caps`,
    spaceClaimed: true,
    teamId: "team_caps",
    membershipEpoch: 1,
    grants: [
      {
        id: "grt_caps_public",
        generation: 1,
        audience: { kind: "public" },
        resources: { include: ["/**"], exclude: [] },
        capabilities: ["page.view"],
        constraints: {},
        target: { kind: "live" },
        source: { kind: "system", reference: "public" },
      },
      {
        id: "grt_caps_team_live",
        generation: 1,
        audience: { kind: "team", teamId: "team_caps" },
        resources: { include: ["/**"], exclude: [] },
        capabilities: [
          "page.view",
          "comments.read",
          "comments.write",
          "content.publish",
          "access.manage",
        ],
        constraints: {},
        target: { kind: "live" },
        source: { kind: "system", reference: "team-live" },
      },
      {
        id: "grt_caps_team_branch",
        generation: 1,
        audience: { kind: "team", teamId: "team_caps" },
        resources: { include: ["/**"], exclude: [] },
        capabilities: [
          "page.view",
          "comments.read",
          "comments.write",
          "content.publish",
          "access.manage",
        ],
        constraints: {},
        target: { kind: "branch", branch: "staging" },
        source: { kind: "system", reference: "team-branch" },
      },
      {
        id: "grt_caps_whole_editor",
        generation: 1,
        audience: { kind: "person", personId: "per_whole_editor" },
        resources: { include: ["/**"], exclude: [] },
        capabilities: ["page.view", "content.publish"],
        constraints: {},
        target: { kind: "live" },
        source: { kind: "system", reference: "whole-editor" },
      },
      {
        id: "grt_caps_docs_editor",
        generation: 1,
        audience: { kind: "person", personId: "per_docs_editor" },
        resources: { include: ["/docs/**"], exclude: [] },
        capabilities: ["page.view", "content.publish"],
        constraints: {},
        target: { kind: "live" },
        source: { kind: "system", reference: "docs-editor" },
      },
      {
        id: "grt_caps_home_editor",
        generation: 1,
        audience: { kind: "person", personId: "per_home_editor" },
        resources: { include: ["/"], exclude: [] },
        capabilities: ["page.view", "content.publish"],
        constraints: {},
        target: { kind: "live" },
        source: { kind: "system", reference: "home-editor" },
      },
      {
        id: "grt_caps_viewer",
        generation: 1,
        audience: { kind: "person", personId: "per_viewer" },
        resources: { include: ["/**"], exclude: [] },
        capabilities: ["page.view"],
        constraints: {},
        target: { kind: "live" },
        source: { kind: "system", reference: "viewer" },
      },
    ],
    accessPage: {
      displayName: "Caps",
      accountUrl: `${apiBase}/v1/auth/oauth2/authorize`,
      exchange: {
        passwordUrl: `${apiBase}/acquire/caps/password`,
        tokenUrl: `${apiBase}/acquire/caps/token`,
        emailUrl: `${apiBase}/acquire/caps/email`,
        requestUrl: `${apiBase}/acquire/caps/request`,
        logoutUrl: `${apiBase}/runtime/collaboration-sessions/revoke`,
        commentsTicketUrl: `${apiBase}/runtime/comments/caps/ticket`,
        statsSessionUrl: `${apiBase}/runtime/stats/caps/session`,
        noticesTicketUrl: `${apiBase}/runtime/notices/caps/ticket`,
        credential: "runtime-caps-credential-0000000000000000000000000000",
      },
    },
  };
  config.sdk = {
    revision: "sdk-caps-1",
    config: {
      cast_api_base: "https://cast.example.test",
      cast_ws_url: "wss://cast.example.test/socket/websocket",
      cast_resource_key: "res_caps",
      comments: {
        ...LOCAL_COMMENTS,
        live: false,
        preview: true,
      },
      tracker: {
        src: RUNTIME_TRACKER_SCRIPT_PATH,
        endpoint: "https://beacon.example.test",
        key: "pk_caps",
        consent: "count",
      },
      bar: {
        frame_url: "https://access.spacefast.test/bar/spc_caps",
        dashboard_url: "https://my.spacefast.test/spaces/spc_caps",
        public_spaces: true,
      },
    },
  };

  try {
    await deploy(runtime, {
      spaceId: "spc_caps",
      versionId: "ver_caps_1",
      files: {
        "index.html": "<!doctype html><h1>Home</h1>",
        "docs/index.html": "<!doctype html><h1>Docs</h1>",
      },
      activate: {
        route_name: "production",
        config,
        production_hostnames: [host],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });

    const redeemFor = async (
      targetHost: string,
      authority: string,
      principal = "account:usr_caps",
    ) => {
      const now = Math.floor(Date.now() / 1000);
      const token = signEd25519Jwt(keyPair.privateKey, issuer.kid, {
        sub: authority,
        purpose: "handoff",
        grants: [authority],
        authorities: [authority],
        principal,
        iss: "spacefast-api",
        aud: "spc_caps",
        host: targetHost,
        sv: 0,
        generation: 1,
        spaceId: "spc_caps",
        sid: createHash("sha256").update(randomUUID()).digest("hex"),
        iat: now,
        nbf: now,
        exp: now + 300,
        jti: randomUUID(),
      });
      const callback = await redeemHandoff(runtime, targetHost, token);
      expect(callback.status, await callback.clone().text()).toBe(303);
      const setCookies = callback.headers.getSetCookie();
      const cookie = setCookies.map((line) => line.split(";")[0] ?? "").join("; ");
      return { cookie, setCookies };
    };

    const readSession = async (targetHost: string, cookie: string, pagePath = "/") => {
      const res = await get(
        runtime,
        targetHost,
        `/__spacefast/session?path=${encodeURIComponent(pagePath)}`,
        { headers: { cookie } },
      );
      expect(res.status, await res.clone().text()).toBe(200);
      return {
        body: spaceAccessSessionResponseSchema.parse(await res.json()).data,
        setCookies: res.headers.getSetCookie(),
      };
    };

    // 1. Owning-team Manager on live with Comments=previews: Stats ON, Comments OFF, Share ON, Notices ON.
    const team = await redeemFor(host, "member:mem_caps");
    expect(team.setCookies.some((c) => c.startsWith("spacefast_returning_dev=1"))).toBe(true);
    const teamSession = await readSession(host, team.cookie, "/");
    expect(teamSession.body).toMatchObject({
      state: "authenticated",
      bar: true,
      surface: "live",
      role: "manager",
      capabilities: { share: true, comments: false, stats: true, content: false, notices: true },
    });

    // 2. Whole-Space Editor gets Stats ON, Share OFF, Notices OFF.
    const wholeEditor = await redeemFor(host, "person:per_whole_editor");
    expect((await readSession(host, wholeEditor.cookie, "/")).body).toMatchObject({
      bar: true,
      role: "editor",
      capabilities: { share: false, comments: false, stats: true, content: false, notices: false },
    });

    // 3. Path-scoped Editor (/docs/**) and homepage-only Editor (/) are not whole-Space
    // editors: Stats stays OFF everywhere and bar role stays "viewer".
    const docsEditor = await redeemFor(host, "person:per_docs_editor");
    expect((await readSession(host, docsEditor.cookie, "/docs/")).body).toMatchObject({
      bar: true,
      role: "viewer",
      capabilities: { share: false, comments: false, stats: false, content: false, notices: false },
    });
    expect((await readSession(host, docsEditor.cookie, "/")).body).toMatchObject({
      bar: true,
      role: "viewer",
      capabilities: { share: false, comments: false, stats: false, content: false, notices: false },
    });
    const homeEditor = await redeemFor(host, "person:per_home_editor");
    expect((await readSession(host, homeEditor.cookie, "/")).body).toMatchObject({
      bar: true,
      role: "viewer",
      capabilities: { share: false, comments: false, stats: false, content: false, notices: false },
    });

    // 4. Viewer gets bar=true (invited person) with all action pills false.
    const viewer = await redeemFor(host, "person:per_viewer");
    expect((await readSession(host, viewer.cookie, "/")).body).toMatchObject({
      bar: true,
      role: "viewer",
      capabilities: { share: false, comments: false, stats: false, content: false, notices: false },
    });

    // 5. Signed-in stranger on public Space with Comments off: callback does NOT
    // set returning marker, and `/session` clears a stale returning marker.
    const stranger = await redeemFor(host, "external:grant.grt_caps_public");
    expect(stranger.setCookies.some((c) => c.startsWith("spacefast_returning_dev=1"))).toBe(false);
    const strangerSession = await readSession(
      host,
      `${stranger.cookie}; spacefast_returning_dev=1`,
      "/",
    );
    expect(strangerSession.body).toMatchObject({ state: "authenticated", bar: false });
    expect(strangerSession.setCookies.some((c) => c.includes("spacefast_returning_dev=;"))).toBe(
      true,
    );

    // 6. Standalone `/__spacefast/stats/session` and `/__spacefast/notices/ticket`:
    // cross-origin is rejected with 401, anonymous same-origin is rejected with 403,
    // and authenticated account same-origin POSTs relay cleanly to upstream.
    const sameOriginHeaders = { origin: `http://${host}`, "sec-fetch-site": "same-origin" };
    const crossOriginStats = await get(runtime, host, RUNTIME_STATS_SESSION_PATH, {
      method: "POST",
    });
    expect(crossOriginStats.status).toBe(401);
    const anonStats = await get(runtime, host, RUNTIME_STATS_SESSION_PATH, {
      method: "POST",
      headers: sameOriginHeaders,
    });
    expect(anonStats.status).toBe(403);
    const anonNotices = await get(runtime, host, RUNTIME_NOTICES_TICKET_PATH, {
      method: "POST",
      headers: sameOriginHeaders,
    });
    expect(anonNotices.status).toBe(403);

    const authStats = await get(runtime, host, RUNTIME_STATS_SESSION_PATH, {
      method: "POST",
      headers: { ...sameOriginHeaders, cookie: team.cookie },
    });
    expect(authStats.status, await authStats.clone().text()).toBe(200);
    expect(await authStats.json()).toMatchObject({ data: { spaceId: "spc_caps" } });

    const authNotices = await get(runtime, host, RUNTIME_NOTICES_TICKET_PATH, {
      method: "POST",
      headers: { ...sameOriginHeaders, cookie: team.cookie },
    });
    expect(authNotices.status, await authNotices.clone().text()).toBe(200);
    expect(await authNotices.json()).toMatchObject({
      data: { notice: { token: "tok_notice" } },
    });
    expect(upstreamCalls.map((call) => call.path)).toEqual([
      "/runtime/stats/caps/session",
      "/runtime/notices/caps/ticket",
    ]);

    // 7. Same Manager on branch alias: surface="branch", Comments ON (previews), Stats OFF, Notices OFF!
    await putRoute(runtime, "spc_caps", "staging", {
      version_id: "ver_caps_1",
      config,
      production_hostnames: [branchHost],
      noindex_production_hostnames: [branchHost],
      version_hostnames: [],
    });
    const branchTeam = await redeemFor(branchHost, "member:mem_caps");
    const branchSession = await readSession(branchHost, branchTeam.cookie, "/");
    expect(branchSession.body).toMatchObject({
      state: "authenticated",
      bar: true,
      surface: "branch",
      role: "manager",
      capabilities: { share: true, comments: true, stats: false, content: false, notices: false },
    });
  } finally {
    upstream.stop(true);
    await runtime.stop();
  }
});

test("sdk.js prints a version's own entries only on the hosts that serve that version", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const host = "file-tags.site.test";
  const v1Host = "file-tags--v1.site.test";
  const v2Host = "file-tags--v2.site.test";
  const TAG_BODY = "window.__spaceTagBody=1;";
  const PART = '(window.__spacefast = window.__spacefast || {}).fileEntries = {"tags":[]};';
  const route = (versionId: string) => {
    const config = publicAccessConfig(
      { mode: "website", site_title: "File tags" },
      "live_and_all_versions",
    );
    config.sdk = { revision: "sdk-file-tags", config: {}, body: TAG_BODY, injection: true };
    return {
      version_id: versionId,
      config,
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [
        { hostname: v1Host, version_id: "ver_file_tags_1" },
        { hostname: v2Host, version_id: "ver_file_tags_2" },
      ],
    };
  };
  const serving = (entries?: string) => ({
    config: { index: false, listing: false, viewer: false, fallback: null, entries },
  });
  await deploy(runtime, {
    spaceId: "spc_file_tags",
    versionId: "ver_file_tags_1",
    files: { "index.html": "<h1>One</h1>\n" },
    serving: serving(),
    activate: { route_name: "production", ...route("ver_file_tags_1") },
  });
  await deploy(runtime, {
    spaceId: "spc_file_tags",
    versionId: "ver_file_tags_2",
    files: { "index.html": "<h1>Two</h1>\n" },
    serving: serving(PART),
    activate: { route_name: "production", ...route("ver_file_tags_2") },
  });
  const sdk = async (on: string) => (await get(runtime, on, "/__spacefast/sdk.js")).text();

  for (const on of [host, v2Host]) {
    const body = await sdk(on);
    expect(body).toContain(PART);
    expect(body.indexOf(PART)).toBeLessThan(body.indexOf(TAG_BODY));
  }
  const older = await sdk(v1Host);
  expect(older).toContain(TAG_BODY);
  expect(older).not.toContain("fileEntries");
});
