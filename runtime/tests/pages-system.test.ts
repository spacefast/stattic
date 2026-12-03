// The engine's OWN pages, on the schema-v4 runtime.
//
// v4 compiles every publisher-authored response at finalize (contracts §5): the
// nearest-404 chain lives at the reserved keys `\0404:<dir>`/`\0404`, listings
// and the single-file viewer are compiled listing entries, and there is no
// request-time selection of a publisher document any more. Those seams belong to
// routing.test.ts, and the protected-space cache policy belongs to
// access-rules.test.ts — neither is re-proven here.
//
// What is left is the class of response the PUBLISHER can never own: the
// platform pages (tombstones, undeployed), the fonts they embed, and the
// front door's uniform denial for the reserved namespace. Those exist precisely
// so a suspended or taken-down Space cannot answer with its own bytes, which is
// why they are tested against a Space that shipped documents of its own.
import { afterAll, beforeAll, expect, test } from "bun:test";
import { mkdirSync, writeFileSync } from "node:fs";
import path from "node:path";

import type { RuntimePages } from "../../packages/common/src/contracts/pages.js";

type PartnerPlatformPages = Partial<NonNullable<RuntimePages["platform"]>>;

import {
  api,
  deploy,
  finalizeRaw,
  get,
  publicAccessConfig,
  type Runtime,
  startRuntime,
} from "./harness.ts";

let rt: Runtime;

beforeAll(async () => {
  rt = await startRuntime();
});

afterAll(() => rt?.stop());

// Documents the publisher shipped, in both places a version can carry HTML: the
// finalize-rendered page artifacts under the version root, and ordinary content.
// Every platform page below has to ignore all of it.
const PAGE_ARTIFACTS = {
  "page-denied":
    "<!doctype html><html><body><h1>Acme says no</h1><!--sf-runtime:denial:start--><p>Fallback denial</p><!--sf-runtime:denial:end--></body></html>",
  "page-404":
    "<!doctype html><html><body><h1>Acme lost it</h1><p><!--sf-runtime:request-path:start-->fallback<!--sf-runtime:request-path:end--></p></body></html>",
  "platform-partner-suspended":
    '<!doctype html><html><body><header>Partner Cloud</header><h1>This space is paused</h1><a href="https://partner.example/help">Need help?</a></body></html>',
  "platform-partner-gone":
    "<!doctype html><html><body><header>Partner Cloud</header><h1>Nothing here</h1></body></html>",
  "platform-partner-version-deleted":
    "<!doctype html><html><body><header>Partner Cloud</header><h1>Version deleted</h1></body></html>",
  "platform-partner-undeployed":
    "<!doctype html><html><body><header>Partner Cloud</header><h1>Waiting for launch</h1></body></html>",
};

const SITE_FILES = {
  "index.html": "<!doctype html><html><body><h1>Acme home</h1></body></html>\n",
};

async function deploySite(spaceId: string, versionId: string, host: string): Promise<void> {
  await deploy(rt, {
    spaceId,
    versionId,
    files: SITE_FILES,
    pageArtifacts: PAGE_ARTIFACTS,
    activate: {
      route_name: "production",
      config: publicAccessConfig(),
      production_hostnames: [host],
      version_hostnames: [],
    },
  });
}

async function deployPartnerSite(
  spaceId: string,
  versionId: string,
  host: string,
  versionDeletedPage = true,
): Promise<void> {
  const platform: PartnerPlatformPages = {
    suspended: "platform-partner-suspended",
    gone: "platform-partner-gone",
    undeployed: "platform-partner-undeployed",
  };
  if (versionDeletedPage) platform["version-deleted"] = "platform-partner-version-deleted";
  await deploy(rt, {
    spaceId,
    versionId,
    files: SITE_FILES,
    pageArtifacts: PAGE_ARTIFACTS,
    serving: {
      config: {
        pages: {
          routes: {},
          previews: {},
          platform,
        },
      },
    },
    activate: {
      route_name: "production",
      config: publicAccessConfig(),
      production_hostnames: [host],
      version_hostnames: [],
    },
  });
}

