// SpacePress Admin inside the dashboard's frame (shared/admin-embed.php): who
// gets the embedded lane, which origin may frame it, and that nothing else on a
// protected Space opens because of it.
import { afterAll, beforeAll, expect, test } from "bun:test";
import { generateKeyPairSync } from "node:crypto";
import { mkdirSync, writeFileSync } from "node:fs";
import path from "node:path";
import { runInNewContext } from "node:vm";

import { Window } from "happy-dom";
import { z } from "zod";

import {
  spacepressEmbedHostMessageSchema,
  type SpacepressEmbedHostMessage,
} from "@spacefast/common/contracts/spacepress-embed";

import {
  deploy,
  get,
  RUNTIME_INSTANCE_ID,
  RUNTIME_HOST,
  runtimeJwks as harnessJwks,
  type Runtime,
  startRuntime,
} from "./harness.ts";

// runtime/auth.ts caches the first signing key it reads, so this file runs in
// its own process (tests/run.sh `long_files`).
const platformKey = generateKeyPairSync("ed25519");
process.env.SPACEFAST_RUNTIME_JWT_PRIVATE_KEY = Buffer.from(
  platformKey.privateKey.export({ format: "pem", type: "pkcs8" }),
).toString("base64");
process.env.AUTH_WPCOM_CLIENT_ID = "runtime-admin-embed";
process.env.AUTH_WPCOM_CLIENT_SECRET = "runtime-admin-embed-secret";
process.env.WP_CLOUD_API_TOKEN = "runtime-admin-embed-token";
process.env.WP_CLOUD_CLIENT_NAME = "runtime-admin-embed";

const [{ signRuntimeContentAdminLaunch }, { runtimeJwks }] = await Promise.all([
  import("../../apps/control-plane/src/runtime/runtime-api-client.ts"),
  import("../../apps/control-plane/src/runtime/auth.ts"),
]);

const DASHBOARD = "https://my.spacefast.test";
const HOST = "sp-admin-embed.test";
const SPACE = "spc_spadminembed";
const VERSION = "ver_spadminembed";
const RUNTIME_REV = "b".repeat(64);
const ADMIN_ASSET = `runtime/${RUNTIME_REV}/spacepress-admin/build/packages/boot/index.js`;
const CUSTOMER_ASSET = `app/${"c".repeat(64)}/plugins/spacepress-app-embed/public/notes.csv`;
const ASSETS = "/wp-content/spacepress-assets/";

let rt: Runtime;

const classicBodySchema = z.object({
  admin: z.literal("spacepress-admin"),
  route: z.string().nullable(),
  space: z.string().nullable(),
  sessionUser: z.number().nullable(),
  head: z.string(),
});

const adminBodySchema = z.object({
  surface: z.literal("spacepress-admin"),
  uri: z.string(),
  space: z.string().nullable(),
  sessionUser: z.number().nullable(),
  role: z.string().nullable(),
  head: z.string(),
  bootContext: z.record(z.string(), z.unknown()).optional(),
  bodyClass: z.string().optional(),
});

