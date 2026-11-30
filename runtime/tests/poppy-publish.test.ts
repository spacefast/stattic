import { expect, test } from "bun:test";
import { randomBytes, randomUUID } from "node:crypto";
import path from "node:path";

import { eq } from "drizzle-orm";
import { Window } from "happy-dom";
import { z } from "zod";

import { operations } from "../../apps/control-plane/src/db/schema/core.js";
import { startRuntime } from "./harness.ts";

const API = "https://api.sf.localhost";
const credentialsSchema = z.object({
  access_token: z.string(),
  token_type: z.enum(["DPoP", "Bearer"]),
});

test("a personal agent publishes through DPoP, reads the runtime, and receives tracked artifact refusals", async () => {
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
  const {
    authMembers,
    authOAuthClients,
    authSessions,
    authGrants,
    authOAuthConsents,
    authOAuthClientResources,
    authTeams,
  } = await import("../../apps/control-plane/src/db/schema/auth.js");
  const {
    activityEvents,
    channels,
    runtimeBoxes,
    safetyReviewItems,
    spaceHostnames,
    spaces,
    versions,
    versionDiagnostics,
  } = await import("../../apps/control-plane/src/db/schema/core.js");
  const { reseedReleasedTagGraph, seedReleasedTagGraph } =
    await import("../../apps/control-plane/src/test/tags.js");
  const { createId } = await import("../../apps/control-plane/src/lib/ids.js");
  const { runtimeJwks } = await import("../../apps/control-plane/src/runtime/auth.js");
  const { createPoppyTestAgent } = await import("../../apps/control-plane/src/test/poppy-agent.js");
  const {
    seedTeam,
    seedSessionUser,
    sessionCookie,
    seedBoxForSpace,
    cleanupSessionUser,
    cleanupTeam,
  } = await import("../../apps/control-plane/src/test/seed.js");
  const { setFeatureFlagEnv } = await import("../../apps/control-plane/src/test/feature-flags.js");
  const { tagGraphFromTemplateSelection } =
    await import("../../packages/common/src/contracts/tags.js");
  const { runOperationNow } = await import("../../apps/control-plane/src/operations/runner.js");
  const { platformWpCloudContext } =
    await import("../../apps/control-plane/src/wp-cloud/tenant-client.js");
  const { simulatedWpCloudContext } =
    await import("../../apps/control-plane/src/wp-cloud/simulated-driver.js");
  // Exact promotion reads provider edge state; serving still uses the real PHP runtime.
  const providerClient = platformWpCloudContext().client;
  const providerFetch = providerClient.getConfig().fetch;
  providerClient.setConfig({
    fetch: simulatedWpCloudContext("poppy-publish").client.getConfig().fetch,
  });
  cleanup.defer(() => {
    providerClient.setConfig({ fetch: providerFetch });
  });
  const restoreTags = setFeatureFlagEnv("SPACEFAST_FLAG_TAGS", "enabled");
  cleanup.defer(restoreTags);
  const app = createApp();
  const agent = await createPoppyTestAgent(
    app,
    "teams:read spaces:write spaces:publish offline_access",
  );
  const originalFetch = globalThis.fetch;
  const teamId = await seedTeam("poppy-publish");
  const user = await seedSessionUser("poppy-publish", { activeTeamId: teamId });
  let spaceId: string | undefined;
  let runtime: Awaited<ReturnType<typeof startRuntime>> | undefined;
  try {
    await db
      .insert(authMembers)
      .values({ id: createId("mbr"), teamId, userId: user.userId, role: "owner" });
    const [team] = await db
      .update(authTeams)
      .set({ referralChipEnabled: true })
      .where(eq(authTeams.id, teamId))
      .returning({ slug: authTeams.slug });
    if (!team) throw new Error("Created team is missing");
    const referralUrl = `https://spacefast.com/?sf_ref=${team.slug}`;
    const sid = `sid_${randomUUID().replaceAll("-", "")}`;
    const sub = "publish-user";
    const { response: signedInResponse } = await agent.signIn(
      await sessionCookie(user.sessionToken),
      { tokenResource: `${API}/v1` },
    );
    expect(signedInResponse.status, await signedInResponse.clone().text()).toBe(200);
    const signedIn = credentialsSchema.parse(await signedInResponse.json());
    const createUrl = `${API}/v1/spaces`;
    const createBody = JSON.stringify({
      teamId,
      title: "Poppy publishing demo",
      slug: `poppy-${randomUUID().slice(0, 8)}`,
      access: "public",
      config: { superpowers: { enabled: true } },
    });
    const createIdempotencyKey = randomUUID();
    const createHeaders = {
      ...(await agent.sessionHeaders({
        url: createUrl,
        method: "POST",
        sid,
        sub,
        accessToken: signedIn.access_token,
      })),
      authorization: `DPoP ${signedIn.access_token}`,
      dpop: await agent.proof(createUrl, "POST", signedIn.access_token),
      "content-type": "application/json",
      "idempotency-key": createIdempotencyKey,
    };
    const created = await app.request(createUrl, {
      method: "POST",
      headers: createHeaders,
      body: createBody,
    });
    expect(created.status, await created.clone().text()).toBe(201);
    spaceId = z
      .object({ data: z.object({ space: z.object({ id: z.string() }) }) })
      .parse(await created.json()).data.space.id;
    // Replaying the same Session JWT jti is rejected with Poppy's 400 invalid_session.
    const sessionReplay = await app.request(createUrl, {
      method: "POST",
      headers: createHeaders,
      body: createBody,
    });
    expect(sessionReplay.status).toBe(400);
    expect(z.object({ error: z.string() }).parse(await sessionReplay.json()).error).toBe(
      "invalid_session",
    );
    // Replaying the same DPoP proof with a fresh Session JWT is rejected with 401 invalid_dpop_proof.
    const dpopReplay = await app.request(createUrl, {
      method: "POST",
      headers: {
        ...createHeaders,
        ...(await agent.sessionHeaders({
          url: createUrl,
          method: "POST",
          sid,
          sub,
          accessToken: signedIn.access_token,
        })),
      },
      body: createBody,
    });
    expect(dpopReplay.status).toBe(401);
    expect(dpopReplay.headers.get("www-authenticate")).toBe('DPoP error="invalid_dpop_proof"');
    const receiptRead = await app.request(createUrl, {
      method: "POST",
      headers: {
        ...createHeaders,
        ...(await agent.sessionHeaders({
          url: createUrl,
          method: "POST",
          sid,
          sub,
          accessToken: signedIn.access_token,
        })),
        dpop: await agent.proof(createUrl, "POST", signedIn.access_token),
      },
      body: createBody,
    });
    expect(receiptRead.status, await receiptRead.clone().text()).toBe(201);
    expect(receiptRead.headers.get("idempotency-replayed")).toBe("true");
    expect(
      z
        .object({ data: z.object({ space: z.object({ id: z.string() }) }) })
        .parse(await receiptRead.json()).data.space.id,
    ).toBe(spaceId);
    const box = await seedBoxForSpace(spaceId);
    runtime = await startRuntime({
      visitorScheme: "https",
      atomicData: {
        SPACEFAST_RUNTIME_INSTANCE_ID: box.boxId,
        SPACEFAST_RUNTIME_JWKS_B64: Buffer.from(JSON.stringify(runtimeJwks())).toString("base64"),
      },
    });
    // Supply real local serving capacity; provider provisioning belongs to the live lane.
    await db
      .update(runtimeBoxes)
      .set({ boxHostname: runtime.baseUrl })
      .where(eq(runtimeBoxes.id, box.boxId));
    const hostname = await db
      .select()
      .from(spaceHostnames)
      .where(eq(spaceHostnames.spaceId, spaceId))
      .limit(1)
      .then((rows) => rows[0]);
    if (!hostname) throw new Error("Created Space has no hostname");
    const servingOrigin = runtime.baseUrl;
    // Bind the fixture's public address to real PHP, preserving its virtual host.
    // Readiness must observe the actual response, not a simulated success.
    globalThis.fetch = Object.assign(
      (input: Parameters<typeof fetch>[0], init?: Parameters<typeof fetch>[1]) => {
        const url = new URL(input instanceof Request ? input.url : input);
        if (url.hostname !== hostname.hostname) return originalFetch(input, init);
        const headers = new Headers(init?.headers);
        headers.set("host", hostname.hostname);
        return originalFetch(new URL(`${url.pathname}${url.search}`, servingOrigin), {
          ...init,
          headers,
        });
      },
      { preconnect: originalFetch.preconnect },
    );
    const tagSetId = createId("tgs");
    const tagRevisionId = createId("tgv");
    const graphFor = (value: string) =>
      tagGraphFromTemplateSelection({
        templateId: "custom-html",
        id: "baked.demo",
        delivery: "static",
        placement: "head",
        config: {
          html: `<meta name="baked-demo" content="${value}"><script>window.__baked = "${value}";</script>`,
        },
      });
    const space = await db
      .select()
      .from(spaces)
      .where(eq(spaces.id, spaceId))
      .limit(1)
      .then((rows) => rows[0]);
    if (!space) throw new Error("Created Space is missing");
    await seedReleasedTagGraph({
      setId: tagSetId,
      revisionId: tagRevisionId,
      tenantId: space.tenantId,
      teamId,
      scopeType: "space",
      scopeId: spaceId,
      name: "Baked demo",
      graph: graphFor("saved"),
      sdkRevision: "sdk:saved",
      staticDigest: "static:saved",
    });
    const marker = `poppy-published-${randomUUID()}`;
    const html = `<!doctype html><html><head><title>Poppy publishing demo</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f4f5f8;color:#17213a;font:18px system-ui}main{max-width:700px;padding:64px;background:white;border-radius:20px;box-shadow:0 12px 50px #17213a12}small{color:#6752d5;font-weight:700}h1{font-size:48px;line-height:1.1;letter-spacing:-2px}p{line-height:1.7;color:#586277}code{font-size:12px;overflow-wrap:anywhere}</style></head><body><main><small>SPACEFAST × POPPY</small><h1>Published by a personal agent.</h1><p>Discovery → Sign in → Create a Space → Publish → Serve</p><p>This page was uploaded through the Spacefast API with a DPoP session token, finalized by the runtime worker, and served by the real PHP runtime.</p><code>${marker}</code></main></body></html>`;
    const form = new FormData();
    const inertScript =
      "debugger\n/document.cookie = 'x=y; domain=space.fast'/; function f() {} function g() {} /document.cookie = 'x=y; domain=space.fast'/;";
    form.set("spaceId", spaceId);
    form.set("files", new File([html], "index.html", { type: "text/html" }));
    form.append("files", new File([inertScript], "inert.js", { type: "text/javascript" }));
    form.append(
      "files",
      new File(['{"meta":{"generate":false,"favicon":"/favicon.svg"}}'], "sf.jsonc", {
        type: "application/json",
      }),
    );
    form.append(
      "files",
      new File(['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"/>'], "favicon.svg", {
        type: "image/svg+xml",
      }),
    );
    const page = (title: string, head = "") =>
      `<!doctype html><html><head><title>${title} · Spacefast</title>${head}</head><body>${title}</body></html>`;
    form.append(
      "account/security.html",
      new File([page("Security")], "security.html", { type: "text/html" }),
    );
    form.append("files", new File([page("Device Sign-In")], "device.html", { type: "text/html" }));
    form.append(
      "files",
      new File([page("Sign In", '<meta property="og:title" content="Sign In">')], "sign-in.html", {
        type: "text/html",
      }),
    );
    const publishUrl = `${API}/v1/publish`;
    const published = await app.request(publishUrl, {
      method: "POST",
      headers: {
        ...(await agent.sessionHeaders({
          url: publishUrl,
          method: "POST",
          sid,
          sub,
          accessToken: signedIn.access_token,
        })),
        authorization: `DPoP ${signedIn.access_token}`,
        dpop: await agent.proof(publishUrl, "POST", signedIn.access_token),
      },
      body: form,
    });
    expect(published.status, await published.clone().text()).toBe(201);
    const receipt = z
      .object({
        data: z.object({
          version: z.object({ id: z.string(), status: z.literal("ready") }),
          activation: z.object({ outcome: z.literal("activated") }),
          referral: z.object({ url: z.string(), message: z.string() }),
        }),
      })
      .parse(await published.json());
    expect(receipt.data.referral.url).toBe(referralUrl);
    expect(receipt.data.referral.message).toContain(referralUrl);
    const channel = await db
      .select()
      .from(channels)
      .where(eq(channels.spaceId, spaceId))
      .limit(1)
      .then((rows) => rows[0]);
    expect(channel?.versionId).toBe(receipt.data.version.id);
    const served = await fetch(runtime.baseUrl, { headers: { host: hostname.hostname } });
    expect(served.status, await served.clone().text()).toBe(200);
    const servedHtml = await served.text();
    expect(servedHtml).toContain(marker);
    const servedScript = await fetch(new URL("/inert.js", runtime.baseUrl), {
      headers: { host: hostname.hostname },
    });
    expect(servedScript.status).toBe(200);
    expect(await servedScript.text()).toBe(inertScript);
    expect(servedHtml).toContain('<meta name="baked-demo" content="saved">');
    const socialTags = /<meta\b[^>]*\b(?:name|property)="(?:og|twitter):[^>]*>/g;
    const dashboardHeads = await Promise.all(
      ["/account/security", "/device", "/sign-in"].map(async (pathname) => {
        const response = await fetch(new URL(pathname, servingOrigin), {
          headers: { host: hostname.hostname },
        });
        expect(response.status, pathname).toBe(200);
        const servedPage = await response.text();
        expect(servedPage).toContain('<meta name="baked-demo" content="saved">');
        expect(servedPage).toContain('data-spacefast-sdk="v1"');
        expect(servedPage).toContain('<link rel="icon" href="/favicon.svg?v=');
        return servedPage.match(socialTags) ?? [];
      }),
    );
    expect(dashboardHeads).toEqual([[], [], ['<meta property="og:title" content="Sign In">']]);
    const view = new Window({
      url: `https://${hostname.hostname}/`,
      settings: {
        enableJavaScriptEvaluation: true,
        suppressInsecureJavaScriptEnvironmentWarning: true,
        disableJavaScriptFileLoading: true,
      },
    });
    try {
      view.document.write(servedHtml);
      view.eval(inertScript);
      expect(view.document.cookie).toBe("");
      const sdk = view.document.querySelector('script[src*="/__spacefast/sdk.js"]');
      expect(sdk).not.toBeNull();
      const source = sdk?.getAttribute("src");
      if (!source) throw new Error("Published page has no SDK source");
      const sdkResponse = await fetch(new URL(source, runtime.baseUrl), {
        headers: { host: hostname.hostname },
      });
      expect(sdkResponse.status).toBe(200);
      const shadows: ShadowRoot[] = [];
      const attachShadow = view.HTMLElement.prototype.attachShadow;
      view.HTMLElement.prototype.attachShadow = function (options) {
        const shadow = attachShadow.call(this, options);
        shadows.push(shadow);
        return shadow;
      };
      view.eval(await sdkResponse.text());
      await view.happyDOM.whenAsyncComplete();
      expect(view.document.querySelectorAll("#sf-referral")).toHaveLength(1);
      expect(shadows.map((shadow) => shadow.querySelector("a")?.href)).toContain(referralUrl);
    } finally {
      await view.happyDOM.close();
    }
    const refusedForm = new FormData();
    refusedForm.set("spaceId", spaceId);
    refusedForm.set(
      "files",
      new File(
        [
          `${inertScript}\nconst ratio = {...function() {} / (document.cookie = 'private=value; domain=.SPACE.FAST') / 2};`,
        ],
        "app.js",
        {
          type: "text/javascript",
        },
      ),
    );
    const refused = await app.request(publishUrl, {
      method: "POST",
      headers: {
        ...(await agent.sessionHeaders({
          url: publishUrl,
          method: "POST",
          sid,
          sub,
          accessToken: signedIn.access_token,
        })),
        authorization: `DPoP ${signedIn.access_token}`,
        dpop: await agent.proof(publishUrl, "POST", signedIn.access_token),
      },
      body: refusedForm,
    });
    expect(refused.status, await refused.clone().text()).toBe(422);
    expect(refused.headers.get("content-type")).toContain("application/problem+json");
    const problem = z
      .object({
        code: z.literal("shared_apex_cookie_write"),
        pointer: z.literal("/files"),
        details: z.object({
          runtimeDetails: z.object({
            path: z.literal("app.js"),
            line: z.literal(3),
            domain: z.literal("space.fast"),
          }),
        }),
      })
      .parse(await refused.json());
    const review = await db
      .select()
      .from(safetyReviewItems)
      .where(eq(safetyReviewItems.spaceId, spaceId))
      .limit(1)
      .then((rows) => rows[0]);
    expect(review?.category).toBe("privacy_violation");
    expect(review?.detailsJson).toMatchObject({
      engine: "artifact_cookie_literal",
      ...problem.details.runtimeDetails,
    });
    if (!review?.versionId) throw new Error("Refused publish has no review version");
    const failed = await db
      .select()
      .from(versions)
      .where(eq(versions.id, review.versionId))
      .limit(1)
      .then((rows) => rows[0]);
    expect(failed?.status).toBe("failed");
    expect(failed?.failureCode).toBe(problem.code);
    const events = await db
      .select()
      .from(activityEvents)
      .where(eq(activityEvents.spaceId, spaceId));
    expect(
      events
        .filter((event) => event.code === "version.failed")
        .map((event) => event.detailsJson?.errorCode),
    ).toEqual([problem.code]);
    const diagnostic = await db
      .select()
      .from(versionDiagnostics)
      .where(eq(versionDiagnostics.versionId, review.versionId))
      .limit(1)
      .then((rows) => rows[0]);
    expect(diagnostic?.detailsJson).toMatchObject({
      runtimeDetails: problem.details.runtimeDetails,
    });
    const unchanged = await db
      .select()
      .from(channels)
      .where(eq(channels.spaceId, spaceId))
      .limit(1)
      .then((rows) => rows[0]);
    expect(unchanged?.versionId).toBe(receipt.data.version.id);
    // Roll back original source bytes after both the live content and tag settings move.
    const newer = new FormData();
    newer.set("spaceId", spaceId);
    newer.append(
      "files",
      new File([html.replaceAll(marker, "newer-content")], "index.html", { type: "text/html" }),
    );
    newer.append(
      "files",
      new File(['{"meta":{"generate":true}}'], "sf.jsonc", { type: "application/json" }),
    );
    const humanHeaders = {
      cookie: await sessionCookie(user.sessionToken),
      origin: "https://my.sf.localhost",
    };
    const second = await app.request(publishUrl, {
      method: "POST",
      headers: humanHeaders,
      body: newer,
    });
    expect(second.status, await second.clone().text()).toBe(201);
    const newerHtml = await (
      await fetch(runtime.baseUrl, { headers: { host: hostname.hostname } })
    ).text();
    expect(newerHtml).toContain("newer-content");
    expect(newerHtml).toContain('property="og:title"');
    // The released graph changes after the first publish; the restore must
    // serve the graph released now, not the one the version was built with.
    await reseedReleasedTagGraph(
      { setId: tagSetId, tenantId: space.tenantId },
      graphFor("current"),
      {
        sdkRevision: "sdk:saved",
      },
    );
    const rollbackUrl = `${API}/v1/spaces/${spaceId}/versions/${receipt.data.version.id}/promote?async=1`;
    const restore = async (body: { refreshRewrites?: boolean }) => {
      const response = await app.request(rollbackUrl, {
        method: "POST",
        headers: { ...humanHeaders, "content-type": "application/json" },
        body: JSON.stringify(body),
      });
      expect(response.status, await response.clone().text()).toBe(200);
      const result = z
        .object({
          data: z.object({ id: z.string() }),
          operation: z.object({
            id: z.string(),
            kind: z.string(),
            resources: z.array(z.object({ type: z.string(), id: z.string() })),
          }),
        })
        .parse(await response.json());
      const outcome = await runOperationNow({ operationId: result.operation.id });
      const pending = await db
        .select()
        .from(operations)
        .where(eq(operations.id, result.operation.id))
        .limit(1)
        .then((rows) => rows[0]);
      expect(outcome, JSON.stringify(pending)).toBe("succeeded");
      const live = await db
        .select()
        .from(channels)
        .where(eq(channels.spaceId, spaceId))
        .limit(1)
        .then((rows) => rows[0]);
      expect(live?.versionId).toBe(result.data.id);
      const responseHtml = await (
        await fetch(runtime.baseUrl, { headers: { host: hostname.hostname } })
      ).text();
      expect(responseHtml).toContain(marker);
      expect(responseHtml).not.toContain("newer-content");
      expect(responseHtml.match(/data-spacefast-sdk="v1"/g)).toHaveLength(1);
      expect(responseHtml.match(socialTags) ?? []).toEqual([]);
      return { id: result.data.id, operation: result.operation, html: responseHtml };
    };
    const refreshed = await restore({});
    expect(refreshed.id).not.toBe(receipt.data.version.id);
    expect(refreshed.html.match(/name="baked-demo"/g)).toHaveLength(1);
    expect(refreshed.html).toContain('name="baked-demo" content="current"');
    expect(refreshed.html).not.toContain('content="saved"');
    // Exact restoration uses the existing pointer-promotion job, without recompiling the saved version.
    const exact = await restore({ refreshRewrites: false });
    expect(exact.id).toBe(receipt.data.version.id);
    expect(exact.operation.kind).toBe("version_promote_live");
    expect(exact.operation.resources).toContainEqual({
      type: "version",
      id: receipt.data.version.id,
    });
    expect(exact.html).toContain('<meta name="baked-demo" content="saved">');
    expect(exact.html).not.toContain('name="baked-demo" content="current"');
    expect(exact.html).toBe(servedHtml);
  } finally {
    globalThis.fetch = originalFetch;
    runtime?.stop();
    agent.restore();
    await db.delete(authSessions).where(eq(authSessions.clientId, agent.clientId));
    await db.delete(authGrants).where(eq(authGrants.clientId, agent.clientId));
    await db.delete(authOAuthConsents).where(eq(authOAuthConsents.clientId, agent.clientId));
    await db
      .delete(authOAuthClientResources)
      .where(eq(authOAuthClientResources.clientId, agent.clientId));
    await db.delete(authOAuthClients).where(eq(authOAuthClients.clientId, agent.clientId));
    if (spaceId) {
      await db.delete(safetyReviewItems).where(eq(safetyReviewItems.spaceId, spaceId));
      await db.delete(runtimeBoxes).where(eq(runtimeBoxes.spaceId, spaceId));
      await db.delete(spaceHostnames).where(eq(spaceHostnames.spaceId, spaceId));
      await db.delete(spaces).where(eq(spaces.id, spaceId));
    }
    await cleanupSessionUser(user);
    await cleanupTeam(teamId);
  }
}, 60_000);
