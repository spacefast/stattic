// Native (Rust) finalize path: publish -> finalize -> serve driven entirely by
// the stattic-runtime-compiler binary, fail-closed 503 when the binary is
// missing, process timeout reaping, and replacement move-aside/restore.
import { afterAll, beforeAll, expect, test } from "bun:test";
import { createHash } from "node:crypto";
import {
  chmodSync,
  existsSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from "node:fs";
import path from "node:path";

import { z } from "zod";

import { runtimeVersionFinalizeResponseSchema } from "../../packages/common/src/contracts/runtime-api.ts";
import {
  createDeclaredSession,
  deploy,
  errorCode,
  finalize,
  finalizeRaw,
  get,
  journalRecords,
  publicAccessConfig,
  readBlob,
  responseEntry,
  type Runtime,
  startRuntime,
  uploadSessionBlobs,
  versionRoot,
} from "./harness.ts";
import { runtimeBinaryPath } from "./runtime-native-binary.ts";

const RUNTIME_ENGINE = path.resolve(import.meta.dir, "../engine");
const HOST = "native-finalize.test";

let rt: Runtime;
let rtMissing: Runtime;
let runtimePath: string;
let wrapperRoot: string;
let wrapperPath: string;
let failMarkerPath: string;
let probePath: string;

/**
 * What a published version answers with at `key`, read through the v4 artifact
 * chain: root.json -> root-<h16>.php -> responses-<h16>.php -> the CAS blob the
 * entry names (contracts §2/§5). Version trees hold no bytes, so this is how a
 * test proves which bytes a version owns.
 */
function publishedBody(spaceId: string, versionId: string, key: string): string | null {
  const sha = responseEntry(rt, spaceId, versionId, key)?.b;
  if (typeof sha !== "string") return null;
  return readBlob(rt, spaceId, sha)?.toString("utf8") ?? null;
}

beforeAll(async () => {
  runtimePath = runtimeBinaryPath();

  // Wrapper binary: passes through to the real compiler unless the fail marker
  // exists. On a forced failure it records whether the version dir named in the
  // marker existed at invocation time, which is the observable proof that PHP
  // moved the previous version aside before starting the binary.
  const bunPath = Bun.which("bun") ?? "/usr/bin/env bun";
  wrapperRoot = path.join(
    "/tmp",
    `stattic-native-finalize-${Date.now()}-${Math.random().toString(16).slice(2)}`,
  );
  wrapperPath = path.join(wrapperRoot, "compiler-wrapper.mjs");
  failMarkerPath = path.join(wrapperRoot, "fail-marker");
  probePath = path.join(wrapperRoot, "probe.json");
  await Bun.$`mkdir -p ${wrapperRoot}`;
  writeFileSync(
    wrapperPath,
    `#!${bunPath}
import { existsSync, readFileSync, writeFileSync } from "node:fs";
import { spawnSync } from "node:child_process";
if (existsSync(${JSON.stringify(failMarkerPath)})) {
  const [versionDir, mode] = readFileSync(${JSON.stringify(failMarkerPath)}, "utf8").trim().split("\\n");
  writeFileSync(
    ${JSON.stringify(probePath)},
    JSON.stringify({ versionDirExists: existsSync(versionDir) }),
  );
  const outputIndex = process.argv.indexOf("--output");
  if (outputIndex < 0 || !process.argv[outputIndex + 1]) process.exit(3);
  if (mode === "disk-full") {
    // The real binary on a full disk: --output cannot be written either, so
    // the envelope rides its one marked stderr line.
    process.stderr.write(
      "stattic-runtime-finalize-error: " +
        JSON.stringify({
          format: "stattic.runtime.finalize.error.v2",
          code: "runtime_storage_full",
          message: "The site's disk is full.",
          details: { path: versionDir, error: "No space left on device (os error 28)" },
        }) +
        "\\nstattic-runtime: No space left on device (os error 28)\\n",
    );
    process.exit(2);
  }
  writeFileSync(
    process.argv[outputIndex + 1],
    JSON.stringify({
      format: "stattic.runtime.finalize.error.v2",
      code: "native_test_failure",
      message: "Forced by the native test wrapper.",
      details: {},
    }),
  );
  process.stderr.write("native test wrapper forced a structured failure\\n");
  process.exit(2);
}
const result = spawnSync(${JSON.stringify(runtimePath)}, process.argv.slice(2), { stdio: "inherit" });
process.exit(result.status ?? 1);
`,
  );
  chmodSync(wrapperPath, 0o755);

  rt = await startRuntime({
    env: {
      SPACEFAST_RUNTIME_BIN: wrapperPath,
    },
  });
  rtMissing = await startRuntime({
    env: {
      SPACEFAST_RUNTIME_BIN: path.join(wrapperRoot, "does-not-exist"),
    },
  });
}, 300_000);

afterAll(() => {
  rt?.stop();
  rtMissing?.stop();
  if (wrapperRoot) {
    rmSync(wrapperRoot, { recursive: true, force: true });
  }
});

test("native finalize publishes and serves a site end to end", async () => {
  const sourceFiles = {
    "index.html":
      '<!--#include virtual="/parts/header-shared.html" --><main>native home</main><!--#include virtual="/parts/footer.html" -->\n',
    "docs/guide.html":
      '<!--#include virtual="/parts/header-shared.html" --><main>guide</main><!--#include virtual="/parts/footer.html" -->\n',
    "parts/header-shared.html": "<header><h1>shared one</h1></header>",
    "parts/footer.html": "<footer>kept</footer>",
    "parts/public.html": '<main>ordinary public page</main>\n<!--#include file="footer.html" -->\n',
    "assets/site.css": "main{color:blue}\n",
    _redirects: "/old /docs/guide.html 301\n",
  };
  await deploy(rt, {
    spaceId: "spc_native",
    versionId: "ver_native_1",
    metadata: { mode: "website", title: "Native Finalize" },
    files: sourceFiles,
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website", site_title: "Native Finalize" }),
      production_hostnames: [HOST],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  const home = await get(rt, HOST, "/");
  expect(home.status).toBe(200);
  const firstHome =
    "<header><h1>shared one</h1></header><main>native home</main><footer>kept</footer>\n";
  expect(await home.text()).toBe(firstHome);

  const guide = await get(rt, HOST, "/docs/guide");
  expect(guide.status).toBe(200);
  const firstGuide =
    "<header><h1>shared one</h1></header><main>guide</main><footer>kept</footer>\n";
  expect(await guide.text()).toBe(firstGuide);
  expect((await get(rt, HOST, "/parts/header-shared.html")).status).toBe(404);
  const publicPart = await get(rt, HOST, "/parts/public");
  expect(publicPart.status).toBe(200);
  expect(await publicPart.text()).toBe(sourceFiles["parts/public.html"]);
  const css = await get(rt, HOST, "/assets/site.css");
  expect(css.status).toBe(200);
  expect(await css.text()).toBe(sourceFiles["assets/site.css"]);

  // `_redirects` is compiled by the Rust finalizer and enforced when serving.
  const redirect = await get(rt, HOST, "/old");
  expect(redirect.status).toBe(301);
  expect(redirect.headers.get("location")).toBe("/docs/guide.html");

  const missing = await get(rt, HOST, "/nope");
  expect(missing.status).toBe(404);

  const finalized = journalRecords(rt).findLast(
    (event) => event.event === "version_finalized" && event.version_id === "ver_native_1",
  );
  expect(finalized).toMatchObject({
    space_id: "spc_native",
    version_id: "ver_native_1",
    route_name: "production",
  });

  const nextFiles = {
    ...sourceFiles,
    "parts/header-shared.html": "<header><h1>shared two</h1></header>",
  };
  const next = await createDeclaredSession(rt, "spc_native", "ver_native_2", nextFiles);
  await uploadSessionBlobs(rt, next, nextFiles);
  const nextResponse = await finalize(rt, "spc_native", "ver_native_2", {
    upload_id: next.uploadId,
    // The finalizer needs this independently of activation: it reads the two
    // immutable catalogs and returns the changelog counts to the control plane.
    previous_version_id: "ver_native_1",
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website", site_title: "Native Finalize" }),
      previous_version_id: "ver_native_1",
      production_hostnames: [HOST],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  expect(nextResponse.status).toBe(200);
  const nextReceipt = runtimeVersionFinalizeResponseSchema.parse(await nextResponse.json());
  expect(nextReceipt.delta).toEqual({
    added: 0,
    changed: 1,
    removed: 0,
    base_version_id: "ver_native_1",
  });

  const updatedHome = await get(rt, HOST, "/");
  expect(updatedHome.status).toBe(200);
  expect(await updatedHome.text()).toBe(firstHome.replace("shared one", "shared two"));
  const updatedGuide = await get(rt, HOST, "/docs/guide");
  expect(updatedGuide.status).toBe(200);
  expect(await updatedGuide.text()).toBe(firstGuide.replace("shared one", "shared two"));
  const unchangedPublicPart = await get(rt, HOST, "/parts/public");
  expect(unchangedPublicPart.status).toBe(200);
  expect(await unchangedPublicPart.text()).toBe(sourceFiles["parts/public.html"]);
  expect(publishedBody("spc_native", "ver_native_1", "/")).toBe(firstHome);
  expect(publishedBody("spc_native", "ver_native_1", "/docs/guide.html")).toBe(firstGuide);
});

// The space card addresses this path on the version's own public URL, so it
// must be a path the version SERVES publicly. The finalizer picks it once from
// the catalog; the control plane stores what it is told.
test("finalize names the public card image and the favicon shown on sign-in", async () => {
  const files = {
    ".hidden/cover.png": "private cover bytes\n",
    "favicon.ico": "authored icon bytes\n",
    "assets/logo.png": "public logo bytes\n",
    "assets/zzz.png": "second image\n",
    "index.html":
      '<html><head><base href="/assets/"><link rel="icon" href="zzz.png?v=2&amp;locale=en"></head><body>gallery</body></html>',
  };
  const session = await createDeclaredSession(rt, "spc_preview", "ver_preview_1", files);
  await uploadSessionBlobs(rt, session, files);
  const response = await finalize(rt, "spc_preview", "ver_preview_1", {
    upload_id: session.uploadId,
  });
  expect(response.status).toBe(200);
  // Parsed through the control plane's own contract, so the receipt is checked
  // against the shape its consumer requires.
  const body = runtimeVersionFinalizeResponseSchema.parse(await response.json());
  // Not `.hidden/cover.png`, which sorts first but is never served, and not
  // `assets/zzz.png`, which is an image but not the first one.
  expect(body.preview_image_path).toBe("assets/logo.png");
  expect(body.favicon).toBe("/assets/zzz.png?v=2&locale=en");
  // Stage telemetry describes the RUN, so it cannot be read back from immutable
  // metadata. It rides the native finalizer's envelope through PHP untouched.
  expect(body.telemetry?.stagedFiles).toBe(Object.keys(files).length);
  expect(body.telemetry?.skippedFiles).toBe(0);

  const textOnly = {
    "index.html": "<h1>no public pictures</h1>\n",
    "favicon.ico": "private artwork",
  };
  const plain = await createDeclaredSession(rt, "spc_preview", "ver_preview_2", textOnly);
  await uploadSessionBlobs(rt, plain, textOnly);
  const plainResponse = await finalize(rt, "spc_preview", "ver_preview_2", {
    upload_id: plain.uploadId,
    serving: { config: {}, private_sources: ["favicon.ico"] },
  });
  expect(plainResponse.status).toBe(200);
  const privateReceipt = runtimeVersionFinalizeResponseSchema.parse(await plainResponse.json());
  expect(privateReceipt.preview_image_path).toBeNull();
  expect(privateReceipt.favicon).toBeNull();
});

test("missing binary fails closed with 503 and builds nothing", async () => {
  const spaceId = "spc_native_missing";
  const versionId = "ver_native_missing_1";
  const response = await finalizeRaw(
    rtMissing,
    spaceId,
    versionId,
    { "index.html": "<h1>never built</h1>\n" },
    {},
  );
  expect(response.status).toBe(503);
  expect(await errorCode(response)).toBe("finalize_unavailable");
  // Fail closed means no PHP fallback: no version root, so nothing to serve
  // and nothing that reads as finalized (root.json is the finalized marker).
  expect(existsSync(versionRoot(rtMissing, spaceId, versionId))).toBe(false);
});

test("timed-out native child is killed and reaped within the deadline", () => {
  const sleeperPath = path.join(wrapperRoot, "sleeper.sh");
  writeFileSync(sleeperPath, "#!/bin/sh\nexec sleep 60\n");
  chmodSync(sleeperPath, 0o755);
  const started = Date.now();
  const probe = Bun.spawnSync({
    cmd: [
      "php",
      "-r",
      [
        `require ${JSON.stringify(path.join(RUNTIME_ENGINE, "shared/native-process.php"))};`,
        `$result = _stattic_runtime_run_subprocess([${JSON.stringify(sleeperPath)}], null, null, sys_get_temp_dir(), 1000);`,
        "echo json_encode([$result['exitCode'], $result['timedOut']]);",
      ].join(" "),
    ],
    stdout: "pipe",
    stderr: "pipe",
  });
  const elapsedMs = Date.now() - started;
  expect(probe.exitCode).toBe(0);
  const [exitCode, timedOut] = JSON.parse(probe.stdout.toString()) as [number, boolean];
  expect(timedOut).toBe(true);
  expect(exitCode).not.toBe(0);
  // The 60s sleeper was killed and reaped at the 1s deadline: the call returned
  // as soon as the child was gone, not when the sleep finished.
  expect(elapsedMs).toBeLessThan(10_000);
});

test("a finalize failure moves an existing version aside and restores it", async () => {
  const spaceId = "spc_native_replace";
  const versionId = "ver_native_replace_1";
  const replacementFiles = { "index.html": "<h1>replacement</h1>\n" };

  const session = await createDeclaredSession(rt, spaceId, versionId, replacementFiles);
  await uploadSessionBlobs(rt, session, replacementFiles);

  // Model a directory left at this immutable version coordinate before the
  // upload session commits. Finalize must move it aside while the compiler
  // runs so a failed attempt can restore it intact.
  const root = versionRoot(rt, spaceId, versionId);
  mkdirSync(root, { recursive: true });
  const partialMarker = path.join(root, "partial-marker");
  writeFileSync(partialMarker, "prior partial finalize\n");

  // A full disk cannot take the error file either: the stderr envelope still
  // names the cause, and the version is restored the same way.
  writeFileSync(failMarkerPath, `${root}\ndisk-full`);
  try {
    const full = await finalize(rt, spaceId, versionId, { upload_id: session.uploadId });
    expect(full.status).toBe(422);
    expect(await errorCode(full)).toBe("runtime_storage_full");
  } finally {
    rmSync(failMarkerPath, { force: true });
  }
  expect(readFileSync(partialMarker, "utf8")).toBe("prior partial finalize\n");

  // Force the binary to fail; it records whether the version dir was present
  // when it started.
  rmSync(probePath, { force: true });
  writeFileSync(failMarkerPath, root);
  try {
    const failed = await finalize(rt, spaceId, versionId, { upload_id: session.uploadId });
    expect(failed.status).toBe(422);
    expect(await errorCode(failed)).toBe("native_test_failure");
  } finally {
    rmSync(failMarkerPath, { force: true });
  }
  // PHP moved the previous immutable version aside before invoking the binary.
  const probe = JSON.parse(readFileSync(probePath, "utf8")) as { versionDirExists: boolean };
  expect(probe.versionDirExists).toBe(false);
  // The failure restored the directory and left no backup or quarantine debris.
  // This test owns only the move-aside and restore seam.
  expect(readFileSync(partialMarker, "utf8")).toBe("prior partial finalize\n");
  const siblings = readdirSync(path.dirname(root));
  expect(siblings.some((name) => name.includes(".rust-previous"))).toBe(false);
  expect(siblings.some((name) => name.includes(".rust-failed"))).toBe(false);
});

test("secret_detected refuses publish with redacted details, releases the session pin, and never deletes CAS blobs", async () => {
  const spaceId = "spc_native_secret_reject";
  const safeHtml = "<!doctype html><p>safe v1</p>\n";
  const safeSha = createHash("sha256").update(safeHtml).digest("hex");

  // Commit v1 so safeSha is referenced by an existing version.
  await deploy(rt, {
    spaceId,
    versionId: "ver_secret_v1",
    metadata: { mode: "website" },
    files: { "index.html": safeHtml },
  });

  // Upload v2 carrying a Tier-1 GitHub PAT alongside the existing safe blob.
  const secretToken = ["ghp_", "9kX7mQ2vR8pL4nW6tY1zB5cJ3hF0dS8uE2qA"].join("");
  const leakedJs = `const gh = "${secretToken}";\n`;
  const leakedSha = createHash("sha256").update(leakedJs).digest("hex");

  const session = await createDeclaredSession(rt, spaceId, "ver_secret_v2", {
    "index.html": safeHtml,
    "app.js": leakedJs,
  });
  await uploadSessionBlobs(rt, session, {
    "index.html": safeHtml,
    "app.js": leakedJs,
  });

  const spaceDir = path.dirname(path.dirname(versionRoot(rt, spaceId, "ver_secret_v2")));
  const pinPath = path.join(spaceDir, "pins", `publish-${session.uploadId}.json`);
  const safeBlobPath = path.join(spaceDir, "blobs", safeSha.slice(0, 2), safeSha);
  const leakedBlobPath = path.join(spaceDir, "blobs", leakedSha.slice(0, 2), leakedSha);
  expect(existsSync(pinPath)).toBe(true);
  expect(existsSync(safeBlobPath)).toBe(true);
  expect(existsSync(leakedBlobPath)).toBe(true);

  const response = await finalize(rt, spaceId, "ver_secret_v2", { upload_id: session.uploadId });
  expect(response.status).toBe(422);
  const body = await response.text();
  expect(body).not.toContain(secretToken);
  const parsed = z
    .object({
      code: z.string(),
      details: z.object({
        ruleId: z.string(),
        path: z.string(),
        line: z.number().int().positive(),
        fingerprint: z.string().min(1),
      }),
    })
    .parse(JSON.parse(body));
  expect(parsed.code).toBe("secret_detected");
  expect(parsed.details.ruleId).toBe("github-pat");
  expect(parsed.details.path).toBe("app.js");
  expect(parsed.details.line).toBe(1);
  expect(parsed.details.fingerprint.length).toBeGreaterThan(0);

  // Version is not committed, session pin is dropped, and runtime never deletes CAS blobs directly.
  expect(existsSync(versionRoot(rt, spaceId, "ver_secret_v2"))).toBe(false);
  expect(existsSync(pinPath)).toBe(false);
  expect(existsSync(safeBlobPath)).toBe(true);
  expect(existsSync(leakedBlobPath)).toBe(true);
});