/** A compiled SpacePress version whose admin answers with who it ran as. */
function writeSpacePressFixture(storageRoot: string, docRoot: string): void {
  const compiled = path.join(
    storageRoot,
    "spaces",
    SPACE,
    "versions",
    VERSION,
    ".spacepress-compiled",
  );
  const runtimeDir = path.join(compiled, "store", "runtime", RUNTIME_REV);
  const store = path.join(compiled, "store");
  mkdirSync(runtimeDir, { recursive: true });
  mkdirSync(path.dirname(path.join(store, ADMIN_ASSET)), { recursive: true });
  mkdirSync(path.dirname(path.join(store, CUSTOMER_ASSET)), { recursive: true });
  mkdirSync(path.join(docRoot, "wp-includes"), { recursive: true });
  writeFileSync(
    path.join(compiled, "manifest.json"),
    JSON.stringify({
      format: "spacepress.hosted.v1",
      hostContract: 1,
      build: "a".repeat(64),
      runtimeRevision: RUNTIME_REV,
      appHash: "c".repeat(64),
      wordpress: "6.0",
      pagePaths: [],
      routes: [],
    }),
  );
  writeFileSync(path.join(compiled, "ready.json"), JSON.stringify({ version_id: VERSION }));
  writeFileSync(path.join(compiled, "variables.json"), "{}");
  writeFileSync(path.join(store, CUSTOMER_ASSET), "private customer bytes");
  writeFileSync(path.join(store, ADMIN_ASSET), "console.log('sp-admin-asset');\n");
  writeFileSync(
    path.join(runtimeDir, "spacepress-loader.php"),
    `<?php
declare(strict_types=1);
namespace SpacePress\\Loader;
final class Loader {
    public static function load(string $store, string $build, array $options = []): void {}
    public static function initialize(string $store, string $build): array {
        return ['migrations' => [], 'seed' => null];
    }
}
`,
  );
  writeFileSync(
    path.join(docRoot, "wp-load.php"),
    `<?php
declare(strict_types=1);
if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
if (!defined('WPINC')) define('WPINC', 'wp-includes');
if (!defined('SECURE_AUTH_COOKIE')) define('SECURE_AUTH_COOKIE', 'wordpress_sec_test');
if (!defined('LOGGED_IN_COOKIE')) define('LOGGED_IN_COOKIE', 'wordpress_logged_in_test');
$GLOBALS['table_prefix'] = 'wp_';
$GLOBALS['wpdb'] = new class { public string $prefix = 'wp_'; };
$GLOBALS['sf_test_filters'] = [];
if (!function_exists('add_filter')) {
    function __return_false(): bool { return false; }
    function __return_true(): bool { return true; }
    function add_filter(string $tag, callable|string|array $fn, int $priority = 10, int $args = 1): bool {
        $GLOBALS['sf_test_filters'][$tag][$priority][] = [$fn, $args];
        return true;
    }
    function add_action(string $tag, callable|string|array $fn, int $priority = 10, int $args = 1): bool {
        return add_filter($tag, $fn, $priority, $args);
    }
    function remove_filter(string $tag, mixed $fn = null, int $priority = 10): bool { return true; }
    function remove_action(string $tag, mixed $fn = null, int $priority = 10): bool { return true; }
    function apply_filters(string $tag, mixed $value, mixed ...$args): mixed {
        $byPriority = $GLOBALS['sf_test_filters'][$tag] ?? [];
        ksort($byPriority, SORT_NUMERIC);
        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as [$fn, $accepted]) {
                if (is_callable($fn)) $value = $fn(...array_slice(array_merge([$value], $args), 0, max(1, $accepted)));
            }
        }
        return $value;
    }
    function do_action(string $tag, mixed ...$args): void {
        $byPriority = $GLOBALS['sf_test_filters'][$tag] ?? [];
        ksort($byPriority, SORT_NUMERIC);
        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as [$fn, $accepted]) {
                if (is_callable($fn)) $fn(...array_slice($args, 0, max(0, $accepted)));
            }
        }
    }
    function did_action(string $tag): int { return 0; }
    function wp(): void {}
    function get_option(string $name, mixed $default = false): mixed { return $default; }
}
if (!class_exists('WP_Session_Tokens')) {
    class WP_Session_Tokens {
        public static function get_instance(int $userId): self { return new self(); }
        public function create(int $expiration): string { return 'tok-' . $expiration; }
    }
    function wp_generate_auth_cookie(int $userId, int $expiration, string $scheme, string $token): string {
        return $scheme . '-' . $userId;
    }
}
if (!function_exists('spacefast_content_principal_establish_user')) {
    function spacefast_content_principal_establish_user(): int { return 42; }
}
// What the engine's must-use plugin does for a SpacePress request
// (loader/wordpress.php): its WordPress hooks go in as WordPress loads.
if (isset($GLOBALS['SPACEFAST_SPACEPRESS_ROOT']) && function_exists('_stattic_admin_embed_install_hooks')) {
    _stattic_admin_embed_install_hooks();
}
if (!function_exists('spacefast_content_admin_auth_cookies')) {
    function spacefast_content_admin_auth_cookies(int $userId, int $ttl): array {
        return [
            ['name' => SECURE_AUTH_COOKIE, 'value' => 'sec-' . $userId],
            ['name' => LOGGED_IN_COOKIE, 'value' => 'in-' . $userId],
        ];
    }
}
`,
  );
  // wp-admin's admin.php, where a box serves SpacePress Admin
  // (`?page=spacepress-admin`): wp-admin loads WordPress and prints admin_head.
  mkdirSync(path.join(docRoot, "wp-admin"), { recursive: true });
  writeFileSync(
    path.join(docRoot, "wp-admin", "admin.php"),
    `<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/wp-load.php';
// What the engine's must-use plugin does as WordPress loads (loader/wordpress.php).
if (function_exists('_stattic_admin_embed_install_hooks')) {
    _stattic_admin_embed_install_hooks();
}
header('X-Frame-Options: SAMEORIGIN');
header('Content-Type: application/json; charset=utf-8', true);
ob_start();
do_action('admin_head');
echo json_encode([
    'admin' => $_GET['page'] ?? null,
    'route' => $_GET['p'] ?? null,
    'space' => $GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] ?? null,
    'sessionUser' => $GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID'] ?? null,
    'head' => (string) ob_get_clean(),
], JSON_UNESCAPED_SLASHES);
`,
  );
  // SpacePress Admin's page: what WordPress would send, and who it ran as.
  // `?native=1` simulates a SpacePress 1.0 bundle whose `sp_admin_boot_context`
  // declares `embed`, `theme`, and `return_path`; omitting it simulates an
  // older pre-1.0 bundle that needs the `spacefast:admin` fallback reporter.
  writeFileSync(
    path.join(docRoot, "wp-includes", "template-loader.php"),
    `<?php
declare(strict_types=1);
// Core frames every admin screen SAMEORIGIN; CSP frame-ancestors must win.
header('X-Frame-Options: SAMEORIGIN');
header('Content-Type: application/json; charset=utf-8', true);
$bootContext = ($_GET['native'] ?? null) === '1'
    ? apply_filters('sp_admin_boot_context', [
        'embed' => ($_GET['embed'] ?? null) === '1',
        'theme' => is_string($_GET['theme'] ?? null) ? $_GET['theme'] : null,
        'return_path' => '/posts/hello',
    ])
    : apply_filters('sp_admin_boot_context', [
        'mount_url' => '/wp-admin/new/',
    ]);
$bodyClass = apply_filters('sp_admin_body_class', 'spacepress-admin');
ob_start();
do_action('admin_head');
$head = (string) ob_get_clean();
echo json_encode([
    'surface' => 'spacepress-admin',
    'uri' => $_SERVER['REQUEST_URI'] ?? '/',
    'space' => $GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] ?? null,
    'sessionUser' => $GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID'] ?? null,
    'role' => $GLOBALS['SPACEFAST_CONTENT_WORDPRESS_ROLE'] ?? null,
    'head' => $head,
    'bootContext' => $bootContext,
    'bodyClass' => $bodyClass,
], JSON_UNESCAPED_SLASHES);
`,
  );
}

