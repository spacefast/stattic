import { afterEach, expect, test } from "bun:test";
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import {
  appendFileSync,
  chmodSync,
  copyFileSync,
  cpSync,
  existsSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  readlinkSync,
  realpathSync,
  rmSync,
  symlinkSync,
  utimesSync,
  writeFileSync,
} from "node:fs";
import os from "node:os";
import path from "node:path";

import { readActiveReleaseTarget } from "./active-release.ts";

// The installer has one mode: argv[1] carries the zip source (an https URL or
// a local path), SPACEFAST_RUNTIME_ENGINE_MD5/_REVISION/_NATIVE_SHA256 carry
// the expectations, and the JSON receipt on stdout is the whole report. No
// metadata endpoint, no callback.

type UpdateFixture = {
  root: string;
  publicRoot: string;
  installerPath: string;
  revision: string;
  zipUrl: string;
  md5: string;
  nativeSha256: string;
};

const roots: string[] = [];

afterEach(() => {
  for (const root of roots.splice(0)) {
    rmSync(root, { recursive: true, force: true });
  }
});

async function startUpdateFixture(options?: {
  revision?: string;
  publicRoot?: string;
  visitorEngine?: boolean;
  /** Change the loader payload's bytes, and with them its installed identity. */
  loaderNote?: string;
  invalidSelfTest?: boolean;
  /** Ship a `trees` entry: a plugin-like directory plus an alias into it. */
  tree?: boolean;
  treeFiles?: Readonly<Record<string, string>>;
  treeAliases?: boolean;
  /** Ship a second tree beside the first, at `wp-content/mu-plugins/other-plugin`. */
  secondTree?: boolean;
}): Promise<UpdateFixture> {
  const root = realpathSync(mkdtempSync(path.join(os.tmpdir(), "spacefast-update-installer-")));
  roots.push(root);
  const publicRoot = options?.publicRoot ?? path.join(root, "public");
  const installerRoot = path.join(publicRoot, "__spacefast");
  const payload = path.join(root, "payload");
  const revision = options?.revision ?? "9f3c2ab7d1e4a06b9f3c2ab7d1e4a06b9f3c2ab7";

  mkdirSync(installerRoot, { recursive: true });
  copyFileSync(
    path.resolve(import.meta.dirname, "../installer.php"),
    path.join(installerRoot, "engine-update.php"),
  );
  mkdirSync(path.join(payload, "bin"), { recursive: true });
  mkdirSync(path.join(payload, "engine/shared"), { recursive: true });
  const selfTest = ["#!/bin/sh"];
  const payloadFiles = ["bin/stattic-runtime", "engine-manifest.json", "engine/shared/context.php"];
  const aliases: Array<{ source: string; path: string }> = [];
  if (options?.visitorEngine) {
    mkdirSync(path.join(payload, "engine/runtime"), { recursive: true });
    mkdirSync(path.join(payload, "engine/loader"), { recursive: true });
    payloadFiles.push(
      "custom-redirects.php",
      "engine/loader/request.php",
      "engine/init.php",
      "engine/runtime/revision.php",
    );
    copyFileSync(
      path.resolve(import.meta.dirname, "../engine/loader/request.php"),
      path.join(payload, "engine/loader/request.php"),
    );
    writeFileSync(
      path.join(payload, "engine/init.php"),
      [
        "<?php",
        "require_once __DIR__ . '/shared/context.php';",
        "require_once __DIR__ . '/runtime/revision.php';",
        "header('Content-Type: application/json');",
        "echo json_encode(['context' => SPACEFAST_RUNTIME_ENGINE_REVISION, 'module' => VISITOR_MODULE_REVISION]);",
      ].join("\n"),
    );
    writeFileSync(
      path.join(payload, "engine/runtime/revision.php"),
      `<?php\nconst VISITOR_MODULE_REVISION = '${revision}';\n`,
    );
    copyFileSync(
      path.resolve(import.meta.dirname, "../custom-redirects.php"),
      path.join(payload, "custom-redirects.php"),
    );
    if (options?.loaderNote !== undefined) {
      appendFileSync(path.join(payload, "custom-redirects.php"), `// ${options.loaderNote}\n`);
    }
    aliases.push({ source: "custom-redirects.php", path: "index.php" });
  }
  selfTest.push(
    options?.invalidSelfTest
      ? `printf '%s\\n' '{"format":"wrong"}'`
      : `printf '%s\\n' '{"format":"stattic.runtime.self-test.v1"}'`,
    "",
  );
  writeFileSync(path.join(payload, "bin/stattic-runtime"), selfTest.join("\n"));
  writeFileSync(
    path.join(payload, "engine/shared/context.php"),
    `<?php\nconst SPACEFAST_RUNTIME_ENGINE_REVISION = '${revision}';\n`,
  );
  const trees: Array<{ source: string; path: string }> = [];
  const zipRoots = [...payloadFiles];
  if (options?.tree || options?.treeFiles) {
    const treeFiles = options.treeFiles ?? {
      "entry.php": "<?php // entry\n",
      "lib/deep.php": "<?php // deep\n",
    };
    for (const [relative, body] of Object.entries(treeFiles)) {
      const target = path.join(payload, "wordpress/test-plugin", relative);
      mkdirSync(path.dirname(target), { recursive: true });
      writeFileSync(target, body);
    }
    if (options.treeAliases) {
      for (const relative of Object.keys(treeFiles)) {
        const source = `wordpress/test-plugin/${relative}`;
        payloadFiles.push(source);
        aliases.push({ source, path: `wp-content/mu-plugins/test-plugin/${relative}` });
      }
    } else {
      trees.push({ source: "wordpress/test-plugin", path: "wp-content/mu-plugins/test-plugin" });
    }
    aliases.push({
      source: "wordpress/test-plugin/entry.php",
      path: "wp-content/mu-plugins/test-plugin.php",
    });
    if (options.secondTree) {
      const target = path.join(payload, "wordpress/other-plugin/other.php");
      mkdirSync(path.dirname(target), { recursive: true });
      writeFileSync(target, "<?php // other\n");
      trees.push({ source: "wordpress/other-plugin", path: "wp-content/mu-plugins/other-plugin" });
    }
    zipRoots.push("wordpress");
  }
  writeFileSync(
    path.join(payload, "engine-manifest.json"),
    `${JSON.stringify({
      files: [...payloadFiles].toSorted(),
      executables: ["bin/stattic-runtime"],
      trees: options?.treeAliases ? undefined : trees,
      aliases,
    })}\n`,
  );
  const zipPath = path.join(root, `${revision}.zip`);
  execFileSync("zip", ["-qr", zipPath, ...zipRoots], { cwd: payload });
  const md5 = createHash("md5").update(readFileSync(zipPath)).digest("hex");
  const nativeSha256 = createHash("sha256")
    .update(readFileSync(path.join(payload, "bin/stattic-runtime")))
    .digest("hex");

  return {
    root,
    publicRoot,
    installerPath: path.join(installerRoot, "engine-update.php"),
    revision,
    zipUrl: zipPath,
    md5,
    nativeSha256,
  };
}

function installRootOf(publicRoot: string): string {
  return path.join(publicRoot, ".stattic");
}

function activeReleaseRoot(publicRoot: string): string {
  const installRoot = installRootOf(publicRoot);
  return path.join(installRoot, readActiveReleaseTarget(installRoot));
}

function treeReleaseVersions(publicRoot: string): string[] {
  const root = path.join(publicRoot, "wp-content/mu-plugins/spacefast-tree-releases/test-plugin");
  return existsSync(root) ? readdirSync(root).toSorted() : [];
}

function releasePayloadIdentity(releaseRoot: string): string {
  const files: string[] = [];
  const visit = (directory: string, prefix: string): void => {
    for (const entry of readdirSync(directory, { withFileTypes: true })) {
      const relative = prefix === "" ? entry.name : `${prefix}/${entry.name}`;
      if (entry.isDirectory()) visit(path.join(directory, entry.name), relative);
      else if (entry.isFile() && relative !== ".payload-identity") files.push(relative);
      else if (!entry.isFile()) throw new Error(`unexpected release link: ${relative}`);
    }
  };
  visit(releaseRoot, "");
  const digest = createHash("sha256");
  for (const relative of files.toSorted()) {
    const target = path.join(releaseRoot, relative);
    const bytes = readFileSync(target);
    digest.update(`${relative}\0${lstatSync(target).mode & 0o7777}\0${bytes.byteLength}\0`);
    digest.update(bytes);
  }
  return digest.digest("hex");
}

function readVisitor(publicRoot: string): { context: string; module: string } {
  // SAFETY: the fixture's PHP visitor always emits this two-string JSON receipt.
  return JSON.parse(
    execFileSync("php", ["-d", "auto_prepend_file=", path.join(publicRoot, "index.php")], {
      encoding: "utf8",
      // A visitor simulation must look like a request: a bare CLI process is a
      // tool by contract and passes through the loader unserved.
      env: { ...process.env, REQUEST_METHOD: "GET", REQUEST_URI: "/" },
    }),
  ) as { context: string; module: string };
}

function publicationNonce(publicRoot: string): string {
  const proofPath = path.join(installRootOf(publicRoot), "active-release-proof.json");
  if (!existsSync(proofPath)) return "initial";
  const raw = readFileSync(proofPath, "utf8");
  const proof = JSON.parse(raw);
  return proof.publication?.nonce ?? createHash("sha256").update(raw).digest("hex");
}

async function runInstaller(
  fixture: UpdateFixture,
  options?: {
    runtimeInstanceId?: string;
    opcacheRestriction?: string;
    expectedNonce?: string;
    commandId?: string;
    zipUrl?: string;
    md5?: string;
    nativeSha256?: string;
    publicRoot?: string;
    pause?: {
      phase: "pause_before_publication" | "pause_after_commit";
      run: () => Promise<void>;
    };
    failurePhase?:
      | "pointer_publication"
      | "post_publication_check"
      | "tree_rollback"
      | "file_rollback"
      | "release_authority"
      | "release_proof"
      | "transaction_commit";
    /** Run as `--chroot-site` against this chroot, with the site's persistent data. */
    chrootSite?: { chrootRoot: string };
  },
): Promise<{ exitCode: number; stdout: string; stderr: string }> {
  const chrootSite = options?.chrootSite;
  const child = Bun.spawn({
    cmd: [
      "php",
      "-d",
      `auto_prepend_file=${chrootSite ? path.resolve(import.meta.dirname, "atomic-prepend.php") : ""}`,
      "-d",
      `opcache.restrict_api=${options?.opcacheRestriction ?? ""}`,
      fixture.installerPath,
      options?.zipUrl ?? fixture.zipUrl,
      ...(chrootSite ? ["--chroot-site"] : []),
    ],
    cwd: chrootSite ? (options?.publicRoot ?? fixture.publicRoot) : undefined,
    stdout: "pipe",
    stderr: "pipe",
    stdin: "pipe",
    env: {
      ...process.env,
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE:
        options?.expectedNonce ?? publicationNonce(options?.publicRoot ?? fixture.publicRoot),
      SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: options?.commandId ?? crypto.randomUUID(),
      SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID:
        options?.runtimeInstanceId ?? "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_MD5: options?.md5 ?? fixture.md5,
      SPACEFAST_RUNTIME_ENGINE_REVISION: fixture.revision,
      SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: options?.nativeSha256 ?? "",
      SPACEFAST_RUNTIME_PUBLIC_ROOT: options?.publicRoot ?? "",
      SPACEFAST_RUNTIME_INSTALLER_TEST_FAILURE:
        options?.pause?.phase ?? options?.failurePhase ?? "",
      SPACEFAST_RUNTIME_INSTALLER_TEST_PAUSE_FILE: path.join(fixture.root, "prepared"),
      SPACEFAST_RUNTIME_INSTALLER_TEST_RESUME_STDIN: options?.pause ? "1" : "",
      SPACEFAST_TEST_CHROOT_ROOT: chrootSite?.chrootRoot ?? "",
    },
  });
  const stdout = (async () => {
    const reader = child.stdout.getReader();
    const decoder = new TextDecoder();
    let result = "";
    try {
      if (options?.pause) {
        const signal = await reader.read();
        expect(decoder.decode(signal.value)).toBe("runtime_engine_test_paused\n");
        await options.pause.run();
        child.stdin.write("publish\n");
      }
      child.stdin.end();
      while (true) {
        const chunk = await reader.read();
        if (chunk.done) return result + decoder.decode();
        result += decoder.decode(chunk.value, { stream: true });
      }
    } catch (error) {
      child.kill("SIGKILL");
      await child.exited;
      throw error;
    } finally {
      reader.releaseLock();
    }
  })();
  const [output, stderr, exitCode] = await Promise.all([
    stdout,
    new Response(child.stderr).text(),
    child.exited,
  ]);
  return { exitCode, stdout: output, stderr };
}

test("installs the engine tree and prints the receipt", async () => {
  const fixture = await startUpdateFixture();

  const result = await runInstaller(fixture, { opcacheRestriction: "/provider-only/" });

  expect(result.stderr).toBe("");
  expect(result.exitCode).toBe(0);
  expect(JSON.parse(result.stdout)).toMatchObject({
    status: "installed",
    engine_revision: fixture.revision,
    layout: "release",
    file_count: 3,
  });
  const releaseRoot = activeReleaseRoot(fixture.publicRoot);
  expect(existsSync(path.join(releaseRoot, "engine/shared/context.php"))).toBe(true);
  expect(existsSync(path.join(releaseRoot, "bin/stattic-runtime"))).toBe(true);
});

