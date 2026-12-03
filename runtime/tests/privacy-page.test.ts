import { afterAll, expect, test } from "bun:test";

import {
  RUNTIME_PRIVACY_PAGE_PATH,
  RUNTIME_TRACKER_SCRIPT_PATH,
} from "../../packages/common/src/utils/runtime-paths.ts";
import {
  deploy,
  get,
  publicAccessConfig,
  putRoute,
  startRuntime,
  type Runtime,
} from "./harness.ts";

// `/__spacefast/privacy`: what Spacefast Stats does on this Space, and the
// visitor's choice, as a plain page with a form (no script).

const runtimes: Runtime[] = [];
afterAll(async () => {
  await Promise.all(runtimes.map((runtime) => runtime.stop()));
});

const HOST = "privacy.site.test";
// A tracker without a mode reads as europe (runtime/tests/unit.php covers that).
const tracked = (banner = "gdpr") => ({
  src: RUNTIME_TRACKER_SCRIPT_PATH,
  endpoint: "https://beacon.example.test",
  key: "pk_privacy",
  consent: "count",
  banner,
});
const routeBody = (tracker: Record<string, string> | null) => {
  const config = publicAccessConfig({ mode: "website", site_title: "Privacy" });
  config.sdk = { revision: "sdk-privacy-1", config: { tracker } };
  return {
    version_id: "ver_privacy_1",
    config,
    production_hostnames: [HOST],
    noindex_production_hostnames: [],
    version_hostnames: [],
  };
};

async function runtimeWith(tracker: Record<string, string> | null): Promise<Runtime> {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  await deploy(runtime, {
    spaceId: "spc_privacy",
    versionId: "ver_privacy_1",
    files: { "index.html": "<h1>Privacy</h1>\n" },
    activate: { route_name: "production", ...routeBody(tracker) },
  });
  return runtime;
}

const page = (runtime: Runtime, headers: Record<string, string> = {}) =>
  get(runtime, HOST, RUNTIME_PRIVACY_PAGE_PATH, { headers: { accept: "text/html", ...headers } });

const save = (runtime: Runtime, choice: string, origin = `http://${HOST}`) =>
  get(runtime, HOST, RUNTIME_PRIVACY_PAGE_PATH, {
    method: "POST",
    headers: {
      accept: "text/html",
      origin,
      "content-type": "application/x-www-form-urlencoded",
    },
    body: new URLSearchParams({ choice }).toString(),
  });

test("the privacy page explains Stats, names the host, and offers the two choices", async () => {
  const runtime = await runtimeWith(tracked());
  const response = await page(runtime);
  expect(response.status).toBe(200);
  expect(response.headers.get("cache-control")).toContain("no-store");
  const html = await response.text();
  expect(html).toContain("Visitor statistics on this site");
  expect(html).toContain(HOST);
  expect(html).toContain("This site is hosted on");
  expect(html).toContain("Count my visits and remember this browser");
  expect(html).toContain("Don’t count my visits");
  expect(html).not.toContain("Count my visits anonymously");
  expect(html).toContain("Save Choice");
  expect(html).toContain(
    "If this site asks for your consent with its own tool, the answer you give there is used instead.",
  );
  expect(html).not.toContain("<script");
  // europe mode: the regional defaults.
  expect(html).toContain(
    "Unless you choose otherwise, Stats counts your visits without an ID in the EU, EEA, UK and Switzerland, and keeps the ID elsewhere.",
  );

  // The stored choice is marked.
  const marked = await (await page(runtime, { cookie: "sf_consent=accept" })).text();
  expect(marked).toMatch(/value="accept"[^>]*checked/);
});

test("saving a choice sets a script-readable sf_consent for six months", async () => {
  const runtime = await runtimeWith(tracked());
  const accepted = await save(runtime, "accept");
  expect(accepted.status).toBe(200);
  const cookie = accepted.headers.get("set-cookie") ?? "";
  expect(cookie).toContain("sf_consent=accept");
  expect(cookie).toContain("Max-Age=15778800");
  expect(cookie.toLowerCase()).not.toContain("httponly");
  expect(await accepted.text()).toContain("Saved. This browser is remembered on this site.");

  const anonymous = await save(runtime, "reject");
  expect(anonymous.headers.get("set-cookie") ?? "").toContain("sf_consent=reject");
  expect(await anonymous.text()).toContain("Saved. Your visits to this site aren’t counted.");
});

test("a choice posted from another origin is refused", async () => {
  const runtime = await runtimeWith(tracked());
  const forged = await save(runtime, "accept", "https://evil.example");
  expect(forged.status).toBe(403);
  expect(forged.headers.get("set-cookie")).toBeNull();
});

test("the copy follows the owner's banner mode", async () => {
  const runtime = await runtimeWith(tracked("everyone"));
  const everyone = await (await page(runtime)).text();
  expect(everyone).toContain(
    "Unless you choose otherwise, Stats counts your visits without an ID.",
  );

  await putRoute(runtime, "spc_privacy", "production", routeBody(tracked("never")));
  const never = await (await page(runtime)).text();
  expect(never).toContain(
    "Unless you choose otherwise, Stats counts your visits and keeps the ID.",
  );
});

test("on a private Space the copy says the visitor id is the default there", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const config = publicAccessConfig({ mode: "website", site_title: "Private" });
  config.sdk = { revision: "sdk-privacy-private", config: { tracker: tracked() } };
  await deploy(runtime, {
    spaceId: "spc_privacy",
    versionId: "ver_privacy_1",
    files: { "index.html": "<h1>Private</h1>\n" },
    activate: {
      route_name: "production",
      version_id: "ver_privacy_1",
      production_hostnames: [HOST],
      noindex_production_hostnames: [],
      version_hostnames: [],
      config: {
        ...config,
        // Anonymous visitors reach only the platform paths: the home page is private.
        authorization: {
          generation: 1,
          sessionVersion: 0,
          fence: "none",
          acquireUrl: "https://api.spacefast.com/acquire/privacy",
          spaceClaimed: true,
          accessPage: {
            displayName: "Private",
            accountUrl: "https://api.spacefast.com/v1/auth/oauth2/authorize",
            exchange: {
              passwordUrl: "https://api.spacefast.com/acquire/privacy/password",
              tokenUrl: "https://api.spacefast.com/acquire/privacy/token",
              emailUrl: "https://api.spacefast.com/acquire/privacy/email",
              requestUrl: "https://api.spacefast.com/acquire/privacy/request",
              logoutUrl: "https://api.spacefast.com/runtime/collaboration-sessions/revoke",
              commentsTicketUrl: "https://api.spacefast.com/runtime/comments/privacy/ticket",
              credential: "runtime-comments-credential-0000000000000000000000000000",
            },
          },
          grants: [
            {
              id: "grt_privacy_platform",
              generation: 1,
              name: "Public",
              audience: { kind: "public" },
              resources: { include: ["/__spacefast/**"], exclude: [] },
              capabilities: ["page.view"],
              constraints: {},
              target: { kind: "live" },
              source: { kind: "managed", reference: "test:privacy-platform" },
            },
          ],
        },
      },
    },
  });
  const html = await (await page(runtime)).text();
  expect(html).toContain("This site is shared only with invited people");
  expect(html).toContain("Unless you choose otherwise, Stats counts your visits and keeps the ID.");
  expect(html).not.toContain(`url=${encodeURIComponent(`https://${HOST}`)}`);
});

test("a Space without Stats says so", async () => {
  const runtime = await runtimeWith(null);
  const response = await page(runtime);
  expect(response.status).toBe(200);
  expect(await response.text()).toContain("This site doesn’t use Spacefast Stats.");
});