beforeAll(async () => {
  rt = await startRuntime({
    env: { SPACEFAST_INSECURE_COOKIES: "" },
    atomicData: {
      SPACEFAST_RUNTIME_JWKS_B64: Buffer.from(
        JSON.stringify({ keys: [...harnessJwks().keys, ...runtimeJwks().keys] }),
      ).toString("base64"),
    },
  });
  // A protected Space: no public Grant, so every page needs access.
  await deploy(rt, {
    spaceId: SPACE,
    versionId: VERSION,
    files: {
      "index.html": "<h1>Private</h1>\n",
      // Published files under the prefixes the embedded lane admits: each is
      // the Space's content, which only a visitor grant opens.
      "wp-admin/new/notes.txt": "published-admin-notes\n",
      "wp-content/spacepress-assets/notes.txt": "published-asset-notes\n",
    },
    activate: {
      route_name: "production",
      config: { mode: "website", site_title: "Embed", zero_generation: "spacepress" },
      production_hostnames: [HOST],
      noindex_production_hostnames: [],
      version_hostnames: [],
    },
  });
  writeSpacePressFixture(rt.storageRoot, rt.root);
}, 120_000);

afterAll(() => rt?.stop());

function reporterScript(head: string): string {
  const script = /<script id="spacefast-admin-embed">([\s\S]+?)<\/script>/.exec(head)?.[1];
  if (script === undefined) throw new Error("The embedded admin printed no reporter.");
  return script;
}