test("keeps serving the old engine until its unattested jobs finish", async () => {
  const old = await startUpdateFixture({ revision: "old-job-admission", visitorEngine: true });
  expect((await runInstaller(old)).exitCode).toBe(0);
  const next = await startUpdateFixture({
    revision: "signed-job-admission",
    visitorEngine: true,
    publicRoot: old.publicRoot,
  });
  const queue = path.join(installRootOf(old.publicRoot), "storage/runtime/jobs/queue");
  mkdirSync(queue, { recursive: true });
  const jobPath = path.join(queue, "job_legacy.json");
  const legacy = {
    id: "job_legacy",
    status: "pending",
    payload: { _claims: { job_scope: { type: "maintenance_tick" } } },
  };
  // A request admitted by the previous HTTP loader writes its queue record
  // before releasing the same shared lock the real loader holds.
  const request = Bun.spawn({
    cmd: [
      "php",
      "-r",
      '$lock = fopen($argv[1], "ce"); flock($lock, LOCK_SH); echo "admitted\\n"; fflush(STDOUT); fgets(STDIN); file_put_contents($argv[2], $argv[3]); flock($lock, LOCK_UN);',
      path.join(installRootOf(old.publicRoot), "publication.lock"),
      jobPath,
      JSON.stringify(legacy),
    ],
    stdin: "pipe",
    stdout: "pipe",
    stderr: "pipe",
  });
  const signal = await request.stdout.getReader().read();
  expect(new TextDecoder().decode(signal.value)).toBe("admitted\n");
  const installing = runInstaller(next);
  request.stdin.write("finish\n");
  request.stdin.end();
  expect(await request.exited).toBe(0);
  const blocked = await installing;
  expect(blocked.exitCode).toBe(75);
  expect(blocked.stderr).toContain("runtime_engine_legacy_jobs_pending");
  expect(JSON.parse(readFileSync(jobPath, "utf8"))).toEqual(legacy);
  expect(readVisitor(old.publicRoot)).toEqual({ context: old.revision, module: old.revision });

  writeFileSync(jobPath, JSON.stringify({ ...legacy, status: "complete" }));
  const installed = await runInstaller(next);
  expect(installed.exitCode, installed.stderr).toBe(0);
  expect(readVisitor(old.publicRoot)).toEqual({ context: next.revision, module: next.revision });
  expect(JSON.parse(readFileSync(jobPath, "utf8")).status).toBe("complete");
});

test("a manifest tree publishes one complete docroot directory", async () => {
  const fixture = await startUpdateFixture({ tree: true });
  const publicParents = ["wp-content", "wp-content/mu-plugins"].map((relative) =>
    path.join(fixture.publicRoot, relative),
  );
  for (const directory of publicParents) {
    mkdirSync(directory);
    execFileSync("chmod", ["1775", directory]);
  }

  const result = await runInstaller(fixture);

  expect(result.exitCode).toBe(0);
  for (const directory of publicParents) {
    expect(lstatSync(directory).mode & 0o7777).toBe(0o1775);
  }
  // 3 listed files + 2 tree files staged, 2 files exposed through the public
  // tree, plus the explicit into-tree alias.
  expect(JSON.parse(result.stdout)).toMatchObject({ status: "installed", file_count: 8 });
  const releaseRoot = activeReleaseRoot(fixture.publicRoot);
  // Staged copy inside the release, like any listed file.
  expect(existsSync(path.join(releaseRoot, "wordpress/test-plugin/lib/deep.php"))).toBe(true);
  // Docroot mirror of the whole tree at its install path.
  expect(
    readFileSync(
      path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin/lib/deep.php"),
      "utf8",
    ),
  ).toBe("<?php // deep\n");
  expect(
    lstatSync(path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin")).isSymbolicLink(),
  ).toBe(true);
  const publicTree = path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin");
  const linkTarget = readlinkSync(publicTree);
  expect(path.isAbsolute(linkTarget)).toBe(false);
  expect(linkTarget).toStartWith("spacefast-tree-releases/test-plugin/");
  expect(realpathSync(publicTree)).toStartWith(
    path.join(fixture.publicRoot, "wp-content/mu-plugins/spacefast-tree-releases/test-plugin/"),
  );
  // The explicit alias whose source lives inside the tree: the file WordPress
  // auto-loads lands a level above the mirrored directory.
  expect(
    readFileSync(path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin.php"), "utf8"),
  ).toBe("<?php // entry\n");
});

test("a tree update replaces the directory without retaining removed files", async () => {
  const first = await startUpdateFixture({
    revision: "tree-release-one",
    treeAliases: true,
    treeFiles: {
      "entry.php": "<?php // entry one\n",
      "lib/deep.php": "<?php // deep one\n",
      "removed.php": "<?php // removed\n",
    },
  });
  expect((await runInstaller(first)).exitCode).toBe(0);
  const oldRelease = activeReleaseRoot(first.publicRoot);
  rmSync(path.join(oldRelease, ".payload-identity"));
  rmSync(
    path.join(
      installRootOf(first.publicRoot),
      "release-authorities",
      `${path.basename(oldRelease)}.json`,
    ),
  );

  const next = await startUpdateFixture({
    revision: "tree-release-two",
    publicRoot: first.publicRoot,
    treeFiles: {
      "entry.php": "<?php // entry two\n",
      "lib/deep.php": "<?php // deep two\n",
    },
  });
  const unownedFile = path.join(first.publicRoot, "wp-content/mu-plugins/test-plugin/customer.php");
  writeFileSync(unownedFile, "<?php // customer plugin extension\n");
  expect((await runInstaller(next)).exitCode).toBe(1);
  expect(readFileSync(unownedFile, "utf8")).toBe("<?php // customer plugin extension\n");
  rmSync(unownedFile);
  const updated = await runInstaller(next);

  expect(updated.exitCode).toBe(0);
  const publicTree = path.join(first.publicRoot, "wp-content/mu-plugins/test-plugin");
  expect(lstatSync(publicTree).isSymbolicLink()).toBe(true);
  expect(readFileSync(path.join(publicTree, "lib/deep.php"), "utf8")).toBe("<?php // deep two\n");
  expect(existsSync(path.join(publicTree, "removed.php"))).toBe(false);
  expect(realpathSync(publicTree)).toStartWith(
    path.join(first.publicRoot, "wp-content/mu-plugins/spacefast-tree-releases/test-plugin/"),
  );
  const later = await startUpdateFixture({
    revision: "tree-release-three",
    publicRoot: first.publicRoot,
    treeFiles: { "entry.php": "<?php // entry three\n" },
  });
  expect((await runInstaller(later)).exitCode).toBe(0);
  expect(readFileSync(path.join(publicTree, "entry.php"), "utf8")).toBe("<?php // entry three\n");
  expect(existsSync(path.join(publicTree, "lib/deep.php"))).toBe(false);
});

test("an out-of-tree bootstrap installer targets the configured public root", async () => {
  const fixture = await startUpdateFixture();
  const bootstrapRoot = path.join(fixture.root, "bootstrap-plugin");
  mkdirSync(bootstrapRoot, { recursive: true });
  const bootstrapInstaller = path.join(bootstrapRoot, "installer.php");
  copyFileSync(fixture.installerPath, bootstrapInstaller);

  const result = await runInstaller(
    { ...fixture, installerPath: bootstrapInstaller },
    { publicRoot: fixture.publicRoot },
  );

  expect(result.exitCode).toBe(0);
  expect(existsSync(path.join(fixture.publicRoot, ".stattic/active-release"))).toBe(true);
  expect(existsSync(path.join(fixture.root, ".stattic/active-release"))).toBe(false);
});

test("an embedded bootstrap regains control when the exact release is already current", async () => {
  const fixture = await startUpdateFixture();
  const installed = await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 });
  expect(installed.exitCode).toBe(0);

  const wrapper = path.join(fixture.root, "embedded-installer.php");
  writeFileSync(
    wrapper,
    `<?php
define('SPACEFAST_RUNTIME_INSTALLER_EMBEDDED', true);
$installer = $argv[1];
$zip = $argv[2];
$argv = [$installer, $zip];
require $installer;
echo "embedded-returned\\n";
`,
  );
  const child = Bun.spawn({
    cmd: ["php", "-d", "auto_prepend_file=", wrapper, fixture.installerPath, fixture.zipUrl],
    stdout: "pipe",
    stderr: "pipe",
    env: {
      ...process.env,
      SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: publicationNonce(fixture.publicRoot),
      SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: crypto.randomUUID(),
      SPACEFAST_RUNTIME_ENGINE_MD5: fixture.md5,
      SPACEFAST_RUNTIME_ENGINE_REVISION: fixture.revision,
      SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: fixture.nativeSha256,
    },
  });
  const [stdout, stderr, exitCode] = await Promise.all([
    new Response(child.stdout).text(),
    new Response(child.stderr).text(),
    child.exited,
  ]);

  expect(exitCode).toBe(0);
  expect(stderr).toBe("");
  expect(stdout).toContain('"status": "current"');
  expect(stdout).toContain("embedded-returned");
});

test("repairs public loader drift before syncing", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true });
  await runInstaller(fixture);

  const marker = path.join(fixture.publicRoot, ".stattic/loader-version");
  writeFileSync(marker, `${"0".repeat(64)}\n`);
  const repaired = await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 });
  expect(repaired.exitCode).toBe(0);
  expect(JSON.parse(repaired.stdout)).toMatchObject({ status: "installed" });
  expect(readFileSync(marker, "utf8")).not.toBe(`${"0".repeat(64)}\n`);
  expect(readVisitor(fixture.publicRoot)).toEqual({
    context: fixture.revision,
    module: fixture.revision,
  });

  const current = await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 });

  expect(current.exitCode).toBe(0);
  expect(JSON.parse(current.stdout)).toMatchObject({
    status: "current",
    engine_revision: fixture.revision,
  });

  const loader = path.join(fixture.publicRoot, "index.php");
  writeFileSync(loader, "<?php // corrupted regular alias\n");
  const regularRepair = await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 });
  expect(regularRepair.exitCode).toBe(0);
  expect(JSON.parse(regularRepair.stdout)).toMatchObject({ status: "installed" });
  expect(readVisitor(fixture.publicRoot)).toEqual({
    context: fixture.revision,
    module: fixture.revision,
  });
  rmSync(loader);
  symlinkSync(path.join(activeReleaseRoot(fixture.publicRoot), "custom-redirects.php"), loader);
  const symlinkRepair = await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 });

  expect(symlinkRepair.exitCode).toBe(0);
  expect(JSON.parse(symlinkRepair.stdout)).toMatchObject({ status: "installed" });
  expect(lstatSync(loader).isSymbolicLink()).toBe(false);
  expect(readVisitor(fixture.publicRoot)).toEqual({
    context: fixture.revision,
    module: fixture.revision,
  });
});

test("repairs immutable release bytes and modes before syncing", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true, tree: true });
  expect(JSON.parse((await runInstaller(fixture)).stdout)).toMatchObject({ loader: "installed" });
  const firstRelease = activeReleaseRoot(fixture.publicRoot);
  const treeFile = path.join(firstRelease, "wordpress/test-plugin/lib/deep.php");
  const treeBytes = readFileSync(treeFile);
  writeFileSync(treeFile, "<?php // corrupt immutable tree\n");
  expect(
    JSON.parse((await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 })).stdout),
  ).toMatchObject({
    status: "installed",
  });
  expect(activeReleaseRoot(fixture.publicRoot)).not.toBe(firstRelease);
  expect(
    readFileSync(
      path.join(activeReleaseRoot(fixture.publicRoot), "wordpress/test-plugin/lib/deep.php"),
    ),
  ).toEqual(treeBytes);

  const secondRelease = activeReleaseRoot(fixture.publicRoot);
  const engineFile = path.join(secondRelease, "engine/init.php");
  const engineBytes = readFileSync(engineFile);
  writeFileSync(engineFile, "<?php // corrupt immutable engine\n");
  expect(
    JSON.parse((await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 })).stdout),
  ).toMatchObject({
    status: "installed",
  });
  expect(activeReleaseRoot(fixture.publicRoot)).not.toBe(secondRelease);
  expect(readFileSync(path.join(activeReleaseRoot(fixture.publicRoot), "engine/init.php"))).toEqual(
    engineBytes,
  );

  const thirdRelease = activeReleaseRoot(fixture.publicRoot);
  chmodSync(path.join(thirdRelease, "bin/stattic-runtime"), 0o644);
  expect(
    JSON.parse((await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 })).stdout),
  ).toMatchObject({
    status: "installed",
  });
  expect(activeReleaseRoot(fixture.publicRoot)).not.toBe(thirdRelease);
  expect(
    lstatSync(path.join(activeReleaseRoot(fixture.publicRoot), "bin/stattic-runtime")).mode & 0o777,
  ).toBe(0o755);

  const publicTree = path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin");
  writeFileSync(path.join(publicTree, "lib/deep.php"), "<?php // corrupt public copy\n");
  const publicRepair = await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 });
  expect(publicRepair.exitCode).toBe(0);
  expect(JSON.parse(publicRepair.stdout)).toMatchObject({ status: "installed" });
  expect(readFileSync(path.join(publicTree, "lib/deep.php"))).toEqual(treeBytes);
});

test("replaces stale native bytes even when the installed revision matches", async () => {
  // A matching revision string alone must not vouch for the binary: with the
  // digest stated and mismatched, the installer reinstalls.
  const fixture = await startUpdateFixture();
  await runInstaller(fixture);
  const installedNative = path.join(activeReleaseRoot(fixture.publicRoot), "bin/stattic-runtime");
  const expectedNative = readFileSync(installedNative);
  writeFileSync(installedNative, "stale native bytes");

  const repaired = await runInstaller(fixture, { nativeSha256: fixture.nativeSha256 });

  expect(repaired.exitCode).toBe(0);
  expect(JSON.parse(repaired.stdout)).toMatchObject({ status: "installed" });
  expect(
    readFileSync(path.join(activeReleaseRoot(fixture.publicRoot), "bin/stattic-runtime")),
  ).toEqual(expectedNative);
  expect(readFileSync(installedNative, "utf8")).toBe("stale native bytes");
});

test("refuses a non-loopback plain-http zip URL", async () => {
  const fixture = await startUpdateFixture();

  const result = await runInstaller(fixture, {
    zipUrl: "http://example.com/engines/whatever.zip",
  });

  expect(result.exitCode).toBe(1);
  expect(result.stderr).toContain("runtime_engine_zip_url_insecure");
});

test("fails on an md5 mismatch and leaves no downloaded artifacts behind", async () => {
  const old = await startUpdateFixture({ revision: "old-staging-release", visitorEngine: true });
  expect((await runInstaller(old)).exitCode).toBe(0);
  const fixture = await startUpdateFixture({
    revision: "new-staging-release",
    visitorEngine: true,
    publicRoot: old.publicRoot,
  });

  const result = await runInstaller(fixture, { md5: "0".repeat(32) });

  expect(result.exitCode).toBe(1);
  expect(result.stderr).toContain("runtime_engine_md5_mismatch");
  // A caller retrying a corrupt artifact must not accumulate downloads until
  // the disk fills.
  const incoming = path.join(fixture.publicRoot, ".stattic/incoming");
  const leftovers = existsSync(incoming)
    ? readdirSync(incoming).filter((name) => name.endsWith(".zip"))
    : [];
  expect(leftovers).toEqual([]);
  expect(readVisitor(fixture.publicRoot)).toEqual({
    context: "old-staging-release",
    module: "old-staging-release",
  });
});

