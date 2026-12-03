import { afterAll, beforeAll, expect, test } from "bun:test";
import { createHash, generateKeyPairSync, randomBytes, randomUUID } from "node:crypto";
import { existsSync, readdirSync, renameSync } from "node:fs";
import path from "node:path";

import { eq } from "drizzle-orm";

import { spaces } from "../../apps/control-plane/src/db/schema/core.js";
import { collabManifestSchema } from "../../packages/common/src/contracts/collab-manifest.ts";
import { DEFAULT_PAGE_TEMPLATES, expandPageHtml } from "../../packages/common/src/utils/pages.ts";
import {
  RUNTIME_ACCESS_SESSION_PATH,
  RUNTIME_COLLAB_MANIFEST_PATH,
} from "../../packages/common/src/utils/runtime-paths.ts";
import {
  DASHBOARD_ORIGIN,
  deploy,
  get,
  problemDocument,
  putRoute,
  signEd25519Jwt,
  spaceRoot,
  startRuntime,
  type Runtime,
  visitorIssuer,
} from "./harness.ts";

function landHandoff(rt: Runtime, host: string, token: string, returnTo: string, cookie?: string) {
  return get(
    rt,
    host,
    `/__spacefast/in/${encodeURIComponent(token)}?return=${encodeURIComponent(returnTo)}`,
    cookie ? { headers: { cookie } } : {},
  );
}

let runtime: Runtime;
let exchange: ReturnType<typeof Bun.serve>;
let exchangeOrigin = "";

const LANES_HOST = "lanes.access-page.test";
const LANES_SPACE = "spc_access_page_lanes";
const LANES_VERSION = "ver_access_page_lanes";
const SILENT_HOST = "silent.access-page.test";
const SILENT_SPACE = "spc_access_page_silent";
const SILENT_VERSION = "ver_access_page_silent";
const PUBLIC_HOST = "public-account.access-page.test";
const PUBLIC_SPACE = "spc_access_page_public_account";
const PUBLIC_VERSION = "ver_access_page_public_account";
const PUBLIC_GRANT = "grt_public_account";
const PUBLIC_AUTHORITY = `external:grant.${PUBLIC_GRANT}`;
const CHAIN_HOST = "chain.access-page.test";
const CHAIN_SPACE = "spc_access_page_chain";
const CHAIN_VERSION = "ver_access_page_chain";
const CUSTOM_HOST = "custom.access-page.test";
const CUSTOM_SPACE = "spc_access_page_custom";
const CUSTOM_VERSION = "ver_access_page_custom";
const UNCLAIMED_HOST = "unclaimed.access-page.test";
const UNCLAIMED_SPACE = "spc_access_page_unclaimed";
const UNCLAIMED_VERSION = "ver_access_page_unclaimed";
const FENCED_HOST = "fenced.access-page.test";
const FENCED_SPACE = "spc_access_page_fenced";
const FENCED_VERSION = "ver_access_page_fenced";
const EMBED_ORIGIN = "https://dashboard.access-page.test";
const SYSTEM_VIEW_ECHO_SECONDS = 5 * 60;

const EXCHANGE_CREDENTIAL = "runtime-exchange-credential-0123456789abcdef";
const PASSWORD = "correct horse battery staple";
const LINK_PREFIX = "sfl_";
const SYSTEM_VIEW_PREFIX = "sfv_";
const FRAME_SESSION_PREFIX = "sff_";
const FRAME_ORIGIN = "https://wordpress.example";
const FRAME_LINK_ID = "lnk_page_frame";
const FRAME_LINK_REVISION = 2;
const LINK_TOKEN = `${LINK_PREFIX}aBcD-shareLink_0123456789`;
const LIMITED_LINK_TOKEN = `${LINK_PREFIX}limited-shareLink_0123456789`;
const API_TOKEN = "sfa_ownerIntegrationToken123";
const UNCLAIMED_LINK_TOKEN = `${LINK_PREFIX}unclaimed-shareLink_0123456789`;
const CHAIN_LINK_TOKEN = `${LINK_PREFIX}chain-shareLink_0123456789`;
const VERIFIED_EMAIL_LINK_TOKEN = `${LINK_PREFIX}verifiedEmail-shareLink_0123456789`;
let linkRevoked = false;
// What the request lane answers: `sent` today; an older control plane answers
// `pending` and still mails an unhinted visitor a confirmation link.
const SIGN_IN_ISSUER = "https://api.access-page.test/v1/auth";
const ACCOUNT_URL = `${SIGN_IN_ISSUER}/oauth2/authorize`;

const RECORDED_SESSION_PREFIX = "sfv2_";
const STATELESS_SESSION_PREFIX = "sfa1_";

const keyPair = generateKeyPairSync("ed25519");
const visitorJwk = keyPair.publicKey.export({ format: "jwk" });
const issuer = visitorIssuer(keyPair.publicKey);

const exchangeRequests: Array<{
  pathname: string;
  headers: Record<string, string>;
  form: URLSearchParams;
}> = [];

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

function sessionRecords(spaceId: string): string[] {
  const directory = path.join(spaceRoot(runtime, spaceId), "sessions");
  return existsSync(directory)
    ? readdirSync(directory).filter((file) => /^[a-f0-9]{64}\.json$/.test(file))
    : [];
}

function sessionRecordPath(spaceId: string, cookie: string): string {
  const sessionId = sessionPayload(cookie).sid;
  if (typeof sessionId !== "string") {
    throw new Error("session cookie has no string sid");
  }
  return path.join(spaceRoot(runtime, spaceId), "sessions", `${sessionId}.json`);
}

function sessionCookie(response: Response): string {
  return (
    response.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("__Host-spacefast_session="))
      ?.split(";")[0] ?? ""
  );
}

function systemViewCookie(response: Response): string {
  return (
    response.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("__Host-spacefast_system_view="))
      ?.split(";")[0] ?? ""
  );
}

function frameSessionCookie(response: Response): string {
  return (
    response.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("__Host-spacefast_frame="))
      ?.split(";")[0] ?? ""
  );
}

function frameSessionSetCookie(response: Response): string {
  return (
    response.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("__Host-spacefast_frame=")) ?? ""
  );
}

// The returning-account marker on HTTPS, where `__Host-` holds it to this host.
const RETURNING_MARKER = "__Host-spacefast_returning";

function returningAccountSetCookie(response: Response): string {
  return (
    response.headers.getSetCookie().find((cookie) => cookie.startsWith(`${RETURNING_MARKER}=`)) ??
    ""
  );
}

function accountHandoff(host: string, spaceId: string, authority: string): string {
  return handoffToken(host, spaceId, [authority], {
    principal: "account:usr_returning_editor",
    profile: { name: "Returning Editor" },
  });
}

function handoffToken(
  host: string,
  spaceId: string,
  authorities: string[],
  identity: {
    principal?: string;
    profile?: Record<string, string>;
    browserState?: string;
    spaceRole?: string;
  } = {},
): string {
  const now = Math.floor(Date.now() / 1000);
  return signEd25519Jwt(keyPair.privateKey, issuer.kid, {
    sub: authorities[0],
    purpose: "handoff",
    authorities,
    grants: authorities,
    iss: "spacefast-api",
    aud: spaceId,
    host,
    spaceId,
    generation: 0,
    sid: createHash("sha256").update(randomUUID()).digest("hex"),
    emailVerified: false,
    iat: now,
    nbf: now,
    exp: now + 60,
    jti: randomUUID(),
    ...identity,
  });
}

function systemViewToken(
  overrides: Record<string, unknown> = {},
  host = LANES_HOST,
  spaceId = LANES_SPACE,
): string {
  const now = Math.floor(Date.now() / 1000);
  return signEd25519Jwt(keyPair.privateKey, issuer.kid, {
    sub: `system:${spaceId}`,
    purpose: "system-view",
    capabilities: ["page.view"],
    iss: "spacefast-api",
    aud: spaceId,
    host,
    spaceId,
    generation: 0,
    sessionVersion: 0,
    iat: now,
    nbf: now,
    exp: now + 3600,
    ...overrides,
  });
}

type FrameTarget =
  | { kind: "live"; versionId: string; routeRevision: string }
  | { kind: "branch"; branch: string }
  | { kind: "version"; versionId: string };

function frameSessionToken(
  overrides: {
    origin?: string;
    linkRevision?: number;
    target?: FrameTarget;
    exp?: number;
    sessionVersion?: number;
    capabilities?: string[];
  } = {},
  host = LANES_HOST,
  spaceId = LANES_SPACE,
): string {
  const now = Math.floor(Date.now() / 1000);
  const expiresAt = overrides.exp ?? now + 300;
  const origin = overrides.origin ?? FRAME_ORIGIN;
  const sessionVersion = overrides.sessionVersion ?? 0;
  const nonce = randomUUID();
  const principalAssertion = {
    format: "spacefast.principal",
    version: 1,
    audience: { spaceId, runtimeInstanceId: spaceId, host: `https://${host}` },
    actor: { kind: "user", id: "usr_frame_viewer" },
    subject: { issuer: "https://api.example/v1/auth", subject: "usr_frame_viewer" },
    wordpressRole: "subscriber",
    sessionVersion,
    accessGeneration: 0,
    nonce,
    issuedAt: now,
    expiresAt,
  };
  return signEd25519Jwt(keyPair.privateKey, issuer.kid, {
    purpose: "frame-session",
    iss: "spacefast-api",
    aud: spaceId,
    host,
    spaceId,
    runtime_instance_id: spaceId,
    path: "/docs",
    generation: 0,
    sessionVersion,
    principalAssertion,
    frame: {
      format: "spacefast.frame-session",
      version: 1,
      launchTicketId: randomUUID(),
      audience: { spaceId, runtimeInstanceId: spaceId, host: `https://${host}` },
      link: { id: FRAME_LINK_ID, revision: overrides.linkRevision ?? FRAME_LINK_REVISION },
      principal: { kind: "user", id: "usr_frame_viewer", assertionNonce: nonce },
      target: overrides.target ?? {
        kind: "live",
        versionId: LANES_VERSION,
        routeRevision: createHash("sha256").update(`${spaceId}:live`).digest("hex"),
      },
      surface: "wordpress.preview",
      parentOrigin: origin,
      capabilities: overrides.capabilities ?? ["page.view"],
      grantDecisionDigest: createHash("sha256").update(`${spaceId}:${origin}`).digest("hex"),
      accessGeneration: 0,
      sessionVersion,
      nonce: randomUUID(),
      issuedAt: now,
      expiresAt,
    },
    iat: now,
    nbf: now,
    exp: expiresAt,
  });
}

function accessConfig(input: {
  spaceId: string;
  grants: Array<Record<string, unknown>>;
  accessPage: Record<string, unknown> | null;
  spaceClaimed?: boolean;
  fence?: string;
  generation?: number;
}) {
  const generation = input.generation ?? 0;
  return {
    visitor_issuer: "spacefast-api",
    visitor_jwks: {
      keys: [
        {
          kty: "OKP",
          crv: "Ed25519",
          kid: issuer.kid,
          alg: "EdDSA",
          use: "sig",
          x: visitorJwk.x ?? "",
        },
      ],
    },
    projection_generation: generation,
    authorization: {
      generation,
      sessionVersion: 0,
      fence: input.fence ?? "none",
      acquireUrl: "https://access.access-page.test/acquire/runtime-page",
      spaceClaimed: input.spaceClaimed ?? true,
      ...(input.accessPage === null ? {} : { accessPage: input.accessPage }),
      grants: input.grants,
    },
  };
}

function grant(
  id: string,
  audience: Record<string, string>,
  constraints: Record<string, unknown> = {},
  generation = 1,
): Record<string, unknown> {
  return {
    id,
    generation,
    audience,
    resources: { include: ["/**"], exclude: [] },
    capabilities: ["page.view", "comments.read"],
    constraints,
    target: { kind: "live" },
    source: { kind: "managed", reference: id },
  };
}

function lanesAccessPage() {
  return {
    displayName: "Design Handbook",
    accountUrl: ACCOUNT_URL,
    issuer: SIGN_IN_ISSUER,
    exchange: {
      passwordUrl: `${exchangeOrigin}/acquire/runtime-page/password`,
      linkUrl: `${exchangeOrigin}/acquire/runtime-page/link`,
      tokenUrl: `${exchangeOrigin}/acquire/runtime-page/token`,
      emailUrl: `${exchangeOrigin}/acquire/runtime-page/email`,
      requestUrl: `${exchangeOrigin}/acquire/runtime-page/request`,
      credential: EXCHANGE_CREDENTIAL,
    },
  };
}

function lanesGrants(shareGeneration = 1): Array<Record<string, unknown>> {
  return [
    grant("grt_page_password", { kind: "password", credentialId: "pwd_page_test" }),
    grant("grt_page_share", { kind: "link", linkId: "lnk_page_share" }, {}, shareGeneration),
    {
      ...grant(
        "grt_page_frame",
        { kind: "link", linkId: FRAME_LINK_ID },
        { frameOrigin: FRAME_ORIGIN },
        FRAME_LINK_REVISION,
      ),
      resources: { include: ["/docs/**"], exclude: [] },
      capabilities: ["page.view"],
    },
  ];
}

function problem(status: number, code: string, extra: Record<string, unknown> = {}): Response {
  return Response.json(problemDocument(status, code, undefined, extra), {
    status,
    headers: { "content-type": "application/problem+json" },
  });
}

