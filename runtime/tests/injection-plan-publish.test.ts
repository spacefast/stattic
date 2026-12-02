// The injection plan from settings to served bytes, with nothing stood in
// between: the in-process control plane publishes through the API, finalizes
// and pushes the route, and the real PHP runtime serves the Space. Turning
// injection off in the Space's settings, or in a version's sf.jsonc, leaves
// that version with nothing Spacefast adds: no SDK tag on the page, and an
// `sdk.js` that is the stub. html-inject.test.ts and spacefast-sdk.test.ts own
// the engine's answers to a hand-written plan; this file owns the seam.
import { expect, test } from "bun:test";
import { randomBytes, randomUUID } from "node:crypto";
import path from "node:path";

import { and, eq } from "drizzle-orm";
import { z } from "zod";

import { get, startRuntime } from "./harness.ts";

const API = "https://api.sf.localhost";

test("injection off in a Space's settings or its sf.jsonc serves no Spacefast additions", async () => {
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
  const runtimeBinary = process.env.SPACEFAST_RUNTIME_BIN;
  await import("../../apps/control-plane/src/test-env.js");
  if (runtimeBinary !== undefined) process.env.SPACEFAST_RUNTIME_BIN = runtimeBinary;
  const { createApp } = await import("../../apps/control-plane/src/app.js");
  const { db } = await import("../../apps/control-plane/src/db/client.js");
  const {
    branchAliases,
    channels,
    operations,
    runtimeBoxes,
    runtimeReleases,
    spaces,
    spaceHostnames,
    versions,
  } = await import("../../apps/control-plane/src/db/schema/core.js");
  const { runtimeJwks } = await import("../../apps/control-plane/src/runtime/auth.js");
  const { buildRuntimeComponentInventory } =
    await import("../../apps/control-plane/src/runtime/component-lock.js");
  const { seedSpaceWithKey, seedBoxForSpace, seedSpaceGrant, cleanupSpaceWithKey } =
    await import("../../apps/control-plane/src/test/seed.js");
  const { runOperationNow } = await import("../../apps/control-plane/src/operations/runner.js");
  const { applySpaceServingState } =
    await import("../../apps/control-plane/src/runtime/apply-serving-state.js");
  const { platformWpCloudContext } =
    await import("../../apps/control-plane/src/wp-cloud/tenant-client.js");
  const { simulatedWpCloudContext } =
    await import("../../apps/control-plane/src/wp-cloud/simulated-driver.js");
  // Promotion reads provider edge state; serving still uses the real PHP runtime.
  const providerClient = platformWpCloudContext().client;
  const providerFetch = providerClient.getConfig().fetch;
  providerClient.setConfig({
    fetch: simulatedWpCloudContext("injection-plan-publish").client.getConfig().fetch,
  });
  cleanup.defer(() => providerClient.setConfig({ fetch: providerFetch }));

  // Page-addition profiles (a Space On over a version's file Off) act once
  // the layers cutover is open; this seam test covers them after it.
  const { hubCutovers } = await import("../../apps/control-plane/src/db/schema/hub.js");
  const { forgetLayerWritesForTests } =
    await import("../../apps/control-plane/src/additions/cutover.js");
  const setLayers = async (phase: "legacy" | "hub") => {
    await db
      .insert(hubCutovers)
      .values({ subsystem: "layers", phase })
      .onConflictDoUpdate({ target: hubCutovers.subsystem, set: { phase } });
    forgetLayerWritesForTests();
  };
  await setLayers("hub");
  cleanup.defer(() => setLayers("legacy"));

  const app = createApp();
  const controlPlane = Bun.serve({ hostname: "127.0.0.1", port: 0, fetch: (r) => app.handle(r) });
  cleanup.defer(() => controlPlane.stop(true));

  // Unplaced, then given a box below, so publish finalizes on the real runtime.
  const seed = await seedSpaceWithKey("injection-plan-publish", { providerPlacement: "unplaced" });
  cleanup.defer(() => cleanupSpaceWithKey(seed));
  await seedSpaceGrant({
    spaceId: seed.spaceId,
    audience: { kind: "public" },
    capabilities: ["page.view"],
  });

  // A box on this checkout's engine, which reads the route's plan.
  const box = await seedBoxForSpace(seed.spaceId);
  const engineRevision = `injection-plan-${randomUUID().replaceAll("-", "")}`;
  const inventory = buildRuntimeComponentInventory({
    revision: engineRevision,
    nativeSha256: "b".repeat(64),
  });
  await db.insert(runtimeReleases).values({
    revision: engineRevision,
    zipUrl: `https://runtime.injection.test/${engineRevision}.zip`,
    md5: "a".repeat(32),
    nativeSha256: "b".repeat(64),
    componentInventoryJson: inventory,
    promotedAt: new Date().toISOString(),
  });
  cleanup.defer(() =>
    db.delete(runtimeReleases).where(eq(runtimeReleases.revision, engineRevision)),
  );
  const runtime = await startRuntime({
    visitorScheme: "https",
    atomicData: {
      SPACEFAST_RUNTIME_INSTANCE_ID: box.boxId,
      SPACEFAST_RUNTIME_JWKS_B64: Buffer.from(JSON.stringify(runtimeJwks())).toString("base64"),
      SPACEFAST_API_BASE_URL: `http://127.0.0.1:${controlPlane.port}`,
    },
  });
  cleanup.defer(() => runtime.stop());
  await db
    .update(runtimeBoxes)
    .set({ boxHostname: runtime.baseUrl, engineRevision })
    .where(eq(runtimeBoxes.id, box.boxId));
  const [hostname] = await db
    .select()
    .from(spaceHostnames)
    .where(eq(spaceHostnames.spaceId, seed.spaceId))
    .limit(1);
  if (!hostname) throw new Error("Seeded Space has no hostname");
  const host = hostname.hostname;
  // Publishing proves the live address serves the new version.
  const originalFetch = globalThis.fetch;
  globalThis.fetch = Object.assign(
    (input: Parameters<typeof fetch>[0], init?: Parameters<typeof fetch>[1]) => {
      const url = new URL(input instanceof Request ? input.url : input);
      if (url.hostname !== host) return originalFetch(input, init);
      const headers = new Headers(init?.headers);
      headers.set("host", host);
      return originalFetch(new URL(`${url.pathname}${url.search}`, runtime.baseUrl), {
        ...init,
        headers,
      });
    },
    { preconnect: originalFetch.preconnect },
  );
  cleanup.defer(() => {
    globalThis.fetch = originalFetch;
  });

  const { createId } = await import("../../apps/control-plane/src/lib/ids.js");
  const { branchAliasHostnameForLabel, identityApex } =
    await import("../../apps/control-plane/src/runtime/hostnames.js");
  const { setFeatureFlagEnv } = await import("../../apps/control-plane/src/test/feature-flags.js");
  cleanup.defer(setFeatureFlagEnv("SPACEFAST_FLAG_TAGS", "enabled"));
  const quickSettings = { javascriptTags: [{ code: "window.__pageAdditionsTest = true;" }] };
  await db
    .update(spaces)
    .set({ configJson: { superpowers: quickSettings } })
    .where(eq(spaces.id, seed.spaceId));
  const headers = { ...seed.authHeaders };
  const publish = async (
    config: { superpowers: { injection: "on" | "off" } } | null,
    options: { versionOnly?: boolean } = {},
  ) => {
    const form = new FormData();
    form.set("spaceId", seed.spaceId);
    // A version-only publish: ready on its version host, never live.
    if (options.versionOnly) form.set("payload", JSON.stringify({ channel: null }));
    form.append(
      "files",
      new File(
        [
          "<!doctype html><html><head><title>Plan</title></head><body><main>Hello</main></body></html>",
        ],
        "index.html",
        {
          type: "text/html",
        },
      ),
    );
    if (config) {
      form.append(
        "files",
        new File([JSON.stringify(config)], "sf.jsonc", { type: "application/json" }),
      );
    }
    const published = await app.request(`${API}/v1/publish`, {
      method: "POST",
      headers,
      body: form,
    });
    expect(published.status, await published.clone().text()).toBe(201);
    const accepted = z
      .object({
        data: z.object({
          version: z.object({ id: z.string() }),
          operation: z.object({ id: z.string() }).optional(),
        }),
      })
      .parse(await published.json()).data;
    if (accepted.operation) {
      expect(await runOperationNow({ operationId: accepted.operation.id })).toBe("succeeded");
    }
    return accepted.version.id;
  };
  let branchToken: string | undefined;
  let branchHost: string | undefined;
  /** Whether anything Spacefast adds reaches a visitor of `at` (the live address by default). */
  const served = async (at = host) => {
    const init =
      at === branchHost && branchToken
        ? { headers: { "x-sf-authorization": `Bearer ${branchToken}` } }
        : {};
    const page = await get(runtime, at, "/", init);
    expect(page.status).toBe(200);
    const html = await page.text();
    const sdk = await get(runtime, at, "/__spacefast/sdk.js", init);
    expect(sdk.status).toBe(200);
    const sdkBody = await sdk.text();
    return {
      page: html.includes("Hello"),
      sdkTag: (html.match(/data-spacefast-sdk=/g) ?? []).length,
      sdkStub: sdkBody === "/* spacefast: injection off */\n",
      tags: sdkBody.includes("window.__pageAdditionsTest"),
    };
  };
  const patchSpace = async (superpowers: { injection: "on" | "off" | null }) => {
    const response = await app.request(`${API}/v1/spaces/${seed.spaceId}`, {
      method: "PATCH",
      headers: { ...headers, "content-type": "application/json" },
      body: JSON.stringify({ config: { superpowers: { ...quickSettings, ...superpowers } } }),
    });
    expect(response.status, await response.clone().text()).toBe(200);
  };

  /** Runs the runtime syncs a settings change queued, so the route reaches the box. */
  const waitForRouteSync = async () => {
    for (let round = 0; round < 10; round += 1) {
      const queued = await db
        .select({ id: operations.id })
        .from(operations)
        .where(
          and(
            eq(operations.resourceId, seed.spaceId),
            eq(operations.eventType, "runtime.sync"),
            eq(operations.status, "queued"),
          ),
        );
      if (queued.length === 0) return;
      for (const operation of queued) await runOperationNow({ operationId: operation.id });
    }
    throw new Error("runtime.sync operations kept queueing");
  };

  // On by default: the page carries the SDK tag and sdk.js boots.
  await publish(null);
  expect(await served()).toEqual({ page: true, sdkTag: 1, sdkStub: false, tags: true });

  // Off in the Space's settings: a new version bakes nothing, and the route
  // tells the engine so for every version.
  await patchSpace({ injection: "off" });
  await publish(null);
  expect(await served()).toEqual({ page: true, sdkTag: 0, sdkStub: true, tags: false });

  // Back to following the file (null removes the Space's setting), and the
  // file says off: that version alone.
  await patchSpace({ injection: null });
  await db
    .update(runtimeReleases)
    .set({
      componentInventoryJson: {
        ...inventory,
        components: inventory.components.map((component) => ({
          ...component,
          provides: component.provides.filter(
            (capability) => capability !== "runtime.injection.profiles.v1",
          ),
        })),
      },
    })
    .where(eq(runtimeReleases.revision, engineRevision));
  await publish({ superpowers: { injection: "off" } });
  expect(await served()).toEqual({ page: true, sdkTag: 0, sdkStub: true, tags: false });
  await db
    .update(runtimeReleases)
    .set({ componentInventoryJson: inventory })
    .where(eq(runtimeReleases.revision, engineRevision));

  // That version stays published while the dashboard turns injection on. No
  // republish: only the route moves, and its plan names that version. Its own
  // version host must follow the dashboard's on, as the plan says, though its
  // legacy `platform_injection: false` (frozen at finalize) still says off.
  // An engine that ignored the plan would serve the stub here.
  const [live] = await db
    .select()
    .from(channels)
    .where(and(eq(channels.spaceId, seed.spaceId), eq(channels.name, "live")))
    .limit(1);
  const fileOffVersion = live?.versionId
    ? await db
        .select()
        .from(versions)
        .where(eq(versions.id, live.versionId))
        .limit(1)
        .then(([row]) => row)
    : undefined;
  if (!fileOffVersion?.immutableUrl) throw new Error("The file-off version has no version host");
  const versionHost = new URL(fileOffVersion.immutableUrl).hostname;
  // Version hosts are private unless a grant names them.
  await seedSpaceGrant({
    spaceId: seed.spaceId,
    audience: { kind: "public" },
    capabilities: ["page.view"],
    target: { kind: "all_versions" },
  });
  const branch = { alias: "review", hostnameFormat: "space-first" as const };
  const branchId = createId("bra");
  await db.insert(branchAliases).values({
    ...branch,
    id: branchId,
    spaceId: seed.spaceId,
    repositoryConnectionId: createId("rpc"),
    branch: "feature/review",
    versionId: fileOffVersion.id,
  });
  cleanup.defer(() => db.delete(branchAliases).where(eq(branchAliases.id, branchId)));
  branchHost = branchAliasHostnameForLabel(
    hostname.label,
    branch,
    hostname.scopeLabel,
    identityApex(hostname),
  );
  const { mintShareLinkUrlToken } =
    await import("../../apps/control-plane/src/access/share-links.js");
  const { sha256 } = await import("../../apps/control-plane/src/lib/crypto.js");
  branchToken = mintShareLinkUrlToken();
  await seedSpaceGrant({
    spaceId: seed.spaceId,
    audience: { kind: "link", linkId: createId("lnk") },
    capabilities: ["page.view"],
    target: { kind: "branch", branch: "feature/review" },
    holder: { secretHash: sha256(branchToken) },
  });
  await applySpaceServingState({
    spaceId: seed.spaceId,
    reason: "test.version_grant",
    routeOnly: true,
  });
  await waitForRouteSync();
  for (const at of [host, versionHost, branchHost]) {
    expect(await served(at)).toEqual({ page: true, sdkTag: 0, sdkStub: true, tags: false });
  }
  await patchSpace({ injection: "on" });
  await waitForRouteSync();
  const [stillLive] = await db
    .select({ versionId: channels.versionId })
    .from(channels)
    .where(and(eq(channels.spaceId, seed.spaceId), eq(channels.name, "live")));
  expect(stillLive?.versionId).toBe(fileOffVersion.id);
  for (const at of [host, versionHost, branchHost]) {
    expect(await served(at)).toEqual({ page: true, sdkTag: 1, sdkStub: false, tags: true });
  }
  await patchSpace({ injection: null });
  await waitForRouteSync();
  for (const at of [host, versionHost, branchHost]) {
    expect(await served(at)).toEqual({ page: true, sdkTag: 0, sdkStub: true, tags: false });
  }

  // The dashboard overrides the file: an explicit on brings it back.
  await patchSpace({ injection: "on" });
  const overriddenAtFinalize = await publish({ superpowers: { injection: "off" } });
  expect(await served()).toEqual({ page: true, sdkTag: 1, sdkStub: false, tags: true });

  // A version-only publish whose file says off, while the Space follows the
  // file: it never goes live, so no route push has named it in the plan
  // yet. Its version host serves nothing Spacefast adds before the route
  // sync it queued runs, and after.
  await patchSpace({ injection: null });
  await waitForRouteSync();
  const versionHostOf = async (versionId: string) => {
    const [version] = await db.select().from(versions).where(eq(versions.id, versionId)).limit(1);
    if (!version?.immutableUrl) throw new Error(`${versionId} has no version host`);
    return new URL(version.immutableUrl).hostname;
  };
  // Finalized while the Space said On, so its pages keep the baked tag (no
  // page depends on the engine for it: 2026-10-31-serve-time-sdk-tag). The
  // file's Off now applies at serve time: sdk.js is the stub and no tag runs.
  expect(await served(await versionHostOf(overriddenAtFinalize))).toEqual({
    page: true,
    sdkTag: 1,
    sdkStub: true,
    tags: false,
  });
  // An additive publish retains sf.jsonc when omitted, so replace it explicitly.
  await publish({ superpowers: { injection: "on" } });
  expect(await served()).toEqual({ page: true, sdkTag: 1, sdkStub: false, tags: true });
  const rollback = await app.request(
    `${API}/v1/spaces/${seed.spaceId}/versions/${fileOffVersion.id}/promote?async=1`,
    {
      method: "POST",
      headers: { ...headers, "content-type": "application/json" },
      body: JSON.stringify({ channel: "live" }),
    },
  );
  expect(rollback.ok, await rollback.clone().text()).toBe(true);
  const rollbackOp = z
    .object({ operation: z.object({ id: z.string() }) })
    .parse(await rollback.json()).operation;
  expect(await runOperationNow({ operationId: rollbackOp.id })).toBe("succeeded");
  expect(await served()).toEqual({ page: true, sdkTag: 0, sdkStub: true, tags: false });
  const previewOff = await publish({ superpowers: { injection: "off" } }, { versionOnly: true });
  const previewHost = await versionHostOf(previewOff);
  expect(await served(previewHost)).toEqual({ page: true, sdkTag: 0, sdkStub: true, tags: false });
  await waitForRouteSync();
  expect(await served(previewHost)).toEqual({ page: true, sdkTag: 0, sdkStub: true, tags: false });
  // Once the plan names it, the Space's own on wins over its file.
  await patchSpace({ injection: "on" });
  await waitForRouteSync();
  expect(await served(previewHost)).toEqual({ page: true, sdkTag: 1, sdkStub: false, tags: true });
}, 240_000);
