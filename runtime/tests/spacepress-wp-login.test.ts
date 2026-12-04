// Executable runtime verification for 3-case `wp-login.php` Share identity routing:
// 1. Private Space: Share `/__spacefast/sign-in` answers before WordPress on
//    `/wp-login.php` and `/wp-admin*`.
// 2. Public Space without app accounts (`!users.enabled` and not SpacePress
//    `manifest.summary.identity: true`): `GET /wp-login.php` redirects to
//    `/__spacefast/sign-in`, logout redirects to `/__spacefast/access/logout`,
//    direct form `POST`s are refused with `405` (`wp_login_disabled`), and
//    WordPress `login_url` / `logout_url` filters point to Share.
// 3. Public Space with app accounts (`manifest.summary.identity: true` or
//    `users.enabled: true`): preserves native WordPress password/2FA login
//    form and adds a "Continue with Spacefast" option linking to
//    `/__spacefast/sign-in` (`login_form` + `sp_login_providers`).
import { afterAll, beforeAll, expect, test } from "bun:test";
import { mkdirSync, writeFileSync } from "node:fs";
import path from "node:path";

import { z } from "zod";

import { deploy, get, publicAccessConfig, type Runtime, startRuntime } from "./harness.ts";

const BUILD_HASH = "a".repeat(64);
const RUNTIME_REV = "b".repeat(64);
const APP_HASH = "c".repeat(64);

const PRIVATE_HOST = "sp-login-private.test";
const PRIVATE_SPACE = "spc_spLoginPriv01";
const PRIVATE_VERSION = "ver_spLoginPriv1";

const PUBLIC_NO_ACCOUNTS_HOST = "sp-login-no-accounts.test";
const PUBLIC_NO_ACCOUNTS_SPACE = "spc_spLoginNoAcct01";
const PUBLIC_NO_ACCOUNTS_VERSION = "ver_spLoginNoAcct1";

const PUBLIC_IDENTITY_HOST = "sp-login-identity.test";
const PUBLIC_IDENTITY_SPACE = "spc_spLoginId01";
const PUBLIC_IDENTITY_VERSION = "ver_spLoginId1";

const PUBLIC_USERS_HOST = "sp-login-users.test";
const PUBLIC_USERS_SPACE = "spc_spLoginUsers01";
const PUBLIC_USERS_VERSION = "ver_spLoginUsers1";

const probeHeaders = { "x-spacefast-test-included-files": "1" };

let rt: Runtime;

function writeSpacePressAppFixture(
  storageRoot: string,
  spaceId: string,
  versionId: string,
  options: { identity: boolean },
): void {
  const versionRoot = path.join(storageRoot, "spaces", spaceId, "versions", versionId);
  const compiled = path.join(versionRoot, ".spacepress-compiled");
  const runtimeDir = path.join(compiled, "store", "runtime", RUNTIME_REV);
  mkdirSync(runtimeDir, { recursive: true });

  writeFileSync(
    path.join(compiled, "manifest.json"),
    JSON.stringify({
      format: "spacepress.hosted.v1",
      hostContract: 2,
      build: BUILD_HASH,
      runtimeRevision: RUNTIME_REV,
      appHash: APP_HASH,
      wordpress: "6.0",
      summary: { identity: options.identity },
      pagePaths: ["/app/home"],
      routes: [],
    }),
  );
  writeFileSync(path.join(compiled, "ready.json"), JSON.stringify({ version_id: versionId }));
  writeFileSync(path.join(compiled, "variables.json"), JSON.stringify({}));
  writeFileSync(
    path.join(runtimeDir, "spacepress-loader.php"),
    `<?php
declare(strict_types=1);
namespace SpacePress\\Loader;
if (!class_exists(Loader::class, false)) {
    final class Loader {
        public static function load(string $store, string $build, array $options = []): void {}
        public static function initialize(string $store, string $build): array {
            return ['migrations' => [], 'seed' => null];
        }
    }
}
`,
  );
}