test("keeps the old engine usable when staged validation fails", async () => {
  const old = await startUpdateFixture({ revision: "old-validation-release", visitorEngine: true });
  expect((await runInstaller(old)).exitCode).toBe(0);
  const oldRelease = activeReleaseRoot(old.publicRoot);
  const oldPointer = readFileSync(path.join(old.publicRoot, ".stattic/active-release"), "utf8");
  rmSync(path.join(oldRelease, ".payload-identity"));
  const fixture = await startUpdateFixture({
    revision: "new-validation-release",
    visitorEngine: true,
    invalidSelfTest: true,
    publicRoot: old.publicRoot,
  });

  const result = await runInstaller(fixture);

  expect(result.exitCode).toBe(1);
  expect(result.stderr).toContain("runtime_native_self_test_failed:bin/stattic-runtime");
  expect(readFileSync(path.join(old.publicRoot, ".stattic/active-release"), "utf8")).toBe(
    oldPointer,
  );
  expect(existsSync(path.join(oldRelease, ".payload-identity"))).toBe(false);
  expect(readVisitor(fixture.publicRoot)).toEqual({
    context: "old-validation-release",
    module: "old-validation-release",
  });
});

test("keeps the active engine usable when pointer publication fails", async () => {
  const old = await startUpdateFixture({
    revision: "old-pointer-release",
    visitorEngine: true,
    treeFiles: {
      "entry.php": "<?php // old pointer entry\n",
      "removed.php": "<?php // old pointer removed\n",
    },
  });
  expect((await runInstaller(old)).exitCode).toBe(0);
  const publicTree = path.join(old.publicRoot, "wp-content/mu-plugins/test-plugin");
  const publicLoader = path.join(old.publicRoot, "wp-content/mu-plugins/test-plugin.php");
  const loaderMarker = path.join(old.publicRoot, ".stattic/loader-version");
  const oldTreeTarget = realpathSync(publicTree);
  const oldTreeVersions = treeReleaseVersions(old.publicRoot);
  const oldLoaderBytes = readFileSync(publicLoader);
  const oldMarkerBytes = readFileSync(loaderMarker);
  const fixture = await startUpdateFixture({
    revision: "new-pointer-release",
    visitorEngine: true,
    loaderNote: "new pointer loader",
    treeFiles: { "entry.php": "<?php // new pointer entry\n" },
    publicRoot: old.publicRoot,
  });

  const result = await runInstaller(fixture, { failurePhase: "pointer_publication" });

  expect(result.exitCode).toBe(1);
  expect(result.stderr).toContain("runtime_engine_pointer_publication_failed");
  expect(readVisitor(fixture.publicRoot)).toEqual({
    context: "old-pointer-release",
    module: "old-pointer-release",
  });
  expect(realpathSync(publicTree)).toBe(oldTreeTarget);
  expect(treeReleaseVersions(old.publicRoot)).toEqual(oldTreeVersions);
  expect(readFileSync(path.join(publicTree, "removed.php"), "utf8")).toContain("old pointer");
  expect(readFileSync(publicLoader)).toEqual(oldLoaderBytes);
  expect(readFileSync(loaderMarker)).toEqual(oldMarkerBytes);
});

test("rolls back the pointer when the post-publication check fails", async () => {
  const old = await startUpdateFixture({
    revision: "old-postcheck-release",
    visitorEngine: true,
    treeFiles: {
      "entry.php": "<?php // old postcheck entry\n",
      "removed.php": "<?php // old postcheck removed\n",
    },
  });
  expect((await runInstaller(old)).exitCode).toBe(0);
  expect(readVisitor(old.publicRoot)).toEqual({
    context: old.revision,
    module: old.revision,
  });
  const publicTree = path.join(old.publicRoot, "wp-content/mu-plugins/test-plugin");
  const publicLoader = path.join(old.publicRoot, "wp-content/mu-plugins/test-plugin.php");
  const loaderMarker = path.join(old.publicRoot, ".stattic/loader-version");
  const oldTreeTarget = realpathSync(publicTree);
  const oldTreeVersions = treeReleaseVersions(old.publicRoot);
  const oldLoaderBytes = readFileSync(publicLoader);
  const oldMarkerBytes = readFileSync(loaderMarker);
  const next = await startUpdateFixture({
    revision: "new-postcheck-release",
    visitorEngine: true,
    loaderNote: "new postcheck loader",
    publicRoot: old.publicRoot,
  });

  const result = await runInstaller(next, { failurePhase: "post_publication_check" });

  expect(result.exitCode).toBe(1);
  expect(JSON.parse(result.stdout)).toMatchObject({
    status: "failed",
    reason: "runtime_engine_post_publication_check_failed",
    rolled_back: true,
  });
  expect(readVisitor(old.publicRoot)).toEqual({
    context: old.revision,
    module: old.revision,
  });
  expect(realpathSync(publicTree)).toBe(oldTreeTarget);
  expect(treeReleaseVersions(old.publicRoot)).toEqual(oldTreeVersions);
  expect(readFileSync(path.join(publicTree, "removed.php"), "utf8")).toContain("old postcheck");
  expect(readFileSync(publicLoader)).toEqual(oldLoaderBytes);
  expect(readFileSync(loaderMarker)).toEqual(oldMarkerBytes);
});

for (const [name, pointerValue] of [
  ["malformed", "../../outside\n"],
  ["dangling", "releases/missing-release\n"],
] as const) {
  test(`preserves a ${name} regular active pointer when staging fails`, async () => {
    const fixture = await startUpdateFixture();
    const installRoot = path.join(fixture.publicRoot, ".stattic");
    mkdirSync(path.join(installRoot, "releases"), { recursive: true });
    const pointer = path.join(installRoot, "active-release");
    writeFileSync(pointer, pointerValue);

    const result = await runInstaller(fixture, { md5: "0".repeat(32) });

    expect(result.exitCode).toBe(1);
    expect(result.stderr).toContain("runtime_engine_md5_mismatch");
    expect(readFileSync(pointer, "utf8")).toBe(pointerValue);
  });
}

test("fails closed without removing an unsupported active pointer", async () => {
  const fixture = await startUpdateFixture();
  const installRoot = path.join(fixture.publicRoot, ".stattic");
  mkdirSync(installRoot, { recursive: true });
  const pointer = path.join(installRoot, "active-release");
  symlinkSync("releases/external-release", pointer);

  const result = await runInstaller(fixture);

  expect(result.exitCode).toBe(1);
  expect(result.stderr).toContain("runtime_engine_active_pointer_invalid");
  expect(lstatSync(pointer).isSymbolicLink()).toBe(true);
  expect(readlinkSync(pointer)).toBe("releases/external-release");
});

test("fails closed when a regular pointer names a symlinked release", async () => {
  const fixture = await startUpdateFixture();
  const installRoot = path.join(fixture.publicRoot, ".stattic");
  const releasesRoot = path.join(installRoot, "releases");
  mkdirSync(releasesRoot, { recursive: true });
  symlinkSync(fixture.root, path.join(releasesRoot, "linked-release"));
  const pointer = path.join(installRoot, "active-release");
  writeFileSync(pointer, "releases/linked-release\n");

  const result = await runInstaller(fixture);

  expect(result.exitCode).toBe(1);
  expect(result.stderr).toContain("runtime_engine_active_pointer_invalid");
  expect(readFileSync(pointer, "utf8")).toBe("releases/linked-release\n");
  expect(lstatSync(path.join(releasesRoot, "linked-release")).isSymbolicLink()).toBe(true);
});

test("preserves a corrupt release pointer until replacement staging succeeds", async () => {
  const fixture = await startUpdateFixture();
  const installRoot = path.join(fixture.publicRoot, ".stattic");
  const corrupt = path.join(installRoot, "releases/corrupt-release");
  mkdirSync(corrupt, { recursive: true });
  writeFileSync(path.join(corrupt, "sentinel"), "keep-corrupt-release");
  const pointer = path.join(installRoot, "active-release");
  writeFileSync(pointer, "releases/corrupt-release\n");

  const result = await runInstaller(fixture, { md5: "0".repeat(32) });

  expect(result.exitCode).toBe(1);
  expect(result.stderr).toContain("runtime_engine_md5_mismatch");
  expect(readFileSync(pointer, "utf8")).toBe("releases/corrupt-release\n");
  expect(readFileSync(path.join(corrupt, "sentinel"), "utf8")).toBe("keep-corrupt-release");
});

test("rejects an unowned directory at a newly introduced public tree", async () => {
  const fixture = await startUpdateFixture({ tree: true });
  const target = path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin");
  mkdirSync(target, { recursive: true });
  writeFileSync(path.join(target, "sentinel.txt"), "user-owned");

  const result = await runInstaller(fixture);

  expect(result.exitCode).toBe(1);
  expect(result.stderr).toContain("runtime_engine_tree_target_unowned");
  expect(readFileSync(path.join(target, "sentinel.txt"), "utf8")).toBe("user-owned");
  expect(lstatSync(target).isDirectory()).toBe(true);
});

for (const privatePath of [".stattic", ".stattic/incoming", ".stattic/releases"] as const) {
  test(`rejects a symlinked ${privatePath} root without writing through it`, async () => {
    const fixture = await startUpdateFixture();
    const outside = path.join(fixture.root, `outside-${path.basename(privatePath)}`);
    mkdirSync(outside, { recursive: true });
    writeFileSync(path.join(outside, "sentinel"), "outside-safe");
    const target = path.join(fixture.publicRoot, privatePath);
    mkdirSync(path.dirname(target), { recursive: true });
    symlinkSync(outside, target);

    const result = await runInstaller(fixture);

    expect(result.exitCode).toBe(1);
    expect(result.stderr).toMatch(/runtime_engine_(?:install_root|incoming|releases)_invalid/);
    expect(readFileSync(path.join(outside, "sentinel"), "utf8")).toBe("outside-safe");
    expect(readdirSync(outside)).toEqual(["sentinel"]);
  });
}

test("retires owned plugin paths without trusting a forged release manifest", async () => {
  const old = await startUpdateFixture({ revision: "retirement-old", tree: true });
  expect((await runInstaller(old)).exitCode).toBe(0);
  const publicTree = path.join(old.publicRoot, "wp-content/mu-plugins/test-plugin");
  const publicLoader = path.join(old.publicRoot, "wp-content/mu-plugins/test-plugin.php");
  const wpConfig = path.join(old.publicRoot, "wp-config.php");
  writeFileSync(wpConfig, "<?php // sentinel config\n");
  const forged = path.join(old.publicRoot, ".stattic/releases/release-forged");
  cpSync(activeReleaseRoot(old.publicRoot), forged, { recursive: true });
  // SAFETY: startUpdateFixture writes this manifest with the alias and file arrays used below.
  const forgedManifest = JSON.parse(
    readFileSync(path.join(forged, "engine-manifest.json"), "utf8"),
  ) as {
    aliases: Array<{ source: string; path: string }>;
    files: string[];
  };
  forgedManifest.files.push("forged.php");
  forgedManifest.aliases.push({ source: "forged.php", path: "wp-config.php" });
  writeFileSync(path.join(forged, "forged.php"), "<?php // sentinel config\n");
  writeFileSync(path.join(forged, "engine-manifest.json"), `${JSON.stringify(forgedManifest)}\n`);
  writeFileSync(path.join(forged, ".payload-identity"), `${releasePayloadIdentity(forged)}\n`);
  const next = await startUpdateFixture({
    revision: "retirement-new",
    publicRoot: old.publicRoot,
  });

  expect((await runInstaller(next)).exitCode).toBe(0);

  expect(existsSync(publicTree)).toBe(false);
  expect(existsSync(publicLoader)).toBe(false);
  expect(readFileSync(wpConfig, "utf8")).toBe("<?php // sentinel config\n");
});

for (const failurePhase of ["tree_rollback", "file_rollback"] as const) {
  test(`preserves recovery artifacts when ${failurePhase.replace("_", " ")} fails`, async () => {
    const old = await startUpdateFixture({
      revision: `old-${failurePhase}`,
      visitorEngine: true,
      tree: true,
    });
    expect((await runInstaller(old)).exitCode).toBe(0);
    const publicTree = path.join(old.publicRoot, "wp-content/mu-plugins/test-plugin");
    const publicAlias = path.join(old.publicRoot, "index.php");
    const loaderMarker = path.join(old.publicRoot, ".stattic/loader-version");
    const oldAliasBytes = readFileSync(publicAlias);
    const oldMarkerBytes = readFileSync(loaderMarker);
    if (failurePhase === "tree_rollback") {
      const oldTreeVersion = realpathSync(publicTree);
      rmSync(publicTree);
      cpSync(oldTreeVersion, publicTree, { recursive: true });
    }
    const releasesRoot = path.join(old.publicRoot, ".stattic/releases");
    const releaseCount = readdirSync(releasesRoot).length;
    const next = await startUpdateFixture({
      revision: `new-${failurePhase}`,
      visitorEngine: true,
      loaderNote: failurePhase,
      treeFiles: { "entry.php": `<?php // ${failurePhase}\n` },
      publicRoot: old.publicRoot,
    });

    const failed = await runInstaller(next, {
      failurePhase,
    });

    expect(failed.exitCode).toBe(1);
    expect(JSON.parse(failed.stdout)).toMatchObject({ rolled_back: false });
    expect(failed.stderr).toContain("runtime_engine_rollback_incomplete");
    expect(readdirSync(releasesRoot).length).toBeGreaterThan(releaseCount);
    const journal = path.join(old.publicRoot, ".stattic/rollback-failure.json");
    expect(JSON.parse(readFileSync(journal, "utf8"))).toMatchObject({
      format: "spacefast.runtime.rollback-failure.v1",
      result: { [failurePhase === "tree_rollback" ? "trees" : "files"]: false },
    });
    if (failurePhase === "tree_rollback") {
      expect(JSON.parse(readFileSync(journal, "utf8"))).toMatchObject({
        result: { files: false, trees: false },
      });
      expect(readFileSync(publicAlias)).not.toEqual(oldAliasBytes);
      expect(readFileSync(loaderMarker)).not.toEqual(oldMarkerBytes);
      expect(
        readdirSync(path.dirname(publicTree)).some((name) =>
          name.startsWith("test-plugin.previous."),
        ),
      ).toBe(true);
    } else {
      expect(
        readdirSync(old.publicRoot).some((name) => name.startsWith("index.php.previous.")),
      ).toBe(true);
    }

    const repaired = await runInstaller(old, { nativeSha256: old.nativeSha256 });
    expect(repaired.exitCode, repaired.stderr).toBe(0);
    expect(readVisitor(old.publicRoot)).toEqual({ context: old.revision, module: old.revision });
    expect(existsSync(journal)).toBe(false);
    expect(readdirSync(old.publicRoot).filter((name) => name.includes(".previous."))).toEqual([]);
    expect(
      readdirSync(path.dirname(publicTree)).filter((name) => name.includes(".previous.")),
    ).toEqual([]);
    expect(treeReleaseVersions(old.publicRoot)).toHaveLength(1);
  });
}