beforeAll(async () => {
  exchange = Bun.serve({
    port: 0,
    hostname: "127.0.0.1",
    fetch: async (request) => {
      const url = new URL(request.url);
      const form = new URLSearchParams(await request.text());
      exchangeRequests.push({
        pathname: url.pathname,
        headers: Object.fromEntries(request.headers.entries()),
        form,
      });
      if (url.pathname === "/acquire/runtime-page/password") {
        if (request.headers.get("spacefast-runtime-exchange") !== EXCHANGE_CREDENTIAL) {
          return problem(404, "not_found");
        }
        const submitted = form.get("password") ?? "";
        if (submitted === PASSWORD) {
          const host = form.get("host") ?? "";
          return Response.json(
            {
              action: `https://${host}/__spacefast/in`,
              fields: {
                token: handoffToken(host, LANES_SPACE, ["password:pwd_page_test"]),
                return: form.get("landingPath") ?? "/",
              },
            },
            { headers: { "content-type": "application/vnd.spacefast.access-handoff+json" } },
          );
        }
        if (submitted === "rate-limited-password") {
          return problem(429, "rate_limited");
        }
        return problem(403, "invalid_password");
      }
      if (url.pathname === "/acquire/runtime-page/link") {
        if (request.headers.get("spacefast-runtime-exchange") !== EXCHANGE_CREDENTIAL) {
          return problem(404, "not_found");
        }
        const presented = form.get("token") ?? "";
        if (presented === LINK_TOKEN && !linkRevoked) {
          const host = form.get("host") ?? "";
          return Response.json(
            {
              action: `https://${host}/__spacefast/in`,
              fields: {
                token: handoffToken(host, LANES_SPACE, ["link:lnk_page_share"]),
                return: "/docs/",
              },
            },
            { headers: { "content-type": "application/vnd.spacefast.access-handoff+json" } },
          );
        }
        if (presented === LIMITED_LINK_TOKEN) {
          if (form.get("confirmed") === "0") {
            return problem(403, "confirmation_required");
          }
          const host = form.get("host") ?? "";
          return Response.json(
            {
              action: `https://${host}/__spacefast/in`,
              fields: {
                token: handoffToken(host, LANES_SPACE, ["link:lnk_page_share"]),
                return: "/docs/",
              },
            },
            { headers: { "content-type": "application/vnd.spacefast.access-handoff+json" } },
          );
        }
        if (presented === VERIFIED_EMAIL_LINK_TOKEN) {
          return problem(403, "email_verification_required", {
            details: { continuation: "sealed-link-continuation" },
          });
        }
        if (presented === CHAIN_LINK_TOKEN) {
          const host = form.get("host") ?? "";
          return Response.json(
            {
              action: `https://${host}/__spacefast/in`,
              fields: {
                token: handoffToken(host, CHAIN_SPACE, ["link:lnk_chain_share"]),
                return: "/docs/",
              },
            },
            { headers: { "content-type": "application/vnd.spacefast.access-handoff+json" } },
          );
        }
        if (presented === UNCLAIMED_LINK_TOKEN) {
          const host = form.get("host") ?? "";
          return Response.json(
            {
              action: `https://${host}/__spacefast/in`,
              fields: {
                token: handoffToken(host, UNCLAIMED_SPACE, ["link:lnk_page_author"]),
                return: "/docs/",
              },
            },
            { headers: { "content-type": "application/vnd.spacefast.access-handoff+json" } },
          );
        }
        return problem(404, "unknown_link");
      }
      if (url.pathname === "/acquire/runtime-page/token") {
        if (request.headers.get("spacefast-runtime-exchange") !== EXCHANGE_CREDENTIAL) {
          return problem(404, "not_found");
        }
        const presented = form.get("token") ?? "";
        const host = form.get("host") ?? "";
        if (presented === API_TOKEN) {
          return Response.json(
            {
              action: `https://${host}/__spacefast/in`,
              fields: {
                token: systemViewToken({ scope: form.get("landingPath") ?? "/" }),
                return: form.get("landingPath") ?? "/",
              },
            },
            { headers: { "content-type": "application/vnd.spacefast.access-handoff+json" } },
          );
        }
        if (presented === LINK_TOKEN && !linkRevoked) {
          return Response.json(
            {
              action: `https://${host}/__spacefast/in`,
              fields: {
                token: handoffToken(host, LANES_SPACE, ["link:lnk_page_share"]),
                return: form.get("landingPath") ?? "/",
              },
            },
            { headers: { "content-type": "application/vnd.spacefast.access-handoff+json" } },
          );
        }
        return problem(401, "invalid_credential");
      }
      if (url.pathname === "/acquire/runtime-page/email") {
        if (request.headers.get("spacefast-runtime-exchange") !== EXCHANGE_CREDENTIAL) {
          return problem(404, "not_found");
        }
        return Response.json({ data: { status: "pending" } }, { status: 202 });
      }
      if (url.pathname === "/acquire/runtime-page/request") {
        if (request.headers.get("spacefast-runtime-exchange") !== EXCHANGE_CREDENTIAL) {
          return problem(404, "not_found");
        }
        return Response.json({ data: { status: "sent" } }, { status: 202 });
      }
      return new Response("not found", { status: 404 });
    },
  });
  exchangeOrigin = `http://127.0.0.1:${exchange.port}`;
  runtime = await startRuntime({
    visitorScheme: "https",
    env: { SPACEFAST_INSECURE_COOKIES: "", SPACEFAST_DASHBOARD_ORIGIN: DASHBOARD_ORIGIN },
  });
  const fixtures = [
    {
      spaceId: LANES_SPACE,
      versionId: LANES_VERSION,
      host: LANES_HOST,
      grants: lanesGrants(),
      accessPage: lanesAccessPage(),
    },
    {
      spaceId: SILENT_SPACE,
      versionId: SILENT_VERSION,
      host: SILENT_HOST,
      grants: [
        grant("grt_page_member", {
          kind: "external",
          issuer: "spacefast-membership",
          subject: "mem_page_owner",
        }),
      ],
      accessPage: {
        displayName: null,
        accountUrl: ACCOUNT_URL,
        issuer: SIGN_IN_ISSUER,
        exchange: {
          passwordUrl: `${exchangeOrigin}/acquire/runtime-page/password`,
          tokenUrl: `${exchangeOrigin}/acquire/runtime-page/token`,
          requestUrl: `${exchangeOrigin}/acquire/runtime-page/request`,
          credential: EXCHANGE_CREDENTIAL,
        },
      },
    },
    {
      spaceId: PUBLIC_SPACE,
      versionId: PUBLIC_VERSION,
      host: PUBLIC_HOST,
      grants: [
        grant(PUBLIC_GRANT, { kind: "public" }),
        {
          ...grant(
            "grt_public_frame",
            { kind: "link", linkId: "lnk_public_frame" },
            { frameOrigin: FRAME_ORIGIN },
          ),
          resources: { include: ["/docs/**"], exclude: [] },
          capabilities: ["page.view"],
        },
      ],
      accessPage: lanesAccessPage(),
    },
    {
      spaceId: CHAIN_SPACE,
      versionId: CHAIN_VERSION,
      host: CHAIN_HOST,
      grants: [
        grant("grt_chain_member", {
          kind: "external",
          issuer: "spacefast-membership",
          subject: "mem_chain_owner",
        }),
        {
          ...grant("grt_chain_share", { kind: "link", linkId: "lnk_chain_share" }),
          resources: { include: ["/docs/**"], exclude: [] },
        },
      ],
      accessPage: {
        displayName: "Chain Handbook",
        accountUrl: ACCOUNT_URL,
        issuer: SIGN_IN_ISSUER,
        exchange: {
          passwordUrl: `${exchangeOrigin}/acquire/runtime-page/password`,
          linkUrl: `${exchangeOrigin}/acquire/runtime-page/link`,
          tokenUrl: `${exchangeOrigin}/acquire/runtime-page/token`,
          requestUrl: `${exchangeOrigin}/acquire/runtime-page/request`,
          credential: EXCHANGE_CREDENTIAL,
        },
      },
    },
    {
      spaceId: UNCLAIMED_SPACE,
      versionId: UNCLAIMED_VERSION,
      host: UNCLAIMED_HOST,
      spaceClaimed: false,
      grants: [grant("grt_page_open_author", { kind: "link", linkId: "lnk_page_author" })],
      accessPage: {
        displayName: "Escaped Filter",
        accountUrl: null,
        exchange: {
          passwordUrl: `${exchangeOrigin}/acquire/runtime-page/password`,
          linkUrl: `${exchangeOrigin}/acquire/runtime-page/link`,
          tokenUrl: `${exchangeOrigin}/acquire/runtime-page/token`,
          emailUrl: `${exchangeOrigin}/acquire/runtime-page/email`,
          requestUrl: `${exchangeOrigin}/acquire/runtime-page/request`,
          logoutUrl: `${exchangeOrigin}/runtime/collaboration-sessions/revoke`,
          credential: EXCHANGE_CREDENTIAL,
        },
      },
    },
    {
      spaceId: FENCED_SPACE,
      versionId: FENCED_VERSION,
      host: FENCED_HOST,
      spaceClaimed: false,
      fence: "exposure",
      grants: [grant("grt_page_fenced_author", { kind: "link", linkId: "lnk_page_fenced" })],
      accessPage: {
        displayName: "Fenced Space",
        accountUrl: null,
        exchange: null,
      },
    },
  ];
  for (const fixture of fixtures) {
    await deploy(runtime, {
      spaceId: fixture.spaceId,
      versionId: fixture.versionId,
      files: {
        "index.html": `<html><body>home of ${fixture.spaceId}</body></html>`,
        "docs/index.html": `<html><head><link rel="stylesheet" href="site.css"></head><body>docs of ${fixture.spaceId}</body></html>`,
        "docs/site.css": "body { color: #123456; }",
        "favicon.ico": { content: "private authored icon\n", contentType: "image/x-icon" },
        "docs/[section]/app-D2mDMWBM.js": "globalThis.spacefastProtectedAsset = true;\n",
        "docs/guide/index.html": `<html><body>guide of ${fixture.spaceId}</body></html>`,
        "admin/index.html": `<html><body>admin of ${fixture.spaceId}</body></html>`,
      },
      activate: {
        route_name: "production",
        config: accessConfig({
          spaceId: fixture.spaceId,
          grants: fixture.grants,
          accessPage: fixture.accessPage,
          ...("spaceClaimed" in fixture ? { spaceClaimed: fixture.spaceClaimed } : {}),
          ...("fence" in fixture ? { fence: fixture.fence } : {}),
        }),
        production_hostnames: [fixture.host],
      },
    });
  }
  await deploy(runtime, {
    spaceId: CUSTOM_SPACE,
    versionId: CUSTOM_VERSION,
    files: { "index.html": "<html><body>custom home</body></html>" },
    pageArtifacts: {
      "page-access":
        "<!doctype html><html><body><h1>Acme gate</h1>" +
        "<!--sf-runtime:access-status:start--><!--sf-runtime:access-status:end-->" +
        "<!--sf-runtime:access-lanes:start--><p>fallback</p><!--sf-runtime:access-lanes:end-->" +
        "</body></html>",
      "page-access-compiled": expandPageHtml(DEFAULT_PAGE_TEMPLATES.access, {
        page: "access",
        theme: { accent: "#ff603d", name: "Acme Studio", logo: "https://acme.example/logo.png" },
      }),
      "page-access-brandpath": expandPageHtml(DEFAULT_PAGE_TEMPLATES.access, {
        page: "access",
        theme: { name: "Acme Studio", logo: "/brand/logo.svg" },
      }),
      // A hand-written gate: attribute order, extra attributes, alt text and
      // quoting all differ from what the compiler emits.
      "page-access-brandvariant":
        "<!doctype html><html><body><h1>Acme gate</h1>" +
        '<img alt="Acme" src="/brand/logo.svg" class="brand sf-logo" width="28">' +
        "<img class='sf-logo' src='/brand/mark.svg'>" +
        '<img class="sf-logo" src="https://acme.example/logo.png" alt="Acme">' +
        '<img class="hero" src="/brand/hero.svg" alt="">' +
        "<!--sf-runtime:access-status:start--><!--sf-runtime:access-status:end-->" +
        "<!--sf-runtime:access-lanes:start--><!--sf-runtime:access-lanes:end-->" +
        "</body></html>",
    },
    serving: {
      config: {
        index: false,
        listing: false,
        viewer: false,
        pages: {
          routes: {
            "/": { pages: { access: "page-access" } },
            "/compiled/": { pages: { access: "page-access-compiled" } },
            "/brandpath/": { pages: { access: "page-access-brandpath" } },
            "/brandvariant/": { pages: { access: "page-access-brandvariant" } },
          },
          previews: {},
        },
      },
    },
    activate: {
      route_name: "production",
      config: accessConfig({
        spaceId: CUSTOM_SPACE,
        grants: [grant("grt_page_custom_pw", { kind: "password", credentialId: "pwd_custom" })],
        accessPage: {
          displayName: "Acme",
          accountUrl: null,
          exchange: {
            passwordUrl: `${exchangeOrigin}/acquire/runtime-page/password`,
            tokenUrl: `${exchangeOrigin}/acquire/runtime-page/token`,
            emailUrl: `${exchangeOrigin}/acquire/runtime-page/email`,
            requestUrl: `${exchangeOrigin}/acquire/runtime-page/request`,
            logoutUrl: `${exchangeOrigin}/runtime/collaboration-sessions/revoke`,
            credential: EXCHANGE_CREDENTIAL,
          },
        },
      }),
      production_hostnames: [CUSTOM_HOST],
    },
  });
});

afterAll(async () => {
  await runtime?.stop();
  exchange?.stop(true);
});

test("the Access session endpoint reports anonymous visitors before private-page gating", async () => {
  const response = await get(runtime, LANES_HOST, RUNTIME_ACCESS_SESSION_PATH);
  expect(response.status).toBe(200);
  expect(response.headers.get("content-type")).toBe("application/json; charset=utf-8");
  expect(response.headers.get("cache-control")).toBe("private, no-store");
  expect(response.headers.get("cross-origin-resource-policy")).toBe("same-origin");
  expect(response.headers.get("vary")).toContain("Cookie");
  expect(await response.json()).toEqual({ data: { state: "anonymous" } });
  expect(sessionCookie(response)).toBe("");

  const head = await get(runtime, LANES_HOST, RUNTIME_ACCESS_SESSION_PATH, { method: "HEAD" });
  expect(head.status).toBe(200);
  expect(head.headers.get("cache-control")).toBe("private, no-store");
  expect(await head.text()).toBe("");

  const options = await get(runtime, LANES_HOST, RUNTIME_ACCESS_SESSION_PATH, {
    method: "OPTIONS",
  });
  expect(options.status).toBe(204);
  expect(options.headers.get("allow")).toBe("GET, HEAD, OPTIONS");
  expect(await options.text()).toBe("");

  const post = await get(runtime, LANES_HOST, RUNTIME_ACCESS_SESSION_PATH, { method: "POST" });
  expect(post.status).toBe(405);
  expect(post.headers.get("allow")).toBe("GET, HEAD, OPTIONS");
  expect(post.headers.get("cache-control")).toBe("private, no-store");
  expect(await post.json()).toEqual(
    problemDocument(405, "method_not_allowed", "Access sessions support GET and HEAD."),
  );
});

test("/__spacefast/unlock serves the card, checks its CSRF value, and enters through the handoff", async () => {
  const card = await get(runtime, LANES_HOST, "/__spacefast/unlock?return=%2Fdocs%2F");
  expect(card.status).toBe(401);
  expect(card.headers.get("referrer-policy")).toBe("no-referrer");
  expect(card.headers.get("cache-control")).toBe("private, no-store");
  expect(card.headers.get("content-security-policy")).toBe("frame-ancestors 'none'");
  const html = await card.text();
  expect(html).toContain('action="/__spacefast/unlock"');
  expect(html).toContain('name="return" value="/docs/"');
  const csrf = html.match(/name="csrf" value="([a-f0-9]{32})"/)?.[1] ?? "";
  expect(csrf).not.toBe("");
  const csrfCookie =
    card.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith(`__Host-spacefast_unlock_${LANES_SPACE}=`)) ?? "";
  expect(csrfCookie).toContain("HttpOnly");
  expect(csrfCookie).toContain("Secure");
  expect(csrfCookie).not.toContain("Domain=");
  const csrfPair = csrfCookie.split(";")[0] ?? "";

  const post = (fields: Record<string, string>, cookie = csrfPair, host = LANES_HOST) =>
    get(runtime, host, "/__spacefast/unlock", {
      method: "POST",
      headers: {
        "content-type": "application/x-www-form-urlencoded",
        origin: `https://${host}`,
        cookie,
      },
      body: new URLSearchParams(fields),
    });
  const before = exchangeRequests.length;
  expect((await post({ password: PASSWORD, return: "/docs/" })).status).toBe(403);
  expect((await post({ password: PASSWORD, return: "/docs/", csrf: "0".repeat(32) })).status).toBe(
    403,
  );
  expect((await post({ password: PASSWORD, return: "/docs/", csrf }, "")).status).toBe(403);
  expect(
    (await post({ password: PASSWORD, return: "/docs/", csrf }, csrfPair, CHAIN_HOST)).status,
  ).toBe(403);
  expect(exchangeRequests.length).toBe(before);

  const wrong = await post({ password: "nope", return: "/docs/", csrf });
  expect(wrong.status).toBe(303);
  expect(wrong.headers.get("location")).toBe(
    "/__spacefast/unlock?return=%2Fdocs%2F&sf_access=invalid-password",
  );

  const submitted = await post({ password: PASSWORD, return: "/docs/", csrf });
  expect(submitted.status).toBe(303);
  const entry = new URL(submitted.headers.get("location") ?? "", `https://${LANES_HOST}`);
  expect(entry.pathname.startsWith("/__spacefast/in/")).toBe(true);
  const entered = await get(runtime, LANES_HOST, `${entry.pathname}${entry.search}`);
  expect(entered.headers.get("location")).toBe("/docs/");
  const cookie = sessionCookie(entered);
  expect((await get(runtime, LANES_HOST, "/docs/", { headers: { cookie } })).status).toBe(200);
  const again = await get(runtime, LANES_HOST, "/__spacefast/unlock?return=%2Fdocs%2F", {
    headers: { cookie },
  });
  expect(again.status).toBe(303);
  expect(again.headers.get("location")).toBe("/docs/");
});

test("a client-set CF-Connecting-IP never reaches the password exchange", async () => {
  const card = await get(runtime, LANES_HOST, "/__spacefast/unlock");
  const csrf = (await card.text()).match(/name="csrf" value="([a-f0-9]{32})"/)?.[1] ?? "";
  const cookie =
    card.headers
      .getSetCookie()
      .find((value) => value.startsWith(`__Host-spacefast_unlock_${LANES_SPACE}=`))
      ?.split(";")[0] ?? "";
  const before = exchangeRequests.length;
  await get(runtime, LANES_HOST, "/__spacefast/unlock", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
      cookie,
      "cf-connecting-ip": "203.0.113.7",
    },
    body: new URLSearchParams({ password: "nope", csrf }),
  });
  const call = exchangeRequests
    .slice(before)
    .find((request) => request.pathname === "/acquire/runtime-page/password");
  expect(call).toBeDefined();
  expect(call?.headers["spacefast-visitor-edge-ip"]).toBeUndefined();
  expect(call?.headers["spacefast-visitor-ip"]).not.toBe("203.0.113.7");
});

