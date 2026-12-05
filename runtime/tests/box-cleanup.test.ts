import { afterAll, beforeAll, expect, test } from "bun:test";
import {
  existsSync,
  linkSync,
  lstatSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  readlinkSync,
  realpathSync,
  rmSync,
  symlinkSync,
  utimesSync,
  writeFileSync,
} from "node:fs";
import path from "node:path";

import { z } from "zod";

import { runtimeSpaceCleanupResponseSchema } from "@spacefast/common/contracts/runtime-api";
import { runtimeStorageObjectSchema } from "@spacefast/common/contracts/runtime-storage";

import {
  api,
  apiJson,
  deploy,
  errorCode,
  get,
  managementToken,
  PHP_BINARY,
  publicAccessConfig,
  readBlob,
  responseEntry,
  runtimeHttpPath,
  sha256,
  startRuntime,
  storagePath,
  uploadToken,
  versionRoot,
  type Runtime,
} from "./harness.ts";

const MANAGEMENT_PHP = path.resolve(import.meta.dir, "../engine/admin/management.php");

let rt: Runtime;
let seq = 0;

beforeAll(async () => {
  rt = await startRuntime();
});

afterAll(() => rt?.stop());

function nextId(prefix: string): string {
  seq += 1;
  return `${prefix}_${seq}`;
}

function hostFor(spaceId: string): string {
  return `${spaceId.replaceAll("_", "-")}.test`;
}

function writeSpaceBlob(runtime: Runtime, spaceId: string, body: string) {
  const sha = sha256(body);
  const file = storagePath(runtime, "spaces", spaceId, "blobs", sha.slice(0, 2), sha);
  mkdirSync(path.dirname(file), { recursive: true });
  writeFileSync(file, body);
  // Mimic _stattic_stamp_content_mtime: old content-derived mtime in the 1990s.
  const oldDate = new Date("1995-05-01T00:00:00Z");
  utimesSync(file, oldDate, oldDate);
  return { sha, file };
}

function backdate(filePath: string, secondsAgo: number): void {
  const when = new Date(Date.now() - secondsAgo * 1000);
  utimesSync(filePath, when, when);
}

async function cleanupSpace(
  runtime: Runtime,
  spaceId: string,
  body: { dry_run?: boolean; grace_seconds?: number },
) {
  const raw = await apiJson<unknown>(
    runtime,
    "POST",
    `/__spacefast/api.php/spaces/${spaceId}/cleanup`,
    "cleanup_space_garbage",
    { space_id: spaceId },
    body,
    200,
  );
  return runtimeSpaceCleanupResponseSchema.parse(raw);
}

