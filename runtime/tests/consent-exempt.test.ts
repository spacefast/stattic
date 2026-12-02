import { afterAll, expect, test } from "bun:test";

import { RUNTIME_TRACKER_SCRIPT_PATH } from "../../packages/common/src/utils/runtime-paths.ts";
import { deploy, get, publicAccessConfig, startRuntime, type Runtime } from "./harness.ts";

// spacefast.com runs its own cookie banner, which shares its consent cookie
// across spacefast.com and its subdomains. The Space consent script never runs
// there: sdk.js starts the tracker directly, as it did before the Space banner.

const runtimes: Runtime[] = [];
afterAll(async () => {
  await Promise.all(runtimes.map((runtime) => runtime.stop()));
});

type BootConfig = {
  tracker?: { site: string };
  scripts?: { src: string; json?: { id: string; text: string } }[];
};

function bootConfig(body: string): BootConfig {
  const call = body.match(/\nwindow\.Spacefast\.boot\((\{.*?\})(?:,function\(\)\{|\);)/s);
  return call ? JSON.parse(call[1] ?? "{}") : {};
}

test("spacefast.com and its subdomains keep the direct tracker and never load the consent script", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const hosts = ["spacefast.com", "www.spacefast.com", "consent-demo.site.test"];
  const config = publicAccessConfig({ mode: "website", site_title: "Exempt" });
  config.sdk = {
    revision: "sdk-exempt-1",
    config: {
      tracker: {
        src: RUNTIME_TRACKER_SCRIPT_PATH,
        endpoint: "https://beacon.example.test",
        key: "pk_exempt",
        consent: "count",
        banner: "gdpr",
      },
    },
  };
  await deploy(runtime, {
    spaceId: "spc_exempt",
    versionId: "ver_exempt_1",
    files: { "index.html": "<h1>Exempt</h1>\n" },
    activate: {
      route_name: "production",
      version_id: "ver_exempt_1",
      config,
      production_hostnames: hosts,
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const sdk = async (host: string) =>
    bootConfig(await (await get(runtime, host, "/__spacefast/sdk.js")).text());

  for (const host of ["spacefast.com", "www.spacefast.com"]) {
    const exempt = await sdk(host);
    expect(exempt.tracker?.site).toBe("pk_exempt");
    expect((exempt.scripts ?? []).map(({ src }) => src)).not.toContain("/__spacefast/consent.js");
  }

  // Their privacy page points to the site's own banner instead of offering a choice
  // the tracker there never reads.
  const privacy = await (await get(runtime, "spacefast.com", "/__spacefast/privacy")).text();
  expect(privacy).toContain("This site asks for consent with its own cookie banner");
  expect(privacy).not.toContain("<form");

  const other = await sdk("consent-demo.site.test");
  expect(other.tracker).toBeUndefined();
  expect((other.scripts ?? []).map(({ src }) => src)).toContain("/__spacefast/consent.js");
  // Production never passes the banner preview switch to the page.
  expect(consentPayload(other)).not.toHaveProperty("preview");
});

test("a tracker projected with banner_preview (staging) lets the page force a bar", async () => {
  const runtime = await startRuntime();
  runtimes.push(runtime);
  const config = publicAccessConfig({ mode: "website", site_title: "Preview" });
  config.sdk = {
    revision: "sdk-preview-1",
    config: {
      tracker: {
        src: RUNTIME_TRACKER_SCRIPT_PATH,
        endpoint: "https://beacon.example.test",
        key: "pk_preview",
        consent: "count",
        banner: "gdpr",
        banner_preview: true,
      },
    },
  };
  await deploy(runtime, {
    spaceId: "spc_preview",
    versionId: "ver_preview_1",
    files: { "index.html": "<h1>Preview</h1>\n" },
    activate: {
      route_name: "production",
      version_id: "ver_preview_1",
      config,
      production_hostnames: ["preview.site.test"],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const body = await (await get(runtime, "preview.site.test", "/__spacefast/sdk.js")).text();
  expect(consentPayload(bootConfig(body))).toMatchObject({ preview: true });
});

function consentPayload(config: BootConfig): { preview?: boolean } {
  const script = (config.scripts ?? []).find(({ src }) => src === "/__spacefast/consent.js");
  return JSON.parse(script?.json?.text ?? "{}");
}