// `/__#<token>`: the token stays in the fragment. Unfurlers get the Space's
// public preview card; browsers get the integrated Space access card, redeem
// via same-origin POST + `location.replace()` so Back never hits `/__`, and
// redirect already-signed-in visitors who land on `/__` without a hash.
test("the /__ trampoline unfurls for chat apps, uses the Space card, and redeems without breaking Back", async () => {
  const beforeUnfurl = exchangeRequests.length;
  const unfurled = await get(runtime, LANES_HOST, "/__", {
    headers: { "user-agent": "Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)" },
  });
  expect(unfurled.status).toBe(200);
  expect(unfurled.headers.get("cache-control")).toBe("private, no-store");
  expect(unfurled.headers.get("vary")).toContain("User-Agent");
  expect(await unfurled.text()).toContain(`<meta property="og:title" content="${LANES_HOST}">`);
  expect(exchangeRequests.length).toBe(beforeUnfurl);

  const page = await get(runtime, LANES_HOST, "/__");
  expect(page.status).toBe(200);
  expect(page.headers.get("referrer-policy")).toBe("no-referrer");
  expect(page.headers.get("cache-control")).toBe("private, no-store");
  expect(page.headers.get("vary")).toContain("User-Agent");
  expect(page.headers.get("x-spacefast-access-refusal")).toBeNull();
  expect(page.headers.get("set-cookie")).toBeNull();
  const csp = page.headers.get("content-security-policy") ?? "";
  expect(csp).toContain("default-src 'none'");
  expect(csp).toContain("connect-src 'self'");
  expect(csp).toContain("form-action 'self'");
  const body = await page.text();
  expect(body).toContain('class="sf-page access');
  expect(body).toContain('action="/__"');
  expect(body).toContain(`<h1>${LANES_HOST}</h1>`);

  const { Window } = await import("happy-dom");
  const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
  const run = async (
    hash: string,
    fetchMock: (
      url: string,
      init?: RequestInit,
    ) => Promise<{
      ok: boolean;
      json: () => Promise<{
        redirect?: string;
        confirm?: boolean;
        submit?: boolean;
        data?: { state: string };
      }>;
    }>,
  ) => {
    const window = new Window({ url: `https://${LANES_HOST}/__${hash}` });
    const submitted: string[] = [];
    const replaced: string[] = [];
    const fetched: Array<{ url: string; body: string }> = [];
    window.HTMLFormElement.prototype.submit = function (this: HTMLFormElement) {
      submitted.push(String(new window.FormData(this).get("link")));
    };
    const fakeLocation = {
      get hash() {
        return window.location.hash;
      },
      get pathname() {
        return window.location.pathname;
      },
      replace(url: string) {
        replaced.push(url);
      },
    };
    const fakeFetch = async (url: string, init?: RequestInit) => {
      fetched.push({ url, body: init?.body ? String(init.body) : "" });
      return fetchMock(url, init);
    };
    window.document.write(body.replace(/<script>[\s\S]*<\/script>/, ""));
    const script = body.match(/<script>([\s\S]*)<\/script>/)?.[1] ?? "";
    new Function("location", "history", "document", "fetch", "URLSearchParams", "FormData", script)(
      fakeLocation,
      window.history,
      window.document,
      fakeFetch,
      window.URLSearchParams,
      window.FormData,
    );
    await flush();
    return { window, submitted, replaced, fetched };
  };

  const SHORT_TOKEN = "AbCdEfGhIjKlMnOpQrStUv";
  // Auto-redeem posts to `/__` with confirmed=0 and uses `location.replace()` so Back skips `/__`.
  const unlimited = await run(`#${SHORT_TOKEN}`, async () => ({
    ok: true,
    json: async () => ({ redirect: "/docs/" }),
  }));
  expect(unlimited.fetched).toEqual([{ url: "/__", body: `link=${SHORT_TOKEN}&confirmed=0` }]);
  expect(unlimited.replaced).toEqual(["/docs/"]);
  expect(unlimited.submitted).toEqual([]);
  expect(unlimited.window.location.hash).toBe("");

  // A legacy use-limited link returns `{ confirm: true }` on confirmed=0 without spending a use,
  // reveals Continue, and redeems with confirmed=1 once clicked.
  const confirmCalls: string[] = [];
  const confirmedFlow = await run(`#${SHORT_TOKEN}`, async (_url, init) => {
    const body = String(init?.body ?? "");
    confirmCalls.push(body);
    return {
      ok: true,
      json: async () => (body.includes("confirmed=0") ? { confirm: true } : { redirect: "/docs/" }),
    };
  });
  expect(confirmCalls).toEqual([`link=${SHORT_TOKEN}&confirmed=0`]);
  expect(confirmedFlow.replaced).toEqual([]);
  expect(confirmedFlow.window.document.getElementById("sf-link-continue")?.hidden).toBe(false);
  confirmedFlow.window.document
    .getElementById("sf-link")
    ?.dispatchEvent(new confirmedFlow.window.Event("submit", { bubbles: true, cancelable: true }));
  await flush();
  expect(confirmCalls).toEqual([
    `link=${SHORT_TOKEN}&confirmed=0`,
    `link=${SHORT_TOKEN}&confirmed=1`,
  ]);
  expect(confirmedFlow.replaced).toEqual(["/docs/"]);

  // A failed fetch stops on the platform-owned Continue card so the visitor can
  // retry cleanly instead of silently auto-submitting.
  const failedProbe = await run(`#${SHORT_TOKEN}`, async () => ({
    ok: false,
    json: async () => ({}),
  }));
  expect(failedProbe.submitted).toEqual([]);
  expect(failedProbe.replaced).toEqual([]);
  expect(failedProbe.window.document.getElementById("sf-link-continue")?.hidden).toBe(false);
  expect(
    failedProbe.window.document.getElementById("sf-link-continue-copy")?.textContent,
  ).toContain("try again");

  // Explicit `{ submit: true }` submits the form.
  const emailStep = await run(`#${LINK_TOKEN}`, async () => ({
    ok: true,
    json: async () => ({ submit: true }),
  }));
  expect(emailStep.submitted).toEqual([LINK_TOKEN]);

  // Legacy seam: older `#sfl_...!` links wait for Continue before spending a use,
  // and preserve `?r=` return paths when submitted.
  const legacySuffix = await run(`#${LINK_TOKEN}!?r=%2Fdocs`, async () => ({
    ok: true,
    json: async () => ({ redirect: "/docs" }),
  }));
  expect(legacySuffix.fetched).toEqual([]);
  expect(legacySuffix.window.document.getElementById("sf-link-continue")?.hidden).toBe(false);
  legacySuffix.window.document
    .getElementById("sf-link")
    ?.dispatchEvent(new legacySuffix.window.Event("submit", { bubbles: true, cancelable: true }));
  await flush();
  expect(legacySuffix.fetched).toEqual([
    { url: "/__", body: `link=${LINK_TOKEN}&confirmed=1&return=%2Fdocs` },
  ]);
  expect(legacySuffix.replaced).toEqual(["/docs"]);

  // Already-signed-in visitor landing on `/__` without a hash redirects cleanly to `/`.
  const signedInNoHash = await run("", async () => ({
    ok: true,
    json: async () => ({ data: { state: "authenticated" } }),
  }));
  expect(signedInNoHash.replaced).toEqual(["/"]);
  expect(signedInNoHash.window.document.getElementById("sf-link-none")?.hidden).toBe(true);

  // Anonymous visitor landing on `/__` with a broken hash sees the incomplete-link message.
  const broken = await run("#nothing-here", async () => ({
    ok: true,
    json: async () => ({ data: { state: "anonymous" } }),
  }));
  expect(broken.window.document.getElementById("sf-link-none")?.hidden).toBe(false);

  // Self-contained `POST /__`: accepts both short prefix-free tokens and legacy
  // `sfl_` tokens, sets the session cookie, and returns `{ redirect }`.
  const jsonLanded = await get(runtime, LANES_HOST, "/__", {
    method: "POST",
    headers: {
      accept: "application/json",
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
    },
    body: new URLSearchParams({ link: LINK_TOKEN }),
  });
  expect(jsonLanded.status).toBe(200);
  expect(jsonLanded.headers.get("referrer-policy")).toBe("no-referrer");
  expect(await jsonLanded.json()).toEqual({ redirect: "/docs/" });
  const jsonCookie = sessionCookie(jsonLanded);
  expect(
    (await get(runtime, LANES_HOST, "/docs/", { headers: { cookie: jsonCookie } })).status,
  ).toBe(200);

  // Form POST fallback on `/__` and legacy `POST /__spacefast/unlock` seam both 303-redirect.
  const landed = await get(runtime, LANES_HOST, "/__", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
    },
    body: new URLSearchParams({ link: LINK_TOKEN }),
  });
  expect(landed.status).toBe(303);
  expect(landed.headers.get("location")).toBe("/docs/");
  expect(landed.headers.get("referrer-policy")).toBe("no-referrer");
  const cookie = sessionCookie(landed);
  expect((await get(runtime, LANES_HOST, "/docs/", { headers: { cookie } })).status).toBe(200);
  const crossSite = await get(runtime, LANES_HOST, "/__", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: "https://elsewhere.example",
    },
    body: new URLSearchParams({ link: LINK_TOKEN }),
  });
  expect(crossSite.status).toBe(403);
  const dead = await get(runtime, LANES_HOST, "/__", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
    },
    body: new URLSearchParams({ link: `${LINK_PREFIX}not-a-real-link-0123456789` }),
  });
  expect(dead.headers.get("location")).toBe(
    "/__spacefast/unlock?return=%2F&sf_access=link-invalid",
  );
  const deadJson = await get(runtime, LANES_HOST, "/__", {
    method: "POST",
    headers: {
      accept: "application/json",
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
    },
    body: new URLSearchParams({ link: `${LINK_PREFIX}not-a-real-link-0123456789` }),
  });
  expect(deadJson.status).toBe(200);
  expect(await deadJson.json()).toEqual({
    redirect: "/__spacefast/unlock?return=%2F&sf_access=link-invalid",
  });
});

test("/__spacefast/session reads the session and DELETE signs out of this Space", async () => {
  const anonymous = await get(runtime, LANES_HOST, "/__spacefast/session", {
    headers: { cookie: `${RETURNING_MARKER}=1` },
  });
  expect(await anonymous.json()).toEqual({ data: { state: "anonymous" } });
  expect(returningAccountSetCookie(anonymous)).toContain("Max-Age=0");
  const options = await get(runtime, LANES_HOST, "/__spacefast/session", { method: "OPTIONS" });
  expect(options.headers.get("allow")).toBe("GET, HEAD, DELETE, OPTIONS");

  const entered = await landHandoff(
    runtime,
    LANES_HOST,
    accountHandoff(LANES_HOST, LANES_SPACE, "link:lnk_page_share"),
    "/docs/",
  );
  const cookie = sessionCookie(entered);
  const signedIn = await get(runtime, LANES_HOST, "/__spacefast/session", { headers: { cookie } });
  const first = (await signedIn.json()).data;
  expect(first.state).toBe("authenticated");
  expect(first.displayName).toBe("Returning Editor");
  expect(first.canManage).toBeUndefined();
  expect(first.revision).toMatch(/^[a-f0-9]{64}$/);
  expect(returningAccountSetCookie(signedIn)).toBe("");

  const crossSite = await get(runtime, LANES_HOST, "/__spacefast/session", {
    method: "DELETE",
    headers: { cookie, origin: "https://elsewhere.example" },
  });
  expect(crossSite.status).toBe(403);
  expect((await get(runtime, LANES_HOST, "/docs/", { headers: { cookie } })).status).toBe(200);

  const deleted = await get(runtime, LANES_HOST, "/__spacefast/session?return=%2Fdocs%2F", {
    method: "DELETE",
    headers: {
      cookie: `${cookie}; ${RETURNING_MARKER}=1`,
      origin: `https://${LANES_HOST}`,
      accept: "application/json",
      "x-spacefast-session-revision": first.revision,
    },
  });
  expect(deleted.status).toBe(200);
  expect(await deleted.json()).toEqual({ data: { state: "anonymous", next: "/docs/" } });
  expect(sessionCookie(deleted)).toBe("__Host-spacefast_session=");
  expect(returningAccountSetCookie(deleted)).toContain("Max-Age=0");
  expect(existsSync(sessionRecordPath(LANES_SPACE, cookie))).toBe(false);

  const invalidCookie = cookie.slice(0, -1) + (cookie.endsWith("0") ? "1" : "0");
  for (const remaining of [RETURNING_MARKER + "=1", `${invalidCookie}; ${RETURNING_MARKER}=1`]) {
    const expired = await get(runtime, LANES_HOST, "/__spacefast/session", {
      method: "DELETE",
      headers: {
        cookie: remaining,
        origin: `https://${LANES_HOST}`,
        "x-spacefast-session-revision": first.revision,
      },
    });
    expect(expired.status).toBe(200);
    expect((await expired.json()).data.state).toBe("anonymous");
    const visitorCookies = expired.headers
      .getSetCookie()
      .filter((v) => v.startsWith("__Host-spacefast_session="));
    expect(visitorCookies.at(-1)).toContain("Max-Age=0");
    expect(returningAccountSetCookie(expired)).toContain("Max-Age=0");
    expect(systemViewCookie(expired)).toBe("__Host-spacefast_system_view=");
    expect(frameSessionSetCookie(expired)).toContain("Max-Age=0");
  }

  const replacement = await landHandoff(
    runtime,
    LANES_HOST,
    accountHandoff(LANES_HOST, LANES_SPACE, "link:lnk_page_share"),
    "/docs/",
  );
  const newCookie = sessionCookie(replacement);
  const readReplacement = () =>
    get(runtime, LANES_HOST, "/__spacefast/session", { headers: { cookie: newCookie } });
  const current = (await (await readReplacement()).json()).data;
  expect(current.principal).toBe(first.principal);
  expect(current.revision).toMatch(/^[a-f0-9]{64}$/);
  expect(current.revision).not.toBe(first.revision);
  const stale = await get(runtime, LANES_HOST, "/__spacefast/session", {
    method: "DELETE",
    headers: {
      cookie: newCookie,
      origin: `https://${LANES_HOST}`,
      "x-spacefast-session-revision": first.revision,
    },
  });
  expect(stale.status).toBe(412);
  expect(stale.headers.getSetCookie()).toEqual([]);
  expect((await (await readReplacement()).json()).data).toEqual(current);
  expect(existsSync(sessionRecordPath(LANES_SPACE, newCookie))).toBe(true);

  // A DELETE already accepted with the old cookie can deliver its expiry
  // header after the replacement cookie. Browsers apply it by name and path.
  const afterLateExpiry = await get(runtime, LANES_HOST, "/__spacefast/session", {
    headers: { cookie: sessionCookie(deleted) },
  });
  expect((await afterLateExpiry.json()).data.state).toBe("anonymous");
  expect((await (await readReplacement()).json()).data).toEqual(current);

  const unversioned = await get(runtime, LANES_HOST, "/__spacefast/session", {
    method: "DELETE",
    headers: {
      cookie: newCookie,
      origin: `https://${LANES_HOST}`,
    },
  });
  expect(unversioned.status).toBe(200);
  expect(sessionCookie(unversioned)).toBe("__Host-spacefast_session=");
  expect(existsSync(sessionRecordPath(LANES_SPACE, newCookie))).toBe(false);
  const legacy = await get(runtime, LANES_HOST, RUNTIME_ACCESS_SESSION_PATH, { method: "DELETE" });
  expect(legacy.status).toBe(405);
});

test.each([
  { role: "viewer", canManage: false },
  { role: "manager", canManage: true },
])(
  "/__spacefast/session exposes only the bar hints for a signed $role",
  async ({ role, canManage }) => {
    const entered = await landHandoff(
      runtime,
      LANES_HOST,
      handoffToken(LANES_HOST, LANES_SPACE, ["link:lnk_page_share"], {
        principal: "account:usr_bar_hint",
        profile: { name: "Signed Name", email: "private@example.test" },
        spaceRole: role,
      }),
      "/docs/",
    );
    const session = await get(runtime, LANES_HOST, "/__spacefast/session", {
      headers: { cookie: sessionCookie(entered) },
    });
    expect(await session.json()).toEqual({
      data: {
        state: "authenticated",
        principal: "account:usr_bar_hint",
        displayName: "Signed Name",
        revision: expect.stringMatching(/^[a-f0-9]{64}$/),
        canManage,
      },
    });
  },
);

test("peer session verification observes the cookie without replacing it", async () => {
  const verify = (cookie: string) =>
    get(runtime, LANES_HOST, "/__spacefast/session/verify", { headers: { cookie } });
  for (const cookie of [
    `${RETURNING_MARKER}=1`,
    `__Host-spacefast_session=invalid; ${RETURNING_MARKER}=1`,
    `__Host-spacefast_session=${STATELESS_SESSION_PREFIX}invalid; ${RETURNING_MARKER}=1`,
  ]) {
    const response = await verify(cookie);
    expect(response.headers.getSetCookie()).toEqual([]);
    expect(response.status).toBe(200);
    expect(await response.json()).toEqual({ data: { state: "anonymous" } });
  }

  const entered = await landHandoff(
    runtime,
    LANES_HOST,
    accountHandoff(LANES_HOST, LANES_SPACE, "link:lnk_page_share"),
    "/docs/",
  );
  const cookie = sessionCookie(entered);
  const read = () => get(runtime, LANES_HOST, "/__spacefast/session", { headers: { cookie } });
  const session = (await (await read()).json()).data;
  expect(session.state).toBe("authenticated");
  expect(session.revision).toMatch(/^[a-f0-9]{64}$/);
  const changeProjection = (generation: number) =>
    putRoute(runtime, LANES_SPACE, "production", {
      version_id: LANES_VERSION,
      config: accessConfig({
        spaceId: LANES_SPACE,
        grants: lanesGrants(),
        generation,
        accessPage: lanesAccessPage(),
      }),
    });
  await changeProjection(1);
  try {
    const record = sessionRecordPath(LANES_SPACE, cookie);
    const saved = record + ".saved";
    renameSync(record, saved);
    try {
      const missing = await verify(cookie);
      expect(missing.headers.getSetCookie()).toEqual([]);
      expect(await missing.json()).toEqual({ data: { state: "anonymous" } });
      await Bun.write(record, "{");
      const unavailable = await verify(cookie);
      expect(unavailable.status).toBe(503);
      expect(unavailable.headers.getSetCookie()).toEqual([]);
      expect((await unavailable.json()).code).toBe("space_identity_unavailable");
    } finally {
      renameSync(saved, record);
    }
    const verified = await verify(cookie);
    expect(verified.headers.getSetCookie()).toEqual([]);
    expect(verified.headers.get("cache-control")).toContain("no-store");
    expect(await verified.json()).toEqual({
      data: { state: "authenticated", revision: session.revision },
    });
    const refreshed = await read();
    expect((await refreshed.json()).data).toEqual(session);
    expect(sessionPayload(sessionCookie(refreshed)).accessGeneration).toBe(1);
  } finally {
    await changeProjection(0);
  }
});

test("a known link unfurler gets a public-face card for a private page, everyone else the 403", async () => {
  const slack = { "user-agent": "Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)" };
  type PublicPreview = {
    title?: string;
    description?: string;
    image?: string;
    hideDetails?: boolean;
  };
  const reactivate = (publicPreview: PublicPreview | null) =>
    putRoute(runtime, LANES_SPACE, "production", {
      version_id: LANES_VERSION,
      config: accessConfig({
        spaceId: LANES_SPACE,
        grants: lanesGrants(),
        accessPage:
          publicPreview === null ? lanesAccessPage() : { ...lanesAccessPage(), publicPreview },
      }),
    });
  try {
    await reactivate(null);
    const bare = await get(runtime, LANES_HOST, "/docs/secret-plan/", { headers: slack });
    expect(bare.status).toBe(200);
    expect(bare.headers.get("cache-control")).toBe("private, no-store");
    expect(bare.headers.get("set-cookie")).toBeNull();
    const bareHtml = await bare.text();
    expect(bareHtml).toContain(`<meta property="og:title" content="${LANES_HOST}">`);
    expect(bareHtml).not.toContain("Design Handbook");
    expect(bareHtml).not.toContain("secret-plan");
    expect(bareHtml).not.toContain("docs of");
    expect(bareHtml).not.toContain("og:image");

    await reactivate({
      title: "Acme Briefing",
      description: "Quarterly notes for the board.",
      image: "/og.png",
    });
    const card = await (
      await get(runtime, LANES_HOST, "/docs/", {
        headers: { "user-agent": "Mozilla/5.0 (compatible; Discordbot/2.0)" },
      })
    ).text();
    expect(card).toContain('<meta property="og:title" content="Acme Briefing">');
    expect(card).toContain('content="Quarterly notes for the board."');
    expect(card).toContain(`<meta property="og:image" content="https://${LANES_HOST}/og.png">`);

    await reactivate({ title: "Acme Briefing", hideDetails: true });
    const opaque = await (await get(runtime, LANES_HOST, "/docs/", { headers: slack })).text();
    expect(opaque).toContain('content="Private Space on Spacefast"');
    expect(opaque).not.toContain("Acme Briefing");

    expect((await get(runtime, LANES_HOST, "/docs/")).status).toBe(403);
    expect(
      (
        await get(runtime, LANES_HOST, "/docs/", {
          headers: { ...slack, "x-sf-authorization": "Bearer sfl_not-a-real-link-0123456789" },
        })
      ).status,
    ).toBe(403);
  } finally {
    await reactivate(null);
  }
});