test("a hard-killed publication stays gated until a retry fully converges", async () => {
  const old = await startUpdateFixture({
    revision: "old-hard-crash",
    visitorEngine: true,
    tree: true,
  });
  expect((await runInstaller(old)).exitCode).toBe(0);
  const next = await startUpdateFixture({
    revision: "new-hard-crash",
    visitorEngine: true,
    loaderNote: "hard crash",
    treeFiles: { "entry.php": "<?php // new hard crash\n" },
    publicRoot: old.publicRoot,
  });
  const pauseFile = path.join(next.root, "publication-paused");
  const expectedNonce = publicationNonce(old.publicRoot);
  const commandId = crypto.randomUUID();
  const child = Bun.spawn({
    cmd: ["php", "-d", "auto_prepend_file=", next.installerPath, next.zipUrl],
    stdout: "pipe",
    stderr: "pipe",
    env: {
      ...process.env,
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: expectedNonce,
      SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: commandId,
      SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_MD5: next.md5,
      SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: next.nativeSha256,
      SPACEFAST_RUNTIME_ENGINE_REVISION: next.revision,
      SPACEFAST_RUNTIME_INSTALLER_TEST_FAILURE: "pause_after_first_tree",
      SPACEFAST_RUNTIME_INSTALLER_TEST_PAUSE_FILE: pauseFile,
    },
  });
  const stdout = child.stdout.getReader().read();
  const stderr = new Response(child.stderr).text();
  try {
    const signal = await stdout;
    expect(new TextDecoder().decode(signal.value)).toBe("runtime_engine_test_paused\n");
  } finally {
    child.kill(9);
  }
  expect(existsSync(pauseFile)).toBe(true);
  child.kill(9);
  const [exitCode] = await Promise.all([child.exited, stdout, stderr]);
  expect(exitCode).not.toBe(0);

  // Sync consumes this SSH proof before enabling any shared selection. A
  // killed publication still names the old release and explicitly stays busy.
  const publicationProof = () => {
    const result = Bun.spawnSync({
      cmd: ["php", "-d", "auto_prepend_file=", next.installerPath, "--proof"],
      cwd: old.publicRoot,
      stdin: new TextEncoder().encode(
        JSON.stringify({ runtime_instance_id: "installer-test-instance" }),
      ),
      env: { ...process.env, SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance" },
    });
    expect(result.exitCode, result.stderr.toString()).toBe(0);
    return JSON.parse(result.stdout.toString());
  };
  expect(publicationProof()).toMatchObject({ engine_revision: old.revision, in_progress: true });

  const transaction = path.join(old.publicRoot, ".stattic/install-transaction.json");
  expect(existsSync(transaction)).toBe(true);
  const userAliasBackup = path.join(old.publicRoot, "index.php.previous.4242-deadbeef");
  const userTreeBackup = path.join(
    old.publicRoot,
    "wp-content/mu-plugins/test-plugin.previous.4242-deadbeef",
  );
  writeFileSync(userAliasBackup, "user-owned alias backup\n");
  mkdirSync(userTreeBackup, { recursive: true });
  writeFileSync(path.join(userTreeBackup, "sentinel.txt"), "user-owned tree backup\n");
  const gated = Bun.spawnSync({
    cmd: ["php", "-d", "auto_prepend_file=", path.join(old.publicRoot, "index.php")],
    env: { ...process.env, REQUEST_METHOD: "GET", REQUEST_URI: "/" },
  });
  expect(JSON.parse(gated.stdout.toString())).toMatchObject({
    code: "runtime_engine_update_busy",
    status: 503,
  });

  const reservedNonce = publicationNonce(old.publicRoot);
  expect(reservedNonce).not.toBe(expectedNonce);
  const failedRetry = await runInstaller(next, {
    expectedNonce,
    commandId,
    failurePhase: "post_publication_check",
    nativeSha256: next.nativeSha256,
  });
  expect(failedRetry.exitCode).toBe(1);
  expect(JSON.parse(failedRetry.stdout)).toMatchObject({ rolled_back: false });
  expect(existsSync(transaction)).toBe(true);
  const stillGated = Bun.spawnSync({
    cmd: ["php", "-d", "auto_prepend_file=", path.join(old.publicRoot, "index.php")],
    env: { ...process.env, REQUEST_METHOD: "GET", REQUEST_URI: "/" },
  });
  expect(JSON.parse(stillGated.stdout.toString())).toMatchObject({
    code: "runtime_engine_update_busy",
    status: 503,
  });

  const repaired = await runInstaller(next, {
    expectedNonce,
    commandId,
    nativeSha256: next.nativeSha256,
  });
  expect(publicationNonce(old.publicRoot)).toBe(reservedNonce);
  expect(repaired.exitCode, repaired.stderr).toBe(0);
  expect(publicationProof()).toMatchObject({
    engine_revision: next.revision,
    in_progress: false,
    publication: { command_id: commandId },
  });
  expect(readVisitor(old.publicRoot)).toEqual({ context: next.revision, module: next.revision });
  expect(existsSync(transaction)).toBe(false);
  expect(existsSync(path.join(old.publicRoot, ".stattic/rollback-failure.json"))).toBe(false);
  expect(readFileSync(userAliasBackup, "utf8")).toBe("user-owned alias backup\n");
  expect(readFileSync(path.join(userTreeBackup, "sentinel.txt"), "utf8")).toBe(
    "user-owned tree backup\n",
  );
  expect(
    readFileSync(path.join(old.publicRoot, "wp-content/mu-plugins/test-plugin/entry.php"), "utf8"),
  ).toBe("<?php // new hard crash\n");
  expect(treeReleaseVersions(old.publicRoot)).toHaveLength(1);
});

test("serves only complete old or new revisions while the real installer flips the release", async () => {
  const oldRevision = "old-concurrent-release";
  const old = await startUpdateFixture({
    revision: oldRevision,
    visitorEngine: true,
    tree: true,
  });
  expect((await runInstaller(old)).exitCode).toBe(0);
  const fixture = await startUpdateFixture({
    revision: "new-concurrent-release",
    visitorEngine: true,
    treeFiles: {
      "entry.php": "<?php // prepared entry\n",
      ...Object.fromEntries(
        Array.from({ length: 3000 }, (_, index) => [
          `lib/module-${index}.php`,
          `<?php // ${"prepared".repeat(512)}\n`,
        ]),
      ),
    },
    loaderNote: "new loader",
    publicRoot: old.publicRoot,
  });
  writeFileSync(path.join(fixture.publicRoot, ".stattic/storage/sentinel"), "keep-storage");
  mkdirSync(path.join(fixture.publicRoot, ".stattic/incoming"), { recursive: true });
  writeFileSync(path.join(fixture.publicRoot, ".stattic/incoming/sentinel"), "keep-scratch");

  const reservation = Bun.serve({
    hostname: "127.0.0.1",
    port: 0,
    fetch: () => new Response("reserved"),
  });
  const port = reservation.port;
  reservation.stop(true);
  const php = Bun.spawn({
    cmd: [
      "php",
      "-d",
      "auto_prepend_file=",
      "-d",
      "opcache.enable_cli=1",
      "-d",
      "opcache.validate_timestamps=1",
      "-S",
      `127.0.0.1:${port}`,
      path.join(fixture.publicRoot, "index.php"),
    ],
    cwd: fixture.publicRoot,
    stdout: "ignore",
    stderr: "ignore",
  });
  const url = `http://127.0.0.1:${port}/visitor`;
  try {
    let ready: Response | null = null;
    const readyDeadline = Date.now() + 10_000;
    while (ready === null && Date.now() < readyDeadline) {
      ready = await fetch(url).catch(() => null);
    }
    expect(ready?.status).toBe(200);

    const observations: Array<{ status: number; body: string }> = [];
    let pumping = true;
    const pump = (async () => {
      // oxlint-disable-next-line no-unmodified-loop-condition -- the installer task stops the request pump after observing the new release
      while (pumping) {
        const response = await fetch(url);
        observations.push({ status: response.status, body: await response.text() });
      }
    })();

    const oldDeadline = Date.now() + 10_000;
    while (
      !observations.some((entry) => entry.body.includes(oldRevision)) &&
      Date.now() < oldDeadline
    ) {
      await fetch(url);
    }
    expect(observations.some((entry) => entry.body.includes(oldRevision))).toBe(true);
    const installed = await runInstaller(fixture, {
      pause: {
        phase: "pause_before_publication",
        run: async () => {
          const response = await fetch(url);
          expect(response.status).toBe(200);
          expect(await response.json()).toEqual({ context: oldRevision, module: oldRevision });
        },
      },
    });
    expect(installed.exitCode, installed.stderr).toBe(0);
    const newDeadline = Date.now() + 10_000;
    while (
      !observations.some((entry) => entry.body.includes(fixture.revision)) &&
      Date.now() < newDeadline
    ) {
      await fetch(url);
    }
    pumping = false;
    await pump;

    const unavailable = observations.filter((entry) => entry.status === 503);
    const decoded = observations
      .filter((entry) => entry.status === 200)
      .map((entry) => ({
        status: entry.status,
        // SAFETY: the same fixture visitor produced every captured JSON body.
        body: JSON.parse(entry.body) as { context: string; module: string },
      }));
    expect(decoded.length).toBeGreaterThan(1);
    expect(decoded.some((entry) => entry.body.context === oldRevision)).toBe(true);
    expect(decoded.some((entry) => entry.body.context === fixture.revision)).toBe(true);
    expect(unavailable).toEqual([]);
    expect(
      decoded.filter(
        (entry) =>
          entry.status !== 200 ||
          entry.body.context !== entry.body.module ||
          ![oldRevision, fixture.revision].includes(entry.body.context),
      ),
    ).toEqual([]);
    expect(readFileSync(path.join(fixture.publicRoot, ".stattic/storage/sentinel"), "utf8")).toBe(
      "keep-storage",
    );
    expect(readFileSync(path.join(fixture.publicRoot, ".stattic/incoming/sentinel"), "utf8")).toBe(
      "keep-scratch",
    );
    expect(existsSync(path.join(activeReleaseRoot(fixture.publicRoot), "engine/init.php"))).toBe(
      true,
    );
  } finally {
    php.kill("SIGKILL");
    await php.exited;
  }
}, 20_000);

test("a killed preparation leaves only private scratch under the staging owner", async () => {
  const old = await startUpdateFixture({
    revision: "old-private-prepare",
    visitorEngine: true,
    tree: true,
  });
  expect((await runInstaller(old)).exitCode).toBe(0);
  const publishedTrees = treeReleaseVersions(old.publicRoot);
  const next = await startUpdateFixture({
    revision: "new-private-prepare",
    visitorEngine: true,
    loaderNote: "private preparation",
    tree: true,
    publicRoot: old.publicRoot,
  });
  await expect(
    runInstaller(next, {
      pause: {
        phase: "pause_before_publication",
        run: async () => {
          expect(readVisitor(old.publicRoot)).toEqual({
            context: old.revision,
            module: old.revision,
          });
          expect(treeReleaseVersions(old.publicRoot)).toEqual(publishedTrees);
          throw new Error("kill private preparation");
        },
      },
    }),
  ).rejects.toThrow("kill private preparation");
  expect(
    readdirSync(old.publicRoot).filter((name) => name.startsWith(".spacefast-alias-")),
  ).toEqual([]);
  expect(treeReleaseVersions(old.publicRoot)).toEqual(publishedTrees);
  const incoming = path.join(installRootOf(old.publicRoot), "incoming");
  const scratch = readdirSync(incoming).filter((name) => /^public-(tree|alias)-/.test(name));
  expect(scratch.some((name) => name.startsWith("public-tree-"))).toBe(true);
  expect(scratch.some((name) => name.startsWith("public-alias-"))).toBe(true);
  for (const name of scratch) utimesSync(path.join(incoming, name), 0, 0);
  const retried = await runInstaller(next);
  expect(retried.exitCode, retried.stderr).toBe(0);
  // Stale scratch from the killed run is build output, so the retry removes it.
  for (const name of scratch) expect(existsSync(path.join(incoming, name))).toBe(false);
  expect(readVisitor(old.publicRoot)).toEqual({ context: next.revision, module: next.revision });
});

test("an install keeps the active and previous releases and prunes older ones", async () => {
  const first = await startUpdateFixture({ revision: "prune-first" });
  expect((await runInstaller(first)).exitCode).toBe(0);
  const installNext = async (revision: string) => {
    const fixture = await startUpdateFixture({ revision, publicRoot: first.publicRoot });
    const result = await runInstaller(fixture);
    expect(result.exitCode, result.stderr).toBe(0);
    return activeReleaseRoot(first.publicRoot);
  };
  const oldest = activeReleaseRoot(first.publicRoot);
  const middle = await installNext("prune-middle");
  const previous = await installNext("prune-previous");
  // Releases younger than an hour are kept; age the ones this test expects gone.
  for (const release of [oldest, middle, previous]) utimesSync(release, 0, 0);

  const active = await installNext("prune-active");

  const installRoot = installRootOf(first.publicRoot);
  const kept = readdirSync(path.join(installRoot, "releases")).toSorted();
  expect(kept).toEqual([path.basename(active), path.basename(previous)].toSorted());
  expect(readdirSync(path.join(installRoot, "release-authorities")).toSorted()).toEqual(
    kept.map((name) => `${name}.json`),
  );
});

test("keeps serving a committed release if cleanup is interrupted", async () => {
  const old = await startUpdateFixture({
    revision: "old-cleanup",
    visitorEngine: true,
    tree: true,
  });
  expect((await runInstaller(old)).exitCode).toBe(0);
  const next = await startUpdateFixture({
    revision: "new-cleanup",
    visitorEngine: true,
    tree: true,
    publicRoot: old.publicRoot,
  });
  const installRoot = installRootOf(old.publicRoot);
  const transactionPath = path.join(installRoot, "install-transaction.json");
  await expect(
    runInstaller(next, {
      pause: {
        phase: "pause_after_commit",
        run: async () => {
          expect(readVisitor(old.publicRoot)).toEqual({
            context: next.revision,
            module: next.revision,
          });
          const transaction = readFileSync(transactionPath, "utf8");
          writeFileSync(
            transactionPath,
            JSON.stringify({ ...JSON.parse(transaction), release: "releases/wrong-release" }),
          );
          expect(readVisitor(old.publicRoot)).toMatchObject({ code: "runtime_engine_update_busy" });
          writeFileSync(transactionPath, transaction);
          throw new Error("interrupt committed cleanup");
        },
      },
    }),
  ).rejects.toThrow("interrupt committed cleanup");
  expect(existsSync(transactionPath)).toBe(true);
  expect(readVisitor(old.publicRoot)).toEqual({ context: next.revision, module: next.revision });
  const repaired = await runInstaller(next);
  expect(repaired.exitCode, repaired.stderr).toBe(0);
  expect(existsSync(transactionPath)).toBe(false);
  expect(
    readdirSync(installRoot).filter((name) =>
      name.startsWith("active-release-proof.json.previous."),
    ),
  ).toEqual([]);
  expect(readVisitor(old.publicRoot)).toEqual({ context: next.revision, module: next.revision });
});

test("publication ownership rejects late commands after rollback and retries the same command", async () => {
  const a = await startUpdateFixture({ revision: "a".repeat(40), visitorEngine: true });
  const first = await runInstaller(a, { nativeSha256: a.nativeSha256 });
  expect(first.exitCode).toBe(0);
  const originalNonce = publicationNonce(a.publicRoot);
  const readProof = (identity: string) =>
    Bun.spawnSync({
      cmd: ["php", "-d", "auto_prepend_file=", a.installerPath, "--proof"],
      cwd: a.publicRoot,
      stdin: new TextEncoder().encode(JSON.stringify({ runtime_instance_id: identity })),
      env: { ...process.env, SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance" },
    });
  const unboundEnvironment = { ...process.env };
  delete unboundEnvironment.SPACEFAST_RUNTIME_INSTANCE_ID;
  const noIdentityProof = Bun.spawnSync({
    cmd: ["php", "-d", "auto_prepend_file=", a.installerPath, "--proof"],
    cwd: a.publicRoot,
    stdin: new TextEncoder().encode(
      JSON.stringify({ runtime_instance_id: "installer-test-instance" }),
    ),
    env: unboundEnvironment,
  });
  expect(noIdentityProof.exitCode).toBe(1);
  expect(noIdentityProof.stderr.toString()).toContain("runtime_engine_proof_instance_missing");
  const boundProof = readProof("installer-test-instance");
  expect(boundProof.exitCode).toBe(0);
  expect(JSON.parse(boundProof.stdout.toString())).toMatchObject({
    nonce: originalNonce,
    runtime_instance_id: "installer-test-instance",
    in_progress: false,
  });
  const foreignProof = readProof("another-instance");
  expect(foreignProof.exitCode).toBe(1);
  expect(foreignProof.stderr.toString()).toContain("runtime_engine_proof_instance_mismatch");
  const foreignInstall = await runInstaller(a, {
    runtimeInstanceId: "another-instance",
    nativeSha256: a.nativeSha256,
  });
  expect(foreignInstall.exitCode).toBe(1);
  expect(publicationNonce(a.publicRoot)).toBe(originalNonce);

  const b = await startUpdateFixture({
    revision: "b".repeat(40),
    publicRoot: a.publicRoot,
    visitorEngine: true,
  });
  const commandId = crypto.randomUUID();
  const failure = await runInstaller(b, {
    expectedNonce: originalNonce,
    commandId,
    nativeSha256: b.nativeSha256,
    failurePhase: "post_publication_check",
  });
  expect(failure.exitCode).toBe(1);
  expect(publicationNonce(a.publicRoot)).not.toBe(originalNonce);
  const repaired = await runInstaller(b, {
    expectedNonce: originalNonce,
    commandId,
    nativeSha256: b.nativeSha256,
  });
  expect(repaired.exitCode).toBe(0);
  const repairedNonce = publicationNonce(a.publicRoot);
  const retry = await runInstaller(b, {
    expectedNonce: originalNonce,
    commandId,
    nativeSha256: b.nativeSha256,
  });
  expect(retry.exitCode).toBe(0);
  expect(publicationNonce(a.publicRoot)).toBe(repairedNonce);
  const changed = await runInstaller(a, {
    expectedNonce: originalNonce,
    commandId,
    nativeSha256: a.nativeSha256,
  });
  expect(changed.exitCode).toBe(1);
  expect(changed.stderr).toContain("runtime_engine_publication_command_conflict");
  const rollback = await runInstaller(a, { nativeSha256: a.nativeSha256 });
  expect(rollback.exitCode).toBe(0);
  expect(publicationNonce(a.publicRoot)).not.toBe(originalNonce);
  const late = await runInstaller(b, {
    expectedNonce: originalNonce,
    commandId: crypto.randomUUID(),
    nativeSha256: b.nativeSha256,
  });
  expect(late.exitCode).toBe(1);
  expect(late.stderr).toContain("runtime_engine_publication_conflict");
  expect(readVisitor(a.publicRoot)).toEqual({ context: "a".repeat(40), module: "a".repeat(40) });
});

/**
 * Stand the Spacefast chroot up beside the fixture, as a box has it at `/`:
 * the installed release's engine under its revision, its binary under
 * usr/local/bin, and the production `latest` channel link. The revision is the
 * only thing that differs, so a visitor answering with it came from the chroot.
 */
function standUpChroot(fixture: UpdateFixture, revision: string): string {
  const chrootRoot = path.join(fixture.root, "chroot");
  const engine = path.join(chrootRoot, "scripts", `sf-engine-${revision}`);
  cpSync(activeReleaseRoot(fixture.publicRoot), engine, {
    recursive: true,
    filter: (source) => path.basename(source) !== "bin",
  });
  writeFileSync(
    path.join(engine, "engine/shared/context.php"),
    `<?php\nconst SPACEFAST_RUNTIME_ENGINE_REVISION = '${revision}';\n`,
  );
  writeFileSync(
    path.join(engine, "engine/runtime/revision.php"),
    `<?php\nconst VISITOR_MODULE_REVISION = '${revision}';\n`,
  );
  writeFileSync(path.join(engine, "engine/loader/wordpress.php"), "<?php\n");
  writeFileSync(path.join(engine, "engine/shared/engine-selection.php"), "<?php\n");
  mkdirSync(path.join(engine, "engine/wordpress"), { recursive: true });
  writeFileSync(
    path.join(engine, "engine/wordpress/components.json"),
    `${JSON.stringify({
      components: [{ id: "runtime-engine", provides: ["runtime.security.tenant-containment.v1"] }],
    })}\n`,
  );
  symlinkSync(
    `sf-engine-${revision}`,
    path.join(chrootRoot, "scripts", "sf-engine-production-latest"),
  );
  return chrootRoot;
}

function chrootBinary(chrootRoot: string, revision: string): string {
  return path.join(chrootRoot, "usr/local/bin", `sf-bin-${revision}`, "stattic-runtime");
}

/** Run a PHP entry with the test provider prepend, which reads the site's persistent data. */
function runWithPersistentData(
  fixture: UpdateFixture,
  chrootRoot: string,
  args: string[],
  env: Record<string, string> = {},
  stdin?: string,
) {
  const run = Bun.spawnSync({
    cmd: [
      "php",
      "-d",
      `auto_prepend_file=${path.resolve(import.meta.dirname, "atomic-prepend.php")}`,
      ...args,
    ],
    cwd: fixture.publicRoot,
    env: { ...process.env, SPACEFAST_TEST_CHROOT_ROOT: chrootRoot, ...env },
    stdin: new TextEncoder().encode(stdin ?? ""),
    stdout: "pipe",
    stderr: "pipe",
    // A run blocked on a lock the test still holds fails its assertions
    // rather than hang the suite: nothing can release the lock meanwhile.
    timeout: 60_000,
    killSignal: "SIGKILL",
  });
  return { exitCode: run.exitCode, stdout: run.stdout.toString(), stderr: run.stderr.toString() };
}

test("an own release on a site that states a chroot lane installs, and says nothing serves it", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true });
  const first = await runInstaller(fixture);
  expect(first.exitCode, first.stderr).toBe(0);
  expect(first.stderr).not.toContain("runtime_engine_release_unserved");
  // A lane whose revision has no binary yet: the release is laid down all the
  // same, and the warning names why the lane would not serve either.
  const chrootRoot = standUpChroot(fixture, fixture.revision);
  writeFileSync(
    path.join(fixture.publicRoot, ".atomic-persistent-data.json"),
    `${JSON.stringify({ SPACEFAST_RUNTIME_ENGINE_SOURCE: "chroot/production/latest" })}\n`,
  );
  const install = runWithPersistentData(
    fixture,
    chrootRoot,
    [fixture.installerPath, fixture.zipUrl],
    {
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: publicationNonce(fixture.publicRoot),
      SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: crypto.randomUUID(),
      SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_MD5: fixture.md5,
      SPACEFAST_RUNTIME_ENGINE_REVISION: fixture.revision,
      SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: "",
    },
  );
  expect(install.exitCode, install.stderr).toBe(0);
  // wp.cloud SSH returns stderr on stdout, ahead of the receipt: a warning on
  // stderr would break the control plane's parse.
  expect(install.stderr).toBe("");
  expect(JSON.parse(install.stdout)).toMatchObject({
    warning: "runtime_engine_release_unserved:chroot_binary_missing",
  });
  expect(existsSync(activeReleaseRoot(fixture.publicRoot))).toBe(true);

  // A value the loader refuses leaves the release unserved too; `site` serves it.
  for (const [selection, warning] of [
    ["chroot/development/latest", "runtime_engine_release_unserved:selection_invalid"],
    ["site", undefined],
  ] as const) {
    writeFileSync(
      path.join(fixture.publicRoot, ".atomic-persistent-data.json"),
      `${JSON.stringify({ SPACEFAST_RUNTIME_ENGINE_SOURCE: selection })}\n`,
    );
    const again = runWithPersistentData(
      fixture,
      chrootRoot,
      [fixture.installerPath, fixture.zipUrl],
      {
        SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: publicationNonce(fixture.publicRoot),
        SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: crypto.randomUUID(),
        SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
        SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
        SPACEFAST_RUNTIME_ENGINE_MD5: fixture.md5,
        SPACEFAST_RUNTIME_ENGINE_REVISION: fixture.revision,
        SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: "",
      },
    );
    expect(again.exitCode, again.stderr).toBe(0);
    expect(JSON.parse(again.stdout).warning).toBe(warning);
  }
});