function tombstone(spaceId: string, body: Record<string, unknown>): Promise<Response> {
  return api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/tombstones`,
    "update_tombstones",
    { space_id: spaceId },
    body,
  );
}

test("a tombstoned space answers with the engine's page, never its own documents", async () => {
  const host = "pages-fault.test";
  await deploySite("spc_pages_fault", "ver_pages_fault_1", host);
  // The live version still serves right up to the takedown, so a leak below is
  // the tombstone failing to outrank it rather than an empty Space.
  expect(await (await get(rt, host, "/")).text()).toContain("Acme home");

  const suspended = await tombstone("spc_pages_fault", {
    hostnames: [host],
    reason: "tenant_suspended",
  });
  expect(suspended.status).toBe(200);

  const response = await get(rt, host, "/", { headers: { Accept: "text/html" } });
  expect(response.status).toBe(402);
  const html = await response.text();
  expect(html).toContain("This space is paused");
  expect(html).toContain("Need help?");
  // Host-level tombstones run before access evaluation, so they never disclose
  // the Space hostname in the support link (and set rel="noreferrer").
  expect(html).toContain(
    '<a class="sf-help" href="https://my.spacefast.com/feedback?errorCode=tombstone_suspended" rel="noreferrer">Need help?</a>',
  );
  expect(html).not.toContain(encodeURIComponent(`https://${host}`));
  // Platform-owned page: the one colophon every page wears, with the Spacefast
  // wordmark and not the tenant's brand. Every tier is set in the system stack,
  // so the page downloads no font: no @font-face, no preload.
  expect(html).toContain('<svg class="sf-wordmark"');
  expect(html).toContain("Best way to share what your agent made");
  expect(html).not.toContain("@font-face");
  expect(html).not.toContain('rel="preload"');
  expect(html).not.toContain("Acme");

  // A per-principal suspension (`site_suspended`) serves the SAME 402 suspended
  // page as a tenant suspension: both differentiate to the suspended variant.
  const siteSuspended = await tombstone("spc_pages_fault", {
    hostnames: [host],
    reason: "site_suspended",
  });
  expect(siteSuspended.status).toBe(200);
  const perPrincipal = await get(rt, host, "/", { headers: { Accept: "text/html" } });
  expect(perPrincipal.status).toBe(402);
  expect(await perPrincipal.text()).toContain("This space is paused");

  const archived = await tombstone("spc_pages_fault", { hostnames: [host], reason: "archived" });
  expect(archived.status).toBe(200);
  const archivedPage = await get(rt, host, "/");
  expect(archivedPage.status).toBe(404);
  expect(await archivedPage.text()).not.toContain("Acme home");
  const deleted = await tombstone("spc_pages_fault", {
    hostnames: [host],
    reason: "version_deleted",
  });
  expect(deleted.status).toBe(200);
  const deletedPage = await get(rt, host, "/", { headers: { Accept: "text/html" } });
  expect(deletedPage.status).toBe(404);
  expect(deletedPage.headers.get("X-Robots-Tag")).toBe("noindex, nofollow");
  const deletedHtml = await deletedPage.text();
  expect(deletedHtml).toContain("Version deleted");
  expect(deletedHtml).toContain("This version has been deleted.");
  expect(deletedHtml).not.toContain("This space is no longer available.");
  expect(deletedHtml).not.toContain("Acme home");
  const detachedHost = "pages-detached-fault.test";
  expect(
    (await tombstone("spc_pages_fault", { hostnames: [detachedHost], mode: "add" })).status,
  ).toBe(200);
  const detachedPage = await get(rt, detachedHost, "/", { headers: { Accept: "text/html" } });
  expect(await detachedPage.text()).toContain("This space is no longer available.");
  const originalPage = await get(rt, host, "/", { headers: { Accept: "text/html" } });
  expect(await originalPage.text()).toContain("Version deleted");
  const legal = await tombstone("spc_pages_fault", {
    hostnames: [host],
    reason: "version_deleted",
    category: "dmca",
  });
  expect(legal.status).toBe(200);
  const legalPage = await get(rt, host, "/");
  expect(legalPage.status).toBe(451);
  expect(legalPage.headers.get("X-Robots-Tag")).toBe("noindex, nofollow");
  expect(await legalPage.text()).toContain("Unavailable for legal reasons");
  const restored = await tombstone("spc_pages_fault", { hostnames: [host], mode: "remove" });
  expect(restored.status).toBe(200);
  const restoredPage = await get(rt, host, "/");
  expect(restoredPage.status).toBe(200);
  expect(await restoredPage.text()).toContain("Acme home");
});