/** Run the page's reporter in a stub frame; the origins it posted to. */
function reportedTo(head: string, mounted = true): string[] {
  const origins: string[] = [];
  const window = {
    parent: {
      postMessage: (_message: { type: string; route: string }, origin: string) =>
        origins.push(origin),
    },
    addEventListener: () => {},
    removeEventListener: () => {},
  };
  runInNewContext(reporterScript(head), {
    window,
    addEventListener: () => {},
    queueMicrotask,
    MutationObserver: class {
      observe() {}
      disconnect() {}
    },
    history: { pushState() {}, replaceState() {} },
    location: { pathname: "/wp-admin/new", search: "", hash: "" },
    document: {
      documentElement: { classList: { add() {} } },
      getElementById: () => ({ firstElementChild: mounted ? {} : null }),
      readyState: "complete",
      title: "Posts",
      body: { classList: { add() {} } },
      head: {},
      querySelector: () => null,
    },
  });
  return origins;
}

async function checkCollectionNavigation(
  head: string,
  initialPath: string,
  expectedPath: string,
  expectedHomePath: string,
) {
  const frame = new Window({ url: `https://${HOST}${initialPath}` });
  const parent = new Window({ url: DASHBOARD });
  frame.parent = parent;
  const messages: unknown[] = [];
  parent.postMessage = (data, origin) => {
    expect(origin).toBe(DASHBOARD);
    messages.push(data);
  };
  try {
    const app = frame.document.createElement("main");
    app.id = "spacepress-admin-app";
    frame.document.body.append(app);
    runInNewContext(reporterScript(head), {
      window: frame,
      addEventListener: frame.addEventListener.bind(frame),
      document: frame.document,
      history: frame.history,
      location: frame.location,
      MutationObserver: frame.MutationObserver,
      queueMicrotask,
      URL,
      URLSearchParams,
    });
    // The mounted SpacePress router subscribes to external history replacements.
    frame.history.replaceState({ __TSR_index: 0 }, "");
    frame.addEventListener("beforeunload", () => {}, { capture: true });
    const replace = frame.history.replaceState.bind(frame.history);
    const routes: string[] = [];
    frame.history.replaceState = (...args) => {
      replace(...args);
      routes.push(frame.location.pathname + frame.location.search);
    };
    app.append(frame.document.createElement("section"));
    await frame.happyDOM.waitUntilComplete();
    const ready = z
      .object({ collectionNavigationExpiresAt: z.number(), dirty: z.literal(false) })
      .parse(messages.at(-1));
    expect(ready.collectionNavigationExpiresAt).toBeGreaterThan(Date.now() / 1000);
    const navigate = (collection: string, origin = DASHBOARD, source = parent) =>
      frame.dispatchEvent(
        new frame.MessageEvent("message", {
          origin,
          source,
          data: { type: "spacefast:admin:navigate", collection },
        }),
      );
    const unsaved = (event: InstanceType<typeof frame.Event>) => event.preventDefault();
    for (const capture of [false, true]) {
      frame.addEventListener("beforeunload", unsaved, { capture });
      await frame.happyDOM.waitUntilComplete();
      expect(messages.at(-1)).toMatchObject({ dirty: true });
      navigate("tags");
      expect(messages.at(-1)).toMatchObject({
        dirty: true,
        blockedCollection: "tags",
        route: initialPath,
      });
      expect(frame.location.pathname + frame.location.search).toBe(initialPath);
      frame.removeEventListener("beforeunload", unsaved, { capture });
      await frame.happyDOM.waitUntilComplete();
      expect(messages.at(-1)).toMatchObject({ dirty: false });
    }
    navigate("tags", "https://other.test");
    navigate("tags", DASHBOARD, frame);
    navigate("../settings");
    navigate("tags/edit");
    const historyLength = frame.history.length;
    navigate("Tags_2");
    await frame.happyDOM.waitUntilComplete();
    expect(routes).toEqual([expectedPath]);
    expect(frame.history.length).toBe(historyLength);
    expect(messages.at(-1)).toMatchObject({ route: expectedPath });
    navigate("");
    await frame.happyDOM.waitUntilComplete();
    expect(routes).toEqual([expectedPath, expectedHomePath]);
    expect(messages.at(-1)).toMatchObject({ route: expectedHomePath });
  } finally {
    await frame.happyDOM.close();
    await parent.happyDOM.close();
  }
}

let generation = 1;

/**
 * Redeem a launch that lands on `landing`, and return the cookies it set.
 * The dashboard's signed embedded launch opens the query-form admin page directly.
 */