test("a white-label host's unfurl card names its own platform", async () => {
  const branded = await startRuntime({
    visitorScheme: "https",
    env: {
      SPACEFAST_INSECURE_COOKIES: "",
      SPACEFAST_BRAND_JSON: JSON.stringify({ name: "Partner Cloud" }),
    },
  });
  try {
    await deploy(branded, {
      spaceId: LANES_SPACE,
      versionId: LANES_VERSION,
      files: { "index.html": "<h1>private</h1>\n" },
      activate: {
        route_name: "production",
        production_hostnames: [LANES_HOST],
        version_hostnames: [],
        config: accessConfig({
          spaceId: LANES_SPACE,
          grants: lanesGrants(),
          accessPage: { ...lanesAccessPage(), publicPreview: { hideDetails: true } },
        }),
      },
    });
    const card = await (
      await get(branded, LANES_HOST, "/docs/", {
        headers: { "user-agent": "Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)" },
      })
    ).text();
    expect(card).toContain('<meta property="og:title" content="Private Space on Partner Cloud">');
    expect(card).toContain('<meta property="og:site_name" content="Partner Cloud">');
    expect(card).not.toContain("Spacefast");
  } finally {
    branded.stop();
  }
});

test("SF-Authorization admits exactly like X-SF-Authorization", async () => {
  const linked = await get(runtime, LANES_HOST, "/docs/", {
    headers: { "sf-authorization": `Bearer ${LINK_TOKEN}` },
  });
  expect(linked.status).toBe(200);
  expect(linked.headers.get("set-cookie")).toBeNull();
  const refused = await get(runtime, LANES_HOST, "/docs/", {
    headers: { "sf-authorization": "Bearer sfl_not-a-real-link-0123456789" },
  });
  expect(refused.status).toBe(403);
});

test("the deny surface renders the access page with every configured lane", async () => {
  const response = await get(runtime, LANES_HOST, "/docs/");
  expect(response.status).toBe(403);
  expect(response.headers.get("cache-control")).toBe("private, no-store");
  expect(response.headers.get("x-robots-tag")).toBe("noindex, nofollow");
  const html = await response.text();
  expect(html).toContain("Design Handbook is private");
  expect(html).toContain(">Continue with Spacefast</a>");
  expect(html).toContain('aria-describedby="sf-account-help"');
  expect(html).toContain(
    'id="sf-account-help" style="margin:0 0 8px;color:var(--sf-dim);font-size:13px">We&#039;ll use your Spacefast account to check whether you have access to this site.',
  );
  expect(html).toContain('href="/__spacefast/sign-in?return=%2Fdocs%2F"');
  expect(html).toContain('action="/__spacefast/unlock"');
  expect(html).toMatch(/name="csrf" value="[a-f0-9]{32}"/);
  expect(html).toContain('name="password"');
  expect(html).toContain('type="submit">Request access<svg');
  const requestDetails = html.match(
    /<details\b[^>]*class="[^"]*\bsf-access-request\b[^"]*"[^>]*>/,
  )?.[0];
  expect(requestDetails).toBeDefined();
  expect(requestDetails).not.toMatch(/\sopen(?:\s|>)/);
  expect(html).toContain('name="return" value="/docs/"');
  expect(html).toContain('<script src="/__spacefast/access/client.js" defer></script>');
  const clientScript = await get(runtime, LANES_HOST, "/__spacefast/access/client.js");
  expect(clientScript.status).toBe(200);
  expect(clientScript.headers.get("content-type")).toBe("application/javascript; charset=utf-8");
  expect(html).toContain("return=%2Fdocs%2F");

  const door = await get(runtime, LANES_HOST, "/__spacefast?return=%2Fdocs%2Fguide%2F");
  expect(door.status).toBe(403);
  expect(door.headers.get("cache-control")).toBe("private, no-store");
  const doorHtml = await door.text();
  expect(doorHtml).toContain('action="/__spacefast/unlock"');
  expect(doorHtml).toContain('name="return" value="/docs/guide/"');
  expect(doorHtml).toContain(">Continue with Spacefast</a>");
  expect(doorHtml).not.toContain(`docs of ${LANES_SPACE}`);

  const linked = await get(runtime, LANES_HOST, `/__/${LINK_TOKEN}`);
  const passThrough = await get(runtime, LANES_HOST, "/__spacefast?return=%2Fdocs%2Fguide%2F", {
    headers: { cookie: sessionCookie(linked) },
  });
  expect(passThrough.status).toBe(303);
  expect(passThrough.headers.get("location")).toBe("/docs/guide/");
});

test("state codes render as page states and never echo unknown values", async () => {
  const centralStateCopy = {
    "no-grant": "hasn&#039;t let you in yet",
    "sign-in-failed": "Sign-in didn&#039;t finish. Try again.",
    "link-expired": "That link has expired",
    "link-revoked": "That link was turned off",
    "link-invalid": "That link doesn&#039;t work anymore",
    "open-used": "That open link was already used",
  } as const;
  for (const [code, copy] of Object.entries(centralStateCopy)) {
    const rendered = await get(runtime, LANES_HOST, `/?sf_access=${code}`);
    expect(rendered.status).toBe(403);
    const html = await rendered.text();
    expect(html).toContain(copy);
    expect(html).toContain('name="return" value="/"');
  }

  const unknown = await get(runtime, LANES_HOST, "/?sf_access=<script>alert(1)</script>");
  const unknownHtml = await unknown.text();
  expect(unknownHtml).not.toContain("alert(1)");
  expect(unknownHtml).not.toContain('<p class="sf-copy sf-access-status"');
});

test("the JSON representation stays a machine-readable 403", async () => {
  const response = await get(runtime, LANES_HOST, "/docs/", {
    headers: { accept: "application/json", "sec-fetch-mode": "cors" },
  });
  expect(response.status).toBe(403);
  expect(response.headers.get("content-type")).toContain("application/problem+json");
  const body = await response.json();
  expect(body.code).toBe("access_denied");
});

test("an unclaimed space points the visitor at the link it cannot render", async () => {
  const response = await get(runtime, UNCLAIMED_HOST, "/docs/");
  expect(response.status).toBe(403);
  expect(response.headers.get("cache-control")).toBe("private, no-store");
  expect(response.headers.get("x-robots-tag")).toBe("noindex, nofollow");
  const html = await response.text();
  expect(html).toContain("Escaped Filter is private");
  expect(html).toContain("Ask your agent or check your logs for the link you need to unlock");
  expect(html).not.toContain('name="password"');
  expect(html).not.toContain("sf-access-account");

  const opened = await get(runtime, UNCLAIMED_HOST, `/__/${UNCLAIMED_LINK_TOKEN}`);
  expect(opened.status).toBe(303);
  expect(opened.headers.get("location")).toBe("/docs/");
  const cookie = (opened.headers.get("set-cookie") ?? "").split(";")[0] ?? "";
  const followed = await get(runtime, UNCLAIMED_HOST, "/docs/", { headers: { cookie } });
  expect(followed.status).toBe(200);
  expect(await followed.text()).toContain(`docs of ${UNCLAIMED_SPACE}`);
});

test("a fenced space keeps the uniform deny even while unclaimed", async () => {
  const response = await get(runtime, FENCED_HOST, "/docs/");
  expect(response.status).toBe(403);
  const html = await response.text();
  expect(html).toContain("This page is private");
  expect(html).not.toContain("Ask your agent");
  expect(html).not.toContain("Fenced Space");
});

test("the password lane verifies centrally and enters through one single-use handoff", async () => {
  const submitted = await get(runtime, LANES_HOST, "/__spacefast/access/password", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
    },
    body: new URLSearchParams({ password: PASSWORD, return: "/docs/" }),
  });
  expect(submitted.status).toBe(303);
  expect(submitted.headers.get("set-cookie")).toBeNull();
  expect(submitted.headers.get("referrer-policy")).toBe("no-referrer");
  const entry = new URL(submitted.headers.get("location") ?? "", `https://${LANES_HOST}`);
  expect(entry.pathname.startsWith("/__spacefast/in/")).toBe(true);
  expect(entry.searchParams.get("return")).toBe("/docs/");
  const entered = await get(runtime, LANES_HOST, `${entry.pathname}${entry.search}`);
  expect(entered.status).toBe(303);
  expect(entered.headers.get("location")).toBe("/docs/");
  expect(entered.headers.get("cache-control")).toBe("private, no-store");
  expect(entered.headers.get("referrer-policy")).toBe("no-referrer");
  expect(await entered.text()).toBe("");
  const replayed = await get(runtime, LANES_HOST, `${entry.pathname}${entry.search}`);
  expect(replayed.status).toBe(404);
  expect(replayed.headers.get("set-cookie")).toBeNull();
  const cookie = sessionCookie(entered);
  expect(cookie).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);
  const claims = sessionPayload(cookie);
  expect(claims.spaceId).toBe(LANES_SPACE);
  expect(claims.host).toBe(LANES_HOST);
  expect(claims.accessGeneration).toBe(0);
  expect(claims.sessionVersion).toBe(0);

  const admitted = await get(runtime, LANES_HOST, "/docs/", { headers: { cookie } });
  expect(admitted.status).toBe(200);
  expect(await admitted.text()).toContain("docs of spc_access_page_lanes");
  const session = await get(runtime, LANES_HOST, RUNTIME_ACCESS_SESSION_PATH, {
    headers: { cookie },
  });
  expect(await session.json()).toEqual({ data: { state: "anonymous" } });

  const call = exchangeRequests.findLast(
    (request) => request.pathname === "/acquire/runtime-page/password",
  );
  expect(call).toBeDefined();
  expect(call?.headers["spacefast-runtime-exchange"]).toBe(EXCHANGE_CREDENTIAL);
  expect(call?.headers["spacefast-visitor-ip"]).toBeDefined();
  expect(call?.form.get("host")).toBe(LANES_HOST);
  expect(call?.form.get("landingPath")).toBe("/docs/");

  const signedInWithoutBar = await landHandoff(
    runtime,
    LANES_HOST,
    accountHandoff(LANES_HOST, LANES_SPACE, "password:pwd_page_test"),
    "/docs/",
  );
  expect(sessionPayload(sessionCookie(signedInWithoutBar)).principal).toBe(
    "account:usr_returning_editor",
  );
  expect(returningAccountSetCookie(signedInWithoutBar)).toBe("");
  const lanesConfig = accessConfig({
    spaceId: LANES_SPACE,
    grants: lanesGrants(),
    accessPage: lanesAccessPage(),
  });
  const withBar = (injection: boolean) =>
    putRoute(runtime, LANES_SPACE, "production", {
      version_id: LANES_VERSION,
      config: {
        ...lanesConfig,
        sdk: {
          revision: `sdk-lanes-bar-${injection}`,
          injection,
          config: {
            bar: {
              frame_url: "https://access.access-page.test/bar/spc_access_page_lanes",
              dashboard_url: "https://my.access-page.test/spaces/spc_access_page_lanes",
            },
          },
        },
      },
    });
  await withBar(false);
  const injectionOff = await landHandoff(
    runtime,
    LANES_HOST,
    accountHandoff(LANES_HOST, LANES_SPACE, "password:pwd_page_test"),
    "/docs/",
  );
  expect(sessionPayload(sessionCookie(injectionOff)).principal).toBe(
    "account:usr_returning_editor",
  );
  expect(returningAccountSetCookie(injectionOff)).toBe("");
  await withBar(true);
  const signedIn = await landHandoff(
    runtime,
    LANES_HOST,
    accountHandoff(LANES_HOST, LANES_SPACE, "password:pwd_page_test"),
    "/docs/",
  );
  expect(returningAccountSetCookie(signedIn)).toStartWith(`${RETURNING_MARKER}=1`);
  const accountCookie = sessionCookie(signedIn);
  const again = await get(runtime, LANES_HOST, "/__spacefast/access/password", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
      cookie: accountCookie,
    },
    body: new URLSearchParams({ password: PASSWORD, return: "/docs/" }),
  });
  expect(again.status).toBe(303);
  const reentry = new URL(again.headers.get("location") ?? "", `https://${LANES_HOST}`);
  const attached = await get(runtime, LANES_HOST, `${reentry.pathname}${reentry.search}`, {
    headers: { cookie: accountCookie },
  });
  expect(attached.status).toBe(303);
  expect(sessionPayload(sessionCookie(attached)).principal).toBe("account:usr_returning_editor");
  expect(returningAccountSetCookie(attached)).toBe("");
  const legacyAgain = await get(runtime, LANES_HOST, "/__spacefast/access/password", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
      cookie: accountCookie,
    },
    body: new URLSearchParams({ password: PASSWORD, return: "/docs/" }),
  });
  expect(legacyAgain.status).toBe(303);
  const legacyEntry = new URL(legacyAgain.headers.get("location") ?? "", `https://${LANES_HOST}`);
  const legacyToken = decodeURIComponent(legacyEntry.pathname.split("/").at(-1) ?? "");
  const legacyAttached = await get(
    runtime,
    LANES_HOST,
    `/__sf/redeem?${new URLSearchParams({ sf_token: legacyToken, return: "/docs/" })}`,
    { headers: { cookie: accountCookie } },
  );
  expect(legacyAttached.status).toBe(303);
  expect(sessionPayload(sessionCookie(legacyAttached)).principal).toBe(
    "account:usr_returning_editor",
  );
  expect(returningAccountSetCookie(legacyAttached)).toStartWith(`${RETURNING_MARKER}=1`);
  await putRoute(runtime, LANES_SPACE, "production", {
    version_id: LANES_VERSION,
    config: lanesConfig,
  });
});

test("a wrong password bounces back to the page with an allowlisted state", async () => {
  const submitWrongPassword = (cookie = "") =>
    get(runtime, LANES_HOST, "/__spacefast/access/password", {
      method: "POST",
      headers: {
        "content-type": "application/x-www-form-urlencoded",
        origin: `https://${LANES_HOST}`,
        cookie,
      },
      body: new URLSearchParams({ password: "wrong password", return: "/docs/" }),
    });
  const passwordBrowser = () =>
    exchangeRequests.findLast((entry) => entry.pathname === "/acquire/runtime-page/password")
      ?.headers["spacefast-visitor-browser"];
  const submitted = await submitWrongPassword();
  expect(submitted.status).toBe(303);
  expect(submitted.headers.get("location")).toBe("/docs/?sf_access=invalid-password");
  const browser = passwordBrowser();
  expect(browser).toMatch(/^anon_[a-f0-9]{32}$/);
  const cookie = (submitted.headers.get("set-cookie") ?? "").split(";")[0] ?? "";
  expect(cookie).toContain("=sfa1_");
  await submitWrongPassword(cookie);
  expect(passwordBrowser()).toBe(browser);

  const rendered = await get(runtime, LANES_HOST, "/docs/?sf_access=invalid-password");
  const html = await rendered.text();
  expect(html).toContain("That password didn&#039;t work.");
});

test("central rate limiting surfaces as its own state", async () => {
  const submitted = await get(runtime, LANES_HOST, "/__spacefast/access/password", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
    },
    body: new URLSearchParams({ password: "rate-limited-password", return: "/" }),
  });
  expect(submitted.status).toBe(303);
  expect(submitted.headers.get("location")).toBe("/?sf_access=rate-limited");
});

test("cross-site password submissions are refused", async () => {
  const submitted = await get(runtime, LANES_HOST, "/__spacefast/access/password", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: "https://evil.example",
    },
    body: new URLSearchParams({ password: PASSWORD, return: "/" }),
  });
  expect(submitted.status).toBe(403);
  expect(submitted.headers.get("set-cookie")).toBeNull();
});

const originMetadataCases: Array<{
  name: string;
  origin?: string;
  secFetchSite?: string;
  accepted: boolean;
}> = [
  { name: "absent Origin + absent Sec-Fetch-Site", accepted: false },
  { name: "absent Origin + Sec-Fetch-Site none", secFetchSite: "none", accepted: false },
  {
    name: "absent Origin + Sec-Fetch-Site same-origin",
    secFetchSite: "same-origin",
    accepted: true,
  },
  {
    name: "absent Origin + Sec-Fetch-Site cross-site",
    secFetchSite: "cross-site",
    accepted: false,
  },
  {
    name: "absent Origin + Sec-Fetch-Site same-site",
    secFetchSite: "same-site",
    accepted: false,
  },
  {
    name: "same host with a different scheme",
    origin: `http://${LANES_HOST}`,
    secFetchSite: "same-origin",
    accepted: false,
  },
  {
    name: "null Origin + Sec-Fetch-Site same-origin",
    origin: "null",
    secFetchSite: "same-origin",
    accepted: true,
  },
  { name: "null Origin + absent Sec-Fetch-Site", origin: "null", accepted: false },
  {
    name: "null Origin + Sec-Fetch-Site none",
    origin: "null",
    secFetchSite: "none",
    accepted: false,
  },
  {
    name: "null Origin + Sec-Fetch-Site same-site",
    origin: "null",
    secFetchSite: "same-site",
    accepted: false,
  },
  {
    name: "null Origin + Sec-Fetch-Site cross-site",
    origin: "null",
    secFetchSite: "cross-site",
    accepted: false,
  },
  {
    name: "null Origin + unrecognized Sec-Fetch-Site",
    origin: "null",
    secFetchSite: "unexpected",
    accepted: false,
  },
];