test("a partner tombstone uses its compiled de-branded platform page", async () => {
  const host = "pages-partner-fault.test";
  await deployPartnerSite("spc_pages_partner_fault", "ver_pages_partner_fault_1", host);
  const suspended = await tombstone("spc_pages_partner_fault", {
    hostnames: [host],
    reason: "tenant_suspended",
  });
  expect(suspended.status).toBe(200);

  const response = await get(rt, host, "/", { headers: { Accept: "text/html" } });
  expect(response.status).toBe(402);
  const html = await response.text();
  expect(html).toContain("Partner Cloud");
  expect(html).toContain("https://partner.example/help");
  expect(html).not.toContain("Spacefast");
  expect(html).not.toContain("spacefast.com");
  expect(html).not.toContain("Recoleta");
  expect(html).not.toContain("wordpress.com");
  await tombstone("spc_pages_partner_fault", { hostnames: [host], reason: "version_deleted" });
  const deletedHtml = await (await get(rt, host, "/", { headers: { Accept: "text/html" } })).text();
  expect(deletedHtml).toContain("Partner Cloud");
  expect(deletedHtml).toContain("Version deleted");
  expect(deletedHtml).not.toContain("Spacefast");
  const oldHost = "pages-partner-old-fault.test";
  await deployPartnerSite(
    "spc_pages_partner_old_fault",
    "ver_pages_partner_old_fault_1",
    oldHost,
    false,
  );
  await tombstone("spc_pages_partner_old_fault", {
    hostnames: [oldHost],
    reason: "version_deleted",
  });
  const oldHtml = await (await get(rt, oldHost, "/", { headers: { Accept: "text/html" } })).text();
  expect(oldHtml).toContain("Partner Cloud");
  expect(oldHtml).toContain("Nothing here");
  expect(oldHtml).not.toContain("Spacefast");
});

test("private or unknown-visibility suspended Spaces omit their hostname from the support link", async () => {
  const privateHost = "private-suspended.test";
  await deploy(rt, {
    spaceId: "spc_private_suspended",
    versionId: "ver_private_suspended_1",
    files: SITE_FILES,
    activate: {
      route_name: "production",
      config: {
        mode: "website",
        access: {
          mode: "restricted",
          rules: [],
          authorization: {
            version: 1,
            grants: [],
          },
        },
      },
      production_hostnames: [privateHost],
      version_hostnames: [],
    },
  });
  expect(
    (
      await tombstone("spc_private_suspended", {
        hostnames: [privateHost],
        reason: "tenant_suspended",
      })
    ).status,
  ).toBe(200);

  const response = await get(rt, privateHost, "/", { headers: { Accept: "text/html" } });
  expect(response.status).toBe(402);
  const html = await response.text();
  expect(html).toContain("This space is paused");
  expect(html).toContain(
    '<a class="sf-help" href="https://my.spacefast.com/feedback?errorCode=tombstone_suspended" rel="noreferrer">Need help?</a>',
  );
  expect(html).not.toContain(privateHost);
  expect(html).not.toContain(encodeURIComponent(`https://${privateHost}`));

  // Host-level 405 before admission also omits the Space hostname.
  const methodResponse = await get(rt, privateHost, "/", {
    method: "PROPFIND",
    headers: { Accept: "text/html" },
  });
  expect(methodResponse.status).toBe(405);
  const methodHtml = await methodResponse.text();
  expect(methodHtml).toContain(
    '<a class="sf-help" href="https://my.spacefast.com/feedback?errorCode=method_not_allowed" rel="noreferrer">Need help?</a>',
  );
  expect(methodHtml).not.toContain(privateHost);
  expect(methodHtml).not.toContain(encodeURIComponent(`https://${privateHost}`));
});

test("partner host-level 405 primes partner branding and omits Spacefast help when no supportUrl is configured", async () => {
  const host = "partner-tombstone-405.test";
  await deploy(rt, {
    spaceId: "spc_partner_405",
    versionId: "ver_partner_405_1",
    files: SITE_FILES,
    activate: {
      route_name: "production",
      config: {
        ...publicAccessConfig(),
        brand: {
          name: "Partner Without Help",
          url: "https://partner-no-help.example",
          tagline: "Hosted on Partner Without Help",
          fonts: [],
        },
      },
      production_hostnames: [host],
      version_hostnames: [],
    },
  });
  expect(
    (await tombstone("spc_partner_405", { hostnames: [host], reason: "tenant_suspended" })).status,
  ).toBe(200);

  const response = await get(rt, host, "/", {
    method: "PROPFIND",
    headers: { Accept: "text/html" },
  });
  expect(response.status).toBe(405);
  const html = await response.text();
  expect(html).toContain("Partner Without Help");
  expect(html).toContain("Hosted on Partner Without Help");
  expect(html).not.toContain("Need help?");
  expect(html).not.toContain("my.spacefast.com/feedback");
  expect(html).not.toContain("Spacefast");
});