async function signIn(landing: string, embeddedRoute?: string): Promise<string> {
  const embedded = embeddedRoute !== undefined;
  generation += 1;
  const signed = await signRuntimeContentAdminLaunch({
    baseUrl: `https://${embedded ? RUNTIME_HOST : HOST}`,
    runtimeInstanceId: RUNTIME_INSTANCE_ID,
    operationId: `op_embed_${generation}`,
    spaceId: SPACE,
    accessGeneration: generation,
    sessionVersion: 1,
    frameOrigin: DASHBOARD,
    publicOrigin: `https://${HOST}`,
    access: embedded
      ? { surface: "wordpress", path: landing, embedded: true }
      : { surface: "wordpress", path: landing },
    principalActor: {
      kind: "user",
      id: "usr_member",
      issuer: "https://api.spacefast.test/v1/auth",
      subject: "usr_member",
      profile: { displayName: "Member" },
    },
    grantCapabilities: ["page.view", "content.publish"],
  });
  const launch = new URL(signed.url);
  expect(launch.hostname).toBe(HOST);
  const opened = await get(rt, launch.hostname, launch.pathname + launch.search);
  expect(opened.status, await opened.clone().text()).toBe(303);
  const location = opened.headers.get("location");
  // The redemption is framed by the dashboard (and the Space's own admin).
  expect(opened.headers.get("content-security-policy")).toBe(`frame-ancestors 'self' ${DASHBOARD}`);
  const cookie = opened.headers
    .getSetCookie()
    .map((header) => header.split(";", 1)[0])
    .join("; ");
  if (embeddedRoute !== undefined) {
    expect(location).toStartWith("/wp-admin/admin.php?");
    const next = new URL(location ?? "", launch);
    const page = await get(rt, next.hostname, next.pathname + next.search, { headers: { cookie } });
    expect(page.status).toBe(200);
    expect(classicBodySchema.parse(await page.json())).toMatchObject({
      route: embeddedRoute,
      space: SPACE,
      sessionUser: 42,
    });
  } else {
    expect(location).toBe(landing);
  }
  return cookie;
}