test("dry run previews without deleting, real run cleans Space-scoped garbage, and all safety invariants survive", async () => {
  const spaceId = nextId("spc_cleanup_full");
  const otherSpaceId = nextId("spc_cleanup_other");
  const versionRetired = nextId("ver_cleanup_retired");
  const versionLive = nextId("ver_cleanup_live");
  const host = hostFor(spaceId);

  const retiredBody = "retired-version-body-preserved\n".repeat(40);
  const liveBody = "live-version-body-preserved\n".repeat(40);
  const privateBody = "private-source-file-preserved\n";
  const privateSha = sha256(privateBody);

  await deploy(rt, {
    spaceId,
    versionId: versionRetired,
    files: {
      "index.html": "<html><body>retired</body></html>",
      "assets/retired.txt": retiredBody,
    },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website" }),
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  await deploy(rt, {
    spaceId,
    versionId: versionLive,
    files: {
      "index.html": "<html><body>live</body></html>",
      "assets/live.txt": liveBody,
      "docs/guide.txt": "listing-entry",
      ".hidden/notes.txt": privateBody,
    },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website" }),
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  // Retire the older version via tombstone; its directory & blobs must remain intact.
  const tombstoned = await api(
    rt,
    "PUT",
    `/__spacefast/api.php/spaces/${spaceId}/tombstones`,
    "update_tombstones",
    { space_id: spaceId },
    { mode: "add", hostnames: [`old.${host}`], reason: "version_deleted" },
  );
  expect(tombstoned.status).toBe(200);
  await tombstoned.arrayBuffer();

  const retiredSha = String(responseEntry(rt, spaceId, versionRetired, "/assets/retired.txt")?.b);
  const liveSha = String(responseEntry(rt, spaceId, versionLive, "/assets/live.txt")?.b);
  const listingEntry = responseEntry(rt, spaceId, versionLive, "/docs");
  const listingSha = z.string().safeParse(listingEntry?.b).data ?? null;

  // 1. User upload object (uploads/objects/*.json) -> blob must survive.
  const uploadBody = "owner-uploaded-object-preserved";
  const uploadRes = await fetch(
    `${rt.baseUrl}${runtimeHttpPath(`/__spacefast/api.php/spaces/${spaceId}/storage`)}`,
    {
      method: "POST",
      headers: {
        "content-type": "text/plain",
        authorization: `Bearer ${managementToken("storage_upload", { space_id: spaceId, storage_uploader_id: "owner-1" })}`,
      },
      body: uploadBody,
    },
  );
  expect(uploadRes.status).toBe(201);
  const uploadObj = runtimeStorageObjectSchema.parse(await uploadRes.json());

  // 2. Paid commerce asset (commerce-assets/*.json) -> blob must survive even without uploads/objects copy.
  const commerceBody = "paid-commerce-asset-preserved";
  const commerceRes = await fetch(
    `${rt.baseUrl}${runtimeHttpPath(`/__spacefast/api.php/spaces/${spaceId}/storage/commerce`)}`,
    {
      method: "POST",
      headers: {
        "content-type": "text/plain",
        authorization: `Bearer ${managementToken("storage_upload_commerce", { space_id: spaceId, storage_uploader_id: "owner-1" })}`,
      },
      body: commerceBody,
    },
  );
  expect(commerceRes.status).toBe(201);
  const commerceObj = runtimeStorageObjectSchema.parse(await commerceRes.json());
  await apiJson(
    rt,
    "POST",
    `/__spacefast/api.php/spaces/${spaceId}/storage/commerce/${commerceObj.id}/retain`,
    "storage_retain_commerce",
    { space_id: spaceId, storage_object_id: commerceObj.id },
    { sha256: commerceObj.sha256 },
  );
  rmSync(storagePath(rt, "spaces", spaceId, "uploads", "objects", `${commerceObj.id}.json`), {
    force: true,
  });

  // 3. Active publish session -> session, pin, and blob must survive.
  const activeSessionBlob = writeSpaceBlob(rt, spaceId, "active-publish-session-blob");
  const activeSessionCreated = await apiJson<{ upload_id: string }>(
    rt,
    "POST",
    `/__spacefast/api.php/spaces/${spaceId}/versions`,
    "create_version",
    { space_id: spaceId },
    {
      version_id: nextId("ver_active_upload"),
      retention: "none",
      files: [{ path: "active.txt", size: 27, sha256: activeSessionBlob.sha }],
    },
    201,
  );
  const activeSessionPath = storagePath(
    rt,
    "spaces",
    spaceId,
    "publish-sessions",
    `${activeSessionCreated.upload_id}.json`,
  );

  // 4. Standalone active pin -> blob must survive.
  const activePinBlob = writeSpaceBlob(rt, spaceId, "active-standalone-pin-blob");
  const pinsDir = storagePath(rt, "spaces", spaceId, "pins");
  mkdirSync(pinsDir, { recursive: true });
  writeFileSync(
    path.join(pinsDir, "manual-active-pin.json"),
    JSON.stringify({
      shas: [activePinBlob.sha],
      expires_at: new Date(Date.now() + 3600_000).toISOString(),
    }),
  );

  // --- Seed Space-scoped garbage across all 5 categories + cross-Space isolation fixtures ---

  // Category 1: Space-tagged blob_staging (`space+<spaceId>+*.tmp`)
  const blobStagingDir = storagePath(rt, "runtime", "blob-staging");
  mkdirSync(blobStagingDir, { recursive: true });
  const staleOwnStaging = path.join(blobStagingDir, `space+${spaceId}+blob+stale.tmp`);
  const freshOwnStaging = path.join(blobStagingDir, `space+${spaceId}+blob+fresh.tmp`);
  const untaggedStaging = path.join(blobStagingDir, "blob-untagged-global.tmp");
  const otherSpaceStaging = path.join(blobStagingDir, `space+${otherSpaceId}+blob+stale.tmp`);
  const lockStaging = path.join(blobStagingDir, "staging.lock");
  const dotStaging = path.join(blobStagingDir, ".keep");
  writeFileSync(staleOwnStaging, "stale-own-staging-bytes");
  backdate(staleOwnStaging, 7200);
  writeFileSync(freshOwnStaging, "fresh-own-staging-bytes");
  writeFileSync(untaggedStaging, "untagged-must-survive");
  backdate(untaggedStaging, 7200);
  writeFileSync(otherSpaceStaging, "other-space-staging-must-survive");
  backdate(otherSpaceStaging, 7200);
  writeFileSync(lockStaging, "");
  backdate(lockStaging, 7200);
  writeFileSync(dotStaging, "dot");
  backdate(dotStaging, 7200);

  // Set fresh staging/finalizer mtimes slightly into the future before zero-grace checks
  // so crossing a wall-clock second boundary never makes the test flaky.
  const futureDate = new Date(Date.now() + 60_000);
  utimesSync(freshOwnStaging, futureDate, futureDate);

  // Category 2: Space-scoped finalizer_inputs
  const finalizerDir = storagePath(rt, "runtime", "finalizer-inputs");
  mkdirSync(finalizerDir, { recursive: true });
  const staleOwnInput = path.join(finalizerDir, "upl_stale-own-abcdef.json");
  const staleOwnOutput = path.join(finalizerDir, "upl_stale-own-abcdef.json.output.json");
  const freshOwnInput = path.join(finalizerDir, "upl_fresh-own-123456.json");
  const staleOtherInput = path.join(finalizerDir, "upl_stale-other-999999.json");
  const staleUnownedInput = path.join(finalizerDir, "upl_stale-unowned.json");
  const lockInput = path.join(finalizerDir, "fin.lock");
  writeFileSync(staleOwnInput, JSON.stringify({ spaceId, stale: true }));
  writeFileSync(staleOwnOutput, JSON.stringify({ spaceId, stale: true }));
  backdate(staleOwnInput, 7200);
  backdate(staleOwnOutput, 7200);
  writeFileSync(freshOwnInput, JSON.stringify({ spaceId, fresh: true }));
  utimesSync(freshOwnInput, futureDate, futureDate);
  writeFileSync(staleOtherInput, JSON.stringify({ spaceId: otherSpaceId, stale: true }));
  backdate(staleOtherInput, 7200);
  writeFileSync(staleUnownedInput, "{corrupt-unowned");
  backdate(staleUnownedInput, 7200);
  writeFileSync(lockInput, "");
  backdate(lockInput, 7200);

  // Category 3: interrupted_versions
  const versionsDir = storagePath(rt, "spaces", spaceId, "versions");
  const failedDir = path.join(versionsDir, ".ver_failed_1.rust-failed-deadbeef");
  const finalizingDir = path.join(versionsDir, ".ver_stuck_1.rust-finalizing");
  const finalizedPreviousDir = path.join(versionsDir, `.${versionLive}.rust-previous`);
  const orphanPreviousDir = path.join(versionsDir, ".ver_orphan_prev.rust-previous");
  const orphanPreviousBlob = writeSpaceBlob(rt, spaceId, "orphan-rust-previous-blob-preserved");
  mkdirSync(failedDir, { recursive: true });
  const failedUniqueBytes = '{"failed":true}';
  writeFileSync(path.join(failedDir, "partial.json"), failedUniqueBytes);
  // Add a hardlinked CAS blob inside failedDir: its bytes must NOT inflate reclaimable bytes.
  const liveBlobPath = storagePath(rt, "spaces", spaceId, "blobs", liveSha.slice(0, 2), liveSha);
  linkSync(liveBlobPath, path.join(failedDir, "hardlinked-live.bin"));
  mkdirSync(finalizingDir, { recursive: true });
  const finalizingUniqueBytes = '{"finalizing":true}';
  writeFileSync(path.join(finalizingDir, "partial.json"), finalizingUniqueBytes);
  mkdirSync(finalizedPreviousDir, { recursive: true });
  const previousUniqueBytes = '{"superseded":true}';
  writeFileSync(path.join(finalizedPreviousDir, "old.json"), previousUniqueBytes);
  mkdirSync(orphanPreviousDir, { recursive: true });
  writeFileSync(
    path.join(orphanPreviousDir, "metadata.json"),
    JSON.stringify({ orphanSha: orphanPreviousBlob.sha }),
  );
  const expectedInterruptedUniqueBytes =
    Buffer.byteLength(failedUniqueBytes) +
    Buffer.byteLength(finalizingUniqueBytes) +
    Buffer.byteLength(previousUniqueBytes);

  // Category 4: expired_publish_sessions
  const sessionsDir = storagePath(rt, "spaces", spaceId, "publish-sessions");
  const indexDir = storagePath(rt, "spaces", spaceId, "publish-session-index");
  mkdirSync(sessionsDir, { recursive: true });
  mkdirSync(indexDir, { recursive: true });

  // 4a. Old expired session (> 2 hours old) with matching pin & matching index pointer -> DELETED.
  const expiredUploadId = nextId("upl_expired");
  const expiredVersionId = nextId("ver_expired");
  const expiredOnlyBlob = writeSpaceBlob(rt, spaceId, "expired-session-only-blob");
  const expiredSessionPath = path.join(sessionsDir, `${expiredUploadId}.json`);
  const expiredPinPath = path.join(pinsDir, `publish-${expiredUploadId}.json`);
  const expiredIndexPath = path.join(indexDir, `${expiredVersionId}.json`);
  const expiredIso = new Date(Date.now() - 7200_000).toISOString();
  const expiredSessionContent = JSON.stringify({
    upload_id: expiredUploadId,
    space_id: spaceId,
    version_id: expiredVersionId,
    manifest: [{ path: "old.txt", size: 25, sha256: expiredOnlyBlob.sha }],
    accepted: { [expiredOnlyBlob.sha]: 25 },
    created_at: expiredIso,
    expires_at: expiredIso,
    released_at: expiredIso,
  });
  const expiredPinContent = JSON.stringify({ shas: [expiredOnlyBlob.sha], expires_at: expiredIso });
  const expiredIndexContent = JSON.stringify({
    upload_id: expiredUploadId,
    expires_at: expiredIso,
  });
  writeFileSync(expiredSessionPath, expiredSessionContent);
  backdate(expiredSessionPath, 7200);
  writeFileSync(expiredPinPath, expiredPinContent);
  backdate(expiredPinPath, 7200);
  writeFileSync(expiredIndexPath, expiredIndexContent);
  backdate(expiredIndexPath, 7200);

  // 4b. Old expired session whose version-index was superseded by a NEWER upload_id ->
  //     session deleted, NEWER version-index pointer MUST remain untouched!
  const supersededUploadId = nextId("upl_superseded_old");
  const newerUploadId = nextId("upl_superseded_new");
  const sharedVersionId = nextId("ver_shared_idx");
  const supersededSessionPath = path.join(sessionsDir, `${supersededUploadId}.json`);
  const sharedIndexPath = path.join(indexDir, `${sharedVersionId}.json`);
  const supersededSessionContent = JSON.stringify({
    upload_id: supersededUploadId,
    space_id: spaceId,
    version_id: sharedVersionId,
    manifest: [],
    accepted: {},
    created_at: expiredIso,
    expires_at: expiredIso,
  });
  writeFileSync(supersededSessionPath, supersededSessionContent);
  backdate(supersededSessionPath, 7200);
  const newerIndexContent = JSON.stringify({
    upload_id: newerUploadId,
    expires_at: new Date(Date.now() + 3600_000).toISOString(),
  });
  writeFileSync(sharedIndexPath, newerIndexContent);

  // 4c. Recently released session (30s ago, within 1200s upload credential TTL) -> MUST SURVIVE even under grace_seconds: 0!
  const recentlyReleasedUploadId = nextId("upl_recent_rel");
  const recentlyReleasedPath = path.join(sessionsDir, `${recentlyReleasedUploadId}.json`);
  const recentIso = new Date(Date.now() - 30_000).toISOString();
  writeFileSync(
    recentlyReleasedPath,
    JSON.stringify({
      upload_id: recentlyReleasedUploadId,
      space_id: spaceId,
      version_id: nextId("ver_recent_rel"),
      manifest: [],
      accepted: {},
      created_at: recentIso,
      expires_at: recentIso,
      released_at: recentIso,
    }),
  );
  backdate(recentlyReleasedPath, 30);

  // Category 5: unreferenced_blobs (with old mtime=1995, fresh ctime=now)
  const unrefBlob = writeSpaceBlob(rt, spaceId, "truly-unreferenced-cas-blob-payload");
  const hardlinkedBlob = writeSpaceBlob(rt, spaceId, "hardlinked-unreferenced-blob-payload");
  const hardlinkAnchor = storagePath(rt, "spaces", spaceId, "hardlink-anchor.bin");
  linkSync(hardlinkedBlob.file, hardlinkAnchor);

  // --- Step A: Verify ctime protection (grace_seconds: 60) ---
  // Even though unrefBlob has mtime=1995, its ctime is now -> MUST be skipped!
  const graceCheck = await cleanupSpace(rt, spaceId, { dry_run: true, grace_seconds: 60 });
  expect(graceCheck.dry_run).toBe(true);
  expect(graceCheck.categories.unreferenced_blobs.matched_count).toBe(0);
  expect(graceCheck.categories.unreferenced_blobs.skipped_count).toBeGreaterThanOrEqual(2);
  // Only the 2 old expired sessions (> 2h old) match; the recently released session + 2 finalized sessions are preserved.
  expect(graceCheck.categories.expired_publish_sessions.matched_count).toBe(2);
  // Dry run deletes nothing.
  expect(existsSync(staleOwnStaging)).toBe(true);
  expect(existsSync(staleOwnInput)).toBe(true);
  expect(existsSync(failedDir)).toBe(true);
  expect(existsSync(expiredSessionPath)).toBe(true);
  expect(existsSync(unrefBlob.file)).toBe(true);

  // --- Step B: Dry run with grace_seconds: 0 to preview CAS deletion too ---
  const dryRun = await cleanupSpace(rt, spaceId, { dry_run: true, grace_seconds: 0 });
  expect(dryRun.dry_run).toBe(true);
  expect(dryRun.categories.blob_staging.matched_count).toBe(1);
  expect(dryRun.categories.finalizer_inputs.matched_count).toBe(2);
  expect(dryRun.categories.interrupted_versions.matched_count).toBe(3);
  expect(dryRun.categories.interrupted_versions.skipped_count).toBe(1);
  expect(dryRun.categories.interrupted_versions.bytes).toBe(expectedInterruptedUniqueBytes);
  expect(dryRun.warnings.some((w) => w.includes(".ver_orphan_prev.rust-previous"))).toBe(true);
  // Recently released sessions remain protected by the 1200s credential floor even when grace_seconds === 0!
  expect(dryRun.categories.expired_publish_sessions.matched_count).toBe(2);
  const expectedSessionBytes =
    Buffer.byteLength(expiredSessionContent) +
    Buffer.byteLength(expiredPinContent) +
    Buffer.byteLength(expiredIndexContent) +
    Buffer.byteLength(supersededSessionContent);
  expect(dryRun.categories.expired_publish_sessions.bytes).toBe(expectedSessionBytes);
  expect(dryRun.categories.unreferenced_blobs.matched_count).toBe(2); // unrefBlob + expiredOnlyBlob
  expect(dryRun.totals.deleted_count).toBe(0);

  // Still nothing deleted on dry_run: true!
  expect(existsSync(staleOwnStaging)).toBe(true);
  expect(existsSync(staleOwnInput)).toBe(true);
  expect(existsSync(failedDir)).toBe(true);
  expect(existsSync(expiredSessionPath)).toBe(true);
  expect(existsSync(unrefBlob.file)).toBe(true);

  // --- Step C: Execute real cleanup (dry_run: false, grace_seconds: 0) ---
  const applied = await cleanupSpace(rt, spaceId, { dry_run: false, grace_seconds: 0 });
  expect(applied.dry_run).toBe(false);
  expect(applied.categories.blob_staging.deleted_count).toBe(1);
  expect(applied.categories.finalizer_inputs.deleted_count).toBe(2);
  expect(applied.categories.interrupted_versions.deleted_count).toBe(3);
  expect(applied.categories.interrupted_versions.skipped_count).toBe(1);
  expect(applied.categories.interrupted_versions.bytes).toBe(expectedInterruptedUniqueBytes);
  expect(applied.categories.expired_publish_sessions.deleted_count).toBe(2);
  expect(applied.categories.expired_publish_sessions.bytes).toBe(expectedSessionBytes);
  expect(applied.categories.unreferenced_blobs.deleted_count).toBe(2);
  expect(applied.totals.deleted_count).toBe(applied.totals.matched_count);
  expect(applied.warnings.filter((w) => w.includes(".ver_orphan_prev.rust-previous"))).toHaveLength(
    1,
  );

  // Provable Space-scoped garbage IS deleted:
  expect(existsSync(staleOwnStaging)).toBe(false);
  expect(existsSync(staleOwnInput)).toBe(false);
  expect(existsSync(staleOwnOutput)).toBe(false);
  expect(existsSync(failedDir)).toBe(false);
  expect(existsSync(finalizingDir)).toBe(false);
  expect(existsSync(finalizedPreviousDir)).toBe(false);
  expect(existsSync(expiredSessionPath)).toBe(false);
  expect(existsSync(expiredPinPath)).toBe(false);
  expect(existsSync(expiredIndexPath)).toBe(false);
  expect(existsSync(supersededSessionPath)).toBe(false);
  expect(existsSync(unrefBlob.file)).toBe(false);
  expect(existsSync(expiredOnlyBlob.file)).toBe(false);

  // ALL safety & cross-Space isolation invariants SURVIVED:
  expect(existsSync(freshOwnStaging)).toBe(true);
  expect(existsSync(untaggedStaging)).toBe(true);
  expect(existsSync(otherSpaceStaging)).toBe(true);
  expect(existsSync(lockStaging)).toBe(true);
  expect(existsSync(dotStaging)).toBe(true);
  expect(existsSync(freshOwnInput)).toBe(true);
  expect(existsSync(staleOtherInput)).toBe(true);
  expect(existsSync(staleUnownedInput)).toBe(true);
  expect(existsSync(lockInput)).toBe(true);
  expect(existsSync(orphanPreviousDir)).toBe(true);
  expect(readBlob(rt, spaceId, orphanPreviousBlob.sha)?.toString("utf8")).toBe(
    "orphan-rust-previous-blob-preserved",
  );
  expect(existsSync(activeSessionPath)).toBe(true);
  expect(existsSync(recentlyReleasedPath)).toBe(true);
  expect(existsSync(sharedIndexPath)).toBe(true);
  expect(await Bun.file(sharedIndexPath).text()).toBe(newerIndexContent);
  expect(readBlob(rt, spaceId, activeSessionBlob.sha)?.toString("utf8")).toBe(
    "active-publish-session-blob",
  );
  expect(readBlob(rt, spaceId, activePinBlob.sha)?.toString("utf8")).toBe(
    "active-standalone-pin-blob",
  );
  expect(readBlob(rt, spaceId, uploadObj.sha256)?.toString("utf8")).toBe(uploadBody);
  expect(readBlob(rt, spaceId, commerceObj.sha256)?.toString("utf8")).toBe(commerceBody);
  expect(readBlob(rt, spaceId, retiredSha)?.toString("utf8")).toBe(retiredBody);
  expect(readBlob(rt, spaceId, liveSha)?.toString("utf8")).toBe(liveBody);
  expect(readBlob(rt, spaceId, privateSha)?.toString("utf8")).toBe(privateBody);
  if (listingSha) {
    expect(readBlob(rt, spaceId, listingSha)).not.toBeNull();
  }
  expect(existsSync(hardlinkedBlob.file)).toBe(true);
  expect(existsSync(versionRoot(rt, spaceId, versionRetired))).toBe(true);
  expect(existsSync(versionRoot(rt, spaceId, versionLive))).toBe(true);

  const served = await get(rt, host, "/assets/live.txt");
  expect(served.status).toBe(200);
  expect(await served.text()).toBe(liveBody);
});

test("preserves Space overlay CAS blob for > 32 KB SDK tag bodies (6th CAS root)", async () => {
  const spaceId = nextId("spc_cleanup_overlay");
  const versionId = nextId("ver_cleanup_overlay");
  const host = hostFor(spaceId);
  const largeSdkBody = `window.__sfTagMarker = "large-overlay-tag";\n${"// pad\n".repeat(6000)}`;
  expect(Buffer.byteLength(largeSdkBody)).toBeGreaterThan(32_768);
  const largeSdkSha = sha256(largeSdkBody);

  await deploy(rt, {
    spaceId,
    versionId,
    files: { "index.html": "<html><body>overlay</body></html>" },
    activate: {
      route_name: "production",
      config: {
        ...publicAccessConfig({ mode: "website" }),
        sdk: {
          revision: "rev_large_tag_1",
          config: {},
          body: largeSdkBody,
        },
      },
      production_hostnames: [host],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  // Verify the SDK body lives in CAS with nlink === 1 (referenced ONLY by space.json -> overlays/overlay-*.php).
  const sdkBlobPath = storagePath(
    rt,
    "spaces",
    spaceId,
    "blobs",
    largeSdkSha.slice(0, 2),
    largeSdkSha,
  );
  expect(existsSync(sdkBlobPath)).toBe(true);
  expect(lstatSync(sdkBlobPath).nlink).toBe(1);

  const unrefBlob = writeSpaceBlob(rt, spaceId, "unreferenced-beside-overlay");

  const result = await cleanupSpace(rt, spaceId, { dry_run: false, grace_seconds: 0 });
  expect(result.categories.unreferenced_blobs.skipped_reason).toBeNull();
  expect(result.categories.unreferenced_blobs.deleted_count).toBe(1);
  expect(existsSync(unrefBlob.file)).toBe(false);
  // The > 32 KB SDK tag body blob MUST survive!
  expect(existsSync(sdkBlobPath)).toBe(true);
  expect(readBlob(rt, spaceId, largeSdkSha)?.toString("utf8")).toBe(largeSdkBody);

  // Repairing the overlay against an already-resident SDK blob must refresh ctime
  // while preserving deterministic mtime, protecting it from cleanup.
  const beforeRepairStat = lstatSync(sdkBlobPath);
  const repairRes = await api(
    rt,
    "POST",
    `/__spacefast/api.php/spaces/${spaceId}/repair`,
    "repair_space",
    { space_id: spaceId },
    {},
  );
  expect(repairRes.status).toBe(200);
  const afterRepairStat = lstatSync(sdkBlobPath);
  expect(afterRepairStat.mtimeMs).toBe(beforeRepairStat.mtimeMs);
  expect(afterRepairStat.ctimeMs).toBeGreaterThanOrEqual(beforeRepairStat.ctimeMs);
  expect(existsSync(sdkBlobPath)).toBe(true);
});

test("preserves .rust-previous when replacement version has malformed metadata, null catalog entry, zero-byte root, or broken root.json pointer", async () => {
  // Case A: malformed metadata.json on replacement version
  const spaceA = nextId("spc_cleanup_prev_meta");
  const versionA = nextId("ver_cleanup_prev_meta");
  await deploy(rt, {
    spaceId: spaceA,
    versionId: versionA,
    files: { "index.html": "<html><body>a</body></html>" },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website" }),
      production_hostnames: [hostFor(spaceA)],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const prevDirA = storagePath(rt, "spaces", spaceA, "versions", `.${versionA}.rust-previous`);
  const prevBlobA = writeSpaceBlob(rt, spaceA, "prev-a-blob");
  mkdirSync(prevDirA, { recursive: true });
  writeFileSync(path.join(prevDirA, "metadata.json"), JSON.stringify({ sha: prevBlobA.sha }));
  writeFileSync(path.join(versionRoot(rt, spaceA, versionA), "metadata.json"), "{broken-json");

  const resA = await cleanupSpace(rt, spaceA, { dry_run: false, grace_seconds: 0 });
  expect(resA.categories.interrupted_versions.deleted_count).toBe(0);
  expect(resA.categories.interrupted_versions.skipped_count).toBe(1);
  expect(existsSync(prevDirA)).toBe(true);
  expect(existsSync(prevBlobA.file)).toBe(true);
  expect(resA.warnings.some((w) => w.includes(`.${versionA}.rust-previous`))).toBe(true);

  // Case B: valid metadata.json, broken root.json pointer (points to missing file)
  const spaceB = nextId("spc_cleanup_prev_root");
  const versionB = nextId("ver_cleanup_prev_root");
  await deploy(rt, {
    spaceId: spaceB,
    versionId: versionB,
    files: { "index.html": "<html><body>b</body></html>" },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website" }),
      production_hostnames: [hostFor(spaceB)],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const prevDirB = storagePath(rt, "spaces", spaceB, "versions", `.${versionB}.rust-previous`);
  const prevBlobB = writeSpaceBlob(rt, spaceB, "prev-b-blob");
  mkdirSync(prevDirB, { recursive: true });
  writeFileSync(path.join(prevDirB, "metadata.json"), JSON.stringify({ sha: prevBlobB.sha }));
  writeFileSync(
    path.join(versionRoot(rt, spaceB, versionB), "root.json"),
    JSON.stringify({ schema: 4, root: "missing-root-artifact.php" }),
  );

  const resB = await cleanupSpace(rt, spaceB, { dry_run: false, grace_seconds: 0 });
  expect(resB.categories.interrupted_versions.deleted_count).toBe(0);
  expect(resB.categories.interrupted_versions.skipped_count).toBe(1);
  expect(existsSync(prevDirB)).toBe(true);
  expect(existsSync(prevBlobB.file)).toBe(true);
  expect(resB.warnings.some((w) => w.includes(`.${versionB}.rust-previous`))).toBe(true);

  // Case C: zero-byte root artifact on replacement version
  const spaceC = nextId("spc_cleanup_prev_zero_root");
  const versionC = nextId("ver_cleanup_prev_zero_root");
  await deploy(rt, {
    spaceId: spaceC,
    versionId: versionC,
    files: { "index.html": "<html><body>c</body></html>" },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website" }),
      production_hostnames: [hostFor(spaceC)],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const prevDirC = storagePath(rt, "spaces", spaceC, "versions", `.${versionC}.rust-previous`);
  const prevBlobC = writeSpaceBlob(rt, spaceC, "prev-c-blob");
  mkdirSync(prevDirC, { recursive: true });
  writeFileSync(path.join(prevDirC, "metadata.json"), JSON.stringify({ sha: prevBlobC.sha }));
  const rootJsonC = z
    .object({ root: z.string() })
    .parse(
      JSON.parse(readFileSync(path.join(versionRoot(rt, spaceC, versionC), "root.json"), "utf8")),
    );
  writeFileSync(path.join(versionRoot(rt, spaceC, versionC), rootJsonC.root), "");

  const resC = await cleanupSpace(rt, spaceC, { dry_run: false, grace_seconds: 0 });
  expect(resC.categories.interrupted_versions.deleted_count).toBe(0);
  expect(resC.categories.interrupted_versions.skipped_count).toBe(1);
  expect(existsSync(prevDirC)).toBe(true);
  expect(existsSync(prevBlobC.file)).toBe(true);
  expect(resC.warnings.some((w) => w.includes(`.${versionC}.rust-previous`))).toBe(true);

  // Case D: catalog containing a `null` path entry on replacement version
  const spaceD = nextId("spc_cleanup_prev_null_cat");
  const versionD = nextId("ver_cleanup_prev_null_cat");
  await deploy(rt, {
    spaceId: spaceD,
    versionId: versionD,
    files: { "index.html": "<html><body>d</body></html>" },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website" }),
      production_hostnames: [hostFor(spaceD)],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const prevDirD = storagePath(rt, "spaces", spaceD, "versions", `.${versionD}.rust-previous`);
  const prevBlobD = writeSpaceBlob(rt, spaceD, "prev-d-blob");
  mkdirSync(prevDirD, { recursive: true });
  writeFileSync(path.join(prevDirD, "metadata.json"), JSON.stringify({ sha: prevBlobD.sha }));
  const metaPathD = path.join(versionRoot(rt, spaceD, versionD), "metadata.json");
  const metaD = z
    .object({ catalog: z.object({ paths: z.record(z.string(), z.unknown()) }).passthrough() })
    .passthrough()
    .parse(JSON.parse(readFileSync(metaPathD, "utf8")));
  metaD.catalog.paths["index.html"] = null;
  writeFileSync(metaPathD, JSON.stringify(metaD));

  const resD = await cleanupSpace(rt, spaceD, { dry_run: false, grace_seconds: 0 });
  expect(resD.categories.interrupted_versions.deleted_count).toBe(0);
  expect(resD.categories.interrupted_versions.skipped_count).toBe(1);
  expect(existsSync(prevDirD)).toBe(true);
  expect(existsSync(prevBlobD.file)).toBe(true);
  expect(resD.warnings.some((w) => w.includes(`.${versionD}.rust-previous`))).toBe(true);

  // Case E: `catalog.paths: []` (JSON array instead of JSON object) -> preserves .rust-previous
  const spaceE = nextId("spc_cleanup_prev_arr_paths");
  const versionE = nextId("ver_cleanup_prev_arr_paths");
  try {
    await deploy(rt, {
      spaceId: spaceE,
      versionId: versionE,
      files: { "index.html": "<html><body>e</body></html>" },
      activate: {
        route_name: "production",
        config: publicAccessConfig({ mode: "website" }),
        production_hostnames: [hostFor(spaceE)],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });
    const prevDirE = storagePath(rt, "spaces", spaceE, "versions", `.${versionE}.rust-previous`);
    const prevBlobE = writeSpaceBlob(rt, spaceE, "prev-e-blob");
    mkdirSync(prevDirE, { recursive: true });
    writeFileSync(path.join(prevDirE, "metadata.json"), JSON.stringify({ sha: prevBlobE.sha }));
    const metaPathE = path.join(versionRoot(rt, spaceE, versionE), "metadata.json");
    const metaE = z
      .object({ catalog: z.record(z.string(), z.unknown()) })
      .passthrough()
      .parse(JSON.parse(readFileSync(metaPathE, "utf8")));
    metaE.catalog.paths = [];
    writeFileSync(metaPathE, JSON.stringify(metaE));

    const resE = await cleanupSpace(rt, spaceE, { dry_run: false, grace_seconds: 0 });
    expect(resE.categories.interrupted_versions.deleted_count).toBe(0);
    expect(resE.categories.interrupted_versions.skipped_count).toBe(1);
    expect(existsSync(prevDirE)).toBe(true);
    expect(existsSync(prevBlobE.file)).toBe(true);
    expect(resE.warnings.some((w) => w.includes(`.${versionE}.rust-previous`))).toBe(true);
  } finally {
    rmSync(storagePath(rt, "spaces", spaceE), { recursive: true, force: true });
  }

  // Case F: `catalog.pipelineContextDigest: {}` (object instead of string) -> preserves .rust-previous
  const spaceF = nextId("spc_cleanup_prev_bad_digest");
  const versionF = nextId("ver_cleanup_prev_bad_digest");
  try {
    await deploy(rt, {
      spaceId: spaceF,
      versionId: versionF,
      files: { "index.html": "<html><body>f</body></html>" },
      activate: {
        route_name: "production",
        config: publicAccessConfig({ mode: "website" }),
        production_hostnames: [hostFor(spaceF)],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });
    const prevDirF = storagePath(rt, "spaces", spaceF, "versions", `.${versionF}.rust-previous`);
    const prevBlobF = writeSpaceBlob(rt, spaceF, "prev-f-blob");
    mkdirSync(prevDirF, { recursive: true });
    writeFileSync(path.join(prevDirF, "metadata.json"), JSON.stringify({ sha: prevBlobF.sha }));
    const metaPathF = path.join(versionRoot(rt, spaceF, versionF), "metadata.json");
    const metaF = z
      .object({ catalog: z.record(z.string(), z.unknown()) })
      .passthrough()
      .parse(JSON.parse(readFileSync(metaPathF, "utf8")));
    metaF.catalog.pipelineContextDigest = {};
    writeFileSync(metaPathF, JSON.stringify(metaF));

    const resF = await cleanupSpace(rt, spaceF, { dry_run: false, grace_seconds: 0 });
    expect(resF.categories.interrupted_versions.deleted_count).toBe(0);
    expect(resF.categories.interrupted_versions.skipped_count).toBe(1);
    expect(existsSync(prevDirF)).toBe(true);
    expect(existsSync(prevBlobF.file)).toBe(true);
    expect(resF.warnings.some((w) => w.includes(`.${versionF}.rust-previous`))).toBe(true);
  } finally {
    rmSync(storagePath(rt, "spaces", spaceF), { recursive: true, force: true });
  }

  // Case G: valid Rust-finalized version containing a numeric filename `"123"` -> ALLOWS .rust-previous deletion
  const spaceG = nextId("spc_cleanup_prev_numeric");
  const versionG = nextId("ver_cleanup_prev_numeric");
  await deploy(rt, {
    spaceId: spaceG,
    versionId: versionG,
    files: {
      "index.html": "<html><body>g</body></html>",
      "123": "numeric-filename-content",
    },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website" }),
      production_hostnames: [hostFor(spaceG)],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  const prevDirG = storagePath(rt, "spaces", spaceG, "versions", `.${versionG}.rust-previous`);
  mkdirSync(prevDirG, { recursive: true });
  writeFileSync(path.join(prevDirG, "old.json"), '{"superseded":true}');

  const resG = await cleanupSpace(rt, spaceG, { dry_run: false, grace_seconds: 0 });
  expect(resG.categories.interrupted_versions.deleted_count).toBe(1);
  expect(resG.categories.interrupted_versions.skipped_count).toBe(0);
  expect(existsSync(prevDirG)).toBe(false);

  // Case H: corrupted preview channel response table referenced by `root.route_tables` -> preserves .rust-previous
  const spaceH = nextId("spc_cleanup_prev_route_tables");
  const versionH = nextId("ver_cleanup_prev_route_tables");
  try {
    await deploy(rt, {
      spaceId: spaceH,
      versionId: versionH,
      files: {
        "index.html": "<html><body>{{ vars.ENV_NAME }}</body></html>",
        "sf.jsonc": '{ "templates": ["index.html"] }\n',
      },
      finalize: {
        variable_scopes: [
          {
            kind: "space",
            values: {
              ENV_NAME: {
                value: "base",
                channelValues: { production: "prod-val", preview: "preview-val" },
              },
            },
          },
        ],
        channels: [
          { name: "production", route_name: "production" },
          { name: "preview", route_name: "preview" },
        ],
      },
      activate: {
        route_name: "production",
        config: publicAccessConfig({ mode: "website" }),
        production_hostnames: [hostFor(spaceH)],
        noindex_production_hostnames: [],
        version_hostnames: [],
      },
    });
    const verDirH = versionRoot(rt, spaceH, versionH);
    const rootJsonH = z
      .object({ root: z.string() })
      .parse(JSON.parse(readFileSync(path.join(verDirH, "root.json"), "utf8")));
    const rootContentH = readFileSync(path.join(verDirH, rootJsonH.root), "utf8");
    const previewTableMatch = rootContentH.match(
      /'preview'\s*=>\s*\[[^\]]*'(responses-[0-9a-f-]+\.php)'/,
    );
    expect(previewTableMatch).not.toBeNull();
    const previewTableName = previewTableMatch?.[1];
    if (!previewTableName) throw new Error("Expected preview channel table in root.php");
    const prevDirH = storagePath(rt, "spaces", spaceH, "versions", `.${versionH}.rust-previous`);
    const prevBlobH = writeSpaceBlob(rt, spaceH, "prev-h-blob");
    mkdirSync(prevDirH, { recursive: true });
    writeFileSync(path.join(prevDirH, "metadata.json"), JSON.stringify({ sha: prevBlobH.sha }));
    // Corrupt the preview channel table bytes so its SHA-256 prefix no longer matches its filename.
    writeFileSync(path.join(verDirH, previewTableName), "<?php\nreturn ['corrupted' => true];\n");

    const resH = await cleanupSpace(rt, spaceH, { dry_run: false, grace_seconds: 0 });
    expect(resH.categories.interrupted_versions.deleted_count).toBe(0);
    expect(resH.categories.interrupted_versions.skipped_count).toBe(1);
    expect(existsSync(prevDirH)).toBe(true);
    expect(existsSync(prevBlobH.file)).toBe(true);
    expect(resH.warnings.some((w) => w.includes(`.${versionH}.rust-previous`))).toBe(true);
  } finally {
    rmSync(storagePath(rt, "spaces", spaceH), { recursive: true, force: true });
  }
});

test("dry-run holds no exclusive Space lock, and publish PUT dedup bumps ctime while preserving mtime", async () => {
  const spaceId = nextId("spc_cleanup_lock_dedup");
  const versionId = nextId("ver_cleanup_lock_dedup");

  // 1. Hold exclusive flock on the Space write lock from an external PHP child.
  const lockPath = storagePath(rt, "runtime", "locks", "spaces", `${spaceId}.lock`);
  mkdirSync(path.dirname(lockPath), { recursive: true });
  const holder = Bun.spawn(
    [
      PHP_BINARY,
      "-r",
      `$f = fopen($argv[1], 'c+'); flock($f, LOCK_EX); echo "LOCKED\\n"; flush(); fgets(STDIN);`,
      lockPath,
    ],
    { stdin: "pipe", stdout: "pipe", stderr: "pipe" },
  );
  try {
    const reader = holder.stdout.getReader();
    const firstChunk = await reader.read();
    expect(new TextDecoder().decode(firstChunk.value)).toContain("LOCKED");

    // Dry-run MUST succeed immediately even while the exclusive Space write lock is held!
    const dryRes = await cleanupSpace(rt, spaceId, { dry_run: true, grace_seconds: 60 });
    expect(dryRes.dry_run).toBe(true);
    reader.releaseLock();
  } finally {
    holder.stdin.end();
    await holder.exited;
  }

  // 2. Seed an existing CAS blob with old mtime=1995, then run a publish PUT for the same SHA.
  const body = "deduplicated-blob-content-for-ctime-check";
  const seeded = writeSpaceBlob(rt, spaceId, body);
  const beforeStat = lstatSync(seeded.file);
  const created = await apiJson<{ upload_id: string }>(
    rt,
    "POST",
    `/__spacefast/api.php/spaces/${spaceId}/versions`,
    "create_version",
    { space_id: spaceId },
    {
      version_id: versionId,
      retention: "none",
      files: [{ path: "dedup.txt", size: Buffer.byteLength(body), sha256: seeded.sha }],
    },
    201,
  );
  const token = uploadToken(spaceId, created.upload_id, versionId);
  const putRes = await fetch(
    `${rt.baseUrl}${runtimeHttpPath(`/__spacefast/upload.php/spaces/${spaceId}/blobs/${seeded.sha}`)}`,
    {
      method: "PUT",
      headers: {
        authorization: `Bearer ${token}`,
        "content-type": "application/octet-stream",
      },
      body,
    },
  );
  expect(putRes.status).toBe(200);
  const afterStat = lstatSync(seeded.file);
  // Deterministic content-derived mtime is preserved, while ctime is refreshed (>= beforeStat.ctimeMs).
  expect(afterStat.mtimeMs).toBe(beforeStat.mtimeMs);
  expect(afterStat.ctimeMs).toBeGreaterThanOrEqual(beforeStat.ctimeMs);

  // Cleanup with grace_seconds: 60 must preserve this blob.
  const cleaned = await cleanupSpace(rt, spaceId, { dry_run: false, grace_seconds: 60 });
  expect(cleaned.categories.unreferenced_blobs.deleted_count).toBe(0);
  expect(existsSync(seeded.file)).toBe(true);
});

test("fails closed in both dry-run and execute on corrupt metadata, symlinks, unknown dot dirs, unexpected subdirs, and JSON null records", async () => {
  // Helper: deploy a base Space with one unreferenced blob, apply a hazard, and assert fail-closed in BOTH modes.
  async function assertFailClosed(
    label: string,
    expectedReason: string,
    introduceHazard: (spaceId: string, versionId: string) => void,
  ) {
    const spaceId = nextId(`spc_fc_${label}`);
    const versionId = nextId(`ver_fc_${label}`);
    try {
      await deploy(rt, {
        spaceId,
        versionId,
        files: { "index.html": "<html><body>ok</body></html>" },
        activate: {
          route_name: "production",
          config: publicAccessConfig({ mode: "website" }),
          production_hostnames: [hostFor(spaceId)],
          noindex_production_hostnames: [],
          version_hostnames: [],
        },
      });
      const unrefBlob = writeSpaceBlob(rt, spaceId, `must-survive-${label}`);
      introduceHazard(spaceId, versionId);

      const dry = await cleanupSpace(rt, spaceId, { dry_run: true, grace_seconds: 0 });
      expect(dry.categories.unreferenced_blobs.skipped_reason).toBe(expectedReason);
      expect(dry.categories.unreferenced_blobs.matched_count).toBe(0);
      expect(dry.warnings.length).toBeGreaterThan(0);

      const exec = await cleanupSpace(rt, spaceId, { dry_run: false, grace_seconds: 0 });
      expect(exec.categories.unreferenced_blobs.skipped_reason).toBe(expectedReason);
      expect(exec.categories.unreferenced_blobs.deleted_count).toBe(0);
      expect(existsSync(unrefBlob.file)).toBe(true);
    } finally {
      // Remove intentionally corrupted Space directory so later deploys on the shared
      // runtime box do not trip over it during route-index publication.
      rmSync(storagePath(rt, "spaces", spaceId), { recursive: true, force: true });
    }
  }

  // 1. Corrupt metadata.json
  await assertFailClosed("corrupt_meta", "version_metadata_unreadable", (spaceId, versionId) => {
    writeFileSync(path.join(versionRoot(rt, spaceId, versionId), "metadata.json"), "{corrupt-json");
  });

  // 2. Symlinked version dir in versions/
  await assertFailClosed("symlink_ver", "versions_unexpected_entry", (spaceId, versionId) => {
    symlinkSync(
      versionRoot(rt, spaceId, versionId),
      storagePath(rt, "spaces", spaceId, "versions", "ver_symlink"),
    );
  });

  // 3. Unknown dot dir in versions/
  await assertFailClosed("unknown_dot", "versions_unknown_dot_dir", (spaceId) => {
    mkdirSync(storagePath(rt, "spaces", spaceId, "versions", ".stranger"), { recursive: true });
  });

  // 4. Unexpected subdirectory in pins/
  await assertFailClosed("pins_subdir", "pins_unexpected_entry", (spaceId) => {
    mkdirSync(storagePath(rt, "spaces", spaceId, "pins", "nested"), { recursive: true });
  });

  // 5. Literal JSON `null` record in uploads/objects/
  await assertFailClosed("null_upload", "uploads_record_unreadable", (spaceId) => {
    const dir = storagePath(rt, "spaces", spaceId, "uploads", "objects");
    mkdirSync(dir, { recursive: true });
    writeFileSync(path.join(dir, "0123456789abcdef0123456789abcdef.json"), "null\n");
  });

  // 6. Truncated 0-byte active overlay
  await assertFailClosed("truncated_overlay", "space_overlay_corrupt", (spaceId) => {
    const pointer = z
      .object({ overlay: z.string() })
      .parse(JSON.parse(readFileSync(storagePath(rt, "spaces", spaceId, "space.json"), "utf8")));
    writeFileSync(storagePath(rt, "spaces", spaceId, pointer.overlay), "");
  });

  // 7. Missing space.json while overlays/ still contains overlay files
  await assertFailClosed("missing_space_json", "space_pointer_missing", (spaceId) => {
    rmSync(storagePath(rt, "spaces", spaceId, "space.json"));
  });
});

test("isolates hyphen-prefixed Space IDs in blob-staging and counts only nlink === 1 bytes", async () => {
  const spaceAlpha = `spc-alpha-${seq + 1}`;
  const spaceAlphaBeta = `${spaceAlpha}-beta`;
  const blobStagingDir = storagePath(rt, "runtime", "blob-staging");
  const finalizerDir = storagePath(rt, "runtime", "finalizer-inputs");
  mkdirSync(blobStagingDir, { recursive: true });
  mkdirSync(finalizerDir, { recursive: true });

  const alphaStaging = path.join(blobStagingDir, `space+${spaceAlpha}+blob+own.tmp`);
  const alphaBetaStaging = path.join(blobStagingDir, `space+${spaceAlphaBeta}+blob+other.tmp`);
  const hardlinkedStaging = path.join(blobStagingDir, `space+${spaceAlpha}+blob+linked.tmp`);
  const stagingAnchor = storagePath(rt, "runtime", "staging-anchor.bin");
  writeFileSync(alphaStaging, "alpha-only-bytes");
  writeFileSync(alphaBetaStaging, "alpha-beta-must-survive");
  writeFileSync(hardlinkedStaging, "1234567");
  linkSync(hardlinkedStaging, stagingAnchor);
  backdate(alphaStaging, 7200);
  backdate(alphaBetaStaging, 7200);
  backdate(hardlinkedStaging, 7200);

  const hardlinkedFinalizer = path.join(finalizerDir, `upl-${spaceAlpha}-linked.json`);
  const finalizerAnchor = storagePath(rt, "runtime", "finalizer-anchor.bin");
  writeFileSync(hardlinkedFinalizer, JSON.stringify({ spaceId: spaceAlpha }));
  linkSync(hardlinkedFinalizer, finalizerAnchor);
  backdate(hardlinkedFinalizer, 7200);

  // Also seed a hardlinked (nlink === 2) expired publish session + pin + index:
  // both dry-run AND execute must report 0 reclaimable bytes!
  const sessionsDir = storagePath(rt, "spaces", spaceAlpha, "publish-sessions");
  const pinsDir = storagePath(rt, "spaces", spaceAlpha, "pins");
  const indexDir = storagePath(rt, "spaces", spaceAlpha, "publish-session-index");
  mkdirSync(sessionsDir, { recursive: true });
  mkdirSync(pinsDir, { recursive: true });
  mkdirSync(indexDir, { recursive: true });
  const linkedUploadId = nextId("upl_linked_sess");
  const linkedVersionId = nextId("ver_linked_sess");
  const oldIso = new Date(Date.now() - 7200_000).toISOString();
  const linkedSessPath = path.join(sessionsDir, `${linkedUploadId}.json`);
  const linkedPinPath = path.join(pinsDir, `publish-${linkedUploadId}.json`);
  const linkedIdxPath = path.join(indexDir, `${linkedVersionId}.json`);
  writeFileSync(
    linkedSessPath,
    JSON.stringify({
      upload_id: linkedUploadId,
      space_id: spaceAlpha,
      version_id: linkedVersionId,
      manifest: [],
      accepted: {},
      created_at: oldIso,
      expires_at: oldIso,
      released_at: oldIso,
    }),
  );
  writeFileSync(linkedPinPath, JSON.stringify({ shas: [], expires_at: oldIso }));
  writeFileSync(linkedIdxPath, JSON.stringify({ upload_id: linkedUploadId, expires_at: oldIso }));
  linkSync(linkedSessPath, storagePath(rt, "runtime", `${linkedUploadId}-sess-anchor.json`));
  linkSync(linkedPinPath, storagePath(rt, "runtime", `${linkedUploadId}-pin-anchor.json`));
  linkSync(linkedIdxPath, storagePath(rt, "runtime", `${linkedUploadId}-idx-anchor.json`));
  backdate(linkedSessPath, 7200);
  backdate(linkedPinPath, 7200);
  backdate(linkedIdxPath, 7200);

  const dry = await cleanupSpace(rt, spaceAlpha, { dry_run: true, grace_seconds: 60 });
  expect(dry.categories.blob_staging.matched_count).toBe(2);
  // Hardlinked staging file (nlink === 2) contributes 0 reclaimable bytes.
  expect(dry.categories.blob_staging.bytes).toBe(Buffer.byteLength("alpha-only-bytes"));
  expect(dry.categories.finalizer_inputs.matched_count).toBe(1);
  expect(dry.categories.finalizer_inputs.bytes).toBe(0);
  expect(dry.categories.expired_publish_sessions.matched_count).toBe(1);
  expect(dry.categories.expired_publish_sessions.bytes).toBe(0);

  const exec = await cleanupSpace(rt, spaceAlpha, { dry_run: false, grace_seconds: 60 });
  expect(exec.categories.blob_staging.deleted_count).toBe(2);
  expect(exec.categories.blob_staging.bytes).toBe(Buffer.byteLength("alpha-only-bytes"));
  expect(exec.categories.finalizer_inputs.deleted_count).toBe(1);
  expect(exec.categories.finalizer_inputs.bytes).toBe(0);
  expect(exec.categories.expired_publish_sessions.deleted_count).toBe(1);
  expect(exec.categories.expired_publish_sessions.bytes).toBe(0);
  expect(existsSync(alphaStaging)).toBe(false);
  expect(existsSync(hardlinkedStaging)).toBe(false);
  expect(existsSync(alphaBetaStaging)).toBe(true);
});

test("Phase 2 skips reading clean old versions while catching same-second in-place response table edits", async () => {
  const spaceId = nextId("spc_cleanup_phase2_table");
  const versionId = nextId("ver_cleanup_phase2_table");
  await deploy(rt, {
    spaceId,
    versionId,
    files: { "index.html": "<html><body>phase2</body></html>" },
    activate: {
      route_name: "production",
      config: publicAccessConfig({ mode: "website" }),
      production_hostnames: [hostFor(spaceId)],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });

  // Seed an unreferenced blob that Phase 1 WILL mark as a candidate.
  const lateBlob = writeSpaceBlob(rt, spaceId, "referenced-in-place-during-phase2-wait");
  const verDir = versionRoot(rt, spaceId, versionId);
  const tableName = readdirSync(verDir).find(
    (f) => f.startsWith("responses-") && f.endsWith(".php"),
  );
  expect(tableName).toBeDefined();
  if (!tableName) throw new Error("Expected response table file");
  const tablePath = path.join(verDir, tableName);

  // 1. Clean-version fast path: an untouched version whose `scanned_at` is strictly
  //    newer than its files' mtime/ctime passes `_stattic_cleanup_version_dir_is_clean`
  //    (zero file reads needed under lock).
  // 2. Dirty-version soundness: overwriting an existing 64-hex digest inside the
  //    response table IN PLACE with the exact same byte length (without touching the
  //    parent directory!) leaves file size AND version dir mtime/ctime identical, yet
  //    Phase 2 STILL marks the version dirty, re-reads it, and preserves `lateBlob`.
  const phaseCheck = Bun.spawnSync([
    PHP_BINARY,
    "-r",
    `
      require_once $argv[1];
      $privateRoot = realpath($argv[2]);
      $spaceId = $argv[3];
      $tablePath = $argv[4];
      $verDir = $argv[5];
      $lateSha = $argv[6];
      _stattic_access_private_root($privateRoot);
      $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
      $spaceRealRoot = realpath($spaceRoot);
      $now = time();
      $warnings = [];
      $plan = _stattic_cleanup_scan_unreferenced_blobs($privateRoot, $spaceId, $spaceRealRoot, $now, 0, [], $warnings);
      if ($plan['ok'] !== true || count($plan['candidates']) !== 1 || $plan['candidates'][0]['sha'] !== $lateSha) {
        fwrite(STDERR, 'Phase 1 did not select lateBlob as candidate: ' . json_encode($plan) . "\\n");
        exit(2);
      }
      $manifest = $plan['version_manifests'][$verDir] ?? null;
      if (!is_array($manifest)) {
        fwrite(STDERR, 'Missing Phase 1 version manifest\\n');
        exit(3);
      }
      // Simulate an older version finalized strictly before scanned_at -> must be clean (zero reads in Phase 2).
      $olderManifest = $manifest;
      $olderManifest['scanned_at'] = $now + 5;
      $cleanBeforeEdit = _stattic_cleanup_version_dir_is_clean($olderManifest);

      // Same-length in-place overwrite of an existing 64-hex digest without touching $verDir.
      clearstatcache(true, $verDir);
      clearstatcache(true, $tablePath);
      $dirBefore = lstat($verDir);
      $sizeBefore = filesize($tablePath);
      $existing = file_get_contents($tablePath);
      $replaced = preg_replace('/[a-f0-9]{64}/', $lateSha, (string) $existing, 1, $count);
      if (!is_string($replaced) || $count !== 1) {
        fwrite(STDERR, 'Could not locate 64-hex placeholder in response table\\n');
        exit(4);
      }
      $fh = fopen($tablePath, 'r+b');
      fwrite($fh, $replaced);
      fclose($fh);
      clearstatcache(true, $verDir);
      clearstatcache(true, $tablePath);
      $dirAfter = lstat($verDir);
      $sizeAfter = filesize($tablePath);
      $cleanAfterEdit = _stattic_cleanup_version_dir_is_clean($manifest);

      $exec = _stattic_cleanup_execute_unreferenced_blobs($privateRoot, $spaceId, $spaceRealRoot, $plan, [], $now, 0, $warnings);
      // Restore original response table so subsequent sub-checks start with zero orphan blobs.
      file_put_contents($tablePath, $existing);
      echo json_encode([
        'cleanBeforeEdit' => $cleanBeforeEdit,
        'cleanAfterEdit' => $cleanAfterEdit,
        'sameSize' => $sizeBefore === $sizeAfter,
        'sameDirMtime' => ($dirBefore['mtime'] ?? -1) === ($dirAfter['mtime'] ?? -2),
        'sameDirCtime' => ($dirBefore['ctime'] ?? -1) === ($dirAfter['ctime'] ?? -2),
        'matched' => $plan['category']['matched_count'],
        'deleted' => $exec['deleted_count'],
        'skipped' => $exec['skipped_count'],
      ]);
    `,
    MANAGEMENT_PHP,
    storagePath(rt),
    spaceId,
    tablePath,
    verDir,
    lateBlob.sha,
  ]);
  expect(phaseCheck.exitCode).toBe(0);
  const phaseOutcome = z
    .object({
      cleanBeforeEdit: z.boolean(),
      cleanAfterEdit: z.boolean(),
      sameSize: z.boolean(),
      sameDirMtime: z.boolean(),
      sameDirCtime: z.boolean(),
      matched: z.number(),
      deleted: z.number(),
      skipped: z.number(),
    })
    .parse(JSON.parse(phaseCheck.stdout.toString("utf8")));
  expect(phaseOutcome.cleanBeforeEdit).toBe(true);
  expect(phaseOutcome.cleanAfterEdit).toBe(false);
  expect(phaseOutcome.sameSize).toBe(true);
  expect(phaseOutcome.sameDirMtime).toBe(true);
  expect(phaseOutcome.sameDirCtime).toBe(true);
  expect(phaseOutcome.matched).toBe(1);
  expect(phaseOutcome.deleted).toBe(0);
  expect(phaseOutcome.skipped).toBeGreaterThanOrEqual(1);
  expect(existsSync(lateBlob.file)).toBe(true);
  rmSync(lateBlob.file, { force: true });

  // 3. Fresh `.<v>.rust-previous` appearing after Phase 1 (e.g. during an unlocked
  //    Phase 2 retry window, absent from `$phase2ProtectedDotDirs`) MUST still be
  //    scanned as a live CAS root in Phase 2 and preserve its referenced blob.
  const retryPrevBlob = writeSpaceBlob(rt, spaceId, "fresh-rust-previous-in-phase2-retry");
  const retryPrevCheck = Bun.spawnSync([
    PHP_BINARY,
    "-r",
    `
      require_once $argv[1];
      $privateRoot = realpath($argv[2]);
      $spaceId = $argv[3];
      $candidateSha = $argv[4];
      _stattic_access_private_root($privateRoot);
      $spaceRoot = _stattic_space_root($privateRoot, $spaceId);
      $spaceRealRoot = realpath($spaceRoot);
      $now = time();
      $warnings = [];
      $plan = _stattic_cleanup_scan_unreferenced_blobs($privateRoot, $spaceId, $spaceRealRoot, $now, 0, [], $warnings);
      $found = false;
      foreach ($plan['candidates'] as $c) {
        if ($c['sha'] === $candidateSha) { $found = true; }
      }
      if ($plan['ok'] !== true || !$found) {
        fwrite(STDERR, 'Phase 1 did not select retryPrevBlob as candidate: ' . json_encode($plan) . "\\n");
        exit(2);
      }
      // Simulate a fresh interrupted finalize leaving .ver_retry_new.rust-previous AFTER Phase 1
      // while $phase2ProtectedDotDirs is still empty (pre-unlock list).
      $freshPrevDir = $spaceRoot . '/versions/.ver_retry_new.rust-previous';
      mkdir($freshPrevDir, 0755, true);
      file_put_contents($freshPrevDir . '/metadata.json', json_encode(['sha' => $candidateSha]));
      $exec = _stattic_cleanup_execute_unreferenced_blobs($privateRoot, $spaceId, $spaceRealRoot, $plan, [], $now, 0, $warnings);
      echo json_encode(['deleted' => $exec['deleted_count'], 'skipped' => $exec['skipped_count']]);
    `,
    MANAGEMENT_PHP,
    storagePath(rt),
    spaceId,
    retryPrevBlob.sha,
  ]);
  expect(retryPrevCheck.exitCode).toBe(0);
  const retryPrevOutcome = z
    .object({ deleted: z.number(), skipped: z.number() })
    .parse(JSON.parse(retryPrevCheck.stdout.toString("utf8")));
  expect(retryPrevOutcome.deleted).toBe(0);
  expect(retryPrevOutcome.skipped).toBeGreaterThanOrEqual(1);
  expect(existsSync(retryPrevBlob.file)).toBe(true);
});

test("publish-version-index sweep and stale-pointer repair serialize on stripe lock and resolve replaced pointers", async () => {
  const spaceId = nextId("spc_idx_lock");
  const versionSweep = nextId("ver_idx_sweep");
  const versionRepair = nextId("ver_idx_repair");
  const oldUploadId = nextId("upl_idx_old");
  const newUploadId = nextId("upl_idx_new");

  // Seed both index pointers, an open replacement session for `newUploadId`, and `.indexed`
  // marker (so repair cannot hide a `null` return behind a fallback session scan).
  const seed = Bun.spawnSync([
    PHP_BINARY,
    "-r",
    `
      require_once $argv[1];
      $privateRoot = realpath($argv[2]);
      $spaceId = $argv[3];
      $verSweep = $argv[4];
      $verRepair = $argv[5];
      $oldUpload = $argv[6];
      $newUpload = $argv[7];
      _stattic_access_private_root($privateRoot);
      $index = _stattic_runtime_publish_session_index_store($privateRoot, $spaceId);
      $sessions = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
      _stattic_record_store_ensure($index);
      _stattic_record_store_ensure($sessions);
      $past = gmdate('c', time() - 3600);
      $future = gmdate('c', time() + 3600);
      _stattic_record_store_put($index, $verSweep, ['upload_id' => $oldUpload, 'expires_at' => $past]);
      _stattic_record_store_put($index, $verRepair, ['upload_id' => $oldUpload, 'expires_at' => $future]);
      _stattic_record_store_put($sessions, $newUpload, [
        'upload_id' => $newUpload,
        'space_id' => $spaceId,
        'version_id' => $verRepair,
        'manifest' => [],
        'accepted' => (object) [],
        'created_at' => gmdate('c'),
        'expires_at' => $future,
      ]);
      file_put_contents(_stattic_runtime_publish_session_index_marker($privateRoot, $spaceId), gmdate('c') . "\\n");
      echo json_encode([
        'sweepLock' => _stattic_lock_stripe_path($index['root'], $verSweep),
        'sweepPath' => _stattic_record_store_path($index, $verSweep),
        'repairLock' => _stattic_lock_stripe_path($index['root'], $verRepair),
        'repairPath' => _stattic_record_store_path($index, $verRepair),
      ]);
    `,
    MANAGEMENT_PHP,
    storagePath(rt),
    spaceId,
    versionSweep,
    versionRepair,
    oldUploadId,
    newUploadId,
  ]);
  expect(seed.exitCode).toBe(0);
  const paths = z
    .object({
      sweepLock: z.string(),
      sweepPath: z.string(),
      repairLock: z.string(),
      repairPath: z.string(),
    })
    .parse(JSON.parse(seed.stdout.toString("utf8")));

  const futureIso = new Date(Date.now() + 3600_000).toISOString();

  // Wait until `pid` has physically opened `lockPath` (which happens inside
  // `_stattic_record_store_mutate` AFTER the unlocked pre-read already observed
  // the stale pointer), guaranteeing 100% deterministic lock interleaving.
  async function waitUntilPidOpened(pid: number, targetPath: string): Promise<void> {
    const canonical = realpathSync(targetPath);
    const deadline = Date.now() + 5000;
    while (Date.now() < deadline) {
      if (process.platform === "linux") {
        try {
          const fds = readdirSync(`/proc/${pid}/fd`);
          for (const fd of fds) {
            try {
              if (readlinkSync(`/proc/${pid}/fd/${fd}`) === canonical) return;
            } catch {
              // fd closed concurrently
            }
          }
        } catch {
          // process not ready yet
        }
      } else {
        const probe = Bun.spawnSync(["lsof", "-Fn", "-p", String(pid)]);
        if (probe.exitCode === 0) {
          const lines = probe.stdout.toString("utf8").split("\n");
          if (lines.includes(`n${canonical}`)) return;
        }
      }
      await Bun.sleep(10);
    }
    throw new Error(`Timed out waiting for pid ${pid} to open ${canonical}`);
  }

  // Helper: hold exclusive flock on stripe lock in Child A, start Child B, wait
  // until Child B has opened the stripe lock (blocked in flock AFTER reading
  // the stale pointer unlocked), replace the pointer while holding the lock,
  // release the lock, and assert Child B preserves/follows the replacement!
  async function runSerializedRace(
    lockPath: string,
    recordPath: string,
    runnerPhp: string,
    extraArgs: string[],
  ): Promise<string> {
    const holder = Bun.spawn(
      [
        PHP_BINARY,
        "-r",
        `
          $f = fopen($argv[1], 'c+');
          flock($f, LOCK_EX);
          echo "LOCKED\\n";
          flush();
          fgets(STDIN);
          file_put_contents($argv[2], json_encode(['upload_id' => $argv[3], 'expires_at' => $argv[4]]) . "\\n");
          flock($f, LOCK_UN);
          fclose($f);
        `,
        lockPath,
        recordPath,
        newUploadId,
        futureIso,
      ],
      { stdin: "pipe", stdout: "pipe", stderr: "pipe" },
    );
    try {
      const reader = holder.stdout.getReader();
      const first = await reader.read();
      expect(new TextDecoder().decode(first.value)).toContain("LOCKED");
      reader.releaseLock();

      const runner = Bun.spawn(
        [PHP_BINARY, "-r", runnerPhp, MANAGEMENT_PHP, storagePath(rt), spaceId, ...extraArgs],
        { stdout: "pipe", stderr: "pipe" },
      );
      const runnerReader = runner.stdout.getReader();
      const started = await runnerReader.read();
      expect(new TextDecoder().decode(started.value)).toContain("READY");

      // Wait until runner has actually entered _stattic_record_store_mutate and opened the stripe lock.
      await waitUntilPidOpened(runner.pid, lockPath);

      // Release holder: it writes the new pointer under lock, then unlocks so runner proceeds.
      holder.stdin.end();
      await holder.exited;

      const restChunks: Uint8Array[] = [];
      for (;;) {
        const next = await runnerReader.read();
        if (next.done) break;
        restChunks.push(next.value);
      }
      runnerReader.releaseLock();
      expect(await runner.exited).toBe(0);
      return Buffer.concat(restChunks).toString("utf8").trim();
    } finally {
      try {
        holder.stdin.end();
      } catch {
        // Already closed.
      }
      await holder.exited;
    }
  }

  // 1. Housekeeping sweep (`_stattic_record_store_sweep`)
  const sweepResult = await runSerializedRace(
    paths.sweepLock,
    paths.sweepPath,
    `
      require_once $argv[1];
      $privateRoot = realpath($argv[2]);
      _stattic_access_private_root($privateRoot);
      $index = _stattic_runtime_publish_session_index_store($privateRoot, $argv[3]);
      echo "READY\\n";
      flush();
      $swept = _stattic_record_store_sweep($index, time());
      $after = _stattic_record_store_get($index, $argv[4]);
      echo json_encode(['swept' => $swept, 'uploadId' => $after['upload_id'] ?? null]);
    `,
    [versionSweep],
  );
  const sweepParsed = z
    .object({ swept: z.number(), uploadId: z.string().nullable() })
    .parse(JSON.parse(sweepResult));
  expect(sweepParsed.swept).toBe(0);
  expect(sweepParsed.uploadId).toBe(newUploadId);

  // 2. Stale-pointer repair (`_stattic_runtime_upload_session_for_version(..., true)`)
  //    MUST preserve the replacement pointer AND resolve/return `newUploadId`'s session
  //    so `create_version` never returns null and clobbers the replacement!
  const repairResult = await runSerializedRace(
    paths.repairLock,
    paths.repairPath,
    `
      require_once $argv[1];
      $privateRoot = realpath($argv[2]);
      _stattic_access_private_root($privateRoot);
      $index = _stattic_runtime_publish_session_index_store($privateRoot, $argv[3]);
      echo "READY\\n";
      flush();
      $resolved = _stattic_runtime_upload_session_for_version($privateRoot, $argv[3], $argv[4], true);
      $after = _stattic_record_store_get($index, $argv[4]);
      echo json_encode([
        'returnedUploadId' => is_array($resolved) ? ($resolved['upload_id'] ?? null) : null,
        'pointerUploadId' => $after['upload_id'] ?? null,
      ]);
    `,
    [versionRepair],
  );
  const repairParsed = z
    .object({
      returnedUploadId: z.string().nullable(),
      pointerUploadId: z.string().nullable(),
    })
    .parse(JSON.parse(repairResult));
  expect(repairParsed.returnedUploadId).toBe(newUploadId);
  expect(repairParsed.pointerUploadId).toBe(newUploadId);

  // 3. Unreadable pointer during locked stale-pointer repair: when the pointer
  //    becomes unreadable (`unavailable`) before the stripe lock is acquired,
  //    repair MUST fail closed with 503 `upload_session_index_busy` and preserve
  //    the pointer file without deleting or overwriting it!
  const versionUnreadable = nextId("ver_idx_unreadable");
  const unreadableSeed = Bun.spawnSync([
    PHP_BINARY,
    "-r",
    `
      require_once $argv[1];
      $privateRoot = realpath($argv[2]);
      _stattic_access_private_root($privateRoot);
      $index = _stattic_runtime_publish_session_index_store($privateRoot, $argv[3]);
      _stattic_record_store_ensure($index);
      _stattic_record_store_put($index, $argv[4], ['upload_id' => $argv[5], 'expires_at' => gmdate('c', time() + 3600)]);
      echo json_encode([
        'lock' => _stattic_lock_stripe_path($index['root'], $argv[4]),
        'path' => _stattic_record_store_path($index, $argv[4]),
      ]);
    `,
    MANAGEMENT_PHP,
    storagePath(rt),
    spaceId,
    versionUnreadable,
    oldUploadId,
  ]);
  expect(unreadableSeed.exitCode).toBe(0);
  const unreadablePaths = z
    .object({ lock: z.string(), path: z.string() })
    .parse(JSON.parse(unreadableSeed.stdout.toString("utf8")));

  const unreadableHolder = Bun.spawn(
    [
      PHP_BINARY,
      "-r",
      `
        $f = fopen($argv[1], 'c+');
        flock($f, LOCK_EX);
        echo "LOCKED\\n";
        flush();
        fgets(STDIN);
        // Corrupt the pointer file under lock so _stattic_record_store_read returns 'unavailable'.
        file_put_contents($argv[2], "{corrupt-pointer");
        flock($f, LOCK_UN);
        fclose($f);
      `,
      unreadablePaths.lock,
      unreadablePaths.path,
    ],
    { stdin: "pipe", stdout: "pipe", stderr: "pipe" },
  );
  try {
    const reader = unreadableHolder.stdout.getReader();
    const first = await reader.read();
    expect(new TextDecoder().decode(first.value)).toContain("LOCKED");
    reader.releaseLock();

    const runner = Bun.spawn(
      [
        PHP_BINARY,
        "-r",
        `
          require_once $argv[1];
          $privateRoot = realpath($argv[2]);
          _stattic_access_private_root($privateRoot);
          echo "READY\\n";
          flush();
          _stattic_runtime_upload_session_for_version($privateRoot, $argv[3], $argv[4], true);
          echo json_encode(['unexpected' => true]);
        `,
        MANAGEMENT_PHP,
        storagePath(rt),
        spaceId,
        versionUnreadable,
      ],
      { stdout: "pipe", stderr: "pipe" },
    );
    const runnerReader = runner.stdout.getReader();
    const started = await runnerReader.read();
    expect(new TextDecoder().decode(started.value)).toContain("READY");

    await waitUntilPidOpened(runner.pid, unreadablePaths.lock);

    unreadableHolder.stdin.end();
    await unreadableHolder.exited;

    const restChunks: Uint8Array[] = [];
    for (;;) {
      const next = await runnerReader.read();
      if (next.done) break;
      restChunks.push(next.value);
    }
    runnerReader.releaseLock();
    await runner.exited;
    const problemJson = z
      .object({ status: z.number(), code: z.string() })
      .parse(JSON.parse(Buffer.concat(restChunks).toString("utf8").trim()));
    expect(problemJson.status).toBe(503);
    expect(problemJson.code).toBe("upload_session_index_busy");
    // The pointer file MUST still exist untouched on disk!
    expect(existsSync(unreadablePaths.path)).toBe(true);
    expect(readFileSync(unreadablePaths.path, "utf8")).toBe("{corrupt-pointer");
  } finally {
    try {
      unreadableHolder.stdin.end();
    } catch {
      // Already closed.
    }
    await unreadableHolder.exited;
  }

  // 4. Readable index pointer targeting an unreadable session file while `.indexed`
  //    exists AND a separate readable live session for the same version exists in
  //    `publish-sessions/`: `_stattic_runtime_upload_session_for_version(..., true)`
  //    MUST fall through to scan `publish-sessions/` and return the live session
  //    instead of exiting with 409 `version_create_conflict`.
  const versionFallback = nextId("ver_idx_unreadable_sess");
  const unreadableSessUpload = nextId("upl_unreadable_sess");
  const liveFallbackUpload = nextId("upl_live_fallback");
  const fallbackCheck = Bun.spawnSync([
    PHP_BINARY,
    "-r",
    `
      require_once $argv[1];
      $privateRoot = realpath($argv[2]);
      $spaceId = $argv[3];
      $verId = $argv[4];
      $unreadableUpload = $argv[5];
      $liveUpload = $argv[6];
      _stattic_access_private_root($privateRoot);
      $index = _stattic_runtime_publish_session_index_store($privateRoot, $spaceId);
      $sessions = _stattic_runtime_publish_sessions_store($privateRoot, $spaceId);
      _stattic_record_store_ensure($index);
      _stattic_record_store_ensure($sessions);
      $future = gmdate('c', time() + 3600);
      _stattic_record_store_put($index, $verId, ['upload_id' => $unreadableUpload, 'expires_at' => $future]);
      $unreadablePath = _stattic_record_store_path($sessions, $unreadableUpload);
      file_put_contents($unreadablePath, json_encode([
        'upload_id' => $unreadableUpload,
        'space_id' => $spaceId,
        'version_id' => $verId,
        'manifest' => [],
        'accepted' => (object) [],
        'created_at' => gmdate('c'),
        'expires_at' => $future,
      ]) . "\\n");
      chmod($unreadablePath, 0000);
      _stattic_record_store_put($sessions, $liveUpload, [
        'upload_id' => $liveUpload,
        'space_id' => $spaceId,
        'version_id' => $verId,
        'manifest' => [],
        'accepted' => (object) [],
        'created_at' => gmdate('c'),
        'expires_at' => $future,
      ]);
      file_put_contents(_stattic_runtime_publish_session_index_marker($privateRoot, $spaceId), gmdate('c') . "\\n");
      try {
        $found = _stattic_runtime_upload_session_for_version($privateRoot, $spaceId, $verId, true);
        echo json_encode(['foundUploadId' => is_array($found) ? ($found['upload_id'] ?? null) : null]);
      } finally {
        @chmod($unreadablePath, 0644);
      }
    `,
    MANAGEMENT_PHP,
    storagePath(rt),
    spaceId,
    versionFallback,
    unreadableSessUpload,
    liveFallbackUpload,
  ]);
  expect(fallbackCheck.exitCode).toBe(0);
  const fallbackParsed = z
    .object({ foundUploadId: z.string().nullable() })
    .parse(JSON.parse(fallbackCheck.stdout.toString("utf8").trim()));
  expect(fallbackParsed.foundUploadId).toBe(liveFallbackUpload);
});

test("rejects invalid dry_run or grace_seconds payloads with 422", async () => {
  const spaceId = nextId("spc_cleanup_invalid");
  const badDryRun = await api(
    rt,
    "POST",
    `/__spacefast/api.php/spaces/${spaceId}/cleanup`,
    "cleanup_space_garbage",
    { space_id: spaceId },
    { dry_run: "yes" },
  );
  expect(badDryRun.status).toBe(422);
  expect(await errorCode(badDryRun)).toBe("validation_error");

  const badGrace = await api(
    rt,
    "POST",
    `/__spacefast/api.php/spaces/${spaceId}/cleanup`,
    "cleanup_space_garbage",
    { space_id: spaceId },
    { dry_run: true, grace_seconds: 100_000 },
  );
  expect(badGrace.status).toBe(422);
  expect(await errorCode(badGrace)).toBe("validation_error");
});