test.each(originMetadataCases)("password origin metadata contract: $name", async (entry) => {
  const submitted = await get(runtime, LANES_HOST, "/__spacefast/access/password", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      ...(entry.origin === undefined ? {} : { origin: entry.origin }),
      ...(entry.secFetchSite === undefined ? {} : { "sec-fetch-site": entry.secFetchSite }),
    },
    body: new URLSearchParams({ password: PASSWORD, return: "/" }),
  });
  expect(submitted.status).toBe(entry.accepted ? 303 : 403);
  expect(submitted.headers.get("set-cookie")).toBeNull();
  if (entry.accepted) {
    expect(submitted.headers.get("location")).toStartWith("/__spacefast/in/");
  }
});

test("the request-invite lane relays centrally and remembers only the requested scope", async () => {
  const recordsBefore = sessionRecords(LANES_SPACE);
  const submitted = await get(runtime, LANES_HOST, "/__spacefast/access/request", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
    },
    body: new URLSearchParams({
      email: "visitor@example.com",
      message: "It's me",
      return: "/docs/",
    }),
  });
  expect(submitted.status).toBe(303);
  expect(submitted.headers.get("location")).toBe("/docs/?sf_access=request-sent");
  const requested = sessionCookie(submitted);
  expect(requested).toStartWith(`__Host-spacefast_session=${STATELESS_SESSION_PREFIX}`);
  expect(sessionRecords(LANES_SPACE)).toEqual(recordsBefore);

  const statusLine = async (code: string) => {
    const html = await (
      await get(runtime, LANES_HOST, `/docs/?sf_access=${code}`, {
        headers: { cookie: requested },
      })
    ).text();
    expect(html).not.toContain("Request again</summary>");
    return /<p class="sf-copy sf-access-status[^"]*" role="status">(.*?)<\/p>/.exec(html)?.[1];
  };
  expect(await statusLine("request-sent")).toBe(
    "Request sent. We&#039;ll email you if the owner lets you in.",
  );

  const rendered = await get(runtime, LANES_HOST, "/docs/guide/", {
    headers: { cookie: requested },
  });
  const html = await rendered.text();
  expect(html).toContain(
    `Access requested for ${LANES_HOST}/docs. We'll email you if the owner lets you in.`,
  );
  expect(html).not.toContain("confirm");
  expect(html).toContain("Request again</summary>");
  expect(html).not.toContain("Request access</summary>");

  const unrelated = await get(runtime, LANES_HOST, "/admin/", {
    headers: { cookie: requested },
  });
  const unrelatedHtml = await unrelated.text();
  expect(unrelatedHtml).toContain("Request access</summary>");
  expect(unrelatedHtml).not.toContain(`Access requested for ${LANES_HOST}/docs.`);

  const call = exchangeRequests.findLast(
    (request) => request.pathname === "/acquire/runtime-page/request",
  );
  expect(call?.form.get("email")).toBe("visitor@example.com");
  expect(call?.form.get("message")).toBe("It's me");
  const browser = call?.headers["spacefast-visitor-browser"];
  expect(browser).toMatch(/^anon_[a-f0-9]{32}$/);

  const rootRequest = await get(runtime, LANES_HOST, "/__spacefast/access/request", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
      cookie: requested,
    },
    body: new URLSearchParams({ email: "visitor@example.com", return: "/" }),
  });
  expect(rootRequest.status).toBe(303);
  expect(
    exchangeRequests.findLast((request) => request.pathname === "/acquire/runtime-page/request")
      ?.headers["spacefast-visitor-browser"],
  ).toBe(browser);
  const rootPage = await get(runtime, LANES_HOST, "/", {
    headers: { cookie: sessionCookie(rootRequest) },
  });
  expect(await rootPage.text()).toContain(`Access requested for ${LANES_HOST}.`);
});

test("an invalid email never leaves this host", async () => {
  const before = exchangeRequests.length;
  const submitted = await get(runtime, LANES_HOST, "/__spacefast/access/request", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${LANES_HOST}`,
    },
    body: new URLSearchParams({ email: "not-an-email", return: "/" }),
  });
  expect(submitted.status).toBe(303);
  expect(submitted.headers.get("location")).toBe("/?sf_access=request-failed");
  expect(exchangeRequests.length).toBe(before);
});

test("identity-bound spaces probe the account session silently, once per browser", async () => {
  const probe = await get(runtime, SILENT_HOST, "/docs/", {
    headers: { "sec-fetch-dest": "document" },
  });
  expect(probe.status).toBe(302);
  const location = probe.headers.get("location") ?? "";
  expect(location.startsWith(ACCOUNT_URL)).toBe(true);
  expect(location).toContain("prompt=none");
  expect(location).toContain("return=%2Fdocs%2F");
  const guard = sessionCookie(probe);
  expect(guard).toStartWith(`__Host-spacefast_session=${STATELESS_SESSION_PREFIX}`);
  expect(sessionRecords(SILENT_SPACE)).toEqual([]);

  const rendered = await get(runtime, SILENT_HOST, "/docs/", {
    headers: { cookie: guard },
  });
  expect(rendered.status).toBe(403);
  expect(await rendered.text()).toContain(">Continue with Spacefast</a>");

  const replayed = await get(runtime, CHAIN_HOST, "/docs/", {
    headers: { cookie: guard, "sec-fetch-dest": "document" },
  });
  expect(replayed.status).toBe(302);
  expect(replayed.headers.get("location") ?? "").toContain("prompt=none");

  const tokened = await get(runtime, SILENT_HOST, `/docs/?__=${LINK_TOKEN}`, {
    headers: { "sec-fetch-dest": "document" },
  });
  expect(tokened.status).toBe(302);
  expect(tokened.headers.get("location") ?? "").toContain("prompt=none");
});

test("a session that expired still explains itself on the next navigation", async () => {
  const dead = `${RECORDED_SESSION_PREFIX}${"0".repeat(64)}.${"0".repeat(64)}`;
  const cleared = await get(runtime, LANES_HOST, "/docs/", {
    headers: { cookie: `__Host-spacefast_session=${dead}` },
  });
  expect(cleared.status).toBe(403);
  expect(await cleared.text()).toContain("Your access expired");
  const replacement = sessionCookie(cleared);
  expect(replacement).toStartWith(`__Host-spacefast_session=${STATELESS_SESSION_PREFIX}`);
  expect(replacement).not.toContain(dead);

  const next = await get(runtime, LANES_HOST, "/docs/", {
    headers: { cookie: replacement },
  });
  expect(next.status).toBe(403);
  expect(await next.text()).toContain("Your access expired");

  expect(sessionPayload(replacement).authorities).toBeUndefined();
  expect(
    (await get(runtime, LANES_HOST, "/docs/guide/", { headers: { cookie: replacement } })).status,
  ).toBe(403);
});

test("a bounced silent probe renders the page instead of looping", async () => {
  const checked = await get(runtime, SILENT_HOST, "/docs/?sf_access=checked");
  expect(checked.status).toBe(403);
  const html = await checked.text();
  expect(html).toContain(">Continue with Spacefast</a>");
  expect(html).not.toContain("Use another account");

  const noGrant = await get(runtime, SILENT_HOST, "/docs/?sf_access=no-grant");
  const noGrantHtml = await noGrant.text();
  expect(noGrantHtml).toContain("hasn&#039;t let you in yet");
  expect(noGrantHtml).not.toContain(">Continue with Spacefast</a>");
  expect(noGrantHtml).not.toContain("Already signed in?");
  expect(noGrantHtml).toContain(
    '<a class="sf-button sf-access-account" href="/__spacefast/sign-in?return=%2Fdocs%2F">Check access</a>',
  );
  expect(noGrantHtml).not.toContain("Check access again");
  expect(noGrantHtml.indexOf(">Check access</a>")).toBeLessThan(
    noGrantHtml.indexOf('<div class="sf-access-request">'),
  );
  expect(noGrantHtml).not.toContain("data-sf-access-popup");
  expect(noGrantHtml).toContain("/__spacefast/access/client.js");
  expect(noGrantHtml).toContain('type="submit">Request access<svg');
  const switchHref = noGrantHtml.match(/href="([^"]+)">Use another account<\/a>/)?.[1];
  expect(switchHref).toBe("/__spacefast/sign-in?return=%2Fdocs%2F&amp;prompt=select_account");
  expect(noGrantHtml).toContain(
    `<a class="sf-button sf-button-quiet sf-access-dashboard" href="${DASHBOARD_ORIGIN}/">Open dashboard<svg`,
  );
  const switchStart = await get(runtime, SILENT_HOST, switchHref?.replaceAll("&amp;", "&") ?? "");
  expect(switchStart.status).toBe(302);
  const switchLocation = new URL(switchStart.headers.get("location") ?? "");
  expect(`${switchLocation.origin}${switchLocation.pathname}`).toBe(ACCOUNT_URL);
  expect(switchLocation.searchParams.get("prompt")).toBe("select_account");
  expect(switchLocation.searchParams.get("return")).toBe("/docs/");
  const barSwitch = await get(
    runtime,
    SILENT_HOST,
    "/__spacefast/sign-in?return=%2Fdocs%2F&prompt=select_account",
  );
  expect(barSwitch.status).toBe(302);
  const barSwitchLocation = new URL(barSwitch.headers.get("location") ?? "");
  expect(`${barSwitchLocation.origin}${barSwitchLocation.pathname}`).toBe(ACCOUNT_URL);
  expect(barSwitchLocation.searchParams.get("prompt")).toBe("select_account");
  expect(barSwitchLocation.searchParams.get("return")).toBe("/docs/");

  const lanesNoGrant = await get(runtime, LANES_HOST, "/docs/?sf_access=no-grant");
  const lanesHtml = await lanesNoGrant.text();
  expect(lanesHtml).not.toContain(">Continue with Spacefast</a>");
  expect(lanesHtml).not.toContain("<details");
  expect(lanesHtml).toContain(
    '<div class="sf-access-or" aria-hidden="true">or</div><div class="sf-access-request"><form',
  );
  const check = lanesHtml.indexOf(">Check access</a>");
  const invite = lanesHtml.indexOf('type="submit">Request access');
  const switchAccount = lanesHtml.indexOf(">Use another account</a>");
  expect(check).toBeGreaterThan(-1);
  expect(invite).toBeGreaterThan(check);
  expect(switchAccount).toBeGreaterThan(invite);
  expect(lanesHtml.indexOf(">Open dashboard<svg")).toBeGreaterThan(switchAccount);
  expect(lanesHtml).toContain(
    '<div class="sf-actions sf-access-more"><a class="sf-button sf-button-quiet sf-access-switch"',
  );
  expect(noGrantHtml).toContain(
    '<label class="sf-access-field-label" for="sf-access-request-email">',
  );
  expect(noGrantHtml).toContain('id="sf-access-request-email"');
  expect(noGrantHtml).toContain(
    '<label class="sf-access-field-label" for="sf-access-request-message">',
  );
  expect(noGrantHtml).toContain('id="sf-access-request-message"');
  expect(noGrantHtml).not.toContain("Requesting as");
  expect(noGrantHtml).toContain(
    '<div class="sf-access-or" aria-hidden="true">or</div><div class="sf-access-request"><form',
  );
});

test("an account the Space refused asks for access as itself, never typing its email", async () => {
  // Signed in to the Space through its share link, so the session knows the
  // account, but /admin/ is outside the link's reach.
  const token = handoffToken(CHAIN_HOST, CHAIN_SPACE, ["link:lnk_chain_share"], {
    principal: "account:usr_refused_reader",
    profile: { name: "Refused Reader", email: "reader&co@example.com" },
  });
  const entered = await landHandoff(runtime, CHAIN_HOST, token, "/docs/");
  expect(entered.status).toBe(303);
  const cookie = sessionCookie(entered);
  expect(cookie).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);

  const refused = await get(runtime, CHAIN_HOST, "/admin/?sf_access=no-grant", {
    headers: { cookie },
  });
  expect(refused.status).toBe(403);
  const html = await refused.text();
  expect(html).not.toContain('type="email"');
  expect(html).not.toContain('id="sf-access-request-email"');
  expect(html).not.toContain("you@example.com");
  expect(html).toContain('<input type="hidden" name="email" value="reader&amp;co@example.com">');
  expect(html).toContain("Requesting as reader&amp;co@example.com</p>");
  expect(html).toContain('id="sf-access-request-message"');
  const check = html.indexOf(
    '<a class="sf-button sf-access-account" href="/__spacefast/sign-in?return=%2Fadmin%2F">Check access</a>',
  );
  const form = html.indexOf('<div class="sf-access-request">');
  expect(check).toBeGreaterThan(-1);
  expect(form).toBeGreaterThan(check);
  expect(html.indexOf(">Use another account</a>")).toBeGreaterThan(form);

  // The session's address wins over whatever the form posts.
  const submitted = await get(runtime, CHAIN_HOST, "/__spacefast/access/request", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${CHAIN_HOST}`,
      cookie,
    },
    body: new URLSearchParams({
      email: "someone-else@example.com",
      message: "Let me in",
      return: "/admin/",
    }),
  });
  expect(submitted.status).toBe(303);
  expect(submitted.headers.get("location")).toBe("/admin/?sf_access=request-sent");
  const call = exchangeRequests.findLast(
    (request) => request.pathname === "/acquire/runtime-page/request",
  );
  expect(call?.form.get("email")).toBe("reader&co@example.com");
  expect(call?.form.get("message")).toBe("Let me in");
  expect(call?.form.get("landingPath")).toBe("/admin/");

  // With no email posted at all, the session still names it.
  const bare = await get(runtime, CHAIN_HOST, "/__spacefast/access/request", {
    method: "POST",
    headers: {
      "content-type": "application/x-www-form-urlencoded",
      origin: `https://${CHAIN_HOST}`,
      cookie: sessionCookie(submitted) || cookie,
    },
    body: new URLSearchParams({ return: "/admin/" }),
  });
  expect(bare.status).toBe(303);
  expect(bare.headers.get("location")).toBe("/admin/?sf_access=request-sent");
  expect(
    exchangeRequests
      .findLast((request) => request.pathname === "/acquire/runtime-page/request")
      ?.form.get("email"),
  ).toBe("reader&co@example.com");
});

test("only a positively identified top-level document gets the silent redirect", async () => {
  const fetchRequest = await get(runtime, SILENT_HOST, "/docs/", {
    headers: { accept: "application/json", "sec-fetch-mode": "cors" },
  });
  expect(fetchRequest.status).toBe(403);

  const subresource = await get(runtime, SILENT_HOST, "/docs/", {
    headers: { "sec-fetch-dest": "image" },
  });
  expect(subresource.status).toBe(403);

  const unknown = await get(runtime, SILENT_HOST, "/docs/");
  expect(unknown.status).toBe(403);
});

test("a publisher access template keeps the working lane blocks", async () => {
  const rendered = await get(runtime, CUSTOM_HOST, "/");
  expect(rendered.status).toBe(403);
  const html = await rendered.text();
  expect(html).toContain("<h1>Acme gate</h1>");
  expect(html).toContain('action="/__spacefast/unlock"');
  expect(html).not.toContain("<p>fallback</p>");
  expect(html).not.toContain("sf-runtime:access-lanes:start");

  const expired = await get(runtime, CUSTOM_HOST, "/?sf_access=link-expired");
  const expiredHtml = await expired.text();
  expect(expiredHtml).toContain("That link has expired");
  expect(expiredHtml.split("That link has expired").length).toBe(2);

  const compiled = await (await get(runtime, CUSTOM_HOST, "/compiled/")).text();
  expect(compiled).toContain("<h1>Acme is private</h1>");
  expect(compiled).not.toContain("This Space is private</h1>");
  expect(compiled).toContain("--sf-access-primary:#ff603d");
  expect(compiled).toContain(
    ".sf-access-lanes .sf-button:not(.sf-button-quiet){background:var(--sf-access-primary)",
  );
  expect(compiled).toContain("<strong>Acme Studio</strong>");
  expect(compiled).toContain('src="https://acme.example/logo.png"');
});

test("a gate drops a logo stored behind that same gate and keeps the name", async () => {
  const html = await (await get(runtime, CUSTOM_HOST, "/brandpath/")).text();
  expect(html).toContain('action="/__spacefast/unlock"');
  expect(html).toContain("<strong>Acme Studio</strong>");
  expect(html).not.toContain('src="/brand/logo.svg"');
});

test("a gate drops any root-relative sf-logo image behind it, whatever its markup", async () => {
  const html = await (await get(runtime, CUSTOM_HOST, "/brandvariant/")).text();
  expect(html).toContain("<h1>Acme gate</h1>");
  expect(html).not.toContain("/brand/logo.svg");
  expect(html).not.toContain("/brand/mark.svg");
  // External logos and images that are not the logo are left alone.
  expect(html).toContain('<img class="sf-logo" src="https://acme.example/logo.png" alt="Acme">');
  expect(html).toContain('<img class="hero" src="/brand/hero.svg" alt="">');
});

test("a gate keeps a root-relative logo that a Public Grant lets anyone read", async () => {
  const route = (publicBrand: boolean) =>
    putRoute(runtime, CUSTOM_SPACE, "production", {
      version_id: CUSTOM_VERSION,
      config: accessConfig({
        spaceId: CUSTOM_SPACE,
        grants: [
          grant("grt_page_custom_pw", { kind: "password", credentialId: "pwd_custom" }),
          ...(publicBrand
            ? [
                {
                  ...grant("grt_page_custom_brand", { kind: "public" }),
                  resources: { include: ["/brand/**"], exclude: [] },
                },
              ]
            : []),
        ],
        accessPage: {
          displayName: "Acme",
          accountUrl: null,
          exchange: {
            passwordUrl: `${exchangeOrigin}/acquire/runtime-page/password`,
            tokenUrl: `${exchangeOrigin}/acquire/runtime-page/token`,
            emailUrl: `${exchangeOrigin}/acquire/runtime-page/email`,
            requestUrl: `${exchangeOrigin}/acquire/runtime-page/request`,
            logoutUrl: `${exchangeOrigin}/runtime/collaboration-sessions/revoke`,
            credential: EXCHANGE_CREDENTIAL,
          },
        },
      }),
      production_hostnames: [CUSTOM_HOST],
    });
  try {
    await route(true);
    const response = await get(runtime, CUSTOM_HOST, "/brandvariant/");
    expect(response.status).toBe(403);
    const html = await response.text();
    expect(html).toContain(
      '<img alt="Acme" src="/brand/logo.svg" class="brand sf-logo" width="28">',
    );
    expect(html).toContain("<img class='sf-logo' src='/brand/mark.svg'>");
  } finally {
    await route(false);
  }
});

