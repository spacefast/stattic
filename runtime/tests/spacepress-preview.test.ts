// SpacePress previews on their own SQLite database, on the runtime's pinned
// WordPress with the box's SpacePress plugins installed as box repair leaves them.
import { Database } from "bun:sqlite";
import { test } from "bun:test";
import assert from "node:assert/strict";
import { createHash, createHmac } from "node:crypto";
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  renameSync,
  rmSync,
  statSync,
  writeFileSync,
} from "node:fs";
import os from "node:os";
import path from "node:path";

import { z } from "zod";

import { prepareZeroV2SourcePublish } from "../../packages/cli/src/zero-v2-source-publish.ts";
import { runtimeLogEntrySchema } from "../../packages/common/src/contracts/partner.ts";
import {
  RUNTIME_HTTP_API_BASE,
  RUNTIME_INSTANCE_ID,
  apiJson,
  createDeclaredSession,
  deploy,
  errorCode,
  finalize,
  initializeSpacePress,
  get,
  putRoute,
  publicAccessConfig,
  selfSignedCertificate,
  signToken,
  spacePointer,
  spaceRoot,
  startRuntime,
  uploadSessionBlobs,
} from "./harness.ts";
import { startMysqlContainer } from "./mysql-container.ts";
import { runtimeBinaryPath } from "./runtime-native-binary.ts";
import { downloadPinnedPlugin, installWordpress } from "./zero-wordpress.ts";

const SPACE = "spc_sp_preview";
const LIVE = "sp-preview-live.test";
const versionHost = (version: string) => `${version.replaceAll("_", "-")}.sp-preview.test`;