test("a chroot-site install leaves the site the chroot's loader and no engine copy, and only then", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true });
  // A first own install gives the chroot its engine, and the site a release
  // a chroot-site install must remove.
  expect((await runInstaller(fixture)).exitCode).toBe(0);
  const installRoot = installRootOf(fixture.publicRoot);
  const release = activeReleaseRoot(fixture.publicRoot);
  const chrootRoot = standUpChroot(fixture, fixture.revision);
  const chrootSite = (target: UpdateFixture, commandId = crypto.randomUUID()) =>
    runWithPersistentData(
      target,
      chrootRoot,
      [target.installerPath, target.zipUrl, "--chroot-site"],
      {
        SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: publicationNonce(target.publicRoot),
        SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: commandId,
        SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
        SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
        SPACEFAST_RUNTIME_ENGINE_MD5: target.md5,
        SPACEFAST_RUNTIME_ENGINE_REVISION: target.revision,
        SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: "",
      },
    );
  const visit = (target: UpdateFixture) =>
    runWithPersistentData(target, chrootRoot, [path.join(target.publicRoot, "index.php")], {
      REQUEST_METHOD: "GET",
      REQUEST_URI: "/",
    });
  const selectChannel = (target: UpdateFixture) =>
    writeFileSync(
      path.join(target.publicRoot, ".atomic-persistent-data.json"),
      `${JSON.stringify({ SPACEFAST_RUNTIME_ENGINE_SOURCE: "chroot/production/latest" })}\n`,
    );
  const proofOf = (target: UpdateFixture) => {
    const proof = runWithPersistentData(
      target,
      chrootRoot,
      [target.installerPath, "--proof"],
      { SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance" },
      JSON.stringify({ runtime_instance_id: "installer-test-instance" }),
    );
    expect(proof.exitCode, proof.stderr).toBe(0);
    const parsed: unknown = JSON.parse(proof.stdout);
    return parsed;
  };
  const releaseTarget = path.relative(installRoot, release).split(path.sep).join("/");
  const nonce = publicationNonce(fixture.publicRoot);

  // Refused before anything changes while the loader would not serve the
  // chroot: the site selects no channel, then its chroot lacks the binary.
  const unselected = chrootSite(fixture);
  expect(unselected.exitCode).toBe(1);
  expect(unselected.stderr).toContain("runtime_engine_chroot_site_unavailable:unselected");
  expect(proofOf(fixture)).toMatchObject({ chroot: { revision: null, reason: "unselected" } });
  selectChannel(fixture);
  const binaryMissing = chrootSite(fixture);
  expect(binaryMissing.exitCode).toBe(1);
  expect(binaryMissing.stderr).toContain(
    "runtime_engine_chroot_site_unavailable:chroot_binary_missing",
  );
  mkdirSync(path.dirname(chrootBinary(chrootRoot, fixture.revision)), { recursive: true });
  copyFileSync(
    path.join(release, "bin/stattic-runtime"),
    chrootBinary(chrootRoot, fixture.revision),
  );
  chmodSync(chrootBinary(chrootRoot, fixture.revision), 0o755);
  expect(proofOf(fixture)).toMatchObject({
    chroot: { revision: fixture.revision, reason: "chroot" },
  });
  // So is a zip of another revision than the chroot serves: its loader bytes
  // would not be the ones the chroot's revision proves.
  const other = await startUpdateFixture({ visitorEngine: true, revision: "d".repeat(40) });
  selectChannel(other);
  const mismatch = chrootSite(other);
  expect(mismatch.exitCode).toBe(1);
  expect(mismatch.stderr).toContain("runtime_engine_chroot_site_revision_mismatch");
  expect(existsSync(path.join(installRootOf(other.publicRoot), "releases"))).toBe(false);
  expect(readActiveReleaseTarget(installRoot)).toBe(releaseTarget);
  expect(publicationNonce(fixture.publicRoot)).toBe(nonce);

  // A channel that moves while the files are laid keeps the release: the
  // site's files are not the serving revision's.
  const moved = path.join(chrootRoot, "scripts", `sf-engine-${"e".repeat(40)}`);
  cpSync(path.join(chrootRoot, "scripts", `sf-engine-${fixture.revision}`), moved, {
    recursive: true,
  });
  mkdirSync(path.dirname(chrootBinary(chrootRoot, "e".repeat(40))), { recursive: true });
  copyFileSync(
    chrootBinary(chrootRoot, fixture.revision),
    chrootBinary(chrootRoot, "e".repeat(40)),
  );
  chmodSync(chrootBinary(chrootRoot, "e".repeat(40)), 0o755);
  const latest = path.join(chrootRoot, "scripts", "sf-engine-production-latest");
  const movedMidInstall = await runInstaller(fixture, {
    chrootSite: { chrootRoot },
    pause: {
      phase: "pause_after_commit",
      run: async () => {
        rmSync(latest);
        symlinkSync(path.basename(moved), latest);
      },
    },
  });
  expect(movedMidInstall.exitCode).toBe(1);
  expect(movedMidInstall.stderr).toContain("runtime_engine_chroot_site_revision_mismatch");
  expect(existsSync(path.join(installRoot, "active-release"))).toBe(true);
  rmSync(latest);
  symlinkSync(`sf-engine-${fixture.revision}`, latest);

  // Jobs the release's engine admitted without attestation keep it: only it
  // can finish them, so one queued refuses before anything changes.
  const queue = path.join(installRoot, "storage/runtime/jobs/queue");
  mkdirSync(queue, { recursive: true });
  const jobPath = path.join(queue, "job_legacy.json");
  const legacy = {
    id: "job_legacy",
    status: "pending",
    payload: { _claims: { job_scope: { type: "maintenance_tick" } } },
  };
  writeFileSync(jobPath, JSON.stringify(legacy));
  const unreserved = publicationNonce(fixture.publicRoot);
  const queued = chrootSite(fixture);
  expect(queued.exitCode).toBe(75);
  expect(queued.stderr).toContain("runtime_engine_legacy_jobs_pending");
  expect(publicationNonce(fixture.publicRoot)).toBe(unreserved);
  expect(readActiveReleaseTarget(installRoot)).toBe(releaseTarget);
  writeFileSync(jobPath, JSON.stringify({ ...legacy, status: "complete" }));

  // A site with a release keeps none, and the chroot serves it.
  const commandId = crypto.randomUUID();
  const laid = chrootSite(fixture, commandId);
  expect(laid.exitCode, laid.stderr).toBe(0);
  expect(JSON.parse(laid.stdout)).toMatchObject({
    status: "installed",
    engine_revision: fixture.revision,
    layout: "chroot",
  });
  expect(JSON.parse(laid.stdout).removed).toContain(path.basename(release));
  expect(existsSync(path.join(installRoot, "active-release"))).toBe(false);
  expect(readdirSync(path.join(installRoot, "releases"))).toEqual([]);
  expect(readdirSync(path.join(installRoot, "release-authorities"))).toEqual([]);
  expect(existsSync(path.join(fixture.publicRoot, "index.php"))).toBe(true);
  expect(existsSync(path.join(installRoot, "storage"))).toBe(true);
  const served = visit(fixture);
  expect(served.exitCode, served.stderr).toBe(0);
  expect(JSON.parse(served.stdout)).toEqual({
    context: fixture.revision,
    module: fixture.revision,
  });
  // The proof names the command and no release.
  expect(proofOf(fixture)).toMatchObject({
    publication: { command_id: commandId },
    engine_revision: null,
    in_progress: false,
  });

  // A new site, with no files of its own yet, gets the same: the loader and
  // public files, and no release.
  const fresh = await startUpdateFixture({ visitorEngine: true });
  selectChannel(fresh);
  const freshLaid = chrootSite(fresh);
  expect(freshLaid.exitCode, freshLaid.stderr).toBe(0);
  // Nothing was staged: the files came from the chroot revision itself.
  expect(existsSync(path.join(installRootOf(fresh.publicRoot), "releases"))).toBe(false);
  expect(existsSync(path.join(installRootOf(fresh.publicRoot), "install-transaction.json"))).toBe(
    false,
  );
  expect(existsSync(path.join(installRootOf(fresh.publicRoot), "active-release"))).toBe(false);
  const freshServed = visit(fresh);
  expect(freshServed.exitCode, freshServed.stderr).toBe(0);
  expect(JSON.parse(freshServed.stdout)).toEqual({
    context: fixture.revision,
    module: fixture.revision,
  });

  // Laid down again, it still keeps no release, and changes nothing.
  const again = chrootSite(fixture);
  expect(again.exitCode, again.stderr).toBe(0);
  expect(JSON.parse(again.stdout)).toMatchObject({ status: "current", layout: "chroot" });
  expect(readdirSync(path.join(installRoot, "releases"))).toEqual([]);

  // A lane that cannot serve answers why, rather than an empty page.
  rmSync(path.join(chrootRoot, "scripts", "sf-engine-production-latest"));
  const missing = visit(fixture);
  expect(missing.exitCode, missing.stderr).toBe(0);
  expect(JSON.parse(missing.stdout)).toMatchObject({
    status: 503,
    code: "runtime_engine_unavailable",
    details: { lane: "chroot/production/latest", reason: "chroot_missing" },
  });
  symlinkSync(
    `sf-engine-${fixture.revision}`,
    path.join(chrootRoot, "scripts", "sf-engine-production-latest"),
  );

  // An own install afterwards (a canary's) lays a release down again.
  rmSync(path.join(fixture.publicRoot, ".atomic-persistent-data.json"));
  const reinstall = await runInstaller(fixture);
  expect(reinstall.exitCode, reinstall.stderr).toBe(0);
  expect(readVisitor(fixture.publicRoot)).toEqual({
    context: fixture.revision,
    module: fixture.revision,
  });
});