test("the dashboard's embedded launch runs SpacePress Admin as the member, framed only by the dashboard", async () => {
  // No session: the protected Space refuses its admin and its files.
  const anonymous = await get(rt, HOST, "/wp-admin/new/collections/posts?embed=1");
  expect(anonymous.status, `${await anonymous.clone().text()}\n${rt.diagnostics()}`).toBe(403);
  expect((await get(rt, HOST, ASSETS + ADMIN_ASSET)).status).toBe(403);

  const cookie = await signIn(
    "/wp-admin/new/collections/posts?page=2&search=a%26b&embed=1",
    "/collections/posts?page=2&search=a%26b&embed=1",
  );
  // Every admin route the frame moves to stays embedded, including ones that
  // no longer carry `embed=1` themselves.
  for (const route of ["/wp-admin/new/collections/posts?embed=1", "/wp-admin/new/settings"]) {
    const page = await get(rt, HOST, route, { headers: { cookie } });
    expect(page.status, `${route}: ${await page.clone().text()}`).toBe(200);
    // The dashboard frames it, and SpacePress Admin frames its own classic
    // screens inside it; no one else.
    expect(page.headers.get("content-security-policy")).toBe(`frame-ancestors 'self' ${DASHBOARD}`);
    expect(page.headers.get("x-frame-options")).toBeNull();
    expect(page.headers.get("cache-control")).toBe("private, no-store");
    const body = adminBodySchema.parse(await page.json());
    expect(body).toMatchObject({ space: SPACE, sessionUser: 42, role: "editor" });
    // The reporter posts to the dashboard's origin, never to `*`.
    expect(reportedTo(body.head)).toEqual([DASHBOARD]);
    expect(reportedTo(body.head, false)).toEqual([]);
  }

  // Its browser files open for the same session: cached by the browser as
  // immutable content-addressed runtime code, while kept out of shared caches.
  const asset = await get(rt, HOST, ASSETS + ADMIN_ASSET, {
    headers: { cookie },
  });
  expect(asset.status, await asset.clone().text()).toBe(200);
  expect(asset.headers.get("cache-control")).toBe("private, max-age=31536000, immutable");
  expect(asset.headers.get("a8c-edge-cache")).toBe("no-cache");
  expect(await asset.text()).toContain("sp-admin-asset");

  // The session opens SpacePress Admin, nothing else on the protected Space.
  expect((await get(rt, HOST, "/", { headers: { cookie } })).status).toBe(403);
  // A file the version published under an admitted prefix is the Space's
  // content, not SpacePress Admin's: the session never reads it past the
  // visitor check. SpacePress Admin answers its own path; its files lane
  // knows no such file.
  for (const [published, status] of [
    ["/wp-admin/new/notes.txt", 200],
    ["/wp-content/spacepress-assets/notes.txt", 403],
  ] as const) {
    expect((await get(rt, HOST, published)).status, published).toBe(403);
    const response = await get(rt, HOST, published, { headers: { cookie } });
    const text = await response.text();
    expect(response.status, `${published}: ${text}`).toBe(status);
    expect(text, published).not.toContain("published-");
  }
  const customer = await get(rt, HOST, ASSETS + CUSTOMER_ASSET, { headers: { cookie } });
  expect(customer.status).toBe(403);
  expect(await customer.text()).not.toContain("private customer bytes");

  // A spelling that would resolve elsewhere never borrows the lane.
  for (const spelling of [
    "/wp-admin/new/../../index.html",
    "/wp-admin//new/settings",
    "/wp-admin/new/%2e%2e/settings",
  ]) {
    const response = await get(rt, HOST, spelling, { headers: { cookie } });
    expect(response.status, spelling).not.toBe(200);
  }

  // A box serves SpacePress Admin as wp-admin's own page: the classic editor
  // lane keeps it embedded, framed by the dashboard alone, with the reporter.
  const classic = await get(rt, HOST, "/wp-admin/admin.php?page=spacepress-admin&p=%2Fsettings", {
    headers: { cookie },
  });
  expect(classic.status, `${await classic.clone().text()}\n${rt.diagnostics()}`).toBe(200);
  expect(classic.headers.get("content-security-policy")).toBe(
    `frame-ancestors 'self' ${DASHBOARD}`,
  );
  expect(classic.headers.get("x-frame-options")).toBeNull();
  const classicHead = classicBodySchema.parse(await classic.json()).head;
  expect(reportedTo(classicHead)).toEqual([DASHBOARD]);
  await checkCollectionNavigation(
    classicHead,
    "/wp-admin/admin.php?page=spacepress-admin&p=%2Fcollections%2Fposts%3Fpage%3D2&embed=1",
    "/wp-admin/admin.php?page=spacepress-admin&p=%2Fcollections%2FTags_2&embed=1",
    "/wp-admin/admin.php?page=spacepress-admin&p=%2F&embed=1",
  );
  await checkCollectionNavigation(
    classicHead,
    "/wp-admin/new/collections/posts?page=2&embed=1",
    "/wp-admin/new/collections/Tags_2?embed=1",
    "/wp-admin/new?embed=1",
  );

  // An unsafe request from another site never runs as the member, in either
  // lane: the embedded cookie is `SameSite=None`.
  for (const target of ["/wp-admin/new/settings", "/wp-admin/admin.php?page=spacepress-admin"]) {
    const crossSite = await get(rt, HOST, target, {
      method: "POST",
      headers: { cookie, origin: "https://attacker.test", "sec-fetch-site": "cross-site" },
    });
    expect(crossSite.status, target).toBe(403);
  }
  // The admin's own pages still save.
  const sameOrigin = await get(rt, HOST, "/wp-admin/admin.php?page=spacepress-admin", {
    method: "POST",
    headers: { cookie, origin: `https://${HOST}`, "sec-fetch-site": "same-origin" },
  });
  expect(sameOrigin.status, await sameOrigin.clone().text()).toBe(200);
});