function writeWordPressStubs(docRoot: string): void {
  mkdirSync(path.join(docRoot, "wp-includes"), { recursive: true });
  mkdirSync(path.join(docRoot, "wp-admin"), { recursive: true });

  writeFileSync(
    path.join(docRoot, "wp-load.php"),
    `<?php
declare(strict_types=1);
if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
if (!defined('WPINC')) define('WPINC', 'wp-includes');
if (!defined('WP_CONTENT_DIR')) define('WP_CONTENT_DIR', __DIR__ . '/wp-content');
$GLOBALS['wp_version'] = '7.1';
$GLOBALS['table_prefix'] = 'wp_atomic_';
$GLOBALS['wpdb'] = new class {
    public string $prefix = 'wp_atomic_';
    public string $users = 'wp_atomic_users';
    public string $usermeta = 'wp_atomic_usermeta';
};
$GLOBALS['sf_test_filters'] = [];
if (!function_exists('add_filter')) {
    function add_filter(string $tag, callable|string $fn, int $priority = 10, int $args = 1): bool {
        $GLOBALS['sf_test_filters'][$tag][] = [$priority, $fn, $args];
        usort($GLOBALS['sf_test_filters'][$tag], static fn ($a, $b) => $a[0] <=> $b[0]);
        return true;
    }
    function add_action(string $tag, callable|string $fn, int $priority = 10, int $args = 1): bool {
        return add_filter($tag, $fn, $priority, $args);
    }
    function has_action(string $tag, callable|string|false $fn = false): bool|int {
        foreach ($GLOBALS['sf_test_filters'][$tag] ?? [] as [$priority, $cb]) {
            if ($fn === false || $cb === $fn) return $priority;
        }
        return false;
    }
    function remove_filter(string $tag, mixed $fn = null, int $priority = 10): bool { return true; }
    function remove_action(string $tag, mixed $fn = null, int $priority = 10): bool { return true; }
    function apply_filters(string $tag, mixed $value, mixed ...$args): mixed {
        foreach ($GLOBALS['sf_test_filters'][$tag] ?? [] as [, $fn, $accepted]) {
            if (!is_callable($fn)) continue;
            $callArgs = array_slice(array_merge([$value], $args), 0, max(1, $accepted));
            $value = $fn(...$callArgs);
        }
        return $value;
    }
    function do_action(string $tag, mixed ...$args): void {
        foreach ($GLOBALS['sf_test_filters'][$tag] ?? [] as [, $fn, $accepted]) {
            if (!is_callable($fn)) continue;
            $callArgs = array_slice($args, 0, max(0, $accepted));
            $fn(...$callArgs);
        }
    }
    function did_action(string $tag): int { return 0; }
    function wp(): void {}
    function get_option(string $name, mixed $default = false): mixed { return $default; }
    function update_option(string $name, mixed $value, mixed $autoload = null): bool { return true; }
}
$muPlugin = __DIR__ . '/wp-content/mu-plugins/spacefast-content.php';
if (is_file($muPlugin)) {
    require_once $muPlugin;
}
`,
  );

  writeFileSync(
    path.join(docRoot, "wp-includes", "template-loader.php"),
    `<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8', true);
echo json_encode([
    'surface' => 'spacepress-page',
    'loginUrl' => apply_filters('login_url', 'http://' . ($_SERVER['HTTP_HOST'] ?? '') . '/wp-login.php', '/dashboard', false),
    'logoutUrl' => apply_filters('logout_url', 'http://' . ($_SERVER['HTTP_HOST'] ?? '') . '/wp-login.php?action=logout', '/bye'),
    'loginProviders' => apply_filters('sp_login_providers', []),
    'hasLoginFormAction' => has_action('login_form', 'spacefast_tp_render_login_form_spacefast_option') !== false,
], JSON_UNESCAPED_SLASHES);
`,
  );

  writeFileSync(
    path.join(docRoot, "wp-admin", "index.php"),
    `<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/wp-load.php';
header('Content-Type: application/json; charset=utf-8', true);
echo json_encode(['surface' => 'classic-wp-admin']);
`,
  );

  writeFileSync(
    path.join(docRoot, "wp-login.php"),
    `<?php
declare(strict_types=1);
require_once __DIR__ . '/wp-load.php';
do_action('login_init');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'POST') {
    header('Content-Type: application/json; charset=utf-8', true);
    echo json_encode([
        'surface' => 'native-wp-login-post',
        'log' => $_POST['log'] ?? null,
    ], JSON_UNESCAPED_SLASHES);
    return;
}
header('Content-Type: text/html; charset=utf-8', true);
echo '<!doctype html><html><body><form name="loginform" method="post" action="/wp-login.php">';
echo '<input type="text" name="log"><input type="password" name="pwd">';
do_action('login_form');
echo '</form></body></html>';
`,
  );
}