/**
 * Run an installer until it reaches `phase`, then signal it there. SIGKILL
 * runs no shutdown function, signal handler or rollback; SIGTERM runs the
 * installer's own. With `resume`, the installer waits on stdin at the pause
 * and continues once the signal is sent, so a signal it blocks there is
 * delivered when it unblocks.
 */
async function killInstallerAt(
  phase:
    | "pause_after_first_tree"
    | "pause_after_first_alias"
    | "pause_after_tree_swap"
    | "pause_between_tree_renames"
    | "pause_after_first_retired_alias"
    | "pause_after_first_retired_tree",
  args: string[],
  options: {
    cwd: string;
    env: Record<string, string>;
    pauseFile: string;
    signal?: "SIGKILL" | "SIGTERM";
    resume?: boolean;
  },
): Promise<{ exitCode: number; stderr: string }> {
  const child = Bun.spawn({
    cmd: ["php", ...args],
    cwd: options.cwd,
    stdin: "pipe",
    stdout: "pipe",
    stderr: "pipe",
    env: {
      ...process.env,
      ...options.env,
      SPACEFAST_RUNTIME_INSTALLER_TEST_FAILURE: phase,
      SPACEFAST_RUNTIME_INSTALLER_TEST_PAUSE_FILE: options.pauseFile,
      SPACEFAST_RUNTIME_INSTALLER_TEST_RESUME_STDIN: options.resume ? "1" : "",
    },
  });
  const stderr = new Response(child.stderr).text();
  const reader = child.stdout.getReader();
  const decoder = new TextDecoder();
  let output = "";
  while (!output.includes("runtime_engine_test_paused\n")) {
    const chunk = await reader.read();
    if (chunk.done) throw new Error(`installer exited before ${phase}: ${await stderr}`);
    output += decoder.decode(chunk.value, { stream: true });
  }
  child.kill(options.signal ?? "SIGKILL");
  if (options.resume) child.stdin.write("resume\n");
  child.stdin.end();
  reader.releaseLock();
  return { exitCode: await child.exited, stderr: await stderr };
}

/** Hold the site's publication lock shared, as an in-flight request does. */
async function holdRequestLock(installRoot: string): Promise<() => Promise<void>> {
  const holder = Bun.spawn({
    cmd: [
      "php",
      "-r",
      '$h = fopen($argv[1], "r"); flock($h, LOCK_SH); echo "held\n"; fgets(STDIN);',
      path.join(installRoot, "publication.lock"),
    ],
    stdin: "pipe",
    stdout: "pipe",
  });
  const reader = holder.stdout.getReader();
  expect(new TextDecoder().decode((await reader.read()).value)).toBe("held\n");
  reader.releaseLock();
  return async () => {
    holder.stdin.end();
    await holder.exited;
  };
}

test("a chroot-site install clears a killed install's journal, never waits on requests, and survives its own kill", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true, tree: true });
  expect((await runInstaller(fixture)).exitCode).toBe(0);
  const installRoot = installRootOf(fixture.publicRoot);
  const release = path.basename(activeReleaseRoot(fixture.publicRoot));
  const chrootRoot = standUpChroot(fixture, fixture.revision);
  mkdirSync(path.dirname(chrootBinary(chrootRoot, fixture.revision)), { recursive: true });
  copyFileSync(
    path.join(activeReleaseRoot(fixture.publicRoot), "bin/stattic-runtime"),
    chrootBinary(chrootRoot, fixture.revision),
  );
  chmodSync(chrootBinary(chrootRoot, fixture.revision), 0o755);
  const commandEnv = (target: UpdateFixture) => ({
    SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: publicationNonce(target.publicRoot),
    SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: crypto.randomUUID(),
    SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
    SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
    SPACEFAST_RUNTIME_ENGINE_MD5: target.md5,
    SPACEFAST_RUNTIME_ENGINE_REVISION: target.revision,
    SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: target.nativeSha256,
  });
  const chrootSite = (env: Record<string, string> = {}) => {
    const run = runWithPersistentData(
      fixture,
      chrootRoot,
      [fixture.installerPath, fixture.zipUrl, "--chroot-site"],
      { ...commandEnv(fixture), ...env },
    );
    expect(run.exitCode, run.stderr).toBe(0);
    return JSON.parse(run.stdout);
  };
  const visit = () => {
    const run = runWithPersistentData(
      fixture,
      chrootRoot,
      [path.join(fixture.publicRoot, "index.php")],
      { REQUEST_METHOD: "GET", REQUEST_URI: "/" },
    );
    expect(run.exitCode, run.stderr).toBe(0);
    return JSON.parse(run.stdout);
  };
  const inProgress = () => {
    const proof = runWithPersistentData(
      fixture,
      chrootRoot,
      [fixture.installerPath, "--proof"],
      { SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance" },
      JSON.stringify({ runtime_instance_id: "installer-test-instance" }),
    );
    expect(proof.exitCode, proof.stderr).toBe(0);
    return JSON.parse(proof.stdout).in_progress;
  };
  const served = { context: fixture.revision, module: fixture.revision };

  // An own install killed mid-publication keeps its journal, and every
  // request answers 503 while it stands.
  const next = await startUpdateFixture({
    visitorEngine: true,
    tree: true,
    revision: "a".repeat(40),
    loaderNote: "the next release",
    publicRoot: fixture.publicRoot,
  });
  await killInstallerAt(
    "pause_after_first_tree",
    ["-d", "auto_prepend_file=", next.installerPath, next.zipUrl],
    {
      cwd: next.root,
      env: { ...commandEnv(next), SPACEFAST_RUNTIME_PUBLIC_ROOT: "" },
      pauseFile: path.join(next.root, "prepared"),
    },
  );
  const journal = path.join(installRoot, "install-transaction.json");
  expect(JSON.parse(readFileSync(journal, "utf8")).phase).toBe("publishing");
  writeFileSync(
    path.join(fixture.publicRoot, ".atomic-persistent-data.json"),
    `${JSON.stringify({ SPACEFAST_RUNTIME_ENGINE_SOURCE: "chroot/production/latest" })}\n`,
  );
  expect(visit()).toMatchObject({ status: 503, code: "runtime_engine_update_busy" });
  expect(inProgress()).toBe(true);

  // The next chroot-site install recovers it, and a request in flight the
  // whole time never blocks it: the releases it held stay, unnamed, until
  // the site has a moment without one.
  const release2 = readdirSync(path.join(installRoot, "releases")).toSorted();
  expect(release2).toContain(release);
  const releaseRequest = await holdRequestLock(installRoot);
  const busy = await (async () => {
    try {
      const receipt = chrootSite({ SPACEFAST_RUNTIME_INSTALLER_TEST_DRAIN_MS: "200" });
      expect(visit()).toEqual(served);
      return receipt;
    } finally {
      await releaseRequest();
    }
  })();
  expect(busy).toMatchObject({
    status: "installed",
    layout: "chroot",
    removed: [],
    retained: release2,
    recovered: ["install-transaction.json"],
  });
  expect(existsSync(journal)).toBe(false);
  expect(existsSync(path.join(installRoot, "active-release"))).toBe(false);
  expect(inProgress()).toBe(false);
  // The killed install's scratch goes too; the tree keeps the version
  // requests may still be reading beside the one it serves.
  expect(
    readdirSync(path.join(fixture.publicRoot, "wp-content/mu-plugins")).filter((name) =>
      /\.(?:next|previous)\./.test(name),
    ),
  ).toEqual([]);
  expect(treeReleaseVersions(fixture.publicRoot).length).toBeLessThanOrEqual(2);
  const drained = chrootSite();
  expect(drained).toMatchObject({ status: "installed", removed: release2 });
  expect(drained.retained).toBeUndefined();
  expect(readdirSync(path.join(installRoot, "releases"))).toEqual([]);
  expect(chrootSite()).toMatchObject({ status: "current", removed: [] });

  // A chroot-site install killed between two files leaves every path a whole
  // file, no journal, and a site that serves; the next run lays the rest.
  const chrootLoader = path.join(
    chrootRoot,
    "scripts",
    `sf-engine-${fixture.revision}`,
    "custom-redirects.php",
  );
  appendFileSync(chrootLoader, "// the chroot's next loader bytes\n");
  // A second alias changes too, and is laid after the first (install order).
  const chrootEntry = path.join(
    chrootRoot,
    "scripts",
    `sf-engine-${fixture.revision}`,
    "wordpress/test-plugin/entry.php",
  );
  const entryAlias = path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin.php");
  const entryBefore = readFileSync(entryAlias, "utf8");
  appendFileSync(chrootEntry, "// the chroot's next entry bytes\n");
  await killInstallerAt(
    "pause_after_first_alias",
    [
      "-d",
      `auto_prepend_file=${path.resolve(import.meta.dirname, "atomic-prepend.php")}`,
      fixture.installerPath,
      fixture.zipUrl,
      "--chroot-site",
    ],
    {
      cwd: fixture.publicRoot,
      env: { ...commandEnv(fixture), SPACEFAST_TEST_CHROOT_ROOT: chrootRoot },
      pauseFile: path.join(fixture.root, "prepared"),
    },
  );
  expect(readFileSync(path.join(fixture.publicRoot, "index.php"), "utf8")).toBe(
    readFileSync(chrootLoader, "utf8"),
  );
  expect(readFileSync(entryAlias, "utf8")).toBe(entryBefore);
  expect(existsSync(journal)).toBe(false);
  expect(inProgress()).toBe(false);
  expect(visit()).toEqual(served);
  expect(chrootSite()).toMatchObject({ status: "installed", loader: "installed" });
  expect(readFileSync(entryAlias, "utf8")).toBe(readFileSync(chrootEntry, "utf8"));
  expect(chrootSite()).toMatchObject({ status: "current" });
  expect(visit()).toEqual(served);
});