test("a gate hidden on private links names neither the Space nor its logo", async () => {
  const route = (hidden: boolean) =>
    putRoute(runtime, CUSTOM_SPACE, "production", {
      version_id: CUSTOM_VERSION,
      config: accessConfig({
        spaceId: CUSTOM_SPACE,
        grants: [grant("grt_page_custom_pw", { kind: "password", credentialId: "pwd_custom" })],
        accessPage: {
          displayName: hidden ? null : "Acme",
          accountUrl: null,
          exchange: {
            passwordUrl: `${exchangeOrigin}/acquire/runtime-page/password`,
            tokenUrl: `${exchangeOrigin}/acquire/runtime-page/token`,
            emailUrl: `${exchangeOrigin}/acquire/runtime-page/email`,
            requestUrl: `${exchangeOrigin}/acquire/runtime-page/request`,
            logoutUrl: `${exchangeOrigin}/runtime/collaboration-sessions/revoke`,
            credential: EXCHANGE_CREDENTIAL,
          },
          publicPreview: { hideDetails: hidden },
        },
      }),
      production_hostnames: [CUSTOM_HOST],
    });
  try {
    await route(true);
    const hidden = await (await get(runtime, CUSTOM_HOST, "/compiled/")).text();
    expect(hidden).toContain('action="/__spacefast/unlock"');
    expect(hidden).not.toContain("Acme Studio");
    expect(hidden).not.toContain("acme.example/logo.png");
  } finally {
    await route(false);
  }
});

test("a sign-in that comes back without a code says it didn't finish unless the account was refused", async () => {
  async function callback(error: string | null) {
    const start = await get(runtime, LANES_HOST, "/__spacefast/sign-in?return=%2Fdocs%2F");
    expect(start.status).toBe(302);
    const authorize = new URL(start.headers.get("location") ?? "");
    const pending = (start.headers.get("set-cookie") ?? "").split(";", 1)[0] ?? "";
    const query = new URLSearchParams({
      state: authorize.searchParams.get("state") ?? "",
      iss: SIGN_IN_ISSUER,
    });
    if (error !== null) query.set("error", error);
    const back = await get(runtime, LANES_HOST, `/__spacefast/callback?${query}`, {
      headers: { cookie: pending },
    });
    expect(back.status, String(error)).toBe(303);
    return back.headers.get("location");
  }
  for (const error of [
    "temporarily_unavailable",
    "server_error",
    "interaction_required",
    "",
    null,
  ]) {
    expect(await callback(error), String(error)).toBe("/docs/?sf_access=sign-in-failed");
  }
  expect(await callback("access_denied")).toBe("/docs/?sf_access=no-grant");

  const failed = await get(runtime, LANES_HOST, "/docs/?sf_access=sign-in-failed");
  expect(failed.status).toBe(403);
  const html = await failed.text();
  expect(html).toContain("Sign-in didn&#039;t finish. Try again.");
  expect(html).not.toContain("hasn&#039;t let you in yet");
  expect(html).toContain(
    'href="/__spacefast/sign-in?return=%2Fdocs%2F">Continue with Spacefast</a>',
  );
  expect(html).not.toContain(">Check access</a>");
  // The request form stays behind its disclosure, as on a first visit.
  expect(html).toContain('<details class="sf-access-request">');
  expect(html).not.toContain('<div class="sf-access-request">');
});

test("the account lane lands its handoff at /__spacefast/in, bound to the browser that started it", async () => {
  const start = await get(runtime, LANES_HOST, "/__spacefast/access/account?return=%2Fdocs%2F");
  expect(start.status).toBe(302);
  const accountLocation = new URL(start.headers.get("location") ?? "");
  expect(accountLocation.origin + accountLocation.pathname).toBe(ACCOUNT_URL);
  expect(accountLocation.searchParams.get("return")).toBe("/docs/");
  expect(accountLocation.searchParams.has("prompt")).toBe(false);
  expect(accountLocation.searchParams.has("display")).toBe(false);

  // A handoff naming `browserState` redeems only beside the matching cookie.
  const stateCookieFor = (state: string) =>
    `__Host-spacefast_access_state_${state.slice(0, 16)}=${state}`;
  const browserState = "a".repeat(64);
  const stateCookie = stateCookieFor(browserState);
  const otherBrowserCookie = stateCookieFor("b".repeat(64));
  const token = handoffToken(LANES_HOST, LANES_SPACE, ["password:pwd_page_test"], {
    browserState,
  });

  const swapped = await landHandoff(runtime, LANES_HOST, token, "/docs/", otherBrowserCookie);
  expect(swapped.status).toBe(404);
  expect(swapped.headers.get("set-cookie")).toBeNull();

  const redeem = await landHandoff(runtime, LANES_HOST, token, "/docs/", stateCookie);
  expect(redeem.status).toBe(303);
  expect(redeem.headers.get("location")).toBe("/docs/");
  expect(redeem.headers.get("cache-control")).toBe("private, no-store");
  expect(redeem.headers.get("referrer-policy")).toBe("no-referrer");
  const cookie = sessionCookie(redeem);
  expect(cookie).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);
  expect(returningAccountSetCookie(redeem)).toBe("");
  const admitted = await get(runtime, LANES_HOST, "/docs/", { headers: { cookie } });
  expect(admitted.status).toBe(200);

  const replayed = await landHandoff(
    runtime,
    LANES_HOST,
    token,
    "/docs/",
    `${stateCookie}; ${cookie}`,
  );
  expect(replayed.status).toBe(404);
  expect(replayed.headers.get("set-cookie")).toBeNull();
});

test("a public Grant retains a signed-in account identity without team membership", async () => {
  const token = handoffToken(PUBLIC_HOST, PUBLIC_SPACE, [PUBLIC_AUTHORITY], {
    principal: "account:usr_public_voter",
    profile: {
      name: "Public Voter",
      avatar_url: "https://gravatar.com/avatar/public-voter",
    },
  });
  const redeem = await landHandoff(runtime, PUBLIC_HOST, token, "/");
  expect(redeem.status).toBe(303);
  expect(redeem.headers.get("location")).toBe("/");

  const cookie = sessionCookie(redeem);
  expect(cookie).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);
  expect(sessionPayload(cookie)).toMatchObject({
    principal: "account:usr_public_voter",
    profile: {
      name: "Public Voter",
      avatar_url: "https://gravatar.com/avatar/public-voter",
    },
    authorities: [{ r: PUBLIC_AUTHORITY }],
  });
  expect(sessionRecords(PUBLIC_SPACE)).toHaveLength(1);
  expect((await get(runtime, PUBLIC_HOST, "/", { headers: { cookie } })).status).toBe(200);
  const session = await get(runtime, PUBLIC_HOST, RUNTIME_ACCESS_SESSION_PATH, {
    headers: { cookie },
  });
  expect(session.status).toBe(200);
  expect(session.headers.get("cache-control")).toBe("private, no-store");
  expect(await session.json()).toEqual({
    data: {
      state: "authenticated",
      principal: "account:usr_public_voter",
      displayName: "Public Voter",
    },
  });
  const tampered = await get(runtime, PUBLIC_HOST, RUNTIME_ACCESS_SESSION_PATH, {
    headers: { cookie: `${cookie}x` },
  });
  expect(await tampered.json()).toEqual({ data: { state: "anonymous" } });
  const anotherHost = await get(runtime, LANES_HOST, RUNTIME_ACCESS_SESSION_PATH, {
    headers: { cookie },
  });
  expect(await anotherHost.json()).toEqual({ data: { state: "anonymous" } });
});

test("a returning account's silent start spends its marker and renews only through the Space's sign-in", async () => {
  const marker = `${RETURNING_MARKER}=1`;
  const start = await get(
    runtime,
    PUBLIC_HOST,
    "/__spacefast/access/account?silent=1&return=%2Fdocs%2F%3Fq%3Da%2520b%26__%3Dsfl_secret%26sf_access%3Dchecked",
    { headers: { cookie: marker } },
  );
  expect(start.status).toBe(302);
  const renewal = new URL(start.headers.get("location") ?? "");
  expect(`${renewal.origin}${renewal.pathname}`).toBe(ACCOUNT_URL);
  expect(renewal.searchParams.get("prompt")).toBe("none");
  expect(renewal.searchParams.get("return")).toBe("/docs/?q=a%20b");
  expect(returningAccountSetCookie(start)).toContain("Max-Age=0");
  const manifest = await get(runtime, PUBLIC_HOST, RUNTIME_COLLAB_MANIFEST_PATH);
  expect(collabManifestSchema.parse(await manifest.json()).returningAccountCookie).toBe(
    RETURNING_MARKER,
  );

  const asked = await get(
    runtime,
    PUBLIC_HOST,
    "/__spacefast/access/account?return=%2F%3F__%3Dsfl_secret",
    { headers: { cookie: marker } },
  );
  expect(asked.status).toBe(302);
  const askedSignIn = new URL(asked.headers.get("location") ?? "");
  expect(`${askedSignIn.origin}${askedSignIn.pathname}`).toBe(ACCOUNT_URL);
  expect(askedSignIn.searchParams.has("silent")).toBe(false);
  expect(askedSignIn.searchParams.get("return")).toBe("/");
  expect(returningAccountSetCookie(asked)).toBe("");

  const nowhere = await get(
    runtime,
    UNCLAIMED_HOST,
    "/__spacefast/access/account?silent=1&return=%2Fdocs%2F",
    { headers: { cookie: marker } },
  );
  expect(nowhere.status).toBe(303);
  expect(nowhere.headers.get("location")).toBe("/docs/");
  expect(returningAccountSetCookie(nowhere)).toContain("Max-Age=0");
});

test("a browser share-link navigation enters through /__spacefast/in and lands on the clean URL", async () => {
  const navigate = { "sec-fetch-mode": "navigate", "sec-fetch-dest": "document" };
  const opened = await get(
    runtime,
    LANES_HOST,
    `/docs/guide/?tag=a&tag=b&x.y=1&flag&__=${LINK_TOKEN}&page=2`,
    { headers: navigate },
  );
  // The old `?__=` form hops into the one way in, carrying the page asked for.
  expect(opened.status).toBe(302);
  expect(opened.headers.get("set-cookie")).toBeNull();
  expect(opened.headers.get("cache-control")).toBe("private, no-store");
  expect(opened.headers.get("referrer-policy")).toBe("no-referrer");
  const entry = new URL(opened.headers.get("location") ?? "", `https://${LANES_HOST}`);
  expect(entry.pathname).toBe(`/__spacefast/in/${LINK_TOKEN}`);
  expect(entry.searchParams.get("return")).toBe("/docs/guide/?tag=a&tag=b&x.y=1&flag&page=2");

  const entered = await get(runtime, LANES_HOST, `${entry.pathname}${entry.search}`, {
    headers: navigate,
  });
  expect(entered.status).toBe(303);
  expect(entered.headers.get("location")).toBe("/docs/guide/?tag=a&tag=b&x.y=1&flag&page=2");
  expect(entered.headers.get("cache-control")).toBe("private, no-store");
  expect(entered.headers.get("referrer-policy")).toBe("no-referrer");
  expect(await entered.text()).toBe("");
  const cookie = sessionCookie(entered);
  expect(cookie).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);
  const followed = await get(runtime, LANES_HOST, entered.headers.get("location") ?? "", {
    headers: { cookie },
  });
  expect(followed.status).toBe(200);
  expect(await followed.text()).toContain(`guide of ${LANES_SPACE}`);

  const direct = await get(runtime, LANES_HOST, `/__spacefast/in/${LINK_TOKEN}`, {
    headers: navigate,
  });
  expect(direct.status).toBe(303);
  expect(direct.headers.get("location")).toBe("/docs/");

  const withReturn = await get(
    runtime,
    LANES_HOST,
    `/docs/guide/?x%20y=1&flag&__=${LINK_TOKEN}&sf_access_return=%2Fadmin%2F`,
    { headers: navigate },
  );
  expect(withReturn.status).toBe(302);
  expect(
    new URL(withReturn.headers.get("location") ?? "", `https://${LANES_HOST}`).searchParams.get(
      "return",
    ),
  ).toBe("/docs/guide/?x%20y=1&flag");
});

test("a share token on the URL returns that page in the same response", async () => {
  const before = exchangeRequests.length;
  const opened = await get(runtime, LANES_HOST, `/docs/guide/?__=${LINK_TOKEN}`);
  expect(opened.status).toBe(200);
  expect(await opened.text()).toContain(`guide of ${LANES_SPACE}`);

  expect(
    exchangeRequests
      .slice(before)
      .filter((request) => request.pathname === "/acquire/runtime-page/link"),
  ).toHaveLength(1);
  expect(opened.headers.get("location")).toBeNull();

  expect(opened.headers.get("cache-control")).toBe("private, no-store");
  expect(opened.headers.get("referrer-policy")).toBe("no-referrer");

  const cookie = sessionCookie(opened);
  expect(cookie).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);
  const followed = await get(runtime, LANES_HOST, "/docs/", { headers: { cookie } });
  expect(followed.status).toBe(200);

  const deep = await get(runtime, LANES_HOST, `/docs/?__=${LINK_TOKEN}`);
  expect(deep.status).toBe(200);
  expect(await deep.text()).toContain(`docs of ${LANES_SPACE}`);

  const framed = await get(runtime, LANES_HOST, `/docs/?__=${LINK_TOKEN}`, {
    headers: { "sec-fetch-mode": "navigate", "sec-fetch-dest": "iframe" },
  });
  expect(framed.status).toBe(200);
  expect(framed.headers.get("location")).toBeNull();
  expect(sessionCookie(framed)).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);

  const canonical = await get(runtime, LANES_HOST, `/docs?view=compact&__=${LINK_TOKEN}&page=2`);
  expect(canonical.status).toBe(308);
  expect(canonical.headers.get("location")).toBe(`/docs/?view=compact&__=${LINK_TOKEN}&page=2`);
  const canonicalCookie = sessionCookie(canonical);
  expect(canonicalCookie).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);
  const canonicalFollow = await get(runtime, LANES_HOST, "/docs/?view=compact&page=2", {
    headers: { cookie: canonicalCookie },
  });
  expect(canonicalFollow.status).toBe(200);
  expect(await canonicalFollow.text()).toContain(`docs of ${LANES_SPACE}`);
});

// The older reserved-path form, kept so links minted before the query lane keep
// resolving. It still costs the redirect the query lane deleted.
test("an access URL sets a session and redirects to a clean live URL", async () => {
  const before = exchangeRequests.length;
  const opened = await get(runtime, LANES_HOST, `/__/${LINK_TOKEN}`);
  expect(opened.status).toBe(303);
  expect(opened.headers.get("location")).toBe("/docs/");
  expect(opened.headers.get("cache-control")).toBe("private, no-store");
  expect(opened.headers.get("referrer-policy")).toBe("no-referrer");
  expect(await opened.text()).toBe("");
  const cookie = sessionCookie(opened);
  expect(cookie).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);

  const call = exchangeRequests
    .slice(before)
    .find((request) => request.pathname === "/acquire/runtime-page/link");
  expect(call?.headers["spacefast-runtime-exchange"]).toBe(EXCHANGE_CREDENTIAL);
  expect(call?.headers["spacefast-visitor-ip"]).toBeDefined();
  expect(call?.form.get("host")).toBe(LANES_HOST);
  expect(call?.form.get("landingPath")).toBeNull();
  expect(call?.form.get("token")).toBe(LINK_TOKEN);

  const followed = await get(runtime, LANES_HOST, "/docs/guide/", { headers: { cookie } });
  expect(followed.status).toBe(200);

  const head = await get(runtime, LANES_HOST, `/__/${LINK_TOKEN}`, { method: "HEAD" });
  expect(head.status).toBe(303);
  expect(head.headers.get("location")).toBe("/docs/");

  // A deep link names its page; an off-origin return falls back to the link's own.
  const deep = await get(runtime, LANES_HOST, `/__/${LINK_TOKEN}?return=%2Fdocs%2Fguide%2F`);
  expect(deep.status).toBe(303);
  expect(deep.headers.get("location")).toBe("/docs/guide/");
  const offOrigin = await get(
    runtime,
    LANES_HOST,
    `/__/${LINK_TOKEN}?return=${encodeURIComponent("//elsewhere.example/")}`,
  );
  expect(offOrigin.status).toBe(303);
  expect(offOrigin.headers.get("location")).toBe("/docs/");
});

test("a link that needs a verified email asks for one without calling it a password", async () => {
  const opened = await get(runtime, LANES_HOST, `/__/${VERIFIED_EMAIL_LINK_TOKEN}`);
  const html = await opened.text();
  expect(html).toContain('<form class="sf-access-verify-email"');
  expect(html).toContain(
    '<input type="hidden" name="continuation" value="sealed-link-continuation">',
  );
  expect(html).toContain(
    "This page needs a verified email. Enter yours to get a confirmation link.",
  );
  expect(html).not.toContain("This password");
});