test("reserved access-path variants deny uniformly instead of falling through to content", async () => {
  const host = "pages-access-prefix.test";
  // Deliberately an OPEN space: everything here would serve if a near-miss
  // spelling fell through to the version, so nothing masks a fall-through.
  await deploySite("spc_pages_access_prefix", "ver_pages_access_prefix_1", host);

  for (const requestPath of ["/__spacefast/access/logout/", "/__spacefast/access/LOGOUT"]) {
    const response = await get(rt, host, requestPath, { headers: { Accept: "text/html" } });
    expect(response.status, requestPath).toBe(403);
    expect(response.headers.get("cache-control"), requestPath).toBe("no-store");
    expect(response.headers.get("vary"), requestPath).toContain("Cookie");
    expect(response.headers.get("x-robots-tag"), requestPath).toBe("noindex, nofollow");
    expect(response.headers.get("cross-origin-resource-policy"), requestPath).toBe("same-origin");
    expect(response.headers.get("content-security-policy"), requestPath).toBe(
      "frame-ancestors 'none'",
    );
    const body = await response.text();
    expect(body, requestPath).not.toContain("Acme home");
    expect(body, requestPath).not.toContain("Acme lost it");
  }
});

test("CSAM stays byte-identical to undeployed for every negotiated representation", async () => {
  const host = "pages-csam.test";
  // Even a partner version carrying an undeployed artifact takes the neutral
  // built-in path for CSAM, so the response cannot reveal that the host existed.
  await deployPartnerSite("spc_pages_csam", "ver_pages_csam_1", host);
  const takedown = await tombstone("spc_pages_csam", {
    hostnames: [host],
    reason: "version_deleted",
    category: "csam",
  });
  expect(takedown.status).toBe(200);

  // The CSAM page declares no-store, so it negotiates — which is exactly where a
  // difference would hide. Every representation (for both GET and rejected
  // methods outside the visitor set) has to match a host that was never
  // deployed at all, or the response itself tells a reporter the Space exists.
  await Promise.all(
    ["GET", "PROPFIND", "DELETE"].flatMap((method) =>
      ["text/html", "application/json", "text/plain"].map(async (accept) => {
        const label = `${method} ${accept}`;
        const [csam, undeployed] = await Promise.all([
          get(rt, host, "/", { method, headers: { Accept: accept } }),
          get(rt, "never-deployed.test", "/", { method, headers: { Accept: accept } }),
        ]);
        expect(csam.status, label).toBe(undeployed.status);
        expect(csam.status, label).toBe(404);
        expect(csam.headers.get("allow"), label).toBeNull();
        expect(undeployed.headers.get("allow"), label).toBeNull();
        expect(csam.headers.get("x-robots-tag"), label).toBeNull();
        expect(csam.headers.get("x-spacefast-undeployed"), label).toBe(
          undeployed.headers.get("x-spacefast-undeployed"),
        );
        expect(csam.headers.get("x-spacefast-undeployed"), label).toBeTruthy();
        expect(csam.headers.get("cache-control"), label).toBe(
          undeployed.headers.get("cache-control"),
        );
        expect(csam.headers.get("content-type"), label).toBe(
          undeployed.headers.get("content-type"),
        );
        expect(await csam.text(), label).toBe(await undeployed.text());
      }),
    ),
  );

  // Health is the other public answer about a host: the same question asked
  // of both must not tell them apart either, including while the takedown's
  // purge is still pending. This harness has no edge gateway, so write the
  // record a takedown leaves on wp.cloud.
  const purges = path.join(rt.storageRoot, "runtime", "edge-purges");
  mkdirSync(purges, { recursive: true });
  writeFileSync(path.join(purges, `${host}.json`), JSON.stringify({ reason: "tombstone" }));
  const [csamHealth, undeployedHealth] = await Promise.all(
    [host, "never-deployed.test"].map(async (hostname) => {
      const response = await get(rt, hostname, "/__spacefast/health.php?v=ver_pages_csam_1");
      // SAFETY: health.php's documented JSON shape; the comparison is the assertion.
      const body = (await response.json()) as { serving?: unknown };
      return { status: response.status, serving: body.serving };
    }),
  );
  expect(csamHealth).toEqual(undeployedHealth);
});