test("a SpacePress preview seeds its own SQLite database and promote initializes the site, compiling again when its baseline is stale", async () => {
  const work = mkdtempSync(path.join(os.tmpdir(), "sf-spacepress-preview-"));
  let db: Awaited<ReturnType<typeof startMysqlContainer>> | undefined;
  let rt: Awaited<ReturnType<typeof startRuntime>> | undefined;
  let edge: ReturnType<typeof Bun.serve> | undefined;
  const holders: Bun.Subprocess[] = [];
  try {
    db = await startMysqlContainer({
      namePrefix: "sf-spacepress-preview",
      database: "wordpress",
      rootPassword: "disposable-zero-v2-proof",
      flavor: "mariadb",
    });
    const phpLog = path.join(work, "php-error.log");
    const directVersion = "ver_direct_receipt";
    const previewVersion = "ver_worker_recovery";
    const blockedArtifact = path.join(work, "block-finalize-artifact");
    const native = path.join(work, "finalize-storage-fault");
    writeFileSync(
      native,
      `#!${process.execPath}
import { existsSync, mkdirSync, readFileSync } from "node:fs";
import { spawnSync } from "node:child_process";
import path from "node:path";
const args = process.argv.slice(2);
const result = spawnSync(${JSON.stringify(runtimeBinaryPath())}, args, { stdio: "inherit" });
if (result.status === 0 && args[0] === "finalize" && existsSync(${JSON.stringify(blockedArtifact)})) {
  const input = JSON.parse(readFileSync(args[args.indexOf("--input") + 1], "utf8"));
  const fault = JSON.parse(readFileSync(${JSON.stringify(blockedArtifact)}, "utf8"));
  if (input.versionId === fault.version) {
    mkdirSync(path.join(input.versionRoot, "spaces", input.spaceId, "versions", input.versionId, fault.path), { recursive: true });
  }
}
process.exit(result.status ?? 1);`,
      { mode: 0o755 },
    );
    const tls = selfSignedCertificate(work, "worker-recovery");
    edge = Bun.serve({
      hostname: "127.0.0.1",
      port: 0,
      tls: { cert: Bun.file(tls.certificate), key: Bun.file(tls.key) },
      fetch(request) {
        return new URL(request.url).pathname === "/worker" && request.method === "GET"
          ? new Response("Executed recovered worker")
          : new Response("Unexpected Worker request", { status: 404 });
      },
    });
    const workerHost = `127.0.0.1:${edge.port}`;
    rt = await startRuntime({
      phpIni: { "curl.cainfo": tls.certificate, error_log: phpLog },
      env: {
        SPACEFAST_FUNCTIONS_DISPATCH_TOKEN: "disposable-preview-dispatch",
        SPACEFAST_RUNTIME_BIN: native,
        SPACEFAST_ZERO_DATABASE_URL: db.url,
        PHP_CLI_SERVER_WORKERS: "4",
      },
    });
    const wp = await installWordpress(rt, work, db, LIVE, { coreCron: true });
    // Installed and inactive, as box plugin repair leaves SpacePress boxes.
    wp(
      "plugin",
      "install",
      await downloadPinnedPlugin(
        work,
        "two-factor",
        "0.17.0",
        "4d1b0f8e5d82e24876c2b4e86f119122e28a8dbaf76dfde495173226c3356f37",
      ),
    );
    wp(
      "plugin",
      "install",
      await downloadPinnedPlugin(
        work,
        "sqlite-database-integration",
        "3.1.3",
        "f6ce35e8419d0b9326221a907627d905e25c2a5ba2afc86492811f14c851efe0",
      ),
    );
    // Reports the database a request's WordPress booted on, and exercises
    // Action Scheduler enqueue/dedup/claim/run on the preview's SQLite DB.
    mkdirSync(path.join(rt.root, "wp-content/mu-plugins"), { recursive: true });
    writeFileSync(
      path.join(rt.root, "wp-content/mu-plugins/test-database-probe.php"),
      `<?php
add_action('rest_api_init', static function (): void {
    register_rest_route('spacepress/v1', '/test-database', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => static fn (): array => [
            'database' => get_class($GLOBALS['wpdb']),
            'guarded' => isset($GLOBALS['SPACEFAST_PREVIEW_GUARD']),
        ],
    ]);
    register_rest_route('spacepress/v1', '/test-upload', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => static fn (): array => wp_upload_bits('post-seed.txt', null, 'preview user upload'),
    ]);
    register_rest_route('spacepress/v1', '/test-action-scheduler', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => static function (): array {
            $ran = [];
            add_action('sf_preview_as_due', static function (int $n) use (&$ran): void {
                $ran[] = "due:$n";
            });
            add_action('sf_preview_as_unique', static function () use (&$ran): void {
                $ran[] = 'unique';
            });
            $dueId = as_schedule_single_action(time() - 60, 'sf_preview_as_due', [7], 'preview');
            $uniqueId = as_enqueue_async_action('sf_preview_as_unique', [], 'preview', true);
            $uniqueAgain = as_enqueue_async_action('sf_preview_as_unique', [], 'preview', true);
            $store = ActionScheduler::store();
            $claim = $store->stake_claim(10, null, ['sf_preview_as_due', 'sf_preview_as_unique']);
            $claimed = array_map(static fn ($id): string => $store->fetch_action((string) $id)->get_hook(), $claim->get_actions());
            sort($claimed);
            $store->release_claim($claim);
            $processed = ActionScheduler_QueueRunner::instance()->run('Preview');
            sort($ran);
            return [
                'database' => get_class($GLOBALS['wpdb']),
                'dueScheduled' => $dueId > 0,
                'uniqueScheduled' => $uniqueId > 0,
                'uniqueAgain' => $uniqueAgain,
                'claimed' => $claimed,
                'processedAtLeast' => $processed >= 2,
                'ran' => $ran,
            ];
        },
    ]);
});
`,
    );
    // The drop-in is the site's. The engine installs none, and a preview opens
    // its own database even beside one that, like Query Monitor's, replaces
    // $wpdb on every request.
    const siteDropIn = path.join(rt.root, "wp-content/db.php");
    assert.ok(!existsSync(siteDropIn), "the engine installs no wp-content/db.php");
    const siteDropInSource =
      "<?php require_once ABSPATH . WPINC . '/class-wpdb.php'; final class Test_Site_DB extends wpdb {} $wpdb = new Test_Site_DB(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);\n";
    writeFileSync(siteDropIn, siteDropInSource);
    // Test fixture only: core's cron spawn goes to the preview's public host,
    // which here is this php -S server, and one job records where it ran.
    const jobs = path.join(work, "jobs.log");
    writeFileSync(
      path.join(rt.root, "wp-content/mu-plugins/zz-preview-cron-fixture.php"),
      `<?php
add_action('http_api_curl', static function ($handle, $args, $url) {
    $host = parse_url($url, PHP_URL_HOST);
    if (is_string($host) && str_ends_with($host, '.test')) {
        curl_setopt($handle, CURLOPT_CONNECT_TO, [$host . ':80:127.0.0.1:${new URL(rt.baseUrl).port}']);
    }
}, 10, 3);
add_action('init', static function () {
    if (($_SERVER['HTTP_X_SCHEDULE_TEST_JOB'] ?? '') === '1') wp_schedule_single_event(time() - 1, 'sf_preview_test_job');
});
add_action('wp_loaded', static function () {
    if (($_SERVER['HTTP_X_QUEUE_TEST_ACTION'] ?? '') === '1') as_enqueue_async_action('sf_preview_test_job');
});
add_action('sf_preview_test_job', static function () {
    file_put_contents(${JSON.stringify(jobs)}, json_encode([
        'version' => $GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW']['version_id'] ?? null,
        'cron' => defined('DOING_CRON'),
        'path' => explode('?', (string) ($_SERVER['REQUEST_URI'] ?? ''))[0],
    ]) . "\\n", FILE_APPEND);
});
`,
    );

    const project = path.join(work, "app");
    mkdirSync(path.join(project, "sp/app"), { recursive: true });
    mkdirSync(path.join(project, "content/notes"), { recursive: true });
    // `column` adds one column to a table, so versions differ in their migrations.
    const config = (column = "") =>
      writeFileSync(
        path.join(project, "spacepress.config.ts"),
        [
          'import {defineConfig, collection, f, table, mutation} from "spacepress";',
          'export const notes = collection({title: f.text().max(160), body: f.richText().optional()}, {title: "title", content: "body", sync: "content/notes/*.md", access: {read: "anyone", create: "editor", update: "editor", delete: "editor"}});',
          `export const votes = table({weight: f.integer().default(1)${column ? `, ${column}: f.text().optional()` : ""}});`,
          'export const titles = mutation({access: "anyone"}, async ({db}) => { return (await db.notes.list()).map((note) => note.title).sort(); });',
          'export const flavor = mutation({access: "anyone"}, async () => { return process.env.FLAVOR; });',
          'export default defineConfig({name: "previews", admin: false});',
        ].join("\n"),
      );
    writeFileSync(
      path.join(project, "sp/app/page.tsx"),
      "export default function Home(){return <main><h1>SpacePress preview page</h1></main>;}",
    );
    mkdirSync(path.join(project, "sp/app/broken"));
    const renderFailure = "Test render exception <internal>";
    writeFileSync(
      path.join(project, "sp/app/broken/page.tsx"),
      `export default function Broken(){throw new Error(${JSON.stringify(renderFailure)});}`,
    );
    const publish = async (versionId: string, note: string, column = "") => {
      config(column);
      // One file per version: a seed skips a record whose file it already imported.
      rmSync(path.join(project, "content/notes"), { recursive: true, force: true });
      mkdirSync(path.join(project, "content/notes"), { recursive: true });
      writeFileSync(
        path.join(project, `content/notes/${versionId}.md`),
        `---\ntitle: ${note}\n---\n`,
      );
      const step = await prepareZeroV2SourcePublish(project);
      assert.ok(step);
      try {
        await deploy(rt!, {
          spaceId: SPACE,
          versionId,
          files: Object.fromEntries(
            (step.additionalFiles ?? []).map((file) => [
              path.relative(file.root, file.absolutePath),
              readFileSync(file.absolutePath),
            ]),
          ),
          // A preview finalize, as the control plane sends it: the base set
          // for the production binding until promote replaces it, and the
          // set resolved with the version's build branch for its preview.
          finalize: {
            zero_generation: "spacepress",
            zero_v2: {
              variableValues: { FLAVOR: "base" },
              previewVariableValues: { FLAVOR: `branch ${versionId}` },
            },
          },
        });
      } finally {
        await step.cleanup?.();
      }
    };
    const open = publicAccessConfig({ zero_generation: "spacepress" }, "live_and_all_versions");
    // The same Space with no public Grant.
    const closed = {
      ...open,
      public_exposure: {
        ...z.record(z.string(), z.unknown()).parse(open.public_exposure),
        public: false,
      },
      authorization: { ...z.record(z.string(), z.unknown()).parse(open.authorization), grants: [] },
    };
    const route = (production: string, versions: string[], access = open) =>
      putRoute(rt!, SPACE, "production", {
        version_id: production,
        hostnames: [LIVE],
        production_hostnames: [LIVE],
        version_hostnames: versions.map((version_id) => ({
          hostname: versionHost(version_id),
          version_id,
        })),
        config: access,
      });
    const titles = async (host: string) => {
      const response = await get(rt!, host, "/wp-json/spacepress/v1/actions/titles", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: "{}",
      });
      const body = await response.text();
      assert.equal(response.status, 200, body + rt!.diagnostics());
      return z.array(z.string()).parse(JSON.parse(body).data);
    };
    const flavor = async (host: string) => {
      const response = await get(rt!, host, "/wp-json/spacepress/v1/actions/flavor", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: "{}",
      });
      const body = await response.text();
      assert.equal(response.status, 200, body + rt!.diagnostics());
      return z.string().parse(JSON.parse(body).data);
    };
    // Live runs on the site's own WordPress tables.
    const mysqlTitles = () =>
      String(
        wp(
          "eval",
          `global $wpdb; echo implode(",", $wpdb->get_col("SELECT post_title FROM {$wpdb->prefix}posts WHERE post_status='publish'"));`,
        ),
      );
    const voteColumns = () =>
      String(
        wp(
          "eval",
          `global $wpdb; $t = $wpdb->get_col("SHOW TABLES LIKE '{$wpdb->prefix}%votes'"); if (count($t) !== 1) { echo "tables:" . implode(",", $wpdb->get_col("SHOW TABLES")); return; } echo implode(",", $wpdb->get_col("SHOW COLUMNS FROM {$t[0]}"));`,
        ),
      ).split(",");
    const manifest = (root: string) =>
      z
        .object({ build: z.string() })
        .parse(JSON.parse(readFileSync(path.join(root, "manifest.json"), "utf8")));
    const compiled = (version: string) =>
      path.join(rt!.storageRoot, "spaces", SPACE, "versions", version, ".zero-compiled");
    const previewDir = (version: string) =>
      path.join(rt!.storageRoot, "spaces", SPACE, "previews", version);

    // v1 goes live: its MySQL initialize runs first, and the route write that
    // follows only moves the pointer. A route write never migrates.
    await publish("ver_live", "Live note");
    assert.ok(!existsSync(path.join(compiled("ver_live"), "ready.json")));
    await assert.rejects(route("ver_live", ["ver_live"]), /spacepress_promote_initialize_required/);
    assert.ok(!existsSync(path.join(compiled("ver_live"), "ready.json")));
    assert.equal(
      (
        await apiJson<{ initialized: boolean }>(
          rt,
          "POST",
          `${RUNTIME_HTTP_API_BASE}/spaces/${SPACE}/versions/ver_live/spacepress/initialize`,
          "initialize_spacepress_version",
          { space_id: SPACE, version_id: "ver_live" },
          {
            expected_live_version_id: null,
            zero_v2: { variableValues: { FLAVOR: "production one" } },
          },
        )
      ).initialized,
      true,
    );
    await route("ver_live", ["ver_live"]);
    assert.ok(existsSync(path.join(compiled("ver_live"), "ready.json")));
    assert.deepEqual(await titles(LIVE), ["Live note"]);
    assert.equal(await flavor(LIVE), "production one");

    // Two previews published while v1 is live touch no database. Each adds
    // its own column, so each one's migrations are compiled against v1.
    await publish("ver_next", "Preview note", "summary");
    await publish("ver_other", "Other note", "subtitle");
    await route("ver_live", ["ver_live", "ver_next", "ver_other"]);
    assert.ok(existsSync(path.join(compiled("ver_next"), "finalized.json")));
    assert.ok(!existsSync(path.join(compiled("ver_next"), "ready.json")));
    assert.ok(!existsSync(previewDir("ver_next")), "an unvisited preview costs nothing");
    assert.doesNotMatch(mysqlTitles(), /Preview note/);

    const publishedPointer = spacePointer(rt, SPACE);
    assert.ok(publishedPointer);
    const publishedOverlay = path.join(spaceRoot(rt, SPACE), publishedPointer.overlay);
    renameSync(publishedOverlay, publishedOverlay + ".held");
    try {
      const unavailable = await apiJson<{ code: string }>(
        rt,
        "POST",
        `${RUNTIME_HTTP_API_BASE}/spaces/${SPACE}/versions/ver_next/spacepress/initialize/v2`,
        "initialize_spacepress_version",
        { space_id: SPACE, version_id: "ver_next" },
        { expected_live_version_id: null },
        503,
      );
      assert.equal(unavailable.code, "private_storage_unavailable");
      assert.equal(existsSync(path.join(compiled("ver_next"), "ready.json")), false);
      assert.doesNotMatch(mysqlTitles(), /Preview note/);
    } finally {
      renameSync(publishedOverlay + ".held", publishedOverlay);
    }
    assert.equal(
      (await initializeSpacePress(rt, SPACE, "ver_next", null, 409)).code,
      "spacepress_promote_live_changed",
    );
    // A link to the live version serves the live site, from MySQL.
    assert.deepEqual(await titles(versionHost("ver_live")), ["Live note"]);
    assert.ok(!existsSync(previewDir("ver_live")));

    // While another request seeds, the next one is answered before WordPress loads.
    mkdirSync(previewDir("ver_next"), { recursive: true });
    const holder = Bun.spawn({
      cmd: [
        "php",
        "-r",
        `$h=fopen(${JSON.stringify(path.join(previewDir("ver_next"), ".seed.lock"))},'c');flock($h,LOCK_EX);echo "held\\n";fgets(STDIN);`,
      ],
      stdin: "pipe",
      stdout: "pipe",
    });
    holders.push(holder);
    const reader = holder.stdout.getReader();
    assert.match(new TextDecoder().decode((await reader.read()).value), /held/);
    const preparing = await get(rt, versionHost("ver_next"), "/", {
      headers: { Accept: "text/html" },
    });
    const preparingBody = await preparing.text();
    assert.equal(preparing.status, 503, preparingBody + rt.diagnostics());
    assert.equal(preparing.headers.get("retry-after"), "2");
    assert.match(preparingBody, /http-equiv="refresh"/);
    const preparingApi = await get(
      rt,
      versionHost("ver_next"),
      "/wp-json/spacepress/v1/actions/titles",
      {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: "{}",
      },
    );
    assert.equal(preparingApi.status, 503);
    assert.equal(JSON.parse(await preparingApi.text()).code, "spacepress_preview_preparing");
    holder.kill();
    await holder.exited;

    // The first visit seeds the preview's own database from its own code.
    const page = await get(rt, versionHost("ver_next"), "/");
    const body = await page.text();
    assert.equal(page.status, 200, body + rt.diagnostics());
    assert.match(body, /SpacePress preview page/);
    assert.ok(existsSync(path.join(previewDir("ver_next"), "ready.json")));
    assert.deepEqual(await titles(versionHost("ver_next")), ["Preview note"]);

    const failures = await Promise.all(
      (
        [
          [LIVE, "ver_live"],
          [versionHost("ver_next"), "ver_next"],
        ] as const
      ).map(async ([host, versionId]) => {
        const response = await get(rt!, host, "/broken/");
        const html = await response.text();
        const requestId = response.headers.get("x-spacefast-request-id");
        assert.equal(response.status, 500, html + rt!.diagnostics());
        assert.match(html, /Something went wrong/);
        assert.doesNotMatch(html, /Test render exception|JsError/);
        assert.match(requestId ?? "", /^spr_[a-f0-9]{24}$/);
        assert.ok(html.includes(`<code>${requestId}</code>`));
        return { requestId, versionId };
      }),
    );
    assert.notEqual(failures[0]?.requestId, failures[1]?.requestId);
    const marker = "sf-log/1 ";
    const appLogs = readFileSync(phpLog, "utf8")
      .split("\n")
      .filter((line) => line.includes(marker))
      .map((line) =>
        runtimeLogEntrySchema.parse(JSON.parse(line.slice(line.indexOf(marker) + marker.length))),
      );
    for (const { requestId, versionId } of failures) {
      const entries = appLogs.filter((entry) => entry.requestId === requestId);
      assert.deepEqual(
        entries.map((entry) => ({
          level: entry.level,
          versionId: entry.versionId,
          handlerName: entry.handlerName,
          message: entry.message,
          source: entry.metadata["spacefast.source"],
        })),
        [
          {
            level: "error",
            versionId,
            handlerName: "broken",
            message: `SpacePress page broken failed: SpacePress\\JsError: ${renderFailure}`,
            source: "box",
          },
        ],
      );
    }

    // Action Scheduler enqueue, unique deduplication, claim, and run work end-to-end
    // on the preview's SQLite database without touching live MySQL tables.
    const asProbe = await get(
      rt,
      versionHost("ver_next"),
      "/wp-json/spacepress/v1/test-action-scheduler",
      {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: "{}",
      },
    );
    const asProbeBody = await asProbe.text();
    assert.equal(asProbe.status, 200, asProbeBody + rt.diagnostics());
    assert.deepEqual(JSON.parse(asProbeBody), {
      database: "Spacefast_Preview_SQLite_DB",
      dueScheduled: true,
      uniqueScheduled: true,
      uniqueAgain: 0,
      claimed: ["sf_preview_as_due", "sf_preview_as_unique"],
      processedAtLeast: true,
      ran: ["due:7", "unique"],
    });
    assert.equal(
      String(
        wp(
          "eval",
          `global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE 'sf_preview_as_%'");`,
        ),
      ),
      "0",
    );
    // A version's Functions call SpacePress through the relay, which arrives on
    // the Space's default hostname: a preview's calls still run on its own
    // database, and live's on the site's.
    const relayProbe = async (versionId: string, status = 200) => {
      const token = signToken({
        aud: "spacefast-functions-relay",
        runtime_instance_id: RUNTIME_INSTANCE_ID,
        space_id: SPACE,
        version_id: versionId,
        ownership_revision: null,
        capabilities: ["spacepress.call"],
      });
      const response = await fetch(`${rt!.baseUrl}/__spacefast/functions/relay`, {
        method: "POST",
        headers: {
          Connection: "close",
          host: LIVE,
          authorization: `Bearer ${token}`,
          "sf-fx-broker": "spacepress",
          "content-type": "application/json",
        },
        body: JSON.stringify({
          method: "POST",
          path: "/wp-json/spacepress/v1/test-database",
          body: "{}",
        }),
      });
      const text = await response.text();
      assert.equal(response.status, status, text + rt!.diagnostics());
      return status === 200
        ? z.object({ database: z.string(), guarded: z.boolean() }).parse(JSON.parse(text))
        : null;
    };
    const relayDatabase = async (versionId: string) => (await relayProbe(versionId))?.database;
    assert.equal(await relayDatabase("ver_next"), "Spacefast_Preview_SQLite_DB");
    assert.equal(await relayDatabase("ver_live"), "Test_Site_DB");
    assert.equal(readFileSync(siteDropIn, "utf8"), siteDropInSource);
    // An interrupted activation can write the source pointer before publishing
    // the overlay. Both versions keep their published database bindings.
    const pointer = path.join(rt.storageRoot, "spaces", SPACE, "routes", "production.json");
    const livePointer = readFileSync(pointer, "utf8");
    writeFileSync(pointer, JSON.stringify({ ...JSON.parse(livePointer), version_id: "ver_next" }));
    try {
      assert.equal(await relayDatabase("ver_live"), "Test_Site_DB");
      assert.deepEqual(await relayProbe("ver_next"), {
        database: "Spacefast_Preview_SQLite_DB",
        guarded: true,
      });
    } finally {
      writeFileSync(pointer, livePointer);
    }
    // A published version cannot use either database while its production
    // ready marker is missing.
    const liveReady = path.join(compiled("ver_live"), "ready.json");
    renameSync(liveReady, `${liveReady}.fixture`);
    try {
      await relayProbe("ver_live", 503);
    } finally {
      renameSync(`${liveReady}.fixture`, liveReady);
    }
    // A site whose own SQLite setup names DB_PATH keeps it, and a preview
    // there refuses rather than open that database.
    writeFileSync(
      siteDropIn,
      siteDropInSource.replace(
        "<?php ",
        `<?php define('DB_PATH', ${JSON.stringify(path.join(work, "site.sqlite"))}); `,
      ),
    );
    try {
      await relayProbe("ver_next", 500);
      assert.equal(await relayDatabase("ver_live"), "Test_Site_DB");
    } finally {
      writeFileSync(siteDropIn, siteDropInSource);
    }
    // The database and upload were both changed after the seed completed.
    const previewRow = (write: boolean): boolean => {
      const db = new Database(path.join(previewDir("ver_next"), "database.sqlite"));
      try {
        const options = db
          .query<{ name: string }, []>(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'sfp%\\_options' ESCAPE '\\'",
          )
          .get();
        assert.ok(options);
        if (write)
          db.run(
            `INSERT INTO "${options.name}" (option_name, option_value, autoload) VALUES ('sf_test_reviewer_row', 'kept', 'off')`,
          );
        return (
          db
            .query(`SELECT 1 FROM "${options.name}" WHERE option_name = 'sf_test_reviewer_row'`)
            .get() !== null
        );
      } finally {
        db.close();
      }
    };
    assert.equal(previewRow(true), true);
    const nextPreview = previewDir("ver_next");
    const nextDatabase = path.join(nextPreview, "database.sqlite");
    const databaseInode = statSync(nextDatabase).ino;
    const upload = await get(rt, versionHost("ver_next"), "/wp-json/spacepress/v1/test-upload", {
      method: "POST",
    });
    assert.equal(upload.status, 200, rt.diagnostics());
    const { file: uploadPath } = z
      .object({ file: z.string(), error: z.literal(false) })
      .parse(await upload.json());
    assert.ok(
      uploadPath.startsWith(path.join(nextPreview, "content-media") + path.sep),
      uploadPath,
    );
    const assertPreviewData = () => {
      assert.equal(statSync(nextDatabase).ino, databaseInode);
      assert.equal(previewRow(false), true);
      assert.equal(readFileSync(uploadPath, "utf8"), "preview user upload");
    };
    assertPreviewData();

    const pinPath = path.join(nextPreview, "manifest.json");
    const pin = readFileSync(pinPath, "utf8");
    const readyPath = path.join(nextPreview, "ready.json");
    const ready = readFileSync(readyPath, "utf8");
    // The loader committed the seed before the request died writing its outer markers.
    const statePath = path.join(nextPreview, "state.json");
    const previewBuild = manifest(nextPreview).build;
    const receiptPath = path.join(nextPreview, "store/ready", `${previewBuild}.json`);
    const receipt = readFileSync(receiptPath, "utf8");
    const scopePath = path.join(nextPreview, "scope");
    const scope = readFileSync(scopePath, "utf8");
    rmSync(readyPath);
    writeFileSync(statePath, JSON.stringify({ version_id: "ver_next", phase: "seeding" }));
    writeFileSync(receiptPath, JSON.stringify({ build: "f".repeat(64) }));
    assert.equal((await get(rt, versionHost("ver_next"), "/")).status, 500, rt.diagnostics());
    assert.equal(existsSync(readyPath), false);
    assertPreviewData();
    writeFileSync(receiptPath, receipt);
    assert.deepEqual(await titles(versionHost("ver_next")), ["Preview note"]);
    assert.deepEqual(JSON.parse(readFileSync(readyPath, "utf8")), {
      version_id: "ver_next",
      build: previewBuild,
    });
    assert.equal(JSON.parse(readFileSync(statePath, "utf8")).phase, "ready");
    assert.equal(readFileSync(scopePath, "utf8"), scope);
    assertPreviewData();

    // Repin an older preview of the current build and restore a missing store link.
    rmSync(pinPath);
    rmSync(statePath);
    rmSync(path.join(nextPreview, "store/build"));
    assert.deepEqual(await titles(versionHost("ver_next")), ["Preview note"]);
    assert.ok(existsSync(pinPath));
    assertPreviewData();

    // Either ready marker can re-establish the pin for the current build.
    writeFileSync(pinPath, "{");
    writeFileSync(readyPath, "{");
    assert.deepEqual(await titles(versionHost("ver_next")), ["Preview note"]);
    assert.equal(manifest(nextPreview).build, manifest(compiled("ver_next")).build);
    assertPreviewData();

    // A missing pin for a different build cannot be reconstructed from the
    // current manifest. A missing scope cannot be safely guessed either.
    const state = readFileSync(statePath, "utf8");
    rmSync(pinPath);
    rmSync(statePath);
    writeFileSync(readyPath, JSON.stringify({ version_id: "ver_next", build: "f".repeat(64) }));
    assert.equal((await get(rt, versionHost("ver_next"), "/")).status, 500, rt.diagnostics());
    assertPreviewData();
    writeFileSync(readyPath, ready);
    writeFileSync(pinPath, pin);
    writeFileSync(statePath, state);
    renameSync(scopePath, scopePath + ".hidden");
    assert.equal((await get(rt, versionHost("ver_next"), "/")).status, 500, rt.diagnostics());
    assertPreviewData();
    renameSync(scopePath + ".hidden", scopePath);
    assert.deepEqual(await titles(versionHost("ver_next")), ["Preview note"]);
    const sqlite = new Database(path.join(previewDir("ver_next"), "database.sqlite"));
    const tables = z
      .array(z.object({ name: z.string() }))
      .parse(
        sqlite
          .query("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'sfp%posts'")
          .all(),
      );
    assert.equal(tables.length, 1);
    sqlite.close();
    // Live keeps its own data, its MySQL initialize marker and its seed.
    assert.doesNotMatch(mysqlTitles(), /Preview note/);
    assert.ok(!existsSync(path.join(compiled("ver_next"), "ready.json")));
    // The preview's SpacePress ready marker is its own store's, not the version's.
    const { build } = manifest(compiled("ver_next"));
    assert.ok(existsSync(path.join(previewDir("ver_next"), `store/ready/${build}.json`)));
    assert.ok(!existsSync(path.join(compiled("ver_next"), `store/ready/${build}.json`)));
    assert.deepEqual(await titles(LIVE), ["Live note"]);
    // Two previews and live, each on its own data and its own values.
    assert.deepEqual(await titles(versionHost("ver_other")), ["Other note"]);
    assert.deepEqual(await titles(versionHost("ver_next")), ["Preview note"]);
    assert.equal(await flavor(versionHost("ver_next")), "branch ver_next");
    assert.equal(await flavor(LIVE), "production one");

    // A preview's lifecycle is recorded beside it, with the markers an older
    // engine reads kept in step.
    const previewState = (version: string) =>
      z
        .object({ phase: z.string(), failures: z.number(), retry_after: z.number().nullable() })
        .parse(JSON.parse(readFileSync(path.join(previewDir(version), "state.json"), "utf8")));
    assert.equal(previewState("ver_other").phase, "ready");
    // Damage a table page and leave the SQLite header and file size intact.
    const damagedPath = path.join(previewDir("ver_other"), "database.sqlite");
    const damagedScope = readFileSync(path.join(previewDir("ver_other"), "scope"), "utf8");
    const damaged = new Database(damagedPath);
    const { rootpage } = z
      .object({ rootpage: z.number().min(2) })
      .parse(
        damaged
          .query("SELECT rootpage FROM sqlite_master WHERE type='table' AND name LIKE 'sfp%posts'")
          .get(),
      );
    const { page_size } = z
      .object({ page_size: z.number().min(512) })
      .parse(damaged.query("PRAGMA page_size").get());
    damaged.query("PRAGMA wal_checkpoint(TRUNCATE)").get();
    damaged.close();
    const corruptBytes = readFileSync(damagedPath);
    corruptBytes[(rootpage - 1) * page_size] = 0;
    writeFileSync(damagedPath, corruptBytes);
    const damageResponse = await get(
      rt,
      versionHost("ver_other"),
      "/wp-json/spacepress/v1/actions/titles",
      {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: "{}",
      },
    );
    const damageBody = await damageResponse.text();
    assert.equal(damageResponse.status, 503, damageBody + rt.diagnostics());
    assert.equal(JSON.parse(damageBody).code, "spacepress_preview_preparing");
    assert.equal(damageResponse.headers.get("cache-control"), "no-store");
    assert.deepEqual(readFileSync(damagedPath), corruptBytes);
    assert.deepEqual(await titles(versionHost("ver_other")), ["Other note"]);
    assert.equal(previewState("ver_other").phase, "ready");
    assert.notEqual(
      readFileSync(path.join(previewDir("ver_other"), "scope"), "utf8"),
      damagedScope,
    );
    assert.deepEqual(
      readFileSync(
        path.join(
          rt.storageRoot,
          "spaces",
          SPACE,
          "preview-recovery",
          "ver_other",
          damagedScope,
          "database.sqlite",
        ),
      ),
      corruptBytes,
    );
    assert.deepEqual(await titles(LIVE), ["Live note"]);
    // A request that ends while WordPress boots, before its seed begins (a
    // plugin that exits), records a failure that waits out the backoff too.
    // Test fixture only.
    const bootExit = path.join(rt.root, "wp-content/mu-plugins/zz-boot-exit.php");
    writeFileSync(
      bootExit,
      `<?php if (($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW']['seeding'] ?? false) === true) { exit(1); }\n`,
    );
    renameSync(previewDir("ver_other"), path.join(work, "preview-before-boot-exit"));
    try {
      await (
        await get(rt, versionHost("ver_other"), "/", { headers: { Accept: "text/html" } })
      ).text();
    } finally {
      rmSync(bootExit);
    }
    const afterBootExit = previewState("ver_other");
    assert.equal(afterBootExit.phase, "failed");
    assert.ok((afterBootExit.retry_after ?? 0) > Date.now() / 1000 - 1);
    writeFileSync(
      path.join(previewDir("ver_other"), "state.json"),
      JSON.stringify({ ...afterBootExit, retry_after: 0 }),
    );
    assert.deepEqual(await titles(versionHost("ver_other")), ["Other note"]);
    assert.equal(previewState("ver_other").failures, 0);
    // A seed that stops mid-way (here an exit() after the app installed,
    // before the seed recorded it) leaves
    // nothing half-seeded: the preview records the failure, waits out its
    // backoff, then seeds again. Test fixture only.
    const fatalSeed = path.join(rt.root, "wp-content/mu-plugins/zz-fatal-seed.php");
    writeFileSync(
      fatalSeed,
      `<?php add_filter('pre_clear_scheduled_hook', static function ($pre) { if (($GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW_SEED']['started'] ?? false) === true) { exit(1); } return $pre; });\n`,
    );
    renameSync(previewDir("ver_other"), path.join(work, "preview-before-seed-exit"));
    try {
      await (
        await get(rt, versionHost("ver_other"), "/", { headers: { Accept: "text/html" } })
      ).text();
    } finally {
      rmSync(fatalSeed);
    }
    const afterFatal = previewState("ver_other");
    assert.equal(afterFatal.phase, "failed");
    assert.equal(afterFatal.failures, 1);
    assert.ok(!existsSync(path.join(previewDir("ver_other"), "ready.json")));
    assert.ok(!existsSync(path.join(previewDir("ver_other"), "scope")));
    const waiting = await get(rt, versionHost("ver_other"), "/", {
      headers: { Accept: "application/json" },
    });
    assert.equal(waiting.status, 503);
    assert.equal(
      z.object({ code: z.string() }).parse(await waiting.json()).code,
      "spacepress_preview_seed_failed",
    );
    assert.ok(Number(waiting.headers.get("retry-after")) >= 1);
    // The backoff ends (moved into the past here) and the next visit seeds.
    writeFileSync(
      path.join(previewDir("ver_other"), "state.json"),
      JSON.stringify({ ...afterFatal, retry_after: 0 }),
    );
    assert.deepEqual(await titles(versionHost("ver_other")), ["Other note"]);
    assert.equal(previewState("ver_other").phase, "ready");
    // A prune never removes a preview a request still serves: every reader
    // holds its lock shared.
    const previewReader = Bun.spawn({
      cmd: [
        "php",
        "-r",
        `$h=fopen(${JSON.stringify(path.join(previewDir("ver_other"), ".preview.lock"))},'c');flock($h,LOCK_SH);echo "held\\n";fgets(STDIN);`,
      ],
      stdin: "pipe",
      stdout: "pipe",
    });
    holders.push(previewReader);
    assert.match(
      new TextDecoder().decode((await previewReader.stdout.getReader().read()).value),
      /held/,
    );
    await route("ver_live", ["ver_live", "ver_next"]);
    assert.ok(existsSync(previewDir("ver_other")), "a served preview survives the prune");
    previewReader.kill();
    await previewReader.exited;
    await route("ver_live", ["ver_live", "ver_next", "ver_other"]);
    assert.deepEqual(await titles(versionHost("ver_other")), ["Other note"]);

    // A job scheduled in a preview runs from that preview's own traffic: the
    // request's shutdown spawn reaches the preview cron entrypoint, bound to it.
    // The log holds only that run, never one from the stock /wp-cron.php.
    // An earlier visit's spawn may still hold core's cron lock; a due job then
    // waits for the next request, as on a box.
    const deadline = Date.now() + 30_000;
    for (let attempt = 0; !existsSync(jobs) && Date.now() < deadline; attempt++) {
      const visit = await get(rt, versionHost("ver_next"), "/", {
        headers: attempt === 0 ? { "X-Schedule-Test-Job": "1" } : {},
      });
      assert.equal(visit.status, 200, (await visit.text()) + rt.diagnostics());
      const wait = Date.now() + 2_000;
      while (!existsSync(jobs) && Date.now() < wait) await Bun.sleep(100);
    }
    assert.ok(existsSync(jobs), `the preview job never ran${rt.diagnostics()}`);
    assert.deepEqual(
      readFileSync(jobs, "utf8")
        .trim()
        .split("\n")
        .map((line) =>
          z
            .object({ version: z.string().nullable(), cron: z.boolean(), path: z.string() })
            .parse(JSON.parse(line)),
        ),
      [{ version: "ver_next", cron: true, path: "/__spacefast/preview-cron.php" }],
    );

    // The entrypoint runs jobs only for a current preview named by a live token.
    const { key } = z
      .object({ key: z.string() })
      .parse(
        JSON.parse(
          readFileSync(path.join(rt.storageRoot, "runtime/preview-cron-key.json"), "utf8"),
        ),
      );
    const token = (
      version_id: string,
      { preview = true, exp = Math.floor(Date.now() / 1000) + 120 } = {},
    ) => {
      const encoded = Buffer.from(
        JSON.stringify({ space_id: SPACE, version_id, preview, exp }),
      ).toString("base64url");
      return `${encoded}.${createHmac("sha256", key).update(encoded).digest("hex")}`;
    };
    const runCron = async (host: string, value?: string) => {
      const response = await get(rt!, host, "/__spacefast/preview-cron.php", {
        method: "POST",
        headers: value === undefined ? {} : { "Spacefast-Preview-Cron": value },
      });
      const text = await response.text();
      const code = text === "" ? null : z.object({ code: z.string() }).parse(JSON.parse(text)).code;
      return { status: response.status, code };
    };
    const cronRefused = { status: 403, code: "spacepress_preview_cron_refused" };
    assert.deepEqual(await runCron(versionHost("ver_next")), cronRefused);
    assert.deepEqual(
      await runCron(
        versionHost("ver_next"),
        token("ver_next", { exp: Math.floor(Date.now() / 1000) - 1 }),
      ),
      cronRefused,
    );
    assert.deepEqual(await runCron(versionHost("ver_next"), `${token("ver_next")}0`), cronRefused);
    assert.deepEqual(await runCron(versionHost("ver_next"), token("ver_other")), cronRefused);
    // Core's spawn filter, as a request bound to ver_next on this host runs it.
    const spawnFor = (host: string, key = "own-lock") => {
      const spawn = Bun.spawnSync({
        cmd: [
          "php",
          "-d",
          "auto_prepend_file=",
          "-r",
          [
            `require ${JSON.stringify(path.join(rt!.engineRoot, "shared/context.php"))};`,
            `require ${JSON.stringify(path.join(rt!.engineRoot, "shared/spacepress.php"))};`,
            `function spacefast_content_request_url($u) { return ${JSON.stringify(`https://${host}`)} . $u; }`,
            "function get_transient($name) { return 'own-lock'; }",
            "function delete_transient($name) { fwrite(STDERR, 'released ' . $name . PHP_EOL); }",
            `$GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'] = ['private_root' => ${JSON.stringify(rt!.storageRoot)}, 'space_id' => ${JSON.stringify(SPACE)}, 'version_id' => 'ver_next'];`,
            `$_SERVER['HTTP_HOST'] = ${JSON.stringify(host)};`,
            `$GLOBALS['SPACEFAST_SPACEPRESS_PREVIEW'] = [];`,
            `echo json_encode(_stattic_spacepress_cron_request(['url' => 'https://stock.test/wp-cron.php?doing_wp_cron=1', 'key' => ${JSON.stringify(key)}, 'args' => []]));`,
          ].join(""),
        ],
        stdout: "pipe",
        stderr: "pipe",
      });
      const stderr = spawn.stderr.toString();
      assert.equal(spawn.exitCode, 0, stderr);
      const { url } = z.object({ url: z.string() }).parse(JSON.parse(spawn.stdout.toString()));
      return { url, stderr };
    };
    assert.equal(
      spawnFor(versionHost("ver_next")).url,
      `https://${versionHost("ver_next")}/__spacefast/preview-cron.php?doing_wp_cron=1`,
    );
    // A host that serves another version, or no Space, would be refused: the
    // request does not spawn and gives core's cron lock back.
    for (const host of [
      LIVE,
      `${versionHost("ver_next")}:8443`,
      `${versionHost("ver_next")}.`,
      "box.sp-preview.invalid",
    ]) {
      const skipped = spawnFor(host);
      assert.equal(skipped.url, "");
      assert.match(skipped.stderr, /released doing_cron/);
    }
    // A preview that has not finished its setup, or lost part of it, makes no
    // cron call: cron never seeds.
    const stateMarker = path.join(previewDir("ver_next"), "state.json");
    const readyState = readFileSync(stateMarker, "utf8");
    writeFileSync(stateMarker, JSON.stringify({ ...JSON.parse(readyState), phase: "seeding" }));
    try {
      assert.equal(spawnFor(versionHost("ver_next")).url, "");
    } finally {
      writeFileSync(stateMarker, readyState);
    }
    const previewScope = path.join(previewDir("ver_next"), "scope");
    renameSync(previewScope, `${previewScope}.hidden`);
    try {
      assert.equal(spawnFor(versionHost("ver_next")).url, "");
    } finally {
      renameSync(`${previewScope}.hidden`, previewScope);
    }
    // Another runner's lock is not this request's to give back.
    assert.doesNotMatch(spawnFor(LIVE, "stale-lock").stderr, /released/);
    // A site that turns request cron off gets no queue call either.
    const disabled = Bun.spawnSync({
      cmd: [
        "php",
        "-d",
        "auto_prepend_file=",
        "-r",
        [
          "define('DISABLE_WP_CRON', true);",
          `require ${JSON.stringify(path.join(rt.engineRoot, "shared/context.php"))};`,
          `require ${JSON.stringify(path.join(rt.engineRoot, "shared/spacepress.php"))};`,
          "function wp_remote_post($url, $args) { echo 'posted ', $url; }",
          "_stattic_spacepress_cron_queue_due();",
        ].join(""),
      ],
      stdout: "pipe",
      stderr: "pipe",
    });
    assert.equal(disabled.exitCode, 0, disabled.stderr.toString());
    assert.equal(disabled.stdout.toString(), "");
    // A key that can't be read skips that request's spawn; it never fails
    // the page that triggered it, and never falls back to /wp-cron.php.
    const keyFile = path.join(rt.storageRoot, "runtime/preview-cron-key.json");
    const goodKey = readFileSync(keyFile, "utf8");
    writeFileSync(keyFile, "{not json");
    try {
      const unsigned = spawnFor(versionHost("ver_next"));
      assert.equal(unsigned.url, "");
      assert.match(unsigned.stderr, /cron spawn skipped/);
      assert.match(unsigned.stderr, /released doing_cron/);
    } finally {
      writeFileSync(keyFile, goodKey);
    }
    // A token runs only its own lane: a preview's never binds live, nor live's a preview.
    assert.deepEqual(await runCron(versionHost("ver_live"), token("ver_live")), cronRefused);
    assert.deepEqual(await runCron(LIVE, token("ver_live")), cronRefused);
    assert.deepEqual(await runCron(LIVE, token("ver_next", { preview: false })), cronRefused);
    assert.deepEqual(
      await runCron(versionHost("ver_next"), token("ver_next", { preview: false })),
      cronRefused,
    );
    assert.ok(!existsSync(previewDir("ver_live")), "cron never binds live as a preview");
    const cronRan = { status: 200, code: null };
    assert.deepEqual(await runCron(versionHost("ver_next"), token("ver_next")), cronRan);

    // A live job runs from the request that queues it, through the same
    // entrypoint, although this minute's queue event is already used up. No
    // other request follows it.
    rmSync(jobs);
    assert.deepEqual(await runCron(LIVE, token("ver_live", { preview: false })), cronRan);
    const queued = await get(rt, LIVE, "/", { headers: { "X-Queue-Test-Action": "1" } });
    assert.equal(queued.status, 200, (await queued.text()) + rt.diagnostics());
    const ranAt = Date.now() + 15_000;
    while (!existsSync(jobs) && Date.now() < ranAt) await Bun.sleep(100);
    assert.ok(existsSync(jobs), `the live job never ran${rt.diagnostics()}`);
    assert.deepEqual(JSON.parse(readFileSync(jobs, "utf8")), {
      version: null,
      cron: true,
      path: "/__spacefast/preview-cron.php",
    });

    // A private Space refuses the stock path and a bad token, and runs its jobs
    // for a live one, which carries no visitor session.
    await route("ver_live", ["ver_live", "ver_next", "ver_other"], closed);
    rmSync(jobs);
    wp("eval", "wp_schedule_single_event(time() - 1, 'sf_preview_test_job');");
    const stock = await get(rt, LIVE, "/wp-cron.php", { method: "POST" });
    assert.equal(stock.status, 403, await stock.text());
    assert.deepEqual(await runCron(LIVE), cronRefused);
    assert.ok(!existsSync(jobs), "a refused cron request runs nothing");
    assert.deepEqual(await runCron(LIVE, token("ver_live", { preview: false })), cronRan);
    assert.ok(existsSync(jobs), `the private live job never ran${rt.diagnostics()}`);
    await route("ver_live", ["ver_live", "ver_next", "ver_other"]);

    // Promote runs the version's production initialize, though its preview seeded:
    // first on its own, under finalize's timeout and on the production values
    // it carries rather than the base set, then the route switch.
    const initialize = (
      expected: string | null,
      status = 200,
      variableValues: Record<string, string> = { FLAVOR: "production two" },
      version = "ver_next",
    ) =>
      apiJson<{
        initialized?: boolean;
        variables_current?: boolean;
        functions_variable_digests?: Record<string, string>;
        variable_digests?: Record<string, string>;
        code?: string;
      }>(
        rt!,
        "POST",
        `${RUNTIME_HTTP_API_BASE}/spaces/${SPACE}/versions/${version}/spacepress/initialize/v2`,
        "initialize_spacepress_version",
        { space_id: SPACE, version_id: version },
        {
          expected_live_version_id: expected,
          zero_v2: { variableValues },
        },
        status,
      );
    // A promote checked against another live version never migrates live data.
    const liveBeforeRefusal = mysqlTitles();
    assert.equal((await initialize("ver_other", 409)).code, "spacepress_promote_live_changed");
    assert.ok(!existsSync(path.join(compiled("ver_next"), "ready.json")));
    assert.equal(mysqlTitles(), liveBeforeRefusal);
    const lifecycle = (version: string) =>
      z
        .object({ phase: z.string(), last_error: z.string().optional() })
        .parse(JSON.parse(readFileSync(path.join(compiled(version), "lifecycle.json"), "utf8")));
    const variablesOf = (version: string) =>
      JSON.parse(readFileSync(path.join(compiled(version), "variables.json"), "utf8"));
    assert.equal(lifecycle("ver_next").phase, "preview_only");
    // An initialize that fails leaves the version as it was: its variable set
    // is staged and replaced only by an initialize that succeeds.
    // Test fixture only: the next initialize dies inside WordPress.
    const failingInitialize = path.join(rt.root, "wp-content/mu-plugins/zz-failing-initialize.php");
    writeFileSync(
      failingInitialize,
      `<?php add_action('muplugins_loaded', static function () { if (($GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT']['initializing'] ?? false) === true) { throw new RuntimeException('test initialize failed'); } });\n`,
    );
    try {
      const failed = await initialize("ver_live", 422);
      assert.equal(failed.code, "zero_v2_initialize_failed");
    } finally {
      rmSync(failingInitialize);
    }
    assert.deepEqual(variablesOf("ver_next"), { FLAVOR: "base" });
    assert.ok(!existsSync(path.join(compiled("ver_next"), "variables.staging.json")));
    assert.ok(!existsSync(path.join(compiled("ver_next"), "ready.json")));
    assert.deepEqual(lifecycle("ver_next"), {
      ...lifecycle("ver_next"),
      phase: "preview_only",
      last_error: "test initialize failed",
    });
    assert.equal(mysqlTitles(), liveBeforeRefusal);
    // An initialize that moved the baseline pointer but died before its ready
    // marker resumes on retry rather than refusing its own baseline.
    writeFileSync(
      path.join(rt.storageRoot, "spaces", SPACE, "spacepress-current.json"),
      JSON.stringify({ version_id: "ver_next" }),
    );
    assert.deepEqual(await initialize("ver_live"), {
      space_id: SPACE,
      version_id: "ver_next",
      initialized: true,
      variables_current: true,
      variable_digests: { FLAVOR: createHash("sha256").update("production two").digest("hex") },
      functions_variable_digests: {},
    });
    assert.equal(lifecycle("ver_next").phase, "live_initialized");
    assert.deepEqual(variablesOf("ver_next"), { FLAVOR: "production two" });
    // A retry finds its own values; a version initialized on another set
    // keeps it and says so.
    assert.equal((await initialize("ver_live")).variables_current, true);
    const otherSet = await initialize("ver_live", 200, { FLAVOR: "production three" });
    assert.equal(otherSet.initialized, false);
    assert.equal(otherSet.variables_current, false);
    const nextBuild = manifest(compiled("ver_next")).build;
    await route("ver_next", ["ver_live", "ver_next", "ver_other"]);
    // A replay after its own route switch landed still names the old live
    // version; the version is initialized, so the box answers it, not 409.
    assert.equal((await initialize("ver_live")).initialized, false);
    assert.ok(existsSync(path.join(compiled("ver_next"), "ready.json")));
    assert.match(mysqlTitles(), /Preview note/);
    assert.ok(voteColumns().includes("summary"), voteColumns().join(","));
    // Its baseline was live, so it initialized the build it was published with.
    assert.equal(manifest(compiled("ver_next")).build, nextBuild);
    // Its own link now serves the live site; the old live version is a preview.
    assert.deepEqual(await titles(versionHost("ver_next")), ["Live note", "Preview note"]);
    assert.deepEqual(await titles(LIVE), ["Live note", "Preview note"]);
    assert.equal(await flavor(LIVE), "production two");
    assert.equal(await flavor(versionHost("ver_live")), "branch ver_live");

    // The other preview was compiled against v1, but the site now has v2's
    // schema. Promote compiles its migrations again against v2, then
    // initializes.
    const otherSeeded = manifest(compiled("ver_other"));
    assert.equal(manifest(previewDir("ver_other")).build, otherSeeded.build);
    assert.equal(
      (await initializeSpacePress(rt, SPACE, "ver_other", "ver_next")).initialized,
      true,
    );
    await route("ver_other", ["ver_live", "ver_next", "ver_other"]);
    const otherLive = manifest(compiled("ver_other"));
    assert.notEqual(otherLive.build, otherSeeded.build);
    const finalized = z
      .object({ baseline_version_id: z.string() })
      .parse(JSON.parse(readFileSync(path.join(compiled("ver_other"), "finalized.json"), "utf8")));
    assert.equal(finalized.baseline_version_id, "ver_next");
    assert.ok(existsSync(path.join(compiled("ver_other"), `store/ready/${otherLive.build}.json`)));
    assert.match(mysqlTitles(), /Other note/);
    const columns = voteColumns();
    assert.ok(columns.includes("subtitle"), columns.join(","));
    // SpacePress retires a removed column rather than dropping it, so v2's stays.
    assert.ok(columns.includes("summary"), columns.join(","));
    assert.deepEqual(await titles(LIVE), ["Live note", "Other note", "Preview note"]);

    // Roll back: the other version is a preview again, and its preview still
    // loads the build it seeded, on the database seeded for it.
    await route("ver_next", ["ver_live", "ver_next", "ver_other"]);
    assert.deepEqual(await titles(versionHost("ver_other")), ["Other note"]);
    assert.equal(manifest(previewDir("ver_other")).build, otherSeeded.build);
    assert.ok(
      existsSync(path.join(previewDir("ver_other"), `store/ready/${otherSeeded.build}.json`)),
    );
    assert.ok(
      !existsSync(path.join(previewDir("ver_other"), `store/ready/${otherLive.build}.json`)),
    );

    // A version whose compile would now serve something else than it
    // published still refuses the promote, and live stays as it was.
    await publish("ver_changed", "Changed note");
    const changedManifest = path.join(compiled("ver_changed"), "manifest.json");
    writeFileSync(
      changedManifest,
      JSON.stringify({
        ...JSON.parse(readFileSync(changedManifest, "utf8")),
        pagePaths: ["/elsewhere"],
      }),
    );
    // Its finalize compiled against ver_live, which is no longer initialized.
    // An older engine reads finalized.json; this one reads lifecycle.json
    // first, and an older engine's finalize writes only finalized.json.
    writeFileSync(
      path.join(compiled("ver_changed"), "finalized.json"),
      JSON.stringify({ version_id: "ver_changed", baseline_version_id: "ver_live" }),
    );
    rmSync(path.join(compiled("ver_changed"), "lifecycle.json"));
    const refused = await initializeSpacePress(rt, SPACE, "ver_changed", "ver_next", 409);
    assert.equal(refused.code, "spacepress_promote_baseline_stale");
    assert.match(JSON.stringify(refused.details), /spacepress_recompile_changed/);
    assert.ok(!existsSync(path.join(compiled("ver_changed"), "ready.json")));
    assert.deepEqual(await titles(LIVE), ["Live note", "Other note", "Preview note"]);

    // Two promotes checked against the same live version. The check and the
    // migration are one step under the finalize lock: while another holds
    // it, a promote reads nothing and migrates nothing, and once the first
    // promote's route switch lands, the second is refused as live changed.
    await publish("ver_race_a", "Race A");
    await publish("ver_race_b", "Race B");
    const raceLock = Bun.spawn({
      cmd: [
        "php",
        "-r",
        `$h=fopen(${JSON.stringify(path.join(rt.storageRoot, "spaces", SPACE, "zero-v2-finalize.lock"))},'c');flock($h,LOCK_EX);echo "held\\n";fgets(STDIN);`,
      ],
      stdin: "pipe",
      stdout: "pipe",
    });
    holders.push(raceLock);
    assert.match(
      new TextDecoder().decode((await raceLock.stdout.getReader().read()).value),
      /held/,
    );
    const busy = await initializeSpacePress(rt, SPACE, "ver_race_b", "ver_next", 409);
    assert.equal(busy.code, "zero_v2_finalize_busy");
    assert.equal(lifecycle("ver_race_b").phase, "preview_only");
    raceLock.kill();
    await raceLock.exited;
    assert.equal(
      (await initializeSpacePress(rt, SPACE, "ver_race_a", "ver_next")).initialized,
      true,
    );
    await route("ver_race_a", ["ver_live", "ver_next", "ver_other"]);
    const liveAfterRace = mysqlTitles();
    assert.match(liveAfterRace, /Race A/);
    const refusedRace = await initializeSpacePress(rt, SPACE, "ver_race_b", "ver_next", 409);
    assert.equal(refusedRace.code, "spacepress_promote_live_changed");
    assert.equal(mysqlTitles(), liveAfterRace);
    assert.equal(lifecycle("ver_race_b").phase, "preview_only");
    await assert.rejects(
      route("ver_race_b", ["ver_live", "ver_next", "ver_other"]),
      /spacepress_promote_initialize_required/,
    );
    // Roll back to a version initialized before the race: it only moves the route.
    assert.equal(
      (await initializeSpacePress(rt, SPACE, "ver_next", "ver_race_a")).initialized,
      false,
    );
    await route("ver_next", ["ver_live", "ver_next", "ver_other"]);

    // An initialize that stopped after WordPress ran with its staged set, but
    // before the engine recorded it, commits that set on the retry, never the
    // retry's own values. Here the record fails because variables.json is in
    // the way.
    await publish("ver_receipt", "Receipt note");
    const receiptVariables = path.join(compiled("ver_receipt"), "variables.json");
    rmSync(receiptVariables);
    mkdirSync(path.join(receiptVariables, "blocked"), { recursive: true });
    const stopped = await initialize("ver_next", 503, { FLAVOR: "first attempt" }, "ver_receipt");
    assert.equal(stopped.code, "spacepress_initialize_commit_pending");
    const receiptBuild = manifest(compiled("ver_receipt")).build;
    assert.ok(existsSync(path.join(compiled("ver_receipt"), `store/ready/${receiptBuild}.json`)));
    rmSync(receiptVariables, { recursive: true });
    const denyBoot = path.join(rt.root, "wp-content/mu-plugins/zz-receipt-no-bootstrap.php");
    writeFileSync(denyBoot, "<?php throw new RuntimeException('Receipt replay booted WordPress');");
    const retried = await initialize("ver_next", 200, { FLAVOR: "second attempt" }, "ver_receipt");
    rmSync(denyBoot);
    assert.equal(retried.initialized, true);
    assert.equal(retried.variables_current, false);
    assert.deepEqual(retried.variable_digests, {
      FLAVOR: createHash("sha256").update("first attempt").digest("hex"),
    });
    assert.deepEqual(variablesOf("ver_receipt"), { FLAVOR: "first attempt" });
    assert.equal(lifecycle("ver_receipt").phase, "live_initialized");

    // A rollback to an initialized version never waits on another publish's
    // Zero lock: its initialize call has nothing to do and the route write
    // only moves the pointer. It keeps the set it went live with, as every
    // Zero version keeps the set it finalized with.
    const finalizeLock = Bun.spawn({
      cmd: [
        "php",
        "-r",
        `$h=fopen(${JSON.stringify(path.join(rt.storageRoot, "spaces", SPACE, "zero-v2-finalize.lock"))},'c');flock($h,LOCK_EX);echo "held\\n";fgets(STDIN);`,
      ],
      stdin: "pipe",
      stdout: "pipe",
    });
    holders.push(finalizeLock);
    assert.match(
      new TextDecoder().decode((await finalizeLock.stdout.getReader().read()).value),
      /held/,
    );
    assert.equal(
      (await initializeSpacePress(rt, SPACE, "ver_live", "ver_next")).initialized,
      false,
    );
    await route("ver_live", ["ver_live", "ver_next", "ver_other"]);
    assert.equal(await flavor(LIVE), "production one");
    await route("ver_next", ["ver_live", "ver_next", "ver_other"]);
    assert.equal(await flavor(LIVE), "production two");
    finalizeLock.kill();
    await finalizeLock.exited;

    // A direct production finalize resumes from its WordPress receipt even
    // after the upload expired and the Functions artifacts are incomplete.
    const directSource = await prepareZeroV2SourcePublish(project);
    assert.ok(directSource);
    const directFiles = Object.fromEntries(
      (directSource.additionalFiles ?? []).map((file) => [
        path.relative(file.root, file.absolutePath),
        readFileSync(file.absolutePath),
      ]),
    );
    await directSource.cleanup?.();
    const expireUpload = (uploadId: string) => {
      const record = path.join(
        rt!.storageRoot,
        "spaces",
        SPACE,
        "publish-sessions",
        `${uploadId}.json`,
      );
      const uploadMetadata = z
        .record(z.string(), z.unknown())
        .parse(JSON.parse(readFileSync(record, "utf8")));
      writeFileSync(
        record,
        JSON.stringify({ ...uploadMetadata, expires_at: new Date(0).toISOString() }),
      );
    };
    const workerConfig = (routePath: string, value: string) => ({
      artifact: {
        mainModule: "index.js",
        compatibilityDate: "2026-07-01",
        routes: [{ path: routePath, method: "GET" }],
      },
      host: { hostname: workerHost, bundleUrl: "https://bundle.invalid/bundle.json" },
      variableValues: { FLAVOR: value },
    });
    const previewSession = await createDeclaredSession(rt, SPACE, previewVersion, directFiles);
    await uploadSessionBlobs(rt, previewSession, directFiles);
    const previewRoot = path.dirname(compiled(previewVersion));
    const finalizePreview = (routePath: string, value: string) =>
      finalize(rt!, SPACE, previewVersion, {
        upload_id: previewSession.uploadId,
        zero_generation: "spacepress",
        zero_v2: {
          variableValues: { FLAVOR: `production ${value}` },
          previewVariableValues: { FLAVOR: `wordpress ${value}` },
        },
        functions: {
          ...workerConfig(routePath, value),
          variableValues: { FLAVOR: value, "42": "integer key", "00": "string key" },
        },
      });
    writeFileSync(
      blockedArtifact,
      JSON.stringify({ version: previewVersion, path: "functions/routes.php" }),
    );
    const previewInterrupted = await finalizePreview("/worker", "original preview");
    assert.equal(previewInterrupted.status, 503);
    assert.equal(await errorCode(previewInterrupted), "private_storage_unavailable");
    const previewFunctionsConfig = path.join(previewRoot, "functions/config.json");
    const originalPreviewConfig = readFileSync(previewFunctionsConfig);
    const activePreviewRetry = await finalizePreview("/changed", "rotated preview");
    const activePreviewCode = await errorCode(activePreviewRetry);
    assert.equal(activePreviewRetry.status, 503, activePreviewCode);
    assert.equal(activePreviewCode, "private_storage_unavailable");
    expireUpload(previewSession.uploadId);
    // The blocked route is still unwritable. An expired upload must not turn
    // that failure into a successful ready response.
    const previewStillBlocked = await finalizePreview("/changed", "rotated preview");
    const previewBlockedCode = await errorCode(previewStillBlocked);
    assert.equal(previewStillBlocked.status, 503, previewBlockedCode);
    assert.equal(previewBlockedCode, "private_storage_unavailable");
    await putRoute(
      rt,
      SPACE,
      "recovered-preview",
      {
        version_id: previewVersion,
        production_hostnames: [versionHost(previewVersion)],
        config: open,
      },
      503,
    );
    rmSync(blockedArtifact);
    const previewWorkers = path.join(previewRoot, "functions/routes.php");
    rmSync(previewWorkers, { recursive: true, force: true });
    const previewRecovered = await finalizePreview("/changed", "rotated preview");
    assert.equal(previewRecovered.status, 200, rt.diagnostics());
    const previewDigests = {
      spacepress: {
        FLAVOR: createHash("sha256").update("wordpress original preview").digest("hex"),
      },
      functions: {
        FLAVOR: createHash("sha256").update("original preview").digest("hex"),
        "00": createHash("sha256").update("string key").digest("hex"),
      },
    };
    const recoveredReceipt = await previewRecovered.json();
    assert.deepEqual(recoveredReceipt.preview_variable_digests, previewDigests);
    assert.equal(recoveredReceipt.runtime_variable_digests, undefined);
    assert.deepEqual(readFileSync(previewFunctionsConfig), originalPreviewConfig);
    assert.equal(existsSync(path.join(compiled(previewVersion), "ready.json")), false);
    await route("ver_next", ["ver_live", "ver_next", "ver_other", previewVersion]);
    const worker = await get(rt, versionHost(previewVersion), "/worker");
    assert.equal(worker.status, 200, rt.diagnostics());
    assert.equal(await worker.text(), "Executed recovered worker");
    const routesInode = statSync(previewWorkers).ino;
    const previewReplay = await finalize(rt, SPACE, previewVersion, {});
    assert.equal(previewReplay.status, 200, rt.diagnostics());
    assert.deepEqual((await previewReplay.json()).preview_variable_digests, previewDigests);
    assert.equal(statSync(previewWorkers).ino, routesInode);

    // A release without the progress record can still derive the missing
    // route from its committed Functions config.
    renameSync(path.join(previewRoot, "post-finalize.json"), path.join(work, "preview-completed"));
    renameSync(previewWorkers, path.join(work, "preview-worker-routes"));
    const releasedPreviewReplay = await finalize(rt, SPACE, previewVersion, {});
    assert.equal(releasedPreviewReplay.status, 200, rt.diagnostics());
    assert.deepEqual(readFileSync(previewFunctionsConfig), originalPreviewConfig);
    const releasedWorker = await get(rt, versionHost(previewVersion), "/worker");
    assert.equal(releasedWorker.status, 200, rt.diagnostics());
    assert.equal(await releasedWorker.text(), "Executed recovered worker");
    await route("ver_next", ["ver_live", "ver_next", "ver_other"]);

    const directSession = await createDeclaredSession(rt, SPACE, directVersion, directFiles);
    await uploadSessionBlobs(rt, directSession, directFiles);
    const directRoot = path.dirname(compiled(directVersion));
    const directReady = path.join(compiled(directVersion), "ready.json");
    const directBoots = path.join(work, "direct-finalize-boots");
    const functionsConfig = path.join(directRoot, "functions/config.json");
    const functionsRoutes = path.join(directRoot, "functions/routes.php");
    writeFileSync(
      path.join(rt.root, "wp-content/mu-plugins/zz-direct-finalize.php"),
      `<?php add_action('muplugins_loaded', static function () {
        $context = $GLOBALS['SPACEFAST_SPACEPRESS_CONTEXT'] ?? [];
        if (($context['version_id'] ?? '') !== ${JSON.stringify(directVersion)} || empty($context['initializing'])) return;
        file_put_contents(${JSON.stringify(directBoots)}, 'boot', FILE_APPEND);
        mkdir(${JSON.stringify(functionsConfig)}, 0775, true);
      });`,
    );
    const directFinalize = (
      value: string | number,
      workerValue = "worker first",
      session = directSession,
    ) =>
      finalize(rt!, SPACE, session.versionId, {
        upload_id: session.uploadId,
        zero_generation: "spacepress",
        zero_v2: {
          variableValues: { FLAVOR: value },
          previewVariableValues: { FLAVOR: "direct preview" },
        },
        functions: workerConfig("/worker-only", workerValue),
        activate: {
          route_name: "production",
          hostnames: [LIVE],
          production_hostnames: [LIVE],
          version_hostnames: ["ver_live", "ver_next", "ver_other"].map((version_id) => ({
            hostname: versionHost(version_id),
            version_id,
          })),
          config: open,
        },
      });
    // Invalid values on a fresh request still get the deterministic refusal.
    const invalidSession = await createDeclaredSession(
      rt,
      SPACE,
      "ver_invalid_variables",
      directFiles,
    );
    await uploadSessionBlobs(rt, invalidSession, directFiles);
    const invalidVariables = await directFinalize(42, undefined, invalidSession);
    const invalidCode = await errorCode(invalidVariables);
    assert.equal(invalidVariables.status, 422, invalidCode);
    assert.equal(invalidCode, "zero_v2_initialize_failed");

    const interruptBeforeBoot = async (session: typeof directSession) => {
      writeFileSync(
        blockedArtifact,
        JSON.stringify({ version: session.versionId, path: ".zero-compiled/variables.json" }),
      );
      const failure = await directFinalize("direct first", "worker first", session);
      assert.equal(failure.status, 503);
      assert.equal(await errorCode(failure), "private_storage_unavailable");
      expireUpload(session.uploadId);
      rmSync(blockedArtifact);
      rmSync(path.join(compiled(session.versionId), "variables.json"), { recursive: true });
    };
    // The superseded worker can finish the preview even while its original
    // production baseline still matches. Only the serving version owns production.
    const superseded = await createDeclaredSession(rt, SPACE, "ver_superseded", directFiles);
    await uploadSessionBlobs(rt, superseded, directFiles);
    await interruptBeforeBoot(superseded);
    const standalone = await finalize(rt, SPACE, superseded.versionId, {});
    assert.equal(standalone.status, 200, rt.diagnostics());
    const standaloneResult = await standalone.json();
    assert.equal(standaloneResult.runtime_variable_digests, undefined);
    assert.deepEqual(standaloneResult.preview_variable_digests.spacepress, {
      FLAVOR: createHash("sha256").update("direct preview").digest("hex"),
    });
    const supersededStore = compiled(superseded.versionId);
    assert.equal(
      existsSync(
        path.join(supersededStore, "store/ready", `${manifest(supersededStore).build}.json`),
      ),
      false,
    );
    assert.equal(await flavor(LIVE), "production two");

    await interruptBeforeBoot(directSession);
    assert.equal(existsSync(directBoots), false);
    const directFailure = await directFinalize("direct rotated");
    const directFailureCode = await errorCode(directFailure);
    assert.equal(directFailure.status, 503, directFailureCode);
    assert.equal(directFailureCode, "spacepress_initialize_commit_pending");
    assert.equal(existsSync(directReady), false);
    const directBuild = manifest(compiled(directVersion)).build;
    const directReceipt = path.join(compiled(directVersion), `store/ready/${directBuild}.json`);
    const directReceiptInode = statSync(directReceipt).ino;
    const originalMetadata = readFileSync(path.join(directRoot, "metadata.json"));
    assert.equal(await flavor(LIVE), "production two");

    rmSync(functionsConfig, { recursive: true });
    mkdirSync(functionsRoutes);
    const interruptedRecovery = await directFinalize("direct rotated", "worker recovered");
    const interruptedCode = await errorCode(interruptedRecovery);
    assert.equal(interruptedRecovery.status, 503, interruptedCode);
    assert.equal(interruptedCode, "spacepress_initialize_commit_pending");
    assert.equal(existsSync(directReady), false);
    assert.equal(await flavor(LIVE), "production two");

    rmSync(functionsRoutes, { recursive: true });
    const directRetried = await finalize(rt, SPACE, directVersion, {});
    assert.equal(directRetried.status, 200, rt.diagnostics());
    const directDigests = {
      spacepress: { FLAVOR: createHash("sha256").update("direct first").digest("hex") },
      functions: { FLAVOR: createHash("sha256").update("worker first").digest("hex") },
    };
    assert.deepEqual((await directRetried.json()).runtime_variable_digests, directDigests);
    assert.equal(statSync(directReceipt).ino, directReceiptInode);
    assert.deepEqual(readFileSync(path.join(directRoot, "metadata.json")), originalMetadata);
    assert.equal(readFileSync(directBoots, "utf8"), "boot");
    assert.equal(await flavor(LIVE), "production two");
    assert.equal(statSync(functionsRoutes).isFile(), true);
    const directReplay = await directFinalize("direct fourth", "worker fourth");
    assert.equal(directReplay.status, 200, rt.diagnostics());
    assert.deepEqual((await directReplay.json()).runtime_variable_digests, directDigests);
    // A released caller needs only the WordPress receipt. The versioned route
    // must wait for a readable worker config before it can report both scopes.
    const storedFunctions = readFileSync(functionsConfig);
    writeFileSync(functionsConfig, "{");
    try {
      assert.deepEqual(await initializeSpacePress(rt, SPACE, directVersion, directVersion), {
        space_id: SPACE,
        version_id: directVersion,
        initialized: false,
        variables_current: false,
        variable_digests: directDigests.spacepress,
      });
      const unreadable = await initialize(directVersion, 503, { FLAVOR: "later" }, directVersion);
      assert.equal(unreadable.code, "private_storage_unavailable");
    } finally {
      writeFileSync(functionsConfig, storedFunctions);
    }
    const initializedDirect = await initialize(
      directVersion,
      200,
      { FLAVOR: "later" },
      directVersion,
    );
    assert.deepEqual(initializedDirect.functions_variable_digests, directDigests.functions);
    assert.deepEqual(initializedDirect.variable_digests, directDigests.spacepress);
    assert.equal(await flavor(LIVE), "direct first");
    await route("ver_next", ["ver_live", "ver_next", "ver_other"]);

    // A version's preview goes with its last hostname.
    assert.ok(existsSync(previewDir("ver_other")));
    await route("ver_next", ["ver_live", "ver_next"]);
    assert.ok(!existsSync(previewDir("ver_other")));

    // Both failures happen after the real seed but before its completion receipt.
    for (const interruption of ["kill", "throw"]) {
      const version = `ver_seed_${interruption}`;
      await publish(version, `Interrupted seed ${interruption}`);
      const root = compiled(version);
      const loaderReceipt = path.join(root, "store/ready", `${manifest(root).build}.json`);
      const receiptSource = path.join(work, "interrupted-receipt-source");
      const interruptBeforeReceipt = path.join(
        rt.root,
        "wp-content/mu-plugins/zz-interrupt-before-receipt.php",
      );
      writeFileSync(
        interruptBeforeReceipt,
        `<?php namespace SpacePress\\Loader;
        function rename($source, $destination) {
            if ($destination === ${JSON.stringify(loaderReceipt)}) {
                file_put_contents(${JSON.stringify(receiptSource)}, $source);
                ${interruption === "kill" ? "posix_kill(getmypid(), 9);" : "throw new \\RuntimeException('receipt write failed');"}
            }
            return \\rename($source, $destination);
        }`,
      );
      if (interruption === "kill") {
        await assert.rejects(initialize("ver_next", 200, { FLAVOR: "original inputs" }, version));
      } else {
        const failed = await initialize("ver_next", 409, { FLAVOR: "original inputs" }, version);
        assert.equal(failed.code, "spacepress_initialize_needs_repair");
      }
      rmSync(interruptBeforeReceipt);
      if (interruption === "kill") await rt.restart();
      assert.ok(mysqlTitles().includes(`Interrupted seed ${interruption}`));
      assert.equal(existsSync(loaderReceipt), false);
      if (interruption === "throw") {
        // A storage fault can also hide the receipt. Keep that case retryable.
        const readyDir = path.dirname(loaderReceipt);
        renameSync(readyDir, readyDir + ".saved");
        writeFileSync(readyDir, "unavailable");
        try {
          const unavailable = await initialize(
            "ver_next",
            503,
            { FLAVOR: "rotated inputs" },
            version,
          );
          assert.equal(unavailable.code, "spacepress_initialize_commit_pending");
        } finally {
          rmSync(readyDir);
          renameSync(readyDir + ".saved", readyDir);
        }
      }
      const held = await initialize("ver_next", 409, { FLAVOR: "rotated inputs" }, version);
      assert.equal(held.code, "spacepress_initialize_needs_repair");
      assert.equal(existsSync(path.join(root, "ready.json")), false);
      assert.deepEqual(variablesOf(version), { FLAVOR: "base" });
      assert.equal(await flavor(LIVE), "production two");

      // Restore the exact bytes the loader wrote. Recovery can now commit the
      // original inputs without running WordPress again.
      renameSync(readFileSync(receiptSource, "utf8"), loaderReceipt);
      const settled = await initialize("ver_next", 200, { FLAVOR: "rotated inputs" }, version);
      assert.equal(settled.variables_current, false);
      assert.deepEqual(settled.variable_digests, {
        FLAVOR: createHash("sha256").update("original inputs").digest("hex"),
      });
    }

    // A legacy Zero 0.8 Space can finalize and preview SpacePress before cutting
    // over live, while still refusing SpacePress on the production route until
    // generation latches to spacepress.
    const upgradeSpace = "spc_legacy_zero_upgrade";
    await deploy(rt, {
      spaceId: upgradeSpace,
      versionId: "ver_legacy_live",
      files: { "index.html": "legacy zero live" },
      zero: {},
    });
    const upgradeProject = path.join(work, "upgrade-app");
    mkdirSync(path.join(upgradeProject, "sp/app"), { recursive: true });
    writeFileSync(
      path.join(upgradeProject, "spacepress.config.ts"),
      [
        'import {defineConfig, mutation} from "spacepress";',
        'export const flavor = mutation({access: "anyone"}, async () => { return process.env.FLAVOR; });',
        'export default defineConfig({name: "upgraded", admin: false});',
      ].join("\n"),
    );
    writeFileSync(
      path.join(upgradeProject, "sp/app/page.tsx"),
      "export default function Home(){return <main><h1>SpacePress upgraded page</h1></main>;}",
    );
    const upgradeStep = await prepareZeroV2SourcePublish(upgradeProject);
    assert.ok(upgradeStep);
    try {
      await deploy(rt, {
        spaceId: upgradeSpace,
        versionId: "ver_sp_upgrade",
        files: Object.fromEntries(
          (upgradeStep.additionalFiles ?? []).map((file) => [
            path.relative(file.root, file.absolutePath),
            readFileSync(file.absolutePath),
          ]),
        ),
        finalize: {
          zero_generation: "legacy_0_8",
          zero_v2: {
            variableValues: { FLAVOR: "upgrade prod" },
            previewVariableValues: { FLAVOR: "upgrade preview" },
          },
        },
      });
    } finally {
      await upgradeStep.cleanup?.();
    }
    const upgradeConfig = publicAccessConfig(
      { zero_generation: "legacy_0_8" },
      "live_and_all_versions",
    );
    const upgradeAuth = z
      .object({ grants: z.array(z.record(z.string(), z.unknown())) })
      .passthrough()
      .parse(upgradeConfig.authorization);
    upgradeAuth.grants.push({
      id: "grt_runtime_public_branch_preview",
      generation: 1,
      name: "Public branch preview",
      audience: { kind: "public" },
      resources: { include: ["/**"], exclude: [] },
      capabilities: ["page.view"],
      constraints: {},
      target: { kind: "branch", branch: "branch-preview" },
      source: { kind: "managed", reference: "test:runtime-public" },
    });
    await putRoute(rt, upgradeSpace, "production", {
      version_id: "ver_legacy_live",
      hostnames: ["legacy-upgrade.test"],
      production_hostnames: ["legacy-upgrade.test"],
      version_hostnames: [{ hostname: "legacy-upgrade--sp.test", version_id: "ver_sp_upgrade" }],
      config: { ...upgradeConfig, authorization: upgradeAuth },
    });
    const legacyLive = await get(rt, "legacy-upgrade.test", "/");
    assert.equal(legacyLive.status, 200);
    assert.match(await legacyLive.text(), /legacy zero live/);
    const upgradePreviewPage = await get(rt, "legacy-upgrade--sp.test", "/");
    assert.equal(upgradePreviewPage.status, 200);
    assert.match(await upgradePreviewPage.text(), /SpacePress upgraded page/);
    assert.equal(await flavor("legacy-upgrade--sp.test"), "upgrade preview");

    // A branch-host SpacePress preview (immutable = false) must never fall
    // through to legacy Space-scoped WordPress routes against production MySQL.
    writeFileSync(
      path.join(rt.storageRoot, "spaces", upgradeSpace, "wordpress-routes.json"),
      JSON.stringify({ "/wp-legacy-fallback": { postId: 1, postType: "post" } }),
    );
    await putRoute(rt, upgradeSpace, "branch-preview", {
      version_id: "ver_sp_upgrade",
      production_hostnames: ["legacy-upgrade--branch.test"],
      noindex_production_hostnames: ["legacy-upgrade--branch.test"],
      version_hostnames: [],
    });
    const branchPreviewPage = await get(rt, "legacy-upgrade--branch.test", "/");
    assert.equal(branchPreviewPage.status, 200);
    assert.match(await branchPreviewPage.text(), /SpacePress upgraded page/);
    const branchUnclaimedFallback = await get(
      rt,
      "legacy-upgrade--branch.test",
      "/wp-legacy-fallback",
    );
    assert.equal(branchUnclaimedFallback.status, 404);

    // Even after initialization, production must refuse SpacePress while
    // zero_generation is still legacy_0_8.
    await initializeSpacePress(rt, upgradeSpace, "ver_sp_upgrade", "ver_legacy_live");
    await putRoute(rt, upgradeSpace, "production", {
      version_id: "ver_sp_upgrade",
      hostnames: ["legacy-upgrade.test"],
      production_hostnames: ["legacy-upgrade.test"],
      config: publicAccessConfig({ zero_generation: "legacy_0_8" }),
    });
    const refusedUpgradeLive = await get(rt, "legacy-upgrade.test", "/", {
      headers: { accept: "application/json" },
    });
    assert.equal(refusedUpgradeLive.status, 409);
    assert.equal(
      z.object({ code: z.string() }).parse(await refusedUpgradeLive.json()).code,
      "zero_generation_locked",
    );

    // Once latched to spacepress, live serves SpacePress and the old Zero 0.8
    // immutable version retires.
    await putRoute(rt, upgradeSpace, "production", {
      version_id: "ver_sp_upgrade",
      hostnames: ["legacy-upgrade.test"],
      production_hostnames: ["legacy-upgrade.test"],
      version_hostnames: [
        { hostname: "legacy-upgrade--legacy.test", version_id: "ver_legacy_live" },
      ],
      config: publicAccessConfig({ zero_generation: "spacepress" }, "live_and_all_versions"),
    });
    const upgradedLivePage = await get(rt, "legacy-upgrade.test", "/");
    assert.equal(upgradedLivePage.status, 200);
    assert.match(await upgradedLivePage.text(), /SpacePress upgraded page/);
    assert.equal(await flavor("legacy-upgrade.test"), "upgrade prod");
    const retiredLegacyVersion = await get(rt, "legacy-upgrade--legacy.test", "/", {
      headers: { accept: "application/json" },
    });
    assert.equal(retiredLegacyVersion.status, 410);
    assert.equal(
      z.object({ code: z.string() }).parse(await retiredLegacyVersion.json()).code,
      "zero_legacy_retired",
    );
  } finally {
    for (const holder of holders) holder.kill();
    rt?.stop();
    edge?.stop(true);
    db?.stop();
    rmSync(work, { recursive: true, force: true });
  }
}, 300_000);
