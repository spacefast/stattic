import { setDefaultTimeout } from "bun:test";
import { spawn, spawnSync } from "node:child_process";
import { createHash, generateKeyPairSync, randomUUID, sign } from "node:crypto";
import { once } from "node:events";
import {
  chmodSync,
  cpSync,
  existsSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  readdirSync,
  realpathSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from "node:fs";
import os from "node:os";
import path from "node:path";

import { z } from "zod";

import { errorDocsUrl, errorTitle } from "../../packages/common/src/contracts/error-codes.ts";
import type {
  RuntimeDrainedEvent,
  RuntimeEventsDrainResponse,
} from "../../packages/common/src/contracts/runtime-api.ts";
import { FINALIZER_PROTOCOL } from "../../packages/routing/src/protocol.generated.ts";
import { fetchToolkitPhar } from "../../scripts/fetch-wp-php-toolkit.mjs";
import { writeActiveReleasePointer } from "./active-release.ts";
import {
  dockerClientEnv,
  linuxPhpCommand,
  recordLinuxPhpClientEnv,
  stopLinuxPhp,
} from "./linux-php.ts";
import { runtimeBinaryPath } from "./runtime-native-binary.ts";
import { ensureZeroDashboardPlugin } from "./zero-dashboard-plugin.ts";

setDefaultTimeout(30_000);

export const RUNTIME_DIR = path.resolve(import.meta.dir, "..");
export const RUNTIME_TEST_ROUTER = path.resolve(import.meta.dir, "php-router.php");
export const RUNTIME_TEST_ATOMIC_PREPEND = path.resolve(import.meta.dir, "atomic-prepend.php");
export const RUNTIME_INSTANCE_ID = "rti_test";
export const RUNTIME_HOST = "127.0.0.1";
export const RUNTIME_HTTP_API_BASE = "/__spacefast/api.php";
export const RUNTIME_UPLOAD_API_BASE = "/__spacefast/upload.php";
export const RUNTIME_BLOB_GATE_PREFIX = "/__stattic/blob/";
// Absolute, so a suite can hide `php` from the runtime's PATH (as the box's
// php-fpm namespace does) without stopping the fixture server itself.
export const PHP_BINARY = process.env.PHP_BINARY ?? Bun.which("php") ?? "php";

export const RESPONSES = FINALIZER_PROTOCOL.responses;

const REPO_ROOT = path.resolve(RUNTIME_DIR, "..");
const KEY_ID = "test-key";
const { publicKey, privateKey } = generateKeyPairSync("ed25519");
const JWKS = JSON.stringify({
  keys: [{ ...publicKey.export({ format: "jwk" }), kid: KEY_ID, alg: "EdDSA", use: "sig" }],
});
export const DASHBOARD_ORIGIN = "https://my.spacefast.com";

export const RUNTIME_ATOMIC_DATA = {
  SPACEFAST_API_BASE_URL: "https://api.spacefast.com",
  SPACEFAST_BROWSER_API_URL: "https://api.spacefast.com",
  SPACEFAST_CAST_API_URL: "https://cast.spacefast.com",
  SPACEFAST_DASHBOARD_ORIGIN: DASHBOARD_ORIGIN,
  SPACEFAST_RUNTIME_INSTANCE_ID: RUNTIME_INSTANCE_ID,
  SPACEFAST_RUNTIME_JWKS_B64: Buffer.from(JWKS, "utf8").toString("base64"),
};
// The harness always serves over plain http (`php -S`); the access cookie
// Secure flag defaults to on (Spacefast never serves plain http in
// production), so without this dev escape a spec-compliant cookie jar would
// refuse to send the cookie back over http://127.0.0.1 and break every
// cookie-round-trip test. A genuine process env var (not Atomic Persistent
// Data) so it's visible on every request path via getenv(), including plain
// content serving that never loads bootstrap-config.php. Tests can override
// per-runtime with `startRuntime({ env: { SPACEFAST_INSECURE_COOKIES: "" } })`.
export const DEFAULT_ENV = {
  SPACEFAST_INSECURE_COOKIES: "1",
  SPACEFAST_RUNTIME_TEST_MODE: "1",
  // A box-level worker bound caps admission; a value in the developer's shell
  // must not change what a test admits. Tests that need one pass it.
  SPACEFAST_PHP_CONNS: "",
} as const;

export function publicAccessConfig(
  config: Record<string, unknown> = {},
  target: "live" | "all_versions" | "live_and_all_versions" = "live",
): Record<string, unknown> {
  const targets = target === "live_and_all_versions" ? ["live", "all_versions"] : [target];
  return {
    ...config,
    public_exposure: {
      v: 1,
      public: true,
      authorizationDigest: "0".repeat(64),
      contentTypes: null,
      externalProxy: false,
      unmodeled: "",
    },
    projection_generation: 1,
    authorization: {
      generation: 1,
      sessionVersion: 0,
      fence: "none",
      acquireUrl: "https://access.spacefast.test/acquire/runtime-public",
      spaceClaimed: true,
      grants: targets.map((kind) => ({
        id: `grt_runtime_public_${kind}`,
        generation: 1,
        name: "Public",
        audience: { kind: "public" },
        resources: { include: ["/**"], exclude: [] },
        capabilities: ["page.view"],
        constraints: {},
        target: { kind },
        source: { kind: "managed", reference: "test:runtime-public" },
      })),
    },
  };
}
const rogue = generateKeyPairSync("ed25519");

export function base64url(data: string | Uint8Array): string {
  return Buffer.from(data).toString("base64url");
}

export function signEd25519Jwt(
  signingKey: Parameters<typeof sign>[2],
  kid: string,
  claims: Record<string, unknown>,
): string {
  const header = base64url(JSON.stringify({ alg: "EdDSA", kid }));
  const payload = base64url(JSON.stringify(claims));
  const signature = sign(null, Buffer.from(`${header}.${payload}`), signingKey);
  return `${header}.${payload}.${base64url(signature)}`;
}

export function visitorIssuer(issuerKey: { export(options: { format: "jwk" }): JsonWebKey }): {
  kid: string;
  alg: string;
  publicKey: string;
} {
  const jwk = issuerKey.export({ format: "jwk" });
  return { kid: "spacefast-runtime-v1", alg: "EdDSA", publicKey: jwk.x ?? "" };
}

export function signToken(
  claims: Record<string, unknown>,
  { ttlSeconds = 300, rogueKey = false } = {},
): string {
  const now = Math.floor(Date.now() / 1000);
  return signEd25519Jwt(rogueKey ? rogue.privateKey : privateKey, KEY_ID, {
    exp: now + ttlSeconds,
    nbf: now - 30,
    ...claims,
  });
}

let tokenRuntimeInstanceId = RUNTIME_INSTANCE_ID;
export function setRuntimeInstanceId(instanceId: string): void {
  tokenRuntimeInstanceId = instanceId;
}

export function runtimeJwks() {
  return z.object({ keys: z.array(z.record(z.string(), z.unknown())) }).parse(JSON.parse(JWKS));
}

export function managementToken(action: string, scope: Record<string, unknown> = {}): string {
  return signToken({
    aud: "stattic-runtime-management",
    runtime_instance_id: tokenRuntimeInstanceId,
    operation_id: `op_${action}`,
    action,
    box_sync: 1,
    jti: `jti_${randomUUID()}`,
    ...scope,
  });
}

export function uploadToken(
  spaceId: string,
  uploadId: string,
  versionId: string,
  overrides: Record<string, unknown> = {},
): string {
  return signToken({
    aud: "stattic-runtime-upload",
    runtime_instance_id: tokenRuntimeInstanceId,
    space_id: spaceId,
    deploy_session_id: uploadId,
    version_id: versionId,
    ...overrides,
  });
}

export function blobGateToken(
  spaceId: string,
  sha256Hex: string,
  resolver: { record: string } | { upload: string } | { versionId: string; variantRoute?: string },
  { ttlSeconds = 600, rogueKey = false }: { ttlSeconds?: number; rogueKey?: boolean } = {},
): string {
  return signToken(
    {
      aud: "spacefast-blob-gate",
      space_id: spaceId,
      sha256: sha256Hex,
      ...("record" in resolver ? { record: resolver.record } : {}),
      ...("upload" in resolver ? { upload: resolver.upload } : {}),
      ...("versionId" in resolver
        ? {
            version_id: resolver.versionId,
            ...(resolver.variantRoute ? { route_name: resolver.variantRoute } : {}),
          }
        : {}),
    },
    { ttlSeconds, rogueKey },
  );
}

export type VersionFileView = "source" | "served";

export function blobGatePathToken(
  spaceId: string,
  versionId: string,
  filePath: string,
  view: VersionFileView,
  { ttlSeconds = 600, rogueKey = false }: { ttlSeconds?: number; rogueKey?: boolean } = {},
): string {
  return signToken(
    {
      aud: "spacefast-blob-gate",
      space_id: spaceId,
      version_id: versionId,
      path: filePath,
      view,
    },
    { ttlSeconds, rogueKey },
  );
}

export function runtimeHttpPath(apiPath: string): string {
  for (const base of [RUNTIME_HTTP_API_BASE, RUNTIME_UPLOAD_API_BASE]) {
    if (apiPath !== base && !apiPath.startsWith(`${base}/`)) continue;
    const route = apiPath === base ? "/" : apiPath.slice(base.length);
    if (route === "/") return base;
    const [pathname = "/", query = ""] = route.split("?", 2);
    const params = new URLSearchParams(query);
    params.set("route", pathname);
    return `${base}?${params.toString()}`;
  }
  return apiPath;
}

export type EdgePurgeCall = {
  hostname: string;
  reason: string;
  uris: string[];
};

export type Runtime = {
  baseUrl: string;
  root: string;
  engineRoot: string;
  storageRoot: string;
  processId: number;
  diagnostics: () => string;
  restart: () => Promise<void>;
  edgePurges?: EdgePurgeCall[];
  stop: () => void;
};

export type RuntimeOptions = {
  releaseDirectory?: string;
  env?: Record<string, string>;
  isolatedEnv?: boolean;
  atomicData?: Record<string, string>;
  visitorScheme?: "http" | "https";
  autoPrependInit?: boolean;
  phpBinary?: string;
  phpIni?: Record<string, string>;
  captureEdgePurges?: boolean;
};

function ensureIdentityPlugin(): void {
  const build = spawnSync(process.execPath, [path.join(RUNTIME_DIR, "identity/build.ts")], {
    cwd: REPO_ROOT,
    encoding: "utf8",
  });
  if (build.status !== 0)
    throw new Error(`Identity build failed:\n${build.stdout}\n${build.stderr}`);
}

type InstalledEngineManifest = {
  files: string[];
  executables: string[];
  aliases: Array<{ source: string; path: string }>;
  trees: Array<{ source: string; path: string }>;
};

function walkFiles(root: string): string[] {
  const files: string[] = [];
  const visit = (directory: string, prefix: string): void => {
    for (const entry of readdirSync(directory, { withFileTypes: true })) {
      const relative = prefix === "" ? entry.name : `${prefix}/${entry.name}`;
      if (entry.isDirectory()) visit(path.join(directory, entry.name), relative);
      else if (entry.isFile()) files.push(relative);
      else throw new Error(`unexpected release link: ${relative}`);
    }
  };
  visit(root, "");
  return files.toSorted();
}

function hashPayloadEntry(
  digest: ReturnType<typeof createHash>,
  servedPath: string,
  mode: number,
  source: string,
): void {
  const bytes = readFileSync(source);
  digest.update(`${servedPath}\0${mode}\0${bytes.byteLength}\0`);
  digest.update(bytes);
}

function engineLoaderIdentity(releaseRoot: string, manifest: InstalledEngineManifest): string {
  const digest = createHash("sha256");
  for (const tree of manifest.trees.toSorted((left, right) =>
    left.path.localeCompare(right.path),
  )) {
    for (const relative of walkFiles(path.join(releaseRoot, tree.source))) {
      hashPayloadEntry(
        digest,
        `${tree.path}/${relative}`,
        0o644,
        path.join(releaseRoot, tree.source, relative),
      );
    }
  }
  for (const alias of manifest.aliases.toSorted((left, right) =>
    left.path.localeCompare(right.path),
  )) {
    hashPayloadEntry(
      digest,
      alias.path,
      manifest.executables.includes(alias.source) ? 0o755 : 0o644,
      path.join(releaseRoot, alias.source),
    );
  }
  return digest.digest("hex");
}

function engineReleaseIdentity(releaseRoot: string): string {
  const digest = createHash("sha256");
  for (const relative of walkFiles(releaseRoot).filter((file) => file !== ".payload-identity")) {
    const source = path.join(releaseRoot, relative);
    hashPayloadEntry(digest, relative, lstatSync(source).mode & 0o7777, source);
  }
  return digest.digest("hex");
}

function installEngine(root: string, sourceRoot = RUNTIME_DIR): void {
  // SAFETY: runtime/installer.php validates this file's shape at install time; the harness reads the same fields.
  const manifest = JSON.parse(
    readFileSync(path.join(sourceRoot, "engine-manifest.json"), "utf8"),
  ) as {
    files: string[];
    aliases: Array<{ source: string; path: string }>;
    trees: Array<{ source: string; path: string }>;
    executables: string[];
  };
  if (sourceRoot === RUNTIME_DIR) {
    ensureZeroDashboardPlugin();
    ensureIdentityPlugin();
  }
  const missing = manifest.files.filter(
    (file) =>
      !["bin/stattic-runtime", "bin/zero", "bin/zero.SOURCE.json", "bin/zero.LICENSES"].includes(
        file,
      ) && !existsSync(path.join(sourceRoot, file)),
  );
  if (missing.length > 0) {
    throw new Error(
      `engine-manifest.json names files that do not exist: ${missing.join(", ")} — ` +
        "the manifest is stale relative to the engine tree",
    );
  }
  const release = "releases/test";
  const releaseRoot = path.join(root, ".stattic", release);
  for (const file of manifest.files) {
    if (file.startsWith("bin/zero") && !existsSync(path.join(sourceRoot, file))) continue;
    const target = path.join(releaseRoot, file);
    mkdirSync(path.dirname(target), { recursive: true });
    const source =
      file === "bin/stattic-runtime" && sourceRoot === RUNTIME_DIR
        ? runtimeBinaryPath()
        : path.join(sourceRoot, file);
    cpSync(source, target);
    chmodSync(target, manifest.executables.includes(file) ? 0o755 : 0o644);
  }
  for (const tree of manifest.trees ?? []) {
    const source = path.join(sourceRoot, tree.source);
    if (!existsSync(source)) continue;
    const releaseTree = path.join(releaseRoot, tree.source);
    cpSync(source, releaseTree, { recursive: true });
    for (const file of walkFiles(releaseTree)) chmodSync(path.join(releaseTree, file), 0o644);
  }
  for (const alias of manifest.aliases) {
    const source = path.join(sourceRoot, alias.source);
    if (!existsSync(source)) continue;
    const target = path.join(root, alias.path);
    mkdirSync(path.dirname(target), { recursive: true });
    cpSync(source, target);
    chmodSync(target, manifest.executables.includes(alias.source) ? 0o755 : 0o644);
  }
  const installedManifest: InstalledEngineManifest = {
    files: manifest.files.filter((file) => existsSync(path.join(releaseRoot, file))),
    executables: manifest.executables.filter((file) => existsSync(path.join(releaseRoot, file))),
    aliases: manifest.aliases.filter((alias) => existsSync(path.join(releaseRoot, alias.source))),
    trees: manifest.trees.filter((tree) => existsSync(path.join(releaseRoot, tree.source))),
  };
  writeFileSync(
    path.join(releaseRoot, "engine-manifest.json"),
    `${JSON.stringify({ ...manifest, ...installedManifest })}\n`,
  );
  chmodSync(path.join(releaseRoot, "engine-manifest.json"), 0o644);
  const loaderIdentity = engineLoaderIdentity(releaseRoot, installedManifest);
  for (const tree of installedManifest.trees) {
    const source = path.join(releaseRoot, tree.source);
    if (!existsSync(source)) continue;
    const target = path.join(root, tree.path);
    const version = path.join(
      path.dirname(target),
      "spacefast-tree-releases",
      path.basename(tree.path),
      `${loaderIdentity}-test`,
    );
    mkdirSync(path.dirname(version), { recursive: true });
    cpSync(source, version, { recursive: true });
    symlinkSync(
      path.join("spacefast-tree-releases", path.basename(tree.path), `${loaderIdentity}-test`),
      target,
    );
  }
  const releaseIdentity = engineReleaseIdentity(releaseRoot);
  const installRoot = path.join(root, ".stattic");
  writeFileSync(path.join(releaseRoot, ".payload-identity"), `${releaseIdentity}\n`, {
    mode: 0o644,
  });
  writeFileSync(path.join(installRoot, "loader-version"), `${loaderIdentity}\n`, { mode: 0o644 });
  writeActiveReleasePointer(path.join(root, ".stattic"), release);
  const authorityRoot = path.join(installRoot, "release-authorities");
  mkdirSync(authorityRoot, { recursive: true, mode: 0o700 });
  writeFileSync(
    path.join(authorityRoot, "test.json"),
    `${JSON.stringify({
      format: "spacefast.runtime.release-authority.v1",
      release: "test",
      payload_identity: releaseIdentity,
      loader_identity: loaderIdentity,
      revision: "source-tree",
    })}\n`,
    { mode: 0o600 },
  );
  const nativeSha256 = createHash("sha256")
    .update(readFileSync(path.join(releaseRoot, "bin/stattic-runtime")))
    .digest("hex");
  writeFileSync(
    path.join(installRoot, "active-release-proof.json"),
    `${JSON.stringify({
      format: "spacefast.runtime.active-release-proof.v1",
      release,
      revision: "source-tree",
      payload_identity: releaseIdentity,
      loader_identity: loaderIdentity,
      native_sha256: nativeSha256,
    })}\n`,
    { mode: 0o600 },
  );
  writeFileSync(path.join(installRoot, "installer.lock"), "");
  writeFileSync(path.join(installRoot, "publication.lock"), "");
  mkdirSync(path.join(installRoot, "storage"), { recursive: true });
}

function writeGeneratedConfig(root: string): void {
  writeFileSync(
    path.join(root, ".stattic/storage/config.generated.php"),
    ["<?php", "declare(strict_types=1);", ""].join("\n"),
  );
}

export type PhpServer = {
  baseUrl: string;
  processId: number;
  diagnostics: () => string;
  stop: () => void;
};

export async function startPhpServer(input: {
  binary?: string | undefined;
  linux?: boolean;
  args: readonly string[];
  router: string;
  cwd: string;
  env: NodeJS.ProcessEnv;
  isolatedEnv?: boolean | undefined;
}): Promise<PhpServer> {
  const phpArgs = ["-d", "opcache.enable=0", ...input.args, "-S", "127.0.0.1:0", input.router];
  const linux = input.linux ? linuxPhpCommand(input.cwd, input.env, phpArgs) : undefined;
  const env = linux
    ? { ...(input.isolatedEnv ? dockerClientEnv() : process.env), ...input.env }
    : input.env;
  if (linux) recordLinuxPhpClientEnv(linux.name, env);
  const server = spawn(
    linux?.binary ?? input.binary ?? PHP_BINARY,
    // `php -S` is the cli-server SAPI, which opcache.enable_cli does not
    // govern: OPcache stays on with timestamp revalidation every few seconds,
    // so a fixture that rewrites a PHP file in place keeps executing the
    // compiled copy. Fixtures serve the bytes on disk; a caller that is
    // testing OPcache itself overrides this in its own args.
    linux?.args ?? phpArgs,
    {
      cwd: input.cwd,
      stdio: ["ignore", "ignore", "pipe"],
      // PHP_CLI_SERVER_WORKERS forks children. Give the fixture its own process
      // group so stop() can reap the whole server instead of leaking listeners
      // after killing only the parent process.
      detached: process.platform !== "win32",
      env,
    },
  );
  const closed = new Promise<void>((resolve) => server.once("close", () => resolve()));
  const listening = Promise.withResolvers<string>();
  let diagnostics = "";
  server.stderr.on("data", (chunk: Buffer) => {
    diagnostics = (diagnostics + chunk.toString()).slice(-8192);
    const match = diagnostics.match(
      /Development Server \(http:\/\/127\.0\.0\.1:([1-9]\d*)\) started/,
    );
    if (match?.[1]) listening.resolve(`http://127.0.0.1:${match[1]}`);
  });
  server.once("error", listening.reject);
  server.once("exit", (code, signal) => {
    listening.reject(new Error(`php_exited:${code ?? signal}`));
  });
  const killServer = () => {
    if (process.platform !== "win32" && server.pid !== undefined) {
      try {
        process.kill(-server.pid, "SIGKILL");
        return;
      } catch {}
    }
    server.kill("SIGKILL");
  };
  const stop = () => {
    killServer();
    if (linux) stopLinuxPhp(linux.name);
  };

  // Docker may download the pinned image before PHP can announce its port.
  const startup = AbortSignal.timeout(linux ? 310_000 : 10_000);
  const abortStartup = () => listening.reject(new Error("php_server_start_timeout"));
  startup.addEventListener("abort", abortStartup, { once: true });
  let baseUrl: string;
  let processId: number;
  try {
    baseUrl = await listening.promise;
    if (server.exitCode !== null || server.signalCode !== null) {
      throw new Error(`php_exited:${server.exitCode ?? server.signalCode}`);
    }
    const readiness = linux ? AbortSignal.timeout(10_000) : startup;
    let response: Response;
    for (;;) {
      try {
        // Docker's host-port forwarding may follow PHP's listening signal.
        // oxlint-disable-next-line no-await-in-loop -- bounded fixture readiness poll
        response = await fetch(`${baseUrl}/__spacefast/health.php`, { signal: readiness });
        break;
      } catch (cause) {
        if (!linux || readiness.aborted || server.exitCode !== null || server.signalCode !== null) {
          throw cause;
        }
        // oxlint-disable-next-line no-await-in-loop -- bounded fixture readiness poll
        await Bun.sleep(25);
      }
    }
    if (server.exitCode !== null || server.signalCode !== null) {
      throw new Error(`php_exited:${server.exitCode ?? server.signalCode}`);
    }
    if (!response.ok) throw new Error(`php_health_failed:${response.status}`);
    if (server.pid === undefined) throw new Error("php_server_pid_missing");
    processId = server.pid;
  } catch (cause) {
    // A failed startup may still be creating its container. Reap the creator
    // before asking Docker to remove its name. Normal stop follows readiness.
    killServer();
    await closed;
    if (linux) stopLinuxPhp(linux.name);
    const prerequisites = linux
      ? "Released Linux runtimes require Docker with linux/amd64 support and host networking. Start Docker/OrbStack and retry.\n"
      : "";
    throw new Error(`PHP fixture startup failed.\n${prerequisites}${diagnostics}`, { cause });
  } finally {
    startup.removeEventListener("abort", abortStartup);
  }
  return { baseUrl, processId, diagnostics: () => diagnostics, stop };
}

/**
 * A published engine's PHP process (and a candidate engine's, when asked)
 * gets only the fixture's variables, PATH, and a HOME inside the fixture
 * root, never the runner's environment: a release is code this checkout did
 * not build, and the runner's HOME,
 * credentials and proxy settings are not its business. The HOME lives in the
 * root so the Docker transport, which mounts only the root, sees it too.
 * Variables an engine reads to stay local (`SPACEFAST_EVENTS_URL` and the
 * update-check flags, for example) come from the caller's `env`.
 */
function isolatedEngineEnv(root: string, fixtureEnv: Record<string, string>) {
  const home = path.join(root, ".home");
  mkdirSync(home, { recursive: true });
  return { PATH: process.env.PATH ?? "", ...fixtureEnv, HOME: home };
}

export async function startRuntime(options: RuntimeOptions = {}): Promise<Runtime> {
  const releaseDirectory = options.releaseDirectory ?? process.env.SPACEFAST_TEST_RELEASE_DIRECTORY;
  // Released artifacts contain Linux x86-64 executables. Keep the verified
  // release intact and move PHP with it, rather than replacing its finalizer.
  const linux = Boolean(
    releaseDirectory && (process.platform !== "linux" || process.arch !== "x64"),
  );
  // realpathSync: macOS tmpdirs live behind the /var -> /private/var symlink.
  // The engine compares textually-normalized candidate paths against
  // realpath'd roots (shared/storage.php private-path asserts) and
  // get_included_files() reports resolved paths, so every path a test hands
  // to PHP (e.g. rt.storageRoot into a CLI spawn) must already be resolved —
  // in-server requests get this for free because getcwd() resolves symlinks.
  const root = realpathSync(mkdtempSync(path.join(os.tmpdir(), "stattic-runtime-test-")));
  await fetchToolkitPhar();
  installEngine(root, releaseDirectory);
  const atomicData = { ...RUNTIME_ATOMIC_DATA, ...options.atomicData };
  writeFileSync(path.join(root, ".atomic-persistent-data.json"), `${JSON.stringify(atomicData)}\n`);
  writeGeneratedConfig(root);
  if (options.autoPrependInit) {
    writeFileSync(
      path.join(root, ".stattic/test-prepend.php"),
      [
        "<?php",
        `require ${JSON.stringify(RUNTIME_TEST_ATOMIC_PREPEND)};`,
        `require ${JSON.stringify(path.join(root, ".stattic/releases/test/engine/init.php"))};`,
        "",
      ].join("\n"),
    );
  }
  const phpArgs = ["-d", `auto_prepend_file=${RUNTIME_TEST_ATOMIC_PREPEND}`];
  if (options.autoPrependInit) {
    phpArgs[1] = `auto_prepend_file=${path.join(root, ".stattic/test-prepend.php")}`;
  }
  for (const [name, value] of Object.entries(options.phpIni ?? {})) {
    phpArgs.push("-d", `${name}=${value}`);
  }
  const edgePurges: EdgePurgeCall[] = [];
  const edgeCapture = options.captureEdgePurges ? startEdgePurgeCapture(edgePurges) : null;
  const edgeCaptureEnv: Record<string, string> = edgeCapture
    ? {
        ATOMIC_SITE_ID: "152088120",
        ATOMIC_SITE_API_KEY: "test-edge-cache-key",
        SPACEFAST_EDGE_CACHE_API_BASE: edgeCapture.apiBase,
      }
    : {};

  const fixtureEnv = {
    ...DEFAULT_ENV,
    SPACEFAST_RUNTIME_BIN:
      options.env?.SPACEFAST_RUNTIME_BIN ??
      (releaseDirectory
        ? path.join(root, ".stattic/releases/test/bin/stattic-runtime")
        : runtimeBinaryPath()),
    ...edgeCaptureEnv,
    ...options.env,
    SPACEFAST_TEST_VISITOR_SCHEME: options.visitorScheme ?? "http",
  };
  const isolated = Boolean(releaseDirectory) || options.isolatedEnv === true;
  const bootServer = () =>
    startPhpServer({
      binary: options.phpBinary,
      linux,
      args: phpArgs,
      router: RUNTIME_TEST_ROUTER,
      cwd: root,
      env: isolated
        ? isolatedEngineEnv(root, fixtureEnv)
        : linux
          ? fixtureEnv
          : { ...process.env, ...fixtureEnv },
      isolatedEnv: isolated,
    });
  let server: PhpServer;
  try {
    server = await bootServer();
  } catch (cause) {
    edgeCapture?.stop();
    rmSync(root, { recursive: true, force: true });
    throw cause;
  }

  return {
    get baseUrl() {
      return server.baseUrl;
    },
    root,
    engineRoot: path.join(root, ".stattic/releases/test/engine"),
    storageRoot: path.join(root, ".stattic", "storage"),
    get processId() {
      return server.processId;
    },
    diagnostics: () => server.diagnostics(),
    restart: async () => {
      server.stop();
      server = await bootServer();
    },
    edgePurges: edgeCapture ? edgePurges : undefined,
    stop: () => {
      server.stop();
      edgeCapture?.stop();
      rmSync(root, { recursive: true, force: true });
    },
  };
}

type EdgePurgeCapture = { apiBase: string; stop: () => void };

function startEdgePurgeCapture(sink: EdgePurgeCall[]): EdgePurgeCapture {
  const server = Bun.serve({
    hostname: "127.0.0.1",
    port: 0,
    async fetch(request) {
      const url = new URL(request.url);
      const match = url.pathname.match(/\/edge-cache\/\d+\/purge\/([^/]+)$/);
      if (request.method !== "POST" || match === null) {
        return new Response('{"message":"Invalid action","data":[]}', { status: 400 });
      }
      const hostname = decodeURIComponent(match[1] ?? "");
      const form = new URLSearchParams(await request.text());
      const uris: string[] = [];
      for (const [key, value] of form) {
        if (key.startsWith("purge_uris")) {
          uris.push(value);
        }
      }
      const action = form.get("wp_action") ?? "";
      sink.push({
        hostname,
        reason: action.startsWith("spacefast:") ? action.slice("spacefast:".length) : action,
        uris,
      });
      return new Response('{"message":"OK","data":[]}', {
        headers: { "content-type": "application/json" },
      });
    },
  });
  return {
    apiBase: `http://127.0.0.1:${server.port}/api/v1.0`,
    stop: () => void server.stop(true),
  };
}

function shellQuote(value: string): string {
  return `'${value.replace(/'/g, `'\\''`)}'`;
}

export function dispatchCli(
  rt: Runtime,
  stdin: string,
  options: { env?: Record<string, string | undefined>; phpFlags?: readonly string[] } = {},
): Promise<{ exitCode: number; stdout: string; stderr: string; elapsedMs: number }> {
  const env = options.env ?? { PATH: process.env.PATH, HOME: process.env.HOME };
  const requestPath = path.join(rt.root, `.dispatch-${Date.now()}-${Math.random()}.json`);
  const stdoutPath = `${requestPath}.stdout`;
  const stderrPath = `${requestPath}.stderr`;
  writeFileSync(requestPath, stdin);
  const start = Date.now();
  const child = spawn(
    "sh",
    [
      "-c",
      [
        shellQuote(PHP_BINARY),
        "-d display_errors=stderr",
        ...(options.phpFlags ?? []),
        `-d auto_prepend_file=${shellQuote(RUNTIME_TEST_ATOMIC_PREPEND)}`,
        shellQuote(path.join(rt.engineRoot, "admin/dispatch.php")),
        ">",
        shellQuote(stdoutPath),
        "2>",
        shellQuote(stderrPath),
      ].join(" "),
    ],
    {
      cwd: rt.root,
      env: { ...env, SPACEFAST_RUNTIME_DISPATCH_REQUEST_PATH: requestPath },
      stdio: "ignore",
    },
  );
  return once(child, "exit").then(([code]) => ({
    exitCode: (code as number | null) ?? 1,
    stdout: readFileSync(stdoutPath, "utf8"),
    stderr: readFileSync(stderrPath, "utf8"),
    elapsedMs: Date.now() - start,
  }));
}

export function dispatchEnvelope(
  method: string,
  apiPath: string,
  action: string,
  scope: Record<string, unknown> = {},
  body?: unknown,
): Record<string, unknown> {
  return {
    method,
    path: runtimeHttpPath(apiPath),
    authorization: `Bearer ${managementToken(action, scope)}`,
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
  };
}

export async function api(
  rt: Runtime,
  method: string,
  apiPath: string,
  action: string,
  scope: Record<string, unknown> = {},
  body?: unknown,
): Promise<Response> {
  return fetch(`${rt.baseUrl}${runtimeHttpPath(apiPath)}`, {
    method,
    headers: {
      "content-type": "application/json",
      authorization: `Bearer ${managementToken(action, scope)}`,
    },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
}

export async function apiJson<T = Record<string, unknown>>(
  rt: Runtime,
  method: string,
  apiPath: string,
  action: string,
  scope: Record<string, unknown> = {},
  body?: unknown,
  expectedStatus = 200,
): Promise<T> {
  const response = await api(rt, method, apiPath, action, scope, body);
  const text = await response.text();
  if (response.status !== expectedStatus) {
    throw new Error(`${method} ${apiPath} -> ${response.status}: ${text}`);
  }
  return JSON.parse(text) as T;
}

export function selfSignedCertificate(dir: string, name: string) {
  const certificate = path.join(dir, `${name}-cert.pem`);
  const key = path.join(dir, `${name}-key.pem`);
  const generate = spawnSync(
    "openssl",
    [
      "req",
      "-x509",
      "-newkey",
      "rsa:2048",
      "-nodes",
      "-days",
      "1",
      "-subj",
      "/CN=127.0.0.1",
      "-addext",
      "subjectAltName=IP:127.0.0.1",
      "-keyout",
      key,
      "-out",
      certificate,
    ],
    { encoding: "utf8" },
  );
  if (generate.status !== 0) throw new Error(generate.stderr);
  return { certificate, key };
}

export async function get(
  rt: Runtime,
  host: string,
  requestPath: string,
  init: Omit<RequestInit, "headers"> & { headers?: Record<string, string> } = {},
): Promise<Response> {
  return fetch(`${rt.baseUrl}${runtimeHttpPath(requestPath)}`, {
    redirect: "manual",
    ...init,
    // PHP's CLI server closes some bodyless responses (notably 304) in a way
    // that can leave Bun's Linux fetch pool holding a stale HTTP/1.1 socket.
    // The next behavioral probe then sees ECONNRESET before it reaches PHP.
    // This fixture is not a connection-pooling test, so make every request own
    // its transport and keep the assertions focused on runtime behavior.
    headers: { Connection: "close", Host: host, ...init.headers },
  });
}

export type HealthServing = { state: string; version_match: boolean; edge_purge_pending: boolean };

export async function healthServing(
  rt: Runtime,
  host: string,
  versionId: string,
): Promise<HealthServing | undefined> {
  const response = await get(rt, host, `/__spacefast/health.php?v=${versionId}`);
  // SAFETY: Callers assert the fields they read.
  return ((await response.json()) as { serving?: HealthServing }).serving;
}

export async function getBlob(
  rt: Runtime,
  host: string,
  token: string,
  init: Omit<RequestInit, "headers"> & { headers?: Record<string, string> } = {},
): Promise<Response> {
  return get(rt, host, `${RUNTIME_BLOB_GATE_PREFIX}${token}`, init);
}

export async function redeemHandoff(
  rt: Runtime,
  host: string,
  token: string,
  returnTo = "/",
  cookie?: string,
): Promise<Response> {
  return get(
    rt,
    host,
    `/__spacefast/in/${encodeURIComponent(token)}?return=${encodeURIComponent(returnTo)}`,
    cookie ? { headers: { cookie } } : {},
  );
}

export function sha256(content: string | Uint8Array): string {
  return new Bun.CryptoHasher("sha256").update(content).digest("hex");
}

export async function errorCode(response: Response): Promise<string> {
  const body = (await response.json()) as { code?: string };
  return body.code ?? "";
}

export function problemDocument(
  status: number,
  code: string,
  detail?: string,
  extra: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    type: errorDocsUrl(code),
    title: errorTitle(code),
    status,
    ...(detail ? { detail } : {}),
    code,
    ...extra,
  };
}

export type DeployFile =
  | string
  | Uint8Array
  | { content: string | Uint8Array; contentType?: string };

export type DeployFiles = Record<string, DeployFile>;

export type ManifestEntry = {
  path: string;
  size: number;
  sha256: string;
  contentType?: string;
};

export type PublishSession = {
  spaceId: string;
  versionId: string;
  uploadId: string;
  token: string;
  manifest: ManifestEntry[];
};

function fileBytes(file: DeployFile): Uint8Array {
  const content = typeof file === "object" && "content" in file ? file.content : file;
  return typeof content === "string" ? Buffer.from(content, "utf8") : content;
}

function fileContentType(file: DeployFile): string | undefined {
  return typeof file === "object" && "content" in file ? file.contentType : undefined;
}

export function manifestFor(files: DeployFiles): ManifestEntry[] {
  return Object.entries(files).map(([filePath, file]) => {
    const bytes = fileBytes(file);
    const contentType = fileContentType(file);
    const entry: ManifestEntry = {
      path: filePath,
      size: bytes.byteLength,
      sha256: sha256(bytes),
    };
    if (contentType) entry.contentType = contentType;
    return entry;
  });
}

export type CreateSessionOptions = {
  metadata?: Record<string, unknown>;
  retainedFiles?: ManifestEntry[];
  reusableVersionId?: string;
  retention?: "all" | "list" | "none";
  manifestHash?: string;
  expiresAt?: string;
  extra?: Record<string, unknown>;
};

export async function createDeclaredSession(
  rt: Runtime,
  spaceId: string,
  versionId: string,
  files: DeployFiles,
  options: CreateSessionOptions = {},
): Promise<PublishSession> {
  const manifest = manifestFor(files);
  const created = await apiJson<{ upload_id: string }>(
    rt,
    "POST",
    `${RUNTIME_HTTP_API_BASE}/spaces/${spaceId}/versions`,
    "create_version",
    { space_id: spaceId },
    {
      version_id: versionId,
      files: manifest,
      ...(options.metadata ? { metadata: options.metadata } : {}),
      ...(options.retention ? { retention: options.retention } : {}),
      ...(options.retainedFiles ? { retained_files: options.retainedFiles } : {}),
      ...(options.reusableVersionId ? { reusable_version_id: options.reusableVersionId } : {}),
      ...(options.manifestHash ? { manifest_hash: options.manifestHash } : {}),
      ...(options.expiresAt ? { expires_at: options.expiresAt } : {}),
      ...options.extra,
    },
    201,
  );
  return {
    spaceId,
    versionId,
    uploadId: created.upload_id,
    token: uploadToken(spaceId, created.upload_id, versionId),
    manifest,
  };
}

export async function blobsHave(
  rt: Runtime,
  session: Pick<PublishSession, "spaceId" | "token">,
  shas: string[],
): Promise<Response> {
  return fetch(
    `${rt.baseUrl}${runtimeHttpPath(`${RUNTIME_UPLOAD_API_BASE}/spaces/${session.spaceId}/blobs/have`)}`,
    {
      method: "POST",
      headers: {
        "content-type": "application/json",
        authorization: `Bearer ${session.token}`,
      },
      body: JSON.stringify({ shas }),
    },
  );
}

export async function blobsHaveMissing(
  rt: Runtime,
  session: Pick<PublishSession, "spaceId" | "token">,
  shas: string[],
): Promise<string[]> {
  const response = await blobsHave(rt, session, shas);
  const text = await response.text();
  if (response.status !== 200) {
    throw new Error(`blobs/have -> ${response.status}: ${text}`);
  }
  return (JSON.parse(text) as { missing: string[] }).missing;
}

export async function putBlob(
  rt: Runtime,
  spaceId: string,
  token: string,
  shaHex: string,
  content: string | Uint8Array,
): Promise<Response> {
  return fetch(
    `${rt.baseUrl}${runtimeHttpPath(`${RUNTIME_UPLOAD_API_BASE}/spaces/${spaceId}/blobs/${shaHex}`)}`,
    {
      method: "PUT",
      headers: { authorization: `Bearer ${token}` },
      body: content,
    },
  );
}

// `_stattic_runtime_upload_blobs_have` caps one negotiation at 2048 shas.
const BLOBS_HAVE_MAX = 2048;

export async function uploadSessionBlobs(
  rt: Runtime,
  session: PublishSession,
  files: DeployFiles,
): Promise<void> {
  const bytesBySha = new Map<string, Uint8Array>();
  const pathsBySha = new Map<string, string[]>();
  for (const [filePath, file] of Object.entries(files)) {
    const bytes = fileBytes(file);
    const sha = sha256(bytes);
    bytesBySha.set(sha, bytes);
    pathsBySha.set(sha, [...(pathsBySha.get(sha) ?? []), filePath]);
  }
  const shas = [...bytesBySha.keys()];
  const missing: string[] = [];
  for (let index = 0; index < shas.length; index += BLOBS_HAVE_MAX) {
    // oxlint-disable-next-line eslint/no-await-in-loop -- one negotiation per chunk, sequential so a failure names its chunk
    const chunkMissing = await blobsHaveMissing(
      rt,
      session,
      shas.slice(index, index + BLOBS_HAVE_MAX),
    );
    missing.push(...chunkMissing);
  }
  for (const sha of missing) {
    const bytes = bytesBySha.get(sha);
    if (bytes === undefined) {
      throw new Error(`blobs/have reported a sha the session never declared: ${sha}`);
    }
    // oxlint-disable-next-line no-await-in-loop -- uploads stay sequential so a failure names the exact blob
    const response = await putBlob(rt, session.spaceId, session.token, sha, bytes);
    if (response.status !== 200) {
      // oxlint-disable-next-line no-await-in-loop -- error path reads the failing response body
      const body = await response.text();
      throw new Error(
        `PUT blob ${sha} (${(pathsBySha.get(sha) ?? []).join(", ")}) -> ${response.status}: ${body}`,
      );
    }
  }
}

export async function finalize(
  rt: Runtime,
  spaceId: string,
  versionId: string,
  body: Record<string, unknown>,
): Promise<Response> {
  return api(
    rt,
    "POST",
    `${RUNTIME_HTTP_API_BASE}/spaces/${spaceId}/versions/${versionId}/finalize`,
    "finalize_version",
    { space_id: spaceId, version_id: versionId },
    body,
  );
}

export type DeploySpec = {
  spaceId: string;
  versionId: string;
  files: DeployFiles;
  metadata?: Record<string, unknown>;
  serving?: Record<string, unknown>;
  pageArtifacts?: Record<string, string>;
  zero?: Record<string, unknown>;
  functions?: Record<string, unknown>;
  activate?: Record<string, unknown>;
  session?: CreateSessionOptions;
  finalize?: Record<string, unknown>;
};

/**
 * A SpacePress promote's first step: the version runs its production migrations and
 * seed while production still names `expectedLive`. The production route write
 * that follows only moves the pointer.
 */
export async function initializeSpacePress(
  rt: Runtime,
  spaceId: string,
  versionId: string,
  expectedLive: string | null,
  expectedStatus = 200,
) {
  return apiJson<{ initialized?: boolean; code?: string; details?: unknown }>(
    rt,
    "POST",
    `${RUNTIME_HTTP_API_BASE}/spaces/${spaceId}/versions/${versionId}/spacepress/initialize`,
    "initialize_spacepress_version",
    { space_id: spaceId, version_id: versionId },
    { expected_live_version_id: expectedLive },
    expectedStatus,
  );
}

export async function deploy(rt: Runtime, spec: DeploySpec): Promise<void> {
  const session = await createDeclaredSession(rt, spec.spaceId, spec.versionId, spec.files, {
    ...spec.session,
    metadata: spec.metadata ?? spec.session?.metadata,
  });
  await uploadSessionBlobs(rt, session, spec.files);
  await apiJson(
    rt,
    "POST",
    `${RUNTIME_HTTP_API_BASE}/spaces/${spec.spaceId}/versions/${spec.versionId}/finalize`,
    "finalize_version",
    { space_id: spec.spaceId, version_id: spec.versionId },
    {
      upload_id: session.uploadId,
      ...(spec.serving ? { serving: spec.serving } : {}),
      ...(spec.pageArtifacts ? { page_artifacts: spec.pageArtifacts } : {}),
      ...(spec.zero ? { zero: spec.zero } : {}),
      ...(spec.functions ? { functions: spec.functions } : {}),
      ...(spec.activate ? { activate: spec.activate } : {}),
      ...spec.finalize,
    },
  );
}

export async function finalizeRaw(
  rt: Runtime,
  spaceId: string,
  versionId: string,
  files: DeployFiles,
  finalizeBody: Record<string, unknown>,
  sessionOptions: CreateSessionOptions = {},
): Promise<Response> {
  const session = await createDeclaredSession(rt, spaceId, versionId, files, sessionOptions);
  await uploadSessionBlobs(rt, session, files);
  return finalize(rt, spaceId, versionId, { upload_id: session.uploadId, ...finalizeBody });
}

export async function putRoute(
  rt: Runtime,
  spaceId: string,
  routeName: string,
  body: Record<string, unknown>,
  expectedStatus = 200,
): Promise<Response> {
  const response = await api(
    rt,
    "PUT",
    `${RUNTIME_HTTP_API_BASE}/spaces/${spaceId}/routes/${routeName}`,
    "update_route",
    { space_id: spaceId, route_name: routeName },
    body,
  );
  if (response.status !== expectedStatus) {
    throw new Error(
      `PUT route ${spaceId}/${routeName} -> ${response.status}: ${await response.text()}`,
    );
  }
  return response;
}

export type HostRouteFixture = {
  location: string;
  route_action:
    | { action: "serve"; version_id: string; target_prefix: string }
    | {
        action: "proxy";
        upstream: string;
        target_prefix: string;
        methods: string[];
        headers: Record<string, string>;
        forwardHeaders: string[];
        cache?: "shared";
        bodySizeLimitBytes: number;
        timeoutSeconds: number;
        connectTimeoutSeconds: number;
      };
};

export function prependHostRoutes(rt: Runtime, host: string, routes: HostRouteFixture[]): void {
  const write = Bun.spawnSync([
    PHP_BINARY,
    "-r",
    [
      "require $argv[1];",
      "$routesRoot = $argv[2] . '/routes';",
      "$host = $argv[3];",
      "$fixtures = json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR);",
      "$pointer = json_decode((string) file_get_contents($routesRoot . '/current.json'), true, 512, JSON_THROW_ON_ERROR);",
      "$shard = substr(hash('sha256', $host), 0, 2);",
      "$name = $pointer['shards'][$shard] ?? null;",
      "if (!is_string($name)) { fwrite(STDERR, 'no shard owns ' . $host); exit(1); }",
      "$artifact = include $routesRoot . '/' . $name;",
      "$spaceId = $artifact['hostnames'][$host]['space_id'] ?? '';",
      "foreach ($fixtures as &$route) { $route['space_id'] = $spaceId; }",
      "unset($route);",
      "$artifact['host_routes'][$host] = array_merge($fixtures, $artifact['host_routes'][$host] ?? []);",
      "$written = _sf_php_artifact_write($routesRoot . '/shards', 'hosts-' . $shard, _sf_php_artifact_source($artifact));",
      "_sf_json_write($routesRoot . '/previous.json', $pointer);",
      "$pointer['shards'][$shard] = 'shards/' . $written;",
      "$pointer['gen'] = ((int) $pointer['gen']) + 1;",
      "_sf_json_write($routesRoot . '/current.json', $pointer);",
    ].join("\n"),
    `${rt.engineRoot}/shared/pointers.php`,
    rt.storageRoot,
    host,
    JSON.stringify(routes),
  ]);
  if (write.exitCode !== 0) {
    throw new Error(`failed to install host routes on ${host}: ${write.stderr.toString()}`);
  }
}

// The contract keeps these optional for older bundles; the engine under test
// always sends them.
export type DrainedEvent = RuntimeDrainedEvent &
  Required<Pick<RuntimeDrainedEvent, "cursor" | "event_id">>;

export type DrainResponse = Required<Omit<RuntimeEventsDrainResponse, "events">> & {
  events: DrainedEvent[];
};

export async function drainEvents(
  rt: Runtime,
  body: Record<string, unknown> = {},
): Promise<DrainResponse> {
  return apiJson<DrainResponse>(
    rt,
    "POST",
    `${RUNTIME_HTTP_API_BASE}/events/drain`,
    "drain_events",
    {},
    {
      security_telemetry: true,
      session_id: `ses_${randomUUID().replace(/-/g, "")}`,
      page_id: "page_1",
      ...body,
    },
  );
}

export async function ackEvents(
  rt: Runtime,
  body: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  return apiJson(
    rt,
    "POST",
    `${RUNTIME_HTTP_API_BASE}/events/ack`,
    "ack_events",
    {},
    { security_telemetry: true, ...body },
  );
}

const DUMP_PHP = `
$file = (string) getenv('SF_DUMP_FILE');
$value = is_file($file) ? (@include $file) : null;
$encode = function ($node) use (&$encode) {
    if (is_array($node)) {
        $pairs = [];
        foreach ($node as $key => $child) {
            $pairs[] = [is_string($key) ? base64_encode($key) : $key, $encode($child)];
        }
        return ['a', $pairs];
    }
    if (is_string($node)) {
        return ['s', base64_encode($node)];
    }
    return ['v', $node];
};
echo json_encode($encode($value));
`;

type DumpNode = ["a", Array<[string | number, DumpNode]>] | ["s", string] | ["v", unknown];

function decodeDump(node: DumpNode): unknown {
  if (node[0] === "v") return node[1];
  if (node[0] === "s") return Buffer.from(node[1], "base64").toString("binary");
  const out: Record<string, unknown> = {};
  for (const [key, child] of node[1]) {
    const name =
      typeof key === "number" ? String(key) : Buffer.from(key, "base64").toString("binary");
    out[name] = decodeDump(child);
  }
  return out;
}

export function phpArtifact(file: string): unknown {
  const proc = Bun.spawnSync([PHP_BINARY, "-d", "opcache.enable_cli=0", "-r", DUMP_PHP], {
    env: { ...process.env, SF_DUMP_FILE: file },
  });
  const stdout = proc.stdout.toString();
  if (proc.exitCode !== 0) {
    throw new Error(`php artifact dump failed (${file}):\n${stdout}\n${proc.stderr.toString()}`);
  }
  const decoded = decodeDump(JSON.parse(stdout) as DumpNode);
  return decoded !== null && typeof decoded === "object" ? decoded : null;
}

function readJsonFile(file: string): unknown {
  if (!existsSync(file)) return null;
  return JSON.parse(readFileSync(file, "utf8"));
}

export function storagePath(rt: Runtime, ...segments: string[]): string {
  return path.join(rt.storageRoot, ...segments);
}

export function edgePurgeCalls(rt: Runtime): EdgePurgeCall[] {
  if (rt.edgePurges === undefined) {
    throw new Error("edgePurgeCalls requires startRuntime({ captureEdgePurges: true })");
  }
  return rt.edgePurges;
}

export function spaceRoot(rt: Runtime, spaceId: string): string {
  return storagePath(rt, "spaces", spaceId);
}

export function versionRoot(rt: Runtime, spaceId: string, versionId: string): string {
  return storagePath(rt, "spaces", spaceId, "versions", versionId);
}

export function blobPath(rt: Runtime, spaceId: string, shaHex: string): string {
  return storagePath(rt, "spaces", spaceId, "blobs", shaHex.slice(0, 2), shaHex);
}

export function readBlob(rt: Runtime, spaceId: string, shaHex: string): Buffer | null {
  const file = blobPath(rt, spaceId, shaHex);
  return existsSync(file) ? readFileSync(file) : null;
}

export type RoutePointer = {
  schema: number;
  gen: number;
  has_wildcards: boolean;
  shards: Record<string, string>;
  wildcards: string;
};

export function routePointer(rt: Runtime): RoutePointer | null {
  return readJsonFile<RoutePointer>(storagePath(rt, "routes", "current.json"));
}

export function previousRoutePointer(rt: Runtime): RoutePointer | null {
  return readJsonFile<RoutePointer>(storagePath(rt, "routes", "previous.json"));
}

export type HostEntry = {
  space_id?: string;
  version_id?: string;
  route_name?: string;
  route_action?: Record<string, unknown>;
  [key: string]: unknown;
};

export type HostShard = {
  hostnames: Record<string, HostEntry>;
  host_routes: Record<string, unknown>;
};

export function routeShard(rt: Runtime, host: string): HostShard | null {
  const pointer = routePointer(rt);
  const name = pointer?.shards?.[sha256(host).slice(0, 2)];
  return name ? phpArtifact<HostShard>(storagePath(rt, "routes", name)) : null;
}

export function wildcardShard(rt: Runtime): HostShard | null {
  const pointer = routePointer(rt);
  return pointer?.wildcards
    ? phpArtifact<HostShard>(storagePath(rt, "routes", pointer.wildcards))
    : null;
}

export function hostEntry(rt: Runtime, host: string): HostEntry | null {
  return routeShard(rt, host)?.hostnames?.[host] ?? null;
}

export type SpacePointer = { schema: number; gen: number; overlay: string };

export function spaceSessionKey(rt: Runtime, spaceId: string): string {
  return z
    .object({ key: z.string().regex(/^[a-f0-9]{64}$/) })
    .parse(readJsonFile(path.join(spaceRoot(rt, spaceId), "identity", "session-key.json"))).key;
}

export function spacePointer(rt: Runtime, spaceId: string): SpacePointer | null {
  return readJsonFile<SpacePointer>(path.join(spaceRoot(rt, spaceId), "space.json"));
}

export type SpaceOverlay = {
  schema: number;
  open: boolean;
  fence: string | null;
  access_gen: number;
  session_ver: number;
  versions: Record<string, string>;
  grants: Record<string, unknown> | null;
  exchange: Record<string, unknown>;
  [key: string]: unknown;
};

export function spaceOverlay(rt: Runtime, spaceId: string): SpaceOverlay | null {
  const pointer = spacePointer(rt, spaceId);
  return pointer?.overlay
    ? phpArtifact<SpaceOverlay>(path.join(spaceRoot(rt, spaceId), pointer.overlay))
    : null;
}

export type VersionRootPointer = { root: string };

export function versionRootPointer(
  rt: Runtime,
  spaceId: string,
  versionId: string,
): VersionRootPointer | null {
  return readJsonFile<VersionRootPointer>(
    path.join(versionRoot(rt, spaceId, versionId), "root.json"),
  );
}

export type VersionRootArtifact = {
  schema: number;
  compiler?: string;
  /** `{"*": "responses-<h16>.php"}`, or `{"<xx>": "responses-<xx>-<h16>.php"}` when split. */
  tables: Record<string, string>;
};

export function versionRootArtifact(
  rt: Runtime,
  spaceId: string,
  versionId: string,
): VersionRootArtifact | null {
  const pointer = versionRootPointer(rt, spaceId, versionId);
  return pointer?.root
    ? phpArtifact<VersionRootArtifact>(path.join(versionRoot(rt, spaceId, versionId), pointer.root))
    : null;
}

export function responseTableFiles(
  rt: Runtime,
  spaceId: string,
  versionId: string,
): Record<string, string> {
  return versionRootArtifact(rt, spaceId, versionId)?.tables ?? {};
}

export type ResponseEntry = {
  /** status */ s?: number;
  /** headers, lower-case keys */ h?: Record<string, string>;
  /** body blob sha256, absent for pure-header responses */ b?: string;
  /** precomputed ETag payload, no quotes */ et?: string;
  /** body length */ len?: number;
  /** 0 = accel, 1 = php-body */ lane?: number;
  /** cache class: "imm" | "html" | "no" */ cc?: string;
  /** action */ a?: Record<string, unknown> | null;
  /** rules-first marker */ r?: unknown;
  /** provider-allowlisted client-URL extension */ xa?: unknown;
  [key: string]: unknown;
};

export function responseEntries(
  rt: Runtime,
  spaceId: string,
  versionId: string,
): Record<string, ResponseEntry> {
  const dir = versionRoot(rt, spaceId, versionId);
  const entries: Record<string, ResponseEntry> = {};
  for (const file of Object.values(responseTableFiles(rt, spaceId, versionId))) {
    Object.assign(entries, phpArtifact<Record<string, ResponseEntry>>(path.join(dir, file)) ?? {});
  }
  return entries;
}

export function responseEntry(
  rt: Runtime,
  spaceId: string,
  versionId: string,
  key: string,
): ResponseEntry | null {
  return responseEntries(rt, spaceId, versionId)[key] ?? null;
}

export function versionMetadata(
  rt: Runtime,
  spaceId: string,
  versionId: string,
): Record<string, unknown> | null {
  return readJsonFile<Record<string, unknown>>(
    path.join(versionRoot(rt, spaceId, versionId), "metadata.json"),
  );
}

export type CatalogObject = { sha256: string; size: number; contentType: string };

export type VersionCatalog = {
  format: string;
  spaceId: string;
  versionId: string;
  paths: Record<string, { source: CatalogObject; served: CatalogObject | null; public: boolean }>;
  variants?: Record<string, Record<string, CatalogObject>>;
};

export function versionCatalog(
  rt: Runtime,
  spaceId: string,
  versionId: string,
): VersionCatalog | null {
  const metadata = versionMetadata(rt, spaceId, versionId);
  return (metadata?.catalog as VersionCatalog | undefined) ?? null;
}

export function journalRecords(rt: Runtime): Array<Record<string, unknown>> {
  const file = storagePath(rt, "runtime", "journal.jsonl");
  if (!existsSync(file)) return [];
  return readFileSync(file, "utf8")
    .split("\n")
    .filter((line) => line.trim() !== "")
    .map((line) => JSON.parse(line) as Record<string, unknown>);
}

export function enableSpaceMailEndpoint(rt: { baseUrl: string; storageRoot: string }): void {
  const configPath = path.join(rt.storageRoot, "config.php");
  const existing = existsSync(configPath)
    ? readFileSync(configPath, "utf8")
    : "<?php\nreturn [\n];\n";
  writeFileSync(
    configPath,
    existing.replace(
      "return [",
      `return [\n    'SPACEFAST_SERVICE_EMAIL_URL' => '${rt.baseUrl}/__spacefast/mail.php',`,
    ),
  );
}

/**
 * Hold real cross-process OS `flock` locks on `count` slot files
 * (`slot-0.lock` .. `slot-(count-1).lock`) inside `slotDir`.
 */
export async function holdAdmissionSlots(
  slotDir: string,
  count: number,
): Promise<{ release: (signal?: NodeJS.Signals) => Promise<void> }> {
  const script = `
    $dir = $argv[1];
    $count = (int) $argv[2];
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
      fwrite(STDERR, "mkdir failed\\n");
      exit(1);
    }
    $handles = [];
    for ($i = 0; $i < $count; $i++) {
      $fp = fopen($dir . '/slot-' . $i . '.lock', 'c+');
      if (!is_resource($fp) || !flock($fp, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "lock failed for slot $i\\n");
        exit(1);
      }
      $handles[] = $fp;
    }
    fwrite(STDOUT, "ready\\n");
    fflush(STDOUT);
    fgets(STDIN);
  `;
  const child = spawn(PHP_BINARY, ["-r", script, slotDir, String(count)], {
    stdio: ["pipe", "pipe", "pipe"],
  });
  let stderr = "";
  child.stderr.setEncoding("utf8");
  child.stderr.on("data", (chunk: string) => {
    stderr += chunk;
  });

  await new Promise<void>((resolve, reject) => {
    let stdout = "";
    const onData = (chunk: string) => {
      stdout += chunk;
      if (stdout.includes("ready\n")) {
        cleanup();
        resolve();
      }
    };
    const onExit = (code: number | null, signal: NodeJS.Signals | null) => {
      cleanup();
      reject(
        new Error(
          `slot holder exited before ready (code=${String(code)} signal=${String(signal)}): ${stderr}`,
        ),
      );
    };
    const onError = (error: Error) => {
      cleanup();
      reject(error);
    };
    const cleanup = () => {
      child.stdout.off("data", onData);
      child.off("exit", onExit);
      child.off("error", onError);
    };
    child.stdout.setEncoding("utf8");
    child.stdout.on("data", onData);
    child.once("exit", onExit);
    child.once("error", onError);
  });

  let released = false;
  return {
    async release(signal?: NodeJS.Signals) {
      if (released) return;
      released = true;
      if (child.exitCode !== null || child.signalCode !== null) return;
      const exited = once(child, "exit");
      if (signal) {
        child.kill(signal);
      } else {
        child.stdin.end();
      }
      await exited;
    },
  };
}