test("a chroot-site install interrupted mid tree swap leaves every tree whole", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true, tree: true });
  expect((await runInstaller(fixture)).exitCode).toBe(0);
  const releaseTree = path.join(activeReleaseRoot(fixture.publicRoot), "wordpress/test-plugin");
  const chrootRoot = standUpChroot(fixture, fixture.revision);
  mkdirSync(path.dirname(chrootBinary(chrootRoot, fixture.revision)), { recursive: true });
  copyFileSync(
    path.join(activeReleaseRoot(fixture.publicRoot), "bin/stattic-runtime"),
    chrootBinary(chrootRoot, fixture.revision),
  );
  chmodSync(chrootBinary(chrootRoot, fixture.revision), 0o755);
  writeFileSync(
    path.join(fixture.publicRoot, ".atomic-persistent-data.json"),
    `${JSON.stringify({ SPACEFAST_RUNTIME_ENGINE_SOURCE: "chroot/production/latest" })}\n`,
  );
  const env = () => ({
    SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: publicationNonce(fixture.publicRoot),
    SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: crypto.randomUUID(),
    SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
    SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
    SPACEFAST_RUNTIME_ENGINE_MD5: fixture.md5,
    SPACEFAST_RUNTIME_ENGINE_REVISION: fixture.revision,
    SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: "",
    SPACEFAST_TEST_CHROOT_ROOT: chrootRoot,
  });
  const args = [
    "-d",
    `auto_prepend_file=${path.resolve(import.meta.dirname, "atomic-prepend.php")}`,
    fixture.installerPath,
    fixture.zipUrl,
    "--chroot-site",
  ];
  const interrupt = (
    phase: "pause_after_tree_swap" | "pause_between_tree_renames",
    signal: "SIGKILL" | "SIGTERM",
    resume = false,
  ) =>
    killInstallerAt(phase, args, {
      cwd: fixture.publicRoot,
      env: env(),
      pauseFile: path.join(fixture.root, "prepared"),
      signal,
      resume,
    });
  const chrootSite = () => {
    const run = runWithPersistentData(fixture, chrootRoot, args.slice(2), env());
    expect(run.exitCode, run.stderr).toBe(0);
    return JSON.parse(run.stdout);
  };
  const tree = path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin");
  const chrootDeep = path.join(
    chrootRoot,
    "scripts",
    `sf-engine-${fixture.revision}`,
    "wordpress/test-plugin/lib/deep.php",
  );
  // The tree serves the chroot's bytes through its link.
  const expectLinkedTree = () => {
    expect(lstatSync(tree).isSymbolicLink()).toBe(true);
    expect(readFileSync(path.join(tree, "lib/deep.php"), "utf8")).toBe(
      readFileSync(chrootDeep, "utf8"),
    );
  };
  // A site from before trees were linked: the release's tree as a directory.
  const legacyTree = () => {
    rmSync(tree, { recursive: true, force: true });
    cpSync(releaseTree, tree, { recursive: true });
  };

  // A SIGTERM between the directory's move aside and the link's move in
  // waits until both are done: the path is never left empty.
  legacyTree();
  const terminated = await interrupt("pause_between_tree_renames", "SIGTERM", true);
  expect(terminated.exitCode).toBe(1);
  expect(terminated.stderr).toContain("runtime_engine_install_interrupted");
  expectLinkedTree();

  // A SIGKILL there leaves the directory aside; the next run puts it back
  // before it sweeps scratch, then links the tree. The release here predates
  // payload identities, so it owns the tree only while the tree holds its
  // files: the run asks again once the directory is back.
  rmSync(path.join(activeReleaseRoot(fixture.publicRoot), ".payload-identity"));
  legacyTree();
  expect((await interrupt("pause_between_tree_renames", "SIGKILL")).exitCode).not.toBe(0);
  expect(existsSync(tree)).toBe(false);
  expect(chrootSite()).toMatchObject({ status: "installed" });
  expectLinkedTree();
  expect(
    readdirSync(path.dirname(tree)).filter((name) => /\.(?:next|previous)\./.test(name)),
  ).toEqual([]);

  // A SIGTERM right after a linked tree's swap never cleans up the version
  // now live.
  writeFileSync(chrootDeep, "<?php // deep, the chroot's next bytes\n");
  const swapped = await interrupt("pause_after_tree_swap", "SIGTERM");
  expect(swapped.exitCode).toBe(1);
  expect(swapped.stderr).toContain("runtime_engine_install_interrupted");
  expectLinkedTree();
  expect(chrootSite()).toMatchObject({ status: "installed" });
  expectLinkedTree();
  expect(chrootSite()).toMatchObject({ status: "current" });
});

test("a chroot-site install killed between two legacy trees finishes on the next run", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true, tree: true, secondTree: true });
  expect((await runInstaller(fixture)).exitCode).toBe(0);
  const release = activeReleaseRoot(fixture.publicRoot);
  const chrootRoot = standUpChroot(fixture, fixture.revision);
  mkdirSync(path.dirname(chrootBinary(chrootRoot, fixture.revision)), { recursive: true });
  copyFileSync(
    path.join(release, "bin/stattic-runtime"),
    chrootBinary(chrootRoot, fixture.revision),
  );
  chmodSync(chrootBinary(chrootRoot, fixture.revision), 0o755);
  writeFileSync(
    path.join(fixture.publicRoot, ".atomic-persistent-data.json"),
    `${JSON.stringify({ SPACEFAST_RUNTIME_ENGINE_SOURCE: "chroot/production/latest" })}\n`,
  );
  const env = () => ({
    SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: publicationNonce(fixture.publicRoot),
    SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: crypto.randomUUID(),
    SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
    SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
    SPACEFAST_RUNTIME_ENGINE_MD5: fixture.md5,
    SPACEFAST_RUNTIME_ENGINE_REVISION: fixture.revision,
    SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: "",
    SPACEFAST_TEST_CHROOT_ROOT: chrootRoot,
  });
  const args = [
    "-d",
    `auto_prepend_file=${path.resolve(import.meta.dirname, "atomic-prepend.php")}`,
    fixture.installerPath,
    fixture.zipUrl,
    "--chroot-site",
  ];
  // A site from before trees were linked: a release with no payload identity
  // and both of its trees as directories.
  rmSync(path.join(release, ".payload-identity"));
  const trees = ["test-plugin", "other-plugin"].map((name) => ({
    release: path.join(release, "wordpress", name),
    public: path.join(fixture.publicRoot, "wp-content/mu-plugins", name),
  }));
  for (const tree of trees) {
    rmSync(tree.public, { recursive: true, force: true });
    cpSync(tree.release, tree.public, { recursive: true });
  }

  // Killed once the first tree is linked: one tree is a link, the other is
  // still the release's directory.
  const killed = await killInstallerAt("pause_after_tree_swap", args, {
    cwd: fixture.publicRoot,
    env: env(),
    pauseFile: path.join(fixture.root, "prepared"),
  });
  expect(killed.exitCode).not.toBe(0);
  expect(trees.map((tree) => lstatSync(tree.public).isSymbolicLink()).toSorted()).toEqual([
    false,
    true,
  ]);

  // The next run still owns the directory it has yet to move, and links it.
  const run = runWithPersistentData(fixture, chrootRoot, args.slice(2), env());
  expect(run.exitCode, run.stderr).toBe(0);
  expect(JSON.parse(run.stdout)).toMatchObject({ status: "installed" });
  for (const tree of trees) {
    expect(lstatSync(tree.public).isSymbolicLink()).toBe(true);
  }
  expect(
    readFileSync(
      path.join(fixture.publicRoot, "wp-content/mu-plugins/other-plugin/other.php"),
      "utf8",
    ),
  ).toBe("<?php // other\n");
});

/**
 * A site from before payload identities and linked trees, its chroot lane
 * serving the fixture's revision: what a legacy chroot-site test runs with.
 */
/** The parts of an engine-manifest.json the legacy chroot-site tests edit. */
type FixtureManifest = {
  files: string[];
  trees?: Array<{ source: string; path: string }>;
  aliases: Array<{ source: string; path: string }>;
};

function legacyChrootSite(fixture: UpdateFixture) {
  const release = activeReleaseRoot(fixture.publicRoot);
  const chrootRoot = standUpChroot(fixture, fixture.revision);
  mkdirSync(path.dirname(chrootBinary(chrootRoot, fixture.revision)), { recursive: true });
  copyFileSync(
    path.join(release, "bin/stattic-runtime"),
    chrootBinary(chrootRoot, fixture.revision),
  );
  chmodSync(chrootBinary(chrootRoot, fixture.revision), 0o755);
  writeFileSync(
    path.join(fixture.publicRoot, ".atomic-persistent-data.json"),
    `${JSON.stringify({ SPACEFAST_RUNTIME_ENGINE_SOURCE: "chroot/production/latest" })}\n`,
  );
  rmSync(path.join(release, ".payload-identity"));
  const env = () => ({
    SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: publicationNonce(fixture.publicRoot),
    SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: crypto.randomUUID(),
    SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
    SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
    SPACEFAST_RUNTIME_ENGINE_MD5: fixture.md5,
    SPACEFAST_RUNTIME_ENGINE_REVISION: fixture.revision,
    SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: "",
    SPACEFAST_TEST_CHROOT_ROOT: chrootRoot,
  });
  const args = [
    "-d",
    `auto_prepend_file=${path.resolve(import.meta.dirname, "atomic-prepend.php")}`,
    fixture.installerPath,
    fixture.zipUrl,
    "--chroot-site",
  ];
  const engine = path.join(chrootRoot, "scripts", `sf-engine-${fixture.revision}`);
  const editManifest = (root: string, edit: (manifest: FixtureManifest) => void) => {
    const manifestPath = path.join(root, "engine-manifest.json");
    const manifest: FixtureManifest = JSON.parse(readFileSync(manifestPath, "utf8"));
    edit(manifest);
    writeFileSync(manifestPath, `${JSON.stringify(manifest)}\n`);
  };
  const run = () => runWithPersistentData(fixture, chrootRoot, args.slice(2), env());
  return { release, chrootRoot, engine, env, args, editManifest, run };
}

test("a chroot-site install killed between two retired legacy trees retires both on the next run", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true, tree: true, secondTree: true });
  expect((await runInstaller(fixture)).exitCode).toBe(0);
  const site = legacyChrootSite(fixture);
  // Both trees are the release's directories, and the chroot ships neither.
  const trees = ["test-plugin", "other-plugin"].map((name) =>
    path.join(fixture.publicRoot, "wp-content/mu-plugins", name),
  );
  for (const [index, name] of ["test-plugin", "other-plugin"].entries()) {
    const target = trees[index] ?? "";
    rmSync(target, { recursive: true, force: true });
    cpSync(path.join(site.release, "wordpress", name), target, { recursive: true });
  }
  site.editManifest(site.engine, (manifest) => {
    manifest.trees = [];
    // The plugin's entry alias now names its file directly.
    manifest.files = [...manifest.files, "wordpress/test-plugin/entry.php"].toSorted();
  });

  // Killed once the first tree is moved aside: the other is still public.
  const killed = await killInstallerAt("pause_after_first_retired_tree", site.args, {
    cwd: fixture.publicRoot,
    env: site.env(),
    pauseFile: path.join(fixture.root, "prepared"),
  });
  expect(killed.exitCode).not.toBe(0);
  expect(trees.map((target) => existsSync(target)).toSorted()).toEqual([false, true]);

  // The next run still owns both, and retires both.
  const run = site.run();
  expect(run.exitCode, run.stderr).toBe(0);
  expect(JSON.parse(run.stdout)).toMatchObject({ status: "installed" });
  for (const target of trees) expect(existsSync(target)).toBe(false);
  expect(
    readdirSync(path.join(fixture.publicRoot, "wp-content/mu-plugins")).filter((name) =>
      name.includes(".previous."),
    ),
  ).toEqual([]);
});