test("a launch that did not ask for the embedded admin never gets the dashboard's lane", async () => {
  // What the Space bar or a sign-in link signs: SpacePress Admin, opened in
  // its own tab, with no `embedded` flag. However its landing or a later
  // request spells `embed` (PHP's parse_str reads `+embed` as `embed`), its
  // session never switches into the frame.
  const cookie = await signIn("/wp-admin/new/collections/posts?+embed=1");
  for (const route of [
    "/wp-admin/new/collections/posts?embed=1",
    "/wp-admin/new/settings",
    "/wp-admin/new/settings?%20embed=1",
  ]) {
    const page = await get(rt, HOST, route, { headers: { cookie } });
    // On a protected Space this session holds no visitor access, so the Space
    // refuses it rather than frame it for the dashboard.
    expect(page.status, route).toBe(403);
    expect(page.headers.get("content-security-policy") ?? "").not.toContain(DASHBOARD);
  }
  // Its classic wp-admin page keeps the editor's usual policy and no reporter.
  const classic = await get(rt, HOST, "/wp-admin/admin.php?page=spacepress-admin&embed=1", {
    headers: { cookie },
  });
  expect(classic.status, await classic.clone().text()).toBe(200);
  expect(classic.headers.get("content-security-policy")).toBe(
    `frame-ancestors 'self' ${DASHBOARD}`,
  );
  expect(classicBodySchema.parse(await classic.json()).head).toBe("");
});