test("a link holder is never silently probed into an account", async () => {
  const opened = await get(runtime, CHAIN_HOST, `/__/${CHAIN_LINK_TOKEN}`);
  expect(opened.status).toBe(303);
  expect(opened.headers.get("location")).toBe("/docs/");
  const cookie = sessionCookie(opened);
  expect(cookie).toStartWith(`__Host-spacefast_session=${RECORDED_SESSION_PREFIX}`);

  const admitted = await get(runtime, CHAIN_HOST, "/docs/", { headers: { cookie } });
  expect(admitted.status).toBe(200);
  expect(await admitted.text()).toContain(`docs of ${CHAIN_SPACE}`);

  const gate = await get(runtime, CHAIN_HOST, "/admin/", {
    headers: { cookie, "sec-fetch-dest": "document" },
  });
  expect(gate.status).toBe(403);
  expect(await gate.text()).toContain(">Continue with Spacefast</a>");
  const bare = await get(runtime, CHAIN_HOST, "/admin/", {
    headers: { "sec-fetch-dest": "document" },
  });
  expect(bare.status).toBe(302);
  expect(bare.headers.get("location") ?? "").toContain("prompt=none");
});

test("X-SF-Authorization admits access, owner API, and centrally exchanged machine tokens", async () => {
  const before = exchangeRequests.length;
  const linked = await get(runtime, LANES_HOST, "/docs/", {
    headers: {
      authorization: "Bearer customer-application-token",
      "x-sf-authorization": `Bearer ${LINK_TOKEN}`,
    },
  });
  expect(linked.status).toBe(200);
  expect(await linked.text()).toContain("docs of spc_access_page_lanes");
  expect(linked.headers.get("set-cookie")).toBeNull();
  const call = exchangeRequests
    .slice(before)
    .find((request) => request.pathname === "/acquire/runtime-page/token");
  expect(call?.form.get("landingPath")).toBe("/docs/");
  expect(call?.form.get("token")).toBe(LINK_TOKEN);

  const owner = await get(runtime, LANES_HOST, "/docs/", {
    headers: { "x-sf-authorization": `Bearer ${API_TOKEN}` },
  });
  expect(owner.status).toBe(200);
  expect(owner.headers.get("set-cookie")).toBeNull();

  await using cleanup = new AsyncDisposableStack();
  if (process.env.SPACEFAST_TEST_DATABASE_URL === undefined) {
    const { provisionTestDatabases, dropTestDatabases } =
      await import("../../apps/control-plane/src/test/test-database-provisioning.js");
    const { databaseUrlWithName, testWorkerDatabaseName } =
      await import("../../apps/control-plane/src/test/test-database-names.js");
    const adminUrl =
      process.env.SPACEFAST_TEST_DATABASE_ADMIN_URL ??
      "postgres://stattic:stattic@127.0.0.1:25432/stattic";
    const runId = randomBytes(6).toString("hex");
    await provisionTestDatabases({
      adminUrl,
      migrationsFolder: path.resolve(import.meta.dir, "../../apps/control-plane/drizzle"),
      runId,
      workerCount: 1,
    });
    process.env.SPACEFAST_TEST_DATABASE_URL = databaseUrlWithName(
      adminUrl,
      testWorkerDatabaseName(runId, 1),
    );
    cleanup.defer(() => dropTestDatabases({ adminUrl, runId, workerCount: 1 }));
  }
  await import("../../apps/control-plane/src/test-env.js");
  const { createApp } = await import("../../apps/control-plane/src/app.js");
  const { db } = await import("../../apps/control-plane/src/db/client.js");
  const { seedSpaceWithKey, cleanupSpaceWithKey } =
    await import("../../apps/control-plane/src/test/seed.js");
  const { writeMachineCreate, writeSecretRevoke } =
    await import("../../apps/control-plane/src/access/space-access-service.js");
  const { loadAccessBrokerTargetCredential } =
    await import("../../apps/control-plane/src/access/broker-target.js");
  const { runtimeExchangeCredential } =
    await import("../../apps/control-plane/src/access/runtime-exchange.js");
  const { ensureSpaceDefaultHostname } =
    await import("../../apps/control-plane/src/runtime/hostname-identity.js");
  const { runtimeJwks } = await import("../../apps/control-plane/src/runtime/auth.js");
  const app = createApp();
  await app.modules;
  const readiness = await app.request("http://localhost/live");
  expect(readiness.status).toBe(200);
  const centralExchange = Bun.serve({
    hostname: "127.0.0.1",
    port: 0,
    fetch: (request) => app.request(request),
  });
  cleanup.defer(() => centralExchange.stop(true));
  const seed = await seedSpaceWithKey("runtime-machine-header");
  cleanup.defer(() => cleanupSpaceWithKey(seed));
  const { hostname } = await ensureSpaceDefaultHostname(seed.spaceId);
  const brokerTarget = await loadAccessBrokerTargetCredential(db, seed.spaceId);
  const machine = await writeMachineCreate({
    spaceId: seed.spaceId,
    credential: {
      name: "Private docs agent",
      resources: { include: ["/docs/**"], exclude: [] },
      capabilities: ["page.view"],
      target: { kind: "live" },
      constraints: {},
    },
  });
  const space = await db
    .select()
    .from(spaces)
    .where(eq(spaces.id, seed.spaceId))
    .limit(1)
    .then((rows) => rows[0]);
  if (!space) throw new Error("machine header fixture Space is missing");
  const config = accessConfig({
    spaceId: seed.spaceId,
    generation: space.accessGeneration,
    grants: [
      { ...machine.credential.grant.grant, generation: machine.credential.grant.generation },
    ],
    accessPage: {
      accountUrl: null,
      exchange: {
        passwordUrl: `${centralExchange.url}acquire/${encodeURIComponent(brokerTarget)}/password`,
        tokenUrl: `${centralExchange.url}acquire/${encodeURIComponent(brokerTarget)}/token`,
        requestUrl: `${centralExchange.url}acquire/${encodeURIComponent(brokerTarget)}/request`,
        credential: runtimeExchangeCredential(seed.spaceId),
      },
    },
  });
  config.visitor_jwks = runtimeJwks();
  await deploy(runtime, {
    spaceId: seed.spaceId,
    versionId: `ver_${randomBytes(12).toString("hex")}`,
    files: { "docs/index.html": "private machine docs", "admin/index.html": "private admin" },
    activate: {
      route_name: "production",
      production_hostnames: [hostname],
      config,
    },
  });
  const machineHeaders = { "x-sf-authorization": `Bearer ${machine.token}` };
  const opened = await get(runtime, hostname, "/docs/", { headers: machineHeaders });
  expect(opened.status, await opened.clone().text()).toBe(200);
  expect(await opened.text()).toBe("private machine docs");
  expect(opened.headers.get("set-cookie")).toBeNull();
  const outside = await get(runtime, hostname, "/admin/", { headers: machineHeaders });
  expect(outside.status).toBe(403);
  expect(await outside.text()).not.toContain("private admin");
  await writeSecretRevoke(seed.spaceId, machine.credential.grant.grant.id);
  const revoked = await get(runtime, hostname, "/docs/", { headers: machineHeaders });
  expect(revoked.status).toBe(403);
  expect(await revoked.text()).not.toContain("private machine docs");
});

test("revoking the Grant behind a link closes the sessions it opened", async () => {
  const admitted = await get(runtime, LANES_HOST, `/__/${LINK_TOKEN}`);
  const cookie = sessionCookie(admitted);
  expect((await get(runtime, LANES_HOST, "/docs/", { headers: { cookie } })).status).toBe(200);
  const recordPath = sessionRecordPath(LANES_SPACE, cookie);
  expect(existsSync(recordPath)).toBe(true);
  const opened = sessionPayload(cookie);

  linkRevoked = true;
  await putRoute(runtime, LANES_SPACE, "production", {
    version_id: LANES_VERSION,
    config: accessConfig({
      spaceId: LANES_SPACE,
      grants: lanesGrants(2),
      generation: 1,
      accessPage: lanesAccessPage(),
    }),
  });
  try {
    const probe = await get(runtime, LANES_HOST, "/__spacefast/session/verify", {
      headers: { cookie },
    });
    expect(await probe.json()).toEqual({ data: { state: "anonymous" } });
    expect(probe.headers.getSetCookie()).toEqual([]);
    expect(existsSync(recordPath)).toBe(true);
    const denied = await get(runtime, LANES_HOST, "/docs/", { headers: { cookie } });
    expect(denied.status).toBe(403);
    expect(existsSync(recordPath)).toBe(false);
    const replacement = sessionCookie(denied);
    expect(replacement).toStartWith(`__Host-spacefast_session=${STATELESS_SESSION_PREFIX}`);
    expect(sessionPayload(replacement).sid).toBe(opened.sid);
    const staleLogout = await get(runtime, LANES_HOST, "/__spacefast/session", {
      method: "DELETE",
      headers: {
        cookie: replacement,
        origin: `https://${LANES_HOST}`,
        "x-spacefast-session-revision": "0".repeat(64),
      },
    });
    expect(staleLogout.status).toBe(412);
    expect(staleLogout.headers.getSetCookie()).toEqual([]);
    expect(
      (await get(runtime, LANES_HOST, "/docs/", { headers: { cookie: replacement } })).status,
    ).toBe(403);

    const onQuery = await get(runtime, LANES_HOST, `/docs/?__=${LINK_TOKEN}`);
    expect(onQuery.status).toBe(403);
    expect(await onQuery.text()).not.toContain(`docs of ${LANES_SPACE}`);
    expect(sessionCookie(onQuery)).toBe("");

    const viaIn = await get(runtime, LANES_HOST, `/__spacefast/in/${LINK_TOKEN}?return=%2Fdocs%2F`);
    expect(viaIn.status).toBe(403);
    expect(viaIn.headers.get("referrer-policy")).toBe("no-referrer");
    const viaInHtml = await viaIn.text();
    expect(viaInHtml).toContain("That link doesn&#039;t work anymore.");
    expect(viaInHtml).toContain('name="return" value="/docs/"');
    expect(sessionCookie(viaIn)).toBe("");
    const bare = await get(runtime, LANES_HOST, `/__spacefast/in/${LINK_TOKEN}`);
    expect(bare.status).toBe(403);
    const bareHtml = await bare.text();
    expect(bareHtml).toContain("That link doesn&#039;t work anymore.");
    expect(bareHtml).toContain('name="return" value="/"');

    const before = exchangeRequests.length;
    const retried = await get(runtime, LANES_HOST, `/__/${LINK_TOKEN}`);
    expect(retried.status).toBe(404);
    expect(retried.headers.get("set-cookie")).toBeNull();
    const notFound = await retried.text();
    expect(notFound).toContain("<h1>That link doesn’t work here</h1>");
    expect(notFound).toContain("This link may have expired or already been used.");
    expect(notFound).toContain('href="/">Go to the Space</a>');
    expect(
      exchangeRequests
        .slice(before)
        .filter((request) => request.pathname === "/acquire/runtime-page/link"),
    ).toHaveLength(1);
  } finally {
    linkRevoked = false;
    await putRoute(runtime, LANES_SPACE, "production", {
      version_id: LANES_VERSION,
      config: accessConfig({
        spaceId: LANES_SPACE,
        grants: lanesGrants(),
        accessPage: lanesAccessPage(),
      }),
    });
  }
});

test("an invalid access URL never serves customer content", async () => {
  const unknown = await get(runtime, LANES_HOST, "/__/notAValidShareToken00");
  expect(unknown.status).toBe(404);
  expect(unknown.headers.get("set-cookie")).toBeNull();
  expect(unknown.headers.get("cache-control")).toBe("no-store");
  expect(unknown.headers.get("referrer-policy")).toBe("no-referrer");

  const before = exchangeRequests.length;
  for (const candidateToken of ["notAValidShareToken00", "sfz_someOtherThing0000", "", "a.b.c"]) {
    const refused = await get(runtime, LANES_HOST, `/docs/?__=${candidateToken}`);
    expect(refused.status).toBe(400);
    expect(refused.headers.get("x-spacefast-access-diagnostic")).toBe("query-token-unrecognized");
    expect(await refused.text()).not.toContain(`docs of ${LANES_SPACE}`);
    expect(refused.headers.get("set-cookie")).toBeNull();
    expect(refused.headers.get("referrer-policy")).toBe("no-referrer");
  }
  expect(exchangeRequests.length).toBe(before);
});

test("a share token that opens nothing serves the gate, not content", async () => {
  const navigate = { "sec-fetch-mode": "navigate", "sec-fetch-dest": "document" };
  const hop = await get(runtime, LANES_HOST, `/docs/?__=${LINK_PREFIX}neverMintedToken0000`, {
    headers: navigate,
  });
  expect(hop.status).toBe(302);
  const refused = await get(runtime, LANES_HOST, hop.headers.get("location") ?? "", {
    headers: navigate,
  });
  expect(refused.status).toBe(403);
  expect(refused.headers.get("location")).toBeNull();
  const body = await refused.text();
  expect(body).not.toContain(`docs of ${LANES_SPACE}`);
  expect(body).toContain("sf-access-password-input");
  expect(sessionCookie(refused)).toBe("");
  expect(refused.headers.get("cache-control")).toBe("private, no-store");
  expect(refused.headers.get("referrer-policy")).toBe("no-referrer");
});

test("a system view token minted at another access generation still opens the page", async () => {
  for (const generation of [7, undefined]) {
    const opened = await get(
      runtime,
      LANES_HOST,
      `/docs/?__=${SYSTEM_VIEW_PREFIX}${systemViewToken({ generation })}`,
    );
    expect(opened.status).toBe(200);
    expect(await opened.text()).toContain("docs of spc_access_page_lanes");
    expect(sessionCookie(opened)).toBe("");
  }
});

test("a system view token serves the page and its same-origin assets without a session", async () => {
  const before = exchangeRequests.length;
  const recordsBefore = sessionRecords(LANES_SPACE);
  const opened = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${SYSTEM_VIEW_PREFIX}${systemViewToken()}`,
  );
  expect(opened.status).toBe(200);
  expect(await opened.text()).toContain("docs of spc_access_page_lanes");
  const assetCookie = systemViewCookie(opened);
  expect(assetCookie).toStartWith("__Host-spacefast_system_view=");
  expect(Number(/Max-Age=(\d+)/.exec(opened.headers.get("set-cookie") ?? "")?.[1])).toBe(
    SYSTEM_VIEW_ECHO_SECONDS,
  );
  const navigation = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${SYSTEM_VIEW_PREFIX}${systemViewToken()}`,
    { headers: { "sec-fetch-mode": "navigate", "sec-fetch-dest": "document" } },
  );
  expect(navigation.status).toBe(302);
  expect(navigation.headers.get("location")).toBe("/docs/");
  const navigationCookie =
    navigation.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("__Host-spacefast_system_view=")) ?? "";
  expect(Number(/Max-Age=(\d+)/.exec(navigationCookie)?.[1])).toBeGreaterThan(
    SYSTEM_VIEW_ECHO_SECONDS,
  );
  expect(navigation.headers.get("cache-control")).toBe("private, no-store");
  expect(navigation.headers.get("referrer-policy")).toBe("no-referrer");
  const followed = await get(runtime, LANES_HOST, "/docs/", {
    headers: { cookie: systemViewCookie(navigation) },
  });
  expect(followed.status).toBe(200);
  expect(await followed.text()).toContain(`docs of ${LANES_SPACE}`);
  const ending = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${SYSTEM_VIEW_PREFIX}${systemViewToken({ exp: Math.floor(Date.now() / 1000) + 30 })}`,
    { headers: { "sec-fetch-mode": "navigate", "sec-fetch-dest": "document" } },
  );
  expect(ending.status).toBe(302);
  const endingCookie =
    ending.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("__Host-spacefast_system_view=")) ?? "";
  expect(Number(/Max-Age=(\d+)/.exec(endingCookie)?.[1])).toBe(SYSTEM_VIEW_ECHO_SECONDS);
  const signedOut = await get(runtime, LANES_HOST, "/__spacefast/access/logout?return=/docs/", {
    method: "POST",
    headers: {
      origin: `https://${LANES_HOST}`,
      "sec-fetch-site": "same-origin",
      "content-type": "application/x-www-form-urlencoded",
      cookie: systemViewCookie(navigation),
    },
    body: new URLSearchParams({ return: "/docs/" }),
  });
  expect(signedOut.status).toBe(303);
  expect(systemViewCookie(signedOut)).toBe("__Host-spacefast_system_view=");
  expect(sessionCookie(opened)).toBe("");
  expect(sessionRecords(LANES_SPACE)).toEqual(recordsBefore);
  expect(opened.headers.get("cache-control")).toBe("private, no-store");
  expect(opened.headers.get("referrer-policy")).toBe("no-referrer");
  const asset = await get(runtime, LANES_HOST, "/docs/site.css", {
    headers: { cookie: assetCookie },
  });
  expect(asset.status).toBe(200);
  expect(await asset.text()).toContain("color: #123456");

  // wp.cloud claims ordinary .js URLs before PHP can set their cache policy, so
  // the authenticated request moves to a reserved extension-safe URL that
  // re-verifies the same proof before serving.
  const assetPath = "/docs/%5Bsection%5D/app-D2mDMWBM.js";
  const protectedAsset = await get(runtime, LANES_HOST, `${assetPath}?v=1`, {
    headers: { cookie: assetCookie },
  });
  expect(protectedAsset.status).toBe(307);
  const assetLocation = protectedAsset.headers.get("location") ?? "";
  expect(assetLocation).toBe(`${assetPath};sf-private?v=1`);
  expect(protectedAsset.headers.get("cache-control")).toBe("private, no-store");
  const aliasedAsset = await get(runtime, LANES_HOST, assetLocation, {
    headers: { cookie: assetCookie },
  });
  expect(aliasedAsset.status).toBe(200);
  expect(await aliasedAsset.text()).toContain("spacefastProtectedAsset");
  expect(aliasedAsset.headers.get("cache-control")).toBe("private, no-store");
  const unauthenticatedAsset = await get(runtime, LANES_HOST, assetLocation);
  expect(unauthenticatedAsset.status).toBe(403);
  expect(await unauthenticatedAsset.text()).not.toContain("spacefastProtectedAsset");
  const iconPath = "/favicon.ico;sf-icon?v=1";
  const icon = await get(runtime, LANES_HOST, iconPath, { headers: { cookie: assetCookie } });
  expect(icon.status).toBe(200);
  expect(await icon.text()).toBe("private authored icon\n");
  expect(icon.headers.get("cache-control")).toBe("private, no-store");
  const iconHead = await get(runtime, LANES_HOST, iconPath, {
    method: "HEAD",
    headers: { cookie: assetCookie },
  });
  expect(iconHead.status).toBe(200);
  expect(await iconHead.text()).toBe("");
  expect(iconHead.headers.get("etag")).toBe(icon.headers.get("etag"));
  expect(iconHead.headers.get("content-length")).toBe(icon.headers.get("content-length"));
  const deniedIcon = await get(runtime, LANES_HOST, iconPath);
  expect(deniedIcon.status).toBe(403);
  expect(deniedIcon.headers.get("cache-control")).toBe("private, no-store");
  expect(await deniedIcon.text()).not.toContain("private authored icon");
  expect(exchangeRequests.length).toBe(before);

  const scopedToken = systemViewToken({ scope: "/docs" });
  const scoped = await get(runtime, LANES_HOST, `/docs/?__=${SYSTEM_VIEW_PREFIX}${scopedToken}`, {
    headers: { "sec-fetch-mode": "no-cors", "sec-fetch-dest": "image" },
  });
  expect(scoped.status).toBe(200);
  expect(scoped.headers.get("location")).toBeNull();
  const scopedCookie = systemViewCookie(scoped);
  expect(
    (await get(runtime, LANES_HOST, iconPath, { headers: { cookie: scopedCookie } })).status,
  ).toBe(403);
  expect(
    (await get(runtime, LANES_HOST, "/docs/guide/", { headers: { cookie: scopedCookie } })).status,
  ).toBe(200);
  expect(
    (await get(runtime, LANES_HOST, "/admin/", { headers: { cookie: scopedCookie } })).status,
  ).toBe(403);
  expect(
    (await get(runtime, LANES_HOST, `/docs/guide/?__=${SYSTEM_VIEW_PREFIX}${scopedToken}`)).status,
  ).toBe(200);
  for (const outside of ["/", "/admin/"]) {
    const refused = await get(
      runtime,
      LANES_HOST,
      `${outside}?__=${SYSTEM_VIEW_PREFIX}${scopedToken}`,
    );
    expect(refused.status).toBe(403);
    expect(sessionCookie(refused)).toBe("");
  }
});