test("a chroot-site install killed once a legacy release's aliases became a linked tree still retires its other aliases", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true, tree: true, treeAliases: true });
  expect((await runInstaller(fixture)).exitCode).toBe(0);
  const site = legacyChrootSite(fixture);
  // The release lays the plugin's files one alias each, and an old plugin
  // the chroot no longer ships; the chroot ships the plugin as one tree.
  writeFileSync(path.join(site.release, "wordpress/old.php"), "<?php // old\n");
  site.editManifest(site.release, (manifest) => {
    manifest.files = [...manifest.files, "wordpress/old.php"].toSorted();
    manifest.aliases = [
      ...manifest.aliases,
      { source: "wordpress/old.php", path: "wp-content/mu-plugins/old.php" },
    ];
  });
  const old = path.join(fixture.publicRoot, "wp-content/mu-plugins/old.php");
  copyFileSync(path.join(site.release, "wordpress/old.php"), old);
  chmodSync(old, 0o644);
  site.editManifest(site.engine, (manifest) => {
    manifest.files = manifest.files.filter((file) => !file.startsWith("wordpress/test-plugin/"));
    manifest.aliases = manifest.aliases.filter(
      (alias) => !alias.path.startsWith("wp-content/mu-plugins/test-plugin/"),
    );
    manifest.trees = [
      { source: "wordpress/test-plugin", path: "wp-content/mu-plugins/test-plugin" },
    ];
  });

  // Killed once the plugin's directory is a link: its files are now the
  // tree's, and the old plugin is still public.
  const killed = await killInstallerAt("pause_after_tree_swap", site.args, {
    cwd: fixture.publicRoot,
    env: site.env(),
    pauseFile: path.join(fixture.root, "prepared"),
  });
  expect(killed.exitCode).not.toBe(0);
  expect(
    lstatSync(path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin")).isSymbolicLink(),
  ).toBe(true);
  expect(existsSync(old)).toBe(true);

  // The next run still owns the release's old plugin, and removes it.
  const run = site.run();
  expect(run.exitCode, run.stderr).toBe(0);
  expect(JSON.parse(run.stdout)).toMatchObject({ status: "installed" });
  expect(existsSync(old)).toBe(false);
});

test("a chroot-site install never sweeps a declared alias named like a backup", async () => {
  const fixture = await startUpdateFixture({ visitorEngine: true, tree: true });
  expect((await runInstaller(fixture)).exitCode).toBe(0);
  const site = legacyChrootSite(fixture);
  // The chroot ships `asset.css` and a file whose name reads as its backup.
  const names = ["asset.css", "asset.css.previous.123-abcdef01"];
  for (const name of names) writeFileSync(path.join(site.engine, name), `/* ${name} */\n`);
  site.editManifest(site.engine, (manifest) => {
    manifest.files = [...manifest.files, ...names].toSorted();
    manifest.aliases = [
      ...manifest.aliases,
      ...names.map((name) => ({ source: name, path: name })),
    ];
  });
  const first = site.run();
  expect(first.exitCode, first.stderr).toBe(0);
  // A repeat run killed after its scratch sweep, before any alias is laid
  // again, still leaves both in place.
  appendFileSync(path.join(site.engine, "wordpress/test-plugin/entry.php"), "// changed\n");
  const killed = await killInstallerAt("pause_after_tree_swap", site.args, {
    cwd: fixture.publicRoot,
    env: site.env(),
    pauseFile: path.join(fixture.root, "prepared"),
  });
  expect(killed.exitCode).not.toBe(0);
  for (const name of names) {
    expect(readFileSync(path.join(fixture.publicRoot, name), "utf8")).toBe(`/* ${name} */\n`);
  }
});

test.each([
  ["between two aliases", { killAt: "pause_after_first_alias", retired: 1, channelMoves: false }],
  [
    "between two retired aliases",
    { killAt: "pause_after_first_retired_alias", retired: 2, channelMoves: false },
  ],
  [
    "between two aliases, its channel moving before the next run",
    { killAt: "pause_after_first_alias", retired: 1, channelMoves: true },
  ],
] as const)(
  "a chroot-site install killed %s still retires a legacy release's aliases",
  async (_name, scenario) => {
    const fixture = await startUpdateFixture({ visitorEngine: true, tree: true });
    expect((await runInstaller(fixture)).exitCode).toBe(0);
    const release = activeReleaseRoot(fixture.publicRoot);
    const chrootRoot = standUpChroot(fixture, fixture.revision);
    mkdirSync(path.dirname(chrootBinary(chrootRoot, fixture.revision)), { recursive: true });
    copyFileSync(
      path.join(release, "bin/stattic-runtime"),
      chrootBinary(chrootRoot, fixture.revision),
    );
    chmodSync(chrootBinary(chrootRoot, fixture.revision), 0o755);
    writeFileSync(
      path.join(fixture.publicRoot, ".atomic-persistent-data.json"),
      `${JSON.stringify({ SPACEFAST_RUNTIME_ENGINE_SOURCE: "chroot/production/latest" })}\n`,
    );
    const env = (revision = fixture.revision) => ({
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_NONCE: publicationNonce(fixture.publicRoot),
      SPACEFAST_RUNTIME_ENGINE_COMMAND_ID: crypto.randomUUID(),
      SPACEFAST_RUNTIME_INSTANCE_ID: "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_EXPECTED_INSTANCE_ID: "installer-test-instance",
      SPACEFAST_RUNTIME_ENGINE_MD5: fixture.md5,
      SPACEFAST_RUNTIME_ENGINE_REVISION: revision,
      SPACEFAST_RUNTIME_ENGINE_NATIVE_SHA256: "",
      SPACEFAST_TEST_CHROOT_ROOT: chrootRoot,
    });
    const args = [
      "-d",
      `auto_prepend_file=${path.resolve(import.meta.dirname, "atomic-prepend.php")}`,
      fixture.installerPath,
      fixture.zipUrl,
      "--chroot-site",
    ];
    // A site from before payload identities, whose release ships mu-plugins
    // the chroot's revision no longer does.
    rmSync(path.join(release, ".payload-identity"));
    const manifestPath = path.join(release, "engine-manifest.json");
    const manifest = JSON.parse(readFileSync(manifestPath, "utf8"));
    const names = Array.from({ length: scenario.retired }, (_, index) => `retired-${index}.php`);
    for (const name of names) {
      writeFileSync(path.join(release, "wordpress", name), `<?php // ${name}\n`);
    }
    manifest.files = [...manifest.files, ...names.map((name) => `wordpress/${name}`)].toSorted();
    manifest.aliases = [
      ...manifest.aliases,
      ...names.map((name) => ({
        source: `wordpress/${name}`,
        path: `wp-content/mu-plugins/${name}`,
      })),
    ];
    writeFileSync(manifestPath, `${JSON.stringify(manifest)}\n`);
    const retired = names.map((name) =>
      path.join(fixture.publicRoot, "wp-content/mu-plugins", name),
    );
    for (const [index, target] of retired.entries()) {
      copyFileSync(path.join(release, "wordpress", names[index] ?? ""), target);
      chmodSync(target, 0o644);
    }
    // The chroot's loader and entry differ from the release's.
    const engine = path.join(chrootRoot, "scripts", `sf-engine-${fixture.revision}`);
    appendFileSync(path.join(engine, "custom-redirects.php"), "// the chroot's loader\n");
    appendFileSync(path.join(engine, "wordpress/test-plugin/entry.php"), "// the chroot's entry\n");

    // Killed once the first alias is the chroot's, or once the first retired
    // mu-plugin is gone: a retired mu-plugin of the release is still public.
    const killed = await killInstallerAt(scenario.killAt, args, {
      cwd: fixture.publicRoot,
      env: env(),
      pauseFile: path.join(fixture.root, "prepared"),
    });
    expect(killed.exitCode).not.toBe(0);
    expect(readFileSync(path.join(fixture.publicRoot, "index.php"), "utf8")).toBe(
      readFileSync(path.join(engine, "custom-redirects.php"), "utf8"),
    );
    expect(retired.map((target) => existsSync(target))).toEqual(
      scenario.killAt === "pause_after_first_retired_alias"
        ? [false, ...retired.slice(1).map(() => true)]
        : retired.map(() => true),
    );

    // The channel may move to a newer revision, whose loader is neither the
    // release's nor the one the killed run was laying.
    let serving = engine;
    let revision = fixture.revision;
    if (scenario.channelMoves) {
      revision = "c".repeat(40);
      serving = path.join(chrootRoot, "scripts", `sf-engine-${revision}`);
      cpSync(engine, serving, { recursive: true });
      writeFileSync(
        path.join(serving, "engine/shared/context.php"),
        `<?php\nconst SPACEFAST_RUNTIME_ENGINE_REVISION = '${revision}';\n`,
      );
      writeFileSync(
        path.join(serving, "engine/runtime/revision.php"),
        `<?php\nconst VISITOR_MODULE_REVISION = '${revision}';\n`,
      );
      appendFileSync(path.join(serving, "custom-redirects.php"), "// the next revision's loader\n");
      mkdirSync(path.dirname(chrootBinary(chrootRoot, revision)), { recursive: true });
      copyFileSync(chrootBinary(chrootRoot, fixture.revision), chrootBinary(chrootRoot, revision));
      chmodSync(chrootBinary(chrootRoot, revision), 0o755);
      const channel = path.join(chrootRoot, "scripts", "sf-engine-production-latest");
      rmSync(channel);
      symlinkSync(`sf-engine-${revision}`, channel);
    }

    // The next run still owns the release's retired mu-plugins, and removes them.
    const run = runWithPersistentData(fixture, chrootRoot, args.slice(2), env(revision));
    expect(run.exitCode, run.stderr).toBe(0);
    expect(JSON.parse(run.stdout)).toMatchObject({ status: "installed" });
    for (const target of retired) expect(existsSync(target)).toBe(false);
    expect(readFileSync(path.join(fixture.publicRoot, "index.php"), "utf8")).toBe(
      readFileSync(path.join(serving, "custom-redirects.php"), "utf8"),
    );
    expect(
      readFileSync(path.join(fixture.publicRoot, "wp-content/mu-plugins/test-plugin.php"), "utf8"),
    ).toBe(readFileSync(path.join(engine, "wordpress/test-plugin/entry.php"), "utf8"));
  },
);

test.each([
  ["release_authority", "runtime_engine_release_authority_failed"],
  ["release_proof", "runtime_engine_release_proof_failed"],
  ["transaction_commit", "runtime_engine_transaction_commit_failed"],
] as const)(
  "a %s failure restores the serving release and its proof",
  async (failurePhase, expectedError) => {
    const old = await startUpdateFixture({
      revision: `old-${failurePhase}`,
      visitorEngine: true,
      tree: true,
    });
    expect((await runInstaller(old, { nativeSha256: old.nativeSha256 })).exitCode).toBe(0);
    const installRoot = installRootOf(old.publicRoot);
    const oldTarget = readActiveReleaseTarget(installRoot);
    const proofPath = path.join(installRoot, "active-release-proof.json");
    const oldProof = JSON.parse(readFileSync(proofPath, "utf8"));
    const expectedNonce = publicationNonce(old.publicRoot);
    const next = await startUpdateFixture({
      revision: `next-${failurePhase}`,
      visitorEngine: true,
      tree: true,
      publicRoot: old.publicRoot,
    });

    const commandId = crypto.randomUUID();
    const command = { commandId, expectedNonce, nativeSha256: next.nativeSha256 };
    const failed = await runInstaller(next, { ...command, failurePhase });
    expect(failed.exitCode).toBe(1);
    expect(failed.stderr).toContain(expectedError);
    expect(failed.stderr).not.toContain("runtime_engine_rollback_incomplete");
    expect(readActiveReleaseTarget(installRoot)).toBe(oldTarget);
    expect(existsSync(path.join(installRoot, "install-transaction.json"))).toBe(false);
    const rolledBackNonce = publicationNonce(old.publicRoot);
    expect(rolledBackNonce).not.toBe(expectedNonce);
    expect(JSON.parse(readFileSync(proofPath, "utf8"))).toEqual({
      ...oldProof,
      publication: expect.objectContaining({
        command_id: commandId,
        expected_nonce: expectedNonce,
        nonce: rolledBackNonce,
      }),
    });
    expect(readVisitor(old.publicRoot)).toEqual({
      context: old.revision,
      module: old.revision,
    });
    const retry = await runInstaller(next, command);
    expect(retry.exitCode, retry.stderr).toBe(0);
    expect(JSON.parse(readFileSync(proofPath, "utf8"))).toMatchObject({
      release: readActiveReleaseTarget(installRoot),
      revision: next.revision,
      publication: { nonce: rolledBackNonce },
    });
  },
);

test("restore_active_release_pointer restores the previous release when the new release is dangling", async () => {
  const first = await startUpdateFixture({ revision: "dangling-prev", visitorEngine: true });
  expect((await runInstaller(first)).exitCode).toBe(0);
  const installRoot = installRootOf(first.publicRoot);
  const prevTarget = readActiveReleaseTarget(installRoot);
  const second = await startUpdateFixture({
    revision: "dangling-new",
    visitorEngine: true,
    publicRoot: first.publicRoot,
  });
  expect((await runInstaller(second)).exitCode).toBe(0);
  const newTarget = readActiveReleaseTarget(installRoot);
  const newRoot = path.join(installRoot, newTarget);
  // Corrupt a file inside the new release so active_release_pointer_state reports 'dangling'.
  appendFileSync(path.join(newRoot, "engine/runtime/revision.php"), "// corrupted\n");

  const check = Bun.spawnSync({
    cmd: [
      "php",
      "-d",
      "auto_prepend_file=",
      "-r",
      String.raw`
        // Load installer functions only by truncating before the CLI entrypoint.
        $src = file_get_contents($argv[1]);
        $cut = strpos($src, "if ((\$argv[1] ?? null) === '--proof')");
        eval(substr($src, strlen("<?php"), $cut - strlen("<?php")));
        $installRoot = $argv[2];
        $prevTarget = $argv[3];
        $newTarget = $argv[4];
        $before = active_release_pointer_state($installRoot);
        $previous = [
          'state' => 'valid',
          'target' => $prevTarget,
          'root' => realpath($installRoot . '/' . $prevTarget),
        ];
        $restored = restore_active_release_pointer($installRoot, $previous, $newTarget);
        $after = active_release_pointer_state($installRoot);
        echo json_encode(['before' => $before['state'], 'restored' => $restored, 'after' => $after]);
      `,
      path.resolve(import.meta.dirname, "../installer.php"),
      installRoot,
      prevTarget,
      newTarget,
    ],
    stdout: "pipe",
    stderr: "pipe",
  });
  expect(check.exitCode, check.stderr.toString()).toBe(0);
  expect(JSON.parse(check.stdout.toString())).toMatchObject({
    before: "dangling",
    restored: true,
    after: { state: "valid", target: prevTarget },
  });
});
