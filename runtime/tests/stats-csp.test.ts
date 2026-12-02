import { afterAll, expect, test } from "bun:test";

import { RUNTIME_TRACKER_SCRIPT_PATH } from "../../packages/common/src/utils/runtime-paths.ts";
import { deploy, get, publicAccessConfig, startRuntime, type Runtime } from "./harness.ts";

// A version published before Stats added its origins to author policies keeps
// the author's own Content-Security-Policy. When the Space's tracker is on, the
// runtime adds the consent script's country lookup and Beacon to `connect-src`
// as it serves the page, by the same rule the finalizer uses at publish time:
// extend `connect-src`, or start one from `default-src`, and never create a
// restriction where the author had none.

const GEO = "https://public-api.wordpress.com";
const BEACON = "https://beacon.example.test";

const runtimes: Runtime[] = [];
afterAll(async () => {
  await Promise.all(runtimes.map((runtime) => runtime.stop()));
});

const HEADERS = [
  "/connect/",
  "  Content-Security-Policy: default-src 'self'; connect-src 'self' https://api.example.test",
  "/default/",
  "  Content-Security-Policy: default-src 'self'; img-src *",
  "/none/",
  "  Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'",
  "/open/",
  "  Content-Security-Policy: frame-ancestors 'self'",
].join("\n");

const FILES = {
  "index.html": "<h1>Home</h1>\n",
  "connect/index.html": "<h1>Connect</h1>\n",
  "default/index.html": "<h1>Default</h1>\n",
  "none/index.html": "<h1>None</h1>\n",
  "open/index.html": "<h1>Open</h1>\n",
  _headers: HEADERS,
};

async function deploySpace(hosts: string[], tracker: boolean) {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const config = publicAccessConfig({ mode: "website", site_title: "CSP" });
  if (tracker) {
    config.sdk = {
      revision: "sdk-csp-1",
      config: {
        tracker: {
          src: RUNTIME_TRACKER_SCRIPT_PATH,
          endpoint: BEACON,
          key: "pk_csp",
          consent: "count",
          banner: "gdpr",
        },
      },
    };
  }
  await deploy(runtime, {
    spaceId: "spc_csp",
    versionId: "ver_csp_1",
    files: FILES,
    activate: {
      route_name: "production",
      version_id: "ver_csp_1",
      config,
      production_hostnames: hosts,
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  return async (host: string, path: string) =>
    (await get(runtime, host, path)).headers.get("content-security-policy");
}

function directive(policy: string | null, name: string): string[] | undefined {
  for (const part of (policy ?? "").split(";")) {
    const [head, ...tokens] = part.trim().split(/\s+/);
    if (head?.toLowerCase() === name) return tokens;
  }
  return undefined;
}

test("a Space with Stats adds the country lookup and Beacon to an author's connect-src", async () => {
  const csp = await deploySpace(["csp.site.test"], true);

  const connect = await csp("csp.site.test", "/connect/");
  expect(directive(connect, "connect-src")).toEqual([
    "'self'",
    "https://api.example.test",
    GEO,
    BEACON,
  ]);
  expect(directive(connect, "default-src")).toEqual(["'self'"]);

  // No connect-src: one starts from default-src, which it would have inherited.
  const fallback = await csp("csp.site.test", "/default/");
  expect(directive(fallback, "connect-src")).toEqual(["'self'", GEO, BEACON]);
  expect(directive(fallback, "img-src")).toEqual(["*"]);

  // 'none' can't share a list with sources.
  const none = await csp("csp.site.test", "/none/");
  expect(directive(none, "connect-src")).toEqual([GEO, BEACON]);
  expect(directive(none, "default-src")).toEqual(["'none'"]);

  // Nothing restricts connections here, so nothing is added.
  const open = await csp("csp.site.test", "/open/");
  expect(directive(open, "connect-src")).toBeUndefined();
  expect(directive(open, "frame-ancestors")).toEqual(["'self'"]);
});

test("without Stats, and on spacefast.com, the author's policy is served as written", async () => {
  const off = await deploySpace(["csp-off.site.test"], false);
  expect(directive(await off("csp-off.site.test", "/connect/"), "connect-src")).toEqual([
    "'self'",
    "https://api.example.test",
  ]);

  const exempt = await deploySpace(["spacefast.com"], true);
  expect(directive(await exempt("spacefast.com", "/connect/"), "connect-src")).toEqual([
    "'self'",
    "https://api.example.test",
  ]);
});