test("an embed proof spends its token on one hop, then names its framer", async () => {
  const expiresAt = Math.floor(Date.now() / 1000) + 900;
  const opened = await get(
    runtime,
    LANES_HOST,
    `/docs/?tag=a&tag=b&__=${SYSTEM_VIEW_PREFIX}${systemViewToken({ embed: EMBED_ORIGIN, exp: expiresAt })}&sf_access_return=%2Fadmin%2F`,
    { headers: { "sec-fetch-mode": "navigate", "sec-fetch-dest": "iframe" } },
  );
  expect(opened.status).toBe(302);
  expect(opened.headers.get("location")).toBe("/docs/?tag=a&tag=b");
  expect(opened.headers.get("cache-control")).toBe("private, no-store");
  expect(opened.headers.get("referrer-policy")).toBe("no-referrer");
  const framed =
    opened.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("__Host-spacefast_system_view=")) ?? "";
  expect(Number(/Max-Age=(\d+)/.exec(framed)?.[1])).toBeGreaterThan(SYSTEM_VIEW_ECHO_SECONDS);

  const document = await get(runtime, LANES_HOST, "/docs/", {
    headers: { cookie: framed.split(";")[0] ?? "" },
  });
  expect(document.status).toBe(200);
  expect(await document.text()).toContain("docs of spc_access_page_lanes");
  expect(document.headers.get("content-security-policy")).toBe(
    `frame-ancestors ${FRAME_ORIGIN} ${EMBED_ORIGIN}`,
  );

  const topLevel = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${SYSTEM_VIEW_PREFIX}${systemViewToken()}`,
  );
  expect(topLevel.status).toBe(200);
  expect(topLevel.headers.get("content-security-policy")).toBe(`frame-ancestors ${FRAME_ORIGIN}`);
  expect(topLevel.headers.get("content-security-policy")).not.toContain(EMBED_ORIGIN);
  const echo = topLevel.headers
    .getSetCookie()
    .find((cookie) => cookie.startsWith("__Host-spacefast_system_view="));
  expect(Number(/Max-Age=(\d+)/.exec(echo ?? "")?.[1])).toBe(SYSTEM_VIEW_ECHO_SECONDS);
});

test("a framed preview cookie carries what a cross-site iframe requires", async () => {
  const opened = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${SYSTEM_VIEW_PREFIX}${systemViewToken({ embed: EMBED_ORIGIN })}`,
  );
  expect(opened.status).toBe(302);
  const framed =
    opened.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("__Host-spacefast_system_view=")) ?? "";
  // A Lax cookie is neither stored nor sent in a third-party frame, and
  // Partitioned is what keeps this one out of the visitor's top-level jar.
  expect(framed).toContain("HttpOnly");
  expect(framed).toContain("Secure");
  expect(framed).toContain("SameSite=None");
  expect(framed).toContain("Partitioned");

  const asset = await get(runtime, LANES_HOST, "/docs/site.css", {
    headers: { cookie: framed.split(";")[0] ?? "" },
  });
  expect(asset.status).toBe(200);
  expect(await asset.text()).toContain("color: #123456");

  const topLevel = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${SYSTEM_VIEW_PREFIX}${systemViewToken()}`,
  );
  const echo =
    topLevel.headers
      .getSetCookie()
      .find((cookie) => cookie.startsWith("__Host-spacefast_system_view=")) ?? "";
  expect(echo).toContain("SameSite=Lax");
  expect(echo).not.toContain("Partitioned");
});

test("a private Frame proof is origin, target, revision, and Link-resource bound", async () => {
  const recordsBefore = sessionRecords(LANES_SPACE);
  const opened = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${FRAME_SESSION_PREFIX}${frameSessionToken()}`,
  );
  expect(opened.status).toBe(200);
  expect(opened.headers.get("cache-control")).toBe("private, no-store");
  expect(opened.headers.get("content-security-policy")).toBe(`frame-ancestors ${FRAME_ORIGIN}`);
  const cookie = frameSessionCookie(opened);
  expect(cookie).toStartWith("__Host-spacefast_frame=");
  const navigation = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${FRAME_SESSION_PREFIX}${frameSessionToken()}`,
    { headers: { "sec-fetch-mode": "navigate", "sec-fetch-dest": "document" } },
  );
  expect(navigation.status).toBe(302);
  expect(navigation.headers.get("location")).toBe("/docs/");
  const followed = await get(runtime, LANES_HOST, "/docs/", {
    headers: { cookie: frameSessionCookie(navigation) },
  });
  expect(followed.status).toBe(200);
  expect(await followed.text()).toContain(`docs of ${LANES_SPACE}`);
  expect(frameSessionSetCookie(opened)).toContain("; Secure; Partitioned");
  expect(frameSessionSetCookie(opened)).toContain("; SameSite=None;");
  expect(sessionCookie(opened)).toBe("");
  expect(sessionRecords(LANES_SPACE)).toEqual(recordsBefore);

  const scopedAsset = await get(runtime, LANES_HOST, "/docs/site.css", {
    headers: { cookie },
  });
  expect(scopedAsset.status).toBe(200);
  expect(scopedAsset.headers.get("cache-control")).toBe("private, no-store");

  const replayed = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${FRAME_SESSION_PREFIX}${frameSessionToken()}`,
    { headers: { "sec-fetch-mode": "navigate", "sec-fetch-dest": "iframe" } },
  );
  expect(replayed.status).toBe(200);
  expect(replayed.headers.get("cache-control")).toBe("private, no-store");

  const arbitrarySubresource = await get(runtime, LANES_HOST, "/admin/", {
    headers: { cookie, "sec-fetch-dest": "style", "sec-fetch-mode": "no-cors" },
  });
  expect(arbitrarySubresource.status).toBe(403);

  const refusals: Array<[string, string]> = [
    [
      "a parent origin the Link never named",
      frameSessionToken({ origin: "https://other.example" }),
    ],
    ["a superseded Link revision", frameSessionToken({ linkRevision: FRAME_LINK_REVISION - 1 })],
    [
      "a target this host does not serve",
      frameSessionToken({ target: { kind: "branch", branch: "preview" } }),
    ],
    ["a rotated session version", frameSessionToken({ sessionVersion: 1 })],
    ["an expired proof", frameSessionToken({ exp: Math.floor(Date.now() / 1000) - 1 })],
  ];
  for (const [reason, token] of refusals) {
    const refused = await get(runtime, LANES_HOST, `/docs/?__=${FRAME_SESSION_PREFIX}${token}`, {
      headers: { "sec-fetch-mode": "navigate", "sec-fetch-dest": "document" },
    });
    expect(`${reason}: ${String(refused.status)}`).toBe(`${reason}: 403`);
    expect(refused.headers.get("location")).toBeNull();
    expect(frameSessionCookie(refused)).toBe("");
  }
});

test("a public Frame path keeps its clean shared-cache response and projects only CSP", async () => {
  const response = await get(runtime, PUBLIC_HOST, "/docs/");
  expect(response.status).toBe(200);
  expect(response.headers.get("cache-control")).not.toContain("no-store");
  expect(response.headers.get("vary")).toBeNull();
  expect(response.headers.get("set-cookie")).toBeNull();
  expect(response.headers.get("content-security-policy")).toBe(`frame-ancestors ${FRAME_ORIGIN}`);

  const outside = await get(runtime, PUBLIC_HOST, "/admin/");
  expect(outside.status).toBe(200);
  expect(outside.headers.get("content-security-policy")).toBeNull();
});

const systemViewRefusals: Array<{ name: string; token: () => string }> = [
  {
    name: "expired",
    token: () => systemViewToken({ exp: Math.floor(Date.now() / 1000) - 600 }),
  },
  { name: "minted for another host", token: () => systemViewToken({}, SILENT_HOST) },
  { name: "minted for another space", token: () => systemViewToken({}, LANES_HOST, SILENT_SPACE) },
  { name: "carrying no system purpose", token: () => systemViewToken({ purpose: undefined }) },
  {
    name: "claiming more than page.view",
    token: () => systemViewToken({ capabilities: ["page.view", "access.manage"] }),
  },
  {
    name: "minted before a session-version rotation",
    token: () => systemViewToken({ sessionVersion: 1 }),
  },
  {
    name: "carrying no session version",
    token: () => systemViewToken({ sessionVersion: undefined }),
  },
  { name: "carrying an unreadable scope", token: () => systemViewToken({ scope: "docs/../.." }) },
  {
    name: "carrying an embed claim that is not an origin",
    token: () => systemViewToken({ embed: "javascript:alert(1)" }),
  },
  { name: "carrying a non-string scope", token: () => systemViewToken({ scope: 7 }) },
  {
    name: "a redeem handoff presented as a view token",
    token: () => handoffToken(LANES_HOST, LANES_SPACE, ["password:pwd_page_test"]),
  },
];

test.each(systemViewRefusals)("a system view token $name opens nothing", async (entry) => {
  const refused = await get(
    runtime,
    LANES_HOST,
    `/docs/?__=${SYSTEM_VIEW_PREFIX}${entry.token()}`,
    {
      headers: { "sec-fetch-mode": "navigate", "sec-fetch-dest": "document" },
    },
  );
  expect(refused.status).toBe(403);
  expect(refused.headers.get("location")).toBeNull();
  expect(sessionCookie(refused)).toBe("");
  expect(refused.headers.get("cache-control")).toBe("private, no-store");
});

test("a system view token can never be redeemed into a session", async () => {
  const redeem = await landHandoff(runtime, LANES_HOST, systemViewToken(), "/docs/");
  expect(redeem.status).toBe(404);
  expect(redeem.headers.get("set-cookie")).toBeNull();
});

test("a private version preview gate names the requested preview host rather than the live Space host", async () => {
  const spaceId = "spc_preview_gate";
  const versionId = "ver_preview_gate_v6";
  const liveHost = "spacepress-todo-example.preview.space";
  const versionHost = "spacepress-todo-example--v6.preview.space";
  await deploy(runtime, {
    spaceId,
    versionId,
    files: {
      "index.html": "<h1>Live todo app</h1>\n",
      "compiled/index.html": "<h1>Compiled preview</h1>\n",
    },
    pageArtifacts: {
      "page-access-compiled": expandPageHtml(DEFAULT_PAGE_TEMPLATES.access, {
        page: "access",
        theme: { accent: "#1efe57", name: "Todo Example" },
      }),
    },
    serving: {
      config: {
        index: false,
        listing: false,
        viewer: false,
        pages: {
          routes: {
            "/compiled/": { pages: { access: "page-access-compiled" } },
          },
          previews: {},
        },
      },
    },
    activate: {
      route_name: "production",
      production_hostnames: [liveHost],
      version_hostnames: [{ hostname: versionHost, version_id: versionId }],
      config: accessConfig({
        spaceId,
        grants: [grant("grt_live_public", { kind: "public" })],
        accessPage: {
          ...lanesAccessPage(),
          displayName: liveHost,
        },
      }),
    },
  });

  // The live host stays publicly accessible.
  const liveResponse = await get(runtime, liveHost, "/");
  expect(liveResponse.status).toBe(200);
  expect(await liveResponse.text()).toContain("Live todo app");

  // Signed-out request to the version preview shows the preview host as private
  // and states it is a preview of the Space, never calling the live host private.
  const previewGate = await get(runtime, versionHost, "/");
  expect(previewGate.status).toBe(403);
  expect(previewGate.headers.get("x-spacefast-refusal")).toBe("access_denied");
  const previewHtml = await previewGate.text();
  expect(previewHtml).toContain(`<h1>${versionHost} is private</h1>`);
  expect(previewHtml).toContain(`This is a preview of ${liveHost}.`);
  expect(previewHtml).not.toContain(`${liveHost} is private`);

  // Compiled access templates also populate access-title and access-status with the preview copy.
  const compiledGate = await get(runtime, versionHost, "/compiled/");
  expect(compiledGate.status).toBe(403);
  const compiledHtml = await compiledGate.text();
  expect(compiledHtml).toContain(`<h1>${versionHost} is private</h1>`);
  expect(compiledHtml).toContain(`This is a preview of ${liveHost}.`);
  expect(compiledHtml).not.toContain(`${liveHost} is private`);

  // Machine-readable 403 identifies the preview rather than the live Space.
  const previewJson = await get(runtime, versionHost, "/", {
    headers: { accept: "application/json", "sec-fetch-mode": "cors" },
  });
  expect(previewJson.status).toBe(403);
  expect(previewJson.headers.get("x-spacefast-refusal")).toBe("access_denied");
  const problem = await previewJson.json();
  expect(problem.code).toBe("access_denied");
  expect(problem.detail).toBe("This preview is private.");

  // With hideDetails enabled, the preview gate names only the requested preview host.
  await putRoute(runtime, spaceId, "production", {
    version_id: versionId,
    config: accessConfig({
      spaceId,
      grants: [grant("grt_live_public", { kind: "public" })],
      accessPage: {
        ...lanesAccessPage(),
        displayName: "Secret Todo App",
        publicPreview: { hideDetails: true },
      },
    }),
  });
  const hiddenGate = await get(runtime, versionHost, "/");
  expect(hiddenGate.status).toBe(403);
  const hiddenHtml = await hiddenGate.text();
  expect(hiddenHtml).toContain(`<h1>${versionHost} is private</h1>`);
  expect(hiddenHtml).toContain("This is a private preview.");
  expect(hiddenHtml).not.toContain("Secret Todo App");
});

test("access client.js filters credential fragments identically to returnPageFragment without corrupting hash routes", async () => {
  const scriptResponse = await get(runtime, LANES_HOST, "/__spacefast/access/client.js");
  expect(scriptResponse.status).toBe(200);
  const scriptSource = await scriptResponse.text();
  const { returnPageFragment } = await import("@spacefast/common/utils/return-page");
  const { readFileSync } = await import("node:fs");
  const { join } = await import("node:path");
  const { runInNewContext } = await import("node:vm");
  const { z } = await import("zod");
  const fixtures = z
    .object({ cases: z.array(z.object({ page: z.string() })) })
    .parse(
      JSON.parse(
        readFileSync(
          join(import.meta.dir, "../../packages/common/src/utils/return-page.fixtures.json"),
          "utf8",
        ),
      ),
    );
  const hashes = [
    ...fixtures.cases
      .map((entry) => {
        const at = entry.page.indexOf("#");
        return at === -1 ? "" : entry.page.slice(at);
      })
      .filter((hash) => hash.length > 0),
    "#/search?view=grid&state=NY",
    "#!/items?code=42&token=keep-in-route",
    "#access_token%00foo=secret&spacefastCommentThread=cmt_1",
    "#access_token[0]=secret&spacefastCommentThread=cmt_2",
    "#%61ccess_token=secret&spacefastCommentThread=cmt_3",
    "#access.token=secret&spacefastCommentThread=cmt_4",
    "#toString=ok&spacefastCommentThread=cmt_5",
  ];

  for (const hash of hashes) {
    const input = { value: "/docs/" };
    let linkHref = "/__spacefast/sign-in?return=%2Fdocs%2F";
    const link = {
      getAttribute: () => linkHref,
      setAttribute: (_name: string, value: string) => {
        linkHref = value;
      },
    };
    runInNewContext(scriptSource, {
      TextEncoder,
      TextDecoder,
      Uint8Array,
      URL,
      window: {
        location: {
          href: `https://${LANES_HOST}/docs/${hash}`,
          origin: `https://${LANES_HOST}`,
          hash,
        },
      },
      document: {
        querySelectorAll: (selector: string) => (selector.includes("input") ? [input] : [link]),
        getElementById: () => null,
      },
    });
    const expectedHash = returnPageFragment(hash);
    expect(input.value).toBe(`/docs/${expectedHash}`);
    expect(new URL(linkHref, `https://${LANES_HOST}`).searchParams.get("return")).toBe(
      `/docs/${expectedHash}`,
    );
  }
});
