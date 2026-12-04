// The routing table under /__spacefast/ is generated from the engine manifest
// (scripts/check-runtime-entrypoints.mjs). This suite is the behavioral half of
// that contract: every path the generator routes must really execute its own
// script on the wp.cloud request path — custom-redirects.php returning so the
// web server serves the file — and every path must have a probe, so the codegen
// can never outrun the coverage.
import { afterAll, beforeAll, expect, test } from "bun:test";
import {
  copyFileSync,
  mkdtempSync,
  mkdirSync,
  readFileSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from "node:fs";
import os from "node:os";
import path from "node:path";

import { writeActiveReleasePointer } from "./active-release.ts";
import { ENTRYPOINT_PATHS, ENTRYPOINT_PROBES } from "./entrypoint-probes.ts";
import { startPhpServer, startRuntime, type PhpServer, type Runtime } from "./harness.ts";

let rt: Runtime;

// The fixture release's own loader body, which the site's thin loader hands
// every request to.
function installLoaderBody(engineRoot: string): void {
  mkdirSync(path.join(engineRoot, "loader"), { recursive: true });
  copyFileSync(
    path.resolve(import.meta.dir, "../engine/loader/request.php"),
    path.join(engineRoot, "loader/request.php"),
  );
}

beforeAll(async () => {
  rt = await startRuntime();
}, 30000);

afterAll(() => rt?.stop());

test("every manifest entrypoint carries its own behavioral probe", () => {
  expect(Object.keys(ENTRYPOINT_PROBES).toSorted()).toEqual(ENTRYPOINT_PATHS);
});

test("wp.cloud config is decryptable before a clean route enters the runtime", () => {
  const root = mkdtempSync(path.join(os.tmpdir(), "spacefast-wpcloud-config-"));
  try {
    const engineRoot = path.join(root, ".stattic/releases/test/engine");
    installLoaderBody(engineRoot);
    mkdirSync(path.join(engineRoot, "shared"), { recursive: true });
    mkdirSync(path.join(engineRoot, "entrypoints"), { recursive: true });
    // The gate reads the real context.php: it needs the generated entrypoint
    // table and _stattic_request_uri_path() from it, so the fixture defers to
    // the engine's own copy rather than restating either.
    writeFileSync(
      path.join(engineRoot, "shared/context.php"),
      `<?php require_once ${JSON.stringify(path.resolve(import.meta.dir, "../engine/shared/context.php"))};`,
    );
    writeFileSync(
      path.join(engineRoot, "init.php"),
      '<?php echo json_encode(["dbPassword" => defined("DB_PASSWORD") ? DB_PASSWORD : null]);',
    );
    mkdirSync(path.join(root, ".stattic"), { recursive: true });
    writeFileSync(path.join(root, ".stattic/publication.lock"), "");
    writeActiveReleasePointer(path.join(root, ".stattic"), "releases/test");
    copyFileSync(
      path.resolve(import.meta.dir, "../custom-redirects.php"),
      path.join(root, "custom-redirects.php"),
    );
    const driver = path.join(root, "driver.php");
    writeFileSync(
      driver,
      [
        "<?php",
        "putenv('DB_PASSWORD=encrypted-data-key');",
        `$_SERVER['DOCUMENT_ROOT'] = ${JSON.stringify(root)};`,
        "$_SERVER['SCRIPT_FILENAME'] = '/scripts/wordpress.php';",
        "$_SERVER['REQUEST_METHOD'] = getenv('SPACEFAST_TEST_METHOD') ?: 'GET';",
        "$_SERVER['HTTP_ORIGIN'] = getenv('SPACEFAST_TEST_ORIGIN') ?: '';",
        "$_SERVER['HTTP_AUTHORIZATION'] = getenv('SPACEFAST_TEST_AUTHORIZATION') ?: '';",
        "$_SERVER['HTTP_SEC_FETCH_SITE'] = getenv('SPACEFAST_TEST_FETCH_SITE') ?: '';",
        "$_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = getenv('SPACEFAST_TEST_OVERRIDE') ?: $_SERVER['REQUEST_METHOD'];",
        "$_SERVER['REQUEST_URI'] = '/api/echo';",
        "$_SERVER['HTTP_HOST'] = 'example.test';",
        `require ${JSON.stringify(path.join(root, "custom-redirects.php"))};`,
      ].join("\n"),
    );

    const result = Bun.spawnSync({
      cmd: ["php", "-d", "auto_prepend_file=", driver],
      stdout: "pipe",
      stderr: "pipe",
    });
    expect(result.exitCode, result.stderr.toString()).toBe(0);
    expect(JSON.parse(result.stdout.toString())).toEqual({ dbPassword: "encrypted-data-key" });
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

// The /wp-admin + /wp-json lane, end to end through the real gate: the real
// custom-redirects.php classification, the real shared/content-admin.php
// predicate, hold check, session verification and WordPress-context helper.
// Only the storage primitives and the route lookup are fixtures.
test("the content admin gate refuses a platform hold before it honors a session", () => {
  // realpathSync: macOS tmpdirs live behind the /var -> /private/var symlink,
  // and the gate hands the resolved private root to WordPress.
  const root = realpathSync(mkdtempSync(path.join(os.tmpdir(), "spacefast-content-admin-gate-")));
  try {
    const sharedRoot = path.join(root, ".stattic/releases/test/engine/shared");
    installLoaderBody(path.dirname(sharedRoot));
    mkdirSync(sharedRoot, { recursive: true });
    writeFileSync(
      path.join(sharedRoot, "bootstrap-config.php"),
      `<?php
class Atomic_Persistent_Data implements IteratorAggregate {
  public function getIterator(): Traversable {
    return new ArrayIterator([
      'SPACEFAST_RUNTIME_JWKS_B64' => DB_PASSWORD,
      'SPACEFAST_DASHBOARD_ORIGIN' => 'https://box-default.sf.localhost',
    ]);
  }
}
require ${JSON.stringify(path.resolve(import.meta.dir, "../engine/shared/bootstrap-config.php"))};
`,
    );
    writeFileSync(
      path.join(sharedRoot, "context.php"),
      `<?php
function _stattic_dashboard_origin(): string {
  return defined('SPACEFAST_DASHBOARD_ORIGIN') ? SPACEFAST_DASHBOARD_ORIGIN : '';
}
function _stattic_request_scheme(): string { return 'https'; }
function _stattic_platform_bearer_token_from_request(): ?string { return null; }
// The visitor lane's dispatch key; these fixtures claim no deployment path.
function _stattic_request_uri_path(string $uri): string { return explode('?', $uri, 2)[0]; }
function _stattic_canonical_request_path(string $path): ?string { return $path; }
function _stattic_normalize_hostname(string $host): string { return strtolower($host); }
function _stattic_normalize_host_authority(string $host): string { return strtolower($host); }
function _stattic_base64url_encode(string $value): string {
  return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}
function _stattic_problem_response(int $status, string $code, string $message): never {
  echo json_encode(['refused' => [$status, $code]]);
  exit(0);
}
function _stattic_id_valid(string $value): bool {
  return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $value) === 1;
}
function _stattic_absolute_url_origin(string $value): ?string {
  $parts = parse_url($value);
  if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) return null;
  return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
}
`,
    );
    writeFileSync(
      path.join(sharedRoot, "cache-policy.php"),
      "<?php function _stattic_cache_policy(array $lane = []): array { return ['cache_control' => 'private, no-store']; }",
    );
    writeFileSync(
      path.join(sharedRoot, "storage.php"),
      `<?php
function _stattic_lazy_minted_secret(string $root, string $name, int $bytes): ?string {
  return str_repeat('ab', $bytes);
}
function _sf_pointer_read(string $key, string $path): array {
  return ['kind' => 'present', 'value' => ['space_id' => 'spc_test', 'access_generation' => 7]];
}
// spc_test is a managed-WordPress Space: it carries a content-model release, so
// the REST door hands off to WordPress rather than 404-ing a static Space.
function _stattic_private_tree_read_pointer(string $path, int $maxBytes = 256): ?string {
  return 'sha256:' . str_repeat('a', 64);
}
`,
    );
    writeFileSync(path.join(sharedRoot, "artifacts.php"), "<?php");
    // The one fact the gate consults about the host, scripted per case.
    writeFileSync(
      path.join(sharedRoot, "content-access.php"),
      `<?php
function _stattic_content_access_target(string $root, string $host): array {
  $hold = getenv('SPACEFAST_TEST_HOLD');
  return $hold === false || $hold === ''
    ? ['kind' => 'present', 'open' => true, 'space_id' => 'spc_test', 'version_id' => 'ver_1', 'serving' => []]
    : ['kind' => 'absent', 'hold' => $hold];
}
`,
    );
    for (const file of ["space-roles.generated.php", "space-roles.php", "content-admin.php"]) {
      copyFileSync(
        path.resolve(import.meta.dir, "../engine/shared", file),
        path.join(sharedRoot, file),
      );
    }
    writeFileSync(
      path.join(sharedRoot, "wordpress-rest.php"),
      `<?php require_once ${JSON.stringify(path.resolve(import.meta.dir, "../engine/shared/wordpress-rest.php"))};`,
    );
    mkdirSync(path.join(root, ".stattic"), { recursive: true });
    writeFileSync(path.join(root, ".stattic/publication.lock"), "");
    writeActiveReleasePointer(path.join(root, ".stattic"), "releases/test");
    copyFileSync(
      path.resolve(import.meta.dir, "../custom-redirects.php"),
      path.join(root, "custom-redirects.php"),
    );
    // WordPress's front controller, reporting the context the gate handed it.
    // Same keys as the driver's own echo below, so a REST row and an admin row
    // are compared on the same terms and only `served_by` tells them apart.
    writeFileSync(
      path.join(root, "wp-blog-header.php"),
      [
        "<?php",
        "echo json_encode([",
        "  'user_id' => $GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID'] ?? null,",
        "  'space_id' => $GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] ?? null,",
        "  'private_root' => $GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] ?? null,",
        "  'frame_origin' => $GLOBALS['SPACEFAST_CONTENT_ADMIN_FRAME_ORIGIN'] ?? null,",
        "  'public_origin' => $GLOBALS['SPACEFAST_CONTENT_PUBLIC_ORIGIN'] ?? null,",
        "  'file_edit_locked' => defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT,",
        "  'trust_anchor' => defined('SPACEFAST_RUNTIME_JWKS_B64') ? SPACEFAST_RUNTIME_JWKS_B64 : null,",
        "  'served_by' => 'wordpress',",
        "]);",
        "",
      ].join("\n"),
    );
    // On a managed box WordPress core lives under `__wp__/` and only wp-load.php
    // is linked into the install root; the REST lane resolves the front
    // controller beside that link's target, so the gate needs wp-load.php to
    // exist to hand /wp-json off to WordPress at all.
    writeFileSync(path.join(root, "wp-load.php"), "<?php");
    const driver = path.join(root, "driver.php");
    writeFileSync(
      driver,
      [
        "<?php",
        "putenv('DB_PASSWORD=encrypted-data-key');",
        "function _stattic_content_deployment_claims_path(string $root, string $host, string $path, string $method): bool { return false; }",
        // Mint the session with the same code the launch entry uses, carrying a
        // launch origin the box env deliberately does not match.
        `require ${JSON.stringify(path.join(sharedRoot, "context.php"))};`,
        `require ${JSON.stringify(path.join(sharedRoot, "storage.php"))};`,
        `require ${JSON.stringify(path.join(sharedRoot, "content-admin.php"))};`,
        `$session = _stattic_content_admin_mint_session(${JSON.stringify(path.join(root, ".stattic/storage"))}, 'space.example', 57, ['kind' => 'user', 'issuer' => 'spacefast', 'subject' => 'sub_entrypoints_test'], ['space_id' => 'spc_test', 'access_generation' => 7], 'editor', 'https://launch.sf.localhost', ['surface' => 'wordpress'], 'https://public.example');`,
        `$_SERVER['DOCUMENT_ROOT'] = ${JSON.stringify(root)};`,
        `$_SERVER['SCRIPT_FILENAME'] = ${JSON.stringify(root)} . '/' . (getenv('SPACEFAST_TEST_SCRIPT') ?: 'wp-admin/edit.php');`,
        "$_SERVER['REQUEST_METHOD'] = getenv('SPACEFAST_TEST_METHOD') ?: 'GET';",
        "$_SERVER['HTTP_ORIGIN'] = getenv('SPACEFAST_TEST_ORIGIN') ?: '';",
        "$_SERVER['HTTP_AUTHORIZATION'] = getenv('SPACEFAST_TEST_AUTHORIZATION') ?: '';",
        "$_SERVER['HTTP_SEC_FETCH_SITE'] = getenv('SPACEFAST_TEST_FETCH_SITE') ?: '';",
        "$_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = getenv('SPACEFAST_TEST_OVERRIDE') ?: $_SERVER['REQUEST_METHOD'];",
        "$_SERVER['REQUEST_URI'] = getenv('SPACEFAST_TEST_URI') ?: '/wp-admin/edit.php';",
        "$_SERVER['HTTP_HOST'] = 'space.example';",
        "$queryMethod = getenv('SPACEFAST_TEST_QUERY_METHOD');",
        "if (is_string($queryMethod) && $queryMethod !== '') $_GET['_method'] = $queryMethod;",
        "$restRoute = getenv('SPACEFAST_TEST_REST_ROUTE');",
        "if (is_string($restRoute) && $restRoute !== '') { $_GET['rest_route'] = $restRoute; }",
        "$_COOKIE[_stattic_content_admin_cookie_name()] = getenv('SPACEFAST_TEST_NO_COOKIE') ? '' : $session['token'];",
        `require ${JSON.stringify(path.join(root, "custom-redirects.php"))};`,
        "if (isset($GLOBALS['SPACEFAST_RUNTIME_DEFERRED_REST_FRONT_CONTROLLER'])) require __DIR__ . '/index.php';",
        "define('WP_AUTO_UPDATE_CORE', false);",
        "echo json_encode([",
        "  'user_id' => $GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID'] ?? null,",
        "  'space_id' => $GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] ?? null,",
        "  'private_root' => $GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] ?? null,",
        "  'frame_origin' => $GLOBALS['SPACEFAST_CONTENT_ADMIN_FRAME_ORIGIN'] ?? null,",
        "  'public_origin' => $GLOBALS['SPACEFAST_CONTENT_PUBLIC_ORIGIN'] ?? null,",
        "  'file_edit_locked' => defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT,",
        "  'trust_anchor' => defined('SPACEFAST_RUNTIME_JWKS_B64') ? SPACEFAST_RUNTIME_JWKS_B64 : null,",
        "]);",
      ].join("\n"),
    );

    const run = (env: Record<string, string>) => {
      const result = Bun.spawnSync({
        cmd: ["php", "-d", "auto_prepend_file=", driver],
        stdout: "pipe",
        stderr: "pipe",
        env: { ...process.env, ...env },
      });
      expect(result.exitCode, result.stderr.toString()).toBe(0);
      expect(result.stderr.toString()).toBe("");
      return JSON.parse(result.stdout.toString());
    };

    // The frame policy comes from the origin the launch carried, not the
    // box-wide dashboard default.
    const admitted = {
      user_id: 57,
      space_id: "spc_test",
      private_root: path.join(root, ".stattic/storage"),
      frame_origin: "https://launch.sf.localhost",
      public_origin: "https://public.example",
      file_edit_locked: true,
      trust_anchor: "encrypted-data-key",
    };
    // The admin screens are real WordPress scripts: the gate establishes the
    // context and returns, and PHP runs them next.
    expect(run({})).toEqual(admitted);
    // The REST API the admin screens save through — in both spellings — cannot
    // be reached by returning: this engine installs its own index.php over the
    // one WordPress routes /wp-json through, so the gate has to name WordPress's
    // front controller itself. Reaching it, carrying the same context, is the
    // assertion.
    const handedOff = { ...admitted, served_by: "wordpress" };
    expect(
      run({ SPACEFAST_TEST_URI: "/wp-json/wp/v2/types", SPACEFAST_TEST_SCRIPT: "index.php" }),
    ).toEqual(handedOff);
    expect(
      run({
        SPACEFAST_TEST_URI: "/?rest_route=/wp/v2/types",
        SPACEFAST_TEST_SCRIPT: "index.php",
        SPACEFAST_TEST_REST_ROUTE: "/wp/v2/types",
      }),
    ).toEqual(handedOff);
    // A valid host-bound editor session never reaches WordPress from a sibling.
    for (const spelling of [
      { SPACEFAST_TEST_URI: "/wp-json/wp/v2/types" },
      {
        SPACEFAST_TEST_URI: "/?rest_route=/wp/v2/types",
        SPACEFAST_TEST_REST_ROUTE: "/wp/v2/types",
      },
    ]) {
      const request = { ...spelling, SPACEFAST_TEST_SCRIPT: "index.php" };
      expect(
        run({
          ...request,
          SPACEFAST_TEST_METHOD: "POST",
          SPACEFAST_TEST_ORIGIN: "https://evil.space.example",
        }),
      ).toEqual({ refused: [403, "rest_origin_denied"] });
      expect(
        run({
          ...request,
          SPACEFAST_TEST_ORIGIN: "https://evil.space.example",
          SPACEFAST_TEST_FETCH_SITE: "same-site",
          SPACEFAST_TEST_AUTHORIZATION: "Bearer junk",
        }),
      ).toEqual({ refused: [403, "rest_origin_denied"] });
      expect(run({ ...request, SPACEFAST_TEST_FETCH_SITE: "same-site" })).toEqual({
        refused: [403, "rest_origin_denied"],
      });
      expect(run({ ...request, SPACEFAST_TEST_FETCH_SITE: "cross-site" })).toEqual({
        refused: [403, "rest_origin_denied"],
      });
      expect(run({ ...request, SPACEFAST_TEST_OVERRIDE: "DELETE" })).toEqual({
        refused: [403, "rest_origin_denied"],
      });
      expect(
        run({ ...request, SPACEFAST_TEST_QUERY_METHOD: "POST", SPACEFAST_TEST_OVERRIDE: "GET" }),
      ).toEqual({
        refused: [403, "rest_origin_denied"],
      });
      expect(
        run({ ...request, SPACEFAST_TEST_QUERY_METHOD: "GET", SPACEFAST_TEST_OVERRIDE: "POST" }),
      ).toEqual({
        refused: [403, "rest_origin_denied"],
      });
      expect(
        run({
          ...request,
          SPACEFAST_TEST_METHOD: "POST",
          SPACEFAST_TEST_ORIGIN: "https://space.example",
          SPACEFAST_TEST_FETCH_SITE: "same-origin",
        }),
      ).toEqual(handedOff);
    }
    // The docroot gate can outlive the selected engine after rollback.
    rmSync(path.join(sharedRoot, "wordpress-rest.php"));
    expect(
      run({ SPACEFAST_TEST_URI: "/wp-json/wp/v2/types", SPACEFAST_TEST_SCRIPT: "index.php" }),
    ).toEqual(handedOff);
    // An older helper file may exist without the individual newer exports.
    writeFileSync(path.join(sharedRoot, "wordpress-rest.php"), "<?php\n");
    expect(
      run({ SPACEFAST_TEST_URI: "/wp-json/wp/v2/types", SPACEFAST_TEST_SCRIPT: "index.php" }),
    ).toEqual(handedOff);
    // The docroot survives engine rollback. A missing response module and an
    // older module without isolation helpers must both serve, on each pass.
    const indexPath = path.join(root, "index.php");
    copyFileSync(path.join(root, "custom-redirects.php"), indexPath);
    const restRequest = {
      SPACEFAST_TEST_URI: "/wp-json/wp/v2/types",
      SPACEFAST_TEST_SCRIPT: "index.php",
    };
    expect(run(restRequest)).toEqual(handedOff);
    writeFileSync(
      path.join(sharedRoot, "response.php"),
      "<?php // Previous engine, no isolation helpers.\n",
    );
    expect(run({})).toEqual(admitted);
    expect(run(restRequest)).toEqual(handedOff);
    rmSync(indexPath);
    expect(run(restRequest)).toEqual(handedOff);
    // A platform hold outranks a live session: the host answers the platform's
    // page to every visitor, so it must not stay editable for a session TTL.
    expect(run({ SPACEFAST_TEST_HOLD: "tombstone" })).toEqual({
      refused: [404, "content_admin_space_not_found"],
    });
    expect(run({ SPACEFAST_TEST_HOLD: "platform_error" })).toEqual({
      refused: [503, "content_admin_space_unavailable"],
    });
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

test("runtime config and dashboard origin recover after the provider class loads", () => {
  const script = String.raw`
require $argv[1];
require $argv[2];
$before = _stattic_dashboard_origin();
class Atomic_Persistent_Data implements IteratorAggregate {
  public function getIterator(): Traversable {
    return new ArrayIterator(['SPACEFAST_DASHBOARD_ORIGIN' => 'https://my.sf.localhost']);
  }
}
_stattic_runtime_bootstrap_config();
echo json_encode([
  'before' => $before,
  'after' => _stattic_dashboard_origin(),
]);
`;
  const result = Bun.spawnSync({
    cmd: [
      "php",
      "-r",
      script,
      path.resolve(import.meta.dir, "../engine/shared/bootstrap-config.php"),
      path.resolve(import.meta.dir, "../engine/shared/context.php"),
    ],
    stdout: "pipe",
    stderr: "pipe",
  });

  expect(result.exitCode, result.stderr.toString()).toBe(0);
  expect(JSON.parse(result.stdout.toString())).toEqual({
    before: "",
    after: "https://my.sf.localhost",
  });
});

test("a CLI process with no request passes through custom-redirects unserved", () => {
  // The purge worker (and wp-cli) load WordPress from the CLI, which includes
  // custom-redirects.php. Classifying that process as a visitor request for '/'
  // serves the space and exits the tool mid-run — the bug that left engine
  // purge records queued forever. The contract: no REQUEST_METHOD, no serving.
  const root = mkdtempSync(path.join(os.tmpdir(), "spacefast-cli-guard-"));
  try {
    const engineRoot = path.join(root, ".stattic/releases/test/engine");
    installLoaderBody(engineRoot);
    mkdirSync(path.join(engineRoot, "shared"), { recursive: true });
    mkdirSync(path.join(engineRoot, "entrypoints"), { recursive: true });
    writeFileSync(
      path.join(engineRoot, "shared/context.php"),
      `<?php require_once ${JSON.stringify(path.resolve(import.meta.dir, "../engine/shared/context.php"))};`,
    );
    writeFileSync(path.join(engineRoot, "init.php"), '<?php echo "SERVED"; exit(0);');
    mkdirSync(path.join(root, ".stattic"), { recursive: true });
    writeActiveReleasePointer(path.join(root, ".stattic"), "releases/test");
    copyFileSync(
      path.resolve(import.meta.dir, "../custom-redirects.php"),
      path.join(root, "custom-redirects.php"),
    );
    const driver = path.join(root, "driver.php");
    writeFileSync(
      driver,
      [
        "<?php",
        `require ${JSON.stringify(path.join(root, "custom-redirects.php"))};`,
        "echo 'CLI_TOOL_RAN';",
      ].join("\n"),
    );

    const result = Bun.spawnSync({
      cmd: ["php", "-d", "auto_prepend_file=", driver],
      stdout: "pipe",
      stderr: "pipe",
    });
    expect(result.exitCode, result.stderr.toString()).toBe(0);
    expect(result.stdout.toString()).toBe("CLI_TOOL_RAN");
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

test("managed HTTP upgrades before release lookup, access decisions or cookies", async () => {
  const root = mkdtempSync(path.join(os.tmpdir(), "spacefast-https-gate-"));
  let server: PhpServer | undefined;
  try {
    copyFileSync(
      path.resolve(import.meta.dir, "../custom-redirects.php"),
      path.join(root, "custom-redirects.php"),
    );
    const driver = path.join(root, "driver.php");
    writeFileSync(
      driver,
      `<?php
$request = json_decode(file_get_contents('php://input'), true);
if (!is_array($request)) { echo 'ready'; return; }
// Native server values are fixture inputs, not forwarding headers. The live
// provider contract separately proves who owns HTTPS at that boundary.
$_SERVER = array_merge($_SERVER, $request);
require __DIR__ . '/custom-redirects.php';
setcookie('gate_passed', '1');
echo 'PASSED';
`,
    );
    server = await startPhpServer({ args: [], router: driver, cwd: root, env: process.env });
    const baseUrl = server.baseUrl;
    const request = (values: Record<string, string>) =>
      fetch(baseUrl, {
        method: "POST",
        body: JSON.stringify({ REQUEST_METHOD: "GET", HTTPS: "off", ...values }),
        redirect: "manual",
      });

    // No install root exists yet: even a broken/updating engine must upgrade.
    const upgrades = [
      { host: "space.fast", target: "/?campaign=a%2Fb&empty=", method: "GET" },
      {
        host: "Demo.Space.Fast.:80",
        target: "/docs/a%2Fb?q=%0D%0A&next=//other.test",
        method: "HEAD",
      },
      { host: "nested.demo.space.fast", target: "/wp-admin/edit.php", method: "GET" },
      { host: "view.fast", target: "/", method: "GET" },
      { host: "demo.view.fast", target: "/__spacefast/upload.php?route=/files", method: "PUT" },
      { host: "demo.space.fast", target: "/wp-login.php", method: "POST" },
      { host: "demo.space.fast", target: "/__spacefast/content-media/image.jpg", method: "GET" },
      { host: "demo.space.fast", target: "/xmlrpc.php", method: "POST" },
      { host: "demo.space.fast", target: "/__spacefast/health.php", method: "GET" },
    ];
    for (const { host, target, method } of upgrades) {
      const response = await request({
        HTTP_HOST: host,
        REQUEST_URI: target,
        REQUEST_METHOD: method,
        HTTP_X_FORWARDED_PROTO: "https",
        HTTP_FORWARDED: "proto=https",
        HTTP_HTTPS: "on",
      });
      expect(response.status, `${host}${target}`).toBe(308);
      expect(response.headers.get("location")).toBe(
        `https://${host.toLowerCase().replace(/\.:80$/, "")}${target}`,
      );
      expect(response.headers.get("cache-control")).toBe("private, no-store");
      expect(response.headers.get("set-cookie")).toBeNull();
      expect(await response.text()).toBe("");
    }
    for (const values of [
      { HTTP_HOST: "user@demo.space.fast", REQUEST_URI: "/" },
      { HTTP_HOST: `${"a".repeat(64)}.space.fast`, REQUEST_URI: "/" },
      { HTTP_HOST: "demo.space.fast:65536", REQUEST_URI: "/" },
      { HTTP_HOST: "demo.space.fast", REQUEST_URI: "https://other.test/" },
      { HTTP_HOST: "demo.space.fast", REQUEST_URI: "/\r\nSet-Cookie: injected=1" },
      { HTTP_HOST: "demo.space.fast", REQUEST_URI: "/\\other.test/" },
      { HTTP_HOST: "demo.space.fast", REQUEST_URI: "/path#fragment" },
    ]) {
      const response = await request(values);
      expect(response.status).toBe(400);
      expect(response.headers.get("location")).toBeNull();
      expect(response.headers.get("set-cookie")).toBeNull();
      expect(response.headers.get("cache-control")).toBe("private, no-store");
    }

    const engineRoot = path.join(root, ".stattic/releases/test/engine");
    installLoaderBody(engineRoot);
    mkdirSync(engineRoot, { recursive: true });
    writeFileSync(path.join(root, ".stattic/publication.lock"), "");
    writeActiveReleasePointer(path.join(root, ".stattic"), "releases/test");
    // A canonical entrypoint returns to its script after classification.
    for (const values of [
      { HTTP_HOST: "demo.space.fast", HTTPS: "on", HTTP_X_FORWARDED_PROTO: "http" },
      { HTTP_HOST: "customer.example" },
      { HTTP_HOST: "demo.space.fast.other.test" },
      { HTTP_HOST: "notspace.fast" },
      { HTTP_HOST: "localhost:8080" },
      { HTTP_HOST: "[::1]:8080" },
      { HTTP_HOST: "demo.preview.space" },
    ]) {
      const response = await request({ REQUEST_URI: "/__spacefast/api.php", ...values });
      expect(response.status).toBe(200);
      expect(response.headers.get("location")).toBeNull();
      expect(response.headers.get("set-cookie")).toBe("gate_passed=1");
      expect(await response.text()).toBe("PASSED");
    }
  } finally {
    server?.stop();
    rmSync(root, { recursive: true, force: true });
  }
});

test("custom-redirects passes a nonce-bound FPM readiness probe through the private namespace", async () => {
  const nonce = "a".repeat(32);
  const publicPath = `/__spacefast/php-fpm-readiness-${nonce}.php`;
  const probePath = path.join(rt.root, publicPath);
  mkdirSync(path.dirname(probePath), { recursive: true });
  copyFileSync(path.resolve(import.meta.dir, "../php-fpm-readiness.php"), probePath);

  const response = await fetch(`${rt.baseUrl}${publicPath}?nonce=${nonce}`);

  expect(response.status).toBe(200);
  expect(response.headers.get("content-type")).toContain("application/json");
  expect(await response.json()).toEqual({
    nonce,
    php_version: expect.any(String),
    php_version_id: expect.any(Number),
    php_sapi: expect.any(String),
  });
});

test("the provider gate refuses unmanaged WordPress entrypoints before WordPress runs", async () => {
  for (const pathname of [
    "/wp-login.php/continue",
    "/xmlrpc.php",
    "/wp-comments-post.php",
    "/wp-content/plugins/example/direct.php",
  ]) {
    const response = await fetch(`${rt.baseUrl}${pathname}`);
    expect(response.status, pathname).toBe(404);
    expect(response.headers.get("cache-control"), pathname).toBe("private, no-store");
    expect(await response.text(), pathname).toBe("Not Found");
  }
});

test("the provider gate refuses SpacePress private upload directories before WordPress runs", async () => {
  for (const pathname of [
    "/wp-content/uploads/sp-priv",
    "/wp-content/uploads/sp-priv/secret.pdf",
    "/wp-content/uploads/spacepress-private/app/bucket/probe-1234.txt",
    "/wp-content/uploads/typedpress-private/legacy.pdf",
    "/wp-content/uploads/foo/../sp-priv/secret.pdf",
    "/wp-content/uploads/%73p-priv/secret.pdf",
    "/WP-CONTENT/uploads/SP-PRIV/secret.pdf",
  ]) {
    const response = await fetch(`${rt.baseUrl}${pathname}`);
    expect(response.status, pathname).toBe(403);
    expect(response.headers.get("cache-control"), pathname).toBe("private, no-store");
    expect(await response.text(), pathname).toBe("Forbidden");
  }

  for (const allowedPath of [
    "/wp-content/uploads/2026/photo.png",
    "/wp-content/uploads/sp-priv-other/photo.png",
  ]) {
    const response = await fetch(`${rt.baseUrl}${allowedPath}`);
    expect(response.status, allowedPath).not.toBe(403);
  }
});

test("the loader restores full PHP error logging without leaking diagnostics to stdout", () => {
  const root = mkdtempSync(path.join(os.tmpdir(), "spacefast-error-reporting-"));
  try {
    const errorLog = path.join(root, "php-error.log");
    const missingPath = path.join(root, "warning-probe-missing.txt");
    const driver = path.join(root, "driver.php");
    writeFileSync(
      driver,
      [
        "<?php",
        `require ${JSON.stringify(path.resolve(import.meta.dir, "../custom-redirects.php"))};`,
        `file_get_contents(${JSON.stringify(missingPath)});`,
        "echo json_encode([",
        "    'all' => error_reporting() === E_ALL,",
        "    'logging' => filter_var(ini_get('log_errors'), FILTER_VALIDATE_BOOL),",
        "    'displaying' => filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOL),",
        "]);",
      ].join("\n"),
    );

    const result = Bun.spawnSync({
      cmd: [
        "php",
        "-d",
        "auto_prepend_file=",
        "-d",
        "error_reporting=0",
        "-d",
        "log_errors=0",
        "-d",
        "display_errors=1",
        "-d",
        `error_log=${errorLog}`,
        driver,
      ],
      stdout: "pipe",
      stderr: "pipe",
    });

    expect(result.exitCode, result.stderr.toString()).toBe(0);
    expect(JSON.parse(result.stdout.toString())).toEqual({
      all: true,
      logging: true,
      displaying: false,
    });
    expect(result.stderr.toString()).toBe("");
    expect(readFileSync(errorLog, "utf8")).toContain(missingPath);
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

for (const entrypointPath of ENTRYPOINT_PATHS) {
  test(`${entrypointPath} runs its own script through the custom-redirects gate`, async () => {
    const probe = ENTRYPOINT_PROBES[entrypointPath];
    if (probe === undefined) throw new Error(`no probe declared for ${entrypointPath}`);
    await probe.verify(await probe.request(rt));
  });
}

test("pass 2 keeps pass 1's publication.lock handle and pinned engine without re-acquiring", () => {
  const root = realpathSync(mkdtempSync(path.join(os.tmpdir(), "spacefast-pass2-lock-")));
  try {
    const engineRoot = path.join(root, ".stattic/releases/test/engine");
    installLoaderBody(engineRoot);
    mkdirSync(path.join(engineRoot, "shared"), { recursive: true });
    mkdirSync(path.join(engineRoot, "entrypoints"), { recursive: true });
    writeFileSync(path.join(engineRoot, "shared/context.php"), "<?php\n");
    writeFileSync(
      path.join(engineRoot, "entrypoints/health.php"),
      '<?php echo json_encode(["lockId" => get_resource_id($GLOBALS["SPACEFAST_RUNTIME_PUBLICATION_LOCK"]), "engine" => $GLOBALS["SPACEFAST_RUNTIME_ACTIVE_RELEASE_ROOT"]]);',
    );
    mkdirSync(path.join(root, ".stattic"), { recursive: true });
    writeFileSync(path.join(root, ".stattic/publication.lock"), "");
    writeActiveReleasePointer(path.join(root, ".stattic"), "releases/test");
    copyFileSync(
      path.resolve(import.meta.dir, "../custom-redirects.php"),
      path.join(root, "custom-redirects.php"),
    );
    mkdirSync(path.join(root, "__spacefast"), { recursive: true });
    copyFileSync(
      path.resolve(import.meta.dir, "../custom-redirects.php"),
      path.join(root, "__spacefast/health.php"),
    );
    const driver = path.join(root, "driver.php");
    writeFileSync(
      driver,
      [
        "<?php",
        `$_SERVER['DOCUMENT_ROOT'] = ${JSON.stringify(root)};`,
        "$_SERVER['REQUEST_METHOD'] = 'GET';",
        "$_SERVER['REQUEST_URI'] = '/__spacefast/health.php';",
        "$_SERVER['HTTP_HOST'] = 'example.test';",
        // Pass 1: auto_prepend acquires publication.lock and pins the engine.
        `require ${JSON.stringify(path.join(root, "custom-redirects.php"))};`,
        "$pass1LockId = get_resource_id($GLOBALS['SPACEFAST_RUNTIME_PUBLICATION_LOCK']);",
        "$pass1Engine = $GLOBALS['SPACEFAST_RUNTIME_ACTIVE_RELEASE_ROOT'];",
        // Simulate an install transaction appearing between pass 1 and pass 2:
        // pass 2 must keep pass 1's lock and engine without re-opening or 503-ing.
        `file_put_contents(${JSON.stringify(path.join(root, ".stattic/install-transaction.json"))}, json_encode(['phase' => 'publishing']));`,
        // Pass 2: the entrypoint script runs.
        "ob_start();",
        `require ${JSON.stringify(path.join(root, "__spacefast/health.php"))};`,
        "$pass2 = json_decode((string) ob_get_clean(), true);",
        "echo json_encode(['sameLock' => $pass1LockId === $pass2['lockId'], 'sameEngine' => $pass1Engine === $pass2['engine']]);",
      ].join("\n"),
    );

    const result = Bun.spawnSync({
      cmd: ["php", "-d", "auto_prepend_file=", driver],
      stdout: "pipe",
      stderr: "pipe",
    });
    expect(result.exitCode, result.stderr.toString()).toBe(0);
    expect(JSON.parse(result.stdout.toString())).toEqual({
      sameLock: true,
      sameEngine: true,
    });
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});

test("request.php computes _stattic_content_access_target once per request and denies fenced hosts with 403", () => {
  const root = realpathSync(mkdtempSync(path.join(os.tmpdir(), "spacefast-access-once-")));
  try {
    const engineRoot = path.join(root, ".stattic/releases/test/engine");
    const sharedRoot = path.join(engineRoot, "shared");
    const runtimeRoot = path.join(engineRoot, "runtime");
    installLoaderBody(engineRoot);
    mkdirSync(sharedRoot, { recursive: true });
    mkdirSync(runtimeRoot, { recursive: true });
    writeFileSync(path.join(sharedRoot, "bootstrap-config.php"), "<?php\n");
    writeFileSync(path.join(sharedRoot, "cache-policy.php"), "<?php\n");
    writeFileSync(path.join(sharedRoot, "artifacts.php"), "<?php\n");
    writeFileSync(
      path.join(sharedRoot, "context.php"),
      `<?php
function _stattic_platform_bearer_token_from_request(): ?string { return null; }
function _stattic_normalize_host_authority(string $host): string { return strtolower($host); }
// The visitor lane's dispatch key; these fixtures claim no deployment path.
function _stattic_request_uri_path(string $uri): string { return explode('?', $uri, 2)[0]; }
function _stattic_canonical_request_path(string $path): ?string { return $path; }
function _stattic_problem_response(int $status, string $code, string $message): never {
  echo json_encode(['status' => $status, 'code' => $code, 'calls' => $GLOBALS['TEST_TARGET_CALLS'] ?? 0]);
  exit(0);
}
`,
    );
    writeFileSync(
      path.join(sharedRoot, "storage.php"),
      "<?php function _stattic_visitor_lane_begin(string $root): void {}\n",
    );
    writeFileSync(
      path.join(runtimeRoot, "serve.php"),
      "<?php function _sf_load_generated_config(string $root): void {}\n",
    );
    writeFileSync(path.join(runtimeRoot, "access-rules.php"), "<?php\n");
    writeFileSync(
      path.join(sharedRoot, "content-access.php"),
      `<?php
function _stattic_content_access_target(string $root, string $host): array {
  $GLOBALS['TEST_TARGET_CALLS'] = ($GLOBALS['TEST_TARGET_CALLS'] ?? 0) + 1;
  $kind = getenv('SPACEFAST_TEST_KIND') ?: 'present';
  if ($kind === 'denied') return ['kind' => 'denied'];
  return ['kind' => 'present', 'open' => true, 'space_id' => 'spc_1', 'version_id' => 'ver_1', 'serving' => ['space_id' => 'spc_1']];
}
function _stattic_content_deployment_claims_path(string $root, string $host, string $path, string $method, ?array $target = null): bool {
  return false;
}
function _stattic_content_target_is_spacepress(string $root, array $target): bool {
  return false;
}
function _stattic_content_version_model_revision(string $root, string $spaceId, string $versionId): ?string {
  return null;
}
`,
    );
    writeFileSync(
      path.join(sharedRoot, "content-admin.php"),
      `<?php
function _stattic_content_admin_request_path(string $path, array $selectors): bool { return true; }
function _stattic_content_rest_request_path(string $path, array $selectors): bool { return true; }
function _stattic_content_rest_access_path(string $path, array $selectors): string { return $path; }
function _stattic_content_rest_route_path(string $path): ?string { return $path; }
function _stattic_content_admin_platform_hold(string $root, string $host, ?array $target = null): ?string {
  $target ??= _stattic_content_access_target($root, $host);
  return $target['kind'] === 'absent' ? ($target['hold'] ?? null) : null;
}
function _stattic_content_admin_cookie_name(): string { return 'sf_admin'; }
function _stattic_content_admin_verify_session(string $root, string $token, string $host): ?array { return null; }
function _stattic_content_admin_enter_wordpress(string $root, string $spaceId, ?string $frame, array $access): void {}
function _stattic_access_wordpress_principal(array $serving, string $host, string $path, bool $spacepressApp): ?array { return null; }
`,
    );
    writeFileSync(path.join(root, "wp-load.php"), "<?php\n");
    writeFileSync(
      path.join(root, "wp-blog-header.php"),
      '<?php echo json_encode(["status" => 200, "calls" => $GLOBALS["TEST_TARGET_CALLS"] ?? 0]);',
    );
    mkdirSync(path.join(root, ".stattic"), { recursive: true });
    writeFileSync(path.join(root, ".stattic/publication.lock"), "");
    writeActiveReleasePointer(path.join(root, ".stattic"), "releases/test");
    copyFileSync(
      path.resolve(import.meta.dir, "../custom-redirects.php"),
      path.join(root, "custom-redirects.php"),
    );

    const runCase = (kind: string) => {
      const result = Bun.spawnSync({
        cmd: [
          "php",
          "-d",
          "auto_prepend_file=",
          "-r",
          `$_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/wp-json/wp/v2/posts'; $_SERVER['HTTP_HOST']='space.example'; require $argv[1];`,
          path.join(root, "custom-redirects.php"),
        ],
        env: { ...process.env, SPACEFAST_TEST_KIND: kind },
        stdout: "pipe",
        stderr: "pipe",
      });
      expect(result.exitCode, result.stderr.toString()).toBe(0);
      return JSON.parse(result.stdout.toString());
    };

    expect(runCase("present")).toEqual({ status: 200, calls: 1 });
    expect(runCase("denied")).toEqual({ status: 403, code: "access_denied", calls: 1 });
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
});