beforeAll(async () => {
  rt = await startRuntime();

  // 1. Private SpacePress Space (no public grant, Share accessPage configured).
  await deploy(rt, {
    spaceId: PRIVATE_SPACE,
    versionId: PRIVATE_VERSION,
    files: { "index.html": "<h1>Private</h1>\n" },
    activate: {
      route_name: "production",
      config: {
        mode: "website",
        site_title: "Private SpacePress",
        zero_generation: "spacepress",
        authorization: {
          generation: 1,
          sessionVersion: 0,
          sessionKey: "d".repeat(64),
          fence: "none",
          acquireUrl: "https://access.spacefast.test/acquire/priv",
          spaceClaimed: true,
          accessPage: {
            displayName: "Private Space",
            accountUrl: "https://api.spacefast.test/v1/auth/oauth2/authorize",
            issuer: "https://api.spacefast.test/v1/auth",
            connections: [],
            exchange: {
              passwordUrl: null,
              tokenUrl: "https://access.spacefast.test/acquire/priv/token",
              requestUrl: null,
              credential: "priv-exchange-credential-0123456789",
            },
          },
          grants: [],
        },
      },
      production_hostnames: [PRIVATE_HOST],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  writeSpacePressAppFixture(rt.storageRoot, PRIVATE_SPACE, PRIVATE_VERSION, { identity: false });

  // 2. Public SpacePress Space WITHOUT app accounts.
  await deploy(rt, {
    spaceId: PUBLIC_NO_ACCOUNTS_SPACE,
    versionId: PUBLIC_NO_ACCOUNTS_VERSION,
    files: { "index.html": "<h1>Public No Accounts</h1>\n" },
    activate: {
      route_name: "production",
      config: publicAccessConfig(
        { mode: "website", site_title: "Public No Accounts", zero_generation: "spacepress" },
        "live_and_all_versions",
      ),
      production_hostnames: [PUBLIC_NO_ACCOUNTS_HOST],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  writeSpacePressAppFixture(rt.storageRoot, PUBLIC_NO_ACCOUNTS_SPACE, PUBLIC_NO_ACCOUNTS_VERSION, {
    identity: false,
  });

  // 3a. Public SpacePress Space WITH app accounts (`manifest.summary.identity: true`).
  await deploy(rt, {
    spaceId: PUBLIC_IDENTITY_SPACE,
    versionId: PUBLIC_IDENTITY_VERSION,
    files: { "index.html": "<h1>Public With Identity</h1>\n" },
    activate: {
      route_name: "production",
      config: publicAccessConfig(
        { mode: "website", site_title: "Public With Identity", zero_generation: "spacepress" },
        "live_and_all_versions",
      ),
      production_hostnames: [PUBLIC_IDENTITY_HOST],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  writeSpacePressAppFixture(rt.storageRoot, PUBLIC_IDENTITY_SPACE, PUBLIC_IDENTITY_VERSION, {
    identity: true,
  });

  // 3b. Public SpacePress Space WITH app accounts via `users.enabled: true`.
  await deploy(rt, {
    spaceId: PUBLIC_USERS_SPACE,
    versionId: PUBLIC_USERS_VERSION,
    files: { "index.html": "<h1>Public With Space Users</h1>\n" },
    activate: {
      route_name: "production",
      config: publicAccessConfig(
        {
          mode: "website",
          site_title: "Public With Space Users",
          zero_generation: "spacepress",
          users: {
            enabled: true,
            providers: {
              google: { mode: "disabled" },
              gravatar: { enabled: false },
              spacefast: { enabled: true },
            },
          },
        },
        "live_and_all_versions",
      ),
      production_hostnames: [PUBLIC_USERS_HOST],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  writeSpacePressAppFixture(rt.storageRoot, PUBLIC_USERS_SPACE, PUBLIC_USERS_VERSION, {
    identity: false,
  });

  writeWordPressStubs(rt.root);
}, 120_000);

afterAll(() => {
  rt?.stop();
});

test("Case 1 (Private Space): Share answers before WordPress on /wp-login.php and /wp-admin*", async () => {
  for (const target of [
    "/wp-login.php",
    "/%77p-login.php",
    "/wp-admin/index.php",
    "/wp-admin/new/posts",
  ]) {
    const res = await get(rt, PRIVATE_HOST, target, { headers: probeHeaders });
    expect(res.status, target).toBe(403);
    expect(res.headers.get("x-spacefast-test-deprecated-includes"), target).toBe("none");
    const html = await res.text();
    expect(html, target).toContain("/__spacefast/sign-in");
    expect(html, target).not.toContain('name="loginform"');
    expect(html, target).not.toContain("classic-wp-admin");
  }

  const postLogin = await get(rt, PRIVATE_HOST, "/wp-login.php", {
    method: "POST",
    headers: { "content-type": "application/x-www-form-urlencoded", ...probeHeaders },
    body: "log=admin&pwd=secret",
  });
  expect(postLogin.status).toBe(403);
  expect(await postLogin.text()).not.toContain("native-wp-login-post");
});

test("Case 2 (Public Space without app accounts): redirects to Share sign-in/logout, refuses POSTs with 405, and rewrites WP login/logout URLs", async () => {
  const loginGet = await get(
    rt,
    PUBLIC_NO_ACCOUNTS_HOST,
    "/wp-login.php?redirect_to=%2Fdashboard",
    { headers: probeHeaders },
  );
  expect(loginGet.status).toBe(302);
  expect(loginGet.headers.get("location")).toBe("/__spacefast/sign-in?return=%2Fdashboard");
  expect(loginGet.headers.get("cache-control")).toBe("private, no-store");
  expect(loginGet.headers.get("referrer-policy")).toBe("no-referrer");
  expect(loginGet.headers.get("x-spacefast-test-deprecated-includes")).toBe("none");

  const sameHostAbsolute = await get(
    rt,
    PUBLIC_NO_ACCOUNTS_HOST,
    `/wp-login.php?redirect_to=${encodeURIComponent(`https://${PUBLIC_NO_ACCOUNTS_HOST}/posts?tab=1`)}`,
  );
  expect(sameHostAbsolute.status).toBe(302);
  expect(sameHostAbsolute.headers.get("location")).toBe(
    "/__spacefast/sign-in?return=%2Fposts%3Ftab%3D1",
  );

  const openRedirect = await get(
    rt,
    PUBLIC_NO_ACCOUNTS_HOST,
    "/wp-login.php?redirect_to=https%3A%2F%2Fevil.test%2Fphish",
  );
  expect(openRedirect.status).toBe(302);
  expect(openRedirect.headers.get("location")).toBe("/__spacefast/sign-in?return=%2F");

  const mismatchedPortRedirect = await get(
    rt,
    PUBLIC_NO_ACCOUNTS_HOST,
    `/wp-login.php?redirect_to=${encodeURIComponent(`https://${PUBLIC_NO_ACCOUNTS_HOST}:8443/dashboard`)}`,
  );
  expect(mismatchedPortRedirect.status).toBe(302);
  expect(mismatchedPortRedirect.headers.get("location")).toBe("/__spacefast/sign-in?return=%2F");

  // Array-shaped `action[]=logout` must not trigger a PHP array-to-string warning.
  const arrayAction = await get(
    rt,
    PUBLIC_NO_ACCOUNTS_HOST,
    "/wp-login.php?action[]=logout&redirect_to=%2Fdashboard",
  );
  expect(arrayAction.status).toBe(302);
  expect(arrayAction.headers.get("location")).toBe("/__spacefast/sign-in?return=%2Fdashboard");
  expect(await arrayAction.text()).toBe("");

  const logoutGet = await get(
    rt,
    PUBLIC_NO_ACCOUNTS_HOST,
    "/wp-login.php?action=logout&redirect_to=%2Fbye",
  );
  expect(logoutGet.status).toBe(302);
  expect(logoutGet.headers.get("location")).toBe("/__spacefast/access/logout?return=%2Fbye");

  const loginPost = await get(rt, PUBLIC_NO_ACCOUNTS_HOST, "/wp-login.php", {
    method: "POST",
    headers: { "content-type": "application/x-www-form-urlencoded", ...probeHeaders },
    body: "log=admin&pwd=secret",
  });
  expect(loginPost.status).toBe(405);
  expect(loginPost.headers.get("allow")).toBe("GET, HEAD");
  expect(loginPost.headers.get("cache-control")).toBe("private, no-store");
  expect(loginPost.headers.get("x-spacefast-test-deprecated-includes")).toBe("none");
  expect(await loginPost.json()).toMatchObject({ status: 405, code: "wp_login_disabled" });

  // Percent-encoded and slash-merged spellings resolve to wp-login.php in nginx
  // and must follow the exact same Share redirect and POST refusal policy.
  for (const encodedPath of ["/%77p-login.php", "//wp-login.php"]) {
    const encodedGet = await get(
      rt,
      PUBLIC_NO_ACCOUNTS_HOST,
      `${encodedPath}?redirect_to=%2Fdashboard`,
      { headers: probeHeaders },
    );
    expect(encodedGet.status, encodedPath).toBe(302);
    expect(encodedGet.headers.get("location"), encodedPath).toBe(
      "/__spacefast/sign-in?return=%2Fdashboard",
    );
    expect(encodedGet.headers.get("cache-control"), encodedPath).toBe("private, no-store");

    const encodedPost = await get(rt, PUBLIC_NO_ACCOUNTS_HOST, encodedPath, {
      method: "POST",
      headers: { "content-type": "application/x-www-form-urlencoded", ...probeHeaders },
      body: "log=admin&pwd=secret",
    });
    expect(encodedPost.status, encodedPath).toBe(405);
    expect(await encodedPost.json(), encodedPath).toMatchObject({
      status: 405,
      code: "wp_login_disabled",
    });
  }

  const wpPage = await get(rt, PUBLIC_NO_ACCOUNTS_HOST, "/app/home", { headers: probeHeaders });
  expect(wpPage.status, await wpPage.clone().text()).toBe(200);
  const wpBody = z
    .object({
      loginUrl: z.string(),
      logoutUrl: z.string(),
      loginProviders: z.union([z.array(z.unknown()), z.record(z.string(), z.unknown())]),
      hasLoginFormAction: z.boolean(),
    })
    .parse(await wpPage.json());
  expect(wpBody.loginUrl).toContain("/__spacefast/sign-in?return=%2Fdashboard");
  expect(wpBody.logoutUrl).toContain("/__spacefast/access/logout?return=%2Fbye");
  expect(wpBody.loginProviders).toEqual([]);
  expect(wpBody.hasLoginFormAction).toBe(false);
});

test("Case 3 (Public Space with app accounts): preserves native wp-login form and adds Continue with Spacefast", async () => {
  for (const host of [PUBLIC_IDENTITY_HOST, PUBLIC_USERS_HOST]) {
    const loginGet = await get(rt, host, "/wp-login.php?redirect_to=%2Faccount", {
      headers: probeHeaders,
    });
    expect(loginGet.status, `${host}: ${await loginGet.clone().text()}`).toBe(200);
    expect(loginGet.headers.get("x-spacefast-test-deprecated-includes"), host).toBe("none");
    const html = await loginGet.text();
    expect(html, host).toContain('name="loginform"');
    expect(html, host).toContain("Continue with Spacefast");
    expect(html, host).toContain("/__spacefast/sign-in?return=%2Faccount");

    const loginPost = await get(rt, host, "/wp-login.php", {
      method: "POST",
      headers: { "content-type": "application/x-www-form-urlencoded", ...probeHeaders },
      body: "log=alice&pwd=secret",
    });
    expect(loginPost.status, `${host}: ${await loginPost.clone().text()}`).toBe(200);
    expect(await loginPost.json()).toEqual({
      surface: "native-wp-login-post",
      log: "alice",
    });

    const wpPage = await get(rt, host, "/app/home", { headers: probeHeaders });
    expect(wpPage.status, `${host}: ${await wpPage.clone().text()}`).toBe(200);
    const wpBody = z
      .object({
        loginUrl: z.string(),
        logoutUrl: z.string(),
        loginProviders: z.record(
          z.string(),
          z.object({ id: z.string(), label: z.string(), url: z.string() }),
        ),
        hasLoginFormAction: z.boolean(),
      })
      .parse(await wpPage.json());
    expect(wpBody.loginUrl).toContain("/wp-login.php");
    expect(wpBody.logoutUrl).toContain("/wp-login.php?action=logout");
    expect(wpBody.loginProviders.spacefast).toEqual({
      id: "spacefast",
      label: "Continue with Spacefast",
      url: "/__spacefast/sign-in",
    });
    expect(wpBody.hasLoginFormAction).toBe(true);
  }
});