// The other de-branding lane: instead of compiling a replacement artifact per
// version, a white-label host sets ONE brand document and the built-in pages
// follow. This is the whole config lane end to end — the engine's config value
// reaches both the rendered page and the problem document it negotiates to.
test("a brand document rebrands the built-in pages a version can never own", async () => {
  const branded = await startRuntime({
    env: {
      SPACEFAST_BRAND_JSON: JSON.stringify({
        name: "Partner Cloud",
        url: "https://partner.example",
        helpUrl: "https://partner.example/help",
        tagline: "Ship what you made",
        problemDocsBaseUrl: "https://partner.example/errors",
        wordmarkUrl: "https://partner.example/logo.svg",
        fonts: [],
      }),
    },
  });
  try {
    // An unknown host takes the built-in undeployed page, the one response no
    // Space can supply an artifact for — so nothing but the document can brand it.
    const host = "pages-branded.test";
    const page = await get(branded, host, "/", { headers: { Accept: "text/html" } });
    const html = await page.text();
    // The mark is the host's image, not the compiled-in Spacefast letterforms
    // relabelled — a wordmark URL is what makes a rebrand honest.
    expect(html).toContain(
      '<img class="sf-wordmark" src="https://partner.example/logo.svg" alt="Partner Cloud">',
    );
    expect(html).not.toContain('<svg class="sf-wordmark"');
    expect(html).toContain('href="https://partner.example/help"');
    expect(html).not.toContain("Spacefast");
    expect(html).not.toContain("spacefast.com");
    // Declaring no faces downloads none: no @font-face rule, no preload link.
    expect(html).not.toContain("@font-face");
    expect(html).not.toContain('rel="preload"');

    const problem = await get(branded, host, "/", { headers: { Accept: "application/json" } });
    expect(problem.headers.get("content-type")).toBe("application/problem+json; charset=utf-8");
    expect((await problem.json()).type).toBe("https://partner.example/errors/undeployed");
  } finally {
    branded.stop();
  }
});

test("finalize rejects malformed page artifact keys", async () => {
  const response = await finalizeRaw(
    rt,
    "spc_pages_bad",
    "ver_pages_bad_1",
    { "index.html": "ok" },
    { page_artifacts: { "../escape": "<html></html>" } },
  );
  expect(response.status).toBe(422);
  expect((await response.json()).code).toBe("invalid_page_artifacts");
});

test("checkout defaults stay on the website and authored pages take precedence", async () => {
  const host = "checkout-pages.test";
  await deploy(rt, {
    spaceId: "spc_checkout_pages",
    versionId: "ver_checkout_default",
    files: {
      "index.html": "<h1>Shop</h1>",
      "_spacefast/pages/client.html": "<h1>Generic application fallback</h1>",
    },
    serving: {
      pages: [
        {
          id: "page.catchall",
          render: "client",
          shell: "_spacefast/pages/client.html",
          path: "/*slug",
          params: ["slug"],
        },
      ],
    },
    activate: {
      route_name: "production",
      config: publicAccessConfig(),
      production_hostnames: [host],
      version_hostnames: [],
    },
  });
  expect(
    await (await get(rt, host, "/another-page", { headers: { Accept: "text/html" } })).text(),
  ).toContain("Generic application fallback");
  const returned = await get(
    rt,
    host,
    "/sell/return?sessionId=cs_test_example&purchaseToken=untrusted",
    { headers: { Accept: "text/html" } },
  );
  expect(returned.status).toBe(200);
  expect(returned.headers.get("cache-control")).toContain("no-store");
  expect(returned.headers.get("referrer-policy")).toBe("no-referrer");
  expect(await returned.text()).toContain("<sf-checkout-status>");
  const cancelled = await get(rt, host, "/sell/cancel", { headers: { Accept: "text/html" } });
  expect(await cancelled.text()).toContain("Checkout closed");
  await deploy(rt, {
    spaceId: "spc_checkout_pages",
    versionId: "ver_checkout_custom",
    files: {
      "index.html": "<h1>Shop</h1>",
      "sell/return/index.html": "<h1>Thanks from the shop</h1>",
    },
    activate: {
      route_name: "production",
      config: publicAccessConfig(),
      production_hostnames: [host],
      version_hostnames: [],
    },
  });
  const custom = await get(rt, host, "/sell/return/", { headers: { Accept: "text/html" } });
  expect(custom.status).toBe(200);
  expect(await custom.text()).toContain("Thanks from the shop");
  expect(custom.headers.get("cache-control")).toContain("private");
});