test("native SpacePress 1.0 bundles enable spacepress:* boot context and enforce parent origin on spacepress:theme", async () => {
  const cookie = await signIn(
    "/wp-admin/new/collections/posts?embed=1&theme=dark",
    "/collections/posts?embed=1&theme=dark",
  );
  // Even after navigating to a route that drops `embed=1`, the signed embedded
  // session keeps `embed: true`, syncs `theme`, clears `return_path`, and
  // emits the capture-phase parent-origin guard instead of the legacy bridge.
  const page = await get(rt, HOST, "/wp-admin/new/settings?native=1&theme=dark", {
    headers: { cookie },
  });
  expect(page.status, await page.clone().text()).toBe(200);
  expect(page.headers.get("content-security-policy")).toBe(`frame-ancestors 'self' ${DASHBOARD}`);
  expect(page.headers.get("x-frame-options")).toBeNull();
  const body = adminBodySchema.parse(await page.json());
  expect(body.bootContext).toEqual({
    embed: true,
    theme: "dark",
    return_path: null,
  });
  expect(body.bodyClass?.split(" ")).toContain("is-embedded");
  expect(body.bodyClass?.split(" ")).toContain("spacefast-admin-embed");
  expect(body.head).not.toContain('id="spacefast-admin-embed"');

  // Execute the emitted parent-origin guard before a SpacePress-style theme
  // listener (which checks only `event.source === window.parent`) and verify
  // that only the signed dashboard origin can switch themes.
  const guardScript = /<script id="spacefast-admin-embed-guard">([\s\S]+?)<\/script>/.exec(
    body.head,
  )?.[1];
  expect(guardScript).toBeTruthy();

  type StubWindow = { id: string };
  type MsgEvent = {
    source: StubWindow | null;
    origin: string;
    data: SpacepressEmbedHostMessage;
    stopImmediatePropagation: () => void;
  };
  const captureListeners: Array<(event: MsgEvent) => void> = [];
  const bubbleListeners: Array<(event: MsgEvent) => void> = [];
  const parentWindow: StubWindow = { id: "parent" };
  const otherWindow: StubWindow = { id: "other" };
  const fakeWindow = {
    parent: parentWindow,
    addEventListener(type: string, fn: (event: MsgEvent) => void, capture = false) {
      if (type !== "message") return;
      (capture ? captureListeners : bubbleListeners).push(fn);
    },
  };
  runInNewContext(guardScript ?? "", { window: fakeWindow });

  const appliedThemes: string[] = [];
  fakeWindow.addEventListener(
    "message",
    (event) => {
      if (event.source !== fakeWindow.parent) return;
      const parsed = spacepressEmbedHostMessageSchema.safeParse(event.data);
      if (parsed.success) {
        appliedThemes.push(parsed.data.theme);
      }
    },
    false,
  );

  const dispatch = (
    origin: string,
    source: StubWindow | null,
    data: SpacepressEmbedHostMessage,
  ) => {
    let stopped = false;
    const event: MsgEvent = {
      origin,
      source,
      data,
      stopImmediatePropagation() {
        stopped = true;
      },
    };
    for (const listener of captureListeners) {
      listener(event);
      if (stopped) return;
    }
    for (const listener of bubbleListeners) {
      listener(event);
      if (stopped) return;
    }
  };

  dispatch("https://evil.test", parentWindow, { type: "spacepress:theme", theme: "light" });
  dispatch(DASHBOARD, otherWindow, { type: "spacepress:theme", theme: "light" });
  expect(appliedThemes).toEqual([]);

  dispatch(DASHBOARD, parentWindow, { type: "spacepress:theme", theme: "light" });
  dispatch(DASHBOARD, parentWindow, { type: "spacepress:theme", theme: "dark" });
  expect(appliedThemes).toEqual(["light", "dark"]);

  // Verify the emitted native guard announces in-frame collection navigation,
  // blocks `spacefast:admin:navigate` while SpacePress 1.0's `beforeunload`
  // listener is registered (ignoring TanStack Router's single bootstrap
  // capturing listener), and resumes switching once the listener is removed.
  type NavOutboundMessage = {
    type: string;
    dirty?: boolean;
    blockedCollection?: string;
    route?: string;
    collectionNavigationExpiresAt?: number;
  };
  type NavInboundEvent = {
    source: StubWindow | null;
    origin: string;
    data: { type: "spacefast:admin:navigate"; collection: string };
    stopImmediatePropagation: () => void;
  };
  type HistoryState = { __TSR_index: number };
  type ReplaceStateFn = (state: HistoryState, title: string, url?: string) => void;
  const postedToParent: Array<{ message: NavOutboundMessage; targetOrigin: string }> = [];
  const replacedUrls: string[] = [];
  const navCaptureListeners: Array<(event: NavInboundEvent) => void> = [];
  const navParent: StubWindow & {
    postMessage: (message: NavOutboundMessage, targetOrigin: string) => void;
  } = {
    id: "parent-nav",
    postMessage(message, targetOrigin) {
      postedToParent.push({ message, targetOrigin });
    },
  };
  const initialReplaceState: ReplaceStateFn = () => {};
  const navWindow = {
    parent: navParent,
    document: { title: "Edit Post", readyState: "complete", getElementById: () => null },
    location: {
      origin: `http://${HOST}`,
      pathname: "/wp-admin/new/collections/posts",
      search: "?embed=1",
      hash: "",
    },
    history: {
      state: { __TSR_index: 0 },
      replaceState: initialReplaceState,
    },
    addEventListener(
      type: string,
      fn: (event: NavInboundEvent) => void,
      capture?: boolean | { capture?: boolean },
    ) {
      const isCap =
        capture === true ||
        (capture !== undefined && capture !== false && capture.capture === true);
      if (type === "message" && isCap) navCaptureListeners.push(fn);
    },
    removeEventListener() {},
  };
  runInNewContext(guardScript ?? "", { window: navWindow, URL, URLSearchParams, queueMicrotask });

  // Simulate TanStack Router bootstrap: register one capturing beforeunload
  // listener, then wrap history.replaceState in the same tick.
  const routerBootstrapListener = () => {};
  navWindow.addEventListener("beforeunload", routerBootstrapListener, { capture: true });
  navWindow.history.replaceState = (_state: HistoryState, _title: string, url?: string) => {
    if (url) replacedUrls.push(url);
  };
  await Promise.resolve();

  expect(postedToParent).toEqual([
    {
      targetOrigin: DASHBOARD,
      message: expect.objectContaining({
        type: "spacefast:admin:nav",
        collectionNavigationExpiresAt: expect.any(Number),
      }),
    },
  ]);

  const sendNavigate = (collection: string) => {
    for (const listener of navCaptureListeners) {
      listener({
        origin: DASHBOARD,
        source: navParent,
        data: { type: "spacefast:admin:navigate", collection },
        stopImmediatePropagation() {},
      });
    }
  };

  // SpacePress 1.0 UnsavedChangesWarning adds a bubble beforeunload listener.
  const unsavedWarning = () => {};
  navWindow.addEventListener("beforeunload", unsavedWarning);
  sendNavigate("tags");
  expect(replacedUrls).toEqual([]);
  expect(postedToParent[postedToParent.length - 1]).toEqual({
    targetOrigin: DASHBOARD,
    message: expect.objectContaining({
      type: "spacefast:admin",
      dirty: true,
      blockedCollection: "tags",
      route: "/wp-admin/new/collections/posts?embed=1",
    }),
  });

  // Once the dirty warning listener is removed, in-frame navigation proceeds.
  navWindow.removeEventListener("beforeunload", unsavedWarning);
  sendNavigate("tags");
  expect(replacedUrls).toEqual([`http://${HOST}/wp-admin/new/collections/tags?embed=1`]);
});
